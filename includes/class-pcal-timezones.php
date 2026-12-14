<?php
/**
 * Conversion des fuseaux horaires Outlook (noms Windows) vers les fuseaux IANA.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_Timezones {

	/** Correspondances Windows → IANA les plus courantes (source : CLDR windowsZones). */
	const WINDOWS_MAP = array(
		'Romance Standard Time'          => 'Europe/Paris',
		'W. Europe Standard Time'        => 'Europe/Berlin',
		'Central Europe Standard Time'   => 'Europe/Budapest',
		'Central European Standard Time' => 'Europe/Warsaw',
		'GMT Standard Time'              => 'Europe/London',
		'Greenwich Standard Time'        => 'Atlantic/Reykjavik',
		'E. Europe Standard Time'        => 'Europe/Chisinau',
		'FLE Standard Time'              => 'Europe/Kiev',
		'GTB Standard Time'              => 'Europe/Bucharest',
		'Russian Standard Time'          => 'Europe/Moscow',
		'Morocco Standard Time'          => 'Africa/Casablanca',
		'W. Central Africa Standard Time' => 'Africa/Lagos',
		'South Africa Standard Time'     => 'Africa/Johannesburg',
		'Eastern Standard Time'          => 'America/New_York',
		'Central Standard Time'          => 'America/Chicago',
		'Mountain Standard Time'         => 'America/Denver',
		'US Mountain Standard Time'      => 'America/Phoenix',
		'Pacific Standard Time'          => 'America/Los_Angeles',
		'Atlantic Standard Time'         => 'America/Halifax',
		'Newfoundland Standard Time'     => 'America/St_Johns',
		'Canada Central Standard Time'   => 'America/Regina',
		'Alaskan Standard Time'          => 'America/Anchorage',
		'Hawaiian Standard Time'         => 'Pacific/Honolulu',
		'SA Pacific Standard Time'       => 'America/Bogota',
		'SA Western Standard Time'       => 'America/La_Paz',
		'SA Eastern Standard Time'       => 'America/Cayenne',
		'E. South America Standard Time' => 'America/Sao_Paulo',
		'Argentina Standard Time'        => 'America/Buenos_Aires',
		'Haiti Standard Time'            => 'America/Port-au-Prince',
		'Central America Standard Time'  => 'America/Guatemala',
		'Mexico Standard Time'           => 'America/Mexico_City',
		'Central Standard Time (Mexico)' => 'America/Mexico_City',
		'UTC'                            => 'UTC',
		'Coordinated Universal Time'     => 'UTC',
		'Arabian Standard Time'          => 'Asia/Dubai',
		'Mauritius Standard Time'        => 'Indian/Mauritius',
		'Arabic Standard Time'           => 'Asia/Baghdad',
		'Israel Standard Time'           => 'Asia/Jerusalem',
		'Egypt Standard Time'            => 'Africa/Cairo',
		'Turkey Standard Time'           => 'Europe/Istanbul',
		'India Standard Time'            => 'Asia/Calcutta',
		'China Standard Time'            => 'Asia/Shanghai',
		'Tokyo Standard Time'            => 'Asia/Tokyo',
		'Singapore Standard Time'        => 'Asia/Singapore',
		'AUS Eastern Standard Time'      => 'Australia/Sydney',
		'New Zealand Standard Time'      => 'Pacific/Auckland',
		'Reunion Standard Time'          => 'Indian/Reunion',
		'SE Asia Standard Time'          => 'Asia/Bangkok',
	);

	/** @var DateTimeZone[] */
	private static $resolved = array();

	/**
	 * Résout un TZID d'un fichier ICS. Renvoie le fuseau du site si inconnu.
	 */
	public static function resolve( $tzid, DateTimeZone $fallback ) {
		$tzid = trim( (string) $tzid, " \"'" );
		if ( '' === $tzid ) {
			return $fallback;
		}
		$cache_key = $tzid . '|' . $fallback->getName();
		if ( isset( self::$resolved[ $cache_key ] ) ) {
			return self::$resolved[ $cache_key ];
		}

		$zone = null;

		// Certains exports préfixent le nom IANA (ex. « /freeassociation.sourceforge.net/Europe/Paris »).
		if ( preg_match( '#([A-Za-z]+/[A-Za-z_\-]+(?:/[A-Za-z_\-]+)?)$#', $tzid, $m ) ) {
			$zone = self::try_zone( $m[1] );
		}
		if ( ! $zone ) {
			$zone = self::try_zone( $tzid );
		}
		if ( ! $zone && isset( self::WINDOWS_MAP[ $tzid ] ) ) {
			$zone = self::try_zone( self::WINDOWS_MAP[ $tzid ] );
		}
		if ( ! $zone && class_exists( 'IntlTimeZone' ) && method_exists( 'IntlTimeZone', 'getIDForWindowsID' ) ) {
			$id = @IntlTimeZone::getIDForWindowsID( $tzid ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $id ) {
				$zone = self::try_zone( $id );
			}
		}
		if ( ! $zone ) {
			$zone = $fallback;
		}
		self::$resolved[ $cache_key ] = $zone;
		return $zone;
	}

	private static function try_zone( $name ) {
		if ( ! in_array( $name, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true ) && 'UTC' !== $name ) {
			return null;
		}
		try {
			return new DateTimeZone( $name );
		} catch ( Exception $e ) {
			return null;
		}
	}
}
