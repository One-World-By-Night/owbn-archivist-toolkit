<?php
/**
 * OAT Database Schema.
 *
 * All 15 table DDL statements formatted for WordPress dbDelta().
 * Source of truth: SCHEMA-DESIGN.md.
 *
 * dbDelta requirements:
 *  - Each field on its own line.
 *  - Two spaces between PRIMARY KEY and the column definition.
 *  - KEY (not INDEX) for secondary indexes.
 *  - Must use $wpdb->get_charset_collate().
 */

defined( 'ABSPATH' ) || exit;

class OAT_Schema {

    /**
     * Return the complete SQL for all OAT tables.
     *
     * @return string
     */
    public static function get_tables() {
        global $wpdb;

        $prefix  = $wpdb->prefix;
        $charset = $wpdb->get_charset_collate();

        $sql = '';

        // ── oat_entries ─────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_entries (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            domain varchar(255) NOT NULL,
            form_slug varchar(100) DEFAULT NULL,
            status varchar(50) NOT NULL DEFAULT 'pending',
            current_step varchar(255) NOT NULL,
            originator_id bigint(20) unsigned NOT NULL,
            chronicle_slug varchar(100) DEFAULT NULL,
            character_id bigint(20) unsigned DEFAULT NULL,
            coordinator_genre varchar(255) DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            updated_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_domain_status (domain,status),
            KEY idx_form_slug (form_slug),
            KEY idx_status (status),
            KEY idx_originator_id (originator_id),
            KEY idx_chronicle_slug (chronicle_slug),
            KEY idx_character_id (character_id),
            KEY idx_coordinator_genre (coordinator_genre)
        ) {$charset};\n\n";

