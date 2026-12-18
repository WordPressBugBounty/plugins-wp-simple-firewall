<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Services\Utilities\Time;

/**
 * Date calculations on Unix timestamps, for use in place of Carbon.
 *
 * Several plugins can each bundle this library and Carbon, and PHP loads only one copy of each class. A Carbon object
 * made by one plugin's copy fails the type checks in another plugin's code, so nothing here takes or returns Carbon:
 * only timestamps and strings.
 *
 * Another plugin's older copy of this class may be the one loaded, so don't add methods to it once released; add a new
 * class instead.
 */
class Timestamp {

	/**
	 * How long ago, or how far ahead, a timestamp is: "3 hours ago", "2 days from now". Units are whole and rounded
	 * down, and the largest one comes first; $parts sets how many units to show ("1 hour 30 minutes ago").
	 * Uses WordPress's own translated phrases.
	 */
	public static function Relative( int $ts, ?int $reference = null, int $parts = 1 ) :string {
		$reference = $reference ?? \time();
		$utc = new \DateTimeZone( 'UTC' );
		// Measured from the timestamp to the reference, as Carbon does, so months count the same way.
		$diff = ( new \DateTimeImmutable( '@'.$ts, $utc ) )->diff( new \DateTimeImmutable( '@'.$reference, $utc ) );

		$phrases = [];
		foreach (
			[
				'year'   => $diff->y,
				'month'  => $diff->m,
				'week'   => \intdiv( $diff->d, 7 ),
				'day'    => $diff->d%7,
				'hour'   => $diff->h,
				'minute' => $diff->i,
				'second' => $diff->s,
			] as $unit => $count
		) {
			if ( $count > 0 && \count( $phrases ) < \max( 1, $parts ) ) {
				$phrases[] = self::UnitPhrase( $unit, $count );
			}
		}
		if ( empty( $phrases ) ) {
			$phrases[] = self::UnitPhrase( 'second', 1 );
		}

		return \sprintf(
			/* translators: %s: Human-readable time difference. */
			$ts > $reference ? \__( '%s from now' ) : \__( '%s ago' ),
			\implode( ' ', $phrases )
		);
	}

	/**
	 * The first second of the hour, day, week (Monday), month or year containing the timestamp.
	 * @param string $timezone - a timezone name, or empty for the site's timezone
	 */
	public static function StartOf( string $unit, int $ts, string $timezone = '' ) :int {
		$date = ( new \DateTimeImmutable( '@'.$ts ) )->setTimezone( self::Zone( $timezone ) );
		switch ( $unit ) {
			case 'hour':
				// From the offset, as the hour clocks go back repeats and setTime() can't say which one is meant.
				return $ts - ( ( $ts + $date->getOffset() )%3600 + 3600 )%3600;
			case 'day':
				$date = $date->setTime( 0, 0 );
				break;
			case 'week':
				// Back to Monday first: where clocks change at midnight, a Sunday's midnight becomes 01:00.
				$date = $date->modify( '-'.( (int)$date->format( 'N' ) - 1 ).' days' )->setTime( 0, 0 );
				break;
			case 'month':
				$date = $date->setDate( (int)$date->format( 'Y' ), (int)$date->format( 'n' ), 1 )->setTime( 0, 0 );
				break;
			case 'year':
				$date = $date->setDate( (int)$date->format( 'Y' ), 1, 1 )->setTime( 0, 0 );
				break;
			default:
				throw new \InvalidArgumentException( 'Unsupported unit: '.$unit );
		}

		// Where clocks go back at midnight (e.g. Havana, the Azores), PHP picks the second midnight; the day began at
		// the first one, an hour earlier.
		$start = $date->getTimestamp();
		$hourBefore = ( new \DateTimeImmutable( '@'.( $start - 3600 ) ) )->setTimezone( $date->getTimezone() );
		return $hourBefore->format( 'Y-m-d' ) === $date->format( 'Y-m-d' ) ? $start - 3600 : $start;
	}

	/**
	 * The last second of the hour, day, week (Sunday), month or year containing the timestamp.
	 * @param string $timezone - a timezone name, or empty for the site's timezone
	 */
	public static function EndOf( string $unit, int $ts, string $timezone = '' ) :int {
		$start = self::StartOf( $unit, $ts, $timezone );
		// An hour is always 3600 seconds; longer units follow the calendar, so a day can be 23 or 25 hours.
		return $unit === 'hour' ? $start + 3599
			: self::StartOf( $unit, self::Shift( $start, '+1 '.$unit, $timezone ), $timezone ) - 1;
	}

	/**
	 * Moves a timestamp by a PHP relative format such as '-1 month' or '+2 weeks', on the calendar of the timezone, so
	 * days and months keep their local time across clock changes. Months overflow as in PHP: 31 January '+1 month' is
	 * 2 or 3 March.
	 * @param string $timezone - a timezone name, or empty for the site's timezone
	 */
	public static function Shift( int $ts, string $modifier, string $timezone = '' ) :int {
		$date = ( new \DateTimeImmutable( '@'.$ts ) )->setTimezone( self::Zone( $timezone ) );
		try {
			$shifted = @$date->modify( $modifier );
		}
		catch ( \Exception $e ) {
			$shifted = false;
		}
		if ( !$shifted instanceof \DateTimeImmutable ) {
			throw new \InvalidArgumentException( 'Invalid date modifier: '.$modifier );
		}
		return $shifted->getTimestamp();
	}

	/**
	 * The timestamp of a date and time string. A string without its own timezone is read in the given one.
	 * @param string $timezone - a timezone name, or empty for the site's timezone
	 * @throws \InvalidArgumentException
	 */
	public static function Parse( string $datetime, string $timezone = '' ) :int {
		try {
			$date = new \DateTimeImmutable( $datetime, self::Zone( $timezone ) );
		}
		catch ( \Exception $e ) {
			throw new \InvalidArgumentException( 'Invalid date: '.$datetime );
		}
		return $date->getTimestamp();
	}

	private static function Zone( string $timezone ) :\DateTimeZone {
		return empty( $timezone ) ? \wp_timezone() : new \DateTimeZone( $timezone );
	}

	/**
	 * The same phrases WordPress uses in human_time_diff(), so they're already translated.
	 */
	private static function UnitPhrase( string $unit, int $count ) :string {
		switch ( $unit ) {
			case 'year':
				/* translators: Time difference between two dates, in years. %s: Number of years. */
				$text = \_n( '%s year', '%s years', $count );
				break;
			case 'month':
				/* translators: Time difference between two dates, in months. %s: Number of months. */
				$text = \_n( '%s month', '%s months', $count );
				break;
			case 'week':
				/* translators: Time difference between two dates, in weeks. %s: Number of weeks. */
				$text = \_n( '%s week', '%s weeks', $count );
				break;
			case 'day':
				/* translators: Time difference between two dates, in days. %s: Number of days. */
				$text = \_n( '%s day', '%s days', $count );
				break;
			case 'hour':
				/* translators: Time difference between two dates, in hours. %s: Number of hours. */
				$text = \_n( '%s hour', '%s hours', $count );
				break;
			case 'minute':
				/* translators: Time difference between two dates, in minutes. %s: Number of minutes. */
				$text = \_n( '%s minute', '%s minutes', $count );
				break;
			default:
				/* translators: Time difference between two dates, in seconds. %s: Number of seconds. */
				$text = \_n( '%s second', '%s seconds', $count );
				break;
		}
		return \sprintf( $text, $count );
	}
}
