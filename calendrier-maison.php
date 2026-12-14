<?php
/**
 * Plugin Name:       PluginCalendar
 * Description:       Calendrier d'événements fait maison : import ICS (fichier ou URL Outlook synchronisée), catégories de couleur avec mots-clés, shortcode [calendrier] compatible Elementor (vues mois, semaine, liste, popup et affichage mobile).
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Théo Pierre
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       calendrier-maison
 * Update URI:        https://github.com/TheoPierre/PluginCalendar
 */

defined( 'ABSPATH' ) || exit;

define( 'PCAL_VERSION', '1.2.0' );
define( 'PCAL_FILE', __FILE__ );
define( 'PCAL_DIR', plugin_dir_path( __FILE__ ) );
define( 'PCAL_URL', plugin_dir_url( __FILE__ ) );

define( 'PCAL_POST_TYPE', 'pcal_event' );
define( 'PCAL_TAXONOMY', 'pcal_category' );

require_once PCAL_DIR . 'includes/functions.php';
require_once PCAL_DIR . 'includes/class-pcal-settings.php';
require_once PCAL_DIR . 'includes/class-pcal-timezones.php';
require_once PCAL_DIR . 'includes/class-pcal-ics-parser.php';
require_once PCAL_DIR . 'includes/class-pcal-rrule.php';
require_once PCAL_DIR . 'includes/class-pcal-post-types.php';
require_once PCAL_DIR . 'includes/class-pcal-categories.php';
require_once PCAL_DIR . 'includes/class-pcal-event-admin.php';
require_once PCAL_DIR . 'includes/class-pcal-importer.php';
require_once PCAL_DIR . 'includes/class-pcal-sources.php';
require_once PCAL_DIR . 'includes/class-pcal-admin-import.php';
require_once PCAL_DIR . 'includes/class-pcal-setup.php';
require_once PCAL_DIR . 'includes/class-pcal-rest.php';
require_once PCAL_DIR . 'includes/class-pcal-shortcodes.php';
require_once PCAL_DIR . 'includes/class-pcal-updater.php';

PCAL_Settings::init();
PCAL_Post_Types::init();
PCAL_Categories::init();
PCAL_Event_Admin::init();
PCAL_Sources::init();
PCAL_Admin_Import::init();
PCAL_Setup::init();
PCAL_REST::init();
PCAL_Shortcodes::init();
PCAL_Updater::init();

register_activation_hook( __FILE__, 'pcal_activate' );
register_deactivation_hook( __FILE__, 'pcal_deactivate' );

/**
 * Activation : enregistre les types de contenu, vide les règles de réécriture et planifie la synchro.
 */
function pcal_activate() {
	PCAL_Post_Types::register();
	flush_rewrite_rules();
	PCAL_Sources::reschedule();
	if ( ! get_option( 'pcal_setup_done' ) ) {
		update_option( 'pcal_setup_redirect', 1 );
	}
}

/**
 * Désactivation : retire la tâche planifiée.
 */
function pcal_deactivate() {
	wp_clear_scheduled_hook( PCAL_Sources::CRON_HOOK );
	flush_rewrite_rules();
}
