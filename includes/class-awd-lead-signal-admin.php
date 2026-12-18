<?php
/**
 * Lead Signal page under AWD Digital in the admin menu.
 *
 * Read-only status: which Gravity Forms fire lead_valid, junk filter settings,
 * entries the junk filter caught recently, closed sales for AWD Ads, and the GTM setup.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

class AWD_Lead_Signal_Admin {

	const SLUG = 'awd-lead-signal';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_gads' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AWD_LEAD_SIGNAL_FILE ), array( __CLASS__, 'action_link' ) );
	}

	public static function menu() {
		add_submenu_page( AWD_DIGITAL_MENU, 'Lead Signal', 'Lead Signal', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function maybe_save_gads() {
		if ( isset( $_POST['awd_gads_nonce'] ) && class_exists( 'AWD_Lead_Signal_GAds' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			AWD_Lead_Signal_GAds::save_settings();
		}
	}

	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Status</a>' );
		return $links;
	}

	/** Entries the AWD Lead Signal junk filter marked as spam in the last 30 days, by form. */
	private static function junk_counts( $forms ) {
		$counts = array();
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFFormsModel' ) ) {
			return $counts;
		}
		global $wpdb;
		$table   = GFFormsModel::get_entry_notes_table_name();
		$entries = GFFormsModel::get_entry_table_name();
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.form_id, COUNT(DISTINCT n.entry_id) AS total FROM {$table} n
				 INNER JOIN {$entries} e ON e.id = n.entry_id
				 WHERE n.date_created >= %s AND n.value LIKE %s
				 GROUP BY e.form_id",
				$since,
				'%AWD Lead Signal%'
			)
		);
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->form_id ] = (int) $row->total;
		}
		return $counts;
	}

	/**
	 * Other active plugins that also track leads, calls or forms, so the same
	 * lead is not counted twice in Google Ads. Matched by plugin folder name.
	 */
	private static function other_tracking() {
		$known  = array(
			'callrail'   => array( 'CallRail', 'CallRail can send its own call and form conversions to Google Ads. Count each form either with lead_valid or with CallRail form tracking, not both, and pick one primary source for calls (CallRail or the Google forwarding number).' ),
			'pipedrive'  => array( 'Pipedrive', 'Sales can come from Pipedrive instead of the box on each entry. Set AWD_LEAD_SIGNAL_SALES_SOURCE to crm on this site so AWD Ads uses only one of them.' ),
			'conversion-bridge' => array( 'Conversion Bridge', 'Conversion Bridge saves the Google Ads click on each order, and Lead Signal reads it, so those orders count as Paid search: Google. If Conversion Bridge also sends purchases to Google Ads, leave paid order uploads to AWD Ads off or make one of the two conversions secondary, so a sale is not counted twice.' ),
			'hubspot'    => array( 'HubSpot', 'HubSpot can report form submissions on its own. Count Gravity Forms leads only through lead_valid.' ),
			'site-kit'   => array( 'Site Kit by Google', 'Site Kit can add its own GA4 or Ads tags. Make sure the conversion tag fires once, from Google Tag Manager.' ),
			'gravityforms-google-analytics' => array( 'Gravity Forms Google Analytics add-on', 'This add-on can send its own form conversion. Use either it or lead_valid for each form, not both.' ),
			'duracelltomi-google-tag-manager' => array( 'GTM4WP', 'Sends WooCommerce purchase events to Google Tag Manager. Lead Signal adds no purchase events, so they are not doubled. Before AWD Ads uploads paid orders (paid order uploads), make the tag\'s Google Ads purchase conversion secondary or use the same conversion action and transaction ID.' ),
			'woocommerce-google-adwords-conversion-tracking-tag' => array( 'Pixel Manager for WooCommerce', 'Sends purchases to Google Ads, Meta and others. Before AWD Ads uploads paid orders (paid order uploads), make its Google Ads purchase conversion secondary, so a sale is not counted twice.' ),
			'google-listings-and-ads' => array( 'Google for WooCommerce', 'Can add its own Google Ads purchase conversion. Before AWD Ads uploads paid orders (paid order uploads), make that conversion secondary.' ),
			'woocommerce-google-analytics-integration' => array( 'Google Analytics for WooCommerce', 'Sends purchases to GA4. If GA4 purchases are imported into Google Ads, leave paid order uploads to AWD Ads off or make the import secondary.' ),
			'facebook-for-woocommerce' => array( 'Facebook for WooCommerce', 'Sends purchases to Meta. It does not affect Google Ads or the order channels.' ),
			'pixelyoursite' => array( 'PixelYourSite', 'Can send purchases to Google Ads, GA4 and Meta. Before AWD Ads uploads paid orders (paid order uploads), make its Google Ads purchase conversion secondary.' ),
		);
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array();
		foreach ( $known as $needle => $info ) {
			foreach ( $active as $plugin ) {
				if ( false !== stripos( (string) $plugin, $needle ) ) {
					$found[ $needle ] = $info;
					break;
				}
			}
		}
		return $found;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$gf_active = class_exists( 'GFAPI' );
		$forms     = $gf_active ? GFAPI::get_forms( true, false, 'id' ) : array();
		$junk_on   = ! ( defined( 'AWD_LEAD_SIGNAL_JUNK_FILTER' ) && ! AWD_LEAD_SIGNAL_JUNK_FILTER );
		$blocked   = defined( 'AWD_LEAD_SIGNAL_BLOCKED_DOMAINS' ) ? (array) AWD_LEAD_SIGNAL_BLOCKED_DOMAINS : array();
		$limited   = defined( 'AWD_LEAD_SIGNAL_FORMS' );
		$updates   = ! ( defined( 'AWD_LEAD_SIGNAL_DISABLE_UPDATES' ) && AWD_LEAD_SIGNAL_DISABLE_UPDATES );
		$junk      = $gf_active ? self::junk_counts( $forms ) : array();
		$ads_key   = AWD_Lead_Signal_Sales::key_configured();
		$sales     = $gf_active ? AWD_Lead_Signal_Sales::count_recent( 90 ) : 0;
		$source    = AWD_Lead_Signal_Sales::source();
		$others    = self::other_tracking();
		$shop      = class_exists( 'WooCommerce' );
		$yes       = '<span style="color:#008a20">Yes</span>';
		$no        = '<span style="color:#b32d2e">No</span>';
		?>
		<div class="wrap">
			<h1>AWD Lead Signal <span style="font-size:13px;font-weight:400;color:#646970">v<?php echo esc_html( AWD_LEAD_SIGNAL_VERSION ); ?></span></h1>
			<?php
			$tab = $shop && isset( $_GET['tab'] ) && 'channels' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'channels' : 'status'; // phpcs:ignore WordPress.Security.NonceVerification
			if ( $shop ) :
				$base = admin_url( 'admin.php?page=' . self::SLUG );
				?>
				<nav class="nav-tab-wrapper" style="margin-bottom:16px">
					<a href="<?php echo esc_url( $base ); ?>" class="nav-tab<?php echo 'status' === $tab ? ' nav-tab-active' : ''; ?>">Status</a>
					<a href="<?php echo esc_url( add_query_arg( 'tab', 'channels', $base ) ); ?>" class="nav-tab<?php echo 'channels' === $tab ? ' nav-tab-active' : ''; ?>">Sales by channel</a>
				</nav>
			<?php endif; ?>
			<?php if ( 'channels' === $tab ) : ?>
				<?php AWD_Lead_Signal_Report::render(); ?>
		</div>
				<?php
				return;
			endif;
			?>
			<p>Sends a <code>lead_valid</code> event to Google Tag Manager only for Gravity Forms entries that are not spam, so Google Ads and GA4 count real leads only.</p>

			<?php if ( ! $gf_active && ! $shop ) : ?>
				<div class="notice notice-error inline"><p>Gravity Forms is not active, so no events are sent.</p></div>
			<?php elseif ( ! $gf_active ) : ?>
				<div class="notice notice-info inline"><p>Gravity Forms is not active, so no lead events are sent. WooCommerce order channels work on their own.</p></div>
			<?php endif; ?>

			<h2>Settings</h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr><td style="width:260px">Forms that fire lead_valid</td><td><?php echo $limited ? 'Only the forms set in AWD_LEAD_SIGNAL_FORMS' : 'All forms'; ?></td></tr>
					<tr><td>Junk filter</td><td><?php echo $junk_on ? $yes . ' (links in name fields, invalid North American phone numbers, blocked email domains)' : $no; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr><td>Blocked email domains</td><td><?php echo $blocked ? esc_html( implode( ', ', $blocked ) ) : 'None'; ?></td></tr>
					<tr><td>Click ID capture</td><td><?php echo $yes; // phpcs:ignore WordPress.Security.EscapeOutput ?> (GCLID, GBRAID, WBRAID saved on each entry)</td></tr>
					<tr><td>AWD Ads can read closed sales</td><td><?php echo $ads_key ? $yes : $no . ' (create a key under AWD Ads connection below)'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr><td>WooCommerce order channels</td><td><?php echo $shop ? $yes : 'Off (WooCommerce is not active)'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<?php if ( $shop ) : ?>
						<tr><td>HubSpot source for older orders</td><td><?php echo AWD_Lead_Signal_HubSpot::enabled() ? $yes : 'Off (add a token below)'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
						<tr><td>Orders sent to GA4</td><td><?php echo AWD_Lead_Signal_GA4::enabled() ? $yes . ( 'purchases' === AWD_Lead_Signal_GA4::mode() ? ' (every paid order as a purchase)' : ' (only subscription renewals)' ) : 'Off (off by default; turn it on below)'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
						<tr><td>AWD Ads can upload paid orders</td><td><?php echo AWD_Lead_Signal_Orders::uploads_enabled() ? $yes : $no . ' (off by default; turn it on under AWD Ads connection below once no other purchase conversion is counted in Google Ads)'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<?php endif; ?>
					<tr><td>Automatic updates</td><td><?php echo $updates ? $yes : $no; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
				</tbody>
			</table>
			<p class="description">The AWD Ads key, paid order uploads, HubSpot and GA4 are set further down this page. The rest is set in wp-config.php: see the plugin header or the README on GitHub.</p>

			<?php if ( $gf_active ) : ?>
				<h2>Forms</h2>
				<table class="widefat striped" style="max-width:900px">
					<thead><tr><th style="width:70px">ID</th><th>Form</th><th>Fires lead_valid</th><th>Caught by junk filter (30 days)</th></tr></thead>
					<tbody>
					<?php foreach ( $forms as $form ) : ?>
						<tr>
							<td><?php echo (int) $form['id']; ?></td>
							<td><?php echo esc_html( $form['title'] ); ?></td>
							<td><?php echo AWD_Lead_Signal::tracks_form( $form['id'] ) ? $yes : $no; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
							<td><?php echo (int) ( $junk[ (int) $form['id'] ] ?? 0 ); ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if ( ! $forms ) : ?>
						<tr><td colspan="4">No active forms.</td></tr>
					<?php endif; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2>Closed sales for AWD Ads</h2>
			<p>Open a lead in Forms &gt; Entries and use the <strong>Closed sale (AWD Ads)</strong> box to mark it as a sale with its value and date. AWD Ads reads only those sales and reports them to Google Ads, so campaigns learn which clicks became customers. No Google Ads account details are stored on this site.</p>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr><td style="width:260px">Where sales come from</td><td><?php echo 'crm' === $source ? 'The CRM (AWD_LEAD_SIGNAL_SALES_SOURCE is crm). The box on entries is hidden and AWD Ads gets no sales from this site.' : 'The Closed sale box on each entry'; ?></td></tr>
					<tr><td>Sales saved in the last 90 days</td><td><?php echo (int) $sales; ?></td></tr>
					<tr><td>Endpoint for AWD Ads</td><td><code><?php echo esc_html( rest_url( AWD_Lead_Signal_Sales::REST_NS . '/sales' ) ); ?></code></td></tr>
					<tr><td>Access</td><td><?php echo $ads_key ? 'Header <code>X-AWD-Key</code> with the AWD Ads key' : 'Off until an AWD Ads key is created below'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
				</tbody>
			</table>
			<p class="description">If the client tracks deals in a CRM such as Pipedrive, AWD Ads can take won deals from the CRM instead. For that, the deal needs the lead's GCLID, or its email for a hashed match. Use one source per site, so no sale is uploaded twice.</p>

			<?php AWD_Lead_Signal_Settings::render( $shop ); ?>

			<?php
			if ( $shop ) {
				echo '<h2>WooCommerce orders by channel</h2><p>Orders and revenue by Medium and Source, for any date range and compared with an earlier period, are in the <a href="' . esc_url( add_query_arg( 'tab', 'channels', admin_url( 'admin.php?page=' . self::SLUG ) ) ) . '">Sales by channel</a> tab.</p>';
				AWD_Lead_Signal_HubSpot::render();
				AWD_Lead_Signal_GA4::render();
			}
			?>

			<h2>Other tracking on this site</h2>
			<p>Lead Signal sends one <code>lead_valid</code> event per real lead and nothing else. A lead is counted twice only when another tool also reports the same form or call to Google Ads or GA4.</p>
			<?php if ( $others ) : ?>
				<table class="widefat striped" style="max-width:900px">
					<tbody>
					<?php foreach ( $others as $info ) : ?>
						<tr><td style="width:260px"><?php echo esc_html( $info[0] ); ?></td><td><?php echo esc_html( $info[1] ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p>No other lead, call or form tracking plugin is active. Tracking added through Google Tag Manager or pasted scripts is not detected here.</p>
			<?php endif; ?>

			<?php if ( $gf_active && class_exists( 'AWD_Lead_Signal_GAds' ) ) : ?>
				<?php $g = AWD_Lead_Signal_GAds::settings(); ?>
				<h2 id="google-ads-lead-form">Google Ads lead form</h2>
				<p>Leads from a Google Ads lead form are saved as entries in the form below. Its notifications and add-on feeds (ActiveCampaign and others) run as for a website lead, and each entry is marked &ldquo;<?php echo esc_html( AWD_Lead_Signal_GAds::SOURCE ); ?>&rdquo;.</p>
				<?php settings_errors( 'awd_gads' ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '#google-ads-lead-form' ) ); ?>">
					<?php wp_nonce_field( 'awd_gads_save', 'awd_gads_nonce' ); ?>
					<table class="form-table" role="presentation" style="max-width:900px">
						<tr>
							<th scope="row"><label for="awd_gads_form_id">Save leads in</label></th>
							<td>
								<select name="awd_gads_form_id" id="awd_gads_form_id">
									<option value="0">Off (no form)</option>
									<?php foreach ( $forms as $form ) : ?>
										<option value="<?php echo (int) $form['id']; ?>" <?php selected( (int) $g['form_id'], (int) $form['id'] ); ?>><?php echo (int) $form['id'] . ': ' . esc_html( $form['title'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="awd_gads_test_to">Test recipient</label></th>
							<td>
								<input type="email" class="regular-text" name="awd_gads_test_to" id="awd_gads_test_to" value="<?php echo esc_attr( $g['test_to'] ); ?>">
								<p class="description">Test leads (&ldquo;Send test data&rdquo; in Google Ads) send every notification only to this address, with [TEST] in the subject, and never reach ActiveCampaign. Leave empty to send nothing for tests.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="awd_gads_campaigns">Campaign names</label></th>
							<td>
								<textarea class="large-text code" rows="3" name="awd_gads_campaigns" id="awd_gads_campaigns" placeholder="11774234815 = In-Person Spanish Classes (Local)"><?php echo esc_textarea( $g['campaigns'] ); ?></textarea>
								<p class="description">One per line: campaign ID = name. Google only sends the campaign ID. Use <code>{gads_campaign}</code> in notification subjects or messages to show the name.</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Webhook URL</th>
							<td><code><?php echo esc_html( AWD_Lead_Signal_GAds::url() ); ?></code></td>
						</tr>
						<tr>
							<th scope="row">Key</th>
							<td>
								<?php if ( $g['key'] ) : ?>
									<code><?php echo esc_html( $g['key'] ); ?></code>
									<label style="margin-left:12px"><input type="checkbox" name="awd_gads_new_key" value="1"> Create a new key</label>
								<?php else : ?>
									A key is created when you save.
								<?php endif; ?>
							</td>
						</tr>
					</table>
					<p>In Google Ads: open the lead form asset, then Lead delivery &gt; Webhook integration. Paste the webhook URL and the key, then use &ldquo;Send test data&rdquo;.</p>
					<?php submit_button( 'Save Google Ads lead form settings' ); ?>
				</form>
			<?php endif; ?>

			<h2>Google Tag Manager setup</h2>
			<ol>
				<li>Trigger: Custom Event, event name <code>lead_valid</code>. To count only some forms, add a condition on <code>lead.form_id</code>.</li>
				<li>Data Layer Variables: <code>lead.form_id</code>, <code>lead.form_title</code>, <code>lead.entry_id</code>, <code>lead.sha256_email_address</code>, <code>lead.sha256_phone_number</code>.</li>
				<li>Google Ads conversion tag: Transaction ID = <code>{{DLV - lead.entry_id}}</code>, user-provided data = the two SHA-256 variables.</li>
				<li>If GA4 gets a <code>form_submit</code> from this trigger, turn off "Form interactions" in GA4 Enhanced measurement, or GA4 counts each form twice.</li>
			</ol>
			<p>Questions or changes: <a href="mailto:info@awddigital.ca">info@awddigital.ca</a></p>
		</div>
		<?php
	}
}
