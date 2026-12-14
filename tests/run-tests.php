<?php
/**
 * Tests d'intégration à lancer sur un WordPress de test (jamais en production : crée et supprime des événements).
 *
 * Usage : php tests/run-tests.php /chemin/vers/wordpress
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$wp_path = rtrim( $argv[1] ?? '', '/' );
if ( ! $wp_path || ! file_exists( $wp_path . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage : php tests/run-tests.php /chemin/vers/wordpress\n" );
	exit( 1 );
}
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
require $wp_path . '/wp-load.php';

if ( ! defined( 'PCAL_VERSION' ) ) {
	fwrite( STDERR, "L'extension PluginCalendar n'est pas active.\n" );
	exit( 1 );
}

$GLOBALS['pcal_fail'] = 0;
$GLOBALS['pcal_pass'] = 0;
function check( $label, $cond, $detail = '' ) {
	if ( $cond ) {
		++$GLOBALS['pcal_pass'];
		echo "  ok   $label\n";
	} else {
		++$GLOBALS['pcal_fail'];
		echo "  FAIL $label" . ( '' !== $detail ? " — $detail" : '' ) . "\n";
	}
}
function dates( array $list, $fmt = 'Y-m-d H:i' ) {
	return array_map(
		function ( $d ) use ( $fmt ) {
			return $d->format( $fmt );
		},
		$list
	);
}

/* ---------------- RRULE ---------------- */
echo "RRULE\n";
$tz   = new DateTimeZone( 'America/Montreal' );
$from = new DateTimeImmutable( '2026-01-01', $tz );
$to   = new DateTimeImmutable( '2028-01-01', $tz );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2026-01-13 18:00', $tz ), 'FREQ=MONTHLY;BYDAY=2TU;COUNT=4', $from, $to );
check( '2e mardi du mois', dates( $r, 'Y-m-d' ) === array( '2026-01-13', '2026-02-10', '2026-03-10', '2026-04-14' ), implode( ',', dates( $r, 'Y-m-d' ) ) );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2026-03-03 09:00', $tz ), 'FREQ=WEEKLY;BYDAY=TU;COUNT=3', $from, $to );
check( "Heure locale conservée au changement d'heure", dates( $r, 'H:i' ) === array( '09:00', '09:00', '09:00' ) && $r[0]->getOffset() !== $r[2]->getOffset() );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2026-12-25 00:00', $tz ), 'FREQ=YEARLY;BYMONTH=12;BYMONTHDAY=25', $from, $to );
check( 'Annuel 25 décembre', dates( $r, 'Y-m-d' ) === array( '2026-12-25', '2027-12-25' ) );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2026-01-31 10:00', $tz ), 'FREQ=MONTHLY;COUNT=4', $from, $to );
check( 'Mensuel le 31 (mois courts ignorés)', dates( $r, 'Y-m-d' ) === array( '2026-01-31', '2026-03-31', '2026-05-31', '2026-07-31' ), implode( ',', dates( $r, 'Y-m-d' ) ) );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2026-06-01 08:00', $tz ), 'FREQ=DAILY;INTERVAL=2;UNTIL=20260607', $from, $to );
check( 'Quotidien un jour sur deux avec UNTIL date', dates( $r, 'd' ) === array( '01', '03', '05', '07' ) );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2026-06-01 08:00', $tz ), 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;COUNT=4;WKST=SU', $from, $to );
check( 'Hebdo toutes les 2 semaines lun+mer', dates( $r, 'Y-m-d' ) === array( '2026-06-01', '2026-06-03', '2026-06-15', '2026-06-17' ), implode( ',', dates( $r, 'Y-m-d' ) ) );

$r = PCAL_RRule::expand( new DateTimeImmutable( '2020-01-06 08:00', $tz ), 'FREQ=WEEKLY;BYDAY=MO', new DateTimeImmutable( '2026-06-01', $tz ), new DateTimeImmutable( '2026-06-30', $tz ) );
check( 'Récurrence ancienne sans fin, fenêtre limitée', dates( $r, 'Y-m-d' ) === array( '2026-06-01', '2026-06-08', '2026-06-15', '2026-06-22', '2026-06-29' ) );

