<?php
/**
 * The stretches of the calendar in which the Bump Bump Pass clock does not run.
 *
 * The Character bylaws (Registration time frame) extend the 14-day period for the length of two windows: from the
 * 4th Thursday in November through January 3rd, and from the start of Genre Coordinator Elections until one week after
 * they conclude. A timer that falls across a window expires later by the part of the window it covers.
 *
 * @package OAT
 */

defined( 'ABSPATH' ) || exit;

class OAT_Bbp_Clock {

	const OPTION_ELECTIONS = 'oat_bbp_election_windows';

	/**
	 * Every window that touches a span of time, merged and in order.
	 *
	 * @param int     $from  Span start (timestamp).
	 * @param int     $to    Span end (timestamp).
	 * @param array[] $extra More windows to count, each array( start, end ).
	 * @return array[] Each is array( start, end ): start inclusive, end exclusive, end null while the window has no end yet.
	 */
	public static function windows( $from, $to, array $extra = array() ) {
		$tz      = wp_timezone();
		$first   = (int) ( new DateTimeImmutable( '@' . (int) $from ) )->setTimezone( $tz )->format( 'Y' ) - 1;
		$last    = (int) ( new DateTimeImmutable( '@' . (int) $to ) )->setTimezone( $tz )->format( 'Y' ) + 1;
		$windows = array();

		for ( $year = $first; $year <= $last; $year++ ) {
			$start     = ( new DateTimeImmutable( 'fourth thursday of november ' . $year, $tz ) )->setTime( 0, 0 );
			$end       = ( new DateTimeImmutable( ( $year + 1 ) . '-01-04', $tz ) )->setTime( 0, 0 );
			$windows[] = array( $start->getTimestamp(), $end->getTimestamp() );
		}

		foreach ( self::elections() as $election ) {
			$start = ( new DateTimeImmutable( $election['start'], $tz ) )->setTime( 0, 0 )->getTimestamp();
			$end   = null;
			if ( '' !== $election['end'] ) {
				$end = ( new DateTimeImmutable( $election['end'], $tz ) )->setTime( 0, 0 )->modify( '+8 days' )->getTimestamp();
			}
			$windows[] = array( $start, $end );
		}

		return self::merge( array_merge( $windows, $extra ) );
	}

	/**
	 * The election windows set under Archivist Settings.
	 *
	 * @return array[] Each is array( 'start' => Y-m-d, 'end' => Y-m-d or '' while the election runs ).
	 */
	public static function elections() {
		$stored = get_option( self::OPTION_ELECTIONS, array() );
		$out    = array();
		foreach ( (array) $stored as $row ) {
			if ( ! is_array( $row ) || empty( $row['start'] ) || ! self::is_date( $row['start'] ) ) {
				continue;
			}
			$end   = isset( $row['end'] ) && self::is_date( $row['end'] ) ? $row['end'] : '';
			$out[] = array(
				'start' => $row['start'],
				'end'   => $end,
			);
		}
		return $out;
	}

	/**
	 * Election windows from the settings text: one per line, "2027-03-01 to 2027-03-20", or only the start date while the
	 * election is still running.
	 *
	 * @param string $text Settings text.
	 * @return array[] As elections() returns them.
	 */
	public static function parse_elections( $text ) {
		$out = array();
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			if ( ! preg_match( '/(\d{4}-\d{2}-\d{2})(?:\s*(?:to|-|–)\s*(\d{4}-\d{2}-\d{2}))?/', $line, $m ) || ! self::is_date( $m[1] ) ) {
				continue;
			}
			$end = isset( $m[2] ) && self::is_date( $m[2] ) && $m[2] >= $m[1] ? $m[2] : '';
			if ( isset( $m[2] ) && '' === $end ) {
				continue;
			}
			$out[] = array(
				'start' => $m[1],
				'end'   => $end,
			);
		}
		return $out;
	}

	/**
	 * The settings text for the election windows.
	 *
	 * @return string
	 */
	public static function elections_text() {
		$lines = array();
		foreach ( self::elections() as $row ) {
			$lines[] = $row['start'] . ( '' !== $row['end'] ? ' to ' . $row['end'] : '' );
		}
		return implode( "\n", $lines );
	}

	/**
	 * When a timer is really due: its expiry plus the part of each window that falls between its start and that moment.
	 *
	 * @param object $timer A timer row (started_at, expires_at).
	 * @return int|null The timestamp, or null while a window with no end yet covers it (it is not due until that ends).
	 */
	public static function effective_expires_at( $timer ) {
		$started = (int) $timer->started_at;
		$base    = (int) $timer->expires_at;
		$due     = $base;
		$extra   = 'auto_approve' === ( $timer->auto_action ?? '' ) && isset( $timer->entry_id ) ? OAT_Coordinator_Break::pause_windows_for_timer( $timer ) : array();

		for ( $pass = 0; $pass < 20; $pass++ ) {
			$held = self::held_seconds( $started, $due, $extra );
			if ( null === $held ) {
				return null;
			}
			$next = $base + $held;
			if ( $next === $due ) {
				return $due;
			}
			$due = $next;
		}
		return $due;
	}

	/**
	 * What a request page shows as the timer's expiry: the day the clock really runs out, or a note while it is held.
	 *
	 * @param object $timer A timer row.
	 * @return int|string A timestamp, or text while the clock is held.
	 */
	public static function display_expires_at( $timer ) {
		if ( 'auto_approve' !== ( $timer->auto_action ?? '' ) ) {
			return (int) $timer->expires_at;
		}
		$due = self::effective_expires_at( $timer );
		return null === $due ? 'Clock held; it starts again when the break or window ends' : $due;
	}

	/**
	 * Whether a timer has run out, counting the windows.
	 *
	 * @param object $timer A timer row.
	 * @param int    $now   The moment to test; now when omitted.
	 * @return bool
	 */
	public static function is_due( $timer, $now = 0 ) {
		$due = self::effective_expires_at( $timer );
		return null !== $due && $due <= ( $now ? (int) $now : time() );
	}

	/**
	 * How much of a span the windows cover.
	 *
	 * @param int     $from  Span start.
	 * @param int     $to    Span end.
	 * @param array[] $extra More windows to count.
	 * @return int|null Seconds, or null when a window with no end yet begins inside the span.
	 */
	private static function held_seconds( $from, $to, array $extra = array() ) {
		$held = 0;
		foreach ( self::windows( $from, $to, $extra ) as $window ) {
			if ( $window[0] >= $to ) {
				continue;
			}
			if ( null === $window[1] ) {
				return null;
			}
			$held += max( 0, min( $window[1], $to ) - max( $window[0], $from ) );
		}
		return $held;
	}

	/**
	 * Sorts windows and joins the ones that touch or overlap.
	 *
	 * @param array[] $windows Windows, in any order.
	 * @return array[]
	 */
	private static function merge( $windows ) {
		usort(
			$windows,
			function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		$merged = array();
		foreach ( $windows as $window ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && ( null === $merged[ $last ][1] || $window[0] <= $merged[ $last ][1] ) ) {
				$merged[ $last ][1] = ( null === $merged[ $last ][1] || null === $window[1] ) ? null : max( $merged[ $last ][1], $window[1] );
				continue;
			}
			$merged[] = $window;
		}
		return $merged;
	}

	/**
	 * @param mixed $value A candidate Y-m-d date.
	 * @return bool
	 */
	private static function is_date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
}
