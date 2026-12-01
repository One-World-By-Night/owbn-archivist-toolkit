<?php
/**
 * OAT Authorization.
 *
 * Bridge between accessSchema role paths and WordPress capabilities.
 * Uses owc_asc_* wrappers from owbn-client's centralized ASC module.
 * Fallback: WP capability check when ASC is unavailable.
 */

defined( 'ABSPATH' ) || exit;

class OAT_Authorization {

    /**
     * ASC client identifier.
     */
    const CLIENT_ID = 'oat';

    /**
     * A chronicle staff role: HST, staff, CM, AST, SUG or ST. Group 1 is the chronicle slug.
     */
    const STAFF_ROLE_PATTERN = '#^chronicle/([^/]+)/(hst|staff|cm|ast|sug|st(?=$|/))#i';

    /**
     * Check if the current user has access via ASC role path,
     * with WordPress capability as fallback.
     *
     * @param string      $capability WP capability name (fallback).
     * @param string|null $role_path  ASC role path (primary).
     * @return bool
     */
    public static function check( $capability, $role_path = null ) {
        $user = wp_get_current_user();
        if ( ! $user || ! $user->exists() ) {
            return false;
        }

        // Primary: ASC centralized check.
        if ( $role_path && function_exists( 'owc_asc_check_access' ) ) {
            $result = owc_asc_check_access(
                self::CLIENT_ID,
                $user->user_email,
                $role_path,
                true
            );
            if ( is_bool( $result ) ) {
                return $result;
            }
        }

        // Fallback: WordPress capability.
        return current_user_can( $capability );
    }

    /**
     * Get all ASC roles for the current user.
     *
     * @return array
     */
    public static function get_user_roles() {
        $user = wp_get_current_user();
        if ( ! $user || ! $user->exists() ) {
            return array();
        }

        if ( function_exists( 'owc_asc_get_user_roles' ) ) {
            $result = owc_asc_get_user_roles( self::CLIENT_ID, $user->user_email );
            if ( is_array( $result ) && isset( $result['roles'] ) ) {
                return $result['roles'];
            }
            return is_array( $result ) ? $result : array();
        }

        return array();
    }

    /**
     * Get all user IDs that hold a given ASC role path.
     *
     * @param string $role_path ASC role path.
     * @return array User data.
     */
    public static function get_users_with_role( $role_path ) {
        // Support a pipe-delimited UNION of role paths so a single workflow step
        // can assign more than one office (e.g. a Coordinator AND their
        // Sub-Coordinator). AccessSchema has no wildcard/prefix query, so each
        // exact path is resolved separately and the local WP ids are merged.
        if ( is_string( $role_path ) && strpos( $role_path, '|' ) !== false ) {
            $merged = array();
            foreach ( explode( '|', $role_path ) as $one ) {
                $one = trim( $one );
                if ( '' !== $one ) {
                    $merged = array_merge( $merged, self::get_users_with_role( $one ) );
                }
            }
            return array_values( array_unique( array_filter( $merged ) ) );
        }
        if ( ! function_exists( 'owc_asc_get_users_by_role' ) ) {
            return array();
        }
        $result = owc_asc_get_users_by_role( self::CLIENT_ID, $role_path );
        if ( ! is_array( $result ) ) {
            return array();
        }

        return self::local_user_ids( $result );
    }

