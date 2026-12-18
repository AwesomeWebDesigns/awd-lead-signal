<?php
/**
 * Paid WooCommerce orders to GA4 through the Measurement Protocol.
 *
 * Two modes, chosen per site on the Lead Signal page:
 *
 *   renewals  (default) Only subscription renewals, as a subscription_renewal
 *             event, for GA4 reports. Not imported into Google Ads, for sites
 *             where AWD Ads uploads sales to Google Ads.
 *   purchases Every paid order (first purchases and renewals) as a GA4
 *             purchase event with its real value, tied to the buyer's GA4
 *             client and session, so Google Ads can import the GA4 purchase as
 *             its conversion. For sites that do not use AWD Ads, and whose own
 *             tags send no GA4 purchase, so nothing is counted twice.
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
	const PURCHASE    = 'purchase';
	const META_CID    = '_awd_ga_cid';
	const META_SID    = '_awd_ga_sid';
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
			array( 'id' => '', 'secret' => '', 'on' => false, 'since' => 0, 'mode' => 'renewals' )
		);
		$s['mode'] = 'purchases' === $s['mode'] ? 'purchases' : 'renewals';
		if ( defined( 'AWD_LEAD_SIGNAL_GA4_MODE' ) ) {
			$s['mode'] = 'purchases' === AWD_LEAD_SIGNAL_GA4_MODE ? 'purchases' : 'renewals';
		}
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

	/** 'purchases' (every paid order as purchase) or 'renewals' (renewals only, as subscription_renewal). */
	public static function mode() {
		return self::settings()['mode'];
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

	/**
	 * The session ID inside a GA4 session cookie (_ga_<stream>), in the old
	 * format "GS1.1.1700000000.5.1.1700000100.0.0.0" or the new one
	 * "GS2.1.s1700000000$o5$g1$t1700000100$j0$l0$h0". Pure function, easy to test.
	 *
	 * @param string $cookie Cookie value.
	 * @return string Session ID, or ''.
	 */
	public static function session_id_from_cookie( $cookie ) {
		$cookie = trim( (string) $cookie );
		if ( preg_match( '/^GS1\.\d+\.(\d{6,20})\./', $cookie, $m ) || preg_match( '/^GS2\.\d+\.s(\d{6,20})(\$|$)/', $cookie, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/** Name of the session cookie for a measurement ID (G-AB12CD34EF gives _ga_AB12CD34EF). */
	public static function session_cookie( $id ) {
		return self::valid_id( $id ) ? '_ga_' . substr( (string) $id, 2 ) : '';
	}

	/** Save the buyer's GA4 client ID, and session ID when the measurement ID is set, on the order at checkout. */
	public static function capture_client_id( $order ) {
		if ( ! $order instanceof WC_Order || empty( $_COOKIE['_ga'] ) || $order->meta_exists( self::META_CID ) ) {
			return;
		}
		$cid = self::client_id_from_cookie( wp_unslash( $_COOKIE['_ga'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === $cid ) {
			return;
		}
		$order->update_meta_data( self::META_CID, $cid );
		$name = self::session_cookie( self::settings()['id'] );
		if ( '' !== $name && ! empty( $_COOKIE[ $name ] ) ) {
			$sid = self::session_id_from_cookie( wp_unslash( $_COOKIE[ $name ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( '' !== $sid ) {
				$order->update_meta_data( self::META_SID, $sid );
			}
		}
		$order->save_meta_data();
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
		if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( self::META_SENT ) || ! self::wanted( $order ) ) {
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
	 * Whether this order is one this site sends: renewals in either mode;
	 * first purchases only in purchases mode, and never orders made by hand
	 * in wp-admin (no visit to attribute).
	 */
	public static function wanted( WC_Order $order ) {
		if ( 'shop_order' !== $order->get_type() ) {
			return false;
		}
		if ( AWD_Lead_Signal_Orders::renewal_parent( $order ) ) {
			return true;
		}
		return 'purchases' === self::mode() && 'admin' !== $order->get_created_via();
	}

	/**
	 * Whether an order should be sent now, and why not. Pure function, easy to test.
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
	 * @param array $r Order: event (purchase or subscription_renewal), client_id, session_id, number, parent, subscription, value, currency, paid_ts, medium, source, items.
	 * @return array
	 */
	public static function payload( array $r ) {
		$event = self::PURCHASE === ( $r['event'] ?? '' ) ? self::PURCHASE : self::EVENT;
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
			// A purchase keeps the order number, as WooCommerce's own GA4 tags do, so GA4 drops a duplicate.
			'transaction_id'    => self::PURCHASE === $event ? (string) $r['number'] : 'renewal-' . (string) $r['number'],
			'session_id'        => (string) ( $r['session_id'] ?? '' ),
			'renewal'           => ! empty( $r['parent'] ) && self::PURCHASE === $event ? 'yes' : '',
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
					'name'   => $event,
					'params' => $params,
				),
			),
		);
	}

	/** Send one paid order to GA4, once. Runs in the background. */
	public static function send( $order_id ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! self::enabled() || ! self::wanted( $order ) ) {
			return;
		}
		$parent = AWD_Lead_Signal_Orders::renewal_parent( $order );
		// A renewal joins its first order's GA4 user; a first purchase is its own first order.
		$first  = $parent ? $parent : $order;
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
		$subs = $parent && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ? array_keys( (array) wcs_get_subscriptions_for_renewal_order( $order ) ) : array();
		$body = self::payload(
			array(
				'event'        => 'purchases' === $s['mode'] ? self::PURCHASE : self::EVENT,
				'client_id'    => self::pick_client_id( (string) $first->get_meta( self::META_CID ), $first->get_id(), $first->get_date_created() ? $first->get_date_created()->getTimestamp() : 0 ),
				// The visit's session only for a first purchase; a renewal has no visit.
				'session_id'   => $parent ? '' : (string) $order->get_meta( self::META_SID ),
				'number'       => $order->get_order_number(),
				'parent'       => $parent ? $parent->get_order_number() : '',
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
		$mode   = isset( $_POST['awd_ga4_mode'] ) && 'purchases' === $_POST['awd_ga4_mode'] ? 'purchases' : 'renewals';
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
					'mode'   => $mode,
					// Only orders paid after this moment are sent, never older ones.
					'since'  => $on ? ( $was_on && ! empty( $old['since'] ) && $mode === ( $old['mode'] ?? 'renewals' ) ? (int) $old['since'] : time() ) : 0,
				),
				false
			);
		}
		wp_safe_redirect( add_query_arg( array( 'page' => AWD_Lead_Signal_Admin::SLUG, 'awd_ga4' => $result ), admin_url( 'admin.php' ) ) . '#awd-ga4' );
		exit;
	}

	/** Active plugins that can send their own GA4 purchase, by folder name. */
	public static function other_purchase_senders() {
		$known  = array(
			'woocommerce-google-analytics-integration' => 'Google Analytics for WooCommerce',
			'woocommerce-google-adwords-conversion-tracking-tag' => 'Pixel Manager for WooCommerce',
			'duracelltomi-google-tag-manager' => 'GTM4WP',
			'google-listings-and-ads' => 'Google for WooCommerce',
			'pixelyoursite' => 'PixelYourSite',
			'google-analytics-for-wordpress' => 'MonsterInsights',
			'google-site-kit' => 'Site Kit by Google',
			'conversion-bridge' => 'Conversion Bridge',
		);
		$active = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array();
		foreach ( $known as $needle => $name ) {
			foreach ( $active as $plugin ) {
				if ( 0 === stripos( (string) $plugin, $needle . '/' ) ) {
					$found[] = $name;
					break;
				}
			}
		}
		return $found;
	}

	public static function render() {
		$s      = self::settings();
		$state  = isset( $_GET['awd_ga4'] ) ? sanitize_key( wp_unslash( $_GET['awd_ga4'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$last   = (array) get_option( self::OPTION_LAST, array() );
		$subs   = class_exists( 'WC_Subscriptions' ) || function_exists( 'wcs_order_contains_renewal' );
		$others = self::other_purchase_senders();
		$buying = 'purchases' === $s['mode'];
		?>
		<h2 id="awd-ga4">Orders in GA4</h2>
		<p>Sends paid orders to GA4 from the site itself, through the Measurement Protocol, so ad blockers and closed tabs don't lose them. Only orders paid after you turn it on are sent, each once. Choose what to send:</p>
		<ul style="list-style:disc;margin-left:20px">
			<li><strong>Every paid order as a GA4 purchase</strong>: first purchases and subscription renewals, with their real value, tied to the buyer's GA4 visit. Import the GA4 <code>purchase</code> into Google Ads as the purchase conversion. Use this on sites where AWD Ads does not upload orders and no other tag sends a GA4 purchase.</li>
			<li><strong>Only subscription renewals</strong>, as a <code><?php echo esc_html( self::EVENT ); ?></code> event for GA4 reports. Renewals are charged automatically, so GA4 never sees them otherwise. Do not import this event into Google Ads when AWD Ads uploads the orders.</li>
		</ul>
		<?php if ( $buying && class_exists( 'AWD_Lead_Signal_Orders' ) && AWD_Lead_Signal_Orders::uploads_enabled() ) : ?>
			<div class="notice notice-error inline"><p>AWD Ads also uploads this site's paid orders to Google Ads. If the GA4 purchase is imported too, each sale counts twice: turn off one of the two.</p></div>
		<?php endif; ?>
		<?php if ( $others ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( 'Also active here: ' . implode( ', ', $others ) . '. If it sends its own GA4 purchase, turn that off before sending every paid order from Lead Signal. GA4 drops a second purchase with the same order number, but not one with a different number.' ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! $subs && ! $buying ) : ?>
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
					( ! empty( $last['ok'] ) ? 'Last order sent: #' : 'Last order not sent: #' ) . $last['order'] . ', ' . wp_date( 'M j, Y g:i a', (int) $last['time'] )
					. ( empty( $last['ok'] ) && ! empty( $last['error'] ) ? ' (' . $last['error'] . '; it is tried again up to 3 times)' : '' )
				);
				?>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $s['fixed'] ) ) : ?>
			<p><strong>On</strong>, with AWD_LEAD_SIGNAL_GA4_ID and AWD_LEAD_SIGNAL_GA4_SECRET from wp-config.php (<?php echo esc_html( $s['id'] ); ?>), sending <?php echo $buying ? 'every paid order as a purchase' : 'only renewals'; ?>. AWD_LEAD_SIGNAL_GA4_MODE set to purchases sends every paid order.</p>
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
						<th scope="row">What to send</th>
						<td>
							<label style="display:block;margin-bottom:6px"><input type="radio" name="awd_ga4_mode" value="purchases" <?php checked( $buying ); ?>> Every paid order as a GA4 purchase</label>
							<label style="display:block"><input type="radio" name="awd_ga4_mode" value="renewals" <?php checked( ! $buying ); ?>> Only subscription renewals, as <?php echo esc_html( self::EVENT ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row">Send to GA4</th>
						<td><label><input type="checkbox" name="awd_ga4_on" value="1" <?php checked( ! empty( $s['on'] ) ); ?>> On</label></td>
					</tr>
				</table>
				<?php submit_button( 'Save GA4 settings', 'secondary' ); ?>
			</form>
		<?php endif; ?>
		<?php
	}
}
