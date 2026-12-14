<?php
/**
 * Type de contenu « Événements » et taxonomie « Catégories d'événements ».
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Post_Types {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'the_content', array( __CLASS__, 'single_content' ) );
		add_action( 'save_post_' . PCAL_POST_TYPE, 'pcal_bump_cache_version' );
		add_action( 'deleted_post', array( __CLASS__, 'maybe_bump' ) );
		add_action( 'trashed_post', array( __CLASS__, 'maybe_bump' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'maybe_bump' ) );
		foreach ( array( 'created_', 'edited_', 'delete_' ) as $prefix ) {
			add_action( $prefix . PCAL_TAXONOMY, 'pcal_bump_cache_version' );
		}
		add_filter( 'wpseo_sitemap_exclude_post_type', array( __CLASS__, 'yoast_exclude' ), 10, 2 );
	}

	public static function register() {
		$public = (bool) PCAL_Settings::get()['public_pages'];

		register_post_type(
			PCAL_POST_TYPE,
			array(
				'labels'              => array(
					'name'               => __( 'Événements', 'calendrier-maison' ),
					'singular_name'      => __( 'Événement', 'calendrier-maison' ),
					'menu_name'          => __( 'PluginCalendar', 'calendrier-maison' ),
					'all_items'          => __( 'Tous les événements', 'calendrier-maison' ),
					'add_new'            => __( 'Ajouter', 'calendrier-maison' ),
					'add_new_item'       => __( 'Ajouter un événement', 'calendrier-maison' ),
					'edit_item'          => __( "Modifier l'événement", 'calendrier-maison' ),
					'new_item'           => __( 'Nouvel événement', 'calendrier-maison' ),
					'view_item'          => __( "Voir l'événement", 'calendrier-maison' ),
					'search_items'       => __( 'Rechercher des événements', 'calendrier-maison' ),
					'not_found'          => __( 'Aucun événement trouvé.', 'calendrier-maison' ),
					'not_found_in_trash' => __( 'Aucun événement dans la corbeille.', 'calendrier-maison' ),
				),
				'public'              => $public,
				'publicly_queryable'  => $public,
				'exclude_from_search' => ! $public,
				'show_in_nav_menus'   => $public,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false, // Éditeur classique : plus simple pour les champs de date.
				'menu_icon'           => 'dashicons-calendar-alt',
				'menu_position'       => 26,
				'has_archive'         => false,
				'rewrite'             => array( 'slug' => 'evenement', 'with_front' => false ),
				'supports'            => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);

		register_taxonomy(
			PCAL_TAXONOMY,
			PCAL_POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Catégories', 'calendrier-maison' ),
					'singular_name' => __( 'Catégorie', 'calendrier-maison' ),
					'menu_name'     => __( 'Catégories', 'calendrier-maison' ),
					'all_items'     => __( 'Toutes les catégories', 'calendrier-maison' ),
					'edit_item'     => __( 'Modifier la catégorie', 'calendrier-maison' ),
					'add_new_item'  => __( 'Ajouter une catégorie', 'calendrier-maison' ),
					'new_item_name' => __( 'Nom de la nouvelle catégorie', 'calendrier-maison' ),
					'search_items'  => __( 'Rechercher des catégories', 'calendrier-maison' ),
					'not_found'     => __( 'Aucune catégorie.', 'calendrier-maison' ),
				),
				'public'            => false,
				'show_ui'           => true,
				'show_admin_column' => true,
				'show_in_rest'      => false,
				'hierarchical'      => true,
				'rewrite'           => false,
			)
		);

		$meta = array(
			'_pcal_start'    => 'integer',
			'_pcal_end'      => 'integer',
			'_pcal_all_day'  => 'boolean',
			'_pcal_location' => 'string',
			'_pcal_url'      => 'string',
			'_pcal_uid'      => 'string',
			'_pcal_key'      => 'string',
			'_pcal_source'   => 'string',
			'_pcal_hash'     => 'string',
			'_pcal_locked'   => 'boolean',
		);
		foreach ( $meta as $key => $type ) {
			register_post_meta(
				PCAL_POST_TYPE,
				$key,
				array(
					'type'          => $type,
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
	}

	public static function maybe_bump( $post_id ) {
		if ( PCAL_POST_TYPE === get_post_type( $post_id ) ) {
			pcal_bump_cache_version();
		}
	}

	/**
	 * Sur la page d'un événement, ajoute la date et le lieu au-dessus du contenu.
	 */
	public static function single_content( $content ) {
		if ( ! is_singular( PCAL_POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$id       = get_the_ID();
		$location = get_post_meta( $id, '_pcal_location', true );
		$url      = get_post_meta( $id, '_pcal_url', true );
		$html     = '<div class="pcal-single-meta">';
		$html    .= '<p class="pcal-single-when"><strong>' . esc_html__( 'Quand :', 'calendrier-maison' ) . '</strong> ' . esc_html( pcal_format_event_when( $id ) ) . '</p>';
		if ( $location ) {
			$html .= '<p class="pcal-single-where"><strong>' . esc_html__( 'Où :', 'calendrier-maison' ) . '</strong> ' . esc_html( $location ) . '</p>';
		}
		if ( $url ) {
			$html .= '<p class="pcal-single-link"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Plus d\'informations', 'calendrier-maison' ) . '</a></p>';
		}
		$html .= '</div>';
		return $html . $content;
	}

	public static function yoast_exclude( $excluded, $post_type ) {
		if ( PCAL_POST_TYPE === $post_type && ! PCAL_Settings::get()['public_pages'] ) {
			return true;
		}
		return $excluded;
	}
}
