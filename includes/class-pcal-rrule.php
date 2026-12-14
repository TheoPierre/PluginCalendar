<?php
/**
 * Dépliage des règles de récurrence RRULE (RFC 5545).
 * Gère les règles produites par Outlook : FREQ DAILY/WEEKLY/MONTHLY/YEARLY, INTERVAL, COUNT, UNTIL,
 * BYDAY (avec rang, ex. 2TU ou -1FR), BYMONTHDAY, BYMONTH, BYSETPOS, WKST.
 * L'heure locale de DTSTART est conservée à chaque occurrence (pas de décalage au changement d'heure).
 */

defined( 'ABSPATH' ) || exit;

class PCAL_RRule {

	const MAX_PERIODS     = 60000;
	const MAX_OCCURRENCES = 3000;

	const DAYS = array( 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7 );

	/**
	 * Analyse une chaîne RRULE.
	 */
	public static function parse( $rrule ) {
		$rule = array(
			'FREQ'       => '',
			'INTERVAL'   => 1,
			'COUNT'      => 0,
			'UNTIL'      => '',
			'BYDAY'      => array(),
			'BYMONTHDAY' => array(),
			'BYMONTH'    => array(),
			'BYSETPOS'   => array(),
			'WKST'       => 1,
		);
		$rrule = preg_replace( '/^RRULE:/i', '', trim( (string) $rrule ) );
		foreach ( explode( ';', $rrule ) as $part ) {
			if ( false === strpos( $part, '=' ) ) {
				continue;
			}
			list( $k, $v ) = array_map( 'trim', explode( '=', $part, 2 ) );
			$k             = strtoupper( $k );
			$v             = strtoupper( $v );
			switch ( $k ) {
				case 'FREQ':
					$rule['FREQ'] = $v;
					break;
				case 'INTERVAL':
					$rule['INTERVAL'] = max( 1, (int) $v );
					break;
				case 'COUNT':
					$rule['COUNT'] = max( 0, (int) $v );
					break;
				case 'UNTIL':
					$rule['UNTIL'] = $v;
					break;
				case 'WKST':
					$rule['WKST'] = self::DAYS[ $v ] ?? 1;
					break;
				case 'BYDAY':
					foreach ( explode( ',', $v ) as $d ) {
						if ( preg_match( '/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', trim( $d ), $m ) ) {
							$rule['BYDAY'][] = array( (int) ( '' !== $m[1] ? $m[1] : 0 ), self::DAYS[ $m[2] ] );
						}
					}
					break;
				case 'BYMONTHDAY':
				case 'BYMONTH':
				case 'BYSETPOS':
					foreach ( explode( ',', $v ) as $n ) {
						if ( is_numeric( trim( $n ) ) && 0 !== (int) $n ) {
							$rule[ $k ][] = (int) $n;
						}
					}
					break;
			}
		}
		return $rule;
	}

	/**
	 * Occurrences dont le début tombe dans [$from, $to].
	 *
	 * @return DateTimeImmutable[]
	 */
	public static function expand( DateTimeImmutable $dtstart, $rrule, DateTimeImmutable $from, DateTimeImmutable $to ) {
		$rule = is_array( $rrule ) ? $rrule : self::parse( $rrule );
		if ( ! in_array( $rule['FREQ'], array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			return $dtstart >= $from && $dtstart <= $to ? array( $dtstart ) : array();
		}

		$tz    = $dtstart->getTimezone();
		$time  = $dtstart->format( 'H:i:s' );
		$until = self::parse_until( $rule['UNTIL'], $tz );
		$start = new DateTimeImmutable( $dtstart->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );

		$out   = array();
		$count = 0;

		for ( $n = 0; $n < self::MAX_PERIODS; $n++ ) {
			list( $period_start, $days ) = self::period( $rule, $start, $n );

			// Fin de période au-delà de la fenêtre et de UNTIL : plus rien à trouver.
			if ( $period_start->format( 'Y-m-d' ) > $to->format( 'Y-m-d' ) && empty( $days ) ) {
				break;
			}

			sort( $days );
			$days = array_values( array_unique( $days ) );
			if ( $rule['BYSETPOS'] ) {
				$days = self::apply_setpos( $days, $rule['BYSETPOS'] );
			}

			foreach ( $days as $ymd ) {
				$dt = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $ymd . ' ' . $time, $tz );
				if ( ! $dt || $dt < $dtstart ) {
					continue;
				}
				if ( $until && $dt > $until ) {
					return $out;
				}
				++$count;
				if ( $rule['COUNT'] && $count > $rule['COUNT'] ) {
					return $out;
				}
				if ( $dt > $to ) {
					return $out;
				}
				if ( $dt >= $from ) {
					$out[] = $dt;
					if ( count( $out ) >= self::MAX_OCCURRENCES ) {
						return $out;
					}
				}
			}
		}
		return $out;
	}

