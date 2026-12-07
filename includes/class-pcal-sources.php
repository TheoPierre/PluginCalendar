<?php
/**
 * Sources de synchronisation (URL ICS publiées depuis Outlook) et tâche planifiée WP-Cron.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Sources {

	const OPTION    = 'pcal_sources';
	const CRON_HOOK = 'pcal_sync_sources';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync_all' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	public static function intervals() {
		return array(
			'pcal_15min' => __( 'Toutes les 15 minutes', 'calendrier-maison' ),
			'pcal_30min' => __( 'Toutes les 30 minutes', 'calendrier-maison' ),
			'hourly'     => __( 'Toutes les heures', 'calendrier-maison' ),
			'twicedaily' => __( 'Deux fois par jour', 'calendrier-maison' ),
			'daily'      => __( 'Une fois par jour', 'calendrier-maison' ),
		);
	}

	public static function cron_schedules( $schedules ) {
		$schedules['pcal_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Toutes les 15 minutes', 'calendrier-maison' ),
		);
		$schedules['pcal_30min'] = array(
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => __( 'Toutes les 30 minutes', 'calendrier-maison' ),
		);
		return $schedules;
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_event( time() + MINUTE_IN_SECONDS, PCAL_Settings::get()['sync_interval'], self::CRON_HOOK );
	}

	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			self::reschedule();
		}
	}

	/**
	 * @return array<string,array>
	 */
	public static function all() {
		$sources = get_option( self::OPTION, array() );
		return is_array( $sources ) ? $sources : array();
	}

	public static function get( $id ) {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	private static function save_all( array $sources ) {
		update_option( self::OPTION, $sources, false );
	}

	public static function label( $source_id ) {
		if ( 'file' === $source_id ) {
			return __( 'Fichier ICS', 'calendrier-maison' );
		}
		$s = self::get( $source_id );
		return $s ? $s['name'] : __( 'Source supprimée', 'calendrier-maison' );
	}

	/**
	 * Accepte les liens webcal:// d'Outlook et les convertit en https://.
	 */
	public static function normalize_url( $url ) {
		$url = trim( (string) $url );
		$url = preg_replace( '#^webcals?://#i', 'https://', $url );
		return esc_url_raw( $url, array( 'http', 'https' ) );
	}

	public static function add( $name, $url, $category ) {
		$url = self::normalize_url( $url );
		if ( ! $url ) {
			return new WP_Error( 'pcal_bad_url', __( 'Adresse invalide.', 'calendrier-maison' ) );
		}
		$sources        = self::all();
		$id             = 'url-' . substr( md5( $url . microtime() ), 0, 10 );
		$sources[ $id ] = array(
			'id'          => $id,
			'name'        => '' !== $name ? $name : wp_parse_url( $url, PHP_URL_HOST ),
			'url'         => $url,
			'category'    => (int) $category,
			'active'      => 1,
			'last_sync'   => 0,
			'last_result' => null,
			'last_error'  => '',
		);
		self::save_all( $sources );
		return $id;
	}

	public static function update( $id, array $data ) {
		$sources = self::all();
		if ( ! isset( $sources[ $id ] ) ) {
			return;
		}
		$sources[ $id ] = array_merge( $sources[ $id ], $data );
		self::save_all( $sources );
	}

	public static function delete( $id ) {
		$sources = self::all();
		unset( $sources[ $id ] );
		self::save_all( $sources );
	}

	/**
	 * Télécharge un calendrier ICS.
	 *
	 * @return string|WP_Error
	 */
	public static function fetch( $url ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'limit_response_size' => 20 * MB_IN_BYTES, // Protège la mémoire du serveur.
				'redirection' => 5,
				'user-agent'  => 'Calendrier-Maison/' . PCAL_VERSION . '; ' . home_url(),
				'headers'     => array( 'Accept' => 'text/calendar, */*' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: code HTTP */
			return new WP_Error( 'pcal_http', sprintf( __( 'Le serveur a répondu avec le code %d.', 'calendrier-maison' ), $code ) );
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Synchronise une source.
	 *
	 * @return array|WP_Error
	 */
	public static function sync( $id ) {
		$source = self::get( $id );
		if ( ! $source ) {
			return new WP_Error( 'pcal_no_source', __( 'Source introuvable.', 'calendrier-maison' ) );
		}
		$body = self::fetch( $source['url'] );
		if ( ! is_wp_error( $body ) ) {
			$result = PCAL_Importer::import(
				$body,
				$id,
				array(
					'delete_missing'   => (bool) PCAL_Settings::get()['delete_missing'],
					'default_category' => (int) $source['category'],
				)
			);
		} else {
			$result = $body;
		}

		if ( is_wp_error( $result ) ) {
			self::update(
				$id,
				array(
					'last_sync'  => time(),
					'last_error' => $result->get_error_message(),
				)
			);
		} else {
			self::update(
				$id,
				array(
					'last_sync'   => time(),
					'last_result' => $result,
					'last_error'  => '',
				)
			);
		}
		return $result;
	}

	/**
	 * Tâche planifiée : synchronise toutes les sources actives.
	 */
	public static function sync_all() {
		foreach ( self::all() as $id => $source ) {
			if ( ! empty( $source['active'] ) ) {
				self::sync( $id );
			}
		}
	}
}
