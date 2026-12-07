<?php
/**
 * Point d'accès public en lecture : /wp-json/pcal/v1/events?start=AAAA-MM-JJ&end=AAAA-MM-JJ&categories=slug,slug
 *
 * Pas de nonce : la page du calendrier peut être servie depuis le cache (WP Fastest Cache)
 * sans risque de jeton expiré. Les données sont publiques et mises en cache côté serveur.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_REST {

	const NS = 'pcal/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			self::NS,
			'/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'events' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'start'      => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'end'        => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'categories' => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	private static function parse_day( $value ) {
		$value = substr( (string) $value, 0, 10 );
		$d     = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $d ? $d : null;
	}

	public static function events( WP_REST_Request $request ) {
		$start = self::parse_day( $request['start'] );
		$end   = self::parse_day( $request['end'] );
		if ( ! $start || ! $end || $end <= $start ) {
			return new WP_Error( 'pcal_bad_range', __( 'Période invalide.', 'calendrier-maison' ), array( 'status' => 400 ) );
		}
		if ( $end > $start->modify( '+400 days' ) ) {
			$end = $start->modify( '+400 days' );
		}
		$cats = array_slice( array_filter( array_map( 'sanitize_title', explode( ',', (string) $request['categories'] ) ) ), 0, 20 );

		$events   = self::query( $start->getTimestamp(), $end->getTimestamp(), $cats );
		$response = rest_ensure_response( $events );
		$response->header( 'Cache-Control', 'public, max-age=' . (int) apply_filters( 'pcal_rest_max_age', 300 ) );
		return $response;
	}

	/**
	 * Événements publiés qui chevauchent [$from, $to[ (horodatages UTC).
	 */
	public static function query( $from, $to, array $category_slugs = array(), $limit = 2000 ) {
		sort( $category_slugs );
		$cache_key = 'pcal_ev_' . md5( wp_json_encode( array( pcal_cache_version(), $from, $to, $category_slugs, $limit ) ) );
		// Cache objet (Redis/Memcached si présent) plutôt que des transients : une requête publique
		// avec des dates au hasard ne peut pas remplir la base de données.
		$cached = wp_cache_get( $cache_key, 'pcal' );
		if ( false !== $cached ) {
			return $cached;
		}

		$args = array(
			'post_type'              => PCAL_POST_TYPE,
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => $limit,
			'no_found_rows'          => true,
			'update_post_term_cache' => true,
			'meta_key'               => '_pcal_start',
			'orderby'                => 'meta_value_num',
			'order'                  => 'ASC',
			'meta_query'             => array(
				array( 'key' => '_pcal_start', 'value' => $to, 'compare' => '<', 'type' => 'NUMERIC' ),
				array( 'key' => '_pcal_end', 'value' => $from, 'compare' => '>', 'type' => 'NUMERIC' ),
			),
		);
		if ( $category_slugs ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => PCAL_TAXONOMY,
					'field'    => 'slug',
					'terms'    => $category_slugs,
				),
			);
		}

		$q         = new WP_Query( $args );
		$out       = array();
		$skip_busy = ! empty( PCAL_Settings::get()['skip_busy'] );
		foreach ( $q->posts as $post ) {
			// Les créneaux sans détails (« Provisoire »…) ne sont jamais affichés quand l'option est active.
			if ( $skip_busy && PCAL_Importer::is_busy_label( pcal_normalize_text( html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ) ) ) ) {
				continue;
			}
			$out[] = pcal_get_event_data( $post );
		}
		wp_cache_set( $cache_key, $out, 'pcal', HOUR_IN_SECONDS );
		return $out;
	}
}