        // ── oat_entry_coordinators ──────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_entry_coordinators (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            coordinator_slug varchar(64) NOT NULL,
            source varchar(20) NOT NULL DEFAULT '',
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_entry_slug (entry_id,coordinator_slug),
            KEY idx_coordinator_slug (coordinator_slug)
        ) {$charset};\n\n";

        // ── oat_character_content ───────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_character_content (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            character_id bigint(20) unsigned NOT NULL,
            entry_id bigint(20) unsigned DEFAULT NULL,
            content_type varchar(100) NOT NULL DEFAULT '',
            content_name varchar(255) NOT NULL DEFAULT '',
            coordinator_genre varchar(100) DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_character (character_id),
            KEY idx_entry (entry_id)
        ) {$charset};\n\n";

        // ── oat_entry_meta ──────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_entry_meta (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            meta_key varchar(255) NOT NULL,
            meta_value longtext DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_entry_id (entry_id),
            KEY idx_entry_key (entry_id,meta_key)
        ) {$charset};\n\n";

        // ── oat_timeline ────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_timeline (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned DEFAULT NULL,
            action_type varchar(50) NOT NULL,
            step varchar(255) DEFAULT NULL,
            visibility_tier varchar(50) NOT NULL,
            note longtext DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_entry_id (entry_id),
            KEY idx_entry_tier (entry_id,visibility_tier)
        ) {$charset};\n\n";

        // ── oat_assignees ───────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_assignees (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            step varchar(255) NOT NULL,
            status varchar(50) NOT NULL DEFAULT 'pending',
            assigned_at bigint(20) unsigned NOT NULL,
            acted_at bigint(20) unsigned DEFAULT NULL,
            break_id bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_user_status (user_id,status),
            KEY idx_break_id (break_id),
            KEY idx_entry_id (entry_id),
            KEY idx_entry_step (entry_id,step)
        ) {$charset};\n\n";

        // ── oat_watchers ────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_watchers (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            added_by bigint(20) unsigned NOT NULL,
            added_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_entry_id (entry_id),
            KEY idx_user_id (user_id)
        ) {$charset};\n\n";

        // ── oat_notifications ───────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_notifications (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            channel varchar(50) NOT NULL,
            event_type varchar(50) NOT NULL,
            status varchar(50) NOT NULL DEFAULT 'pending',
            created_at bigint(20) unsigned NOT NULL,
            sent_at bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_entry_id (entry_id),
            KEY idx_user_id (user_id)
        ) {$charset};\n\n";

        // ── oat_regulation_rules ────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_regulation_rules (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            genre varchar(255) NOT NULL,
            category varchar(255) NOT NULL,
            subcategory text DEFAULT NULL,
            condition_name text DEFAULT NULL,
            pc_level varchar(50) DEFAULT NULL,
            npc_level varchar(50) DEFAULT NULL,
            controlling_coordinator varchar(255) NOT NULL,
            section_ref varchar(50) DEFAULT NULL,
            elevation tinyint(1) NOT NULL DEFAULT 0,
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_genre (genre),
            KEY idx_active (active),
            KEY idx_section_ref (section_ref)
        ) {$charset};\n\n";

        // ── oat_timers ──────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_timers (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            step varchar(255) NOT NULL,
            status varchar(50) NOT NULL DEFAULT 'active',
            auto_action varchar(50) NOT NULL,
            bump_required tinyint unsigned NOT NULL DEFAULT 0,
            bump_count tinyint unsigned NOT NULL DEFAULT 0,
            started_at bigint(20) unsigned NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            paused_at bigint(20) unsigned DEFAULT NULL,
            fired_at bigint(20) unsigned DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_status_expires (status,expires_at),
            KEY idx_entry_id (entry_id)
        ) {$charset};\n\n";

        // ── oat_coordinator_breaks ──────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_coordinator_breaks (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            office varchar(100) NOT NULL,
            mode varchar(20) NOT NULL,
            starts_at bigint(20) unsigned NOT NULL,
            ends_at bigint(20) unsigned DEFAULT NULL,
            ended_at bigint(20) unsigned DEFAULT NULL,
            delegate_user_id bigint(20) unsigned DEFAULT NULL,
            message text DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_office_mode (office,mode),
            KEY idx_user_id (user_id)
        ) {$charset};\n\n";

        // ── oat_entry_relationships ─────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_entry_relationships (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_entry_id bigint(20) unsigned NOT NULL,
            target_entry_id bigint(20) unsigned NOT NULL,
            relationship_type varchar(255) NOT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_source (source_entry_id),
            KEY idx_target (target_entry_id)
        ) {$charset};\n\n";

        // ── oat_entry_rules ─────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_entry_rules (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entry_id bigint(20) unsigned NOT NULL,
            rule_id bigint(20) unsigned NOT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_entry_id (entry_id),
            KEY idx_rule_id (rule_id)
        ) {$charset};\n\n";

        // ── oat_form_fields ──────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_form_fields (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            domain_slug varchar(64) NOT NULL,
            form_slug varchar(100) DEFAULT NULL,
            context varchar(32) NOT NULL DEFAULT 'submit',
            field_key varchar(128) NOT NULL,
            field_type varchar(32) NOT NULL DEFAULT 'text',
            label varchar(255) NOT NULL DEFAULT '',
            required tinyint(1) NOT NULL DEFAULT 0,
            sort_order int NOT NULL DEFAULT 0,
            options_json text DEFAULT NULL,
            placeholder varchar(255) NOT NULL DEFAULT '',
            help_text text DEFAULT NULL,
            default_value varchar(255) NOT NULL DEFAULT '',
            validation_json text DEFAULT NULL,
            condition_json text DEFAULT NULL,
            attributes_json text DEFAULT NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            public_registry tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY domain_context_key (domain_slug,context,field_key),
            KEY domain_context_order (domain_slug,context,sort_order),
            KEY idx_form_context_order (form_slug,context,sort_order)
        ) {$charset};\n\n";

        // ── oat_forms ──────────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_forms (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slug varchar(100) NOT NULL,
            label varchar(255) NOT NULL,
            description text DEFAULT NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            sort_order int NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL,
            updated_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_slug (slug),
            KEY idx_sort_order (sort_order)
        ) {$charset};\n\n";

        // ── oat_domain_forms ───────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_domain_forms (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            domain_id bigint(20) unsigned NOT NULL,
            form_id bigint(20) unsigned NOT NULL,
            sort_order int NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_domain_form (domain_id,form_id),
            KEY idx_form_id (form_id)
        ) {$charset};\n\n";

        // ── oat_domains ───────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_domains (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slug varchar(100) NOT NULL,
            label varchar(255) NOT NULL,
            archivist_mode varchar(20) NOT NULL DEFAULT 'manual',
            active tinyint(1) NOT NULL DEFAULT 1,
            sort_order int NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL,
            updated_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_slug (slug),
            KEY idx_sort_order (sort_order)
        ) {$charset};\n\n";

        // ── oat_workflow_steps ─────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_workflow_steps (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            domain_slug varchar(100) NOT NULL,
            step_id varchar(100) NOT NULL,
            label varchar(255) NOT NULL,
            sort_order int unsigned NOT NULL DEFAULT 0,
            assignee_role varchar(255) DEFAULT NULL,
            visibility_tier varchar(20) NOT NULL DEFAULT 'staff',
            on_approve varchar(100) DEFAULT NULL,
            on_deny varchar(100) DEFAULT NULL,
            on_request_changes varchar(100) DEFAULT NULL,
            timer_json text DEFAULT NULL,
            condition_json text DEFAULT NULL,
            multi_approve tinyint(1) NOT NULL DEFAULT 0,
            active tinyint(1) NOT NULL DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_domain_step (domain_slug,step_id),
            KEY idx_domain_order (domain_slug,sort_order)
        ) {$charset};\n\n";

        // ── oat_registry_access ───────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_registry_access (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            character_id bigint(20) unsigned NOT NULL,
            grant_type varchar(50) NOT NULL,
            grant_value varchar(255) NOT NULL,
            granted_by bigint(20) unsigned DEFAULT NULL,
            starts_at bigint(20) unsigned DEFAULT NULL,
            expires_at bigint(20) unsigned DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_character_id (character_id),
            KEY idx_grant_type_value (grant_type,grant_value),
            KEY idx_expires_at (expires_at)
        ) {$charset};\n\n";

        $sql .= self::characters_sql( $prefix, $charset );
        $sql .= self::character_merges_sql( $prefix, $charset );

        // ── Rules Engine ────────────────────────────────────────────
        $sql .= "CREATE TABLE {$prefix}oat_rules (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            rule_type varchar(50) NOT NULL DEFAULT 'submission_check',
            label varchar(255) NOT NULL,
            domain varchar(100) NOT NULL DEFAULT '',
            form_slug varchar(100) NOT NULL DEFAULT '',
            check_source varchar(50) NOT NULL DEFAULT 'entry',
            check_field varchar(100) NOT NULL,
            operator varchar(20) NOT NULL DEFAULT 'equals',
            check_value text NOT NULL,
            action varchar(20) NOT NULL DEFAULT 'block',
            message text NOT NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            priority int NOT NULL DEFAULT 10,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_rule_type (rule_type),
            KEY idx_domain (domain),
            KEY idx_active (active)
        ) {$charset};\n\n";

        return $sql;
    }

    /**
     * The tables the character merge needs: the characters table (which gained merged_into_id, merged_at and merged_by) and
     * the merge ledger. Run on their own at start-up so a deploy cannot leave a request querying a column that is not there yet.
     *
     * @return string
     */
    public static function get_merge_tables() {
        global $wpdb;
        return self::characters_sql( $wpdb->prefix, $wpdb->get_charset_collate() ) . self::character_merges_sql( $wpdb->prefix, $wpdb->get_charset_collate() );
    }

    /**
     * oat_characters. A character merged into another keeps its row and id and its uuid, with merged_into_id set to the
     * character it became part of (its alias row); lookups follow it and every list leaves it out.
     */
    private static function characters_sql( $prefix, $charset ) {
        return "CREATE TABLE {$prefix}oat_characters (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid char(36) NOT NULL,
            external_uuid char(36) DEFAULT NULL,
            character_name varchar(255) DEFAULT NULL,
            wp_user_id bigint(20) unsigned DEFAULT NULL,
            player_email varchar(255) NOT NULL,
            player_name varchar(255) NOT NULL,
            chronicle_slug varchar(100) DEFAULT NULL,
            pc_npc varchar(3) NOT NULL DEFAULT 'pc',
            creature_type varchar(100) DEFAULT NULL,
            creature_sub_type varchar(100) DEFAULT NULL,
            creature_variant varchar(100) NOT NULL DEFAULT '',
            status varchar(50) NOT NULL DEFAULT 'active',
            creature_genre varchar(50) NOT NULL DEFAULT '',
            npc_coordinator varchar(100) DEFAULT NULL,
            npc_type varchar(50) DEFAULT NULL,
            fame_json longtext DEFAULT NULL,
            connections_json longtext DEFAULT NULL,
            merged_into_id bigint(20) unsigned DEFAULT NULL,
            merged_at bigint(20) unsigned DEFAULT NULL,
            merged_by bigint(20) unsigned DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL,
            updated_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_uuid (uuid),
            UNIQUE KEY idx_external_uuid (external_uuid),
            KEY idx_wp_user_id (wp_user_id),
            KEY idx_creature_genre (creature_genre),
            KEY idx_merged_into_id (merged_into_id)
        ) {$charset};\n\n";
    }

    /**
     * oat_character_merges: one row per merge, holding every row the merge moved or changed (moved_json) so it can be undone.
     */
    private static function character_merges_sql( $prefix, $charset ) {
        return "CREATE TABLE {$prefix}oat_character_merges (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            survivor_id bigint(20) unsigned NOT NULL,
            alias_id bigint(20) unsigned NOT NULL,
            alias_uuid char(36) NOT NULL,
            reason text DEFAULT NULL,
            choices_json longtext DEFAULT NULL,
            moved_json longtext DEFAULT NULL,
            merged_by bigint(20) unsigned NOT NULL,
            merged_at bigint(20) unsigned NOT NULL,
            undone_by bigint(20) unsigned DEFAULT NULL,
            undone_at bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_survivor_id (survivor_id),
            KEY idx_alias_id (alias_id)
        ) {$charset};\n\n";
    }
}
