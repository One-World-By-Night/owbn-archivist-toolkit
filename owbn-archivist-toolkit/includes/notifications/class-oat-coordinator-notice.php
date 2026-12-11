<?php
/**
 * Notify-level regulation rule → "for your information" email to the coordinator office the rule names.
 *
 * A rule at the notify level (coordinator_notify, for the character's PC or NPC level) does not need the office's approval:
 * the request skips Coordinator Review. The office still hears of it. When such a request reaches final approval, each
 * office its notify-level rules name gets one email saying what was approved. Recipients are the office's address when it has
 * one, else its current Coordinator and Sub-Coordinators from AccessSchema (the same resolution the Chronicle Report notice uses).
 *
 * An office that already had to approve the request (it was a Coordinator Review office) is left out, and a request is
 * announced once only (meta coordinator_notice_sent_at), because approve, record and auto-approve can all fire the hook.
 */

defined( 'ABSPATH' ) || exit;

class OAT_Coordinator_Notice {

	const SENT_META = 'coordinator_notice_sent_at';

	public static function init() {
		add_action( 'oat_entry_approved', array( __CLASS__, 'on_approved' ), 30, 3 );
	}

	/**
	 * @param int   $entry_id The approved request.
	 * @param int   $user_id  Who approved it.
	 * @param array $data     The action data.
	 * @return void
	 */
	public static function on_approved( $entry_id, $user_id, $data = array() ) {
		if ( ! class_exists( 'OAT_Entry' ) || ! class_exists( 'OAT_Entry_Meta' ) || ! class_exists( 'OAT_Workflow_Engine' ) ) {
			return;
		}
		$entry = OAT_Entry::find( (int) $entry_id );
		if ( ! $entry || OAT_Entry_Meta::get( (int) $entry->id, self::SENT_META ) ) {
			return;
		}
		$offices = self::notice_offices( $entry );
		if ( ! $offices ) {
			return;
		}
		// An office that had to approve it already knows; Coordinator Review ran only when requires_coord was 1.
		if ( '1' === (string) OAT_Entry_Meta::get( (int) $entry->id, 'requires_coord' ) ) {
			foreach ( (array) OAT_Workflow_Engine::coordinator_offices( $entry ) as $approver ) {
				unset( $offices[ $approver ] );
			}
			if ( ! $offices ) {
				return;
			}
		}
		if ( ! class_exists( 'OAT_Chronicle_Report_Notify' ) || ! class_exists( 'OAT_Notify_Mail' ) ) {
			return;
		}

		// One email per address, naming every one of its offices that the request touches.
		$by_email = array();
		foreach ( array_keys( $offices ) as $slug ) {
			foreach ( OAT_Chronicle_Report_Notify::resolve_emails( array( $slug ) ) as $to ) {
				$by_email[ strtolower( $to ) ]['to']        = $to;
				$by_email[ strtolower( $to ) ]['offices'][] = $slug;
			}
		}
		if ( ! $by_email ) {
			return;
		}

		$title   = class_exists( 'OAT_Request_Title' ) ? OAT_Request_Title::for_entry( $entry ) : '';
		$subject = '[OWbN] For your information' . ( '' !== $title ? ' — ' . $title : '' );
		$sent    = 0;
		foreach ( $by_email as $row ) {
			$rules = array();
			foreach ( $row['offices'] as $slug ) {
				foreach ( $offices[ $slug ] as $label ) {
					$rules[ $label ] = true;
				}
			}
			$names = array_map( array( __CLASS__, 'office_label' ), $row['offices'] );
			if ( OAT_Notify_Mail::send( $row['to'], $subject, self::body( $entry, $title, $names, array_keys( $rules ) ), (int) $entry->id ) ) {
				$sent++;
			}
		}
		if ( $sent ) {
			OAT_Entry_Meta::set( (int) $entry->id, self::SENT_META, (string) time() );
		}
	}

