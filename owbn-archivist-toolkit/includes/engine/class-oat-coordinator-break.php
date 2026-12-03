<?php
/**
 * A coordinator's break: what happens to the requests waiting on their office while they are away.
 *
 * Four modes, one per coordinator and office at a time:
 *   pause     the Bump Bump Pass clock stops for requests waiting on that office, new and already waiting, and starts again
 *             when the break ends.
 *   hold_new  the clock stops only for requests that reach that office's Coordinator Review during the break; requests
 *             already waiting keep counting.
 *   deny      requests that reach that office's Coordinator Review during the break are declined at once, with the
 *             coordinator's message; requests already waiting are left alone.
 *   delegate  the person named is added beside the coordinator on every request waiting on them, new and already waiting;
 *             either one's approval counts for the office.
 *
 * A break runs from its start until its end date, or until the coordinator ends it.
 *
 * @package OAT
 */

defined( 'ABSPATH' ) || exit;

class OAT_Coordinator_Break {

	const MODE_PAUSE    = 'pause';
	const MODE_HOLD_NEW = 'hold_new';
	const MODE_DENY     = 'deny';
	const MODE_DELEGATE = 'delegate';

	/**
	 * Requests to decline once the request that brought them to a coordinator step has finished.
	 *
	 * @var array<int,array> Entry id => array( note, away ): the timeline note, and the parts the requester's email is built from.
	 */
	private static $queue = array();

