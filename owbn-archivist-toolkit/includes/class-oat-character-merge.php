<?php

defined( 'ABSPATH' ) || exit;

/**
 * Merges one character into another.
 *
 * Two records for one character (an approval that made a second one, a re-registration) become one. The primary keeps its
 * row; the duplicate stays as an alias row (merged_into_id set, its id and UUID kept), so every old link, old UUID and old
 * stored id still lands on the primary, and its rows are moved to the primary so reports and the registry see one history.
 *
 * What a merge moves: entries (oat_entries.character_id), learned content, the coordinator grants, the character UUID and
 * character id stored in entry meta, and the duplicate's UUID wherever another character's fame or connections name it.
 * What it does not touch: approval snapshots and entry text (they are records), and the duplicate's own chronicle grants
 * (the primary's own stand; the duplicate's end).
 *
 * Every row changed is written to the ledger (oat_character_merges.moved_json), so unmerge() can put it all back. The whole
 * merge runs in one transaction. Only the Archivist runs it (see OAT_Page_Character_Merge).
 */
class OAT_Character_Merge {

	/** Fields of the primary that a merge can fill or replace from the duplicate. external_uuid is handled on its own. */
	const FIELDS = array(
		'character_name', 'player_name', 'player_email', 'wp_user_id', 'chronicle_slug', 'pc_npc', 'creature_type',
		'creature_sub_type', 'creature_variant', 'creature_genre', 'status', 'npc_coordinator', 'npc_type', 'fame_json', 'connections_json',
	);

	/** Tables a merge writes to. All must be transactional or the merge refuses to run. */
	private static function tables() {
		global $wpdb;
		$p = $wpdb->prefix;
		return array( $p . 'oat_characters', $p . 'oat_entries', $p . 'oat_entry_meta', $p . 'oat_character_content', $p . 'oat_registry_access', $p . 'oat_character_merges' );
	}

	private static function blank( $value ) {
		return null === $value || '' === trim( (string) $value ) || '0' === (string) $value;
	}

	/**
	 * Whether the primary and the duplicate can be merged, and what it would do.
	 *
	 * @param int $survivor_id The character that stays.
	 * @param int $alias_id    The duplicate that becomes an alias.
	 * @return array|WP_Error survivor, alias, fields, counts, grants, warnings.
	 */
	public static function preview( $survivor_id, $alias_id ) {
		global $wpdb;
		$survivor_id = (int) $survivor_id;
		$alias_id    = (int) $alias_id;

		$check = self::validate( $survivor_id, $alias_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		list( $survivor, $alias ) = $check;

		$p     = $wpdb->prefix;
		$now   = time();
		$out   = array( 'survivor' => $survivor, 'alias' => $alias, 'warnings' => array(), 'fields' => array() );

		// Fields: a value only one has is carried to the primary; a value both have and differ is the Archivist's choice.
		foreach ( self::FIELDS as $f ) {
			$a = $survivor->$f;
			$b = $alias->$f;
			$out['fields'][ $f ] = array(
				'survivor' => $a,
				'alias'    => $b,
				'state'    => ( self::blank( $a ) && ! self::blank( $b ) ) ? 'fill' : ( ( ! self::blank( $a ) && ! self::blank( $b ) && (string) $a !== (string) $b ) ? 'conflict' : 'same' ),
			);
		}

		// What moves.
		$out['counts'] = array(
			'entries'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_entries WHERE character_id = %d", $alias_id ) ),
			'entries_open'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_entries WHERE character_id = %d AND status IN ('pending','held')", $alias_id ) ),
			'content'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_character_content WHERE character_id = %d", $alias_id ) ),
			'meta_uuid'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_entry_meta WHERE meta_value = %s", $alias->uuid ) ),
			'meta_id'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_entry_meta m JOIN {$p}oat_entries e ON e.id = m.entry_id WHERE m.meta_key = 'character_id' AND m.meta_value = %s AND e.character_id = %d", (string) $alias_id, $alias_id ) ),
			'other_json'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_characters WHERE id <> %d AND ( fame_json LIKE %s OR connections_json LIKE %s )", $alias_id, '%' . $wpdb->esc_like( $alias->uuid ) . '%', '%' . $wpdb->esc_like( $alias->uuid ) . '%' ) ),
			'older_aliases'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}oat_characters WHERE merged_into_id = %d", $alias_id ) ),
		);
		$out['meta_keys'] = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, COUNT(*) AS n FROM {$p}oat_entry_meta WHERE meta_value = %s GROUP BY meta_key", $alias->uuid ) );

		// Grants: what each of the duplicate's grants would do.
		$out['grants'] = array();
		foreach ( self::plan_grants( $survivor_id, $alias_id, $now ) as $g ) {
			$out['grants'][] = $g;
		}

		// Warnings the Archivist should see before confirming.
		if ( strtolower( (string) $survivor->pc_npc ) !== strtolower( (string) $alias->pc_npc ) ) {
			$out['warnings'][] = 'One is a PC and the other an NPC.';
		}
		if ( ! self::blank( $survivor->wp_user_id ) && ! self::blank( $alias->wp_user_id ) && (int) $survivor->wp_user_id !== (int) $alias->wp_user_id ) {
			$out['warnings'][] = 'They are linked to different accounts.';
		}
		if ( ! self::blank( $survivor->player_email ) && ! self::blank( $alias->player_email ) && strtolower( trim( (string) $survivor->player_email ) ) !== strtolower( trim( (string) $alias->player_email ) ) ) {
			$out['warnings'][] = 'The player emails differ.';
		}
		if ( ! self::blank( $survivor->chronicle_slug ) && ! self::blank( $alias->chronicle_slug ) && $survivor->chronicle_slug !== $alias->chronicle_slug ) {
			$out['warnings'][] = 'They are in different chronicles.';
		}
		if ( $out['counts']['entries_open'] > 0 ) {
			$out['warnings'][] = $out['counts']['entries_open'] . ' open request(s) on the duplicate will move to the primary and keep going.';
		}
		if ( ! self::transactional() ) {
			$out['warnings'][] = 'A table the merge writes to is not transactional, so the merge is refused until it is.';
		}
		return $out;
	}

