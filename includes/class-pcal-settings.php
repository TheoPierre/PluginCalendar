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

	private static function checkbox( $key, $label ) {
		$s = self::get();
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>',
			esc_attr( self::field_name( $key ) ),
			checked( ! empty( $s[ $key ] ), true, false ),
			esc_html( $label )
		);
	}

	private static function select( $key, $options ) {
		$s = self::get();
		echo '<select name="' . esc_attr( self::field_name( $key ) ) . '">';
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( (string) $s[ $key ], (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	private static function color( $key, $placeholder = '' ) {
		$s = self::get();
		printf(
			'<input type="text" class="pcal-color-field" name="%1$s" value="%2$s" data-default-color="%3$s">',
			esc_attr( self::field_name( $key ) ),
			esc_attr( $s[ $key ] ),
			esc_attr( $placeholder )
		);
	}

	private static function number( $key, $min, $max, $suffix = '' ) {
		$s = self::get();
		printf(
			'<input type="number" class="small-text" name="%1$s" value="%2$d" min="%3$d" max="%4$d"> %5$s',
			esc_attr( self::field_name( $key ) ),
			(int) $s[ $key ],
			(int) $min,
			(int) $max,
			esc_html( $suffix )
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = self::get();
		$terms     = get_terms( array( 'taxonomy' => PCAL_TAXONOMY, 'hide_empty' => false ) );
		$cat_opts  = array( 0 => __( '— Aucune —', 'calendrier-maison' ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$cat_opts[ $t->term_id ] = $t->name;
			}
		}
		$days = array( 1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche' );
		?>
		<div class="wrap pcal-admin">
			<h1><?php esc_html_e( 'Réglages du calendrier', 'calendrier-maison' ); ?></h1>

			<div class="pcal-card pcal-help">
				<strong><?php esc_html_e( 'Afficher le calendrier', 'calendrier-maison' ); ?></strong>
				<p><?php esc_html_e( 'Dans Elementor, ajoutez un widget « Code court » et collez :', 'calendrier-maison' ); ?> <code>[calendrier]</code></p>
				<p><?php esc_html_e( 'Options :', 'calendrier-maison' ); ?>
					<code>[calendrier categories="formation,pratique-libre" vue="mois|semaine|liste" legende="oui|non" filtres="oui|non"]</code>
					— <?php esc_html_e( 'Liste des prochains événements :', 'calendrier-maison' ); ?> <code>[prochains_evenements nombre="5"]</code>
				</p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( 'pcal_settings_group' ); ?>

				<h2><?php esc_html_e( 'Affichage', 'calendrier-maison' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'Vue par défaut', 'calendrier-maison' ); ?></th><td><?php self::select( 'default_view', array( 'month' => 'Mois', 'week' => 'Semaine', 'list' => 'Liste' ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Taille du calendrier', 'calendrier-maison' ); ?></th><td>
						<p><label><?php esc_html_e( 'Taille du texte :', 'calendrier-maison' ); ?>
						<?php self::select( 'text_size', array_map( function ( $v ) { return $v[0]; }, self::text_sizes() ) ); ?></label></p>
						<p><label><?php esc_html_e( 'Hauteur des cases (vue mois) :', 'calendrier-maison' ); ?> <?php self::number( 'cell_height', 60, 400, 'px' ); ?></label></p>
						<p><label><?php esc_html_e( 'Largeur maximale :', 'calendrier-maison' ); ?> <?php self::number( 'max_width', 0, 3000, __( 'px (0 = toute la largeur disponible, centré sinon)', 'calendrier-maison' ) ); ?></label></p>
						<p class="description"><?php esc_html_e( "Le calendrier prend toute la largeur de son conteneur. S'il paraît trop étroit, élargissez aussi la section Elementor (Mise en page › Largeur du contenu : Pleine largeur).", 'calendrier-maison' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'Premier jour de la semaine', 'calendrier-maison' ); ?></th><td><?php self::select( 'first_day', $days ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Format des heures', 'calendrier-maison' ); ?></th><td><?php self::select( 'time_format', array( 'H:i' => '09:00', 'G\hi' => '9h00', 'g:i a' => '9:00 am' ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Couleur des événements sans catégorie', 'calendrier-maison' ); ?></th><td><?php self::color( 'default_color', '#dde1e4' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Couleur du texte (sans catégorie)', 'calendrier-maison' ); ?></th><td><?php self::color( 'default_text_color' ); ?><p class="description"><?php esc_html_e( 'Laissez vide pour un contraste automatique.', 'calendrier-maison' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( "Couleur d'accent", 'calendrier-maison' ); ?></th><td><?php self::color( 'accent_color', '#4caf50' ); ?><p class="description"><?php esc_html_e( "Jour courant, jour sélectionné et points sur mobile.", 'calendrier-maison' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Plage horaire de la vue semaine', 'calendrier-maison' ); ?></th><td>
						<input type="time" name="<?php echo esc_attr( self::field_name( 'slot_min' ) ); ?>" value="<?php echo esc_attr( $s['slot_min'] ); ?>"> —
						<input type="time" name="<?php echo esc_attr( self::field_name( 'slot_max' ) ); ?>" value="<?php echo esc_attr( $s['slot_max'] ); ?>">
					</td></tr>
					<tr><th><?php esc_html_e( 'Options', 'calendrier-maison' ); ?></th><td>
						<?php self::checkbox( 'show_weekends', __( 'Afficher le samedi et le dimanche', 'calendrier-maison' ) ); ?><br>
						<?php self::checkbox( 'show_legend', __( 'Afficher la légende des catégories (cliquable pour filtrer)', 'calendrier-maison' ) ); ?><br>
						<?php self::checkbox( 'popup_ics_button', __( 'Bouton « Ajouter à mon agenda » dans la popup', 'calendrier-maison' ) ); ?><br>
						<?php self::checkbox( 'public_pages', __( "Créer une page publique pour chaque événement (lien « Voir l'événement » dans la popup)", 'calendrier-maison' ) ); ?>
					</td></tr>
					<tr><th><?php esc_html_e( 'Affichage mobile', 'calendrier-maison' ); ?></th><td>
						<?php
						/* translators: %s: champ numérique */
						self::number( 'mobile_breakpoint', 0, 1400, __( 'px : en dessous de cette largeur, affichage mobile (mini-calendrier + liste du jour). 0 = désactivé.', 'calendrier-maison' ) );
						?>
						<p><?php esc_html_e( 'Couleur des points :', 'calendrier-maison' ); ?> <?php self::select( 'mobile_dots', array( 'accent' => "Couleur d'accent (gris pour les jours passés)", 'category' => 'Couleur de la catégorie' ) ); ?></p>
					</td></tr>
				</table>

				<h2><?php esc_html_e( 'Import et synchronisation', 'calendrier-maison' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'Période importée', 'calendrier-maison' ); ?></th><td>
						<?php self::number( 'past_months', 0, 120, __( 'mois dans le passé', 'calendrier-maison' ) ); ?>
						&nbsp; <?php self::number( 'future_months', 1, 60, __( 'mois dans le futur', 'calendrier-maison' ) ); ?>
						<p class="description"><?php esc_html_e( "Les événements récurrents sont dépliés en occurrences sur cette période. Elle avance d'elle-même à chaque synchro.", 'calendrier-maison' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'Fréquence de synchro des URL', 'calendrier-maison' ); ?></th><td><?php self::select( 'sync_interval', PCAL_Sources::intervals() ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Catégorie par défaut', 'calendrier-maison' ); ?></th><td><?php self::select( 'default_category', $cat_opts ); ?><p class="description"><?php esc_html_e( "Utilisée quand aucun mot-clé ne correspond.", 'calendrier-maison' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Recherche des mots-clés', 'calendrier-maison' ); ?></th><td><?php self::select( 'keyword_scope', array( 'title' => 'Dans le titre seulement', 'title_description' => 'Dans le titre et la description' ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Exclure les événements dont le titre contient', 'calendrier-maison' ); ?></th><td>
						<textarea name="<?php echo esc_attr( self::field_name( 'exclude_keywords' ) ); ?>" rows="2" class="large-text" placeholder="Occupé, Annulé"><?php echo esc_textarea( $s['exclude_keywords'] ); ?></textarea>
					</td></tr>
					<tr><th><?php esc_html_e( 'Options', 'calendrier-maison' ); ?></th><td>
						<?php self::checkbox( 'delete_missing', __( 'Mettre à la corbeille les événements supprimés dans Outlook (synchro par URL)', 'calendrier-maison' ) ); ?><br>
						<?php self::checkbox( 'skip_private', __( 'Ignorer les événements marqués « Privé » dans Outlook', 'calendrier-maison' ) ); ?><br>
						<?php self::checkbox( 'skip_busy', __( 'Ignorer les créneaux sans détails (titre « Provisoire », « Occupé », « Absent »…)', 'calendrier-maison' ) ); ?><br>
						<?php self::checkbox( 'purge_cache', __( 'Vider le cache du site (WP Fastest Cache…) quand un import change des événements', 'calendrier-maison' ) ); ?>
					</td></tr>
				</table>

				<h2><?php esc_html_e( 'Avancé', 'calendrier-maison' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><?php esc_html_e( 'Désinstallation', 'calendrier-maison' ); ?></th><td><?php self::checkbox( 'delete_on_uninstall', __( "Supprimer tous les événements, catégories et réglages quand l'extension est supprimée", 'calendrier-maison' ) ); ?></td></tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Outils', 'calendrier-maison' ); ?></h2>
			<div class="pcal-card">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:12px">
					<?php wp_nonce_field( 'pcal_tool' ); ?>
					<input type="hidden" name="action" value="pcal_tool">
					<input type="hidden" name="tool" value="recategorize">
					<?php submit_button( __( 'Réappliquer les mots-clés à tous les événements', 'calendrier-maison' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:12px">
					<?php wp_nonce_field( 'pcal_tool' ); ?>
					<input type="hidden" name="action" value="pcal_tool">
					<input type="hidden" name="tool" value="cleanup_busy">
					<?php submit_button( __( 'Retirer les « Provisoire » / « Occupé »', 'calendrier-maison' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('<?php echo esc_js( __( 'Mettre à la corbeille tous les événements importés (hors événements protégés) ?', 'calendrier-maison' ) ); ?>');">
					<?php wp_nonce_field( 'pcal_tool' ); ?>
					<input type="hidden" name="action" value="pcal_tool">
					<input type="hidden" name="tool" value="trash_imported">
					<?php submit_button( __( 'Mettre à la corbeille les événements importés', 'calendrier-maison' ), 'delete', 'submit', false ); ?>
				</form>
				<p class="description"><?php esc_html_e( "« Réappliquer les mots-clés » recalcule les catégories de tous les événements non protégés, utile après avoir ajouté un mot-clé.", 'calendrier-maison' ); ?></p>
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
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . self::PAGE ) );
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