	private static function parse_until( $value, DateTimeZone $tz ) {
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) ) {
			return DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', "$m[1]-$m[2]-$m[3] 23:59:59", $tz ) ?: null;
		}
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $value, $m ) ) {
			$zone = 'Z' === $m[7] ? new DateTimeZone( 'UTC' ) : $tz;
			return DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]", $zone ) ?: null;
		}
		return null;
	}

	/**
	 * Jours candidats (« Y-m-d ») de la n-ième période.
	 *
	 * @return array{0:DateTimeImmutable,1:string[]}
	 */
	private static function period( array $rule, DateTimeImmutable $start, $n ) {
		$step = $n * $rule['INTERVAL'];
		$days = array();

		switch ( $rule['FREQ'] ) {
			case 'DAILY':
				$d    = $start->modify( "+$step days" );
				$days = self::filter( array( $d ), $rule, true );
				return array( $d, $days );

			case 'WEEKLY':
				$back       = ( (int) $start->format( 'N' ) - $rule['WKST'] + 7 ) % 7;
				$week_start = $start->modify( "-$back days" )->modify( '+' . ( $step * 7 ) . ' days' );
				$weekdays   = $rule['BYDAY'] ? array_column( $rule['BYDAY'], 1 ) : array( (int) $start->format( 'N' ) );
				$cands      = array();
				foreach ( $weekdays as $wd ) {
					$cands[] = $week_start->modify( '+' . ( ( $wd - $rule['WKST'] + 7 ) % 7 ) . ' days' );
				}
				$cands = self::filter( $cands, $rule, false );
				return array( $week_start, $cands );

			case 'MONTHLY':
				$first = $start->modify( 'first day of this month' )->modify( "+$step months" );
				if ( $rule['BYMONTH'] && ! in_array( (int) $first->format( 'n' ), $rule['BYMONTH'], true ) ) {
					return array( $first, array() );
				}
				return array( $first, self::month_days( $rule, $first, (int) $start->format( 'j' ) ) );

			case 'YEARLY':
			default:
				$year  = (int) $start->format( 'Y' ) + $step;
				$first = new DateTimeImmutable( sprintf( '%04d-01-01', $year ), new DateTimeZone( 'UTC' ) );
				if ( ! $rule['BYMONTH'] && ! $rule['BYMONTHDAY'] && $rule['BYDAY'] ) {
					return array( $first, self::year_weekdays( $rule, $year ) );
				}
				$months = $rule['BYMONTH'] ? $rule['BYMONTH'] : array( (int) $start->format( 'n' ) );
				foreach ( $months as $mo ) {
					$mfirst = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $mo ), new DateTimeZone( 'UTC' ) );
					$days   = array_merge( $days, self::month_days( $rule, $mfirst, (int) $start->format( 'j' ) ) );
				}
				return array( $first, $days );
		}
	}

	/**
	 * Jours d'un mois correspondant à BYMONTHDAY / BYDAY (ou au jour de DTSTART à défaut).
	 */
	private static function month_days( array $rule, DateTimeImmutable $first, $default_day ) {
		$ym   = $first->format( 'Y-m' );
		$dim  = (int) $first->format( 't' );
		$by_md = null;
		$by_d  = null;

		if ( $rule['BYMONTHDAY'] ) {
			$by_md = array();
			foreach ( $rule['BYMONTHDAY'] as $md ) {
				$day = $md > 0 ? $md : $dim + $md + 1;
				if ( $day >= 1 && $day <= $dim ) {
					$by_md[] = sprintf( '%s-%02d', $ym, $day );
				}
			}
		}
		if ( $rule['BYDAY'] ) {
			$by_d = array();
			foreach ( $rule['BYDAY'] as $bd ) {
				list( $ord, $wd ) = $bd;
				$matches          = array();
				for ( $day = 1; $day <= $dim; $day++ ) {
					if ( (int) gmdate( 'N', gmmktime( 0, 0, 0, (int) $first->format( 'n' ), $day, (int) $first->format( 'Y' ) ) ) === $wd ) {
						$matches[] = sprintf( '%s-%02d', $ym, $day );
					}
				}
				if ( 0 === $ord ) {
					$by_d = array_merge( $by_d, $matches );
				} else {
					$idx = $ord > 0 ? $ord - 1 : count( $matches ) + $ord;
					if ( isset( $matches[ $idx ] ) ) {
						$by_d[] = $matches[ $idx ];
					}
				}
			}
		}

		if ( null !== $by_md && null !== $by_d ) {
			return array_values( array_intersect( $by_md, $by_d ) );
		}
		if ( null !== $by_md ) {
			return $by_md;
		}
		if ( null !== $by_d ) {
			return $by_d;
		}
		return $default_day <= $dim ? array( sprintf( '%s-%02d', $ym, $default_day ) ) : array();
	}

	/**
	 * Règle annuelle avec BYDAY sans mois : rang relatif à l'année.
	 */
	private static function year_weekdays( array $rule, $year ) {
		$out = array();
		foreach ( $rule['BYDAY'] as $bd ) {
			list( $ord, $wd ) = $bd;
			$matches          = array();
			$d                = new DateTimeImmutable( sprintf( '%04d-01-01', $year ), new DateTimeZone( 'UTC' ) );
			$d                = $d->modify( '+' . ( ( $wd - (int) $d->format( 'N' ) + 7 ) % 7 ) . ' days' );
			while ( (int) $d->format( 'Y' ) === $year ) {
				$matches[] = $d->format( 'Y-m-d' );
				$d         = $d->modify( '+7 days' );
			}
			if ( 0 === $ord ) {
				$out = array_merge( $out, $matches );
			} else {
				$idx = $ord > 0 ? $ord - 1 : count( $matches ) + $ord;
				if ( isset( $matches[ $idx ] ) ) {
					$out[] = $matches[ $idx ];
				}
			}
		}
		return $out;
	}

	/**
	 * Filtres BYMONTH / BYMONTHDAY / BYDAY pour les fréquences DAILY et WEEKLY.
	 *
	 * @param DateTimeImmutable[] $dates
	 * @return string[]
	 */
	private static function filter( array $dates, array $rule, $check_byday ) {
		$out = array();
		foreach ( $dates as $d ) {
			if ( $rule['BYMONTH'] && ! in_array( (int) $d->format( 'n' ), $rule['BYMONTH'], true ) ) {
				continue;
			}
			if ( $rule['BYMONTHDAY'] ) {
				$dim = (int) $d->format( 't' );
				$j   = (int) $d->format( 'j' );
				$ok  = false;
				foreach ( $rule['BYMONTHDAY'] as $md ) {
					if ( $md === $j || ( $md < 0 && $dim + $md + 1 === $j ) ) {
						$ok = true;
					}
				}
				if ( ! $ok ) {
					continue;
				}
			}
			if ( $check_byday && $rule['BYDAY'] && ! in_array( (int) $d->format( 'N' ), array_column( $rule['BYDAY'], 1 ), true ) ) {
				continue;
			}
			$out[] = $d->format( 'Y-m-d' );
		}
		return $out;
	}

	private static function apply_setpos( array $days, array $setpos ) {
		$out = array();
		$n   = count( $days );
		foreach ( $setpos as $pos ) {
			$idx = $pos > 0 ? $pos - 1 : $n + $pos;
			if ( isset( $days[ $idx ] ) ) {
				$out[] = $days[ $idx ];
			}
		}
		sort( $out );
		return array_values( array_unique( $out ) );
	}
}
