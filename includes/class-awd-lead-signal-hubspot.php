<?php
/**
 * HubSpot lookup for older WooCommerce orders.
 *
 * Orders placed before Lead Signal ran on a site have no click data of their
 * own. When the site keeps its contacts in HubSpot, this asks HubSpot for the
 * buyer's source (by billing email) and uses it in place of WooCommerce's guess.
 *
 * Needs a HubSpot private app token with the crm.objects.contacts.read scope,
 * saved on the Lead Signal page or set as AWD_LEAD_SIGNAL_HUBSPOT_TOKEN in wp-config.php.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

class AWD_Lead_Signal_HubSpot {

	const OPTION_TOKEN = 'awd_lead_signal_hubspot_token';
	const OPTION_ERROR = 'awd_lead_signal_hubspot_error';
	const ACTION       = 'awd_lead_signal_hubspot';
	const API          = 'https://api.hubapi.com';

	/** HubSpot source values and the Lead Signal channel they become. OFFLINE and unknown values are left out on purpose. */
	const CHANNELS = array(
		'PAID_SEARCH'     => 'google_ads',
		'ORGANIC_SEARCH'  => 'organic_search',
		'PAID_SOCIAL'     => 'paid_social',
		'SOCIAL_MEDIA'    => 'organic_social',
		'EMAIL_MARKETING' => 'email',
		'REFERRALS'       => 'referral',
		'AI_REFERRALS'    => 'ai',
		'OTHER_CAMPAIGNS' => 'other_campaign',
		'DIRECT_TRAFFIC'  => 'direct',
	);

	const PROPERTIES = array(
		'hs_analytics_source', 'hs_analytics_source_data_1', 'hs_analytics_source_data_2',
		'hs_latest_source', 'hs_latest_source_data_1', 'hs_latest_source_data_2', 'hs_latest_source_timestamp',
		'hs_analytics_first_url',
	);

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	public static function token() {
		if ( defined( 'AWD_LEAD_SIGNAL_HUBSPOT_TOKEN' ) && is_string( AWD_LEAD_SIGNAL_HUBSPOT_TOKEN ) && '' !== AWD_LEAD_SIGNAL_HUBSPOT_TOKEN ) {
			return AWD_LEAD_SIGNAL_HUBSPOT_TOKEN;
		}
		return (string) get_option( self::OPTION_TOKEN, '' );
	}

	public static function enabled() {
		return '' !== self::token();
	}

	/**
	 * Channel and source from a HubSpot contact's properties. Pure function, easy to test.
	 *
	 * The original source (the visit that first brought the buyer) comes first.
	 * The latest source, when HubSpot saw it at or before the order and it differs,
	 * is kept as the second attribution.
	 *
	 * @param array $p        Contact properties.
	 * @param int   $order_ts Order time (Unix).
	 * @return array|null array( 'c' => channel, 's' => source, and 'c2', 's2' for the second ), or null when HubSpot has no web source.
	 */
	public static function result( array $p, $order_ts ) {
		$first = self::pick( $p, 'hs_analytics_source' );
		$later = null;
		$when  = self::timestamp( $p['hs_latest_source_timestamp'] ?? '' );
		if ( $when && $when <= (int) $order_ts + 300 ) {
			$later = self::pick( $p, 'hs_latest_source' );
		}
		if ( ! $first ) {
			return $later;
		}
		if ( $later && $later['c'] !== $first['c'] ) {
			$first['c2'] = $later['c'];
			$first['s2'] = $later['s'];
			$first['m2'] = $later['m'];
		}
		return $first;
	}

	/** One HubSpot source (original or latest) as our channel and source name, or null. */
	private static function pick( array $p, $prefix ) {
		$value = strtoupper( (string) ( $p[ $prefix ] ?? '' ) );
		if ( ! isset( self::CHANNELS[ $value ] ) ) {
			return null;
		}
		$d1      = trim( (string) ( $p[ $prefix . '_data_1' ] ?? '' ) );
		$d2      = trim( (string) ( $p[ $prefix . '_data_2' ] ?? '' ) );
		$channel = self::CHANNELS[ $value ];
		if ( 'google_ads' === $channel && preg_match( '/bing|microsoft|msclkid/i', $d1 . ' ' . $d2 ) ) {
			$channel = 'microsoft_ads';
		}
		$source   = '';
		$campaign = '';
		if ( 'organic_search' === $channel ) {
			// HubSpot puts the search keyword in drill-down 1 ("Unknown keywords (SSL)") and the engine in drill-down 2.
			$source = AWD_Lead_Signal_Orders::search_engine( $d2 );
			if ( '' === $source ) {
				$source = AWD_Lead_Signal_Orders::search_engine( $d1 );
			}
		}
		if ( in_array( $channel, array( 'paid_social', 'organic_social', 'referral', 'ai', 'other_campaign' ), true ) ) {
			$source = $d1;
		}
		if ( 'email' === $channel ) {
			// HubSpot names the email campaign here, not the tool that sent it.
			$campaign = $d1;
			$source   = AWD_Lead_Signal_Orders::known_source( $d2 );
			if ( '' === $source ) {
				$source = AWD_Lead_Signal_Orders::known_source( $d1 );
			}
		}
		return array( 'c' => $channel, 's' => $source, 'm' => $campaign );
	}

	/** HubSpot dates come as ISO 8601 or as milliseconds. */
	private static function timestamp( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return (int) floor( (int) $value / 1000 );
		}
		$ts = strtotime( $value );
		return $ts ? $ts : 0;
	}

	/**
	 * Look up one buyer.
	 *
	 * @return array|null|WP_Error Contact properties, null when HubSpot has no such contact, WP_Error when the call failed.
	 */
	public static function contact( $email ) {
		$email = sanitize_email( (string) $email );
		if ( '' === $email ) {
			return null;
		}
		$response = wp_remote_post(
			self::API . '/crm/v3/objects/contacts/search',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . self::token(),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'filterGroups' => array( array( 'filters' => array( array( 'propertyName' => 'email', 'operator' => 'EQ', 'value' => $email ) ) ) ),
						'properties'   => self::PROPERTIES,
						'limit'        => 1,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			if ( in_array( $code, array( 401, 403 ), true ) ) {
				update_option( self::OPTION_ERROR, 'HubSpot refused the token (' . $code . '). Check that the private app has the crm.objects.contacts.read scope.', false );
			}
			return new WP_Error( 'awd_hubspot_' . $code, 'HubSpot answered ' . $code );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$row  = $body['results'][0]['properties'] ?? null;
		return is_array( $row ) ? $row : null;
	}

	/** Does the token work? Returns '' or an error message. */
	public static function test( $token ) {
		$response = wp_remote_get(
			self::API . '/crm/v3/objects/contacts?limit=1',
			array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'Could not reach HubSpot: ' . $response->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return '';
		}
		return in_array( $code, array( 401, 403 ), true )
			? 'HubSpot refused this token. Check that the private app has the crm.objects.contacts.read scope.'
			: 'HubSpot answered ' . $code . '. Try again in a minute.';
	}

	/** Save or remove the token from the Lead Signal page. */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( self::ACTION );
		$result = 'saved';
		if ( ! empty( $_POST['awd_hubspot_remove'] ) ) {
			delete_option( self::OPTION_TOKEN );
			$result = 'removed';
		} else {
			$token = isset( $_POST['awd_hubspot_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['awd_hubspot_token'] ) ) ) : '';
			if ( '' === $token ) {
				$result = 'empty';
			} else {
				$error = self::test( $token );
				if ( '' === $error ) {
					update_option( self::OPTION_TOKEN, $token, false );
					delete_option( self::OPTION_ERROR );
					// Check older orders again now that HubSpot can answer.
					if ( function_exists( 'as_enqueue_async_action' ) ) {
						as_enqueue_async_action( AWD_Lead_Signal_Orders::MEDIUM_HOOK, array(), 'awd-lead-signal' );
					}
				} else {
					set_transient( 'awd_lead_signal_hubspot_notice', $error, 120 );
					$result = 'failed';
				}
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => AWD_Lead_Signal_Admin::SLUG, 'awd_hubspot' => $result ), admin_url( 'admin.php' ) ) . '#awd-hubspot' );
		exit;
	}

	/** The HubSpot box on the Lead Signal page. */
	public static function render() {
		$state  = isset( $_GET['awd_hubspot'] ) ? sanitize_key( wp_unslash( $_GET['awd_hubspot'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$token  = self::token();
		$fixed  = defined( 'AWD_LEAD_SIGNAL_HUBSPOT_TOKEN' ) && '' !== (string) AWD_LEAD_SIGNAL_HUBSPOT_TOKEN;
		$error  = (string) get_option( self::OPTION_ERROR, '' );
		$notice = (string) get_transient( 'awd_lead_signal_hubspot_notice' );
		?>
		<h2 id="awd-hubspot">HubSpot source for older orders</h2>
		<p>Orders placed before Lead Signal ran on this site have no click data of their own. With a HubSpot token, Lead Signal asks HubSpot for each of those buyers' source (by billing email) and uses it in the Channel column, the Medium filter and the report. Orders that Lead Signal tracked itself keep their own source.</p>
		<?php if ( 'saved' === $state ) : ?>
			<div class="notice notice-success inline"><p>Token saved. Older orders are being checked in HubSpot in the background.</p></div>
		<?php elseif ( 'removed' === $state ) : ?>
			<div class="notice notice-info inline"><p>Token removed. Results already saved on orders are kept.</p></div>
		<?php elseif ( 'failed' === $state && '' !== $notice ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $notice ); ?> The token was not saved.</p></div>
		<?php elseif ( 'empty' === $state ) : ?>
			<div class="notice notice-warning inline"><p>Paste a token first.</p></div>
		<?php endif; ?>
		<?php if ( '' !== $token && '' !== $error ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
		<?php endif; ?>
		<?php if ( $fixed ) : ?>
			<p><strong>Connected</strong> with AWD_LEAD_SIGNAL_HUBSPOT_TOKEN from wp-config.php.</p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:900px">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<p>
					<label for="awd_hubspot_token"><strong>Private app token</strong></label><br>
					<input type="password" id="awd_hubspot_token" name="awd_hubspot_token" class="regular-text" autocomplete="off" placeholder="<?php echo '' !== $token ? esc_attr( 'Saved, ends in ' . substr( $token, -4 ) ) : 'pat-na1-...'; ?>">
					<?php submit_button( '' !== $token ? 'Replace token' : 'Save token', 'secondary', 'submit', false ); ?>
					<?php if ( '' !== $token ) : ?>
						<label style="margin-left:12px"><input type="checkbox" name="awd_hubspot_remove" value="1"> Remove token</label>
					<?php endif; ?>
				</p>
				<p class="description">In HubSpot: Settings &gt; Integrations &gt; Private Apps &gt; Create a private app, give it the scope crm.objects.contacts.read, then copy its access token here. A Service Key (Development &gt; Keys &gt; Service Keys) with the same scope works too. Lead Signal only reads contacts.</p>
			</form>
		<?php endif; ?>
		<?php
	}
}
