<?php
/**
 * The weekly Bump Bump Pass report: every request in Coordinator Review with a running clock, by office, with the days
 * left on the real clock and a link that signs the reader in and opens it. Goes out every Thursday at noon Eastern to
 * the address set under Archivist Settings.
 *
 * @package OAT
 */

defined( 'ABSPATH' ) || exit;

class OAT_Bbp_Report {

	const OPTION_TO   = 'oat_bbp_report_to';
	const OPTION_SENT = 'oat_bbp_report_sent';
	const DEFAULT_TO  = 'owbn-coords@owbn.net';
	const CRON        = 'oat_bbp_weekly_report';
	const ZONE        = 'America/New_York';
	const FROM        = 'OWbN Web <web@owbn.net>';

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'send_due' ) );
		add_action( 'oat_process_timers', array( __CLASS__, 'send_due' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Keeps one send booked for the next Thursday noon.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( self::next_slot( time() ), self::CRON );
		}
	}

	/**
	 * The valid addresses the report goes to. Unset means the Coordinators list; saved empty means off.
	 *
	 * @return string[]
	 */
	public static function addresses() {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) get_option( self::OPTION_TO, self::DEFAULT_TO ) ) as $address ) {
			$address = trim( $address );
			if ( '' !== $address && is_email( $address ) ) {
				$out[ strtolower( $address ) ] = $address;
			}
		}
		return array_values( $out );
	}

	// ── When ─────────────────────────────────────────────────────────

	/**
	 * The latest Thursday 12:00 Eastern that is not after a moment.
	 *
	 * @param int $now Timestamp.
	 * @return int Timestamp.
	 */
	public static function latest_slot( $now ) {
		$day = ( new DateTimeImmutable( '@' . (int) $now ) )->setTimezone( new DateTimeZone( self::ZONE ) )->setTime( 12, 0 );
		for ( $i = 0; $i < 8; $i++ ) {
			if ( '4' === $day->format( 'N' ) && $day->getTimestamp() <= $now ) {
				return $day->getTimestamp();
			}
			$day = $day->modify( '-1 day' );
		}
		return $day->getTimestamp();
	}

	/**
	 * The first Thursday 12:00 Eastern after a moment.
	 *
	 * @param int $now Timestamp.
	 * @return int Timestamp.
	 */
	public static function next_slot( $now ) {
		return ( new DateTimeImmutable( '@' . self::latest_slot( $now ) ) )->setTimezone( new DateTimeZone( self::ZONE ) )->modify( '+7 days' )->getTimestamp();
	}

	/**
	 * Sends this Thursday's report when it is due and has not gone out. Runs from its own cron event and, as a net, from
	 * the hourly timer run; a Thursday more than a day gone is not sent late.
	 *
	 * @param int $now Timestamp to act at; now when omitted.
	 * @return bool Whether it was sent.
	 */
	public static function send_due( $now = 0 ) {
		$now = is_numeric( $now ) && (int) $now > 0 ? (int) $now : time();
		self::schedule();
		$to = self::addresses();
		if ( ! $to ) {
			return false;
		}
		$slot = self::latest_slot( $now );
		if ( $now - $slot >= DAY_IN_SECONDS ) {
			return false;
		}
		$key  = gmdate( 'Y-m-d', $slot );
		$prev = get_option( self::OPTION_SENT, '' );
		if ( $key === $prev ) {
			return false;
		}
		update_option( self::OPTION_SENT, $key, false );
		if ( ! self::send_to( $to, $now ) ) {
			update_option( self::OPTION_SENT, $prev, false );
			return false;
		}
		return true;
	}

	/**
	 * Builds the report and emails it to each address.
	 *
	 * @param string[] $to          Addresses.
	 * @param int      $now         Timestamp for the days left.
	 * @param bool     $even_if_none Send even when nothing is waiting (a preview).
	 * @return bool True when it went to every address; false when nothing was waiting or a send failed.
	 */
	public static function send_to( array $to, $now = 0, $even_if_none = false ) {
		$now  = $now ? (int) $now : time();
		$rows = self::rows( $now );
		if ( ! $rows && ! $even_if_none ) {
			return false;
		}
		$subject = sprintf( '[OWbN] Bump Bump Pass: %d %s waiting on Coordinators', count( $rows ), 1 === count( $rows ) ? 'request' : 'requests' );
		$html    = self::html( $rows, $now );
		$text    = self::text( $rows, $now );
		$all     = true;
		foreach ( $to as $address ) {
			$all = OAT_Notify_Mail::send_html( $address, $subject, $html, $text, self::FROM ) && $all;
		}
		return $all;
	}

	// ── What ─────────────────────────────────────────────────────────

	/**
	 * The requests in Coordinator Review with a running Bump Bump Pass clock.
	 *
	 * @param int $now Timestamp for the days left.
	 * @return array[] Each: office, id, link, days (int, or null while the clock is held), sorted by office, days, id.
	 */
	public static function rows( $now ) {
		global $wpdb;
		$p     = $wpdb->prefix;
		$quiet = $wpdb->suppress_errors( true );
		$timers = $wpdb->get_results( "SELECT t.* FROM {$p}oat_timers t JOIN {$p}oat_entries e ON e.id = t.entry_id WHERE t.status = 'active' AND t.auto_action = 'auto_approve' AND e.status = 'pending' ORDER BY t.entry_id" );
		$rows   = array();
		foreach ( (array) $timers as $t ) {
			$entry = OAT_Entry::find( (int) $t->entry_id );
			if ( ! $entry ) {
				continue;
			}
			$offices = array_values( array_diff( OAT_Workflow_Engine::coordinator_offices( $entry ), array( 'archivist' ) ) );
			if ( ! $offices && ! empty( $entry->coordinator_genre ) ) {
				$offices = array( strtolower( $entry->coordinator_genre ) );
			}
			$due    = OAT_Bbp_Clock::effective_expires_at( $t );
			$rows[] = array(
				'office' => $offices ? implode( ' + ', array_map( array( 'OAT_Coordinator_Break', 'office_label' ), $offices ) ) : 'No office',
				'id'     => (int) $entry->id,
				'link'   => OAT_Workflow_Notify::entry_link( $entry ),
				'days'   => null === $due ? null : max( 0, (int) ceil( ( $due - $now ) / DAY_IN_SECONDS ) ),
			);
		}
		$wpdb->suppress_errors( $quiet );
		usort(
			$rows,
			function ( $a, $b ) {
				return array( $a['office'], null === $a['days'] ? PHP_INT_MAX : $a['days'], $a['id'] ) <=> array( $b['office'], null === $b['days'] ? PHP_INT_MAX : $b['days'], $b['id'] );
			}
		);
		return $rows;
	}

	/**
	 * Lines that explain why the numbers look the way they do: a stopped clock, and offices whose Coordinator is away.
	 *
	 * @param int $now Timestamp.
	 * @return string[]
	 */
	private static function notes( $now ) {
		$notes = array();
		foreach ( OAT_Bbp_Clock::windows( $now, $now ) as $w ) {
			if ( $w[0] <= $now && ( null === $w[1] || $w[1] > $now ) ) {
				$notes[] = 'The clock is stopped ' . ( null === $w[1] ? 'from ' . wp_date( 'F j', $w[0] ) . ' until the election window is closed' : 'from ' . wp_date( 'F j', $w[0] ) . ' through ' . wp_date( 'F j', $w[1] - 1 ) ) . ', so every number below already counts that.';
			}
		}
		$wpdb_quiet = $GLOBALS['wpdb']->suppress_errors( true );
		foreach ( OAT_Coordinator_Break::active() as $b ) {
			$modes   = OAT_Coordinator_Break::modes();
			$notes[] = OAT_Coordinator_Break::office_label( $b->office ) . ': ' . ( isset( $modes[ $b->mode ] ) ? $modes[ $b->mode ] : $b->mode ) . ( null !== $b->ends_at ? ', through ' . wp_date( 'F j', (int) $b->ends_at - 1 ) : ', until turned off' ) . '.' . ( '' !== trim( (string) $b->message ) ? ' ' . trim( $b->message ) : '' );
		}
		$GLOBALS['wpdb']->suppress_errors( $wpdb_quiet );
		return $notes;
	}

	/**
	 * @param int|null $days Days left.
	 * @return string
	 */
	private static function days_text( $days ) {
		if ( null === $days ) {
			return 'On hold';
		}
		if ( 0 === $days ) {
			return 'Due now';
		}
		return 1 === $days ? '1 day' : $days . ' days';
	}

	// ── The message ──────────────────────────────────────────────────

	/**
	 * @param array[] $rows Rows from rows().
	 * @param int     $now  Timestamp.
	 * @return string The email body as HTML, inline styles only.
	 */
	public static function html( array $rows, $now ) {
		$font  = 'font-family:Arial,Helvetica,sans-serif;';
		$count = count( $rows );
		$h     = '<div style="margin:0;padding:16px 0;background:#f0f0f1;' . $font . '">';
		$h    .= '<div style="max-width:720px;margin:0 auto;background:#ffffff;border:1px solid #dcdcde;">';
		$h    .= '<div style="padding:18px 22px;background:#1d2327;color:#ffffff;' . $font . '"><div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#a7aaad;">OWbN Archivist</div>';
		$h    .= '<div style="font-size:22px;font-weight:bold;margin-top:4px;">Bump Bump Pass: waiting on Coordinators</div>';
		$h    .= '<div style="font-size:13px;color:#c3c4c7;margin-top:4px;">' . esc_html( wp_date( 'l, F j, Y', $now ) ) . '</div></div>';
		$h    .= '<div style="padding:18px 22px 6px;font-size:15px;line-height:1.5;color:#1d2327;' . $font . '">';
		if ( $count ) {
			$h .= '<p style="margin:0 0 10px;"><strong>' . (int) $count . ( 1 === $count ? ' request is' : ' requests are' ) . '</strong> in Coordinator Review with the clock running. Days Remaining is the time left before the clock runs out.</p>';
			$h .= '<p style="margin:0 0 10px;">A request passes by itself when its clock runs out only if it has had two bumps and no rule on it is Elevated. Any other stays here for a Coordinator.</p>';
		} else {
			$h .= '<p style="margin:0 0 10px;">Nothing is waiting in Coordinator Review right now.</p>';
		}
		foreach ( self::notes( $now ) as $note ) {
			$h .= '<p style="margin:0 0 10px;padding:8px 10px;background:#fcf9e8;border-left:4px solid #dba617;font-size:14px;">' . esc_html( $note ) . '</p>';
		}
		$h .= '</div>';
		if ( $count ) {
			$cell = 'padding:8px 12px;text-align:left;vertical-align:top;word-wrap:break-word;' . $font;
			$h   .= '<div style="padding:6px 22px 18px;"><table role="presentation" cellpadding="0" cellspacing="0" border="0" style="width:100%;table-layout:fixed;border-collapse:collapse;font-size:14px;color:#1d2327;">';
			$h   .= '<thead><tr style="background:#3c434a;color:#ffffff;"><th style="' . $cell . 'width:44%;font-size:12px;letter-spacing:.5px;text-transform:uppercase;">Office</th><th style="' . $cell . 'width:26%;font-size:12px;letter-spacing:.5px;text-transform:uppercase;">Request #</th><th style="' . $cell . 'width:30%;font-size:12px;letter-spacing:.5px;text-transform:uppercase;">Days Remaining</th></tr></thead><tbody>';
			foreach ( $rows as $i => $r ) {
				$bg    = 0 === $i % 2 ? '#ffffff' : '#f6f7f7';
				$color = null === $r['days'] ? '#646970' : ( 0 === $r['days'] ? '#b32d2e' : '#1d2327' );
				$h    .= '<tr style="background:' . $bg . ';border-bottom:1px solid #e2e4e7;"><td style="' . $cell . '">' . esc_html( $r['office'] ) . '</td>';
				$h    .= '<td style="' . $cell . '"><a href="' . esc_url( $r['link'] ) . '" style="color:#2271b1;text-decoration:underline;">#' . (int) $r['id'] . '</a></td>';
				$h    .= '<td style="' . $cell . 'color:' . $color . ';font-weight:bold;">' . esc_html( self::days_text( $r['days'] ) ) . '</td></tr>';
			}
			$h .= '</tbody></table></div>';
		}
		$h .= '<div style="padding:12px 22px 18px;border-top:1px solid #e2e4e7;font-size:12px;line-height:1.5;color:#646970;' . $font . '">Sent every Thursday at noon Eastern from the Archivist. Each request number opens the request and signs you in with your OWbN account. ' . esc_html( OAT_Notify_Mail::FOOTER ) . '</div>';
		$h .= '</div></div>';
		return $h;
	}

	/**
	 * @param array[] $rows Rows from rows().
	 * @param int     $now  Timestamp.
	 * @return string The same report as plain text, for mail programs that show no HTML.
	 */
	public static function text( array $rows, $now ) {
		$lines   = array();
		$lines[] = 'Bump Bump Pass: waiting on Coordinators, ' . wp_date( 'l, F j, Y', $now );
		$lines[] = '';
		if ( ! $rows ) {
			$lines[] = 'Nothing is waiting in Coordinator Review right now.';
		} else {
			$lines[] = count( $rows ) . ( 1 === count( $rows ) ? ' request is' : ' requests are' ) . ' in Coordinator Review with the clock running.';
			$lines[] = 'A request passes by itself when its clock runs out only if it has had two bumps and no rule on it is Elevated.';
		}
		foreach ( self::notes( $now ) as $note ) {
			$lines[] = '';
			$lines[] = $note;
		}
		if ( $rows ) {
			$lines[] = '';
			foreach ( $rows as $r ) {
				$lines[] = $r['office'] . ' - #' . $r['id'] . ' - ' . self::days_text( $r['days'] );
				$lines[] = '  ' . $r['link'];
			}
		}
		$lines[] = '';
		$lines[] = OAT_Notify_Mail::FOOTER;
		return implode( "\n", $lines );
	}
}
