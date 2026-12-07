<?php
/**
 * Import ICS : transforme les VEVENT en événements WordPress, sans doublons.
 *
 * Chaque occurrence reçoit une clé stable (_pcal_key) :
 *   - événement simple : UID
 *   - occurrence d'un événement récurrent : UID|date de l'occurrence d'origine (UTC)
 * Un réimport met à jour l'événement qui a la même clé au lieu d'en créer un nouveau.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Importer {

	const LOCK = 'pcal_import_lock';

	/**
	 * Titres qu'Outlook met à la place du vrai titre quand il n'exporte que la disponibilité
	 * (événement privé, invitation non acceptée, export « disponibilité uniquement »…).
	 */
	const BUSY_LABELS = array( 'provisoire', 'occupe', 'libre', 'absent', 'absent du bureau', 'travaille ailleurs', 'ailleurs', 'tentative', 'busy', 'free', 'out of office', 'away', 'working elsewhere' );

	/** @var string[] Clés des occurrences ignorées lors du dernier dépliage. */
	private static $excluded_keys = array();

	/**
	 * Importe un contenu ICS.
	 *
	 * @param string $content   Contenu du fichier.
	 * @param string $source_id « file » ou identifiant d'une source URL.
	 * @param array  $args      delete_missing (bool), default_category (int).
	 * @return array|WP_Error   Compteurs : created, updated, unchanged, protected, skipped, deleted, total.
	 */
	public static function import( $content, $source_id, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'delete_missing'   => false,
				'default_category' => 0,
			)
		);

		if ( get_transient( self::LOCK ) ) {
			return new WP_Error( 'pcal_locked', __( 'Un import est déjà en cours. Réessayez dans quelques minutes.', 'calendrier-maison' ) );
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );

		try {
			$parsed = PCAL_ICS_Parser::parse( $content );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}
			$tz = self::calendar_timezone( $parsed['calendar'] );
			list( $from, $to ) = self::window();

			$occurrences = self::build_occurrences( $parsed['events'], $tz, $from, $to );
			$result      = self::save_occurrences( $occurrences, $source_id, $args, $from, $to );
		} finally {
			delete_transient( self::LOCK );
		}
		return $result;
	}

	/**
	 * Fenêtre d'import selon les réglages.
	 *
	 * @return DateTimeImmutable[]
	 */
	public static function window() {
		$s    = PCAL_Settings::get();
		$tz   = wp_timezone();
		$from = ( new DateTimeImmutable( 'first day of this month 00:00', $tz ) )->modify( '-' . (int) $s['past_months'] . ' months' );
		$to   = ( new DateTimeImmutable( 'first day of this month 00:00', $tz ) )->modify( '+' . ( (int) $s['future_months'] + 1 ) . ' months' );
		return array( $from, $to );
	}

	/**
	 * Fuseau du calendrier (X-WR-TIMEZONE), sinon celui du site.
	 */
	private static function calendar_timezone( array $calendar ) {
		$site = wp_timezone();
		if ( ! empty( $calendar['X-WR-TIMEZONE'] ) ) {
			return PCAL_Timezones::resolve( $calendar['X-WR-TIMEZONE'], $site );
		}
		return $site;
	}

	/**
	 * Normalise un VEVENT.
	 */
	public static function normalize( array $ev, DateTimeZone $tz ) {
		$start = PCAL_ICS_Parser::parse_date( PCAL_ICS_Parser::first( $ev, 'DTSTART' ), $tz );
		if ( ! $start ) {
			return null;
		}
		$end      = PCAL_ICS_Parser::parse_date( PCAL_ICS_Parser::first( $ev, 'DTEND' ), $tz );
		$all_day  = $start['all_day'];
		$start_dt = $start['date'];

		// Outlook marque parfois une journée entière avec des heures à minuit.
		$cdo = strtoupper( PCAL_ICS_Parser::text( $ev, 'X-MICROSOFT-CDO-ALLDAYEVENT' ) );
		if ( ! $all_day && 'TRUE' === $cdo && '00:00:00' === $start_dt->format( 'H:i:s' ) ) {
			$all_day  = true;
			$start_dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $start_dt->format( 'Y-m-d' ), $tz );
			if ( $end ) {
				$end['date'] = DateTimeImmutable::createFromFormat( '!Y-m-d', $end['date']->format( 'Y-m-d' ), $tz );
			}
		}
		if ( $all_day && $start_dt->getTimezone()->getName() !== $tz->getName() ) {
			$start_dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $start_dt->format( 'Y-m-d' ), $tz );
		}

		if ( $end ) {
			$end_dt = $end['date'];
			if ( $all_day ) {
				$end_dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $end_dt->format( 'Y-m-d' ), $tz );
			}
		} else {
			$dur    = PCAL_ICS_Parser::parse_duration( PCAL_ICS_Parser::text( $ev, 'DURATION' ) );
			$end_dt = $dur ? $start_dt->add( $dur ) : ( $all_day ? $start_dt->modify( '+1 day' ) : $start_dt );
		}
		if ( $end_dt < $start_dt ) {
			$end_dt = $start_dt;
		}
		if ( $all_day && $end_dt == $start_dt ) { // phpcs:ignore Universal.Operators.StrictComparisons
			$end_dt = $start_dt->modify( '+1 day' );
		}

		$cats = array();
		if ( ! empty( $ev['CATEGORIES'] ) ) {
			foreach ( $ev['CATEGORIES'] as $p ) {
				foreach ( preg_split( '/(?<!\\\\),/', $p['value'] ) as $c ) {
					$c = trim( PCAL_ICS_Parser::unescape( $c ) );
					if ( '' !== $c ) {
						$cats[] = $c;
					}
				}
			}
		}

		$recur_id = PCAL_ICS_Parser::parse_date( PCAL_ICS_Parser::first( $ev, 'RECURRENCE-ID' ), $tz );
		$rrule    = PCAL_ICS_Parser::first( $ev, 'RRULE' );

		return array(
			'uid'         => PCAL_ICS_Parser::text( $ev, 'UID' ),
			'title'       => trim( wp_strip_all_tags( PCAL_ICS_Parser::text( $ev, 'SUMMARY' ) ) ), // Jamais de HTML dans un titre importé.
			'description' => PCAL_ICS_Parser::text( $ev, 'DESCRIPTION' ),
			'location'    => trim( wp_strip_all_tags( PCAL_ICS_Parser::text( $ev, 'LOCATION' ) ) ),
			'url'         => PCAL_ICS_Parser::text( $ev, 'URL' ),
			'status'      => strtoupper( PCAL_ICS_Parser::text( $ev, 'STATUS' ) ),
			'class'       => strtoupper( PCAL_ICS_Parser::text( $ev, 'CLASS' ) ),
			'categories'  => $cats,
			'start'       => $start_dt,
			'end'         => $end_dt,
			'all_day'     => $all_day,
			'rrule'       => $rrule ? $rrule['value'] : '',
			'exdates'     => PCAL_ICS_Parser::parse_date_list( $ev, 'EXDATE', $tz ),
			'rdates'      => PCAL_ICS_Parser::parse_date_list( $ev, 'RDATE', $tz ),
			'recur_id'    => $recur_id ? $recur_id['date'] : null,
		);
	}

	private static function occurrence_id( DateTimeImmutable $d, $all_day ) {
		return $all_day ? $d->format( 'Ymd' ) : $d->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
	}

	/**
	 * Vrai si l'événement doit être ignoré (annulé, privé, mot exclu).
	 */
	private static function is_excluded( array $e ) {
		$s = PCAL_Settings::get();
		if ( 'CANCELLED' === $e['status'] ) {
			return true;
		}
		if ( $s['skip_private'] && in_array( $e['class'], array( 'PRIVATE', 'CONFIDENTIAL' ), true ) ) {
			return true;
		}
		$title = pcal_normalize_text( $e['title'] );
		if ( $s['skip_busy'] && self::is_busy_label( $title ) ) {
			return true;
		}
		foreach ( pcal_parse_keywords( $s['exclude_keywords'] ) as $kw ) {
			if ( pcal_keyword_matches( $kw, $title ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Vrai si le titre n'est qu'un statut de disponibilité Outlook (« Provisoire », « Occupé »…).
	 */
	public static function is_busy_label( $normalized_title ) {
		$t = trim( preg_replace( '/[\s\p{P}]+/u', ' ', (string) $normalized_title ) );
		return '' === $t || in_array( $t, self::BUSY_LABELS, true );
	}

	/**
	 * Déplie les récurrences, applique les exceptions et renvoie les occurrences indexées par clé.
	 *
	 * @return array<string,array>
	 */
	public static function build_occurrences( array $vevents, DateTimeZone $tz, DateTimeImmutable $from, DateTimeImmutable $to ) {
		$masters             = array();
		$overrides           = array();
		self::$excluded_keys = array();

		foreach ( $vevents as $ev ) {
			$e = self::normalize( $ev, $tz );
			if ( ! $e ) {
				continue;
			}
			if ( '' === $e['uid'] ) {
				$e['uid'] = 'sans-uid-' . md5( $e['title'] . '|' . $e['start']->getTimestamp() );
			}
			if ( $e['recur_id'] ) {
				$overrides[ $e['uid'] ][ self::occurrence_id( $e['recur_id'], $e['all_day'] ) ] = $e;
			} else {
				$masters[ $e['uid'] ] = $e; // Si un UID apparaît deux fois, la dernière version gagne.
			}
		}

		$out = array();
		foreach ( $masters as $uid => $m ) {
			if ( '' === $m['rrule'] && ! $m['rdates'] ) {
				if ( self::is_excluded( $m ) ) {
					self::$excluded_keys[] = $uid;
				} elseif ( $m['end'] >= $from && $m['start'] <= $to ) {
					$out[ $uid ] = $m;
				}
				continue;
			}
			if ( 'CANCELLED' === $m['status'] ) {
				unset( $overrides[ $uid ] );
				continue;
			}

			$duration = $m['start']->diff( $m['end'] );
			$starts   = array();
			if ( '' !== $m['rrule'] ) {
				// Commence un peu avant la fenêtre pour garder les événements de plusieurs jours en cours.
				$starts = PCAL_RRule::expand( $m['start'], $m['rrule'], $from->modify( '-31 days' ), $to );
			} elseif ( $m['start'] >= $from && $m['start'] <= $to ) {
				$starts[] = $m['start'];
			}
			foreach ( $m['rdates'] as $rd ) {
				if ( $rd >= $from && $rd <= $to ) {
					$starts[] = $rd;
				}
			}

			$excluded = array();
			foreach ( $m['exdates'] as $ex ) {
				$excluded[ self::occurrence_id( $ex, $m['all_day'] ) ] = true;
			}

			foreach ( $starts as $occ_start ) {
				$oid = self::occurrence_id( $occ_start, $m['all_day'] );
				if ( isset( $excluded[ $oid ] ) ) {
					continue;
				}
				$key = $uid . '|' . $oid;
				if ( isset( $overrides[ $uid ][ $oid ] ) ) {
					$occ = $overrides[ $uid ][ $oid ];
					unset( $overrides[ $uid ][ $oid ] );
				} else {
					$occ          = $m;
					$occ['start'] = $occ_start;
					$occ['end']   = $occ_start->add( $duration );
				}
				if ( self::is_excluded( $occ ) ) {
					self::$excluded_keys[] = $key;
					continue;
				}
				if ( $occ['end'] < $from ) {
					continue;
				}
				$out[ $key ] = $occ;
			}
		}

		// Occurrences modifiées dont l'original est hors fenêtre ou sans maître dans le fichier.
		foreach ( $overrides as $uid => $list ) {
			foreach ( $list as $oid => $occ ) {
				if ( self::is_excluded( $occ ) ) {
					self::$excluded_keys[] = $uid . '|' . $oid;
				} elseif ( $occ['end'] >= $from && $occ['start'] <= $to ) {
					$out[ $uid . '|' . $oid ] = $occ;
				}
			}
		}

		return $out;
	}

	/**
	 * Clé (_pcal_key) → [post_id, statut] pour tous les événements importés.
	 */
	private static function existing_keys() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value, p.post_status FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_pcal_key' AND p.post_type = %s",
				PCAL_POST_TYPE
			)
		);
		$map = array();
		foreach ( $rows as $r ) {
			$map[ $r->meta_value ] = array( (int) $r->post_id, $r->post_status );
		}
		return $map;
	}

	private static function hash( array $o ) {
		return md5(
			wp_json_encode(
				array(
					$o['title'],
					$o['description'],
					$o['location'],
					$o['url'],
					$o['start']->getTimestamp(),
					$o['end']->getTimestamp(),
					$o['all_day'],
					$o['categories'],
				)
			)
		);
	}

	/**
	 * Description texte → HTML simple (paragraphes et liens cliquables).
	 */
	private static function description_html( $text ) {
		$text = trim( (string) $text );
		return '' === $text ? '' : make_clickable( wpautop( esc_html( $text ) ) );
	}

	private static function save_occurrences( array $occurrences, $source_id, array $args, DateTimeImmutable $from, DateTimeImmutable $to ) {
		$res = array(
			'total'     => count( $occurrences ),
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
			'protected' => 0,
			'skipped'   => 0,
			'deleted'   => 0,
		);

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		wp_defer_term_counting( true );
		remove_action( 'save_post_' . PCAL_POST_TYPE, 'pcal_bump_cache_version' );

		$existing = self::existing_keys();
		$matchers = PCAL_Categories::matchers();
		$default  = (int) $args['default_category'] ? (int) $args['default_category'] : (int) PCAL_Settings::get()['default_category'];
		$author   = self::author_id();

		foreach ( $occurrences as $key => $o ) {
			$hash    = self::hash( $o );
			$post_id = 0;

			if ( isset( $existing[ $key ] ) ) {
				list( $post_id, $status ) = $existing[ $key ];
				if ( 'trash' === $status && ! get_post_meta( $post_id, '_pcal_trashed_by_sync', true ) ) {
					++$res['skipped']; // Supprimé à la main : on ne le recrée pas.
					continue;
				}
				if ( get_post_meta( $post_id, '_pcal_locked', true ) ) {
					++$res['protected'];
					continue;
				}
				if ( 'trash' !== $status && get_post_meta( $post_id, '_pcal_hash', true ) === $hash ) {
					if ( get_post_meta( $post_id, '_pcal_source', true ) !== $source_id ) {
						update_post_meta( $post_id, '_pcal_source', $source_id );
					}
					++$res['unchanged'];
					continue;
				}
				if ( 'trash' === $status ) {
					wp_untrash_post( $post_id );
					delete_post_meta( $post_id, '_pcal_trashed_by_sync' );
				}
				wp_update_post(
					array(
						'ID'           => $post_id,
						'post_title'   => $o['title'],
						'post_content' => self::description_html( $o['description'] ),
						'post_status'  => 'publish',
					)
				);
				++$res['updated'];
			} else {
				$post_id = wp_insert_post(
					array(
						'post_type'    => PCAL_POST_TYPE,
						'post_status'  => 'publish',
						'post_title'   => '' !== $o['title'] ? $o['title'] : __( '(Sans titre)', 'calendrier-maison' ),
						'post_name'    => sanitize_title( $o['title'] . '-' . $o['start']->format( 'Y-m-d' ) ),
						'post_content' => self::description_html( $o['description'] ),
						'post_author'  => $author,
					),
					true
				);
				if ( is_wp_error( $post_id ) || ! $post_id ) {
					continue;
				}
				++$res['created'];
			}

			update_post_meta( $post_id, '_pcal_start', $o['start']->getTimestamp() );
			update_post_meta( $post_id, '_pcal_end', $o['end']->getTimestamp() );
			update_post_meta( $post_id, '_pcal_all_day', $o['all_day'] ? 1 : 0 );
			update_post_meta( $post_id, '_pcal_location', $o['location'] );
			update_post_meta( $post_id, '_pcal_url', esc_url_raw( $o['url'] ) );
			update_post_meta( $post_id, '_pcal_uid', $o['uid'] );
			update_post_meta( $post_id, '_pcal_key', $key );
			update_post_meta( $post_id, '_pcal_source', $source_id );
			update_post_meta( $post_id, '_pcal_hash', $hash );
			update_post_meta( $post_id, '_pcal_ics_categories', implode( ', ', $o['categories'] ) );

			$terms = PCAL_Categories::detect( $o['title'], $o['description'], $o['categories'], $matchers );
			if ( ! $terms && $default ) {
				$terms = array( $default );
			}
			wp_set_object_terms( $post_id, $terms, PCAL_TAXONOMY );
		}

		if ( $args['delete_missing'] ) {
			$res['deleted'] = self::trash_missing( array_keys( $occurrences ), $source_id, $from, $to );
		}

		// Événements déjà importés qui sont maintenant ignorés (annulés, « Provisoire », privés, exclus).
		foreach ( array_unique( self::$excluded_keys ) as $key ) {
			if ( ! isset( $existing[ $key ] ) || 'trash' === $existing[ $key ][1] ) {
				continue;
			}
			$post_id = $existing[ $key ][0];
			if ( get_post_meta( $post_id, '_pcal_locked', true ) ) {
				continue;
			}
			update_post_meta( $post_id, '_pcal_trashed_by_sync', 1 );
			if ( wp_trash_post( $post_id ) ) {
				++$res['deleted'];
			}
		}

		add_action( 'save_post_' . PCAL_POST_TYPE, 'pcal_bump_cache_version' );
		wp_defer_term_counting( false );

		if ( $res['created'] || $res['updated'] || $res['deleted'] ) {
			pcal_bump_cache_version();
			if ( PCAL_Settings::get()['purge_cache'] ) {
				pcal_purge_page_cache();
			}
		}
		return $res;
	}

	/**
	 * Met à la corbeille les événements de la source absents du fichier (dans la fenêtre d'import).
	 */
	private static function trash_missing( array $seen_keys, $source_id, DateTimeImmutable $from, DateTimeImmutable $to ) {
		$seen = array_flip( $seen_keys );
		$ids  = get_posts(
			array(
				'post_type'      => PCAL_POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array(
					array( 'key' => '_pcal_source', 'value' => $source_id ),
					array( 'key' => '_pcal_end', 'value' => $from->getTimestamp(), 'compare' => '>=', 'type' => 'NUMERIC' ),
					array( 'key' => '_pcal_start', 'value' => $to->getTimestamp(), 'compare' => '<=', 'type' => 'NUMERIC' ),
				),
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$key = (string) get_post_meta( $id, '_pcal_key', true );
			if ( '' === $key || isset( $seen[ $key ] ) || get_post_meta( $id, '_pcal_locked', true ) ) {
				continue;
			}
			update_post_meta( $id, '_pcal_trashed_by_sync', 1 );
			if ( wp_trash_post( $id ) ) {
				++$n;
			}
		}
		return $n;
	}

	private static function author_id() {
		$uid = get_current_user_id();
		if ( $uid ) {
			return $uid;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 0;
	}

	/**
	 * Recalcule les catégories de tous les événements importés non protégés.
	 */
	public static function recategorize_all() {
		$ids      = get_posts(
			array(
				'post_type'      => PCAL_POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$matchers = PCAL_Categories::matchers();
		$default  = (int) PCAL_Settings::get()['default_category'];
		$n        = 0;
		wp_defer_term_counting( true );
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, '_pcal_locked', true ) ) {
				continue;
			}
			$ics   = pcal_parse_keywords( get_post_meta( $id, '_pcal_ics_categories', true ) );
			$terms = PCAL_Categories::detect( html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES, 'UTF-8' ), (string) get_post_field( 'post_content', $id ), $ics, $matchers );
			if ( ! $terms ) {
				if ( ! get_post_meta( $id, '_pcal_source', true ) ) {
					continue; // Événement créé à la main sans mot-clé : on garde ses catégories.
				}
				$terms = $default ? array( $default ) : array();
			}
			wp_set_object_terms( $id, $terms, PCAL_TAXONOMY );
			++$n;
		}
		wp_defer_term_counting( false );
		pcal_bump_cache_version();
		return $n;
	}

	/**
	 * Met à la corbeille les créneaux sans détails déjà enregistrés (« Provisoire », « Occupé »…).
	 */
	public static function cleanup_busy() {
		$ids = get_posts(
			array(
				'post_type'      => PCAL_POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$title = pcal_normalize_text( html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES, 'UTF-8' ) );
			if ( ! self::is_busy_label( $title ) || get_post_meta( $id, '_pcal_locked', true ) ) {
				continue;
			}
			update_post_meta( $id, '_pcal_trashed_by_sync', 1 );
			if ( wp_trash_post( $id ) ) {
				++$n;
			}
		}
		if ( $n ) {
			pcal_bump_cache_version();
			if ( PCAL_Settings::get()['purge_cache'] ) {
				pcal_purge_page_cache();
			}
		}
		return $n;
	}

	/**
	 * Met à la corbeille tous les événements importés non protégés.
	 */
	public static function trash_imported() {
		$ids = get_posts(
			array(
				'post_type'      => PCAL_POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array(
					array( 'key' => '_pcal_source', 'compare' => 'EXISTS' ),
					array( 'key' => '_pcal_source', 'value' => '', 'compare' => '!=' ),
				),
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, '_pcal_locked', true ) ) {
				continue;
			}
			// Marqué comme supprimé par la synchro : il reviendra si on réimporte.
			update_post_meta( $id, '_pcal_trashed_by_sync', 1 );
			if ( wp_trash_post( $id ) ) {
				++$n;
			}
		}
		pcal_bump_cache_version();
		return $n;
	}
}
