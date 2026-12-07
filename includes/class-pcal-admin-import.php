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

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$notice_key = 'pcal_import_notice_' . get_current_user_id();
		$notice     = get_transient( $notice_key );
		if ( $notice ) {
			delete_transient( $notice_key );
		}
		$sources = PCAL_Sources::all();
		$next    = wp_next_scheduled( PCAL_Sources::CRON_HOOK );
		$s       = PCAL_Settings::get();
		?>
		<div class="wrap pcal-admin">
			<h1><?php esc_html_e( 'Importer des événements', 'calendrier-maison' ); ?></h1>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<p class="description">
				<?php
				printf(
					/* translators: 1: mois passés, 2: mois futurs */
					esc_html__( "Les doublons sont détectés grâce à l'identifiant unique (UID) de chaque événement Outlook : un réimport met à jour les événements existants au lieu de les dupliquer. Période importée : %1\$d mois passés à %2\$d mois à venir (modifiable dans Réglages).", 'calendrier-maison' ),
					(int) $s['past_months'],
					(int) $s['future_months']
				);
				?>
			</p>

			<div class="pcal-card">
				<h2><?php esc_html_e( '1. Synchroniser une URL Outlook (recommandé)', 'calendrier-maison' ); ?></h2>
				<p><?php esc_html_e( "Dans Outlook sur le web : Paramètres › Calendrier › Calendriers partagés › Publier un calendrier › choisir le calendrier et « Peut afficher tous les détails » › Publier, puis copiez le lien ICS.", 'calendrier-maison' ); ?></p>

				<?php if ( $sources ) : ?>
					<table class="widefat striped pcal-sources">
						<thead><tr>
							<th><?php esc_html_e( 'Nom', 'calendrier-maison' ); ?></th>
							<th><?php esc_html_e( 'Catégorie par défaut', 'calendrier-maison' ); ?></th>
							<th><?php esc_html_e( 'Dernière synchro', 'calendrier-maison' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'calendrier-maison' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $sources as $id => $src ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $src['name'] ); ?></strong>
									<?php if ( empty( $src['active'] ) ) : ?><em>(<?php esc_html_e( 'en pause', 'calendrier-maison' ); ?>)</em><?php endif; ?>
									<br><code class="pcal-url" title="<?php echo esc_attr( $src['url'] ); ?>"><?php echo esc_html( wp_html_excerpt( $src['url'], 60, '…' ) ); ?></code>
								</td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( 'pcal_source' ); ?>
										<input type="hidden" name="action" value="pcal_source">
										<input type="hidden" name="do" value="category">
										<input type="hidden" name="source" value="<?php echo esc_attr( $id ); ?>">
										<?php self::category_dropdown( 'pcal_category', $src['category'] ); ?>
										<button class="button button-small"><?php esc_html_e( 'OK', 'calendrier-maison' ); ?></button>
									</form>
								</td>
								<td>
									<?php
									if ( $src['last_sync'] ) {
										echo esc_html( wp_date( 'j M Y H:i', $src['last_sync'] ) ) . '<br>';
										if ( $src['last_error'] ) {
											echo '<span class="pcal-error">' . esc_html( $src['last_error'] ) . '</span>';
										} else {
											echo '<span class="description">' . esc_html( self::result_text( $src['last_result'] ) ) . '</span>';
										}
									} else {
										esc_html_e( 'Jamais', 'calendrier-maison' );
									}
									?>
								</td>
								<td class="pcal-actions">
									<?php foreach ( array( 'sync' => __( 'Synchroniser maintenant', 'calendrier-maison' ), 'toggle' => empty( $src['active'] ) ? __( 'Réactiver', 'calendrier-maison' ) : __( 'Mettre en pause', 'calendrier-maison' ), 'delete' => __( 'Supprimer', 'calendrier-maison' ) ) as $do => $label ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo 'delete' === $do ? 'onsubmit="return confirm(\'' . esc_js( __( 'Supprimer cette source ? Les événements déjà importés restent en place.', 'calendrier-maison' ) ) . '\');"' : ''; ?>>
											<?php wp_nonce_field( 'pcal_source' ); ?>
											<input type="hidden" name="action" value="pcal_source">
											<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
											<input type="hidden" name="source" value="<?php echo esc_attr( $id ); ?>">
											<button class="button <?php echo 'sync' === $do ? 'button-primary' : ( 'delete' === $do ? 'button-link-delete' : '' ); ?>"><?php echo esc_html( $label ); ?></button>
										</form>
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description">
						<?php
						$intervals = PCAL_Sources::intervals();
						printf(
							/* translators: 1: fréquence, 2: prochaine exécution */
							esc_html__( 'Synchronisation automatique : %1$s. Prochaine exécution : %2$s.', 'calendrier-maison' ),
							esc_html( $intervals[ $s['sync_interval'] ] ?? $s['sync_interval'] ),
							$next ? esc_html( wp_date( 'j M Y H:i', $next ) ) : '—'
						);
						?>
					</p>
				<?php endif; ?>

				<h3><?php esc_html_e( 'Ajouter une URL', 'calendrier-maison' ); ?></h3>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pcal-inline-form">
					<?php wp_nonce_field( 'pcal_source' ); ?>
					<input type="hidden" name="action" value="pcal_source">
					<input type="hidden" name="do" value="add">
					<p><label><?php esc_html_e( 'Nom', 'calendrier-maison' ); ?><br><input type="text" name="pcal_name" class="regular-text" placeholder="<?php esc_attr_e( 'Calendrier Outlook', 'calendrier-maison' ); ?>"></label></p>
					<p><label><?php esc_html_e( 'Lien ICS publié', 'calendrier-maison' ); ?><br><input type="url" name="pcal_url" class="large-text" required placeholder="https://outlook.office365.com/owa/calendar/…/calendar.ics"></label></p>
					<p><label><?php esc_html_e( 'Catégorie si aucun mot-clé ne correspond', 'calendrier-maison' ); ?><br><?php self::category_dropdown( 'pcal_category' ); ?></label></p>
					<?php submit_button( __( 'Ajouter et synchroniser', 'calendrier-maison' ), 'primary', 'submit', false ); ?>
				</form>
			</div>

			<div class="pcal-card">
				<h2><?php esc_html_e( '2. Importer un fichier .ics', 'calendrier-maison' ); ?></h2>
				<details class="pcal-tuto" open>
					<summary><?php esc_html_e( 'Comment créer le fichier depuis Outlook classique', 'calendrier-maison' ); ?></summary>
					<ol>
						<li><?php echo wp_kses( __( 'Ouvrez Outlook et allez dans <strong>Calendrier</strong>, puis sélectionnez le calendrier à exporter.', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( 'Menu <strong>Fichier › Enregistrer le calendrier</strong>.', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( 'Cliquez sur <strong>Autres options</strong>.', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( 'Dans « Détails », choisissez <strong>Détails limités</strong> (titres et horaires, sans les informations privées).', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( 'Dans « Plage de dates », choisissez la <strong>période</strong> à exporter, puis <strong>OK</strong>.', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( '<strong>Enregistrez</strong> le fichier .ics sur votre ordinateur.', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
						<li><?php echo wp_kses( __( 'Revenez ici, choisissez le fichier et cliquez sur <strong>Importer</strong>. Vous pouvez réimporter un nouveau fichier à tout moment : les événements existants sont mis à jour, sans doublons.', 'calendrier-maison' ), array( 'strong' => array() ) ); ?></li>
					</ol>
					<p class="description"><?php esc_html_e( 'Les créneaux qu\'Outlook exporte sans détails (« Provisoire », « Occupé »…) sont ignorés automatiquement (réglable dans Réglages).', 'calendrier-maison' ); ?></p>
				</details>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'pcal_import_file' ); ?>
					<input type="hidden" name="action" value="pcal_import_file">
					<p><input type="file" name="pcal_file" accept=".ics,text/calendar" required></p>
					<p><label><?php esc_html_e( 'Catégorie si aucun mot-clé ne correspond', 'calendrier-maison' ); ?><br><?php self::category_dropdown( 'pcal_category' ); ?></label></p>
					<p><label><input type="checkbox" name="pcal_delete_missing" value="1">
						<?php esc_html_e( 'Ce fichier remplace le précédent : mettre à la corbeille les événements importés par fichier qui n\'y figurent plus', 'calendrier-maison' ); ?></label></p>
					<?php submit_button( __( 'Importer', 'calendrier-maison' ), 'primary', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<?php
	}
}
