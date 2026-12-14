<?php
/**
 * Page « Réglages » et accès aux options.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Settings {

	const OPTION = 'pcal_settings';
	const PAGE   = 'pcal-settings';

	/** @var array|null */
	private static $cache = null;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'after_update' ), 10, 2 );
		add_action(
			'add_option_' . self::OPTION,
			function ( $name, $value ) {
				self::after_update( self::defaults(), $value );
			},
			10,
			2
		);
		add_action( 'admin_post_pcal_tool', array( __CLASS__, 'handle_tool' ) );
		add_action( 'admin_notices', array( __CLASS__, 'tool_notice' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite' ), 99 );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 100 );
	}

	public static function defaults() {
		return array(
			// Affichage.
			'default_view'       => 'month',
			'first_day'          => 1,
			'time_format'        => 'H:i',
			'default_color'      => '#dde1e4',
			'default_text_color' => '',
			'accent_color'       => '#4caf50',
			'text_size'          => 'normal',
			'max_width'          => 0,
			'cell_height'        => 130,
			'slot_min'           => '07:00',
			'slot_max'           => '21:00',
			'show_weekends'      => 1,
			'mobile_breakpoint'  => 768,
			'mobile_dots'        => 'accent',
			'show_legend'        => 1,
			'show_filters'       => 1,
			'popup_ics_button'   => 1,
			'public_pages'       => 0,
			// Import et synchro.
			'past_months'        => 6,
			'future_months'      => 12,
			'sync_interval'      => 'hourly',
			'delete_missing'     => 1,
			'skip_private'       => 1,
			'skip_busy'          => 1,
			'exclude_keywords'   => '',
			'keyword_scope'      => 'title',
			'default_category'   => 0,
			'purge_cache'        => 1,
			// Avancé.
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Tailles de texte proposées et leur coefficient.
	 */
	public static function text_sizes() {
		return array(
			'small'  => array( __( 'Petite', 'calendrier-maison' ), 0.9 ),
			'normal' => array( __( 'Normale', 'calendrier-maison' ), 1 ),
			'large'  => array( __( 'Grande', 'calendrier-maison' ), 1.15 ),
			'xlarge' => array( __( 'Très grande', 'calendrier-maison' ), 1.3 ),
		);
	}

	public static function get() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	public static function flush_cache() {
		self::$cache = null;
	}

	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . PCAL_POST_TYPE,
			__( 'Réglages du calendrier', 'calendrier-maison' ),
			__( 'Réglages', 'calendrier-maison' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting(
			'pcal_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function sanitize( $input ) {
		$d   = self::defaults();
		$in  = is_array( $input ) ? $input : array();
		$out = array();

		$out['default_view']       = in_array( $in['default_view'] ?? '', array( 'month', 'week', 'list' ), true ) ? $in['default_view'] : $d['default_view'];
		$out['first_day']          = min( 6, max( 0, (int) ( $in['first_day'] ?? 1 ) ) );
		$out['time_format']        = in_array( $in['time_format'] ?? '', array( 'H:i', 'G\hi', 'g:i a' ), true ) ? $in['time_format'] : $d['time_format'];
		$out['default_color']      = pcal_sanitize_color( $in['default_color'] ?? '', $d['default_color'] );
		$out['default_text_color'] = pcal_sanitize_color( $in['default_text_color'] ?? '', '' );
		$out['accent_color']       = pcal_sanitize_color( $in['accent_color'] ?? '', $d['accent_color'] );
		$out['slot_min']           = preg_match( '/^\d{2}:\d{2}$/', $in['slot_min'] ?? '' ) ? $in['slot_min'] : $d['slot_min'];
		$out['slot_max']           = preg_match( '/^\d{2}:\d{2}$/', $in['slot_max'] ?? '' ) ? $in['slot_max'] : $d['slot_max'];
		$out['text_size']          = array_key_exists( $in['text_size'] ?? '', self::text_sizes() ) ? $in['text_size'] : $d['text_size'];
		$out['max_width']          = min( 3000, max( 0, (int) ( $in['max_width'] ?? 0 ) ) );
		$out['cell_height']        = min( 400, max( 60, (int) ( $in['cell_height'] ?? 130 ) ) );
		$out['mobile_breakpoint']  = min( 1400, max( 0, (int) ( $in['mobile_breakpoint'] ?? 768 ) ) );
		$out['mobile_dots']        = in_array( $in['mobile_dots'] ?? '', array( 'accent', 'category' ), true ) ? $in['mobile_dots'] : $d['mobile_dots'];
		$out['past_months']        = min( 120, max( 0, (int) ( $in['past_months'] ?? 6 ) ) );
		$out['future_months']      = min( 60, max( 1, (int) ( $in['future_months'] ?? 12 ) ) );
		$out['sync_interval']      = array_key_exists( $in['sync_interval'] ?? '', PCAL_Sources::intervals() ) ? $in['sync_interval'] : $d['sync_interval'];
		$out['exclude_keywords']   = sanitize_textarea_field( $in['exclude_keywords'] ?? '' );
		$out['keyword_scope']      = in_array( $in['keyword_scope'] ?? '', array( 'title', 'title_description' ), true ) ? $in['keyword_scope'] : $d['keyword_scope'];
		$out['default_category']   = absint( $in['default_category'] ?? 0 );

		foreach ( array( 'show_weekends', 'show_legend', 'show_filters', 'popup_ics_button', 'public_pages', 'delete_missing', 'skip_private', 'skip_busy', 'purge_cache', 'delete_on_uninstall' ) as $key ) {
			$out[ $key ] = empty( $in[ $key ] ) ? 0 : 1;
		}

		if ( strcmp( $out['slot_min'], $out['slot_max'] ) >= 0 ) {
			$out['slot_min'] = $d['slot_min'];
			$out['slot_max'] = $d['slot_max'];
		}
		return $out;
	}

	public static function after_update( $old, $new ) {
		self::flush_cache();
		$old = is_array( $old ) ? $old : array();
		if ( ( $old['public_pages'] ?? 0 ) !== ( $new['public_pages'] ?? 0 ) ) {
			update_option( 'pcal_flush_rewrite', 1 );
		}
		if ( ( $old['sync_interval'] ?? '' ) !== ( $new['sync_interval'] ?? '' ) ) {
			PCAL_Sources::reschedule();
		}
		pcal_bump_cache_version();
	}

	/**
	 * Tâches à lancer une fois après une mise à jour de l'extension.
	 */
	public static function maybe_upgrade() {
		$installed = (string) get_option( 'pcal_db_version', '1.0.0' );
		if ( version_compare( $installed, PCAL_VERSION, '>=' ) ) {
			return;
		}
		update_option( 'pcal_db_version', PCAL_VERSION, true );
		// Site déjà configuré avant l'assistant : pas besoin de l'afficher.
		if ( ! get_option( 'pcal_setup_done' ) && ( wp_count_posts( PCAL_POST_TYPE )->publish > 0 || PCAL_Sources::all() ) ) {
			update_option( 'pcal_setup_done', 1 );
		}
		if ( version_compare( $installed, '1.1.0', '<' ) && self::get()['skip_busy'] ) {
			PCAL_Importer::cleanup_busy();
		}
		pcal_bump_cache_version();
	}

	public static function maybe_flush_rewrite() {
		if ( get_option( 'pcal_flush_rewrite' ) ) {
			delete_option( 'pcal_flush_rewrite' );
			flush_rewrite_rules();
		}
	}

	/* ---------- Rendu ---------- */

	private static function field_name( $key ) {
		return self::OPTION . '[' . $key . ']';
	}

	/**
	 * Interrupteur on/off (case à cocher stylée).
	 */
	private static function toggle( $key, $label, $help = '' ) {
		$s  = self::get();
		$id = 'pcal-' . $key;
		?>
		<div class="pcal-row">
			<div class="pcal-row-text">
				<label for="<?php echo esc_attr( $id ); ?>" class="pcal-row-label"><?php echo esc_html( $label ); ?></label>
				<?php if ( $help ) : ?><span class="pcal-row-help"><?php echo esc_html( $help ); ?></span><?php endif; ?>
			</div>
			<span class="pcal-switch">
				<input type="hidden" name="<?php echo esc_attr( self::field_name( $key ) ); ?>" value="0">
				<input type="checkbox" role="switch" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::field_name( $key ) ); ?>" value="1" data-preview="<?php echo esc_attr( $key ); ?>" <?php checked( ! empty( $s[ $key ] ) ); ?>>
				<span class="pcal-switch-track" aria-hidden="true"></span>
			</span>
		</div>
		<?php
	}

	private static function select( $key, $options, $id = '' ) {
		$s = self::get();
		printf( '<select id="%s" name="%s" data-preview="%s">', esc_attr( $id ? $id : 'pcal-' . $key ), esc_attr( self::field_name( $key ) ), esc_attr( $key ) );
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( (string) $s[ $key ], (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	private static function color( $key, $placeholder = '' ) {
		$s = self::get();
		printf(
			'<input type="text" id="pcal-%1$s" class="pcal-color-field" name="%2$s" value="%3$s" data-default-color="%4$s" data-preview="%1$s">',
			esc_attr( $key ),
			esc_attr( self::field_name( $key ) ),
			esc_attr( $s[ $key ] ),
			esc_attr( $placeholder )
		);
	}

	private static function number( $key, $min, $max, $suffix = '' ) {
		$s = self::get();
		printf(
			'<span class="pcal-input-suffix"><input type="number" id="pcal-%1$s" name="%2$s" value="%3$d" min="%4$d" max="%5$d" data-preview="%1$s"><span>%6$s</span></span>',
			esc_attr( $key ),
			esc_attr( self::field_name( $key ) ),
			(int) $s[ $key ],
			(int) $min,
			(int) $max,
			esc_html( $suffix )
		);
	}

	/**
	 * Champ avec libellé et aide, dans une grille.
	 */
	private static function field( $key, $label, $control, $help = '' ) {
		echo '<div class="pcal-field"><label class="pcal-field-label" for="pcal-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
		$control();
		if ( $help ) {
			echo '<p class="pcal-field-help">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}

	private static function card_open( $title, $intro = '' ) {
		echo '<section class="pcal-card2"><h2>' . esc_html( $title ) . '</h2>';
		if ( $intro ) {
			echo '<p class="pcal-card-intro">' . esc_html( $intro ) . '</p>';
		}
	}

	private static function tool_button( $tool, $label, $class = 'button', $confirm = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo $confirm ? 'onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');"' : ''; ?>>
			<?php wp_nonce_field( 'pcal_tool' ); ?>
			<input type="hidden" name="action" value="pcal_tool">
			<input type="hidden" name="tool" value="<?php echo esc_attr( $tool ); ?>">
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Catégories pour l'aperçu (nom et couleur).
	 */
	private static function preview_categories() {
		$terms = get_terms( array( 'taxonomy' => PCAL_TAXONOMY, 'hide_empty' => false, 'number' => 4 ) );
		$out   = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$c     = pcal_term_colors( $t->term_id );
				$out[] = array( $t->name, $c['bg'], $c['text'] );
			}
		}
		if ( ! $out ) {
			$out = array( array( __( 'Formation', 'calendrier-maison' ), '#dde1e4', '#1f2937' ), array( __( 'Pratique libre', 'calendrier-maison' ), '#a9b9d9', '#1f2937' ) );
		}
		return $out;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s        = self::get();
		$terms    = get_terms( array( 'taxonomy' => PCAL_TAXONOMY, 'hide_empty' => false ) );
		$cat_opts = array( 0 => __( '— Aucune —', 'calendrier-maison' ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$cat_opts[ $t->term_id ] = $t->name;
			}
		}
		$days  = array( 1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche' );
		$sizes = self::text_sizes();
		$tabs  = array(
			'affichage' => __( 'Affichage', 'calendrier-maison' ),
			'couleurs'  => __( 'Couleurs', 'calendrier-maison' ),
			'import'    => __( 'Import et synchro', 'calendrier-maison' ),
			'avance'    => __( 'Avancé', 'calendrier-maison' ),
			'outils'    => __( 'Outils', 'calendrier-maison' ),
		);
		$cats  = self::preview_categories();
		?>
		<div class="wrap pcal-settings" style="--pcal-admin-accent:<?php echo esc_attr( $s['accent_color'] ); ?>">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Réglages PluginCalendar', 'calendrier-maison' ); ?></h1>
			<?php settings_errors(); ?>

			<form method="post" action="options.php" id="pcal-settings-form">
				<?php settings_fields( 'pcal_settings_group' ); ?>

				<header class="pcal-header">
					<div class="pcal-brand">
						<span class="pcal-logo" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8"><rect x="3" y="4.5" width="18" height="16" rx="2"/><path d="M3 9h18M8 2.5v4M16 2.5v4"/></svg></span>
						<div>
							<p class="pcal-brand-name">PluginCalendar</p>
							<p class="pcal-brand-sub"><?php esc_html_e( 'Réglages du calendrier', 'calendrier-maison' ); ?></p>
						</div>
					</div>
					<div class="pcal-header-actions">
						<a class="pcal-link" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . PCAL_Setup::PAGE ) ); ?>"><?php esc_html_e( "Relancer l'assistant", 'calendrier-maison' ); ?></a>
						<span class="pcal-dirty" hidden><?php esc_html_e( 'Modifications non enregistrées', 'calendrier-maison' ); ?></span>
						<button type="submit" class="pcal-btn-primary"><?php esc_html_e( 'Enregistrer', 'calendrier-maison' ); ?></button>
					</div>
				</header>

				<div class="pcal-shortcode-bar">
					<span><?php esc_html_e( 'Code à coller dans un widget « Code court » Elementor :', 'calendrier-maison' ); ?></span>
					<code id="pcal-sc">[calendrier]</code>
					<button type="button" class="button pcal-copy" data-copy="#pcal-sc"><?php esc_html_e( 'Copier', 'calendrier-maison' ); ?></button>
					<details class="pcal-sc-more"><summary><?php esc_html_e( 'Autres options', 'calendrier-maison' ); ?></summary>
						<p><code>[calendrier categories="formation,pratique-libre" vue="semaine" taille="grande" largeur="1400" legende="non"]</code></p>
						<p><code>[prochains_evenements nombre="5"]</code> — <?php esc_html_e( 'liste des prochains événements', 'calendrier-maison' ); ?></p>
					</details>
				</div>

				<nav class="pcal-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Sections des réglages', 'calendrier-maison' ); ?>">
					<?php $first = true; foreach ( $tabs as $id => $label ) : ?>
						<button type="button" role="tab" id="pcal-tab-<?php echo esc_attr( $id ); ?>" aria-controls="pcal-panel-<?php echo esc_attr( $id ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" data-tab="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></button>
					<?php $first = false; endforeach; ?>
				</nav>

				<div class="pcal-layout">
					<div class="pcal-main">

						<div class="pcal-panel" role="tabpanel" id="pcal-panel-affichage" aria-labelledby="pcal-tab-affichage">
							<?php self::card_open( __( 'Taille et mise en page', 'calendrier-maison' ), __( 'Ajustez la taille du calendrier sur la page.', 'calendrier-maison' ) ); ?>
								<div class="pcal-field">
									<span class="pcal-field-label" id="pcal-size-label"><?php esc_html_e( 'Taille du texte', 'calendrier-maison' ); ?></span>
									<div class="pcal-segmented" role="radiogroup" aria-labelledby="pcal-size-label">
										<?php foreach ( $sizes as $k => $v ) : ?>
											<label><input type="radio" name="<?php echo esc_attr( self::field_name( 'text_size' ) ); ?>" value="<?php echo esc_attr( $k ); ?>" data-preview="text_size" data-scale="<?php echo esc_attr( (string) $v[1] ); ?>" <?php checked( $s['text_size'], $k ); ?>><span><?php echo esc_html( $v[0] ); ?></span></label>
										<?php endforeach; ?>
									</div>
								</div>
								<div class="pcal-grid2">
									<?php
									self::field( 'cell_height', __( 'Hauteur des cases (vue mois)', 'calendrier-maison' ), function () { self::number( 'cell_height', 60, 400, 'px' ); } );
									self::field( 'max_width', __( 'Largeur maximale', 'calendrier-maison' ), function () { self::number( 'max_width', 0, 3000, 'px' ); }, __( '0 = toute la largeur disponible.', 'calendrier-maison' ) );
									self::field( 'default_view', __( 'Vue par défaut', 'calendrier-maison' ), function () { self::select( 'default_view', array( 'month' => 'Mois', 'week' => 'Semaine', 'list' => 'Liste' ) ); } );
									self::field( 'first_day', __( 'Premier jour de la semaine', 'calendrier-maison' ), function () use ( $days ) { self::select( 'first_day', $days ); } );
									self::field( 'time_format', __( 'Format des heures', 'calendrier-maison' ), function () { self::select( 'time_format', array( 'H:i' => '09:00', 'G\hi' => '9h00', 'g:i a' => '9:00 am' ) ); } );
									?>
									<div class="pcal-field">
										<label class="pcal-field-label" for="pcal-slot_min"><?php esc_html_e( 'Heures de la vue semaine', 'calendrier-maison' ); ?></label>
										<span class="pcal-inline">
											<input type="time" id="pcal-slot_min" name="<?php echo esc_attr( self::field_name( 'slot_min' ) ); ?>" value="<?php echo esc_attr( $s['slot_min'] ); ?>" aria-label="<?php esc_attr_e( 'Début', 'calendrier-maison' ); ?>">
											<span>→</span>
											<input type="time" name="<?php echo esc_attr( self::field_name( 'slot_max' ) ); ?>" value="<?php echo esc_attr( $s['slot_max'] ); ?>" aria-label="<?php esc_attr_e( 'Fin', 'calendrier-maison' ); ?>">
										</span>
									</div>
								</div>
								<p class="pcal-field-help"><?php esc_html_e( "Le calendrier prend la largeur de son conteneur : s'il paraît étroit, passez aussi la section Elementor en « Pleine largeur ».", 'calendrier-maison' ); ?></p>
							</section>

							<?php self::card_open( __( "Options d'affichage", 'calendrier-maison' ) ); ?>
								<?php
								self::toggle( 'show_legend', __( 'Légende des catégories', 'calendrier-maison' ), __( 'Pastilles cliquables pour filtrer le calendrier', 'calendrier-maison' ) );
								self::toggle( 'popup_ics_button', __( 'Bouton « Ajouter à mon agenda »', 'calendrier-maison' ), __( "Dans la popup d'un événement", 'calendrier-maison' ) );
								self::toggle( 'show_weekends', __( 'Samedi et dimanche', 'calendrier-maison' ), __( 'Afficher les week-ends', 'calendrier-maison' ) );
								self::toggle( 'public_pages', __( 'Page publique par événement', 'calendrier-maison' ), __( "Ajoute un lien « Voir l'événement » dans la popup", 'calendrier-maison' ) );
								?>
							</section>

							<?php self::card_open( __( 'Mobile', 'calendrier-maison' ) ); ?>
								<div class="pcal-grid2">
									<?php
									self::field( 'mobile_breakpoint', __( 'Affichage mobile en dessous de', 'calendrier-maison' ), function () { self::number( 'mobile_breakpoint', 0, 1400, 'px' ); }, __( '0 = jamais.', 'calendrier-maison' ) );
									self::field( 'mobile_dots', __( 'Couleur des points', 'calendrier-maison' ), function () { self::select( 'mobile_dots', array( 'accent' => "Couleur d'accent", 'category' => 'Couleur de la catégorie' ) ); } );
									?>
								</div>
							</section>
						</div>

						<div class="pcal-panel" role="tabpanel" id="pcal-panel-couleurs" aria-labelledby="pcal-tab-couleurs" hidden>
							<?php self::card_open( __( 'Couleurs', 'calendrier-maison' ), __( 'Les couleurs de chaque catégorie se règlent dans PluginCalendar › Catégories.', 'calendrier-maison' ) ); ?>
								<div class="pcal-grid2">
									<?php
									self::field( 'accent_color', __( "Couleur d'accent", 'calendrier-maison' ), function () { self::color( 'accent_color', '#4caf50' ); }, __( 'Jour courant, jour sélectionné, boutons.', 'calendrier-maison' ) );
									self::field( 'default_color', __( 'Événements sans catégorie', 'calendrier-maison' ), function () { self::color( 'default_color', '#dde1e4' ); } );
									self::field( 'default_text_color', __( 'Texte des événements sans catégorie', 'calendrier-maison' ), function () { self::color( 'default_text_color' ); }, __( 'Vide = contraste automatique.', 'calendrier-maison' ) );
									?>
								</div>
								<p><a class="button" href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=' . PCAL_TAXONOMY . '&post_type=' . PCAL_POST_TYPE ) ); ?>"><?php esc_html_e( 'Gérer les catégories', 'calendrier-maison' ); ?></a></p>
							</section>
						</div>

						<div class="pcal-panel" role="tabpanel" id="pcal-panel-import" aria-labelledby="pcal-tab-import" hidden>
							<?php self::card_open( __( 'Synchronisation', 'calendrier-maison' ) ); ?>
								<div class="pcal-grid2">
									<?php
									self::field( 'sync_interval', __( 'Fréquence de synchro des liens Outlook', 'calendrier-maison' ), function () { self::select( 'sync_interval', PCAL_Sources::intervals() ); } );
									self::field( 'past_months', __( 'Mois passés importés', 'calendrier-maison' ), function () { self::number( 'past_months', 0, 120, __( 'mois', 'calendrier-maison' ) ); } );
									self::field( 'future_months', __( 'Mois à venir importés', 'calendrier-maison' ), function () { self::number( 'future_months', 1, 60, __( 'mois', 'calendrier-maison' ) ); }, __( 'Les événements récurrents sont dépliés sur cette période.', 'calendrier-maison' ) );
									?>
								</div>
								<p><a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . PCAL_Admin_Import::PAGE ) ); ?>"><?php esc_html_e( 'Gérer les sources et importer', 'calendrier-maison' ); ?></a></p>
							</section>
							<?php self::card_open( __( 'Classement automatique', 'calendrier-maison' ) ); ?>
								<div class="pcal-grid2">
									<?php
									self::field( 'default_category', __( 'Catégorie par défaut', 'calendrier-maison' ), function () use ( $cat_opts ) { self::select( 'default_category', $cat_opts ); }, __( 'Quand aucun mot-clé ne correspond.', 'calendrier-maison' ) );
									self::field( 'keyword_scope', __( 'Chercher les mots-clés', 'calendrier-maison' ), function () { self::select( 'keyword_scope', array( 'title' => 'Dans le titre', 'title_description' => 'Dans le titre et la description' ) ); } );
									?>
								</div>
								<div class="pcal-field">
									<label class="pcal-field-label" for="pcal-exclude_keywords"><?php esc_html_e( 'Exclure les événements dont le titre contient', 'calendrier-maison' ); ?></label>
									<textarea id="pcal-exclude_keywords" name="<?php echo esc_attr( self::field_name( 'exclude_keywords' ) ); ?>" rows="2" placeholder="Annulé, Interne"><?php echo esc_textarea( $s['exclude_keywords'] ); ?></textarea>
								</div>
							</section>
							<?php self::card_open( __( 'Filtres', 'calendrier-maison' ) ); ?>
								<?php
								self::toggle( 'skip_busy', __( 'Ignorer les créneaux sans détails', 'calendrier-maison' ), __( '« Provisoire », « Occupé », « Absent »…', 'calendrier-maison' ) );
								self::toggle( 'skip_private', __( 'Ignorer les événements privés', 'calendrier-maison' ), __( 'Marqués « Privé » dans Outlook', 'calendrier-maison' ) );
								self::toggle( 'delete_missing', __( 'Retirer ce qui est supprimé dans Outlook', 'calendrier-maison' ), __( 'Mis à la corbeille à la synchro suivante', 'calendrier-maison' ) );
								self::toggle( 'purge_cache', __( 'Vider le cache du site après un import', 'calendrier-maison' ), __( 'WP Fastest Cache et autres', 'calendrier-maison' ) );
								?>
							</section>
						</div>

						<div class="pcal-panel" role="tabpanel" id="pcal-panel-avance" aria-labelledby="pcal-tab-avance" hidden>
							<?php self::card_open( __( 'Désinstallation', 'calendrier-maison' ) ); ?>
								<?php self::toggle( 'delete_on_uninstall', __( "Effacer toutes les données si l'extension est supprimée", 'calendrier-maison' ), __( 'Événements, catégories et réglages. Désactivé = vos données sont conservées.', 'calendrier-maison' ) ); ?>
							</section>
						</div>
					</div>

					<aside class="pcal-preview" aria-label="<?php esc_attr_e( 'Aperçu', 'calendrier-maison' ); ?>">
						<div class="pcal-preview-head">
							<h2><?php esc_html_e( 'Aperçu en direct', 'calendrier-maison' ); ?></h2>
							<span><?php echo esc_html( ucfirst( wp_date( 'F Y' ) ) ); ?></span>
						</div>
						<div class="pcal-preview-cal" id="pcal-preview" data-scale="<?php echo esc_attr( (string) ( $sizes[ $s['text_size'] ][1] ?? 1 ) ); ?>">
							<div class="pcal-pv-wd" aria-hidden="true"><span>L</span><span>M</span><span>M</span><span>J</span><span>V</span><span class="pcal-we">S</span><span class="pcal-we">D</span></div>
							<div class="pcal-pv-grid">
								<?php
								$today = (int) wp_date( 'j' );
								$plan  = array( 2 => 0, 4 => 1, 9 => 0, 11 => 1, 16 => 0, 18 => 1, 23 => 0 );
								for ( $i = 1; $i <= 28; $i++ ) {
									$we  = in_array( $i % 7, array( 6, 0 ), true );
									$cls = 'pcal-pv-day' . ( $we ? ' pcal-we' : '' ) . ( $i === min( $today, 28 ) ? ' is-today' : '' );
									echo '<div class="' . esc_attr( $cls ) . '"><span class="pcal-pv-n">' . (int) $i . '</span>';
									if ( isset( $plan[ $i ] ) ) {
										$c = $cats[ $plan[ $i ] % count( $cats ) ];
										echo '<span class="pcal-pv-ev" style="background:' . esc_attr( $c[1] ) . ';color:' . esc_attr( $c[2] ) . '">' . esc_html( $c[0] ) . '</span>';
									}
									if ( 13 === $i ) {
										echo '<span class="pcal-pv-ev pcal-pv-nocat">' . esc_html__( 'Sans catégorie', 'calendrier-maison' ) . '</span>';
									}
									echo '</div>';
								}
								?>
							</div>
							<div class="pcal-pv-legend">
								<?php foreach ( $cats as $c ) : ?>
									<span><i style="background:<?php echo esc_attr( $c[1] ); ?>"></i><?php echo esc_html( $c[0] ); ?></span>
								<?php endforeach; ?>
							</div>
						</div>
						<p class="pcal-preview-note"><?php esc_html_e( "L'aperçu suit vos réglages avant l'enregistrement.", 'calendrier-maison' ); ?></p>
					</aside>
				</div>
			</form>

			<div class="pcal-panel pcal-tools-panel" role="tabpanel" id="pcal-panel-outils" aria-labelledby="pcal-tab-outils" hidden>
				<section class="pcal-card2">
					<h2><?php esc_html_e( 'Outils', 'calendrier-maison' ); ?></h2>
					<div class="pcal-tool">
						<div><strong><?php esc_html_e( 'Réappliquer les mots-clés', 'calendrier-maison' ); ?></strong><p><?php esc_html_e( 'Recalcule la catégorie de tous les événements non protégés, après avoir ajouté un mot-clé.', 'calendrier-maison' ); ?></p></div>
						<?php self::tool_button( 'recategorize', __( 'Lancer', 'calendrier-maison' ) ); ?>
					</div>
					<div class="pcal-tool">
						<div><strong><?php esc_html_e( 'Retirer les « Provisoire » / « Occupé »', 'calendrier-maison' ); ?></strong><p><?php esc_html_e( 'Met à la corbeille les créneaux sans détails déjà importés.', 'calendrier-maison' ); ?></p></div>
						<?php self::tool_button( 'cleanup_busy', __( 'Nettoyer', 'calendrier-maison' ) ); ?>
					</div>
					<div class="pcal-tool pcal-tool-danger">
						<div><strong><?php esc_html_e( 'Mettre à la corbeille les événements importés', 'calendrier-maison' ); ?></strong><p><?php esc_html_e( 'Les événements protégés sont gardés. Un nouvel import les fait revenir.', 'calendrier-maison' ); ?></p></div>
						<?php self::tool_button( 'trash_imported', __( 'Mettre à la corbeille', 'calendrier-maison' ), 'button pcal-btn-danger', __( 'Mettre à la corbeille tous les événements importés (hors événements protégés) ?', 'calendrier-maison' ) ); ?>
					</div>
				</section>
			</div>
		</div>
		<?php
	}

	public static function handle_tool() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'calendrier-maison' ) );
		}
		check_admin_referer( 'pcal_tool' );
		$tool = sanitize_key( $_POST['tool'] ?? '' );
		$msg  = '';
		if ( 'recategorize' === $tool ) {
			$n   = PCAL_Importer::recategorize_all();
			$msg = sprintf( _n( '%d événement recatégorisé.', '%d événements recatégorisés.', $n, 'calendrier-maison' ), $n );
		} elseif ( 'cleanup_busy' === $tool ) {
			$n   = PCAL_Importer::cleanup_busy();
			$msg = sprintf( _n( '%d créneau sans détails mis à la corbeille.', '%d créneaux sans détails mis à la corbeille.', $n, 'calendrier-maison' ), $n );
		} elseif ( 'trash_imported' === $tool ) {
			$n   = PCAL_Importer::trash_imported();
			$msg = sprintf( _n( '%d événement mis à la corbeille.', '%d événements mis à la corbeille.', $n, 'calendrier-maison' ), $n );
		}
		set_transient( 'pcal_tool_notice_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . self::PAGE . '#outils' ) );
		exit;
	}

	public static function tool_notice() {
		$key = 'pcal_tool_notice_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( $msg ) {
			delete_transient( $key );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}
}
