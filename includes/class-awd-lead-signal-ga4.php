<?php
/**
 * Subscription renewals to GA4.
 *
 * GA4 only sees purchases made on the site. A WooCommerce Subscriptions
 * renewal is charged on a schedule, with no visit, so GA4 never counts it.
 * This sends each paid renewal to GA4 through the Measurement Protocol as a
 * subscription_renewal event with its value, currency and order number.
 *
 * It is not a "purchase" event on purpose: Lead Signal already gives renewals
 * to AWD Ads, which uploads them to Google Ads with their real value. A
 * separate event name keeps GA4 revenue reports apart and means nothing is
 * imported into Google Ads twice, as long as subscription_renewal is not
 * imported as a conversion.
 *
 * Off by default. Turn it on with a GA4 measurement ID and API secret on the
 * Lead Signal page, or with AWD_LEAD_SIGNAL_GA4_ID and AWD_LEAD_SIGNAL_GA4_SECRET.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

class AWD_Lead_Signal_GA4 {

	const OPTION      = 'awd_lead_signal_ga4';
	const OPTION_LAST = 'awd_lead_signal_ga4_last';
	const ACTION      = 'awd_lead_signal_ga4';
	const SEND_HOOK   = 'awd_lead_signal_ga4_send';
	const EVENT       = 'subscription_renewal';
	const META_CID    = '_awd_ga_cid';
	const META_SENT   = '_awd_ga4_sent';
	const META_TRIES  = '_awd_ga4_tries';
	const ENDPOINT    = 'https://www.google-analytics.com/mp/collect';
	const MAX_AGE     = 259200; // GA4 takes events up to 72 hours old.
	const MAX_TRIES   = 3;

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
		// The buyer's GA4 client ID, so later renewals join the same GA4 user.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'capture_client_id' ), 25 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture_client_id' ), 25 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'status_changed' ), 20, 4 );
		add_action( self::SEND_HOOK, array( __CLASS__, 'send' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function settings() {
		$s = wp_parse_args(
			(array) get_option( self::OPTION, array() ),
			array( 'id' => '', 'secret' => '', 'on' => false, 'since' => 0 )
		);
		if ( defined( 'AWD_LEAD_SIGNAL_GA4_ID' ) && defined( 'AWD_LEAD_SIGNAL_GA4_SECRET' ) && '' !== (string) AWD_LEAD_SIGNAL_GA4_ID && '' !== (string) AWD_LEAD_SIGNAL_GA4_SECRET ) {
			$s['id']     = (string) AWD_LEAD_SIGNAL_GA4_ID;
			$s['secret'] = (string) AWD_LEAD_SIGNAL_GA4_SECRET;
			$s['on']     = true;
			$s['fixed']  = true;
		}
		return $s;
	}

	public static function enabled() {
		$s = self::settings();
		return ! empty( $s['on'] ) && self::valid_id( $s['id'] ) && '' !== (string) $s['secret'];
	}

	/** A GA4 measurement ID such as G-AB12CD34EF. */
	public static function valid_id( $id ) {
		return (bool) preg_match( '/^G-[A-Z0-9]{4,20}$/', (string) $id );
	}

	/* ------------------------------------------------------------------ *
	 * GA4 client ID
	 * ------------------------------------------------------------------ */

	/**
	 * The client ID inside a _ga cookie ("GA1.1.123456789.1700000000" gives
	 * "123456789.1700000000"). Pure function, easy to test.
	 *
	 * @param string $cookie Cookie value.
	 * @return string Client ID, or '' when the cookie is not a GA cookie.
	 */
	public static function client_id_from_cookie( $cookie ) {
		if ( preg_match( '/^GA\d+\.\d+\.(\d{1,20}\.\d{1,20})$/', trim( (string) $cookie ), $m ) ) {
			return $m[1];
		}
		return '';
	}

	/** Save the buyer's GA4 client ID on the order at checkout. */
	public static function capture_client_id( $order ) {
		if ( ! $order instanceof WC_Order || empty( $_COOKIE['_ga'] ) || $order->meta_exists( self::META_CID ) ) {
			return;
		}
		$cid = self::client_id_from_cookie( wp_unslash( $_COOKIE['_ga'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $cid ) {
			$order->update_meta_data( self::META_CID, $cid );
			$order->save_meta_data();
		}
	}

	/**
	 * Client ID for a renewal: the one saved on the first order of the
	 * subscription. Orders from before this version have none, so a steady ID
	 * is made from the first order, which keeps every renewal of one
	 * subscription on the same GA4 user. Pure function, easy to test.
	 *
	 * @param string $saved    Client ID saved on the first order, or ''.
	 * @param int    $parent   First order ID.
	 * @param int    $created  First order creation time (Unix).
	 * @return string
	 */
	public static function pick_client_id( $saved, $parent, $created ) {
		if ( preg_match( '/^\d{1,20}\.\d{1,20}$/', (string) $saved ) ) {
			return (string) $saved;
		}
		return sprintf( '%u.%d', crc32( 'awd-order-' . (int) $parent ), (int) $created );
	}

	/* ------------------------------------------------------------------ *
	 * Sending
	 * ------------------------------------------------------------------ */

	/** A renewal became paid: send it in the background. */
	public static function status_changed( $order_id, $from, $to, $order = null ) {
		if ( ! self::enabled() || ! in_array( $to, wc_get_is_paid_statuses(), true ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( self::META_SENT ) || ! AWD_Lead_Signal_Orders::renewal_parent( $order ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::SEND_HOOK, array( (int) $order->get_id() ), 'awd-lead-signal' ) ) {
				as_enqueue_async_action( self::SEND_HOOK, array( (int) $order->get_id() ), 'awd-lead-signal' );
			}
			return;
		}
		self::send( $order->get_id() );
	}

	/**
	 * Whether a renewal should be sent now, and why not. Pure function, easy to test.
	 *
	 * @param array $o Facts: sent (bool), paid_status (bool), paid_ts (int), since (int), now (int), value (float).
	 * @return string '' to send, or the reason to skip.
	 */
	public static function skip_reason( array $o ) {
		if ( ! empty( $o['sent'] ) ) {
			return 'already sent';
		}
		if ( empty( $o['paid_status'] ) ) {
			return 'not paid';
		}
		if ( empty( $o['paid_ts'] ) ) {
			return 'no payment date';
		}
		if ( (int) $o['paid_ts'] < (int) $o['since'] ) {
			return 'paid before GA4 sending was turned on';
		}
		if ( (int) $o['now'] - (int) $o['paid_ts'] > self::MAX_AGE ) {
			return 'paid more than 72 hours ago';
		}
		if ( (float) $o['value'] <= 0 ) {
			return 'no value left after refunds';
		}
		return '';
	}

	/**
	 * The Measurement Protocol body for one renewal. Pure function, easy to test.
	 *
	 * @param array $r Renewal: client_id, order_id, number, parent, subscription, value, currency, paid_ts, medium, source, items.
	 * @return array
	 */
	public static function payload( array $r ) {
		$items = array();
		foreach ( (array) ( $r['items'] ?? array() ) as $item ) {
			$items[] = array(
				'item_id'   => (string) $item['id'],
				'item_name' => (string) $item['name'],
				'price'     => round( (float) $item['price'], 2 ),
				'quantity'  => (int) $item['quantity'],
			);
		}
		$params = array(
			'currency'          => (string) $r['currency'],
			'value'             => round( (float) $r['value'], 2 ),
			'transaction_id'    => 'renewal-' . (string) $r['number'],
			'subscription_id'   => (string) ( $r['subscription'] ?? '' ),
			'first_order'       => (string) ( $r['parent'] ?? '' ),
			'lead_signal_medium' => (string) ( $r['medium'] ?? '' ),
			'lead_signal_source' => (string) ( $r['source'] ?? '' ),
			'engagement_time_msec' => 1,
		);
		$params = array_filter(
			$params,
			function ( $v ) {
				return '' !== $v;
			}
		);
		if ( $items ) {
			$params['items'] = array_slice( $items, 0, 200 );
		}
		return array(
			'client_id'        => (string) $r['client_id'],
			'timestamp_micros' => (int) $r['paid_ts'] * 1000000,
			'non_personalized_ads' => true,
			'events'           => array(
				array(
					'name'   => self::EVENT,
					'params' => $params,
				),
			),
		);
	}

	/** Send one paid renewal to GA4, once. Runs in the background. */
	public static function send( $order_id ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! self::enabled() ) {
			return;
		}
		$parent = AWD_Lead_Signal_Orders::renewal_parent( $order );
		if ( ! $parent ) {
			return;
		}
		$s      = self::settings();
		$paid   = $order->get_date_paid();
		$value  = (float) $order->get_total() - (float) $order->get_total_refunded();
		$reason = self::skip_reason(
			array(
				'sent'        => '' !== (string) $order->get_meta( self::META_SENT ),
				'paid_status' => in_array( $order->get_status(), wc_get_is_paid_statuses(), true ),
				'paid_ts'     => $paid ? $paid->getTimestamp() : 0,
				'since'       => (int) $s['since'],
				'now'         => time(),
				'value'       => $value,
			)
		);
		if ( '' !== $reason ) {
			return;
		}

		$d     = AWD_Lead_Signal_Orders::describe( $order );
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$qty     = max( 1, (int) $item->get_quantity() );
			$items[] = array(
				'id'       => $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(),
				'name'     => $item->get_name(),
				'price'    => (float) $item->get_total() / $qty,
				'quantity' => $qty,
			);
		}
		$subs = function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ? array_keys( (array) wcs_get_subscriptions_for_renewal_order( $order ) ) : array();
		$body = self::payload(
			array(
				'client_id'    => self::pick_client_id( (string) $parent->get_meta( self::META_CID ), $parent->get_id(), $parent->get_date_created() ? $parent->get_date_created()->getTimestamp() : 0 ),
				'number'       => $order->get_order_number(),
				'parent'       => $parent->get_order_number(),
				'subscription' => $subs ? (string) reset( $subs ) : '',
				'value'        => $value,
				'currency'     => $order->get_currency(),
				'paid_ts'      => $paid->getTimestamp(),
				'medium'       => $d['medium'],
				'source'       => AWD_Lead_Signal_Orders::source_label( $d ),
				'items'        => $items,
			)
		);

		$response = wp_remote_post(
			add_query_arg(
				array(
					'measurement_id' => rawurlencode( $s['id'] ),
					'api_secret'     => rawurlencode( $s['secret'] ),
				),
				self::ENDPOINT
			),
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			$order->update_meta_data( self::META_SENT, (string) time() );
			$order->delete_meta_data( self::META_TRIES );
			$order->save_meta_data();
			update_option( self::OPTION_LAST, array( 'ok' => true, 'order' => $order->get_order_number(), 'time' => time() ), false );
			return;
		}

		$tries = (int) $order->get_meta( self::META_TRIES ) + 1;
		$order->update_meta_data( self::META_TRIES, (string) $tries );
		$order->save_meta_data();
		$error = is_wp_error( $response ) ? $response->get_error_message() : 'GA4 answered ' . $code;
		update_option( self::OPTION_LAST, array( 'ok' => false, 'order' => $order->get_order_number(), 'time' => time(), 'error' => $error ), false );
		if ( $tries < self::MAX_TRIES && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, self::SEND_HOOK, array( (int) $order->get_id() ), 'awd-lead-signal' );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Lead Signal page
	 * ------------------------------------------------------------------ */

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( self::ACTION );
		$old    = (array) get_option( self::OPTION, array() );
		$id     = isset( $_POST['awd_ga4_id'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['awd_ga4_id'] ) ) ) ) : '';
		$secret = isset( $_POST['awd_ga4_secret'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['awd_ga4_secret'] ) ) ) : '';
		$on     = ! empty( $_POST['awd_ga4_on'] );
		$secret = '' !== $secret ? $secret : (string) ( $old['secret'] ?? '' );
		$result = 'saved';
		if ( '' !== $id && ! self::valid_id( $id ) ) {
			$result = 'bad_id';
		} elseif ( $on && ( '' === $id || '' === $secret ) ) {
			$result = 'missing';
		} else {
			$was_on = ! empty( $old['on'] );
			update_option(
				self::OPTION,
				array(
					'id'     => $id,
					'secret' => $secret,
					'on'     => $on,
					// Only renewals paid after this moment are sent, never older ones.
					'since'  => $on ? ( $was_on && ! empty( $old['since'] ) ? (int) $old['since'] : time() ) : 0,
				),
				false
			);
		}
		wp_safe_redirect( add_query_arg( array( 'page' => AWD_Lead_Signal_Admin::SLUG, 'awd_ga4' => $result ), admin_url( 'admin.php' ) ) . '#awd-ga4' );
		exit;
	}

	public static function render() {
		$s     = self::settings();
		$state = isset( $_GET['awd_ga4'] ) ? sanitize_key( wp_unslash( $_GET['awd_ga4'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$last  = (array) get_option( self::OPTION_LAST, array() );
		$subs  = class_exists( 'WC_Subscriptions' ) || function_exists( 'wcs_order_contains_renewal' );
		?>
		<h2 id="awd-ga4">Subscription renewals in GA4</h2>
		<p>GA4 only sees purchases made on the site, so automatic subscription renewals never reach it. When this is on, each paid renewal is sent to GA4 as a <code><?php echo esc_html( self::EVENT ); ?></code> event with its value, currency and order number, plus the Lead Signal medium and source of the first order. Only renewals paid after you turn it on are sent, each once.</p>
		<p><strong>Do not import <code><?php echo esc_html( self::EVENT ); ?></code> into Google Ads.</strong> Renewals already reach Google Ads through AWD Ads, with their real value; importing this event too would count them twice. It is not a <code>purchase</code> event, so GA4's purchase revenue is unchanged.</p>
		<?php if ( ! $subs ) : ?>
			<div class="notice notice-info inline"><p>WooCommerce Subscriptions is not active, so there are no renewals to send.</p></div>
		<?php endif; ?>
		<?php if ( 'saved' === $state ) : ?>
			<div class="notice notice-success inline"><p>GA4 settings saved.</p></div>
		<?php elseif ( 'bad_id' === $state ) : ?>
			<div class="notice notice-error inline"><p>The measurement ID should look like G-AB12CD34EF. Nothing was saved.</p></div>
		<?php elseif ( 'missing' === $state ) : ?>
			<div class="notice notice-error inline"><p>Add the measurement ID and the API secret before turning it on. Nothing was saved.</p></div>
		<?php endif; ?>
		<?php if ( ! empty( $last['time'] ) ) : ?>
			<p>
				<?php
				echo esc_html(
					( ! empty( $last['ok'] ) ? 'Last renewal sent: #' : 'Last renewal not sent: #' ) . $last['order'] . ', ' . wp_date( 'M j, Y g:i a', (int) $last['time'] )
					. ( empty( $last['ok'] ) && ! empty( $last['error'] ) ? ' (' . $last['error'] . '; it is tried again up to 3 times)' : '' )
				);
				?>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $s['fixed'] ) ) : ?>
			<p><strong>On</strong>, with AWD_LEAD_SIGNAL_GA4_ID and AWD_LEAD_SIGNAL_GA4_SECRET from wp-config.php (<?php echo esc_html( $s['id'] ); ?>).</p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:900px">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="awd_ga4_id">Measurement ID</label></th>
						<td><input type="text" id="awd_ga4_id" name="awd_ga4_id" class="regular-text" value="<?php echo esc_attr( $s['id'] ); ?>" placeholder="G-AB12CD34EF"></td>
					</tr>
					<tr>
						<th scope="row"><label for="awd_ga4_secret">API secret</label></th>
						<td>
							<input type="password" id="awd_ga4_secret" name="awd_ga4_secret" class="regular-text" autocomplete="off" placeholder="<?php echo '' !== $s['secret'] ? esc_attr( 'Saved, ends in ' . substr( $s['secret'], -4 ) ) : ''; ?>">
							<p class="description">In GA4: Admin &gt; Data streams &gt; your web stream &gt; Measurement Protocol API secrets &gt; Create.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Send renewals</th>
						<td><label><input type="checkbox" name="awd_ga4_on" value="1" <?php checked( ! empty( $s['on'] ) ); ?>> Send each paid renewal to GA4</label></td>
					</tr>
				</table>
				<?php submit_button( 'Save GA4 settings', 'secondary' ); ?>
			</form>
		<?php endif; ?>
		<?php
	}
}
