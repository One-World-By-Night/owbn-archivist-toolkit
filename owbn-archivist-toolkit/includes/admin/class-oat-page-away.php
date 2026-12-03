<?php
/**
 * The Away page: a coordinator says what happens to their requests while they are away.
 *
 * Coordinators see their own offices; the Archivist and Exec can pick any office, to set or end a break for a
 * coordinator who forgot.
 *
 * @package OAT
 */

defined( 'ABSPATH' ) || exit;

class OAT_Page_Away {

	const PAGE = 'oat-away';

	/**
	 * Handles the Start and End buttons.
	 */
	public static function maybe_handle() {
		if ( ! isset( $_POST['oat_away_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['oat_away_nonce'] ) ), 'oat_away' ) ) {
			return;
		}
		$actor  = get_current_user_id();
		$task   = isset( $_POST['oat_away_task'] ) ? sanitize_key( wp_unslash( $_POST['oat_away_task'] ) ) : '';
		$office = isset( $_POST['oat_away_office'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['oat_away_office'] ) ) ) : '';

		if ( 'end' === $task ) {
			$result = OAT_Coordinator_Break::end( $actor, isset( $_POST['oat_away_id'] ) ? (int) $_POST['oat_away_id'] : 0 );
			self::back( $office, is_wp_error( $result ) ? 'error=' . rawurlencode( $result->get_error_message() ) : 'done=ended' );
		}
		if ( 'start' !== $task ) {
			return;
		}

		$mode     = isset( $_POST['oat_away_mode'] ) ? sanitize_key( wp_unslash( $_POST['oat_away_mode'] ) ) : '';
		$args     = array(
			'starts_at' => self::date_to_time( isset( $_POST['oat_away_from'] ) ? sanitize_text_field( wp_unslash( $_POST['oat_away_from'] ) ) : '' ),
			'ends_at'   => self::date_to_time( isset( $_POST['oat_away_until'] ) ? sanitize_text_field( wp_unslash( $_POST['oat_away_until'] ) ) : '', true ),
			'message'   => isset( $_POST['oat_away_message'] ) ? wp_unslash( $_POST['oat_away_message'] ) : '',
		);
		$email    = isset( $_POST['oat_away_delegate'] ) ? sanitize_email( wp_unslash( $_POST['oat_away_delegate'] ) ) : '';
		$delegate = '' !== $email ? get_user_by( 'email', $email ) : false;
		if ( $delegate ) {
			$args['delegate_user_id'] = (int) $delegate->ID;
		} elseif ( OAT_Coordinator_Break::MODE_DELEGATE === $mode ) {
			self::back( $office, 'error=' . rawurlencode( 'No account has that email address.' ) );
		}

		$result = OAT_Coordinator_Break::start( $actor, self::owner_for( $actor, $office ), $office, $mode, $args );
		self::back( $office, is_wp_error( $result ) ? 'error=' . rawurlencode( $result->get_error_message() ) : 'done=started' );
	}

	public static function render() {
		$user_id = get_current_user_id();
		$seats   = OAT_Coordinator_Break::seats( $user_id );
		$over    = OAT_Coordinator_Break::is_oversight( $user_id );
		if ( ! $seats && ! $over ) {
			wp_die( esc_html__( 'This page is for coordinators, Exec and the Archivist.', 'owbn-archivist-toolkit' ) );
		}

		$offices = array_keys( $seats );
		if ( $over ) {
			$offices = array_keys( OAT_Workflow_Engine::coordinator_slugs() );
			sort( $offices );
			$pick = isset( $_GET['office'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['office'] ) ) ) : '';
			if ( ! $pick && $seats ) {
				$pick = (string) array_key_first( $seats );
			}
			if ( ! $pick && $offices ) {
				$pick = (string) reset( $offices );
			}
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'Away', 'owbn-archivist-toolkit' ) . '</h1>';
		if ( ! empty( $_GET['done'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( 'ended' === $_GET['done'] ? 'The break is over.' : 'The break is set.' ) . '</p></div>';
		}
		if ( ! empty( $_GET['error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Say what happens to the requests waiting on your office while you are away. One break per office at a time; starting a new one ends the old one.', 'owbn-archivist-toolkit' ) . '</p>';

		if ( $over ) {
			echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><label for="oat-away-office"><strong>Office</strong></label> <select name="office" id="oat-away-office" onchange="this.form.submit()">';
			foreach ( $offices as $slug ) {
				echo '<option value="' . esc_attr( $slug ) . '"' . selected( $pick, $slug, false ) . '>' . esc_html( OAT_Coordinator_Break::office_label( $slug ) ) . '</option>';
			}
			echo '</select> <noscript><button class="button">Show</button></noscript></form>';
			$offices = $pick ? array( $pick ) : array();
		}

		foreach ( $offices as $office ) {
			self::render_office( $user_id, $office, $over, isset( $seats[ $office ] ) ? $seats[ $office ] : 'coordinator' );
		}
		if ( $over ) {
			self::render_running();
		}
		echo '</div>';
	}

	private static function render_office( $user_id, $office, $over, $seat ) {
		echo '<div class="card" style="max-width:760px;margin-top:16px"><h2 style="margin-top:0">' . esc_html( OAT_Coordinator_Break::office_label( $office ) ) . '</h2>';

		$open = $over ? OAT_Coordinator_Break::open_for_office( $office ) : OAT_Coordinator_Break::open_for( $user_id, $office );
		foreach ( $open as $row ) {
			echo '<p><strong>' . esc_html( self::describe( $row ) ) . '</strong></p>';
			echo '<form method="post">';
			wp_nonce_field( 'oat_away', 'oat_away_nonce' );
			echo '<input type="hidden" name="oat_away_task" value="end"><input type="hidden" name="oat_away_id" value="' . (int) $row->id . '"><input type="hidden" name="oat_away_office" value="' . esc_attr( $office ) . '">';
			echo '<button class="button button-primary">Turn it off</button></form>';
		}
		if ( ! $open ) {
			echo '<p>No break set. Requests wait on you as usual.</p>';
		}

		$modes = OAT_Coordinator_Break::modes();
		if ( ! $over && 'coordinator' !== $seat ) {
			$modes = array_intersect_key( $modes, array( OAT_Coordinator_Break::MODE_DELEGATE => true ) );
		}
		echo '<h3>' . esc_html( $open ? 'Replace it with another' : 'Set a break' ) . '</h3><form method="post">';
		wp_nonce_field( 'oat_away', 'oat_away_nonce' );
		echo '<input type="hidden" name="oat_away_task" value="start"><input type="hidden" name="oat_away_office" value="' . esc_attr( $office ) . '">';
		echo '<fieldset style="margin-bottom:10px">';
		foreach ( $modes as $mode => $label ) {
			echo '<p><label><input type="radio" name="oat_away_mode" value="' . esc_attr( $mode ) . '" required> <strong>' . esc_html( $label ) . '</strong></label><br><span class="description" style="margin-left:24px">' . esc_html( self::explain( $mode ) ) . '</span></p>';
		}
		echo '</fieldset>';
		echo '<p><label>Start date <input type="date" name="oat_away_from"></label> <span class="description">(blank = now)</span> &nbsp; <label>End date <input type="date" name="oat_away_until"></label> <span class="description">(blank = until I turn it off)</span></p>';
		echo '<p><label>Delegate (email of their account) <input type="email" name="oat_away_delegate" class="regular-text" placeholder="name@example.org"></label> <span class="description">only for Delegate</span></p>';
		echo '<p><label>Message <span class="description">(goes in the Thursday report and the delegate email; the requester reads it on their request and in an email)</span><br><textarea name="oat_away_message" rows="3" class="large-text" maxlength="600"></textarea></label></p>';
		echo '<button class="button button-primary">' . esc_html( $open ? 'Replace the break' : 'Start the break' ) . '</button></form>';

		$history = OAT_Coordinator_Break::history( $office, 8 );
		if ( $history ) {
			echo '<h3>Recent</h3><table class="widefat striped"><thead><tr><th>Who</th><th>What</th><th>From</th><th>To</th></tr></thead><tbody>';
			foreach ( $history as $row ) {
				$who = get_userdata( (int) $row->user_id );
				echo '<tr><td>' . esc_html( $who ? $who->display_name : '#' . (int) $row->user_id ) . '</td><td>' . esc_html( self::describe( $row, false ) ) . '</td><td>' . esc_html( wp_date( 'M j, Y', (int) $row->starts_at ) ) . '</td><td>' . esc_html( self::to_text( $row ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	private static function render_running() {
		$rows = OAT_Coordinator_Break::active();
		echo '<h2 style="margin-top:24px">Running now, every office</h2>';
		if ( ! $rows ) {
			echo '<p>None.</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:760px"><thead><tr><th>Office</th><th>Who</th><th>What</th><th>To</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$who = get_userdata( (int) $row->user_id );
			echo '<tr><td>' . esc_html( OAT_Coordinator_Break::office_label( $row->office ) ) . '</td><td>' . esc_html( $who ? $who->display_name : '#' . (int) $row->user_id ) . '</td><td>' . esc_html( self::describe( $row, false ) ) . '</td><td>' . esc_html( self::to_text( $row ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * What a mode does, in a sentence.
	 *
	 * @param string $mode The mode.
	 * @return string
	 */
	private static function explain( $mode ) {
		$text = array(
			OAT_Coordinator_Break::MODE_DENY     => 'Every new request that reaches your Coordinator Review between the two dates is declined at once, and the requester is told. Requests already waiting stay as they are.',
			OAT_Coordinator_Break::MODE_HOLD_NEW => 'The 14-day clock stops on every new request that reaches your Coordinator Review between the two dates, and picks up when the break ends. Requests already waiting keep counting.',
			OAT_Coordinator_Break::MODE_PAUSE    => 'The 14-day clock stops on every request waiting on you, new and already waiting, between the two dates, and picks up when the break ends.',
			OAT_Coordinator_Break::MODE_DELEGATE => 'The person you name sees every request waiting on you, now and as new ones arrive, and can approve them. You keep seeing them too; either approval counts for the office.',
		);
		return isset( $text[ $mode ] ) ? $text[ $mode ] : '';
	}

	/**
	 * @param object $row  A break.
	 * @param bool   $full Whether to add the dates.
	 * @return string
	 */
	private static function describe( $row, $full = true ) {
		$modes = OAT_Coordinator_Break::modes();
		$text  = isset( $modes[ $row->mode ] ) ? $modes[ $row->mode ] : $row->mode;
		if ( OAT_Coordinator_Break::MODE_DELEGATE === $row->mode && $row->delegate_user_id ) {
			$d    = get_userdata( (int) $row->delegate_user_id );
			$text = 'Delegate: ' . ( $d ? $d->display_name : '#' . (int) $row->delegate_user_id );
		}
		if ( $full ) {
			$text .= ', from ' . wp_date( 'M j, Y', (int) $row->starts_at ) . ( null !== $row->ends_at ? ' until ' . wp_date( 'M j, Y', (int) $row->ends_at - 1 ) : ', until you turn it off' );
			if ( (int) $row->starts_at > time() ) {
				$text .= ' (not started yet)';
			}
		}
		return $text;
	}

	/**
	 * @param object $row A break.
	 * @return string When it ends or ended.
	 */
	private static function to_text( $row ) {
		if ( is_numeric( $row->ended_at ) && ( ! is_numeric( $row->ends_at ) || (int) $row->ended_at < (int) $row->ends_at ) ) {
			return wp_date( 'M j, Y', (int) $row->ended_at );
		}
		if ( is_numeric( $row->ends_at ) ) {
			return wp_date( 'M j, Y', (int) $row->ends_at - 1 );
		}
		return 'until ended';
	}

	/**
	 * Whose break it is: the actor's own, or for oversight acting on an office, the office's Coordinator.
	 *
	 * @param int    $actor  Who acts.
	 * @param string $office The office.
	 * @return int
	 */
	private static function owner_for( $actor, $office ) {
		if ( isset( OAT_Coordinator_Break::seats( $actor )[ $office ] ) || ! OAT_Coordinator_Break::is_oversight( $actor ) ) {
			return (int) $actor;
		}
		$holders = OAT_Authorization::get_users_with_role( 'Coordinator/' . $office . '/Coordinator' );
		return $holders ? (int) reset( $holders ) : (int) $actor;
	}

	/**
	 * @param string $date     A Y-m-d date, or blank.
	 * @param bool   $last_day Whether the date is the last day of a break, which runs to the end of that day.
	 * @return int|null The start of that day on the site's clock, or of the day after for a last day.
	 */
	private static function date_to_time( $date, $last_day = false ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}
		$day = ( new DateTimeImmutable( $date, wp_timezone() ) )->setTime( 0, 0 );
		return ( $last_day ? $day->modify( '+1 day' ) : $day )->getTimestamp();
	}

	private static function back( $office, $query ) {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&office=' . rawurlencode( $office ) . '&' . $query ) );
		exit;
	}
}
