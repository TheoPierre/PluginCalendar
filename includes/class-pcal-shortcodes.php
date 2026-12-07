<?php
/**
 * Shortcodes [calendrier] et [prochains_evenements].
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Shortcodes {

	private static $instance = 0;

	public static function init() {
		add_shortcode( 'calendrier', array( __CLASS__, 'calendar' ) );
		add_shortcode( 'pcal_calendrier', array( __CLASS__, 'calendar' ) ); // Alias si « calendrier » est déjà pris.
		add_shortcode( 'prochains_evenements', array( __CLASS__, 'upcoming' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		// Aperçu Elementor : le widget Code court est rendu en AJAX, les scripts doivent déjà être sur la page.
		add_action( 'elementor/preview/enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'elementor/preview/enqueue_styles', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_assets() {
		$v = PCAL_VERSION;
		wp_register_script( 'pcal-fullcalendar', PCAL_URL . 'assets/vendor/fullcalendar/index.global.min.js', array(), '6.1.22', true );
		wp_register_script( 'pcal-fullcalendar-fr', PCAL_URL . 'assets/vendor/fullcalendar/locales/fr.global.min.js', array( 'pcal-fullcalendar' ), '6.1.22', true );
		wp_register_script( 'pcal-calendar', PCAL_URL . 'assets/js/calendar.js', array( 'pcal-fullcalendar', 'pcal-fullcalendar-fr' ), $v, true );
		wp_register_style( 'pcal-calendar', PCAL_URL . 'assets/css/calendar.css', array(), $v );
	}

	public static function enqueue_assets() {
		if ( ! wp_script_is( 'pcal-calendar', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_script( 'pcal-calendar' );
		wp_enqueue_style( 'pcal-calendar' );
	}

	private static function yes( $value ) {
		return in_array( strtolower( (string) $value ), array( '1', 'oui', 'yes', 'true', 'on' ), true );
	}

	private static function legend_terms( array $slugs ) {
		$args = array(
			'taxonomy'   => PCAL_TAXONOMY,
			'hide_empty' => false,
		);
		if ( $slugs ) {
			$args['slug'] = $slugs;
		}
		$terms = get_terms( $args );
		$out   = array();
		if ( is_wp_error( $terms ) ) {
			return $out;
		}
		usort(
			$terms,
			function ( $a, $b ) {
				return (int) get_term_meta( $a->term_id, 'pcal_priority', true ) - (int) get_term_meta( $b->term_id, 'pcal_priority', true );
			}
		);
		foreach ( $terms as $t ) {
			$c     = pcal_term_colors( $t->term_id );
			$out[] = array(
				'slug'      => $t->slug,
				'name'      => $t->name,
				'color'     => $c['bg'],
				'textColor' => $c['text'],
			);
		}
		return $out;
	}

	public static function calendar( $atts ) {
		$s    = PCAL_Settings::get();
		$atts = shortcode_atts(
			array(
				'categories' => '',
				'vue'        => '',
				'legende'    => $s['show_legend'] ? 'oui' : 'non',
				'mobile'     => 'oui',
				'taille'     => '',
				'largeur'    => '',
			),
			$atts,
			'calendrier'
		);

		if ( ! wp_script_is( 'pcal-calendar', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_script( 'pcal-calendar' );
		wp_enqueue_style( 'pcal-calendar' );

		$slugs = array_filter( array_map( 'sanitize_title', explode( ',', $atts['categories'] ) ) );
		$views = array(
			'mois'    => 'month',
			'month'   => 'month',
			'semaine' => 'week',
			'week'    => 'week',
			'liste'   => 'list',
			'list'    => 'list',
		);
		$view  = $views[ strtolower( $atts['vue'] ) ] ?? $s['default_view'];

		$config = array(
			'restUrl'     => esc_url_raw( rest_url( PCAL_REST::NS . '/events' ) ),
			'categories'  => array_values( $slugs ),
			'view'        => $view,
			'legend'      => self::yes( $atts['legende'] ) ? self::legend_terms( $slugs ) : array(),
			'firstDay'    => (int) $s['first_day'],
			'timeFormat'  => $s['time_format'],
			'slotMin'     => $s['slot_min'] . ':00',
			'slotMax'     => $s['slot_max'] . ':00',
			'weekends'    => (bool) $s['show_weekends'],
			'breakpoint'  => self::yes( $atts['mobile'] ) ? (int) $s['mobile_breakpoint'] : 0,
			'mobileDots'  => $s['mobile_dots'],
			'icsButton'   => (bool) $s['popup_ics_button'],
			'siteName'    => get_bloginfo( 'name' ),
			'timezone'    => wp_timezone_string(),
			'defaultColor' => $s['default_color'],
			'i18n'        => array(
				'today'      => __( 'Ce mois-ci', 'calendrier-maison' ),
				'thisWeek'   => __( 'Cette semaine', 'calendrier-maison' ),
				'month'      => __( 'Mois', 'calendrier-maison' ),
				'week'       => __( 'Semaine', 'calendrier-maison' ),
				'list'       => __( 'Liste', 'calendrier-maison' ),
				'views'      => __( 'Changer de vue', 'calendrier-maison' ),
				'prev'       => __( 'Précédent', 'calendrier-maison' ),
				'next'       => __( 'Suivant', 'calendrier-maison' ),
				'to'         => __( 'à', 'calendrier-maison' ),
				'from'       => __( 'de', 'calendrier-maison' ),
				'allDay'     => __( 'Toute la journée', 'calendrier-maison' ),
				'noEvents'   => __( 'Aucun événement ce jour-là.', 'calendrier-maison' ),
				'noEventsMonth' => __( 'Aucun événement ce mois-ci.', 'calendrier-maison' ),
				'close'      => __( 'Fermer', 'calendrier-maison' ),
				'addToCal'   => __( 'Ajouter à mon agenda', 'calendrier-maison' ),
				'details'    => __( "Voir l'événement", 'calendrier-maison' ),
				'moreInfo'   => __( "Plus d'informations", 'calendrier-maison' ),
				'location'   => __( 'Lieu', 'calendrier-maison' ),
				'filterAll'  => __( 'Tout afficher', 'calendrier-maison' ),
				'pickMonth'  => __( 'Choisir le mois', 'calendrier-maison' ),
				'loading'    => __( 'Chargement…', 'calendrier-maison' ),
				'error'      => __( 'Impossible de charger les événements.', 'calendrier-maison' ),
			),
		);

		++self::$instance;
		$id    = 'pcal-' . self::$instance;
		$sizes = PCAL_Settings::text_sizes();
		$size  = array_key_exists( $atts['taille'], $sizes ) ? $atts['taille'] : ( array( 'petite' => 'small', 'normale' => 'normal', 'grande' => 'large', 'tres-grande' => 'xlarge' )[ sanitize_title( $atts['taille'] ) ] ?? $s['text_size'] );
		$scale = $sizes[ $size ][1] ?? 1;
		$width = '' !== $atts['largeur'] ? absint( $atts['largeur'] ) : (int) $s['max_width'];
		$style = sprintf(
			'--pcal-accent:%1$s;--pcal-scale:%2$s;--pcal-cell:%3$dpx;%4$s',
			esc_attr( $s['accent_color'] ),
			esc_attr( (string) $scale ),
			(int) round( $s['cell_height'] * $scale ),
			$width ? '--pcal-max-width:' . $width . 'px;' : ''
		);

		return sprintf(
			'<div id="%1$s" class="pcal-calendar" style="%2$s" data-pcal="%3$s"><noscript>%4$s</noscript></div>',
			esc_attr( $id ),
			$style,
			esc_attr( wp_json_encode( $config ) ),
			self::upcoming( array( 'categories' => $atts['categories'] ) )
		);
	}

	public static function upcoming( $atts ) {
		$atts  = shortcode_atts(
			array(
				'nombre'     => 5,
				'categories' => '',
				'jours'      => 365,
			),
			$atts,
			'prochains_evenements'
		);
		$slugs = array_filter( array_map( 'sanitize_title', explode( ',', $atts['categories'] ) ) );
		$now   = time();
		$items = PCAL_REST::query( $now, $now + max( 1, (int) $atts['jours'] ) * DAY_IN_SECONDS, $slugs, max( 1, min( 50, (int) $atts['nombre'] ) ) );

		wp_enqueue_style( 'pcal-calendar', PCAL_URL . 'assets/css/calendar.css', array(), PCAL_VERSION );

		if ( ! $items ) {
			return '<p class="pcal-upcoming-empty">' . esc_html__( 'Aucun événement à venir.', 'calendrier-maison' ) . '</p>';
		}
		$html = '<ul class="pcal-upcoming">';
		foreach ( $items as $e ) {
			$link  = $e['extendedProps']['permalink'];
			$title = esc_html( $e['title'] );
			$html .= sprintf(
				'<li class="pcal-upcoming-item" style="--pcal-event:%1$s"><span class="pcal-upcoming-when">%2$s</span><span class="pcal-upcoming-title">%3$s</span>%4$s</li>',
				esc_attr( $e['backgroundColor'] ),
				esc_html( pcal_format_event_when( $e['id'] ) ),
				$link ? '<a href="' . esc_url( $link ) . '">' . $title . '</a>' : $title,
				$e['extendedProps']['location'] ? '<span class="pcal-upcoming-where">' . esc_html( $e['extendedProps']['location'] ) . '</span>' : ''
			);
		}
		return $html . '</ul>';
	}
}
