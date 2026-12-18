<?php
/**
 * AWD Ads connection settings, saved on the Lead Signal page.
 *
 * The AWD Ads key and the switch that lets AWD Ads upload paid WooCommerce
 * orders used to live only in wp-config.php. They can now be set on the
 * Lead Signal page, so no file needs editing on each site. A value set in
 * wp-config.php (AWD_LEAD_SIGNAL_ADS_KEY, AWD_LEAD_SIGNAL_ORDER_SALES) still
 * wins over the page, so sites set up that way keep working as they are.
 *
 * The key is shown once, right after it is created, with a copy button.
 * After that the page only shows its last four characters.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

final class AWD_Lead_Signal_Settings {

	const OPTION_KEY    = 'awd_lead_signal_ads_key';
	const OPTION_ORDERS = 'awd_lead_signal_order_sales';
	const ACTION        = 'awd_lead_signal_ads';
	const SHOW_ONCE     = 'awd_lead_signal_new_key_';
	const KEY_MIN       = 32;
	const KEY_LENGTH    = 40;

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/* ------------------------------------------------------------------ *
	 * AWD Ads key
	 * ------------------------------------------------------------------ */

	/** Whether wp-config.php sets the key (it then wins over the page). */
	public static function key_in_config() {
		return defined( 'AWD_LEAD_SIGNAL_ADS_KEY' ) && strlen( (string) AWD_LEAD_SIGNAL_ADS_KEY ) >= self::KEY_MIN;
	}

	/** The key AWD Ads sends in X-AWD-Key, or '' when there is none. */
	public static function ads_key() {
		if ( self::key_in_config() ) {
			return (string) AWD_LEAD_SIGNAL_ADS_KEY;
		}
		$key = (string) get_option( self::OPTION_KEY, '' );
		return strlen( $key ) >= self::KEY_MIN ? $key : '';
	}

	/** A new random key: letters and numbers only, so it copies cleanly. */
	public static function new_key() {
		return wp_generate_password( self::KEY_LENGTH, false, false );
	}

	/** Whether a key sent by AWD Ads matches. Constant-time. */
	public static function key_matches( $given ) {
		$key = self::ads_key();
		return '' !== $key && '' !== (string) $given && hash_equals( $key, (string) $given );
	}

	/* ------------------------------------------------------------------ *
	 * Paid order uploads
	 * ------------------------------------------------------------------ */

	public static function orders_in_config() {
		return defined( 'AWD_LEAD_SIGNAL_ORDER_SALES' );
	}

	/** Whether AWD Ads may upload this site's paid orders to Google Ads. Off by default. */
	public static function order_sales() {
		if ( self::orders_in_config() ) {
			return (bool) AWD_LEAD_SIGNAL_ORDER_SALES;
		}
		return (bool) get_option( self::OPTION_ORDERS, false );
	}

	/* ------------------------------------------------------------------ *
	 * Lead Signal page
	 * ------------------------------------------------------------------ */

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( self::ACTION );
		$result = 'saved';
		if ( ! self::key_in_config() ) {
			if ( ! empty( $_POST['awd_ads_key_generate'] ) ) {
				$key = self::new_key();
				update_option( self::OPTION_KEY, $key, false );
				// Shown once on the next page load for this user, then gone.
				set_transient( self::SHOW_ONCE . get_current_user_id(), $key, 10 * MINUTE_IN_SECONDS );
				$result = 'key';
			} elseif ( ! empty( $_POST['awd_ads_key_remove'] ) ) {
				delete_option( self::OPTION_KEY );
				$result = 'removed';
			}
		}
		if ( ! self::orders_in_config() && isset( $_POST['awd_ads_orders_form'] ) ) {
			update_option( self::OPTION_ORDERS, ! empty( $_POST['awd_ads_orders'] ) ? 1 : 0, false );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => AWD_Lead_Signal_Admin::SLUG, 'awd_ads' => $result ), admin_url( 'admin.php' ) ) . '#awd-ads-connection' );
		exit;
	}

	/** The key created a moment ago, once, for the user who created it. */
	private static function take_new_key() {
		$name = self::SHOW_ONCE . get_current_user_id();
		$key  = (string) get_transient( $name );
		if ( '' !== $key ) {
			delete_transient( $name );
		}
		return $key === (string) get_option( self::OPTION_KEY, '' ) ? $key : '';
	}

	public static function render( $shop ) {
		$state  = isset( $_GET['awd_ads'] ) ? sanitize_key( wp_unslash( $_GET['awd_ads'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$key    = self::ads_key();
		$fresh  = 'key' === $state ? self::take_new_key() : '';
		$config = self::key_in_config();
		?>
		<h2 id="awd-ads-connection">AWD Ads connection</h2>
		<p>AWD Ads reads closed sales<?php echo $shop ? ' and paid orders' : ''; ?> from this site with a key. Create it here, then paste it into the client's settings in AWD Ads.</p>
		<?php if ( 'removed' === $state ) : ?>
			<div class="notice notice-info inline"><p>Key removed. AWD Ads can no longer read this site until a new key is created.</p></div>
		<?php elseif ( 'saved' === $state ) : ?>
			<div class="notice notice-success inline"><p>Settings saved.</p></div>
		<?php endif; ?>
		<?php if ( '' !== $fresh ) : ?>
			<div class="notice notice-success inline">
				<p><strong>New key created.</strong> Copy it now and paste it into AWD Ads. For safety it is shown only this once; after that only its last four characters show here.</p>
				<p>
					<input type="text" id="awd_ads_new_key" class="regular-text code" value="<?php echo esc_attr( $fresh ); ?>" readonly onclick="this.select()" style="width:28em">
					<button type="button" class="button" id="awd_ads_copy" style="white-space:nowrap">Copy key</button>
				</p>
				<script>
				(function(){var b=document.getElementById('awd_ads_copy'),f=document.getElementById('awd_ads_new_key');if(!b||!f)return;b.addEventListener('click',function(){f.select();var done=function(){b.textContent='Copied';};if(navigator.clipboard){navigator.clipboard.writeText(f.value).then(done,function(){document.execCommand('copy');done();});}else{document.execCommand('copy');done();}});})();
				</script>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:900px">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">AWD Ads key</th>
					<td>
						<?php if ( $config ) : ?>
							Set in wp-config.php (AWD_LEAD_SIGNAL_ADS_KEY), ends in <code><?php echo esc_html( substr( $key, -4 ) ); ?></code>. Remove it there to manage the key on this page.
						<?php elseif ( '' !== $key ) : ?>
							Saved, ends in <code><?php echo esc_html( substr( $key, -4 ) ); ?></code>
							<p>
								<button type="submit" name="awd_ads_key_generate" value="1" class="button" style="white-space:nowrap" onclick="return confirm('Create a new key? AWD Ads stops reading this site until you paste the new key there.');">Create new key</button>
								<label style="margin-left:12px"><input type="checkbox" name="awd_ads_key_remove" value="1"> Remove key</label>
							</p>
						<?php else : ?>
							<button type="submit" name="awd_ads_key_generate" value="1" class="button button-primary" style="white-space:nowrap">Create key</button>
							<p class="description">A random key of <?php echo (int) self::KEY_LENGTH; ?> letters and numbers. Only administrators can create or see it.</p>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( $shop ) : ?>
					<tr>
						<th scope="row">Paid orders to Google Ads</th>
						<td>
							<?php if ( self::orders_in_config() ) : ?>
								<?php echo self::order_sales() ? 'On' : 'Off'; ?>, set in wp-config.php (AWD_LEAD_SIGNAL_ORDER_SALES). Remove it there to change it on this page.
							<?php else : ?>
								<input type="hidden" name="awd_ads_orders_form" value="1">
								<label><input type="checkbox" name="awd_ads_orders" value="1" <?php checked( self::order_sales() ); ?>> Let AWD Ads upload paid orders to Google Ads</label>
								<p class="description">Off by default. Turn it on only after any other Google Ads purchase conversion on this site (a tag, GTM4WP, Pixel Manager, a GA4 import) is set to secondary, so a sale is not counted twice.</p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endif; ?>
			</table>
			<?php if ( ( $shop && ! self::orders_in_config() ) || ( '' !== $key && ! $config ) ) : ?>
				<?php submit_button( 'Save AWD Ads settings', 'secondary' ); ?>
			<?php endif; ?>
		</form>
		<?php
	}
}
