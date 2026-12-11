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
		add_filter( 'plugin_action_links_' . plugin_basename( AWD_LEAD_SIGNAL_FILE ), array( __CLASS__, 'action_link' ) );
	}

	public static function menu() {
		add_submenu_page( AWD_DIGITAL_MENU, 'Lead Signal', 'Lead Signal', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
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
		$yes       = '<span style="color:#008a20">Yes</span>';
		$no        = '<span style="color:#b32d2e">No</span>';
		?>
		<div class="wrap">
			<h1>AWD Lead Signal <span style="font-size:13px;font-weight:400;color:#646970">v<?php echo esc_html( AWD_LEAD_SIGNAL_VERSION ); ?></span></h1>
			<p>Sends a <code>lead_valid</code> event to Google Tag Manager only for Gravity Forms entries that are not spam, so Google Ads and GA4 count real leads only.</p>

			<?php if ( ! $gf_active ) : ?>
				<div class="notice notice-error inline"><p>Gravity Forms is not active, so no events are sent.</p></div>
			<?php endif; ?>

			<h2>Settings</h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr><td style="width:260px">Forms that fire lead_valid</td><td><?php echo $limited ? 'Only the forms set in AWD_LEAD_SIGNAL_FORMS' : 'All forms'; ?></td></tr>
					<tr><td>Junk filter</td><td><?php echo $junk_on ? $yes . ' (links in name fields, invalid North American phone numbers, blocked email domains)' : $no; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr><td>Blocked email domains</td><td><?php echo $blocked ? esc_html( implode( ', ', $blocked ) ) : 'None'; ?></td></tr>
					<tr><td>Click ID capture</td><td><?php echo $yes; // phpcs:ignore WordPress.Security.EscapeOutput ?> (GCLID, GBRAID, WBRAID saved on each entry)</td></tr>
					<tr><td>AWD Ads can read closed sales</td><td><?php echo $ads_key ? $yes : $no . ' (set AWD_LEAD_SIGNAL_ADS_KEY)'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
					<tr><td>Automatic updates</td><td><?php echo $updates ? $yes : $no; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
				</tbody>
			</table>
			<p class="description">Change these in wp-config.php. See the plugin header or the README on GitHub.</p>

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
					<tr><td style="width:260px">Sales saved in the last 90 days</td><td><?php echo (int) $sales; ?></td></tr>
					<tr><td>Endpoint for AWD Ads</td><td><code><?php echo esc_html( rest_url( AWD_Lead_Signal_Sales::REST_NS . '/sales' ) ); ?></code></td></tr>
					<tr><td>Access</td><td><?php echo $ads_key ? 'Header <code>X-AWD-Key</code> with the key from wp-config.php' : 'Off until <code>AWD_LEAD_SIGNAL_ADS_KEY</code> (32 or more random characters) is set in wp-config.php'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td></tr>
				</tbody>
			</table>
			<p class="description">If the client tracks deals in a CRM such as Pipedrive, AWD Ads can take won deals from the CRM instead. For that, the deal needs the lead's GCLID, or its email for a hashed match.</p>

			<h2>Google Tag Manager setup</h2>
			<ol>
				<li>Trigger: Custom Event, event name <code>lead_valid</code>. To count only some forms, add a condition on <code>lead.form_id</code>.</li>
				<li>Data Layer Variables: <code>lead.form_id</code>, <code>lead.form_title</code>, <code>lead.entry_id</code>, <code>lead.sha256_email_address</code>, <code>lead.sha256_phone_number</code>.</li>
				<li>Google Ads conversion tag: Transaction ID = <code>{{DLV - lead.entry_id}}</code>, user-provided data = the two SHA-256 variables.</li>
			</ol>
			<p>Questions or changes: <a href="mailto:info@awddigital.ca">info@awddigital.ca</a></p>
		</div>
		<?php
	}
}
