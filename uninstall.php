<?php
/**
 * Suppression de l'extension : efface les données seulement si l'option est cochée dans les réglages.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$pcal_settings = get_option( 'pcal_settings', array() );
wp_clear_scheduled_hook( 'pcal_sync_sources' );

if ( empty( $pcal_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$pcal_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'pcal_event' ) );
foreach ( $pcal_ids as $pcal_id ) {
	wp_delete_post( (int) $pcal_id, true );
}

$pcal_terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", 'pcal_category' ) );
foreach ( $pcal_terms as $pcal_term ) {
	$wpdb->delete( $wpdb->termmeta, array( 'term_id' => (int) $pcal_term ) );
	$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => (int) $pcal_term, 'taxonomy' => 'pcal_category' ) );
	$wpdb->delete( $wpdb->terms, array( 'term_id' => (int) $pcal_term ) );
}

foreach ( array( 'pcal_settings', 'pcal_sources', 'pcal_cache_version', 'pcal_flush_rewrite' ) as $pcal_option ) {
	delete_option( $pcal_option );
}
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_pcal\_%' OR option_name LIKE '\_transient\_timeout\_pcal\_%'" );
delete_site_transient( 'pcal_github_release' );
