<?php

defined( 'ABSPATH' ) || exit;

class OAT_Page_Settings {

	/**
	 * Render the settings page with tabs.
	 */
	public static function render() {
		if ( ! OAT_Authorization::check( OAT_Constants::CAP_ARCHIVIST ) ) {
			wp_die( 'You do not have permission to view settings.' );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( $_GET['tab'] ) : 'general';

		$tabs = array(
			'general'  => 'General',
			'rules'    => 'Regulation Rules',
			'taxonomy' => 'Creature Taxonomy',
		);

		?>
		<div class="wrap">
			<h1>Archivist Settings</h1>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $label ) :
					$url    = admin_url( 'admin.php?page=oat-settings&tab=' . $slug );
					$active = ( $tab === $slug ) ? ' nav-tab-active' : '';
				?>
					<a href="<?php echo esc_url( $url ); ?>" class="nav-tab<?php echo $active; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<div style="margin-top:15px;">
				<?php
				switch ( $tab ) {
					case 'general':
						self::render_general();
						break;
					case 'rules':
						OAT_Page_Rules::render( true );
						break;
					case 'taxonomy':
						OAT_Page_Taxonomy::render( true );
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle settings save on admin_init.
	 */
	public static function maybe_save() {
		if ( ! isset( $_POST['oat_settings_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( $_POST['oat_settings_nonce'], 'oat_save_settings' ) ) {
			return;
		}
		if ( ! OAT_Authorization::check( OAT_Constants::CAP_ARCHIVIST ) ) {
			return;
		}

		$roles_raw = isset( $_POST['oat_character_create_roles'] ) ? sanitize_textarea_field( $_POST['oat_character_create_roles'] ) : '';
		$roles     = array_filter( array_map( 'trim', explode( "\n", $roles_raw ) ) );
		update_option( 'oat_character_create_roles', $roles );

		$notice_raw = isset( $_POST['oat_bbp_notice_to'] ) ? sanitize_text_field( wp_unslash( $_POST['oat_bbp_notice_to'] ) ) : '';
		$notice     = array();
		foreach ( preg_split( '/[\s,;]+/', $notice_raw ) as $address ) {
			if ( '' !== $address && is_email( $address ) ) {
				$notice[] = $address;
			}
		}
		update_option( OAT_Bbp_Notice::OPTION, implode( ', ', $notice ) );

		$elections_raw = isset( $_POST['oat_bbp_election_windows'] ) ? sanitize_textarea_field( wp_unslash( $_POST['oat_bbp_election_windows'] ) ) : '';
		update_option( OAT_Bbp_Clock::OPTION_ELECTIONS, OAT_Bbp_Clock::parse_elections( $elections_raw ) );

		wp_redirect( admin_url( 'admin.php?page=oat-settings&tab=general&saved=1' ) );
		exit;
	}

	/**
	 * Render the General settings tab.
	 */
	private static function render_general() {
		$saved = isset( $_GET['saved'] ) && '1' === $_GET['saved'];
		$roles = get_option( 'oat_character_create_roles', array() );
		if ( ! is_array( $roles ) ) {
			$roles = array();
		}
		$roles_text = implode( "\n", $roles );
		$notice_to  = (string) get_option( OAT_Bbp_Notice::OPTION, '' );
		$elections  = OAT_Bbp_Clock::elections_text();
		$now        = time();
		$stretches  = array();
		foreach ( OAT_Bbp_Clock::windows( $now, $now + YEAR_IN_SECONDS ) as $window ) {
			if ( null === $window[1] || $window[1] > $now ) {
				$stretches[] = wp_date( 'M j, Y', $window[0] ) . ( null === $window[1] ? ' until it is ended' : ' through ' . wp_date( 'M j, Y', $window[1] - 1 ) );
			}
		}

		if ( $saved ) {
			echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
		}
		?>
		<form method="post">
			<?php wp_nonce_field( 'oat_save_settings', 'oat_settings_nonce' ); ?>
			<table class="form-table">
				<tr>
					<th scope="row"><label for="oat_character_create_roles">Character Creation — Allowed Roles</label></th>
					<td>
						<textarea name="oat_character_create_roles" id="oat_character_create_roles" rows="8" class="large-text code"><?php echo esc_textarea( $roles_text ); ?></textarea>
						<p class="description">
							One ASC role pattern per line. Users matching any pattern can create characters.<br>
							Use <code>*</code> as a wildcard for any slug segment.<br>
							Examples: <code>coordinator/*/coordinator</code>, <code>chronicle/*/hst</code>, <code>exec/*/coordinator</code><br>
							Leave empty to allow all authenticated users (current default).
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="oat_bbp_notice_to">Auto-approval notice to Council</label></th>
					<td>
						<input type="text" name="oat_bbp_notice_to" id="oat_bbp_notice_to" class="large-text" value="<?php echo esc_attr( $notice_to ); ?>">
						<p class="description">
							When a request passes by Bump Bump Pass, an email saying which Coordinator had an auto-approval processed goes to these addresses.<br>
							Separate several with commas. Leave empty to announce nothing.
						</p>
						<?php if ( '' === trim( $notice_to ) ) : ?>
							<p class="description"><strong>No address is set, so auto-approvals are not announced.</strong></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="oat_bbp_election_windows">Bump Bump Pass: Genre Coordinator elections</label></th>
					<td>
						<textarea name="oat_bbp_election_windows" id="oat_bbp_election_windows" rows="4" class="large-text code"><?php echo esc_textarea( $elections ); ?></textarea>
						<p class="description">
							The 14-day clock stops from the start of Genre Coordinator Elections until one week after they conclude. One election per line: <code>2027-03-01 to 2027-03-20</code>. Give only the start date while the election is still running; no request passes by Bump Bump Pass until you add the end date.<br>
							The clock also stops from the 4th Thursday in November through January 3rd every year; that one needs no setting.
						</p>
						<?php if ( $stretches ) : ?>
							<p class="description"><strong>Clock stopped:</strong> <?php echo esc_html( implode( '; ', $stretches ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save Settings' ); ?>
		</form>
		<?php
	}
}