	/**
	 * The coordinator offices a request's notify-level rules name, with the rules that name each.
	 *
	 * Only a rule whose level for this request's character (the NPC level for an NPC when it has one, else the PC level) is
	 * coordinator_notify counts, and only a value naming a real coordinator office.
	 *
	 * @param object $entry The request.
	 * @return array Office slug => string[] rule labels; empty when there are none.
	 */
	public static function notice_offices( $entry ) {
		global $wpdb;
		if ( empty( $entry->id ) || ! class_exists( 'OAT_Workflow_Engine' ) ) {
			return array();
		}
		$er   = $wpdb->prefix . 'oat_entry_rules';
		$rr   = $wpdb->prefix . 'oat_regulation_rules';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT rr.id, rr.category, rr.subcategory, rr.condition_name, rr.pc_level, rr.npc_level, rr.controlling_coordinator FROM {$er} er
			 JOIN {$rr} rr ON rr.id = er.rule_id
			 WHERE er.entry_id = %d AND rr.controlling_coordinator <> '' ORDER BY er.id",
			(int) $entry->id
		) );
		if ( ! $rows ) {
			return array();
		}
		$pc_npc = (string) OAT_Entry_Meta::get( (int) $entry->id, 'pc_npc' );
		$known  = OAT_Workflow_Engine::coordinator_slugs();
		$out    = array();
		foreach ( $rows as $row ) {
			$level = ( 'npc' === $pc_npc && ! empty( $row->npc_level ) ) ? $row->npc_level : $row->pc_level;
			if ( 'coordinator_notify' !== $level ) {
				continue;
			}
			$tokens = class_exists( 'OAT_Coordinator_Backfill' )
				? OAT_Coordinator_Backfill::tokenize_authority( $row->controlling_coordinator )
				: array( strtolower( trim( (string) $row->controlling_coordinator ) ) );
			foreach ( $tokens as $token ) {
				$token = str_replace( ' ', '-', $token );
				if ( isset( $known[ $token ] ) ) {
					$out[ $token ][] = self::rule_label( $row );
				}
			}
		}
		return $out;
	}

	/**
	 * A rule as a person reads it: "Lore: Genre Lores - Submitted to the Listed Coordinator > Wraith: Wraith 4+".
	 *
	 * @param object $row Rule row (category, subcategory, condition_name).
	 * @return string
	 */
	private static function rule_label( $row ) {
		$parts = array_filter( array( (string) $row->category, (string) $row->subcategory ) );
		$label = implode( ': ', $parts );
		if ( '' !== (string) $row->condition_name ) {
			$label .= ( '' !== $label ? ': ' : '' ) . $row->condition_name;
		}
		return self::plain( $label );
	}

	private static function office_label( $slug ) {
		$title = function_exists( 'owc_entity_get_title' ) ? owc_entity_get_title( 'coordinator', $slug ) : '';
		return $title ? (string) $title : ucwords( str_replace( '-', ' ', (string) $slug ) ) . ' Coordinator';
	}

	/**
	 * @param object   $entry The request.
	 * @param string   $title The request's title.
	 * @param string[] $names The recipient's offices.
	 * @param string[] $rules The rules that name those offices.
	 * @return string
	 */
	private static function body( $entry, $title, array $names, array $rules ) {
		$chronicle = ! empty( $entry->chronicle_slug ) ? (string) $entry->chronicle_slug : (string) OAT_Entry_Meta::get( (int) $entry->id, 'chronicle_slug' );
		if ( '' !== $chronicle && function_exists( 'owc_entity_get_title' ) ) {
			$ct        = owc_entity_get_title( 'chronicle', $chronicle );
			$chronicle = $ct ? (string) $ct : $chronicle;
		}
		$item  = self::plain( (string) OAT_Entry_Meta::get( (int) $entry->id, 'item_description' ) );
		$filer = (string) OAT_Entry_Meta::get( (int) $entry->id, 'submitter_name' );
		$link  = class_exists( 'OAT_Workflow_Notify' ) ? OAT_Workflow_Notify::entry_link( $entry ) : home_url( '/oat-entry/?oat_entry=' . (int) $entry->id );

		$lines   = array();
		$lines[] = 'A request that falls under a notify-only rule of your office was approved. No action is needed from you.';
		$lines[] = '';
		$lines[] = 'Your office: ' . implode( ', ', $names );
		$lines[] = 'Request:     ' . ( '' !== $title ? $title : '—' );
		$lines[] = 'Chronicle:   ' . ( '' !== $chronicle ? $chronicle : '—' );
		$lines[] = 'Item:        ' . $item;
		// The first rule is also what the request is about, so a rule that reads like the item is not repeated.
		$shown = 0;
		foreach ( $rules as $rule ) {
			if ( $rule === $item ) {
				continue;
			}
			$lines[] = ( 0 === $shown++ ? 'Rule:        ' : '             ' ) . $rule;
		}
		$lines[] = 'Filed by:    ' . ( '' !== trim( $filer ) ? $filer : '—' );
		$lines[] = '';
		$lines[] = 'Open the request (login required):';
		$lines[] = $link;
		$lines[] = '';
		$lines[] = OAT_Notify_Mail::FOOTER;
		return implode( "\n", $lines );
	}

	private static function plain( $html ) {
		$t = trim( html_entity_decode( wp_strip_all_tags( OAT_Notify_Mail::breaks_to_text( (string) $html ) ), ENT_QUOTES, 'UTF-8' ) );
		return '' === $t ? '—' : $t;
	}
}
