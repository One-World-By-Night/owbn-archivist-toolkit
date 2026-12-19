<?php

defined( 'ABSPATH' ) || exit;

class OAT_Character {

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'oat_characters';
    }

    /**
     * Generate a UUIDv7 (RFC 9562) — PHP 7.4 compatible.
     *
     * @return string
     */
    private static function generate_uuid_v7() {
        $ms   = intval( microtime( true ) * 1000 );
        $ts   = str_pad( dechex( $ms ), 12, '0', STR_PAD_LEFT );
        $rand = random_bytes( 10 );
        $hex  = bin2hex( $rand );

        return sprintf(
            '%s-%s-7%s-%02x%s-%s',
            substr( $ts, 0, 8 ),
            substr( $ts, 8, 4 ),
            substr( $hex, 0, 3 ),
            ( ord( $rand[2] ) & 0x3F ) | 0x80,
            substr( $hex, 6, 2 ),
            substr( $hex, 8, 12 )
        );
    }
    /**
     * SQL condition that leaves out a character merged into another (an alias).
     *
     * @param string $alias Table alias of the characters table ('' for none).
     * @return string e.g. "c.merged_into_id IS NULL".
     */
    public static function live_sql( $alias = '' ) {
        return ( '' !== $alias ? $alias . '.' : '' ) . 'merged_into_id IS NULL';
    }

    /**
     * The row exactly as stored, an alias included (the merge tool and its undo need the alias row itself).
     *
     * @param int $id Character id.
     * @return object|null
     */
    public static function find_raw( $id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE id = %d',
            $id
        ) );
    }

    /**
     * Follows a merged character (an alias) to the one it was merged into.
     *
     * The primary comes back carrying merged_from_id and merged_from_uuid, so a caller that was handed an old id or UUID can
     * tell and pass it on. A row that is not an alias comes back as it is.
     *
     * @param object|null $row Row from the characters table.
     * @return object|null
     */
    private static function follow( $row ) {
        global $wpdb;
        if ( ! $row || empty( $row->merged_into_id ) ) {
            return $row;
        }
        $from = $row;
        for ( $hops = 0; $hops < 5 && $row && ! empty( $row->merged_into_id ); $hops++ ) {
            $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $row->merged_into_id ) );
        }
        if ( $row && empty( $row->merged_into_id ) ) {
            $row->merged_from_id   = (int) $from->id;
            $row->merged_from_uuid = (string) $from->uuid;
        }
        return $row;
    }

    /**
     * The id a write meant for this character belongs on: its own, or its primary's when it was merged.
     *
     * @param int $id Character id.
     * @return int
     */
    public static function resolve_id( $id ) {
        $row = self::follow( self::find_raw( (int) $id ) );
        return $row ? (int) $row->id : (int) $id;
    }

    public static function find( $id ) {
        return self::follow( self::find_raw( $id ) );
    }
    public static function find_by_uuid( $uuid ) {
        global $wpdb;
        return self::follow( $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE uuid = %s',
            $uuid
        ) ) );
    }
    public static function find_by_external_uuid( $external_uuid ) {
        global $wpdb;
        return self::follow( $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE external_uuid = %s',
            $external_uuid
        ) ) );
    }
    public static function find_by_email( $email ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE player_email = %s AND ' . self::live_sql() . ' ORDER BY created_at ASC',
            $email
        ) );
    }
    public static function for_chronicle( $chronicle_slug ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE chronicle_slug = %s AND ' . self::live_sql() . ' ORDER BY character_name ASC',
            $chronicle_slug
        ) );
    }
    /**
     * Which kind of NPC a character record is: 'coordinator' (a Coordinator office's), 'chronicle' (a chronicle's), or '' when
     * it belongs to nobody yet. Records carry the standard types coordinator and chronicle and the older coord_owned and
     * chronicle_owned. A record with no type is a chronicle's when it has a chronicle and no office. Any other type, and an
     * untyped record with both an office and a chronicle, belongs to nobody until it is decided.
     *
     * @param array|object $character The character record.
     * @return string 'coordinator', 'chronicle' or ''.
     */
    public static function npc_kind( $character ) {
        $c    = (array) $character;
        $type = strtolower( trim( (string) ( $c['npc_type'] ?? '' ) ) );
        if ( in_array( $type, array( 'coordinator', 'coord_owned' ), true ) ) {
            return 'coordinator';
        }
        if ( in_array( $type, array( 'chronicle', 'chronicle_owned' ), true ) ) {
            return 'chronicle';
        }
        if ( '' !== $type ) {
            return '';
        }
        $office    = strtolower( trim( (string) ( $c['npc_coordinator'] ?? '' ) ) );
        $chronicle = strtolower( trim( (string) ( $c['chronicle_slug'] ?? '' ) ) );
        return ( '' !== $chronicle && '' === $office ) ? 'chronicle' : '';
    }

    public static function create( $data ) {
        global $wpdb;

        $is_npc = isset( $data['pc_npc'] ) && $data['pc_npc'] === 'npc';
        if ( ! $is_npc && empty( $data['player_name'] ) ) {
            return 0;
        }

        $uuid = isset( $data['uuid'] ) && $data['uuid'] !== '' ? $data['uuid'] : self::generate_uuid_v7();

        $now = time();

        $insert = array(
            'uuid'         => $uuid,
            'player_email' => $data['player_email'],
            'player_name'  => $data['player_name'],
            'created_at'   => $now,
            'updated_at'   => $now,
        );
        $format = array( '%s', '%s', '%s', '%d', '%d' );

        if ( isset( $data['external_uuid'] ) && $data['external_uuid'] !== '' ) {
            $insert['external_uuid'] = $data['external_uuid'];
            $format[] = '%s';
        }
        if ( isset( $data['character_name'] ) && $data['character_name'] !== '' ) {
            $insert['character_name'] = $data['character_name'];
            $format[] = '%s';
        }
        if ( isset( $data['wp_user_id'] ) ) {
            $insert['wp_user_id'] = $data['wp_user_id'];
            $format[] = '%d';
        }
        if ( isset( $data['chronicle_slug'] ) && $data['chronicle_slug'] !== '' ) {
            $insert['chronicle_slug'] = $data['chronicle_slug'];
            $format[] = '%s';
        }
        if ( isset( $data['pc_npc'] ) && in_array( $data['pc_npc'], array( 'pc', 'npc' ), true ) ) {
            $insert['pc_npc'] = $data['pc_npc'];
            $format[] = '%s';
        }
        foreach ( array( 'creature_type', 'creature_sub_type', 'creature_variant', 'creature_genre', 'status', 'npc_coordinator', 'npc_type' ) as $col ) {
            if ( isset( $data[ $col ] ) && $data[ $col ] !== '' ) {
                $insert[ $col ] = $data[ $col ];
                $format[] = '%s';
            }
        }
        foreach ( array( 'fame_json', 'connections_json' ) as $col ) {
            if ( isset( $data[ $col ] ) && $data[ $col ] !== '' ) {
                $insert[ $col ] = $data[ $col ];
                $format[] = '%s';
            }
        }

        $wpdb->insert( self::table(), $insert, $format );
        $id = (int) $wpdb->insert_id;

        if ( $id ) {
            do_action( 'oat_character_created', $id, $insert );
        }

        return $id;
    }
    public static function update( $id, $data ) {
        global $wpdb;

        // A write meant for a merged character lands on the one it was merged into.
        $id = self::resolve_id( $id );

        $allowed = array( 'external_uuid', 'character_name', 'wp_user_id', 'player_email', 'player_name', 'chronicle_slug', 'pc_npc', 'creature_type', 'creature_sub_type', 'creature_variant', 'creature_genre', 'status', 'npc_coordinator', 'npc_type', 'fame_json', 'connections_json' );

        $update = array();
        $format = array();

        foreach ( $allowed as $col ) {
            if ( array_key_exists( $col, $data ) ) {
                $update[ $col ] = $data[ $col ];
                $format[] = $col === 'wp_user_id' ? '%d' : '%s';
            }
        }

        if ( empty( $update ) ) {
            return false;
        }

        // Snapshot the old chronicle_slug and office before the update, for transfer and office-change detection.
        $sets_chronicle = array_key_exists( 'chronicle_slug', $update );
        $sets_office    = array_key_exists( 'npc_coordinator', $update );
        $old_chronicle  = null;
        $old_office     = '';
        if ( $sets_chronicle || $sets_office ) {
            $old = self::find( $id );
            $old_chronicle = $old ? $old->chronicle_slug : null;
            $old_office    = $old ? strtolower( trim( (string) $old->npc_coordinator ) ) : '';
        }

        $update['updated_at'] = time();
        $format[] = '%d';

        $result = false !== $wpdb->update(
            self::table(),
            $update,
            array( 'id' => $id ),
            $format,
            array( '%d' )
        );

        // Fire transfer action if chronicle_slug actually changed, a first chronicle on a character with none included.
        if ( $result && $sets_chronicle ) {
            $new_chronicle = $update['chronicle_slug'];
            if ( (string) $new_chronicle !== (string) $old_chronicle ) {
                do_action( 'oat_character_transferred', $id, $old_chronicle, $new_chronicle );
            }
        }

        // An NPC that leaves an office is no longer that office's: tell the registry so the office's grant can end.
        if ( $result && $sets_office && '' !== $old_office ) {
            $now = self::find( $id );
            if ( $now && 'npc' === strtolower( (string) $now->pc_npc ) && $old_office !== strtolower( trim( (string) $now->npc_coordinator ) ) ) {
                /**
                 * Fires after an NPC's office changed or was cleared.
                 *
                 * @param int    $id         Character id.
                 * @param string $old_office The office it left (lower case).
                 * @param string $new_office The office it is in now, or ''.
                 */
                do_action( 'oat_character_office_changed', $id, $old_office, strtolower( trim( (string) $now->npc_coordinator ) ) );
            }
        }

        if ( $result ) {
            /**
             * Fires after a character's fields were changed.
             *
             * @param int   $id      Character id.
             * @param array $changed The fields that were set.
             */
            do_action( 'oat_character_updated', $id, $update );
        }

        return $result;
    }
    public static function link_user( $id, $wp_user_id ) {
        return self::update( $id, array( 'wp_user_id' => $wp_user_id ) );
    }

    /**
     * Search characters by name with optional LIMIT.
     *
     * @param string $term  Search term (matched with LIKE %term%).
     * @param int    $limit Max results.
     * @return array
     */
    public static function search( $term, $limit = 20 ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE character_name LIKE %s AND ' . self::live_sql() . ' ORDER BY character_name ASC LIMIT %d',
            '%' . $wpdb->esc_like( $term ) . '%',
            $limit
        ) );
    }

    /**
     * Search characters scoped by the submitter role context.
     *
     * Scoping rules:
     *   player      → own characters only (by email)
     *   staff       → characters in the user's chronicle(s)
     *   coordinator → all characters
     *   archivist   → all characters
     *
     * @param string $term           Search term.
     * @param string $submitter_role One of: player, staff, coordinator, archivist.
     * @param int    $limit          Max results.
     * @return array
     */
    public static function for_user_scoped( $term, $submitter_role = 'player', $limit = 20 ) {
        global $wpdb;

        $like  = '%' . $wpdb->esc_like( $term ) . '%';
        $table = self::table();

        // Coordinator and archivist see everything.
        if ( in_array( $submitter_role, array( 'coordinator', 'archivist' ), true ) ) {
            return $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} WHERE character_name LIKE %s AND " . self::live_sql() . " ORDER BY character_name ASC LIMIT %d",
                $like,
                $limit
            ) );
        }

        // Staff see characters in their chronicle(s).
        if ( $submitter_role === 'staff' ) {
            $chronicle_slugs = self::get_user_chronicle_slugs();
            if ( empty( $chronicle_slugs ) ) {
                return self::for_user_scoped( $term, 'player', $limit );
            }

            $placeholders = implode( ',', array_fill( 0, count( $chronicle_slugs ), '%s' ) );
            $args         = $chronicle_slugs;
            $args[]       = $like;
            $args[]       = $limit;

            return $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} WHERE chronicle_slug IN ({$placeholders}) AND character_name LIKE %s AND " . self::live_sql() . " ORDER BY character_name ASC LIMIT %d",
                $args
            ) );
        }

        // Player sees own characters only.
        $user = wp_get_current_user();
        if ( ! $user || ! $user->exists() ) {
            return array();
        }

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE player_email = %s AND character_name LIKE %s AND " . self::live_sql() . " ORDER BY character_name ASC LIMIT %d",
            $user->user_email,
            $like,
            $limit
        ) );
    }

    /**
     * Reassociate characters from an old email to a new WP user.
     *
     * Sets wp_user_id on all characters matching old_email.
     * Optionally updates player_email if a new email is provided.
     *
     * @param string   $old_email      The Drupal-era email to match.
     * @param int      $new_wp_user_id The WP user ID to associate.
     * @param string   $new_email      Optional new email to replace old_email.
     * @return int Number of characters updated.
     */
    public static function reassociate( $old_email, $new_wp_user_id, $new_email = '', $force = false ) {
        global $wpdb;
        $table = self::table();
        $now   = time();

        // Safety: only reassociate unlinked characters or those already linked to this user.
        // Pass $force = true to override and claim characters linked to another user.
        $safety = '';
        if ( ! $force ) {
            $safety = $wpdb->prepare(
                ' AND (wp_user_id IS NULL OR wp_user_id = 0 OR wp_user_id = %d)',
                $new_wp_user_id
            );
        }

        if ( $new_email && $new_email !== $old_email ) {
            return (int) $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET wp_user_id = %d, player_email = %s, updated_at = %d WHERE merged_into_id IS NULL AND player_email = %s",
                $new_wp_user_id,
                $new_email,
                $now,
                $old_email
            ) . $safety );
        }

        return (int) $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET wp_user_id = %d, updated_at = %d WHERE merged_into_id IS NULL AND player_email = %s",
            $new_wp_user_id,
            $now,
            $old_email
        ) . $safety );
    }

    /**
     * Get chronicle slugs the current user has staff access to.
     *
     * @return array Chronicle slug strings.
     */
    private static function get_user_chronicle_slugs() {
        $roles = OAT_Authorization::get_user_roles();
        $slugs = array();

        foreach ( $roles as $role ) {
            if ( preg_match( '#^chronicle/([^/]+)/(hst|staff|cm|ast|st(?=$|/))#i', $role, $m ) ) {
                $slugs[] = $m[1];
            }
        }

        return array_unique( $slugs );
    }
}