/* ---------------- Mots-clés ---------------- */
echo "Mots-clés\n";
check( '« FR » trouve « FR - Excel »', pcal_keyword_matches( 'FR', pcal_normalize_text( 'FR - Excel' ) ) );
check( '« FR » trouve « FR-WordPress-AS »', pcal_keyword_matches( 'FR', pcal_normalize_text( 'FR-WordPress-AS' ) ) );
check( '« FR » ne trouve pas « Frais »', ! pcal_keyword_matches( 'FR', pcal_normalize_text( 'Frais de dossier' ) ) );
check( 'Sans accents ni majuscules', pcal_keyword_matches( 'réunion', pcal_normalize_text( 'REUNION mensuelle' ) ) );

/* ---------------- Import ---------------- */
echo "Import\n";
// Nettoyage d'un précédent passage.
foreach ( get_posts( array( 'post_type' => PCAL_POST_TYPE, 'post_status' => array_keys( get_post_stati() ), 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( get_terms( array( 'taxonomy' => PCAL_TAXONOMY, 'hide_empty' => false, 'fields' => 'ids' ) ) as $tid ) {
	wp_delete_term( $tid, PCAL_TAXONOMY );
}
update_option( 'timezone_string', 'America/Montreal' );
update_option( PCAL_Settings::OPTION, PCAL_Settings::defaults() );
PCAL_Settings::flush_cache();

$cats = array();
foreach ( array( 'Formation' => array( '#dde1e4', 'FR', 1 ), 'Pratique libre' => array( '#a9b9d9', 'Pratique libre', 2 ), 'Interne' => array( '#fde68a', '', 3 ) ) as $name => $c ) {
	$t                 = wp_insert_term( $name, PCAL_TAXONOMY );
	$cats[ $name ]     = $t['term_id'];
	update_term_meta( $t['term_id'], 'pcal_color', $c[0] );
	update_term_meta( $t['term_id'], 'pcal_keywords', $c[1] );
	update_term_meta( $t['term_id'], 'pcal_priority', $c[2] );
}

$ics = file_get_contents( __DIR__ . '/fixtures/outlook-sample.ics' );
$res = PCAL_Importer::import( $ics, 'url-test' );
check( 'Import sans erreur', is_array( $res ), is_wp_error( $res ) ? $res->get_error_message() : '' );
check( '28 occurrences créées', 28 === $res['created'], wp_json_encode( $res ) );

$find = function ( $key ) {
	$ids = get_posts( array( 'post_type' => PCAL_POST_TYPE, 'post_status' => 'any', 'meta_key' => '_pcal_key', 'meta_value' => $key, 'fields' => 'ids' ) );
	return $ids ? $ids[0] : 0;
};
$fmt  = function ( $id, $meta = '_pcal_start' ) {
	return wp_date( 'Y-m-d H:i', (int) get_post_meta( $id, $meta, true ) );
};
$cat_names = function ( $id ) {
	return wp_get_post_terms( $id, PCAL_TAXONOMY, array( 'fields' => 'names' ) );
};

$id = $find( '040000008200E00074C5B7101A82E00800000000SIMPLE1' );
check( 'Heure Outlook (Eastern Standard Time) correcte', '2026-12-07 09:00' === $fmt( $id ) && '2026-12-07 12:00' === $fmt( $id, '_pcal_end' ), $fmt( $id ) );
check( 'Catégorie Formation via « FR »', array( 'Formation' ) === $cat_names( $id ) );
check( 'Lieu importé', 'Salle 2' === get_post_meta( $id, '_pcal_location', true ) );
check( 'Description : virgule échappée et lien cliquable', false !== strpos( get_post_field( 'post_content', $id ), 'PowerPoint, niveau 2' ) && false !== strpos( get_post_field( 'post_content', $id ), '<a href="https://exemple.org/inscription"' ) );

$weekly = get_posts( array( 'post_type' => PCAL_POST_TYPE, 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_pcal_uid', 'meta_value' => '040000008200E00074C5B7101A82E00800000000WEEKLY' ) );
check( 'Récurrence hebdo : 19 occurrences (2 EXDATE + 1 annulée retirées)', 19 === count( $weekly ), (string) count( $weekly ) );
$override = $find( '040000008200E00074C5B7101A82E00800000000WEEKLY|20261215T140000Z' );
check( 'Occurrence modifiée (RECURRENCE-ID) : nouvelle heure et titre', $override && '2026-12-15 10:00' === $fmt( $override ) && 'Pratique libre (salle B)' === get_the_title( $override ), $override ? $fmt( $override ) : 'introuvable' );
check( 'Occurrence modifiée garde la catégorie', array( 'Pratique libre' ) === $cat_names( $override ) );
check( 'EXDATE respectée (22 déc.)', ! $find( '040000008200E00074C5B7101A82E00800000000WEEKLY|20261222T140000Z' ) );
$march = $find( '040000008200E00074C5B7101A82E00800000000WEEKLY|20270330T130000Z' );
check( 'Après le passage à l\'heure d\'été : toujours 09:00', $march && '2027-03-30 09:00' === $fmt( $march ) );

$friday = get_posts( array( 'post_type' => PCAL_POST_TYPE, 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_pcal_uid', 'meta_value' => 'MONTHLY-LAST-FRIDAY' ) );
check( 'Dernier vendredi du mois, COUNT=4', 4 === count( $friday ) );
check( 'Catégorie via CATEGORIES Outlook', array( 'Interne' ) === $cat_names( $friday[0] ) );

$allday = $find( 'ALLDAY-MULTI' );
check( 'Journée entière sur plusieurs jours', get_post_meta( $allday, '_pcal_all_day', true ) && '2026-12-24 00:00' === $fmt( $allday ) && '2027-01-03 00:00' === $fmt( $allday, '_pcal_end' ) );
check( 'Privé ignoré', ! $find( 'PRIVATE-1' ) );
check( 'Annulé ignoré', ! $find( 'CANCELLED-1' ) );
check( '« Provisoire » (créneau sans détails) ignoré', ! $find( 'PROVISOIRE-1' ) );
check( 'Hors période ignoré', ! $find( 'FAR-PAST' ) );
$utc = $find( 'UTC-1' );
check( 'Heure UTC convertie + ligne repliée', '2026-12-03 13:00' === $fmt( $utc ) && false !== strpos( get_post_field( 'post_content', $utc ), 'plusieurs lignes' ) );
check( '« FR-WordPress-AS » classé Formation', array( 'Formation' ) === $cat_names( $utc ) );

echo "Réimport et doublons\n";
$res = PCAL_Importer::import( $ics, 'url-test' );
check( 'Réimport identique : 0 créé, 28 inchangés', 0 === $res['created'] && 28 === $res['unchanged'], wp_json_encode( $res ) );

$ics2 = str_replace( 'SUMMARY:FR - Excel Fonctions avancées - AS (6h)', 'SUMMARY:FR - Excel Fonctions avancées - AS (7h)', $ics );
$res  = PCAL_Importer::import( $ics2, 'url-test' );
check( 'Titre modifié dans Outlook : 1 mis à jour', 1 === $res['updated'] && 0 === $res['created'], wp_json_encode( $res ) );

update_post_meta( $id, '_pcal_locked', 1 );
$ics3 = str_replace( 'LOCATION:Salle 2', 'LOCATION:Salle 9', $ics2 );
$res  = PCAL_Importer::import( $ics3, 'url-test' );
check( 'Événement protégé non modifié', 'Salle 2' === get_post_meta( $id, '_pcal_location', true ) && 1 === $res['protected'], wp_json_encode( $res ) );

// Suppression dans Outlook → corbeille.
$ics4 = preg_replace( '/BEGIN:VEVENT\r\nUID:UTC-1.*?END:VEVENT\r\n/s', '', $ics3 );
$res  = PCAL_Importer::import( $ics4, 'url-test', array( 'delete_missing' => true ) );
check( 'Événement supprimé dans Outlook mis à la corbeille', 1 === $res['deleted'] && 'trash' === get_post_status( $utc ), wp_json_encode( $res ) );
$res = PCAL_Importer::import( $ics3, 'url-test', array( 'delete_missing' => true ) );
check( 'Il revient s\'il réapparaît', 'publish' === get_post_status( $utc ) && 1 === $res['updated'], wp_json_encode( $res ) );

// Supprimé à la main → pas recréé.
wp_trash_post( $allday );
$res = PCAL_Importer::import( $ics3, 'url-test' );
check( 'Supprimé à la main : pas recréé', 'trash' === get_post_status( $allday ) && 1 === $res['skipped'] && 0 === $res['created'], wp_json_encode( $res ) );

// Fichier importé puis même calendrier en URL : pas de doublon.
$res = PCAL_Importer::import( $ics3, 'file' );
check( 'Même calendrier par fichier : aucun doublon', 0 === $res['created'], wp_json_encode( $res ) );

echo "Créneaux « Provisoire » déjà importés\n";
$opts              = PCAL_Settings::get();
$opts['skip_busy'] = 0;
update_option( PCAL_Settings::OPTION, $opts );
PCAL_Settings::flush_cache();
PCAL_Importer::import( $ics3, 'file' );
$prov = $find( 'PROVISOIRE-1' );
check( 'Option désactivée : « Provisoire » importé', $prov && 'publish' === get_post_status( $prov ) );
$opts['skip_busy'] = 1;
update_option( PCAL_Settings::OPTION, $opts );
PCAL_Settings::flush_cache();
$res = PCAL_Importer::import( $ics3, 'file' );
check( 'Option réactivée : « Provisoire » retiré au réimport', 'trash' === get_post_status( $prov ) && 1 === $res['deleted'], wp_json_encode( $res ) );
check( 'Libellés reconnus', PCAL_Importer::is_busy_label( pcal_normalize_text( 'Occupé' ) ) && PCAL_Importer::is_busy_label( pcal_normalize_text( 'Absent du bureau' ) ) && ! PCAL_Importer::is_busy_label( pcal_normalize_text( 'Provisoire : réunion budget' ) ) );

// Créneau « Provisoire » déjà en base (ancienne version) : masqué à l'affichage puis nettoyé.
$ghost = wp_insert_post( array( 'post_type' => PCAL_POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Provisoire' ) );
update_post_meta( $ghost, '_pcal_start', strtotime( '2026-12-08 14:00:00 UTC' ) );
update_post_meta( $ghost, '_pcal_end', strtotime( '2026-12-08 17:00:00 UTC' ) );
update_post_meta( $ghost, '_pcal_key', 'GHOST' );
pcal_bump_cache_version();
$api = PCAL_REST::query( strtotime( '2026-12-08 00:00 UTC' ), strtotime( '2026-12-09 12:00 UTC' ) );
check( '« Provisoire » en base : jamais affiché', ! in_array( 'Provisoire', wp_list_pluck( $api, 'title' ), true ) );
check( 'Nettoyage : « Provisoire » mis à la corbeille', 1 === PCAL_Importer::cleanup_busy() && 'trash' === get_post_status( $ghost ) );

echo "REST\n";
$req = new WP_REST_Request( 'GET', '/pcal/v1/events' );
$req->set_query_params( array( 'start' => '2026-11-30', 'end' => '2027-01-04' ) );
$resp = rest_do_request( $req );
$data = $resp->get_data();
check( 'Réponse 200', 200 === $resp->get_status() );
$titles = wp_list_pluck( $data, 'title' );
check( 'Événements de décembre présents', in_array( 'FR - Exploiter pleinement PowerPoint - FB', $titles, true ) && in_array( 'Pratique libre (salle B)', $titles, true ) );
$first = null;
foreach ( $data as $e ) {
	if ( 'FR - Exploiter pleinement PowerPoint - FB' === $e['title'] ) {
		$first = $e;
	}
}
check( 'Heure locale sans décalage + couleur de catégorie', $first && '2026-12-07T09:00:00' === $first['start'] && '#dde1e4' === $first['backgroundColor'] );
$req->set_query_params( array( 'start' => '2026-11-30', 'end' => '2027-01-04', 'categories' => 'pratique-libre' ) );
$data = rest_do_request( $req )->get_data();
check( 'Filtre par catégorie', $data && count( $data ) === count( array_filter( $data, function ( $e ) { return 'Pratique libre' === $e['extendedProps']['categories'][0]['name']; } ) ) );
$req->set_query_params( array( 'start' => 'n/importe', 'end' => '2027-01-04' ) );
check( 'Période invalide → 400', 400 === rest_do_request( $req )->get_status() );

echo "Shortcodes\n";
$html = do_shortcode( '[calendrier categories="formation" vue="semaine"]' );
check( '[calendrier] produit le conteneur et la config', false !== strpos( $html, 'class="pcal-calendar"' ) && false !== strpos( $html, '&quot;view&quot;:&quot;week&quot;' ) );
check( 'Scripts chargés', wp_script_is( 'pcal-calendar', 'enqueued' ) );
$html = do_shortcode( '[calendrier taille="grande" largeur="1400"]' );
check( 'Taille et largeur appliquées', false !== strpos( $html, '--pcal-scale:1.15' ) && false !== strpos( $html, '--pcal-max-width:1400px' ) );
$html = do_shortcode( '[prochains_evenements nombre="3"]' );
check( '[prochains_evenements] liste 3 éléments', 3 === substr_count( $html, 'pcal-upcoming-item' ) );

echo "Recatégorisation\n";
update_term_meta( $cats['Interne'], 'pcal_keywords', 'Pratique' );
update_term_meta( $cats['Interne'], 'pcal_priority', 0 );
$n = PCAL_Importer::recategorize_all();
check( 'Nouveau mot-clé appliqué aux événements existants', $n > 0 && in_array( 'Interne', $cat_names( $override ), true ) );

echo "Mises à jour GitHub\n";
$pcal_fake = function ( $tag, $assets = array() ) {
	return function ( $pre, $args, $url ) use ( $tag, $assets ) {
		if ( false === strpos( $url, 'api.github.com/repos/TheoPierre/PluginCalendar/releases/latest' ) ) {
			return $pre;
		}
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(), 'cookies' => array(), 'body' => wp_json_encode( array(
			'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'body' => 'Notes', 'assets' => $assets,
			'zipball_url' => 'https://api.github.com/repos/TheoPierre/PluginCalendar/zipball/' . $tag,
		) ) );
	};
};
$base = plugin_basename( PCAL_FILE );
$f    = $pcal_fake( 'v99.0.0' );
add_filter( 'pre_http_request', $f, 10, 3 );
PCAL_Updater::forget_release();
$u = PCAL_Updater::check( false, array(), $base );
check( 'Nouvelle version détectée depuis la release', is_array( $u ) && '99.0.0' === $u['version'] && false !== strpos( $u['package'], 'zipball/v99.0.0' ) );
check( "Pas d'interférence avec les autres plugins", 'x' === PCAL_Updater::check( 'x', array(), 'autre/autre.php' ) );
remove_filter( 'pre_http_request', $f, 10 );
$f = $pcal_fake( 'v99.0.1', array( array( 'name' => 'plugincalendar.zip', 'browser_download_url' => 'https://github.com/TheoPierre/PluginCalendar/releases/download/v99.0.1/plugincalendar.zip' ) ) );
add_filter( 'pre_http_request', $f, 10, 3 );
$r = PCAL_Updater::latest( true );
check( 'Le zip joint à la release est préféré', $r && false !== strpos( $r['package'], 'releases/download/v99.0.1/plugincalendar.zip' ) );
remove_filter( 'pre_http_request', $f, 10 );
$f = $pcal_fake( 'v99.0.2', array( array( 'name' => 'plugincalendar.zip', 'browser_download_url' => 'https://evil.example.com/plugincalendar.zip' ) ) );
add_filter( 'pre_http_request', $f, 10, 3 );
$r = PCAL_Updater::latest( true );
check( 'Téléchargement hors GitHub refusé', $r && 0 === strpos( $r['package'], 'https://api.github.com/' ) );
remove_filter( 'pre_http_request', $f, 10 );
PCAL_Updater::forget_release();
$hdr = get_file_data( PCAL_FILE, array( 'u' => 'Update URI', 'v' => 'Version' ) );
check( 'En-tête Update URI et version cohérente', 'https://github.com/TheoPierre/PluginCalendar' === $hdr['u'] && PCAL_VERSION === $hdr['v'] );

printf( "\n%d réussis, %d échoués\n", $GLOBALS['pcal_pass'], $GLOBALS['pcal_fail'] );
exit( $GLOBALS['pcal_fail'] ? 1 : 0 );
