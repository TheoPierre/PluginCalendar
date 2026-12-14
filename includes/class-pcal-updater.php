<?php
/**
 * Mises à jour depuis GitHub.
 *
 * Le plugin interroge la dernière « Release » publiée sur GitHub. Si sa version
 * est plus récente que celle installée, WordPress affiche la mise à jour dans
 * Extensions et Tableau de bord › Mises à jour, comme pour un plugin officiel.
 *
 * Grâce à l'en-tête « Update URI », WordPress ne confond jamais ce plugin
 * avec un plugin du répertoire officiel portant le même nom de dossier.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Updater {

	const REPO      = 'TheoPierre/PluginCalendar';
	const CACHE_KEY = 'pcal_github_release';
	const ASSET     = 'plugincalendar.zip';
	const SLUG      = 'calendrier-maison';

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_pcal_check_update', array( __CLASS__, 'force_check' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'forget_release' ), 10, 0 );
	}

	private static function basename() {
		return plugin_basename( PCAL_FILE );
	}

	/**
	 * Dernière release GitHub, mise en cache 6 h (1 h en cas d'erreur).
	 *
	 * @return array|null { version, package, url, notes, published }
	 */
	public static function latest( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return empty( $cached['version'] ) ? null : $cached;
			}
		}

		$response = wp_safe_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout'             => 10,
				'limit_response_size' => MB_IN_BYTES,
				'headers'             => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'PluginCalendar-updater',
				),
			)
		);

		$data = null;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$json = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $json ) && ! empty( $json['tag_name'] ) && empty( $json['draft'] ) && empty( $json['prerelease'] ) ) {
				$version = ltrim( (string) $json['tag_name'], 'vV' );
				if ( preg_match( '/^\d+(\.\d+){0,3}$/', $version ) ) {
					$package = '';
					foreach ( (array) ( $json['assets'] ?? array() ) as $asset ) {
						if ( self::ASSET === ( $asset['name'] ?? '' ) && self::is_github_url( $asset['browser_download_url'] ?? '' ) ) {
							$package = (string) $asset['browser_download_url'];
							break;
						}
					}
					if ( ! $package && self::is_github_url( $json['zipball_url'] ?? '' ) ) {
						$package = (string) $json['zipball_url'];
					}
					if ( $package ) {
						$data = array(
							'version'   => $version,
							'package'   => $package,
							'url'       => (string) ( $json['html_url'] ?? 'https://github.com/' . self::REPO ),
							'notes'     => (string) ( $json['body'] ?? '' ),
							'published' => (string) ( $json['published_at'] ?? '' ),
						);
					}
				}
			}
		}

		set_site_transient( self::CACHE_KEY, $data ? $data : array(), $data ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $data;
	}

	/** On n'accepte que des téléchargements en HTTPS hébergés par GitHub. */
	private static function is_github_url( $url ) {
		$url = (string) $url;
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return 0 === strpos( $url, 'https://' ) && (bool) preg_match( '/(^|\.)github(usercontent)?\.com$/', $host );
	}

	/** Filtre update_plugins_{hostname} (WordPress 5.8+). */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}
		$release = self::latest();
		if ( ! $release ) {
			return $update;
		}
		return array(
			'id'           => 'https://github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release['package'],
			'requires_php' => '7.4',
		);
	}

	/** Fenêtre « Voir les détails » avec les notes de version. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = self::latest();
		if ( ! $release ) {
			return $result;
		}
		$notes = $release['notes'] ? wpautop( esc_html( $release['notes'] ) ) : '<p>' . esc_html__( 'Aucune note pour cette version.', 'calendrier-maison' ) . '</p>';
		return (object) array(
			'name'          => 'PluginCalendar',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'Théo Pierre',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release['package'],
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'last_updated'  => $release['published'],
			'sections'      => array(
				'changelog' => $notes,
			),
		);
	}

	/**
	 * L'archive GitHub contient un dossier « TheoPierre-PluginCalendar-abc123 » :
	 * on le renomme en « calendrier-maison » pour remplacer le plugin en place.
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( is_wp_error( $source ) || empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		if ( ! $wp_filesystem || ! $wp_filesystem->exists( trailingslashit( $source ) . 'calendrier-maison.php' ) ) {
			return new WP_Error( 'pcal_bad_package', __( "L'archive de mise à jour ne contient pas PluginCalendar.", 'calendrier-maison' ) );
		}
		if ( $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return new WP_Error( 'pcal_rename_failed', __( 'Impossible de préparer le dossier de mise à jour.', 'calendrier-maison' ) );
	}

	/** Lien « Vérifier les mises à jour » sous le plugin dans Extensions. */
	public static function row_meta( $links, $file ) {
		if ( self::basename() === $file && current_user_can( 'update_plugins' ) ) {
			$url     = wp_nonce_url( admin_url( 'admin-post.php?action=pcal_check_update' ), 'pcal_check_update' );
			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Vérifier les mises à jour', 'calendrier-maison' ) . '</a>';
		}
		return $links;
	}

	public static function force_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'calendrier-maison' ) );
		}
		check_admin_referer( 'pcal_check_update' );
		self::clear_cache();
		self::latest( true );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php?plugin_status=all' ) );
		exit;
	}

	public static function forget_release() {
		delete_site_transient( self::CACHE_KEY );
	}

	public static function clear_cache() {
		delete_site_transient( self::CACHE_KEY );
		delete_site_transient( 'update_plugins' );
	}
}