    /**
     * Local WordPress user ids for role holders, matched by email only. AccessSchema returns holder objects
     * ({user_id, display_name, email, user_login, player_id}) whose 'user_id' is the AccessSchema id, not the local WP id,
     * so a holder is the local account with the same email; one with no account here is left out.
     *
     * @param array $holders Holders as AccessSchema returned them.
     * @return int[]
     */
    public static function local_user_ids( array $holders ) {
        $ids = array();
        foreach ( $holders as $holder ) {
            if ( is_int( $holder ) || ( is_string( $holder ) && ctype_digit( $holder ) ) ) {
                $ids[] = (int) $holder; // bare WP user id
                continue;
            }
            if ( is_array( $holder ) && ! empty( $holder['email'] ) ) {
                $u = get_user_by( 'email', $holder['email'] );
                if ( $u ) {
                    $ids[] = (int) $u->ID;
                }
            }
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /**
     * Get the character-search roles the current user qualifies for.
     *
     * Returns an array of submitter_role values the user is allowed to use,
     * ordered from most permissive to least:
     *   archivist   → all characters
     *   coordinator → all characters
     *   staff       → characters in the user's chronicle(s)
     *   player      → own characters only (always granted)
     *
     * @return array e.g. ['staff', 'player'] or ['archivist', 'coordinator', 'staff', 'player']
     */
    public static function get_character_search_roles() {
        $user = wp_get_current_user();

        if ( ! $user || ! $user->exists() ) {
            return array( 'player' );
        }

        return self::character_search_roles_for( $user, self::get_user_roles() );
    }

    /**
     * The character-search roles a given user qualifies for, from their ASC role paths.
     *
     * @param WP_User $user      The user.
     * @param array   $asc_roles The user's ASC role paths.
     * @return array Same shape as get_character_search_roles().
     */
    public static function character_search_roles_for( $user, array $asc_roles ) {
        $roles = array();

        // Archivist / Exec / WP Admin.
        if ( $user->has_cap( OAT_Constants::CAP_ARCHIVIST ) || $user->has_cap( OAT_Constants::CAP_EXEC_OVERSIGHT ) || $user->has_cap( 'manage_options' ) ) {
            $roles[] = 'archivist';
        }

        $has_coord = false;
        $has_staff = false;

        foreach ( $asc_roles as $role ) {
            if ( preg_match( '#^coordinator/[^/]+/(coordinator|sub-coordinator)$#i', $role ) ) {
                $has_coord = true;
            }
            // Coordinator-tier: any exec office's coordinator grants archivist scope.
            // Staff-tier: only exec/archivist/staff (the dedicated archivist staff role).
            if ( preg_match( '#^exec/(archivist|web|head-coordinator|ahc1|ahc2|admin)/coordinator$#i', $role )
                || preg_match( '#^exec/archivist/staff$#i', $role ) ) {
                if ( ! in_array( 'archivist', $roles, true ) ) {
                    $roles[] = 'archivist';
                }
            }
            if ( preg_match( self::STAFF_ROLE_PATTERN, $role ) ) {
                $has_staff = true;
            }
        }

        if ( $has_coord ) {
            $roles[] = 'coordinator';
        }
        if ( $has_staff ) {
            $roles[] = 'staff';
        }

        // Player is always available.
        $roles[] = 'player';

        return $roles;
    }

    /**
     * The chronicles where the given ASC role paths make someone staff (HST, staff, CM, AST, SUG or ST).
     *
     * @param array $asc_roles ASC role paths.
     * @return string[] Lowercase chronicle slugs.
     */
    public static function staff_chronicle_slugs( array $asc_roles ) {
        $slugs = array();
        foreach ( $asc_roles as $role ) {
            if ( preg_match( self::STAFF_ROLE_PATTERN, (string) $role, $m ) ) {
                $slugs[] = strtolower( $m[1] );
            }
        }
        return array_values( array_unique( $slugs ) );
    }

    /**
     * Cap a requested submitter_role to the user's actual permissions.
     *
     * If the requested role is not in the user's allowed roles,
     * returns the most permissive role they do have.
     *
     * @param string $requested_role The role the client submitted.
     * @return string The enforced role.
     */
    public static function enforce_character_search_role( $requested_role ) {
        $allowed = self::get_character_search_roles();

        if ( in_array( $requested_role, $allowed, true ) ) {
            return $requested_role;
        }

        // Return the most permissive role the user actually has.
        return $allowed[0];
    }

    /**
     * Whether the current user may set a character's status to Dead: site admins, the Archivist, AHCs and Web, the HST of
     * the chronicle a PC or chronicle NPC belongs to, and the Coordinator or Sub-Coordinator of the office an office NPC
     * belongs to. Other chronicle staff and the player do not.
     *
     * @param array|object $character The character record as stored.
     * @param array|null   $roles     AccessSchema role paths; null reads the current user's.
     * @return bool
     */
    public static function can_mark_dead( $character, $roles = null ) {
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }
        $user = wp_get_current_user();
        if ( ! $user || ! $user->exists() ) {
            return false;
        }
        $roles     = null === $roles ? self::get_user_roles() : $roles;
        $c         = (array) $character;
        $is_pc     = 'pc' === strtolower( trim( (string) ( $c['pc_npc'] ?? '' ) ) );
        $kind      = $is_pc ? 'chronicle' : OAT_Character::npc_kind( $c );
        $chronicle = strtolower( trim( (string) ( $c['chronicle_slug'] ?? '' ) ) );
        $office    = strtolower( trim( (string) ( $c['npc_coordinator'] ?? '' ) ) );

        foreach ( (array) $roles as $role ) {
            $role = strtolower( trim( (string) $role ) );
            if ( preg_match( '#^exec/(archivist|ahc1|ahc2|web)/coordinator$#', $role ) ) {
                return true;
            }
            if ( 'chronicle' === $kind && '' !== $chronicle && 'chronicle/' . $chronicle . '/hst' === $role ) {
                return true;
            }
            if ( 'coordinator' === $kind && '' !== $office
                && ( 'coordinator/' . $office . '/coordinator' === $role || 'coordinator/' . $office . '/sub-coordinator' === $role )
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a change sets a character to Dead that is not Dead already.
     *
     * @param array|object $character The character record as stored.
     * @param array        $update    Fields about to be saved.
     * @return bool
     */
    public static function update_marks_dead( $character, array $update ) {
        if ( ! isset( $update['status'] ) || 'dead' !== strtolower( trim( (string) $update['status'] ) ) ) {
            return false;
        }
        $c = (array) $character;
        return 'dead' !== strtolower( trim( (string) ( $c['status'] ?? '' ) ) );
    }

    /**
     * Return a WP_Error for permission denied.
     *
     * @param string $message
     * @return WP_Error
     */
    public static function denied( $message = 'You do not have permission.' ) {
        return new WP_Error( 'oat_forbidden', $message, array( 'status' => 403 ) );
    }
}
