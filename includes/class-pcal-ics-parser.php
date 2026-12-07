<?php
/**
 * Lecteur de fichiers iCalendar (RFC 5545), adapté aux exports Outlook.
 * Sans dépendance : découpe le fichier en composants et propriétés, puis convertit les dates.
 */

defined( 'ABSPATH' ) || exit;

class PCAL_ICS_Parser {

	/**
	 * Lit un contenu ICS.
	 *
	 * @return array{calendar:array,events:array}|WP_Error
	 */
	public static function parse( $content ) {
		$content = (string) $content;
		// Retire un éventuel BOM UTF-8 et convertit si le fichier n'est pas en UTF-8.
		$content = preg_replace( '/^\xEF\xBB\xBF/', '', $content );
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $content, 'UTF-8' ) ) {
			$content = mb_convert_encoding( $content, 'UTF-8', 'Windows-1252' );
		}
		if ( false === stripos( $content, 'BEGIN:VCALENDAR' ) ) {
			return new WP_Error( 'pcal_not_ics', __( "Ce fichier n'est pas un calendrier ICS valide.", 'calendrier-maison' ) );
		}

		$content = str_replace( array( "\r\n", "\r" ), "\n", $content );
		// Dépliage des lignes (une ligne qui commence par un espace ou une tabulation continue la précédente).
		$content = preg_replace( "/\n[ \t]/", '', $content );
		$lines   = explode( "\n", $content );

		$calendar = array();
		$events   = array();
		$stack    = array();
		$current  = null;

		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$prop = self::parse_line( $line );
			if ( ! $prop ) {
				continue;
			}
			if ( 'BEGIN' === $prop['name'] ) {
				$stack[] = strtoupper( $prop['value'] );
				if ( 'VEVENT' === end( $stack ) ) {
					$current = array();
				}
				continue;
			}
			if ( 'END' === $prop['name'] ) {
				$ended = array_pop( $stack );
				if ( 'VEVENT' === $ended && null !== $current ) {
					$events[] = $current;
					$current  = null;
				}
				continue;
			}

			$top = end( $stack );
			if ( 'VEVENT' === $top && null !== $current ) {
				$current[ $prop['name'] ][] = array(
					'params' => $prop['params'],
					'value'  => $prop['value'],
				);
			} elseif ( 'VCALENDAR' === $top ) {
				$calendar[ $prop['name'] ] = $prop['value'];
			}
			// Les propriétés des sous-composants (VALARM, VTIMEZONE…) sont ignorées.
		}

		return array(
			'calendar' => $calendar,
			'events'   => $events,
		);
	}

	/**
	 * Découpe « NOM;PARAM=val;PARAM2="a:b":VALEUR ».
	 */
	public static function parse_line( $line ) {
		$len      = strlen( $line );
		$in_quote = false;
		$colon    = -1;
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $line[ $i ];
			if ( '"' === $c ) {
				$in_quote = ! $in_quote;
			} elseif ( ':' === $c && ! $in_quote ) {
				$colon = $i;
				break;
			}
		}
		if ( $colon < 1 ) {
			return null;
		}
		$head  = substr( $line, 0, $colon );
		$value = (string) substr( $line, $colon + 1 );

		$parts    = array();
		$buf      = '';
		$in_quote = false;
		$hlen     = strlen( $head );
		for ( $i = 0; $i < $hlen; $i++ ) {
			$c = $head[ $i ];
			if ( '"' === $c ) {
				$in_quote = ! $in_quote;
				$buf     .= $c;
			} elseif ( ';' === $c && ! $in_quote ) {
				$parts[] = $buf;
				$buf     = '';
			} else {
				$buf .= $c;
			}
		}
		$parts[] = $buf;

		$name   = strtoupper( trim( array_shift( $parts ) ) );
		$params = array();
		foreach ( $parts as $p ) {
			$eq = strpos( $p, '=' );
			if ( false === $eq ) {
				continue;
			}
			$params[ strtoupper( trim( substr( $p, 0, $eq ) ) ) ] = trim( substr( $p, $eq + 1 ), '"' );
		}

		return array(
			'name'   => $name,
			'params' => $params,
			'value'  => $value,
		);
	}

	/**
	 * Décode un texte ICS (\n, \, \; \\).
	 */
	public static function unescape( $text ) {
		return strtr(
			(string) $text,
			array(
				'\\n'  => "\n",
				'\\N'  => "\n",
				'\\,'  => ',',
				'\\;'  => ';',
				'\\\\' => '\\',
			)
		);
	}

	/**
	 * Première valeur d'une propriété d'événement.
	 */
	public static function first( array $event, $name ) {
		return isset( $event[ $name ][0] ) ? $event[ $name ][0] : null;
	}

	public static function text( array $event, $name ) {
		$p = self::first( $event, $name );
		return $p ? trim( self::unescape( $p['value'] ) ) : '';
	}

	/**
	 * Convertit une valeur DATE ou DATE-TIME.
	 *
	 * @return array{date:DateTimeImmutable,all_day:bool}|null
	 */
	public static function parse_date( $prop, DateTimeZone $default_tz ) {
		if ( ! $prop ) {
			return null;
		}
		$value  = trim( $prop['value'] );
		$params = $prop['params'];

		// Date seule : « 20261207 ».
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) || ( isset( $params['VALUE'] ) && 'DATE' === strtoupper( $params['VALUE'] ) && preg_match( '/^(\d{4})(\d{2})(\d{2})/', $value, $m ) ) ) {
			$d = DateTimeImmutable::createFromFormat( '!Y-m-d', "$m[1]-$m[2]-$m[3]", $default_tz );
			return $d ? array( 'date' => $d, 'all_day' => true ) : null;
		}

		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z)?$/i', $value, $m ) ) {
			return null;
		}
		if ( ! empty( $m[7] ) ) {
			$tz = new DateTimeZone( 'UTC' );
		} elseif ( ! empty( $params['TZID'] ) ) {
			$tz = PCAL_Timezones::resolve( $params['TZID'], $default_tz );
		} else {
			$tz = $default_tz; // Heure « flottante ».
		}
		$sec = '' !== ( $m[6] ?? '' ) ? $m[6] : '00';
		$d   = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$sec", $tz );
		return $d ? array( 'date' => $d, 'all_day' => false ) : null;
	}

	/**
	 * Toutes les dates d'une propriété multiple (EXDATE, RDATE), valeurs séparées par des virgules incluses.
	 *
	 * @return DateTimeImmutable[]
	 */
	public static function parse_date_list( array $event, $name, DateTimeZone $default_tz ) {
		$out = array();
		if ( empty( $event[ $name ] ) ) {
			return $out;
		}
		foreach ( $event[ $name ] as $prop ) {
			foreach ( explode( ',', $prop['value'] ) as $value ) {
				$parsed = self::parse_date(
					array(
						'params' => $prop['params'],
						'value'  => $value,
					),
					$default_tz
				);
				if ( $parsed ) {
					$out[] = $parsed['date'];
				}
			}
		}
		return $out;
	}

	/**
	 * Durée ICS (« PT1H30M », « P1D ») en DateInterval.
	 */
	public static function parse_duration( $value ) {
		$value = strtoupper( trim( (string) $value ) );
		$neg   = false;
		if ( '' !== $value && ( '-' === $value[0] || '+' === $value[0] ) ) {
			$neg   = '-' === $value[0];
			$value = substr( $value, 1 );
		}
		try {
			$i         = new DateInterval( $value );
			$i->invert = $neg ? 1 : 0;
			return $i;
		} catch ( Exception $e ) {
			return null;
		}
	}
}
