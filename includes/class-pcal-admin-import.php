<?php
/**
 * Page « Importer » : import d'un fichier .ics et gestion des URL Outlook synchronisées.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Admin_Import {

	const PAGE = 'pcal-import';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 15 );
		add_action( 'admin_post_pcal_import_file', array( __CLASS__, 'handle_file' ) );
		add_action( 'admin_post_pcal_source', array( __CLASS__, 'handle_source' ) );
	}

	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . PCAL_POST_TYPE,
			__( 'Importer des événements', 'calendrier-maison' ),
			__( 'Importer', 'calendrier-maison' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	private static function page_url() {
		return admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . self::PAGE );
	}

	private static function redirect_with( $notice ) {
		set_transient( 'pcal_import_notice_' . get_current_user_id(), $notice, 120 );
		// Depuis l'assistant : on y revient (étape suivante si tout s'est bien passé).
		if ( isset( $_POST['pcal_back'] ) && 'setup' === $_POST['pcal_back'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- nonce déjà vérifié par l'appelant.
			wp_safe_redirect( PCAL_Setup::url( 'error' === $notice[0] ? 2 : 3 ) );
			exit;
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function result_text( $r ) {
		if ( is_wp_error( $r ) ) {
			return $r->get_error_message();
		}
		if ( ! is_array( $r ) ) {
			return '';
		}
		$parts = array(
			sprintf( _n( '%d créé', '%d créés', $r['created'], 'calendrier-maison' ), $r['created'] ),
			sprintf( _n( '%d mis à jour', '%d mis à jour', $r['updated'], 'calendrier-maison' ), $r['updated'] ),
			sprintf( _n( '%d inchangé', '%d inchangés', $r['unchanged'], 'calendrier-maison' ), $r['unchanged'] ),
		);
		if ( ! empty( $r['protected'] ) ) {
			$parts[] = sprintf( _n( '%d protégé', '%d protégés', $r['protected'], 'calendrier-maison' ), $r['protected'] );
		}
		if ( ! empty( $r['skipped'] ) ) {
			$parts[] = sprintf( _n( '%d ignoré (supprimé à la main)', '%d ignorés (supprimés à la main)', $r['skipped'], 'calendrier-maison' ), $r['skipped'] );
		}
		if ( ! empty( $r['deleted'] ) ) {
			$parts[] = sprintf( _n( '%d mis à la corbeille', '%d mis à la corbeille', $r['deleted'], 'calendrier-maison' ), $r['deleted'] );
		}
		return implode( ', ', $parts );
	}

	public static function handle_file() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'calendrier-maison' ) );
		}
		check_admin_referer( 'pcal_import_file' );

		$file = $_FILES['pcal_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::redirect_with( array( 'error', __( 'Aucun fichier reçu. Vérifiez la taille maximale autorisée par votre hébergement.', 'calendrier-maison' ) ) );
		}
		$ext = strtolower( pathinfo( sanitize_file_name( $file['name'] ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'ics', 'ical', 'ifb', 'icalendar', 'txt' ), true ) ) {
			self::redirect_with( array( 'error', __( 'Le fichier doit être au format .ics.', 'calendrier-maison' ) ) );
		}
		if ( $file['size'] > 20 * MB_IN_BYTES ) {
			self::redirect_with( array( 'error', __( 'Fichier trop volumineux (20 Mo maximum).', 'calendrier-maison' ) ) );
		}

		$content = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$result  = PCAL_Importer::import(
			(string) $content,
			'file',
			array(
				'delete_missing'   => ! empty( $_POST['pcal_delete_missing'] ),
				'default_category' => absint( $_POST['pcal_category'] ?? 0 ),
			)
		);
		if ( is_wp_error( $result ) ) {
			self::redirect_with( array( 'error', $result->get_error_message() ) );
		}
		/* translators: %s: compteurs */
		self::redirect_with( array( 'success', sprintf( __( 'Import terminé : %s.', 'calendrier-maison' ), self::result_text( $result ) ) ) );
	}

	public static function handle_source() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'calendrier-maison' ) );
		}
		check_admin_referer( 'pcal_source' );
		$do = sanitize_key( $_POST['do'] ?? '' );
		$id = sanitize_key( $_POST['source'] ?? '' );

		switch ( $do ) {
			case 'add':
				$new = PCAL_Sources::add(
					sanitize_text_field( wp_unslash( $_POST['pcal_name'] ?? '' ) ),
					wp_unslash( $_POST['pcal_url'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- nettoyée par normalize_url().
					absint( $_POST['pcal_category'] ?? 0 )
				);
				if ( is_wp_error( $new ) ) {
					self::redirect_with( array( 'error', $new->get_error_message() ) );
				}
				$result = PCAL_Sources::sync( $new );
				if ( is_wp_error( $result ) ) {
					self::redirect_with( array( 'warning', sprintf( __( 'Source ajoutée, mais la première synchronisation a échoué : %s', 'calendrier-maison' ), $result->get_error_message() ) ) );
				}
				self::redirect_with( array( 'success', sprintf( __( 'Source ajoutée et synchronisée : %s.', 'calendrier-maison' ), self::result_text( $result ) ) ) );
				break;

			case 'sync':
				$result = PCAL_Sources::sync( $id );
				if ( is_wp_error( $result ) ) {
					self::redirect_with( array( 'error', $result->get_error_message() ) );
				}
				self::redirect_with( array( 'success', sprintf( __( 'Synchronisation terminée : %s.', 'calendrier-maison' ), self::result_text( $result ) ) ) );
				break;

			case 'toggle':
				$s = PCAL_Sources::get( $id );
				if ( $s ) {
					PCAL_Sources::update( $id, array( 'active' => empty( $s['active'] ) ? 1 : 0 ) );
				}
				self::redirect_with( array( 'success', __( 'Source mise à jour.', 'calendrier-maison' ) ) );
				break;

			case 'category':
				PCAL_Sources::update( $id, array( 'category' => absint( $_POST['pcal_category'] ?? 0 ) ) );
				self::redirect_with( array( 'success', __( 'Catégorie par défaut enregistrée.', 'calendrier-maison' ) ) );
				break;

			case 'delete':
				PCAL_Sources::delete( $id );
				self::redirect_with( array( 'success', __( "Source supprimée. Ses événements restent en place (supprimez-les depuis la liste si besoin).", 'calendrier-maison' ) ) );
				break;
		}
		self::redirect_with( array( 'error', __( 'Action inconnue.', 'calendrier-maison' ) ) );
	}

	private static function category_dropdown( $name, $selected = 0 ) {
		wp_dropdown_categories(
			array(
				'taxonomy'          => PCAL_TAXONOMY,
				'name'              => $name,
				'selected'          => (int) $selected,
				'hide_empty'        => false,
				'show_option_none'  => __( '— Selon les mots-clés seulement —', 'calendrier-maison' ),
				'option_none_value' => 0,
				'hierarchical'      => true,
			)
		);
	}

	/** Formulaire POST vers admin-post.php pour une action sur une source. */
	private static function source_button( $id, $do, $label, $class = 'button' ) {
		$confirm = 'delete' === $do ? ' onsubmit="return confirm(\'' . esc_js( __( 'Supprimer cette source ? Les événements déjà importés restent en place.', 'calendrier-maison' ) ) . '\');"' : '';
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo $confirm; // phpcs:ignore WordPress.Security.EscapeOutput -- construit ci-dessus avec esc_js(). ?>>
			<?php wp_nonce_field( 'pcal_source' ); ?>
			<input type="hidden" name="action" value="pcal_source">
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
			<input type="hidden" name="source" value="<?php echo esc_attr( $id ); ?>">
			<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$notice_key = 'pcal_import_notice_' . get_current_user_id();
		$notice     = get_transient( $notice_key );
		if ( $notice ) {
			delete_transient( $notice_key );
		}
		$sources   = PCAL_Sources::all();
		$next      = wp_next_scheduled( PCAL_Sources::CRON_HOOK );
		$s         = PCAL_Settings::get();
		$intervals = PCAL_Sources::intervals();
		$counts    = wp_count_posts( PCAL_POST_TYPE );
		$total     = (int) ( $counts->publish ?? 0 ) + (int) ( $counts->future ?? 0 ) + (int) ( $counts->draft ?? 0 ) + (int) ( $counts->private ?? 0 );
		$strong    = array( 'strong' => array() );
		?>
		<div class="wrap pcal-settings pcal-import" style="--pcal-admin-accent:<?php echo esc_attr( $s['accent_color'] ); ?>">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Importer des événements', 'calendrier-maison' ); ?></h1>
			<hr class="wp-header-end" hidden>

			<header class="pcal-header">
				<div class="pcal-brand">
					<span class="pcal-logo" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8"><path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 17v2.5A1.5 1.5 0 0 0 5.5 21h13a1.5 1.5 0 0 0 1.5-1.5V17"/></svg></span>
					<div>
						<p class="pcal-brand-name">PluginCalendar</p>
						<p class="pcal-brand-sub"><?php esc_html_e( 'Importer des événements', 'calendrier-maison' ); ?></p>
					</div>
				</div>
				<div class="pcal-header-actions">
					<a class="pcal-link" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE ) ); ?>"><?php esc_html_e( 'Voir les événements', 'calendrier-maison' ); ?></a>
					<a class="pcal-link" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . PCAL_POST_TYPE . '&page=' . PCAL_Settings::PAGE ) ); ?>"><?php esc_html_e( 'Réglages', 'calendrier-maison' ); ?></a>
				</div>
			</header>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible inline pcal-import-notice"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<div class="pcal-stats">
				<div class="pcal-stat">
					<span class="pcal-stat-value"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
					<span class="pcal-stat-label"><?php esc_html_e( 'événements dans le calendrier', 'calendrier-maison' ); ?></span>
				</div>
				<div class="pcal-stat">
					<span class="pcal-stat-value"><?php echo esc_html( number_format_i18n( count( $sources ) ) ); ?></span>
					<span class="pcal-stat-label"><?php echo esc_html( _n( 'URL Outlook synchronisée', 'URL Outlook synchronisées', max( 1, count( $sources ) ), 'calendrier-maison' ) ); ?></span>
				</div>
				<div class="pcal-stat">
					<span class="pcal-stat-value"><?php echo $next && $sources ? esc_html( wp_date( 'H:i', $next ) ) : '—'; ?></span>
					<span class="pcal-stat-label">
						<?php
						if ( $next && $sources ) {
							/* translators: 1: date, 2: fréquence */
							printf( esc_html__( 'prochaine synchro (%1$s, %2$s)', 'calendrier-maison' ), esc_html( wp_date( 'j M', $next ) ), esc_html( mb_strtolower( $intervals[ $s['sync_interval'] ] ?? $s['sync_interval'] ) ) );
						} else {
							esc_html_e( 'prochaine synchro', 'calendrier-maison' );
						}
						?>
					</span>
				</div>
				<div class="pcal-stat">
					<span class="pcal-stat-value"><?php echo esc_html( sprintf( '-%d / +%d', (int) $s['past_months'], (int) $s['future_months'] ) ); ?></span>
					<span class="pcal-stat-label"><?php esc_html_e( 'mois importés (passés / à venir)', 'calendrier-maison' ); ?></span>
				</div>
			</div>

			<p class="pcal-import-intro">
				<?php esc_html_e( "Pas de doublons : chaque événement Outlook a un identifiant unique, donc un réimport met à jour l'existant au lieu de le recopier. Les créneaux sans détails (« Provisoire », « Occupé ») sont ignorés.", 'calendrier-maison' ); ?>
			</p>

			<div class="pcal-panel">
				<section class="pcal-card2" aria-labelledby="pcal-h-url">
					<div class="pcal-card-head">
						<div>
							<h2 id="pcal-h-url"><?php esc_html_e( 'URL Outlook synchronisée', 'calendrier-maison' ); ?> <span class="pcal-badge"><?php esc_html_e( 'Recommandé', 'calendrier-maison' ); ?></span></h2>
							<p class="pcal-card-intro"><?php esc_html_e( 'Le calendrier se met à jour tout seul, sans réimporter de fichier.', 'calendrier-maison' ); ?></p>
						</div>
					</div>

					<?php if ( $sources ) : ?>
						<ul class="pcal-source-list">
							<?php foreach ( $sources as $id => $src ) : ?>
								<?php
								$state = empty( $src['active'] ) ? 'paused' : ( $src['last_error'] ? 'error' : ( $src['last_sync'] ? 'ok' : 'never' ) );
								$state_label = array(
									'paused' => __( 'En pause', 'calendrier-maison' ),
									'error'  => __( 'Erreur', 'calendrier-maison' ),
									'ok'     => __( 'Synchronisée', 'calendrier-maison' ),
									'never'  => __( 'Jamais synchronisée', 'calendrier-maison' ),
								);
								?>
								<li class="pcal-source is-<?php echo esc_attr( $state ); ?>">
									<div class="pcal-source-top">
										<div class="pcal-source-id">
											<strong><?php echo esc_html( $src['name'] ); ?></strong>
											<span class="pcal-pill pcal-pill-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $state_label[ $state ] ); ?></span>
											<code class="pcal-url" title="<?php echo esc_attr( $src['url'] ); ?>"><?php echo esc_html( wp_html_excerpt( $src['url'], 70, '…' ) ); ?></code>
										</div>
										<div class="pcal-source-actions">
											<?php
											self::source_button( $id, 'sync', __( 'Synchroniser maintenant', 'calendrier-maison' ), 'pcal-btn-primary pcal-btn-sm' );
											self::source_button( $id, 'toggle', empty( $src['active'] ) ? __( 'Réactiver', 'calendrier-maison' ) : __( 'Mettre en pause', 'calendrier-maison' ), 'pcal-btn-ghost pcal-btn-sm' );
											self::source_button( $id, 'delete', __( 'Supprimer', 'calendrier-maison' ), 'pcal-btn-ghost pcal-btn-sm pcal-btn-danger' );
											?>
										</div>
									</div>
									<div class="pcal-source-bottom">
										<div class="pcal-source-last">
											<span class="pcal-field-label"><?php esc_html_e( 'Dernière synchro', 'calendrier-maison' ); ?></span>
											<?php if ( $src['last_sync'] ) : ?>
												<span><?php echo esc_html( wp_date( 'j M Y à H:i', $src['last_sync'] ) ); ?></span>
												<?php if ( $src['last_error'] ) : ?>
													<span class="pcal-error"><?php echo esc_html( $src['last_error'] ); ?></span>
												<?php else : ?>
													<span class="pcal-field-help"><?php echo esc_html( self::result_text( $src['last_result'] ) ); ?></span>
												<?php endif; ?>
											<?php else : ?>
												<span><?php esc_html_e( 'Jamais', 'calendrier-maison' ); ?></span>
											<?php endif; ?>
										</div>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pcal-source-cat">
											<?php wp_nonce_field( 'pcal_source' ); ?>
											<input type="hidden" name="action" value="pcal_source">
											<input type="hidden" name="do" value="category">
											<input type="hidden" name="source" value="<?php echo esc_attr( $id ); ?>">
											<label class="pcal-field-label" for="pcal-cat-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Catégorie par défaut', 'calendrier-maison' ); ?></label>
											<span class="pcal-inline">
												<?php
												wp_dropdown_categories(
													array(
														'taxonomy'          => PCAL_TAXONOMY,
														'name'              => 'pcal_category',
														'id'                => 'pcal-cat-' . $id,
														'selected'          => (int) $src['category'],
														'hide_empty'        => false,
														'show_option_none'  => __( '— Selon les mots-clés seulement —', 'calendrier-maison' ),
														'option_none_value' => 0,
														'hierarchical'      => true,
													)
												);
												?>
												<button type="submit" class="pcal-btn-ghost pcal-btn-sm"><?php esc_html_e( 'Enregistrer', 'calendrier-maison' ); ?></button>
											</span>
										</form>
									</div>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>

					<details class="pcal-add" <?php echo $sources ? '' : 'open'; ?>>
						<summary><?php echo $sources ? esc_html__( '+ Ajouter une autre URL', 'calendrier-maison' ) : esc_html__( 'Ajouter une URL', 'calendrier-maison' ); ?></summary>
						<div class="pcal-add-body">
							<ol class="pcal-steps-mini">
								<li><?php echo wp_kses( __( 'Dans <strong>Outlook sur le web</strong> : Paramètres › Calendrier › Calendriers partagés.', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( '<strong>Publier un calendrier</strong> : choisissez le calendrier et « Peut afficher tous les détails », puis Publier.', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( 'Copiez le <strong>lien ICS</strong> et collez-le ci-dessous.', 'calendrier-maison' ), $strong ); ?></li>
							</ol>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'pcal_source' ); ?>
								<input type="hidden" name="action" value="pcal_source">
								<input type="hidden" name="do" value="add">
								<div class="pcal-grid2">
									<label class="pcal-field"><span class="pcal-field-label"><?php esc_html_e( 'Nom', 'calendrier-maison' ); ?></span>
										<input type="text" name="pcal_name" placeholder="<?php esc_attr_e( 'Calendrier Outlook', 'calendrier-maison' ); ?>"></label>
									<label class="pcal-field"><span class="pcal-field-label"><?php esc_html_e( 'Catégorie si aucun mot-clé ne correspond', 'calendrier-maison' ); ?></span>
										<?php self::category_dropdown( 'pcal_category' ); ?></label>
								</div>
								<label class="pcal-field"><span class="pcal-field-label"><?php esc_html_e( 'Lien ICS publié', 'calendrier-maison' ); ?></span>
									<input type="url" name="pcal_url" required placeholder="https://outlook.office365.com/owa/calendar/…/calendar.ics"></label>
								<button type="submit" class="pcal-btn-primary"><?php esc_html_e( 'Ajouter et synchroniser', 'calendrier-maison' ); ?></button>
							</form>
						</div>
					</details>
				</section>

				<section class="pcal-card2" aria-labelledby="pcal-h-file">
					<h2 id="pcal-h-file"><?php esc_html_e( 'Importer un fichier .ics', 'calendrier-maison' ); ?></h2>
					<p class="pcal-card-intro"><?php esc_html_e( "Pour un import ponctuel depuis Outlook classique. Vous pouvez réimporter un nouveau fichier à tout moment : l'existant est mis à jour, sans doublons.", 'calendrier-maison' ); ?></p>
					<div class="pcal-file-layout">
						<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pcal-file-form">
							<?php wp_nonce_field( 'pcal_import_file' ); ?>
							<input type="hidden" name="action" value="pcal_import_file">
							<label class="pcal-drop">
								<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3.5A1.5 1.5 0 0 0 5.5 21h13a1.5 1.5 0 0 0 1.5-1.5V16"/></svg>
								<span class="pcal-drop-title"><?php esc_html_e( 'Choisir le fichier .ics', 'calendrier-maison' ); ?></span>
								<span class="pcal-drop-name" data-empty="<?php esc_attr_e( 'ou glissez-le ici', 'calendrier-maison' ); ?>"><?php esc_html_e( 'ou glissez-le ici', 'calendrier-maison' ); ?></span>
								<input type="file" name="pcal_file" accept=".ics,text/calendar" required>
							</label>
							<label class="pcal-field"><span class="pcal-field-label"><?php esc_html_e( 'Catégorie si aucun mot-clé ne correspond', 'calendrier-maison' ); ?></span>
								<?php self::category_dropdown( 'pcal_category' ); ?></label>
							<div class="pcal-row">
								<span>
									<span class="pcal-row-label"><?php esc_html_e( 'Ce fichier remplace le précédent', 'calendrier-maison' ); ?></span>
									<span class="pcal-row-help"><?php esc_html_e( "Met à la corbeille les événements importés par fichier qui n'y figurent plus.", 'calendrier-maison' ); ?></span>
								</span>
								<span class="pcal-switch"><input type="checkbox" name="pcal_delete_missing" value="1" aria-label="<?php esc_attr_e( 'Ce fichier remplace le précédent', 'calendrier-maison' ); ?>"><span class="pcal-switch-track"></span></span>
							</div>
							<button type="submit" class="pcal-btn-primary"><?php esc_html_e( 'Importer', 'calendrier-maison' ); ?></button>
						</form>

						<aside class="pcal-tuto2" aria-labelledby="pcal-h-tuto">
							<h3 id="pcal-h-tuto"><?php esc_html_e( 'Créer le fichier depuis Outlook classique', 'calendrier-maison' ); ?></h3>
							<ol>
								<li><?php echo wp_kses( __( 'Ouvrez <strong>Calendrier</strong> et sélectionnez le calendrier à exporter.', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( 'Menu <strong>Fichier › Enregistrer le calendrier</strong>.', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( 'Cliquez sur <strong>Autres options</strong>.', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( 'Détails : <strong>Détails limités</strong> (titres et horaires).', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( 'Plage de dates : choisissez la <strong>période</strong>, puis OK.', 'calendrier-maison' ), $strong ); ?></li>
								<li><?php echo wp_kses( __( '<strong>Enregistrez</strong> le fichier, puis importez-le ici.', 'calendrier-maison' ), $strong ); ?></li>
							</ol>
						</aside>
					</div>
				</section>
			</div>
		</div>
		<?php
	}
}
