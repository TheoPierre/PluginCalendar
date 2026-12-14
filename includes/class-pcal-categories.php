<?php
/**
 * Champs des catégories : couleur, couleur du texte, mots-clés de détection automatique et priorité.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Categories {

	public static function init() {
		add_action( PCAL_TAXONOMY . '_add_form_fields', array( __CLASS__, 'add_fields' ) );
		add_action( PCAL_TAXONOMY . '_edit_form_fields', array( __CLASS__, 'edit_fields' ) );
		add_action( 'created_' . PCAL_TAXONOMY, array( __CLASS__, 'save' ), 5 );
		add_action( 'edited_' . PCAL_TAXONOMY, array( __CLASS__, 'save' ), 5 );
		add_filter( 'manage_edit-' . PCAL_TAXONOMY . '_columns', array( __CLASS__, 'columns' ) );
		add_filter( 'manage_' . PCAL_TAXONOMY . '_custom_column', array( __CLASS__, 'column_content' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		$is_tax      = PCAL_TAXONOMY === $screen->taxonomy;
		$is_plugin   = PCAL_POST_TYPE === $screen->post_type;
		if ( ! $is_tax && ! $is_plugin ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'pcal-admin', PCAL_URL . 'assets/css/admin.css', array(), PCAL_VERSION );
		wp_enqueue_script( 'pcal-admin', PCAL_URL . 'assets/js/admin.js', array( 'jquery', 'wp-color-picker' ), PCAL_VERSION, true );
	}

	private static function values( $term_id = 0 ) {
		return array(
			'color'      => $term_id ? (string) get_term_meta( $term_id, 'pcal_color', true ) : '#a9b9d9',
			'text_color' => $term_id ? (string) get_term_meta( $term_id, 'pcal_text_color', true ) : '',
			'keywords'   => $term_id ? (string) get_term_meta( $term_id, 'pcal_keywords', true ) : '',
			'priority'   => $term_id ? (int) get_term_meta( $term_id, 'pcal_priority', true ) : 10,
		);
	}

	public static function add_fields() {
		$v = self::values();
		wp_nonce_field( 'pcal_term', 'pcal_term_nonce' );
		?>
		<div class="form-field">
			<label for="pcal_color"><?php esc_html_e( 'Couleur', 'calendrier-maison' ); ?></label>
			<input type="text" id="pcal_color" name="pcal_color" class="pcal-color-field" value="<?php echo esc_attr( $v['color'] ); ?>">
		</div>
		<div class="form-field">
			<label for="pcal_text_color"><?php esc_html_e( 'Couleur du texte', 'calendrier-maison' ); ?></label>
			<input type="text" id="pcal_text_color" name="pcal_text_color" class="pcal-color-field" value="">
			<p><?php esc_html_e( 'Laissez vide pour choisir automatiquement noir ou blanc.', 'calendrier-maison' ); ?></p>
		</div>
		<div class="form-field">
			<label for="pcal_keywords"><?php esc_html_e( 'Mots-clés de détection', 'calendrier-maison' ); ?></label>
			<textarea id="pcal_keywords" name="pcal_keywords" rows="3" placeholder="FR, Formation"></textarea>
			<p><?php esc_html_e( "Séparés par des virgules. À l'import, un événement dont le titre contient un de ces mots (mot entier, sans tenir compte des majuscules ni des accents) reçoit cette catégorie. Le nom d'une catégorie Outlook identique fonctionne aussi.", 'calendrier-maison' ); ?></p>
		</div>
		<div class="form-field">
			<label for="pcal_priority"><?php esc_html_e( 'Priorité', 'calendrier-maison' ); ?></label>
			<input type="number" id="pcal_priority" name="pcal_priority" value="<?php echo esc_attr( $v['priority'] ); ?>" min="0" max="999" style="width:6em">
			<p><?php esc_html_e( "Si un événement a plusieurs catégories, la couleur de celle qui a le plus petit nombre est utilisée.", 'calendrier-maison' ); ?></p>
		</div>
		<?php
	}

	public static function edit_fields( $term ) {
		$v = self::values( $term->term_id );
		wp_nonce_field( 'pcal_term', 'pcal_term_nonce' );
		?>
		<tr class="form-field">
			<th scope="row"><label for="pcal_color"><?php esc_html_e( 'Couleur', 'calendrier-maison' ); ?></label></th>
			<td><input type="text" id="pcal_color" name="pcal_color" class="pcal-color-field" value="<?php echo esc_attr( $v['color'] ); ?>"></td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="pcal_text_color"><?php esc_html_e( 'Couleur du texte', 'calendrier-maison' ); ?></label></th>
			<td><input type="text" id="pcal_text_color" name="pcal_text_color" class="pcal-color-field" value="<?php echo esc_attr( $v['text_color'] ); ?>">
				<p class="description"><?php esc_html_e( 'Laissez vide pour choisir automatiquement noir ou blanc.', 'calendrier-maison' ); ?></p></td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="pcal_keywords"><?php esc_html_e( 'Mots-clés de détection', 'calendrier-maison' ); ?></label></th>
			<td><textarea id="pcal_keywords" name="pcal_keywords" rows="3"><?php echo esc_textarea( $v['keywords'] ); ?></textarea>
				<p class="description"><?php esc_html_e( "Séparés par des virgules. Pour appliquer un nouveau mot-clé aux événements déjà importés : PluginCalendar › Réglages › Réappliquer les mots-clés.", 'calendrier-maison' ); ?></p></td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="pcal_priority"><?php esc_html_e( 'Priorité', 'calendrier-maison' ); ?></label></th>
			<td><input type="number" id="pcal_priority" name="pcal_priority" value="<?php echo esc_attr( $v['priority'] ); ?>" min="0" max="999" style="width:6em">
				<p class="description"><?php esc_html_e( 'Plus petit = prioritaire pour la couleur.', 'calendrier-maison' ); ?></p></td>
		</tr>
		<?php
	}

	public static function save( $term_id ) {
		if ( ! isset( $_POST['pcal_term_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pcal_term_nonce'] ) ), 'pcal_term' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$color = pcal_sanitize_color( wp_unslash( $_POST['pcal_color'] ?? '' ), '' );
		$text  = pcal_sanitize_color( wp_unslash( $_POST['pcal_text_color'] ?? '' ), '' );
		$kw    = implode( ', ', pcal_parse_keywords( sanitize_textarea_field( wp_unslash( $_POST['pcal_keywords'] ?? '' ) ) ) );
		update_term_meta( $term_id, 'pcal_color', $color );
		update_term_meta( $term_id, 'pcal_text_color', $text );
		update_term_meta( $term_id, 'pcal_keywords', $kw );
		update_term_meta( $term_id, 'pcal_priority', min( 999, max( 0, (int) ( $_POST['pcal_priority'] ?? 10 ) ) ) );
	}

	public static function columns( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			if ( 'name' === $key ) {
				$new['pcal_color'] = __( 'Couleur', 'calendrier-maison' );
			}
			$new[ $key ] = $label;
			if ( 'name' === $key ) {
				$new['pcal_keywords'] = __( 'Mots-clés', 'calendrier-maison' );
			}
		}
		unset( $new['description'], $new['slug'] );
		return $new;
	}

	public static function column_content( $content, $column, $term_id ) {
		if ( 'pcal_color' === $column ) {
			$c = pcal_term_colors( $term_id );
			return sprintf( '<span class="pcal-swatch" style="background:%1$s;color:%2$s">Aa</span>', esc_attr( $c['bg'] ), esc_attr( $c['text'] ) );
		}
		if ( 'pcal_keywords' === $column ) {
			return esc_html( (string) get_term_meta( $term_id, 'pcal_keywords', true ) );
		}
		return $content;
	}

	/**
	 * Toutes les catégories avec leurs mots-clés, pour la détection à l'import.
	 *
	 * @return array<int,array{id:int,name:string,keywords:string[],priority:int}>
	 */
	public static function matchers() {
		$terms = get_terms( array( 'taxonomy' => PCAL_TAXONOMY, 'hide_empty' => false ) );
		$out   = array();
		if ( is_wp_error( $terms ) ) {
			return $out;
		}
		foreach ( $terms as $t ) {
			$out[] = array(
				'id'       => (int) $t->term_id,
				'name'     => $t->name,
				'keywords' => pcal_parse_keywords( get_term_meta( $t->term_id, 'pcal_keywords', true ) ),
				'priority' => (int) get_term_meta( $t->term_id, 'pcal_priority', true ),
			);
		}
		return $out;
	}

	/**
	 * Catégories qui correspondent à un événement.
	 *
	 * @param string   $title         Titre.
	 * @param string   $description   Description.
	 * @param string[] $ics_categories Catégories Outlook (CATEGORIES).
	 * @return int[]
	 */
	public static function detect( $title, $description, array $ics_categories, ?array $matchers = null ) {
		$matchers = null === $matchers ? self::matchers() : $matchers;
		$scope    = PCAL_Settings::get()['keyword_scope'];
		$haystack = pcal_normalize_text( $title . ( 'title_description' === $scope ? ' ' . $description : '' ) );
		$ics_norm = array_map( 'pcal_normalize_text', $ics_categories );
		$found    = array();
		foreach ( $matchers as $m ) {
			if ( in_array( pcal_normalize_text( $m['name'] ), $ics_norm, true ) ) {
				$found[] = $m['id'];
				continue;
			}
			foreach ( $m['keywords'] as $kw ) {
				if ( pcal_keyword_matches( $kw, $haystack ) ) {
					$found[] = $m['id'];
					break;
				}
			}
		}
		return array_values( array_unique( $found ) );
	}
}
