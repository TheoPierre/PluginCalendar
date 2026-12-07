<?php
/**
 * Assistant de configuration en 4 étapes : catégories, source Outlook, apparence, intégration.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Setup {

	const PAGE = 'pcal-setup';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'admin_post_pcal_setup', array( __CLASS__, 'handle' ) );
	}

	public static function url( $step = 1 ) {
		return admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . self::PAGE . '&step=' . (int) $step );
	}

	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . PCAL_POST_TYPE,
			__( 'Assistant de configuration', 'calendrier-maison' ),
			__( 'Assistant', 'calendrier-maison' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Juste après l'activation, ouvre l'assistant une fois.
	 */
	public static function maybe_redirect() {
		if ( ! get_option( 'pcal_setup_redirect' ) ) {
			return;
		}
		delete_option( 'pcal_setup_redirect' );
		if ( wp_doing_ajax() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) || get_option( 'pcal_setup_done' ) ) {
			return;
		}
		wp_safe_redirect( self::url( 1 ) );
		exit;
	}

	private static function notice( $type, $text ) {
		set_transient( 'pcal_setup_notice_' . get_current_user_id(), array( $type, $text ), 120 );
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'calendrier-maison' ) );
		}
		check_admin_referer( 'pcal_setup' );
		$do   = sanitize_key( $_POST['do'] ?? '' );
		$next = 1;

		switch ( $do ) {
			case 'add_cat':
				$name = sanitize_text_field( wp_unslash( $_POST['pcal_name'] ?? '' ) );
				if ( '' === $name ) {
					self::notice( 'error', __( 'Donnez un nom à la catégorie.', 'calendrier-maison' ) );
					break;
				}
				$term = wp_insert_term( $name, PCAL_TAXONOMY );
				if ( is_wp_error( $term ) ) {
					self::notice( 'error', $term->get_error_message() );
					break;
				}
				update_term_meta( $term['term_id'], 'pcal_color', pcal_sanitize_color( wp_unslash( $_POST['pcal_color'] ?? '' ), '#a9b9d9' ) );
				update_term_meta( $term['term_id'], 'pcal_keywords', implode( ', ', pcal_parse_keywords( sanitize_textarea_field( wp_unslash( $_POST['pcal_keywords'] ?? '' ) ) ) ) );
				update_term_meta( $term['term_id'], 'pcal_priority', 10 );
				/* translators: %s: nom de la catégorie */
				self::notice( 'success', sprintf( __( 'Catégorie « %s » ajoutée.', 'calendrier-maison' ), $name ) );
				break;

			case 'appearance':
				$settings                 = PCAL_Settings::get();
				$settings['accent_color'] = wp_unslash( $_POST['accent_color'] ?? $settings['accent_color'] ); // Nettoyé par PCAL_Settings::sanitize().
				$settings['text_size']    = sanitize_key( $_POST['text_size'] ?? $settings['text_size'] );
				$settings['default_view'] = sanitize_key( $_POST['default_view'] ?? $settings['default_view'] );
				update_option( PCAL_Settings::OPTION, $settings );
				PCAL_Settings::flush_cache();
				$next = 4;
				break;

			case 'finish':
				update_option( 'pcal_setup_done', 1 );
				wp_safe_redirect( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . PCAL_Settings::PAGE ) );
				exit;
		}
		wp_safe_redirect( self::url( $next ) );
		exit;
	}

	private static function steps() {
		return array(
			1 => __( 'Catégories', 'calendrier-maison' ),
			2 => __( 'Source Outlook', 'calendrier-maison' ),
			3 => __( 'Apparence', 'calendrier-maison' ),
			4 => __( 'Intégrer à la page', 'calendrier-maison' ),
		);
	}

	private static function form_open( $do, $multipart = false ) {
		printf( '<form method="post" action="%s"%s>', esc_url( admin_url( 'admin-post.php' ) ), $multipart ? ' enctype="multipart/form-data"' : '' );
		wp_nonce_field( 'pcal_setup' );
		echo '<input type="hidden" name="action" value="pcal_setup"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
	}

	private static function nav( $step, $primary_label = '', $primary_is_submit = false ) {
		echo '<div class="pcal-wiz-nav">';
		echo $step > 1 ? '<a href="' . esc_url( self::url( $step - 1 ) ) . '">‹ ' . esc_html__( 'Retour', 'calendrier-maison' ) . '</a>' : '<span></span>';
		echo '<div class="pcal-wiz-nav-right">';
		if ( $step < 4 ) {
			echo '<a class="pcal-wiz-skip" href="' . esc_url( self::url( $step + 1 ) ) . '">' . esc_html__( 'Passer', 'calendrier-maison' ) . '</a>';
		}
		if ( $primary_label ) {
			if ( $primary_is_submit ) {
				echo '<button type="submit" class="pcal-btn-primary">' . esc_html( $primary_label ) . '</button>';
			} else {
				echo '<a class="pcal-btn-primary" href="' . esc_url( self::url( $step + 1 ) ) . '">' . esc_html( $primary_label ) . '</a>';
			}
		}
		echo '</div></div>';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$step  = min( 4, max( 1, (int) ( $_GET['step'] ?? 1 ) ) );
		$s     = PCAL_Settings::get();
		$key   = 'pcal_setup_notice_' . get_current_user_id();
		$note  = get_transient( $key );
		$inote = get_transient( 'pcal_import_notice_' . get_current_user_id() );
		if ( $note ) {
			delete_transient( $key );
		}
		if ( $inote ) {
			delete_transient( 'pcal_import_notice_' . get_current_user_id() );
			$note = $inote;
		}
		?>
		<div class="wrap pcal-wizard" style="--pcal-admin-accent:<?php echo esc_attr( $s['accent_color'] ); ?>">
			<div class="pcal-wiz-head">
				<p class="pcal-brand-sub">PluginCalendar</p>
				<h1><?php esc_html_e( 'Configurez votre calendrier en 4 étapes', 'calendrier-maison' ); ?></h1>
				<p class="pcal-brand-sub"><?php esc_html_e( 'Vous pourrez tout modifier plus tard dans les réglages.', 'calendrier-maison' ); ?></p>
			</div>
			<hr class="wp-header-end" style="display:none">

			<ol class="pcal-steps">
				<?php foreach ( self::steps() as $n => $label ) : ?>
					<li class="<?php echo esc_attr( $n < $step ? 'is-done' : ( $n === $step ? 'is-current' : '' ) ); ?>" <?php echo $n === $step ? 'aria-current="step"' : ''; ?>>
						<a href="<?php echo esc_url( self::url( $n ) ); ?>">
							<span class="pcal-step-num"><?php echo $n < $step ? '✓' : (int) $n; ?></span>
							<span><?php echo esc_html( $label ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ol>

			<?php if ( $note ) : ?>
				<div class="notice inline notice-<?php echo esc_attr( $note[0] ); ?> pcal-wiz-notice"><p><?php echo esc_html( $note[1] ); ?></p></div>
			<?php endif; ?>

			<section class="pcal-wiz-card">
				<p class="pcal-wiz-kicker"><?php printf( esc_html__( 'Étape %d sur 4', 'calendrier-maison' ), (int) $step ); ?></p>
				<?php
				switch ( $step ) {
					case 1:
						self::step_categories();
						break;
					case 2:
						self::step_source();
						break;
					case 3:
						self::step_appearance( $s );
						break;
					default:
						self::step_embed();
				}
				?>
			</section>

			<p class="pcal-wiz-foot"><?php esc_html_e( 'Déjà configuré ?', 'calendrier-maison' ); ?> <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . PCAL_Settings::PAGE ) ); ?>"><?php esc_html_e( 'Ouvrir les réglages', 'calendrier-maison' ); ?></a></p>
		</div>
		<?php
	}

	private static function step_categories() {
		$terms = get_terms( array( 'taxonomy' => PCAL_TAXONOMY, 'hide_empty' => false ) );
		?>
		<h2><?php esc_html_e( 'Quels types d\'événements voulez-vous distinguer ?', 'calendrier-maison' ); ?></h2>
		<p class="pcal-card-intro"><?php esc_html_e( 'Chaque catégorie a une couleur. Les mots-clés classent automatiquement les événements importés : par exemple « FR » pour les formations.', 'calendrier-maison' ); ?></p>
		<?php if ( $terms && ! is_wp_error( $terms ) ) : ?>
			<ul class="pcal-wiz-cats">
				<?php foreach ( $terms as $t ) : $c = pcal_term_colors( $t->term_id ); ?>
					<li><span class="pcal-wiz-swatch" style="background:<?php echo esc_attr( $c['bg'] ); ?>"></span>
						<span><strong><?php echo esc_html( $t->name ); ?></strong><br><small><?php echo esc_html( get_term_meta( $t->term_id, 'pcal_keywords', true ) ? sprintf( __( 'Mots-clés : %s', 'calendrier-maison' ), get_term_meta( $t->term_id, 'pcal_keywords', true ) ) : __( 'Aucun mot-clé', 'calendrier-maison' ) ); ?></small></span>
						<a href="<?php echo esc_url( get_edit_term_link( $t->term_id, PCAL_TAXONOMY, PCAL_POST_TYPE ) ); ?>"><?php esc_html_e( 'Modifier', 'calendrier-maison' ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php self::form_open( 'add_cat' ); ?>
			<div class="pcal-wiz-addcat">
				<label><?php esc_html_e( 'Nom', 'calendrier-maison' ); ?><input type="text" name="pcal_name" placeholder="Formation" required></label>
				<label><?php esc_html_e( 'Mots-clés', 'calendrier-maison' ); ?><input type="text" name="pcal_keywords" placeholder="FR"></label>
				<label><?php esc_html_e( 'Couleur', 'calendrier-maison' ); ?><input type="color" name="pcal_color" value="#a9b9d9"></label>
				<button type="submit" class="button"><?php esc_html_e( 'Ajouter', 'calendrier-maison' ); ?></button>
			</div>
		</form>
		<?php
		self::nav( 1, __( 'Continuer', 'calendrier-maison' ) );
	}

	private static function step_source() {
		$sources = PCAL_Sources::all();
		?>
		<h2><?php esc_html_e( "D'où viennent vos événements ?", 'calendrier-maison' ); ?></h2>
		<?php if ( $sources ) : ?>
			<p class="pcal-card-intro"><?php printf( esc_html( _n( '%d lien Outlook est déjà synchronisé. Vous pouvez en ajouter un autre ou continuer.', '%d liens Outlook sont déjà synchronisés. Vous pouvez en ajouter un autre ou continuer.', count( $sources ), 'calendrier-maison' ) ), count( $sources ) ); ?></p>
		<?php endif; ?>
		<div class="pcal-wiz-choices" role="tablist">
			<button type="button" role="tab" aria-selected="true" data-choice="url"><strong><?php esc_html_e( 'Lien Outlook publié', 'calendrier-maison' ); ?></strong><span><?php esc_html_e( 'Mis à jour automatiquement. Recommandé.', 'calendrier-maison' ); ?></span></button>
			<button type="button" role="tab" aria-selected="false" data-choice="file"><strong><?php esc_html_e( 'Fichier .ics', 'calendrier-maison' ); ?></strong><span><?php esc_html_e( 'Exporté depuis Outlook classique, à réimporter à la main.', 'calendrier-maison' ); ?></span></button>
		</div>

		<div data-choice-panel="url">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'pcal_source' ); ?>
				<input type="hidden" name="action" value="pcal_source"><input type="hidden" name="do" value="add"><input type="hidden" name="pcal_back" value="setup">
				<label class="pcal-field-label" for="pcal-wiz-url"><?php esc_html_e( 'Lien ICS publié', 'calendrier-maison' ); ?></label>
				<input type="url" id="pcal-wiz-url" name="pcal_url" class="pcal-wiz-input" required placeholder="https://outlook.office365.com/owa/calendar/…/calendar.ics">
				<input type="hidden" name="pcal_name" value="<?php esc_attr_e( 'Calendrier Outlook', 'calendrier-maison' ); ?>">
				<details class="pcal-tuto"><summary><?php esc_html_e( 'Où trouver ce lien ?', 'calendrier-maison' ); ?></summary>
					<p><?php esc_html_e( 'Outlook sur le web › Paramètres › Calendrier › Calendriers partagés › Publier un calendrier › choisissez le calendrier et « Peut afficher tous les détails » › Publier › copiez le lien ICS.', 'calendrier-maison' ); ?></p></details>
				<?php self::nav( 2, __( 'Importer et continuer', 'calendrier-maison' ), true ); ?>
			</form>
		</div>

		<div data-choice-panel="file" hidden>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'pcal_import_file' ); ?>
				<input type="hidden" name="action" value="pcal_import_file"><input type="hidden" name="pcal_back" value="setup">
				<label class="pcal-field-label" for="pcal-wiz-file"><?php esc_html_e( 'Fichier .ics', 'calendrier-maison' ); ?></label>
				<input type="file" id="pcal-wiz-file" name="pcal_file" accept=".ics,text/calendar" required>
				<details class="pcal-tuto" open><summary><?php esc_html_e( 'Comment créer le fichier depuis Outlook classique', 'calendrier-maison' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Calendrier › sélectionnez le calendrier.', 'calendrier-maison' ); ?></li>
						<li><?php esc_html_e( 'Fichier › Enregistrer le calendrier › Autres options.', 'calendrier-maison' ); ?></li>
						<li><?php esc_html_e( 'Détails : « Détails limités », puis choisissez la période et OK.', 'calendrier-maison' ); ?></li>
						<li><?php esc_html_e( 'Enregistrez le fichier .ics, puis choisissez-le ci-dessus.', 'calendrier-maison' ); ?></li>
					</ol></details>
				<?php self::nav( 2, __( 'Importer et continuer', 'calendrier-maison' ), true ); ?>
			</form>
		</div>
		<?php
	}

	private static function step_appearance( $s ) {
		?>
		<h2><?php esc_html_e( 'À quoi doit ressembler le calendrier ?', 'calendrier-maison' ); ?></h2>
		<?php self::form_open( 'appearance' ); ?>
			<div class="pcal-grid2">
				<div class="pcal-field">
					<label class="pcal-field-label" for="pcal-wiz-accent"><?php esc_html_e( "Couleur d'accent", 'calendrier-maison' ); ?></label>
					<input type="color" id="pcal-wiz-accent" name="accent_color" value="<?php echo esc_attr( $s['accent_color'] ); ?>">
					<p class="pcal-field-help"><?php esc_html_e( 'Jour courant, jour sélectionné, boutons.', 'calendrier-maison' ); ?></p>
				</div>
				<div class="pcal-field">
					<label class="pcal-field-label" for="pcal-wiz-view"><?php esc_html_e( 'Vue par défaut', 'calendrier-maison' ); ?></label>
					<select id="pcal-wiz-view" name="default_view">
						<?php foreach ( array( 'month' => 'Mois', 'week' => 'Semaine', 'list' => 'Liste' ) as $k => $v ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['default_view'], $k ); ?>><?php echo esc_html( $v ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
			<div class="pcal-field">
				<span class="pcal-field-label" id="pcal-wiz-size"><?php esc_html_e( 'Taille du texte', 'calendrier-maison' ); ?></span>
				<div class="pcal-segmented" role="radiogroup" aria-labelledby="pcal-wiz-size">
					<?php foreach ( PCAL_Settings::text_sizes() as $k => $v ) : ?>
						<label><input type="radio" name="text_size" value="<?php echo esc_attr( $k ); ?>" <?php checked( $s['text_size'], $k ); ?>><span><?php echo esc_html( $v[0] ); ?></span></label>
					<?php endforeach; ?>
				</div>
			</div>
			<?php self::nav( 3, __( 'Enregistrer et continuer', 'calendrier-maison' ), true ); ?>
		</form>
		<?php
	}

	private static function step_embed() {
		?>
		<h2><?php esc_html_e( 'Ajoutez le calendrier à votre page', 'calendrier-maison' ); ?></h2>
		<ol class="pcal-wiz-embed">
			<li><?php esc_html_e( 'Ouvrez votre page Calendrier avec Elementor.', 'calendrier-maison' ); ?></li>
			<li><?php esc_html_e( 'Glissez un widget « Code court » (Shortcode) à l\'endroit voulu.', 'calendrier-maison' ); ?></li>
			<li><?php esc_html_e( 'Collez ce code, puis mettez à jour la page :', 'calendrier-maison' ); ?>
				<span class="pcal-wiz-code"><code id="pcal-wiz-sc">[calendrier]</code><button type="button" class="button pcal-copy" data-copy="#pcal-wiz-sc"><?php esc_html_e( 'Copier', 'calendrier-maison' ); ?></button></span>
			</li>
			<li><?php esc_html_e( 'Si le calendrier paraît étroit, mettez la section en « Pleine largeur ».', 'calendrier-maison' ); ?></li>
		</ol>
		<?php self::form_open( 'finish' ); ?>
			<?php self::nav( 4, __( 'Terminer', 'calendrier-maison' ), true ); ?>
		</form>
		<?php
	}
}
