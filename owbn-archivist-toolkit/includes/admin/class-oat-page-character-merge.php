<?php

defined( 'ABSPATH' ) || exit;

/**
 * Archivist > Merge Characters: pick two records of one character, see exactly what the merge would move, merge them, and undo
 * a merge from its record. Archivist only. The work is in OAT_Character_Merge; this page only asks, shows and confirms.
 */
class OAT_Page_Character_Merge {

	const PAGE   = 'oat-character-merge';
	const ACTION = 'oat_character_merge';

	/** Labels for the fields a merge can fill or replace. */
	private static function labels() {
		return array(
			'character_name'    => 'Character name',
			'player_name'       => 'Player name',
			'player_email'      => 'Player email',
			'wp_user_id'        => 'Linked account (user id)',
			'chronicle_slug'    => 'Chronicle',
			'pc_npc'            => 'PC or NPC',
			'creature_type'     => 'Creature type',
			'creature_sub_type' => 'Sub type',
			'creature_variant'  => 'Variant',
			'creature_genre'    => 'Genre',
			'status'            => 'Status',
			'npc_coordinator'   => 'NPC office',
			'npc_type'          => 'NPC owner type',
			'fame_json'         => 'Fame',
			'connections_json'  => 'Connections',
		);
	}

	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private static function flash( $type, $message ) {
		set_transient( 'oat_merge_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 300 );
	}

	/** Handles the two POST actions, then redirects. Runs at admin_init. */
	public static function maybe_handle() {
		if ( empty( $_GET['page'] ) || self::PAGE !== $_GET['page'] || 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['oat_merge_action'] ) ) {
			return;
		}
		if ( ! current_user_can( OAT_Constants::CAP_ARCHIVIST ) ) {
			wp_die( esc_html__( 'You do not have permission to merge characters.', 'owbn-archivist-toolkit' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$action = sanitize_key( wp_unslash( $_POST['oat_merge_action'] ) );
		$user   = get_current_user_id();

		if ( 'merge' === $action ) {
			$survivor = isset( $_POST['survivor'] ) ? absint( $_POST['survivor'] ) : 0;
			$alias    = isset( $_POST['alias'] ) ? absint( $_POST['alias'] ) : 0;
			$reason   = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
			$choices  = array();
			if ( isset( $_POST['choice'] ) && is_array( $_POST['choice'] ) ) {
				foreach ( wp_unslash( $_POST['choice'] ) as $field => $value ) {
					if ( in_array( $field, OAT_Character_Merge::FIELDS, true ) && in_array( $value, array( 'alias', 'survivor' ), true ) ) {
						$choices[ $field ] = $value;
					}
				}
			}
			if ( '' === trim( $reason ) ) {
				self::flash( 'error', 'Say why these two are being merged. It is kept with the merge record.' );
				wp_safe_redirect( self::url( array( 'survivor' => $survivor, 'alias' => $alias ) ) );
				exit;
			}
			$result = OAT_Character_Merge::merge( $survivor, $alias, $choices, $user, $reason );
			if ( is_wp_error( $result ) ) {
				self::flash( 'error', $result->get_error_message() );
				wp_safe_redirect( self::url( array( 'survivor' => $survivor, 'alias' => $alias ) ) );
				exit;
			}
			self::flash( 'success', 'Merged. Character #' . $alias . ' is now an alias of #' . $survivor . '. Merge record #' . (int) $result . ' can undo it.' );
			wp_safe_redirect( self::url() );
			exit;
		}

		if ( 'unmerge' === $action ) {
			$merge_id = isset( $_POST['merge_id'] ) ? absint( $_POST['merge_id'] ) : 0;
			$result   = OAT_Character_Merge::unmerge( $merge_id, $user );
			if ( is_wp_error( $result ) ) {
				self::flash( 'error', $result->get_error_message() );
			} else {
				$c   = $result['counts'];
				$msg = 'Undone. Moved back: ' . (int) $c['entries'] . ' entries, ' . (int) $c['content'] . ' content items, ' . (int) $c['meta'] . ' entry references, ' . (int) $c['grants'] . ' grants, ' . (int) $c['fields'] . ' fields.';
				if ( $result['left'] ) {
					$msg .= ' Left as they are: ' . implode( ' ', $result['left'] );
				}
				self::flash( 'success', $msg );
			}
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function render() {
		if ( ! current_user_can( OAT_Constants::CAP_ARCHIVIST ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'owbn-archivist-toolkit' ) );
		}
		echo '<div class="wrap oat-character-merge"><h1>' . esc_html__( 'Merge Characters', 'owbn-archivist-toolkit' ) . '</h1>';

		$notice = get_transient( 'oat_merge_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'oat_merge_notice_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( 'success' === $notice['type'] ? 'success' : 'error' ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}

		$survivor = isset( $_GET['survivor'] ) ? absint( $_GET['survivor'] ) : 0;
		$alias    = isset( $_GET['alias'] ) ? absint( $_GET['alias'] ) : 0;

		if ( $survivor && $alias ) {
			self::render_preview( $survivor, $alias );
		} else {
			echo '<p>' . esc_html__( 'Two records of one character become one. The record you keep stays as it is and takes the duplicate\'s requests, content and references. The duplicate stays on file as an alias: its old id and UUID still open the character you kept, and it no longer shows in lists, searches or reports. A merge can be undone from the list at the bottom.', 'owbn-archivist-toolkit' ) . '</p>';
			self::render_search();
			self::render_duplicates();
		}
		self::render_history();
		echo '</div>';
	}

	/** Search by name, player, email or #id, with a Keep and a Duplicate choice on each row. */
	private static function render_search() {
		global $wpdb;
		$term = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		echo '<h2>' . esc_html__( 'Find the two records', 'owbn-archivist-toolkit' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<input type="search" name="s" value="' . esc_attr( $term ) . '" placeholder="' . esc_attr__( 'Character, player, email or #id', 'owbn-archivist-toolkit' ) . '" class="regular-text"> ';
		echo '<button class="button">' . esc_html__( 'Search', 'owbn-archivist-toolkit' ) . '</button></form>';
		if ( strlen( $term ) < 2 ) {
			return;
		}
		$p    = $wpdb->prefix;
		$like = '%' . $wpdb->esc_like( ltrim( $term, '#' ) ) . '%';
		$id   = ctype_digit( ltrim( $term, '#' ) ) ? (int) ltrim( $term, '#' ) : 0;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.id, c.character_name, c.player_name, c.player_email, c.chronicle_slug, c.pc_npc, c.status, c.creature_type,
			        (SELECT COUNT(*) FROM {$p}oat_entries e WHERE e.character_id = c.id) AS entries
			   FROM {$p}oat_characters c
			  WHERE c.merged_into_id IS NULL AND ( c.character_name LIKE %s OR c.player_name LIKE %s OR c.player_email LIKE %s OR c.id = %d )
			  ORDER BY c.character_name ASC, c.id ASC LIMIT 50",
			$like, $like, $like, $id
		) );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing found.', 'owbn-archivist-toolkit' ) . '</p>';
			return;
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<table class="widefat striped" style="max-width:1100px;margin-top:10px"><thead><tr><th>Keep</th><th>Duplicate</th><th>#</th><th>Character</th><th>Player</th><th>Chronicle</th><th>Type</th><th>Status</th><th>Requests</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td><input type="radio" name="survivor" value="' . (int) $r->id . '" required></td><td><input type="radio" name="alias" value="' . (int) $r->id . '" required></td>';
			echo '<td>' . (int) $r->id . '</td><td>' . esc_html( (string) $r->character_name ) . '</td><td>' . esc_html( trim( $r->player_name . ' ' . ( $r->player_email ? '<' . $r->player_email . '>' : '' ) ) ) . '</td>';
			echo '<td>' . esc_html( (string) $r->chronicle_slug ) . '</td><td>' . esc_html( strtoupper( (string) $r->pc_npc ) . ' ' . (string) $r->creature_type ) . '</td><td>' . esc_html( (string) $r->status ) . '</td><td>' . (int) $r->entries . '</td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">' . esc_html__( 'Compare these two', 'owbn-archivist-toolkit' ) . '</button></p></form>';
	}

	/** Records that share a name and player email: a place to start, never merged on their own. */
	private static function render_duplicates() {
		global $wpdb;
		$groups = OAT_Character_Merge::duplicate_groups( 40 );
		echo '<h2>' . esc_html__( 'Possible duplicates', 'owbn-archivist-toolkit' ) . '</h2>';
		if ( ! $groups ) {
			echo '<p>' . esc_html__( 'No two records share a character name and player email.', 'owbn-archivist-toolkit' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'The same character name and the same player email on more than one record. A match is only a suggestion: look before merging.', 'owbn-archivist-toolkit' ) . '</p>';
		$p = $wpdb->prefix;
		echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Character</th><th>Player email</th><th>Records (id, requests)</th><th></th></tr></thead><tbody>';
		foreach ( $groups as $g ) {
			$ids    = array_map( 'intval', $g['ids'] );
			$counts = array();
			foreach ( $wpdb->get_results( "SELECT character_id, COUNT(*) n FROM {$p}oat_entries WHERE character_id IN (" . implode( ',', $ids ) . ') GROUP BY character_id' ) as $r ) {
				$counts[ (int) $r->character_id ] = (int) $r->n;
			}
			// The record with the most requests stays; ties keep the older one.
			usort( $ids, function ( $a, $b ) use ( $counts ) {
				$ca = isset( $counts[ $a ] ) ? $counts[ $a ] : 0;
				$cb = isset( $counts[ $b ] ) ? $counts[ $b ] : 0;
				return $cb <=> $ca ?: $a <=> $b;
			} );
			// A big group lists its first records and links; the rest are one search away.
			$total = count( $ids );
			$parts = array();
			foreach ( array_slice( $ids, 0, 6 ) as $i ) {
				$parts[] = '#' . $i . ' (' . ( isset( $counts[ $i ] ) ? $counts[ $i ] : 0 ) . ')';
			}
			$links = array();
			for ( $k = 1; $k < min( $total, 4 ); $k++ ) {
				$links[] = '<a href="' . esc_url( self::url( array( 'survivor' => $ids[0], 'alias' => $ids[ $k ] ) ) ) . '">' . esc_html( 'Compare #' . $ids[0] . ' and #' . $ids[ $k ] ) . '</a>';
			}
			$more = $total > 6 ? ' ' . sprintf( '(+%d more records)', $total - 6 ) : '';
			echo '<tr><td>' . esc_html( $g['name'] ) . '</td><td>' . esc_html( $g['email'] ) . '</td><td>' . esc_html( implode( ', ', $parts ) . $more ) . '</td><td>' . implode( ' | ', $links ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** The side-by-side comparison, what would move, and the confirm form. */
	private static function render_preview( $survivor_id, $alias_id ) {
		$pv = OAT_Character_Merge::preview( $survivor_id, $alias_id );
		if ( is_wp_error( $pv ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $pv->get_error_message() ) . '</p></div><p><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'Back', 'owbn-archivist-toolkit' ) . '</a></p>';
			return;
		}
		$s      = $pv['survivor'];
		$a      = $pv['alias'];
		$labels = self::labels();
		$c      = $pv['counts'];

		echo '<p><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'Back to search', 'owbn-archivist-toolkit' ) . '</a> &nbsp;|&nbsp; <a href="' . esc_url( self::url( array( 'survivor' => $alias_id, 'alias' => $survivor_id ) ) ) . '">' . esc_html__( 'Swap: keep the other one', 'owbn-archivist-toolkit' ) . '</a></p>';
		echo '<h2>' . esc_html( sprintf( 'Keep #%d, merge #%d into it', $survivor_id, $alias_id ) ) . '</h2>';

		foreach ( $pv['warnings'] as $w ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $w ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="oat_merge_action" value="merge"><input type="hidden" name="survivor" value="' . (int) $survivor_id . '"><input type="hidden" name="alias" value="' . (int) $alias_id . '">';

		echo '<h3>' . esc_html__( 'The two records', 'owbn-archivist-toolkit' ) . '</h3>';
		echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th></th><th>' . esc_html( 'Keep: #' . $survivor_id ) . '</th><th>' . esc_html( 'Duplicate: #' . $alias_id ) . '</th><th>' . esc_html__( 'Use', 'owbn-archivist-toolkit' ) . '</th></tr></thead><tbody>';
		echo '<tr><td>UUID</td><td><code>' . esc_html( $s->uuid ) . '</code></td><td><code>' . esc_html( $a->uuid ) . '</code></td><td>' . esc_html__( 'Both UUIDs open the kept character afterwards.', 'owbn-archivist-toolkit' ) . '</td></tr>';
		foreach ( $pv['fields'] as $f => $info ) {
			$sv = null === $info['survivor'] ? '' : (string) $info['survivor'];
			$av = null === $info['alias'] ? '' : (string) $info['alias'];
			if ( strlen( $sv ) > 160 ) {
				$sv = substr( $sv, 0, 160 ) . '...';
			}
			if ( strlen( $av ) > 160 ) {
				$av = substr( $av, 0, 160 ) . '...';
			}
			echo '<tr' . ( 'same' === $info['state'] ? ' style="color:#777"' : '' ) . '><td>' . esc_html( $labels[ $f ] ) . '</td><td>' . esc_html( $sv ) . '</td><td>' . esc_html( $av ) . '</td><td>';
			if ( 'same' === $info['state'] ) {
				echo esc_html( '' === $sv && '' === $av ? '' : __( 'Same', 'owbn-archivist-toolkit' ) );
			} elseif ( 'fill' === $info['state'] ) {
				echo '<label><input type="radio" name="choice[' . esc_attr( $f ) . ']" value="alias" checked> ' . esc_html__( 'Fill from the duplicate', 'owbn-archivist-toolkit' ) . '</label><br><label><input type="radio" name="choice[' . esc_attr( $f ) . ']" value="survivor"> ' . esc_html__( 'Leave blank', 'owbn-archivist-toolkit' ) . '</label>';
			} else {
				echo '<label><input type="radio" name="choice[' . esc_attr( $f ) . ']" value="survivor" checked> ' . esc_html__( 'Keep', 'owbn-archivist-toolkit' ) . '</label> &nbsp; <label><input type="radio" name="choice[' . esc_attr( $f ) . ']" value="alias"> ' . esc_html__( 'Use the duplicate\'s', 'owbn-archivist-toolkit' ) . '</label>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'What moves to the kept character', 'owbn-archivist-toolkit' ) . '</h3><ul style="list-style:disc;margin-left:20px">';
		echo '<li>' . esc_html( sprintf( '%d request(s)%s', $c['entries'], $c['entries_open'] ? sprintf( ', %d of them still open', $c['entries_open'] ) : '' ) ) . '</li>';
		echo '<li>' . esc_html( sprintf( '%d learned content item(s)', $c['content'] ) ) . '</li>';
		$keys = array();
		foreach ( $pv['meta_keys'] as $m ) {
			$keys[] = $m->meta_key . ' x' . (int) $m->n;
		}
		echo '<li>' . esc_html( sprintf( '%d request reference(s) to the duplicate\'s UUID%s, and %d to its id', $c['meta_uuid'], $keys ? ' (' . implode( ', ', $keys ) . ')' : '', $c['meta_id'] ) ) . '</li>';
		if ( $c['other_json'] ) {
			echo '<li>' . esc_html( sprintf( '%d other character(s) whose fame or connections name the duplicate', $c['other_json'] ) ) . '</li>';
		}
		if ( $c['older_aliases'] ) {
			echo '<li>' . esc_html( sprintf( '%d older alias(es) of the duplicate now point at the kept character', $c['older_aliases'] ) ) . '</li>';
		}
		echo '</ul>';

		echo '<h3>' . esc_html__( 'The duplicate\'s grants', 'owbn-archivist-toolkit' ) . '</h3>';
		if ( ! $pv['grants'] ) {
			echo '<p>' . esc_html__( 'None.', 'owbn-archivist-toolkit' ) . '</p>';
		} else {
			$say = array(
				'move' => 'Moves to the kept character',
				'end'  => 'Ends (the kept character has its own)',
				'keep' => 'Stays on the duplicate (already ended)',
			);
			echo '<table class="widefat striped" style="max-width:700px"><thead><tr><th>Grant</th><th>What happens</th></tr></thead><tbody>';
			foreach ( $pv['grants'] as $g ) {
				echo '<tr><td>' . esc_html( $g['type'] . ': ' . $g['value'] . ( null !== $g['expires_at'] && $g['expires_at'] < time() ? ' (ended)' : '' ) ) . '</td><td>' . esc_html( $say[ $g['action'] ] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h3>' . esc_html__( 'Why', 'owbn-archivist-toolkit' ) . '</h3>';
		echo '<p><textarea name="reason" rows="3" class="large-text" required placeholder="' . esc_attr__( 'For example: the Registration approval created a second record for the same character.', 'owbn-archivist-toolkit' ) . '" style="max-width:700px"></textarea></p>';
		echo '<p class="description">' . esc_html__( 'Nothing is deleted. Every row the merge moves is written to the merge record, so it can be undone.', 'owbn-archivist-toolkit' ) . '</p>';
		echo '<p><button class="button button-primary"' . ( OAT_Character_Merge::transactional() ? '' : ' disabled' ) . '>' . esc_html( sprintf( 'Merge #%d into #%d', $alias_id, $survivor_id ) ) . '</button></p></form>';
	}

	private static function render_history() {
		$rows = OAT_Character_Merge::history( 50 );
		echo '<h2>' . esc_html__( 'Merge record', 'owbn-archivist-toolkit' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No characters have been merged.', 'owbn-archivist-toolkit' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>#</th><th>When</th><th>By</th><th>Kept</th><th>Merged in</th><th>Why</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $m ) {
			$who = get_userdata( (int) $m->merged_by );
			echo '<tr><td>' . (int) $m->id . '</td><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $m->merged_at ) ) . '</td><td>' . esc_html( $who ? $who->display_name : '#' . (int) $m->merged_by ) . '</td>';
			echo '<td>' . esc_html( '#' . (int) $m->survivor_id . ' ' . (string) $m->survivor_name ) . '</td><td>' . esc_html( '#' . (int) $m->alias_id . ' ' . (string) $m->alias_name ) . '</td><td>' . esc_html( (string) $m->reason ) . '</td><td>';
			if ( $m->undone_at ) {
				echo esc_html( 'Undone ' . wp_date( 'Y-m-d H:i', (int) $m->undone_at ) );
			} else {
				echo '<form method="post" action="' . esc_url( self::url() ) . '" style="display:inline">';
				wp_nonce_field( self::ACTION );
				echo '<input type="hidden" name="oat_merge_action" value="unmerge"><input type="hidden" name="merge_id" value="' . (int) $m->id . '"><button class="button">' . esc_html__( 'Undo', 'owbn-archivist-toolkit' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