	/**
	 * Merges $alias_id into $survivor_id.
	 *
	 * @param int    $survivor_id The character that stays.
	 * @param int    $alias_id    The duplicate that becomes an alias.
	 * @param array  $choices     field => 'alias' | 'survivor' for the fields both have and differ on. A field only the
	 *                            duplicate has is carried over unless the choice is 'survivor'.
	 * @param int    $user_id     Who merged.
	 * @param string $reason      Why.
	 * @return int|WP_Error The ledger id.
	 */
	public static function merge( $survivor_id, $alias_id, array $choices, $user_id, $reason = '' ) {
		global $wpdb;
		$survivor_id = (int) $survivor_id;
		$alias_id    = (int) $alias_id;
		$p           = $wpdb->prefix;

		if ( ! self::transactional() ) {
			return new WP_Error( 'oat_merge_engine', 'The merge needs transactional tables and one of them is not.' );
		}

		$wpdb->query( 'START TRANSACTION' );
		// Lock both rows so nothing changes them under the merge, then check them.
		$wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$p}oat_characters WHERE id IN (%d,%d) FOR UPDATE", $survivor_id, $alias_id ) );
		$check = self::validate( $survivor_id, $alias_id );
		if ( is_wp_error( $check ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $check;
		}
		list( $survivor, $alias ) = $check;
		$now    = time();
		$ledger = array(
			'survivor_fields' => array(),
			'alias'           => array(),
			'entries'         => array(),
			'content'         => array(),
			'meta'            => array(),
			'grants'          => array(),
			'repointed'       => array(),
			'other_json'      => array(),
		);

		$fail = function ( $why ) use ( $wpdb ) {
			$err = $wpdb->last_error;
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'oat_merge_failed', $why . ( $err ? ' (' . $err . ')' : '' ) );
		};

