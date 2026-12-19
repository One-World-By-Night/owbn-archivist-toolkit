<?php
/**
 * Plugin Name: OWbN Archivist Toolkit
 * Plugin URI: https://github.com/One-World-By-Night/owbn-archivist-toolkit
 * Description: Workflow engine for organizational requests and approvals.
 * Version:     1.19.0
 * Author:      OWbN Web Team
 * License:     GPL-2.0-or-later
 * Text Domain: owbn-archivist-toolkit
 * Requires PHP: 7.4
 */

defined( 'ABSPATH' ) || exit;

define( 'OAT_VERSION', '1.19.0' );
define( 'OAT_PLUGIN_FILE', __FILE__ );
define( 'OAT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'OAT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'OAT_DB_VERSION', '1.11.0' );
// The character-merge schema (merged_into_id and the merge ledger); added at start-up, ahead of the full upgrade.
define( 'OAT_MERGE_SCHEMA', '1' );

// Autoloader.
require_once OAT_PLUGIN_DIR . 'includes/class-oat-loader.php';

// Activation / deactivation.
register_activation_hook( __FILE__, array( 'OAT_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'OAT_Uninstall', 'deactivate' ) );

// The merge schema goes in on the first request after an update, wp-admin or not.
add_action( 'plugins_loaded', array( 'OAT_Install', 'ensure_merge_schema' ), 20 );

// Admin hooks.
add_action( 'admin_menu', array( 'OAT_Admin', 'register_menus' ) );
add_action( 'admin_menu', array( 'OAT_Admin', 'reorder_submenu' ), 999 );
add_action( 'admin_enqueue_scripts', array( 'OAT_Admin', 'enqueue_assets' ) );
add_action( 'admin_init', array( 'OAT_Install', 'check_version' ) );
add_action( 'admin_init', array( 'OAT_Page_Rules', 'maybe_export_csv' ) );
add_action( 'admin_init', array( 'OAT_Page_Reports', 'maybe_export_csv' ) );
add_action( 'admin_init', array( 'OAT_Page_Coordinator_Review', 'maybe_handle' ) );
add_action( 'admin_init', array( 'OAT_Page_Taxonomy', 'maybe_handle_actions' ) );
add_action( 'admin_init', array( 'OAT_Page_Settings', 'maybe_save' ) );
add_action( 'admin_init', array( 'OAT_Page_Away', 'maybe_handle' ) );
add_action( 'admin_init', array( 'OAT_Page_Character_Merge', 'maybe_handle' ) );
OAT_Page_Taxonomy::init_ajax();

// AJAX handlers.
OAT_Ajax::init();

// REST API (cross-site endpoints).
add_action( 'rest_api_init', array( 'OAT_REST', 'register_routes' ) );
add_action( 'rest_api_init', array( 'OAT_REST_Registry', 'register_routes' ) );
add_action( 'rest_api_init', array( 'OAT_REST_Forms', 'register_routes' ) );
add_action( 'rest_api_init', array( 'OAT_REST_Intake', 'register_routes' ) );

// Register with centralized ASC module in owbn-client.
add_action( 'init', function() {
    if ( function_exists( 'owc_asc_register_client' ) ) {
        owc_asc_register_client( 'oat', 'OWbN Archivist Toolkit' );
    }
} );

// Archivist sub-coordinators, and Membership sub-coordinators and staff, hold their office's coordinator role.
add_filter( 'owc_asc_cache_roles', function( $roles, $user_id ) {
    if ( ! is_array( $roles ) ) {
        return $roles;
    }
    $lower  = array_map( 'strtolower', $roles );
    $derive = array(
        'exec/archivist/coordinator'  => array( 'exec/archivist/sub-coordinator' ),
        'exec/membership/coordinator' => array( 'exec/membership/sub-coordinator', 'exec/membership/staff' ),
    );
    foreach ( $derive as $coordinator => $from ) {
        if ( array_intersect( $from, $lower ) && ! in_array( $coordinator, $lower, true ) ) {
            $roles[] = $coordinator;
            $lower[] = $coordinator;
        }
    }
    return $roles;
}, 10, 2 );

// Domain registration.
add_filter( 'oat_register_domains', function( $domains ) {
    $domains[] = new OAT_Domain_Character_Lifecycle();
    $domains[] = new OAT_Domain_Custom_Content();
    $domains[] = new OAT_Domain_Chronicle_Actions();
    $domains[] = new OAT_Domain_Binding_Agreements();
    $domains[] = new OAT_Domain_Disciplinary_Actions();
    $domains[] = new OAT_Domain_Governance_Records();
    $domains[] = new OAT_Domain_Player_Actions();
    return $domains;
} );

// Daily sync of every www account to an account here, matched by email.
OAT_Account_Sync::init();

// The page behind the link emailed to the address on a character's sheet, to connect the character to an account.
OAT_Character_Claim::init();

// Record snapshot on approval (D-062).
OAT_Record_Snapshot::init();

// Registry visibility — auto-grant hooks.
OAT_Registry_Hooks::init();

// Chronicle Report → targeted Coordinator email on approval.
OAT_Chronicle_Report_Notify::init();

// Notify-level regulation rule → "for your information" email to the office the rule names, at final approval.
OAT_Coordinator_Notice::init();

// Global workflow notifications (all domains except chronicle reports):
// approve/deny → originator, request-changes → the level it went back to.
OAT_Workflow_Notify::init();

// A new player's Registration, once the chronicle's staff accept it, earns the player role there.
OAT_Player_Grant::init();

// One sender for every OAT email (with the daily digest), and watcher emails.
OAT_Notify_Mail::init();
OAT_Watcher_Notify::init();
OAT_Bbp_Notice::init();
OAT_Coordinator_Break::init();
OAT_Bbp_Report::init();

// Timer processing — WP-Cron hourly (D-051).
add_action( 'oat_process_timers', array( 'OAT_Timer_Engine', 'process_expired_timers' ) );
if ( ! wp_next_scheduled( 'oat_process_timers' ) ) {
    wp_schedule_event( time(), 'hourly', 'oat_process_timers' );
}

// Belt-and-suspenders: also process on OAT admin page load (D-051).
add_action( 'admin_init', function() {
    if ( isset( $_GET['page'] ) && strpos( $_GET['page'], 'oat-' ) === 0 ) {
        OAT_Timer_Engine::process_expired_timers();
    }
} );