	public static function init() {
		add_action( 'shutdown', array( __CLASS__, 'run_queue' ) );
		add_action( 'oat_process_timers', array( __CLASS__, 'sync' ) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'oat_coordinator_breaks';
	}

	/**
	 * @return array<string,string> Mode => the label shown on the Away page.
	 */
	public static function modes() {
		return array(
			self::MODE_DENY     => 'Deny all new requests',
			self::MODE_HOLD_NEW => 'Hold all new requests',
			self::MODE_PAUSE    => 'Hold all clocks',
			self::MODE_DELEGATE => 'Delegate',
		);
	}

	// ── Reading ──────────────────────────────────────────────────────

	/**
	 * @param int $id Break id.
	 * @return object|null
	 */
	public static function find( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ) );
	}

	/**
	 * Breaks that are running now.
	 *
	 * @param string[]|string $offices Limit to these offices (all when empty).
	 * @param string          $mode    Limit to one mode (all when empty).
	 * @return object[]
	 */
	public static function active( $offices = array(), $mode = '' ) {
		global $wpdb;
		$now   = time();
		$sql   = 'SELECT * FROM ' . self::table() . ' WHERE starts_at <= %d AND ended_at IS NULL AND (ends_at IS NULL OR ends_at > %d)';
		$args  = array( $now, $now );
		$offices = array_values( array_filter( (array) $offices ) );
		if ( $offices ) {
			$sql .= ' AND office IN (' . implode( ',', array_fill( 0, count( $offices ), '%s' ) ) . ')';
			$args = array_merge( $args, $offices );
		}
		if ( '' !== $mode ) {
			$sql   .= ' AND mode = %s';
			$args[] = $mode;
		}
		return (array) $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id', $args ) );
	}

	/**
	 * Breaks not yet ended, started or still to start.
	 *
	 * @param int    $user_id The coordinator.
	 * @param string $office  The office.
	 * @return object[]
	 */
	public static function open_for( $user_id, $office ) {
		global $wpdb;
		$now = time();
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND office = %s AND ended_at IS NULL AND (ends_at IS NULL OR ends_at > %d) ORDER BY id',
			(int) $user_id,
			$office,
			$now
		) );
	}

	/**
	 * Every break of an office that is not yet ended, whoever set it.
	 *
	 * @param string $office The office.
	 * @return object[]
	 */
	public static function open_for_office( $office ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE office = %s AND ended_at IS NULL AND (ends_at IS NULL OR ends_at > %d) ORDER BY id',
			$office,
			time()
		) );
	}

	/**
	 * The latest breaks of an office, newest first.
	 *
	 * @param string $office The office.
	 * @param int    $limit  How many.
	 * @return object[]
	 */
	public static function history( $office, $limit = 8 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE office = %s ORDER BY id DESC LIMIT %d',
			$office,
			(int) $limit
		) );
	}

	/**
	 * Whether a break is running now.
	 *
	 * @param object $row A break row.
	 * @return bool
	 */
	public static function is_running( $row ) {
		$now = time();
		return (int) $row->starts_at <= $now && null === $row->ended_at && ( null === $row->ends_at || (int) $row->ends_at > $now );
	}

	/**
	 * Where a person sits in each coordinator office, from their ASC roles.
	 *
	 * @param int $user_id WordPress user id.
	 * @return array<string,string> Office slug => 'coordinator' or 'sub-coordinator'.
	 */
	public static function seats( $user_id ) {
		$roles = function_exists( 'owc_oat_get_user_asc_roles' ) ? owc_oat_get_user_asc_roles( (int) $user_id ) : array();
		$seats = array();
		foreach ( (array) $roles as $role ) {
			if ( preg_match( '#^coordinator/([^/]+)/(coordinator|sub-coordinator)$#i', (string) $role, $m ) ) {
				$office = strtolower( $m[1] );
				$seat   = strtolower( $m[2] );
				if ( 'coordinator' === $seat || ! isset( $seats[ $office ] ) ) {
					$seats[ $office ] = $seat;
				}
			}
		}
		return $seats;
	}

	/**
	 * Whether a person is the Archivist, Exec or an administrator, who may set or end anyone's break.
	 *
	 * @param int $user_id WordPress user id.
	 * @return bool
	 */
	public static function is_oversight( $user_id ) {
		foreach ( array( OAT_Constants::CAP_ARCHIVIST, OAT_Constants::CAP_EXEC_OVERSIGHT, OAT_Constants::CAP_ADMIN ) as $cap ) {
			if ( user_can( (int) $user_id, $cap ) ) {
				return true;
			}
		}
		if ( function_exists( 'owc_oat_get_user_asc_roles' ) && function_exists( 'owc_oat_is_archivist_oversight' ) ) {
			return (bool) owc_oat_is_archivist_oversight( owc_oat_get_user_asc_roles( (int) $user_id ) );
		}
		return false;
	}

	/**
	 * Whether a person may set or end this break: the person it is for, in a seat of that office (a sub-coordinator only
	 * for the delegate mode); or oversight, for anyone.
	 *
	 * @param int    $actor   Who acts.
	 * @param int    $user_id Whose break it is.
	 * @param string $office  The office.
	 * @param string $mode    The mode.
	 * @return bool
	 */
	public static function can_manage( $actor, $user_id, $office, $mode ) {
		if ( self::is_oversight( $actor ) ) {
			return true;
		}
		if ( (int) $actor !== (int) $user_id ) {
			return false;
		}
		$seats = self::seats( $actor );
		if ( ! isset( $seats[ $office ] ) ) {
			return false;
		}
		return 'coordinator' === $seats[ $office ] || self::MODE_DELEGATE === $mode;
	}

	// ── Setting and ending ───────────────────────────────────────────

	/**
	 * Starts a break. Any break the coordinator still has open for that office is ended first.
	 *
	 * @param int    $actor   Who acts.
	 * @param int    $user_id Whose break it is.
	 * @param string $office  Coordinator office slug.
	 * @param string $mode    pause, hold_new, deny or delegate.
	 * @param array  $args    starts_at, ends_at (timestamps, ends_at optional), delegate_user_id, message.
	 * @return int|WP_Error The break id.
	 */
	public static function start( $actor, $user_id, $office, $mode, $args = array() ) {
		$office = strtolower( sanitize_text_field( (string) $office ) );
		if ( '' === $office || ! array_key_exists( $mode, self::modes() ) ) {
			return new WP_Error( 'invalid', 'Choose an office and what to do while you are away.' );
		}
		if ( ! self::can_manage( $actor, $user_id, $office, $mode ) ) {
			return new WP_Error( 'unauthorized', 'You cannot set a break for this office.' );
		}
		$now    = time();
		$starts = isset( $args['starts_at'] ) ? max( $now, (int) $args['starts_at'] ) : $now;
		$ends   = ! empty( $args['ends_at'] ) ? (int) $args['ends_at'] : null;
		if ( null !== $ends && $ends <= $starts ) {
			return new WP_Error( 'invalid_dates', 'The end date must be after the start.' );
		}
		$delegate = null;
		if ( self::MODE_DELEGATE === $mode ) {
			$delegate = isset( $args['delegate_user_id'] ) ? (int) $args['delegate_user_id'] : 0;
			if ( $delegate <= 0 || ! get_userdata( $delegate ) ) {
				return new WP_Error( 'no_delegate', 'Choose who your requests go to.' );
			}
			if ( $delegate === (int) $user_id ) {
				return new WP_Error( 'self_delegate', 'You cannot hand your requests to yourself.' );
			}
		}

		foreach ( self::open_for( $user_id, $office ) as $open ) {
			self::end( $actor, (int) $open->id );
		}

		global $wpdb;
		$message = isset( $args['message'] ) ? mb_substr( sanitize_textarea_field( (string) $args['message'] ), 0, 600 ) : '';
		$wpdb->insert(
			self::table(),
			array(
				'user_id'          => (int) $user_id,
				'office'           => $office,
				'mode'             => $mode,
				'starts_at'        => $starts,
				'ends_at'          => $ends,
				'delegate_user_id' => $delegate,
				'message'          => $message,
				'created_by'       => (int) $actor,
				'created_at'       => $now,
			),
			array( '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%d', '%d' )
		);
		$id = (int) $wpdb->insert_id;
		if ( $id <= 0 ) {
			return new WP_Error( 'db', 'The break could not be saved.' );
		}

		if ( self::MODE_DELEGATE === $mode && $starts <= $now ) {
			self::apply_to_waiting( self::find( $id ) );
			self::tell_delegate( self::find( $id ) );
		}
		if ( $starts <= $now ) {
			self::tell_waiting( self::find( $id ) );
		}
		return $id;
	}

	/**
	 * Ends a break now. A delegate leaves the requests they were added to.
	 *
	 * @param int $actor Who acts.
	 * @param int $id    Break id.
	 * @return bool|WP_Error
	 */
	public static function end( $actor, $id ) {
		$row = self::find( $id );
		if ( ! $row ) {
			return new WP_Error( 'not_found', 'That break does not exist.' );
		}
		if ( ! self::can_manage( $actor, (int) $row->user_id, $row->office, $row->mode ) ) {
			return new WP_Error( 'unauthorized', 'You cannot end this break.' );
		}
		if ( null !== $row->ended_at ) {
			return true;
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'ended_at' => time() ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
		if ( self::MODE_DELEGATE === $row->mode ) {
			self::release_delegate( (int) $id );
		}
		return true;
	}

	// ── The clock ────────────────────────────────────────────────────

	/**
	 * The stretches in which a request's clock does not run because an office it waits on is on hold: Hold all clocks, and
	 * Hold all new requests for a request that reached the office after that break began.
	 *
	 * @param object $timer A timer row.
	 * @return array[] Each array( start, end ): end null while the break has none yet.
	 */
	public static function pause_windows_for_timer( $timer ) {
		$entry = OAT_Entry::find( (int) $timer->entry_id );
		if ( ! $entry ) {
			return array();
		}
		$offices = array_values( array_diff( OAT_Workflow_Engine::coordinator_offices( $entry ), array( 'archivist' ) ) );
		if ( ! $offices ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT office, mode, starts_at, ends_at, ended_at FROM ' . self::table() . " WHERE mode IN ('pause','hold_new') AND office IN (" . implode( ',', array_fill( 0, count( $offices ), '%s' ) ) . ')',
			$offices
		) );
		if ( ! $rows ) {
			return array();
		}
		$waiting = OAT_Action_Approve::waiting_offices( $entry, $entry->current_step );
		$windows = array();
		foreach ( (array) $rows as $row ) {
			if ( ! in_array( $row->office, $waiting, true ) ) {
				continue;
			}
			if ( self::MODE_HOLD_NEW === $row->mode && (int) $timer->started_at < (int) $row->starts_at ) {
				continue;
			}
			$ends      = array_filter( array( $row->ends_at, $row->ended_at ), 'is_numeric' );
			$windows[] = array( (int) $row->starts_at, $ends ? (int) min( $ends ) : null );
		}
		return $windows;
	}

	// ── Declining new requests ───────────────────────────────────────

	/**
	 * Called as a request reaches a step: queues a decline when it is a Bump Bump Pass coordinator step and an office it
	 * waits on is declining new requests.
	 *
	 * @param object $entry       The request.
	 * @param array  $step_config The step it reached.
	 */
	public static function consider_decline( $entry, $step_config ) {
		if ( ! self::is_review_step( $step_config ) ) {
			return;
		}
		$offices = array_values( array_diff( OAT_Workflow_Engine::coordinator_offices( $entry ), array( 'archivist' ) ) );
		if ( ! $offices ) {
			return;
		}
		$rows = self::active( $offices, self::MODE_DENY );
		if ( ! $rows ) {
			return;
		}
		self::$queue[ (int) $entry->id ] = array( 'note' => self::decline_note( $rows[0] ), 'away' => self::decline_parts( $rows[0] ) );
	}

	/**
	 * Whether a step is a Bump Bump Pass coordinator review: the step a break acts on.
	 *
	 * @param array $step_config The step.
	 * @return bool
	 */
	private static function is_review_step( $step_config ) {
		if ( empty( $step_config['timer']['auto_action'] ) || 'auto_approve' !== $step_config['timer']['auto_action'] ) {
			return false;
		}
		return ! empty( $step_config['assignee_role'] ) && false !== strpos( $step_config['assignee_role'], '{coordinator_genre}' );
	}

	/**
	 * Whether a request is queued to be declined, so the people it reached are not told it is waiting for them.
	 *
	 * @param int $entry_id Request id.
	 * @return bool
	 */
	public static function is_declining( $entry_id ) {
		return isset( self::$queue[ (int) $entry_id ] );
	}

	/**
	 * What the requester is told, in pieces: the office, the last day of the break (empty when it has no end) and the
	 * coordinator's message (empty when there is none).
	 *
	 * @param object $row The break that declines.
	 * @return array{office:string,until:string,message:string}
	 */
	public static function decline_parts( $row ) {
		return array(
			'office'  => self::office_label( $row->office ),
			'until'   => null !== $row->ends_at ? wp_date( 'F j, Y', (int) $row->ends_at - 1 ) : '',
			'message' => trim( (string) $row->message ),
		);
	}

	/**
	 * The note on the declined request.
	 *
	 * @param object $row The break that declines.
	 * @return string
	 */
	public static function decline_note( $row ) {
		$parts = self::decline_parts( $row );
		$note  = sprintf( 'Declined automatically: the %s Coordinator is away', $parts['office'] );
		if ( '' !== $parts['until'] ) {
			$note .= ' until ' . $parts['until'];
		}
		$note .= '.';
		if ( '' !== $parts['message'] ) {
			$note .= ' ' . $parts['message'];
		}
		return $note . ' You can submit it again when they are back.';
	}

	/**
	 * Tells the people a request is waiting on that it reached them: the announcement a declined request skipped, for the
	 * request that could not be declined after all.
	 *
	 * @param int $entry_id Request id.
	 */
	public static function announce_assigned( $entry_id ) {
		$entry = OAT_Entry::find( (int) $entry_id );
		if ( ! $entry ) {
			return;
		}
		$users = array();
		foreach ( (array) OAT_Assignee::for_entry_step( (int) $entry_id, $entry->current_step ) as $a ) {
			if ( 'pending' === $a->status ) {
				$users[] = (int) $a->user_id;
			}
		}
		if ( $users ) {
			do_action( 'oat_entry_step_assigned', (int) $entry_id, $entry->current_step, $users );
		}
	}

	/**
	 * Declines the queued requests. Runs when the request that brought them to a step has finished; tests call it directly.
	 *
	 * @return int How many were declined.
	 */
	public static function run_queue() {
		$queue       = self::$queue;
		self::$queue = array();
		$done        = 0;
		foreach ( $queue as $entry_id => $item ) {
			$entry = OAT_Entry::find( (int) $entry_id );
			if ( ! $entry || OAT_Constants::STATUS_PENDING !== $entry->status ) {
				continue;
			}
			if ( true !== OAT_Workflow_Engine::process_action( (int) $entry_id, 'auto_deny', 0, array( 'note' => $item['note'] ) ) ) {
				self::announce_assigned( (int) $entry_id );
				continue;
			}
			OAT_Timer_Engine::cancel_active( (int) $entry_id );
			do_action( 'oat_entry_denied', (int) $entry_id, 0, array( 'note' => $item['note'], 'away' => $item['away'] ) );
			$done++;
		}
		return $done;
	}

	// ── Telling the requester ────────────────────────────────────────

	/**
	 * Called as a request reaches a step: tells the requester when it is a Bump Bump Pass coordinator step and an office it
	 * waits on is on Hold all clocks, Hold all new requests or Delegate.
	 *
	 * @param object $entry       The request.
	 * @param array  $step_config The step it reached.
	 */
	public static function tell_requester( $entry, $step_config ) {
		if ( ! self::is_review_step( $step_config ) || self::is_declining( (int) $entry->id ) ) {
			return;
		}
		$offices = array_values( array_diff( OAT_Workflow_Engine::coordinator_offices( $entry ), array( 'archivist' ) ) );
		if ( ! $offices ) {
			return;
		}
		$rows = array();
		foreach ( array( self::MODE_PAUSE, self::MODE_HOLD_NEW, self::MODE_DELEGATE ) as $mode ) {
			$rows = array_merge( $rows, self::active( $offices, $mode ) );
		}
		self::notice( $entry, array_values( array_filter( $rows, array( __CLASS__, 'speaks_for_office' ) ) ) );
	}

	/**
	 * Whether a break is the Coordinator's own, so the requester is told the office is away. A Sub-Coordinator who hands
	 * their own requests to someone does not make the office away.
	 *
	 * @param object $row A break.
	 * @return bool
	 */
	private static function speaks_for_office( $row ) {
		if ( self::MODE_DELEGATE !== $row->mode ) {
			return true;
		}
		$seats = self::seats( (int) $row->user_id );
		return isset( $seats[ $row->office ] ) && 'coordinator' === $seats[ $row->office ];
	}

	/**
	 * Tells the requesters whose requests are already waiting on the office of a Hold all clocks or Delegate break that has
	 * taken effect. A request is told once per break.
	 *
	 * @param object $row A running break.
	 * @return int How many requesters were told.
	 */
	public static function tell_waiting( $row ) {
		if ( ! in_array( $row->mode, array( self::MODE_PAUSE, self::MODE_DELEGATE ), true ) || ! self::is_running( $row ) || ! self::speaks_for_office( $row ) ) {
			return 0;
		}
		global $wpdb;
		$a = $wpdb->prefix . 'oat_assignees';
		$e = $wpdb->prefix . 'oat_entries';
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT a.entry_id FROM {$a} a JOIN {$e} e ON e.id = a.entry_id AND e.current_step = a.step AND e.status = 'pending'
			 WHERE a.user_id = %d AND a.status = 'pending'",
			(int) $row->user_id
		) );
		$count = 0;
		foreach ( (array) $ids as $entry_id ) {
			$entry = OAT_Entry::find( (int) $entry_id );
			if ( ! $entry || ! in_array( $row->office, OAT_Action_Approve::waiting_offices( $entry, $entry->current_step ), true ) ) {
				continue;
			}
			if ( self::notice( $entry, array( $row ) ) ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Puts a note on the request's timeline and emails the requester, for each break they have not been told about yet.
	 *
	 * @param object   $entry The request.
	 * @param object[] $rows  The breaks it sits under.
	 * @return bool Whether anyone was told.
	 */
	private static function notice( $entry, array $rows ) {
		$id   = (int) $entry->id;
		$told = array_filter( array_map( 'intval', explode( ',', (string) OAT_Entry_Meta::get( $id, 'away_told' ) ) ) );
		$new  = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( (int) $row->id, $told, true ) ) {
				$new[] = $row;
			}
		}
		if ( ! $new ) {
			return false;
		}
		$parts = array();
		foreach ( $new as $row ) {
			$told[] = (int) $row->id;
			$part   = self::notice_parts( $row );
			$parts[] = $part;
			OAT_Timeline::append( array(
				'entry_id'        => $id,
				'action_type'     => self::MODE_DELEGATE === $row->mode ? OAT_Constants::ACTION_DELEGATE : OAT_Constants::ACTION_HOLD,
				'actor_id'        => null,
				'step'            => $entry->current_step,
				'visibility_tier' => OAT_Constants::TIER_STAFF,
				'note'            => self::notice_note( $part ),
			) );
		}
		OAT_Entry_Meta::set( $id, 'away_told', implode( ',', array_unique( $told ) ) );
		/**
		 * Fires when a request is told that an office it waits on is away.
		 *
		 * @param int     $entry_id Request id.
		 * @param array[] $parts    One per break: office, until, message, mode, delegate.
		 */
		do_action( 'oat_entry_away_notice', $id, $parts );
		return true;
	}

	/**
	 * What the requester is told about a break, in pieces: the office, the last day of the break (empty when it has no end),
	 * the coordinator's message (empty when there is none), the mode, and the delegate's name (empty unless Delegate).
	 *
	 * @param object $row The break.
	 * @return array{office:string,until:string,message:string,mode:string,delegate:string}
	 */
	public static function notice_parts( $row ) {
		$delegate = self::MODE_DELEGATE === $row->mode && $row->delegate_user_id ? get_userdata( (int) $row->delegate_user_id ) : null;
		return self::decline_parts( $row ) + array(
			'mode'     => (string) $row->mode,
			'delegate' => $delegate ? $delegate->display_name : '',
		);
	}

	/**
	 * What the break means for the request, as one sentence: the clock stops, or the delegate can approve.
	 *
	 * @param array $part From notice_parts.
	 * @param string $whose Who the request belongs to: "this" on the timeline, "your" in the email.
	 * @return string
	 */
	public static function notice_effect( $part, $whose = 'this' ) {
		if ( self::MODE_DELEGATE === $part['mode'] && '' !== $part['delegate'] ) {
			return sprintf( '%s can approve in their place.', $part['delegate'] );
		}
		return sprintf( 'The 14-day clock on %s request stops while they are away and starts again when they are back.', $whose );
	}

	/**
	 * The note on the request's timeline.
	 *
	 * @param array $part From notice_parts.
	 * @return string
	 */
	public static function notice_note( $part ) {
		$note = sprintf( 'The %s Coordinator is away%s. %s', $part['office'], '' !== $part['until'] ? ' until ' . $part['until'] : '', self::notice_effect( $part ) );
		if ( '' !== $part['message'] ) {
			$note .= ' ' . $part['message'];
		}
		return $note;
	}

	// ── Delegates ────────────────────────────────────────────────────

	/**
	 * People to add beside those a step just assigned.
	 *
	 * @param object $entry    The request.
	 * @param string $step_id  The step.
	 * @param int[]  $assigned Who the step assigned.
	 * @return int[] The delegates added.
	 */
	public static function add_delegates( $entry, $step_id, array $assigned ) {
		$offices = OAT_Workflow_Engine::coordinator_offices( $entry );
		if ( ! $assigned || ! $offices ) {
			return array();
		}
		$added = array();
		foreach ( self::active( $offices, self::MODE_DELEGATE ) as $row ) {
			$delegate = (int) $row->delegate_user_id;
			if ( in_array( (int) $row->user_id, array_map( 'intval', $assigned ), true ) && ! in_array( $delegate, array_map( 'intval', $assigned ), true ) && ! in_array( $delegate, $added, true ) ) {
				OAT_Assignee::assign( (int) $entry->id, $delegate, $step_id, (int) $row->id );
				$added[] = $delegate;
			}
		}
		return $added;
	}

	/**
	 * Whether a person has been a delegate for an office, so their approval counts for it.
	 *
	 * @param int    $user_id The approver.
	 * @param string $office  The office.
	 * @return bool
	 */
	public static function was_delegate_for( $user_id, $office ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . self::table() . " WHERE mode = 'delegate' AND delegate_user_id = %d AND office = %s LIMIT 1",
			(int) $user_id,
			$office
		) );
	}

	/**
	 * Adds the delegate of a running break to every request now waiting on the coordinator.
	 *
	 * @param object $row A delegate break.
	 * @return int How many requests the delegate was added to.
	 */
	public static function apply_to_waiting( $row ) {
		global $wpdb;
		$a = $wpdb->prefix . 'oat_assignees';
		$e = $wpdb->prefix . 'oat_entries';
		$waiting = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.entry_id, a.step FROM {$a} a JOIN {$e} e ON e.id = a.entry_id AND e.current_step = a.step AND e.status = 'pending'
			 WHERE a.user_id = %d AND a.status = 'pending'",
			(int) $row->user_id
		) );
		$count = 0;
		foreach ( (array) $waiting as $w ) {
			$has = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$a} WHERE entry_id = %d AND step = %s AND user_id = %d LIMIT 1", (int) $w->entry_id, $w->step, (int) $row->delegate_user_id ) );
			if ( $has ) {
				continue;
			}
			$entry = OAT_Entry::find( (int) $w->entry_id );
			if ( ! $entry || ! in_array( $row->office, OAT_Workflow_Engine::coordinator_offices( $entry ), true ) ) {
				continue;
			}
			OAT_Assignee::assign( (int) $w->entry_id, (int) $row->delegate_user_id, $w->step, (int) $row->id );
			do_action( 'oat_entry_step_assigned', (int) $w->entry_id, $w->step, array( (int) $row->delegate_user_id ) );
			$count++;
		}
		return $count;
	}

	/**
	 * Takes a delegate off the requests they were added to.
	 *
	 * @param int $break_id The break.
	 */
	private static function release_delegate( $break_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . $wpdb->prefix . "oat_assignees SET status = 'reassigned', acted_at = %d WHERE break_id = %d AND status = 'pending'",
			time(),
			(int) $break_id
		) );
	}

	/**
	 * Tells the delegate they have been made one.
	 *
	 * @param object $row The break.
	 */
	private static function tell_delegate( $row ) {
		$delegate = get_userdata( (int) $row->delegate_user_id );
		$owner    = get_userdata( (int) $row->user_id );
		if ( ! $delegate || ! $owner || ! is_email( $delegate->user_email ) ) {
			return;
		}
		$lines   = array();
		$lines[] = sprintf( '%s has made you their delegate for the %s Coordinator office.', $owner->display_name, self::office_label( $row->office ) );
		$lines[] = '';
		$lines[] = 'Every request waiting on them now waits on you too, and so will each new one, ' . ( null !== $row->ends_at ? 'until ' . wp_date( 'F j, Y', (int) $row->ends_at - 1 ) . ' or until they end it.' : 'until they end it.' ) . ' Either of you can approve; it counts for the office.';
		if ( '' !== trim( (string) $row->message ) ) {
			$lines[] = '';
			$lines[] = 'Their note: ' . trim( $row->message );
		}
		$lines[] = '';
		$lines[] = 'This is an automated notification from the OWbN Archivist Toolkit.';
		OAT_Notify_Mail::send( $delegate->user_email, sprintf( '[OWbN] You are %s\'s delegate for %s', $owner->display_name, self::office_label( $row->office ) ), implode( "\n", $lines ), 0 );
	}

	/**
	 * The hourly pass: delegates of running breaks join the requests now waiting, and delegations past their end date end.
	 */
	public static function sync() {
		global $wpdb;
		$now = time();
		$over = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, ends_at FROM ' . self::table() . " WHERE mode = 'delegate' AND ended_at IS NULL AND ends_at IS NOT NULL AND ends_at <= %d",
			$now
		) );
		foreach ( (array) $over as $row ) {
			$wpdb->update( self::table(), array( 'ended_at' => (int) $row->ends_at ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
			self::release_delegate( (int) $row->id );
		}
		foreach ( self::active( array(), self::MODE_DELEGATE ) as $row ) {
			self::apply_to_waiting( $row );
			self::tell_waiting( $row );
		}
		foreach ( self::active( array(), self::MODE_PAUSE ) as $row ) {
			self::tell_waiting( $row );
		}
	}

	/**
	 * @param string $office Office slug.
	 * @return string
	 */
	public static function office_label( $office ) {
		return ucwords( str_replace( array( '-', '_' ), ' ', (string) $office ) );
	}
}