		// 1. The primary's fields: fill what it lacks, replace only what the Archivist chose to replace.
		$changes = array();
		foreach ( self::FIELDS as $f ) {
			$a = $survivor->$f;
			$b = $alias->$f;
			$choice = isset( $choices[ $f ] ) ? $choices[ $f ] : '';
			if ( self::blank( $a ) && ! self::blank( $b ) && 'survivor' !== $choice ) {
				$changes[ $f ] = $b;
			} elseif ( ! self::blank( $a ) && ! self::blank( $b ) && (string) $a !== (string) $b && 'alias' === $choice ) {
				$changes[ $f ] = $b;
			}
		}
		// The duplicate's own account link and external id move off it so nothing links to it any more.
		$ledger['alias']['wp_user_id']    = $alias->wp_user_id;
		$ledger['alias']['external_uuid'] = $alias->external_uuid;
		if ( self::blank( $survivor->external_uuid ) && ! self::blank( $alias->external_uuid ) ) {
			// Unique index: free it on the duplicate first, then the primary takes it (a lookup of it lands on the primary).
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_characters SET external_uuid = NULL WHERE id = %d", $alias_id ) ) ) {
				return $fail( 'Could not free the duplicate\'s external id.' );
			}
			$changes['external_uuid']                    = $alias->external_uuid;
			$ledger['survivor_fields']['external_uuid']  = array( 'old' => $survivor->external_uuid, 'new' => $alias->external_uuid );
		}
		foreach ( $changes as $f => $v ) {
			if ( 'external_uuid' !== $f ) {
				$ledger['survivor_fields'][ $f ] = array( 'old' => $survivor->$f, 'new' => $v );
			}
		}
		if ( $changes && ! OAT_Character::update( $survivor_id, $changes ) && $wpdb->last_error ) {
			return $fail( 'Could not update the primary.' );
		}

		// 2. Entries and learned content move to the primary.
		$ledger['entries'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}oat_entries WHERE character_id = %d", $alias_id ) ) );
		if ( $ledger['entries'] && false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_entries SET character_id = %d WHERE character_id = %d", $survivor_id, $alias_id ) ) ) {
			return $fail( 'Could not move the entries.' );
		}
		$ledger['content'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}oat_character_content WHERE character_id = %d", $alias_id ) ) );
		if ( $ledger['content'] && false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_character_content SET character_id = %d WHERE character_id = %d", $survivor_id, $alias_id ) ) ) {
			return $fail( 'Could not move the character content.' );
		}

		// 3. The UUID and id each entry stored for the character.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, meta_key FROM {$p}oat_entry_meta WHERE meta_value = %s", $alias->uuid ) );
		foreach ( (array) $rows as $r ) {
			$ledger['meta'][] = array( 'id' => (int) $r->id, 'key' => $r->meta_key, 'old' => $alias->uuid, 'new' => $survivor->uuid );
		}
		if ( $rows && false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_entry_meta SET meta_value = %s WHERE meta_value = %s", $survivor->uuid, $alias->uuid ) ) ) {
			return $fail( 'Could not rewrite the entry character references.' );
		}
		if ( $ledger['entries'] ) {
			$in   = implode( ',', $ledger['entries'] );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, meta_key FROM {$p}oat_entry_meta WHERE meta_key = 'character_id' AND meta_value = %s AND entry_id IN ({$in})", (string) $alias_id ) );
			foreach ( (array) $rows as $r ) {
				$ledger['meta'][] = array( 'id' => (int) $r->id, 'key' => $r->meta_key, 'old' => (string) $alias_id, 'new' => (string) $survivor_id );
			}
			if ( $rows && false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_entry_meta SET meta_value = %s WHERE meta_key = 'character_id' AND meta_value = %s AND entry_id IN ({$in})", (string) $survivor_id, (string) $alias_id ) ) ) {
				return $fail( 'Could not rewrite the entry character ids.' );
			}
		}

		// 4. Another character's fame or connections that name the duplicate now name the primary.
		$like   = '%' . $wpdb->esc_like( $alias->uuid ) . '%';
		$others = $wpdb->get_results( $wpdb->prepare( "SELECT id, fame_json, connections_json FROM {$p}oat_characters WHERE id <> %d AND ( fame_json LIKE %s OR connections_json LIKE %s )", $alias_id, $like, $like ) );
		foreach ( (array) $others as $o ) {
			foreach ( array( 'fame_json', 'connections_json' ) as $col ) {
				if ( is_string( $o->$col ) && false !== strpos( $o->$col, $alias->uuid ) ) {
					$ledger['other_json'][] = array( 'id' => (int) $o->id, 'col' => $col, 'old' => $o->$col, 'new' => str_replace( $alias->uuid, $survivor->uuid, $o->$col ) );
					if ( false === $wpdb->update( $p . 'oat_characters', array( $col => str_replace( $alias->uuid, $survivor->uuid, $o->$col ) ), array( 'id' => (int) $o->id ), array( '%s' ), array( '%d' ) ) ) {
						return $fail( 'Could not rewrite another character\'s record of the duplicate.' );
					}
				}
			}
		}

		// 5. Grants.
		foreach ( self::plan_grants( $survivor_id, $alias_id, $now ) as $g ) {
			if ( 'move' === $g['action'] ) {
				if ( false === $wpdb->update( $p . 'oat_registry_access', array( 'character_id' => $survivor_id ), array( 'id' => $g['id'] ), array( '%d' ), array( '%d' ) ) ) {
					return $fail( 'Could not move a grant.' );
				}
				$ledger['grants'][] = array( 'id' => $g['id'], 'action' => 'moved', 'character_id' => $alias_id, 'expires_at' => $g['expires_at'] );
			} elseif ( 'end' === $g['action'] ) {
				$ended = $now - 1;
				if ( false === $wpdb->update( $p . 'oat_registry_access', array( 'expires_at' => $ended ), array( 'id' => $g['id'] ), array( '%d' ), array( '%d' ) ) ) {
					return $fail( 'Could not end a grant.' );
				}
				$ledger['grants'][] = array( 'id' => $g['id'], 'action' => 'ended', 'character_id' => $alias_id, 'expires_at' => $g['expires_at'], 'new_expires_at' => $ended );
			}
		}

		// 6. Older aliases of the duplicate now point at the primary, so a chain is never longer than one hop.
		$ledger['repointed'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}oat_characters WHERE merged_into_id = %d", $alias_id ) ) );
		if ( $ledger['repointed'] && false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_characters SET merged_into_id = %d WHERE merged_into_id = %d", $survivor_id, $alias_id ) ) ) {
			return $fail( 'Could not re-point the older aliases.' );
		}

		// 7. The duplicate becomes an alias: row, id and UUID stay; the account link goes.
		$done = $wpdb->query( $wpdb->prepare(
			"UPDATE {$p}oat_characters SET merged_into_id = %d, merged_at = %d, merged_by = %d, wp_user_id = NULL, updated_at = %d WHERE id = %d AND merged_into_id IS NULL",
			$survivor_id, $now, (int) $user_id, $now, $alias_id
		) );
		if ( 1 !== (int) $done ) {
			return $fail( 'Could not mark the duplicate as merged.' );
		}

		// 8. The ledger.
		$ok = $wpdb->insert( $p . 'oat_character_merges', array(
			'survivor_id'  => $survivor_id,
			'alias_id'     => $alias_id,
			'alias_uuid'   => $alias->uuid,
			'reason'       => (string) $reason,
			'choices_json' => wp_json_encode( $choices ),
			'moved_json'   => wp_json_encode( $ledger ),
			'merged_by'    => (int) $user_id,
			'merged_at'    => $now,
		), array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d' ) );
		if ( ! $ok ) {
			return $fail( 'Could not write the merge record.' );
		}
		$merge_id = (int) $wpdb->insert_id;

		$wpdb->query( 'COMMIT' );

		/**
		 * Fires after a character was merged into another.
		 *
		 * @param int $survivor_id The character that stays.
		 * @param int $alias_id    The character that is now an alias of it.
		 * @param int $merge_id    The ledger row.
		 */
		do_action( 'oat_character_merged', $survivor_id, $alias_id, $merge_id );

		return $merge_id;
	}

	/**
	 * Undoes a merge from its ledger: the duplicate is a character again and every row the merge moved goes back.
	 *
	 * A row that changed since the merge is left where it is and reported (an entry filed on the primary after the merge
	 * stays on the primary). A merge cannot be undone while its primary is itself merged into another: undo that one first.
	 *
	 * @param int $merge_id The ledger row.
	 * @param int $user_id  Who undid it.
	 * @return array|WP_Error restored counts and what was left.
	 */
	public static function unmerge( $merge_id, $user_id ) {
		global $wpdb;
		$p = $wpdb->prefix;

		if ( ! self::transactional() ) {
			return new WP_Error( 'oat_merge_engine', 'The merge needs transactional tables and one of them is not.' );
		}
		$wpdb->query( 'START TRANSACTION' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}oat_character_merges WHERE id = %d FOR UPDATE", (int) $merge_id ) );
		if ( ! $row ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'oat_merge_missing', 'No such merge.' );
		}
		if ( $row->undone_at ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'oat_merge_undone', 'That merge was already undone.' );
		}
		$survivor = OAT_Character::find_raw( (int) $row->survivor_id );
		$alias    = OAT_Character::find_raw( (int) $row->alias_id );
		if ( ! $survivor || ! $alias || (int) $alias->merged_into_id !== (int) $survivor->id || ! empty( $survivor->merged_into_id ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'oat_merge_blocked', 'The primary was merged into another character since. Undo the later merge first.' );
		}
		$ledger = json_decode( (string) $row->moved_json, true );
		if ( ! is_array( $ledger ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'oat_merge_ledger', 'The merge record is unreadable.' );
		}
		$left    = array();
		$counts  = array( 'entries' => 0, 'content' => 0, 'meta' => 0, 'grants' => 0, 'fields' => 0, 'other_json' => 0 );
		$sid     = (int) $survivor->id;
		$aid     = (int) $alias->id;
		$fail    = function ( $why ) use ( $wpdb ) {
			$err = $wpdb->last_error;
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'oat_unmerge_failed', $why . ( $err ? ' (' . $err . ')' : '' ) );
		};

		// The duplicate is a character again first, so its external id and account link can be given back.
		$ext_taken = isset( $ledger['survivor_fields']['external_uuid'] ) ? $ledger['survivor_fields']['external_uuid'] : null;
		if ( $ext_taken && (string) $survivor->external_uuid === (string) $ext_taken['new'] ) {
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_characters SET external_uuid = NULL WHERE id = %d", $sid ) ) ) {
				return $fail( 'Could not free the primary\'s external id.' );
			}
		}
		// prepare() turns a PHP null into '', so a NULL is written as the literal.
		$old_user = isset( $ledger['alias']['wp_user_id'] ) && ! self::blank( $ledger['alias']['wp_user_id'] ) ? (int) $ledger['alias']['wp_user_id'] : null;
		$old_ext  = isset( $ledger['alias']['external_uuid'] ) && ! self::blank( $ledger['alias']['external_uuid'] ) ? (string) $ledger['alias']['external_uuid'] : null;
		$sets     = array(
			'merged_into_id = NULL', 'merged_at = NULL', 'merged_by = NULL',
			'updated_at = ' . time(),
			null === $old_user ? 'wp_user_id = NULL' : $wpdb->prepare( 'wp_user_id = %d', $old_user ),
			null === $old_ext ? 'external_uuid = NULL' : $wpdb->prepare( 'external_uuid = %s', $old_ext ),
		);
		if ( false === $wpdb->query( "UPDATE {$p}oat_characters SET " . implode( ', ', $sets ) . $wpdb->prepare( ' WHERE id = %d', $aid ) ) ) {
			return $fail( 'Could not restore the duplicate.' );
		}

		// Entries and content that are still on the primary go back.
		foreach ( array( 'entries' => 'oat_entries', 'content' => 'oat_character_content' ) as $key => $table ) {
			$ids = array_map( 'intval', (array) $ledger[ $key ] );
			if ( ! $ids ) {
				continue;
			}
			$in   = implode( ',', $ids );
			$back = $wpdb->query( $wpdb->prepare( "UPDATE {$p}{$table} SET character_id = %d WHERE id IN ({$in}) AND character_id = %d", $aid, $sid ) );
			if ( false === $back ) {
				return $fail( 'Could not move ' . $key . ' back.' );
			}
			$counts[ $key ] = (int) $back;
			if ( (int) $back < count( $ids ) ) {
				$left[] = ( count( $ids ) - (int) $back ) . ' ' . $key . ' row(s) had changed since and stay where they are.';
			}
		}
		// Meta values that still hold what the merge wrote go back.
		foreach ( (array) $ledger['meta'] as $m ) {
			$back = $wpdb->update( $p . 'oat_entry_meta', array( 'meta_value' => $m['old'] ), array( 'id' => (int) $m['id'], 'meta_value' => $m['new'] ), array( '%s' ), array( '%d', '%s' ) );
			if ( false === $back ) {
				return $fail( 'Could not restore an entry reference.' );
			}
			$counts['meta'] += (int) $back;
		}
		foreach ( (array) $ledger['other_json'] as $o ) {
			$back = $wpdb->update( $p . 'oat_characters', array( $o['col'] => $o['old'] ), array( 'id' => (int) $o['id'], $o['col'] => $o['new'] ), array( '%s' ), array( '%d', '%s' ) );
			if ( false === $back ) {
				return $fail( 'Could not restore another character\'s record.' );
			}
			$counts['other_json'] += (int) $back;
		}
		// Grants.
		foreach ( (array) $ledger['grants'] as $g ) {
			if ( 'moved' === $g['action'] ) {
				$back = $wpdb->update( $p . 'oat_registry_access', array( 'character_id' => $aid ), array( 'id' => (int) $g['id'], 'character_id' => $sid ), array( '%d' ), array( '%d', '%d' ) );
			} else {
				$back = $wpdb->query( $wpdb->prepare(
					"UPDATE {$p}oat_registry_access SET expires_at = " . ( null === $g['expires_at'] ? 'NULL' : '%d' ) . " WHERE id = %d AND expires_at = %d",
					null === $g['expires_at'] ? array( (int) $g['id'], (int) $g['new_expires_at'] ) : array( (int) $g['expires_at'], (int) $g['id'], (int) $g['new_expires_at'] )
				) );
			}
			if ( false === $back ) {
				return $fail( 'Could not restore a grant.' );
			}
			$counts['grants'] += (int) $back;
		}
		// Older aliases point at the duplicate again.
		$re = array_map( 'intval', (array) $ledger['repointed'] );
		if ( $re ) {
			$in = implode( ',', $re );
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_characters SET merged_into_id = %d WHERE id IN ({$in}) AND merged_into_id = %d", $aid, $sid ) ) ) {
				return $fail( 'Could not re-point the older aliases.' );
			}
		}
		// The primary's fields that the merge changed and nobody changed since go back.
		$restore = array();
		foreach ( (array) $ledger['survivor_fields'] as $f => $v ) {
			if ( 'external_uuid' === $f ) {
				continue;
			}
			if ( (string) $survivor->$f === (string) $v['new'] ) {
				$restore[ $f ] = $v['old'];
			} else {
				$left[] = 'The primary\'s ' . $f . ' was changed since the merge, so it was not put back.';
			}
		}
		if ( $restore ) {
			// update() writes a PHP null as NULL.
			OAT_Character::update( $sid, $restore );
			$counts['fields'] = count( $restore );
		}
		if ( $ext_taken && ! self::blank( $ext_taken['old'] ) ) {
			// The primary had an external id of its own before the merge took the duplicate's place in it: give it back.
			$wpdb->query( $wpdb->prepare( "UPDATE {$p}oat_characters SET external_uuid = %s WHERE id = %d AND external_uuid IS NULL", (string) $ext_taken['old'], $sid ) );
		}

		if ( false === $wpdb->update( $p . 'oat_character_merges', array( 'undone_by' => (int) $user_id, 'undone_at' => time() ), array( 'id' => (int) $merge_id ), array( '%d', '%d' ), array( '%d' ) ) ) {
			return $fail( 'Could not record the undo.' );
		}
		$wpdb->query( 'COMMIT' );
		do_action( 'oat_character_unmerged', $sid, $aid, (int) $merge_id );
		return array( 'counts' => $counts, 'left' => $left );
	}

	/**
	 * Both rows, or an error saying why these two cannot be merged.
	 *
	 * @return array|WP_Error [ survivor, alias ].
	 */
	private static function validate( $survivor_id, $alias_id ) {
		if ( $survivor_id <= 0 || $alias_id <= 0 ) {
			return new WP_Error( 'oat_merge_pick', 'Choose both characters.' );
		}
		if ( $survivor_id === $alias_id ) {
			return new WP_Error( 'oat_merge_same', 'That is one character, not two.' );
		}
		$survivor = OAT_Character::find_raw( $survivor_id );
		$alias    = OAT_Character::find_raw( $alias_id );
		if ( ! $survivor || ! $alias ) {
			return new WP_Error( 'oat_merge_missing', 'One of the characters does not exist.' );
		}
		if ( ! empty( $survivor->merged_into_id ) ) {
			return new WP_Error( 'oat_merge_survivor_alias', 'The character to keep was already merged into another one.' );
		}
		if ( ! empty( $alias->merged_into_id ) ) {
			return new WP_Error( 'oat_merge_alias_merged', 'The duplicate was already merged into another character.' );
		}
		return array( $survivor, $alias );
	}

	/**
	 * What would happen to each of the duplicate's grants.
	 *
	 * A coordinator grant moves to the primary (an ended one too, as history), unless the primary already holds the same one:
	 * then the duplicate's ends. A chronicle grant comes from where the character is, so the primary's own stands and the
	 * duplicate's ends; an ended one stays as history.
	 *
	 * @return array Each: id, type, value, action (move|end|keep), expires_at.
	 */
	private static function plan_grants( $survivor_id, $alias_id, $now ) {
		global $wpdb;
		$p      = $wpdb->prefix;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}oat_registry_access WHERE character_id = %d ORDER BY id ASC", $alias_id ) );
		$held   = array();
		$active = $wpdb->get_results( $wpdb->prepare(
			"SELECT grant_type, grant_value FROM {$p}oat_registry_access WHERE character_id = %d AND (starts_at IS NULL OR starts_at <= %d) AND (expires_at IS NULL OR expires_at >= %d)",
			$survivor_id, $now, $now
		) );
		foreach ( (array) $active as $a ) {
			$held[ $a->grant_type . '|' . $a->grant_value ] = true;
		}
		$plan = array();
		foreach ( (array) $rows as $g ) {
			$ended  = null !== $g->expires_at && (int) $g->expires_at < $now;
			$action = 'keep';
			if ( 'coordinator' === $g->grant_type ) {
				if ( $ended ) {
					$action = 'move';
				} elseif ( isset( $held[ $g->grant_type . '|' . $g->grant_value ] ) ) {
					$action = 'end';
				} else {
					$action = 'move';
					$held[ $g->grant_type . '|' . $g->grant_value ] = true;
				}
			} elseif ( 'chronicle' === $g->grant_type && ! $ended ) {
				$action = 'end';
			}
			$plan[] = array(
				'id'         => (int) $g->id,
				'type'       => $g->grant_type,
				'value'      => $g->grant_value,
				'action'     => $action,
				'expires_at' => null === $g->expires_at ? null : (int) $g->expires_at,
			);
		}
		return $plan;
	}

	/** Whether every table a merge writes to is InnoDB (so ROLLBACK really undoes a failed merge). */
	public static function transactional() {
		global $wpdb;
		$tables = self::tables();
		$in     = "'" . implode( "','", array_map( 'esc_sql', $tables ) ) . "'";
		$rows   = $wpdb->get_col( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in})" );
		if ( count( $rows ) < count( $tables ) ) {
			return false;
		}
		foreach ( $rows as $engine ) {
			if ( 'innodb' !== strtolower( (string) $engine ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Characters that look like the same one: the same name and player email, more than one record. A place to start; a
	 * match is a suggestion, never merged on its own.
	 *
	 * @param int $limit Most groups.
	 * @return array Each group: name, email, ids.
	 */
	public static function duplicate_groups( $limit = 50 ) {
		global $wpdb;
		$p    = $wpdb->prefix;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT LOWER(TRIM(character_name)) AS n, LOWER(TRIM(player_email)) AS e, COUNT(*) AS c, GROUP_CONCAT(id ORDER BY id) AS ids
			 FROM {$p}oat_characters
			 WHERE merged_into_id IS NULL AND TRIM(player_email) <> '' AND TRIM(character_name) <> ''
			 GROUP BY n, e HAVING c > 1 ORDER BY c DESC, n ASC LIMIT %d",
			(int) $limit
		) );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( 'name' => $r->n, 'email' => $r->e, 'ids' => array_map( 'intval', explode( ',', $r->ids ) ) );
		}
		return $out;
	}

	/**
	 * The merge ledger, newest first.
	 *
	 * @param int $limit Most rows.
	 * @return array
	 */
	public static function history( $limit = 50 ) {
		global $wpdb;
		$p = $wpdb->prefix;
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT m.*, s.character_name AS survivor_name, a.character_name AS alias_name
			 FROM {$p}oat_character_merges m
			 LEFT JOIN {$p}oat_characters s ON s.id = m.survivor_id
			 LEFT JOIN {$p}oat_characters a ON a.id = m.alias_id
			 ORDER BY m.id DESC LIMIT %d",
			(int) $limit
		) );
	}
}
