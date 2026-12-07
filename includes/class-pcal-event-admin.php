<?php
/**
 * Écran d'édition d'un événement (dates, lieu, protection) et colonnes de la liste.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Event_Admin {

	public static function init() {
		add_action( 'add_meta_boxes_' . PCAL_POST_TYPE, array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_' . PCAL_POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'manage_' . PCAL_POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . PCAL_POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'manage_edit-' . PCAL_POST_TYPE . '_sortable_columns', array( __CLASS__, 'sortable' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'admin_query' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filters' ) );
		add_filter( 'disable_months_dropdown', array( __CLASS__, 'disable_months' ), 10, 2 );
	}

	public static function meta_boxes() {
		add_meta_box( 'pcal_event_details', __( "Date et lieu de l'événement", 'calendrier-maison' ), array( __CLASS__, 'render_box' ), PCAL_POST_TYPE, 'normal', 'high' );
	}

	public static function render_box( $post ) {
		$tz       = wp_timezone();
		$start_ts = (int) get_post_meta( $post->ID, '_pcal_start', true );
		$end_ts   = (int) get_post_meta( $post->ID, '_pcal_end', true );
		$all_day  = (bool) get_post_meta( $post->ID, '_pcal_all_day', true );
		$source   = (string) get_post_meta( $post->ID, '_pcal_source', true );
		$locked   = (bool) get_post_meta( $post->ID, '_pcal_locked', true );

		if ( ! $start_ts ) {
			$start_ts = ( new DateTimeImmutable( 'tomorrow 09:00', $tz ) )->getTimestamp();
			$end_ts   = $start_ts + 3 * HOUR_IN_SECONDS;
		}
		if ( $all_day ) {
			$end_ts -= DAY_IN_SECONDS; // Affiche le dernier jour inclus.
		}
		wp_nonce_field( 'pcal_save_event', 'pcal_event_nonce' );
		?>
		<?php if ( $source ) : ?>
			<div class="notice notice-info inline pcal-source-notice"><p>
				<?php
				printf(
					/* translators: %s: nom de la source */
					esc_html__( 'Événement importé (%s).', 'calendrier-maison' ),
					esc_html( PCAL_Sources::label( $source ) )
				);
				echo ' ';
				esc_html_e( "Sans protection, vos modifications seront remplacées à la prochaine synchronisation si l'événement change dans Outlook.", 'calendrier-maison' );
				?>
			</p></div>
		<?php endif; ?>
		<table class="form-table pcal-event-fields" role="presentation">
			<tr>
				<th><label for="pcal_all_day"><?php esc_html_e( 'Toute la journée', 'calendrier-maison' ); ?></label></th>
				<td><input type="checkbox" id="pcal_all_day" name="pcal_all_day" value="1" <?php checked( $all_day ); ?>></td>
			</tr>
			<tr>
				<th><label for="pcal_start_date"><?php esc_html_e( 'Début', 'calendrier-maison' ); ?></label></th>
				<td>
					<input type="date" id="pcal_start_date" name="pcal_start_date" value="<?php echo esc_attr( wp_date( 'Y-m-d', $start_ts, $tz ) ); ?>" required>
					<input type="time" class="pcal-time" name="pcal_start_time" value="<?php echo esc_attr( wp_date( 'H:i', $start_ts, $tz ) ); ?>">
				</td>
			</tr>
			<tr>
				<th><label for="pcal_end_date"><?php esc_html_e( 'Fin', 'calendrier-maison' ); ?></label></th>
				<td>
					<input type="date" id="pcal_end_date" name="pcal_end_date" value="<?php echo esc_attr( wp_date( 'Y-m-d', $end_ts, $tz ) ); ?>" required>
					<input type="time" class="pcal-time" name="pcal_end_time" value="<?php echo esc_attr( wp_date( 'H:i', $end_ts, $tz ) ); ?>">
				</td>
			</tr>
			<tr>
				<th><label for="pcal_location"><?php esc_html_e( 'Lieu', 'calendrier-maison' ); ?></label></th>
				<td><input type="text" class="regular-text" id="pcal_location" name="pcal_location" value="<?php echo esc_attr( get_post_meta( $post->ID, '_pcal_location', true ) ); ?>"></td>
			</tr>
			<tr>
				<th><label for="pcal_url"><?php esc_html_e( 'Lien (inscription, visio…)', 'calendrier-maison' ); ?></label></th>
				<td><input type="url" class="regular-text" id="pcal_url" name="pcal_url" value="<?php echo esc_attr( get_post_meta( $post->ID, '_pcal_url', true ) ); ?>" placeholder="https://"></td>
			</tr>
			<tr>
				<th><label for="pcal_locked"><?php esc_html_e( 'Protéger', 'calendrier-maison' ); ?></label></th>
				<td><label><input type="checkbox" id="pcal_locked" name="pcal_locked" value="1" <?php checked( $locked ); ?>>
					<?php esc_html_e( "Ne jamais modifier ni supprimer cet événement lors des imports et synchronisations", 'calendrier-maison' ); ?></label></td>
			</tr>
		</table>
		<?php
	}

	public static function save( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['pcal_event_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pcal_event_nonce'] ) ), 'pcal_save_event' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$tz      = wp_timezone();
		$all_day = ! empty( $_POST['pcal_all_day'] );
		$sd      = sanitize_text_field( wp_unslash( $_POST['pcal_start_date'] ?? '' ) );
		$ed      = sanitize_text_field( wp_unslash( $_POST['pcal_end_date'] ?? '' ) );
		$st      = sanitize_text_field( wp_unslash( $_POST['pcal_start_time'] ?? '' ) );
		$et      = sanitize_text_field( wp_unslash( $_POST['pcal_end_time'] ?? '' ) );
		$st      = preg_match( '/^\d{2}:\d{2}$/', $st ) ? $st : '00:00';
		$et      = preg_match( '/^\d{2}:\d{2}$/', $et ) ? $et : $st;

		$start = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $sd . ' ' . ( $all_day ? '00:00' : $st ), $tz );
		$end   = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', ( $ed ? $ed : $sd ) . ' ' . ( $all_day ? '00:00' : $et ), $tz );
		if ( $start ) {
			if ( ! $end || $end < $start ) {
				$end = $all_day ? $start : $start->modify( '+1 hour' );
			}
			if ( $all_day ) {
				$end = $end->modify( '+1 day' ); // Fin exclusive, comme dans le format ICS.
			}
			update_post_meta( $post_id, '_pcal_start', $start->getTimestamp() );
			update_post_meta( $post_id, '_pcal_end', $end->getTimestamp() );
		}
		update_post_meta( $post_id, '_pcal_all_day', $all_day ? 1 : 0 );
		update_post_meta( $post_id, '_pcal_location', sanitize_text_field( wp_unslash( $_POST['pcal_location'] ?? '' ) ) );
		update_post_meta( $post_id, '_pcal_url', esc_url_raw( wp_unslash( $_POST['pcal_url'] ?? '' ) ) );
		update_post_meta( $post_id, '_pcal_locked', empty( $_POST['pcal_locked'] ) ? 0 : 1 );
		pcal_bump_cache_version();
	}

	public static function columns( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				continue;
			}
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['pcal_when']   = __( "Date de l'événement", 'calendrier-maison' );
				$new['pcal_source'] = __( 'Source', 'calendrier-maison' );
			}
		}
		return $new;
	}

	public static function column_content( $column, $post_id ) {
		if ( 'pcal_when' === $column ) {
			echo esc_html( pcal_format_event_when( $post_id ) );
		} elseif ( 'pcal_source' === $column ) {
			$source = (string) get_post_meta( $post_id, '_pcal_source', true );
			echo esc_html( $source ? PCAL_Sources::label( $source ) : __( 'Manuel', 'calendrier-maison' ) );
			if ( get_post_meta( $post_id, '_pcal_locked', true ) ) {
				echo ' <span class="dashicons dashicons-lock" title="' . esc_attr__( 'Protégé', 'calendrier-maison' ) . '"></span>';
			}
		}
	}

	public static function disable_months( $disable, $post_type ) {
		return PCAL_POST_TYPE === $post_type ? true : $disable;
	}

	public static function sortable( $columns ) {
		$columns['pcal_when'] = 'pcal_start';
		return $columns;
	}

	public static function filters( $post_type ) {
		if ( PCAL_POST_TYPE !== $post_type ) {
			return;
		}
		wp_dropdown_categories(
			array(
				'taxonomy'        => PCAL_TAXONOMY,
				'name'            => PCAL_TAXONOMY,
				'value_field'     => 'slug',
				'show_option_all' => __( 'Toutes les catégories', 'calendrier-maison' ),
				'selected'        => sanitize_text_field( wp_unslash( $_GET[ PCAL_TAXONOMY ] ?? '' ) ),
				'hide_empty'      => false,
				'hierarchical'    => true,
			)
		);
		$period = sanitize_key( $_GET['pcal_period'] ?? 'upcoming' );
		echo '<select name="pcal_period">';
		foreach ( array( 'upcoming' => __( 'À venir', 'calendrier-maison' ), 'past' => __( 'Passés', 'calendrier-maison' ), 'all' => __( 'Toutes les dates', 'calendrier-maison' ) ) as $k => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $period, $k, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Liste admin : tri par date de l'événement et filtre « À venir » par défaut.
	 */
	public static function admin_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || PCAL_POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		global $pagenow;
		if ( 'edit.php' !== $pagenow ) {
			return;
		}
		$orderby = $query->get( 'orderby' );
		$period  = sanitize_key( $_GET['pcal_period'] ?? 'upcoming' );
		if ( ! $orderby || 'pcal_start' === $orderby ) {
			$query->set( 'meta_key', '_pcal_start' );
			$query->set( 'orderby', 'meta_value_num' );
			if ( ! isset( $_GET['order'] ) ) {
				$query->set( 'order', 'past' === $period ? 'DESC' : 'ASC' );
			}
		}
		if ( 'all' !== $period && ! $query->get( 's' ) ) {
			$query->set(
				'meta_query',
				array(
					array(
						'key'     => '_pcal_end',
						'value'   => time(),
						'compare' => 'past' === $period ? '<' : '>=',
						'type'    => 'NUMERIC',
					),
				)
			);
		}
	}
}
