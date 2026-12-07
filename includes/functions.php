<?php
/**
 * Fonctions utilitaires.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Met un texte en minuscules sans accents, pour comparer des mots-clés.
 */
function pcal_normalize_text( $text ) {
	$text = wp_strip_all_tags( (string) $text );
	$text = remove_accents( $text );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
}

/**
 * Découpe une liste de mots-clés séparés par des virgules, points-virgules ou retours à la ligne.
 *
 * @return string[]
 */
function pcal_parse_keywords( $raw ) {
	$parts = preg_split( '/[,;\r\n]+/', (string) $raw );
	$out   = array();
	foreach ( $parts as $part ) {
		$part = trim( $part );
		if ( '' !== $part ) {
			$out[] = $part;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Vrai si le mot-clé apparaît dans le texte comme mot entier (insensible à la casse et aux accents).
 * « FR » trouve « FR - Excel » et « FR-WordPress », mais pas « Frais » ni « Afrique ».
 */
function pcal_keyword_matches( $keyword, $normalized_haystack ) {
	$keyword = pcal_normalize_text( $keyword );
	if ( '' === $keyword ) {
		return false;
	}
	$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $keyword, '/' ) . '(?![\p{L}\p{N}])/u';
	return (bool) preg_match( $pattern, $normalized_haystack );
}

/**
 * Numéro de version du cache des événements, incrémenté à chaque modification.
 */
function pcal_cache_version() {
	return (int) get_option( 'pcal_cache_version', 1 );
}

function pcal_bump_cache_version() {
	update_option( 'pcal_cache_version', pcal_cache_version() + 1, true );
}

/**
 * Renvoie une couleur hexadécimale valide ou la valeur par défaut.
 */
function pcal_sanitize_color( $color, $default = '' ) {
	$color = sanitize_hex_color( (string) $color );
	return $color ? $color : $default;
}

/**
 * Choisit du texte noir ou blanc selon la luminosité du fond.
 */
function pcal_contrast_color( $hex ) {
	$hex = ltrim( (string) $hex, '#' );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	if ( 6 !== strlen( $hex ) ) {
		return '#1f2937';
	}
	$r = hexdec( substr( $hex, 0, 2 ) );
	$g = hexdec( substr( $hex, 2, 2 ) );
	$b = hexdec( substr( $hex, 4, 2 ) );
	$l = ( 0.299 * $r + 0.587 * $g + 0.114 * $b ) / 255;
	return $l > 0.6 ? '#1f2937' : '#ffffff';
}

/**
 * Catégories d'un événement, triées par ordre de priorité (la première donne la couleur).
 *
 * @return WP_Term[]
 */
function pcal_get_event_terms( $post_id ) {
	$terms = get_the_terms( $post_id, PCAL_TAXONOMY );
	if ( ! $terms || is_wp_error( $terms ) ) {
		return array();
	}
	usort(
		$terms,
		function ( $a, $b ) {
			$pa = (int) get_term_meta( $a->term_id, 'pcal_priority', true );
			$pb = (int) get_term_meta( $b->term_id, 'pcal_priority', true );
			return $pa === $pb ? strcmp( $a->name, $b->name ) : $pa - $pb;
		}
	);
	return $terms;
}

/**
 * Couleurs (fond, texte) d'une catégorie.
 *
 * @return array{bg:string,text:string}
 */
function pcal_term_colors( $term_id ) {
	$settings = PCAL_Settings::get();
	$bg       = pcal_sanitize_color( get_term_meta( $term_id, 'pcal_color', true ), $settings['default_color'] );
	$text     = pcal_sanitize_color( get_term_meta( $term_id, 'pcal_text_color', true ), '' );
	return array(
		'bg'   => $bg,
		'text' => $text ? $text : pcal_contrast_color( $bg ),
	);
}

/**
 * Données d'un événement prêtes pour l'affichage (REST et shortcodes).
 * Les dates sont en heure locale du site, sans décalage, pour que tous les visiteurs voient l'heure du site.
 */
function pcal_get_event_data( $post ) {
	$post     = get_post( $post );
	$settings = PCAL_Settings::get();
	$tz       = wp_timezone();
	$start_ts = (int) get_post_meta( $post->ID, '_pcal_start', true );
	$end_ts   = (int) get_post_meta( $post->ID, '_pcal_end', true );
	$all_day  = (bool) get_post_meta( $post->ID, '_pcal_all_day', true );
	if ( $end_ts < $start_ts ) {
		$end_ts = $start_ts;
	}

	$start = ( new DateTimeImmutable( '@' . $start_ts ) )->setTimezone( $tz );
	$end   = ( new DateTimeImmutable( '@' . $end_ts ) )->setTimezone( $tz );

	$categories = array();
	foreach ( pcal_get_event_terms( $post->ID ) as $term ) {
		$colors       = pcal_term_colors( $term->term_id );
		$categories[] = array(
			'id'        => $term->term_id,
			'name'      => $term->name,
			'slug'      => $term->slug,
			'color'     => $colors['bg'],
			'textColor' => $colors['text'],
		);
	}

	$bg   = $categories ? $categories[0]['color'] : $settings['default_color'];
	$text = $categories ? $categories[0]['textColor'] : pcal_sanitize_color( $settings['default_text_color'], pcal_contrast_color( $bg ) );

	$description = (string) $post->post_content;
	$description = '' !== trim( $description ) ? wp_kses_post( wpautop( $description ) ) : '';

	return array(
		'id'              => $post->ID,
		'title'           => html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ),
		'start'           => $all_day ? $start->format( 'Y-m-d' ) : $start->format( 'Y-m-d\TH:i:s' ),
		'end'             => $all_day ? $end->format( 'Y-m-d' ) : $end->format( 'Y-m-d\TH:i:s' ),
		'allDay'          => $all_day,
		'backgroundColor' => $bg,
		'borderColor'     => $bg,
		'textColor'       => $text,
		'extendedProps'   => array(
			'location'    => (string) get_post_meta( $post->ID, '_pcal_location', true ),
			'url'         => esc_url_raw( (string) get_post_meta( $post->ID, '_pcal_url', true ) ),
			'description' => $description,
			'categories'  => $categories,
			'permalink'   => $settings['public_pages'] ? get_permalink( $post ) : '',
			'uid'         => md5( (string) get_post_meta( $post->ID, '_pcal_key', true ) . '|' . $post->ID ) . '@' . wp_parse_url( home_url(), PHP_URL_HOST ), // Identifiant Outlook non exposé.
		),
	);
}

/**
 * Texte lisible de la date d'un événement, par ex. « 7 décembre de 09:00 à 12:00 ».
 */
function pcal_format_event_when( $post_id ) {
	$tz       = wp_timezone();
	$start_ts = (int) get_post_meta( $post_id, '_pcal_start', true );
	$end_ts   = (int) get_post_meta( $post_id, '_pcal_end', true );
	$all_day  = (bool) get_post_meta( $post_id, '_pcal_all_day', true );
	$tf       = PCAL_Settings::get()['time_format'];

	$start_day = wp_date( 'j F Y', $start_ts, $tz );
	if ( $all_day ) {
		$last_day = wp_date( 'j F Y', max( $start_ts, $end_ts - 1 ), $tz );
		return $last_day === $start_day
			? sprintf( __( '%s (toute la journée)', 'calendrier-maison' ), $start_day )
			: sprintf( __( 'Du %1$s au %2$s', 'calendrier-maison' ), $start_day, $last_day );
	}
	$end_day = wp_date( 'j F Y', $end_ts, $tz );
	if ( $end_day === $start_day ) {
		return sprintf(
			/* translators: 1: date, 2: heure de début, 3: heure de fin */
			__( '%1$s de %2$s à %3$s', 'calendrier-maison' ),
			$start_day,
			wp_date( $tf, $start_ts, $tz ),
			wp_date( $tf, $end_ts, $tz )
		);
	}
	return sprintf(
		__( 'Du %1$s à %2$s au %3$s à %4$s', 'calendrier-maison' ),
		$start_day,
		wp_date( $tf, $start_ts, $tz ),
		$end_day,
		wp_date( $tf, $end_ts, $tz )
	);
}

/**
 * Vide le cache de page (WP Fastest Cache et quelques autres extensions courantes).
 */
function pcal_purge_page_cache() {
	if ( function_exists( 'wpfc_clear_all_cache' ) ) {
		wpfc_clear_all_cache( true );
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
	}
	do_action( 'litespeed_purge_all' );
	do_action( 'pcal_purge_page_cache' );
}
