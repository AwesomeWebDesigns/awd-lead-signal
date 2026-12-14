<?php
/**
 * Plugin Name:       AWD Lead Signal
 * Plugin URI:        https://awddigital.ca/
 * Update URI:        https://github.com/AwesomeWebDesigns/awd-lead-signal
 * Description:       Sends a "lead_valid" dataLayer event to Google Tag Manager only for Gravity Forms entries that are not spam, with hashed email/phone for Google Ads Enhanced Conversions. Captures GCLID/GBRAID/WBRAID on entries for offline conversion imports, lets the client mark a lead as a closed sale with its value and date for AWD Ads, and flags common junk submissions as spam. On WooCommerce stores, records the channel of each order (Google Ads, organic search, social, email, referral, direct...) with a monthly report by channel.
 * Version:           1.4.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            AWD Digital
 * Author URI:        https://awddigital.ca/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       awd-lead-signal
 *
 * GTM setup:
 *   Trigger: Custom Event, event name "lead_valid".
 *   Data Layer Variables: lead.form_id, lead.form_title, lead.entry_id,
 *   lead.sha256_email_address, lead.sha256_phone_number.
 *   Google Ads conversion: Transaction ID = {{DLV - lead.entry_id}},
 *   user-provided data = the two sha256 variables.
 *
 * Per-site options (optional, in wp-config.php):
 *   define( 'AWD_LEAD_SIGNAL_FORMS', array( 1, 2 ) );          // only these form IDs (default: all forms)
 *   define( 'AWD_LEAD_SIGNAL_BLOCKED_DOMAINS', array( 'example.com' ) ); // extra email domains to mark as spam
 *   define( 'AWD_LEAD_SIGNAL_JUNK_FILTER', false );            // turn off the junk filter
 *   define( 'AWD_LEAD_SIGNAL_DISABLE_UPDATES', true );         // turn off update checks
 *   define( 'AWD_LEAD_SIGNAL_ADS_KEY', '<32+ random characters>' ); // lets AWD Ads read closed sales
 *   define( 'AWD_LEAD_SIGNAL_SALES_SOURCE', 'crm' );           // sales come from the CRM (e.g. Pipedrive), not from entries
 *   define( 'AWD_LEAD_SIGNAL_ORDER_SALES', true );             // WooCommerce: let AWD Ads upload paid orders to Google Ads
 *
 * Closed sales for AWD Ads: see includes/class-awd-lead-signal-sales.php.
 * WooCommerce order channels: see includes/class-awd-lead-signal-orders.php.
 */

defined( 'ABSPATH' ) || exit;

define( 'AWD_LEAD_SIGNAL_VERSION', '1.4.0' );
define( 'AWD_LEAD_SIGNAL_FILE', __FILE__ );
define( 'AWD_LEAD_SIGNAL_DIR', plugin_dir_path( __FILE__ ) );

// Updates from GitHub releases (public repository, no token needed).
require_once AWD_LEAD_SIGNAL_DIR . 'includes/class-awd-lead-signal-updater.php';
AWD_Lead_Signal_Updater::init();

// Closed sales for AWD Ads (box on the entry page and REST endpoint).
require_once AWD_LEAD_SIGNAL_DIR . 'includes/class-awd-lead-signal-sales.php';

// Channel of each WooCommerce order (only runs when WooCommerce is active).
require_once AWD_LEAD_SIGNAL_DIR . 'includes/class-awd-lead-signal-orders.php';

// Lead Signal page under the shared AWD Digital admin menu.
if ( is_admin() ) {
	require_once AWD_LEAD_SIGNAL_DIR . 'includes/awd-digital-menu.php';
	require_once AWD_LEAD_SIGNAL_DIR . 'includes/class-awd-lead-signal-admin.php';
	AWD_Lead_Signal_Admin::init();
}

final class AWD_Lead_Signal {

	const TOKEN_ARG    = 'awd_lead';
	const TOKEN_TTL    = 900; // 15 minutes.
	const CLICK_COOKIE = 'awd_click_ids';
	const CLICK_DAYS   = 90;

	/** Payload waiting to be printed on a redirect target page. */
	private static $pending_payload = null;

	public static function init() {
		add_filter( 'gform_confirmation', array( __CLASS__, 'confirmation' ), 50, 4 );
		add_action( 'template_redirect', array( __CLASS__, 'claim_token' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'print_pending' ), 1 );
		add_action( 'gform_entry_created', array( __CLASS__, 'save_click_ids' ), 10, 2 );
		add_filter( 'gform_entry_meta', array( __CLASS__, 'register_entry_meta' ), 10, 2 );
		add_filter( 'gform_save_field_value', array( __CLASS__, 'fill_click_field' ), 10, 4 );
		add_filter( 'gform_replace_merge_tags', array( __CLASS__, 'replace_click_merge_tags' ), 10, 3 );
		add_filter( 'gform_custom_merge_tags', array( __CLASS__, 'add_click_merge_tags' ), 10, 4 );
		add_filter( 'gform_entry_is_spam', array( __CLASS__, 'junk_filter' ), 20, 3 );
	}

	/* ------------------------------------------------------------------ *
	 * Valid-lead event
	 * ------------------------------------------------------------------ */

	private static function form_enabled( $form ) {
		return self::tracks_form( (int) rgar( $form, 'id' ) );
	}

	/** Whether a form ID fires lead_valid (all forms unless AWD_LEAD_SIGNAL_FORMS limits them). */
	public static function tracks_form( $form_id ) {
		if ( ! defined( 'AWD_LEAD_SIGNAL_FORMS' ) ) {
			return true;
		}
		return in_array( (int) $form_id, array_map( 'intval', (array) AWD_LEAD_SIGNAL_FORMS ), true );
	}

	private static function is_valid_lead( $entry, $form ) {
		// Honeypot "abort" and similar paths show the confirmation without saving an entry.
		if ( empty( $entry['id'] ) ) {
			return false;
		}
		if ( 'spam' === rgar( $entry, 'status' ) ) {
			return false;
		}
		if ( method_exists( 'GFCommon', 'is_spam_entry' ) && GFCommon::is_spam_entry( $entry, $form ) ) {
			return false;
		}
		return true;
	}

	public static function confirmation( $confirmation, $form, $entry, $is_ajax ) {
		if ( ! self::form_enabled( $form ) || ! self::is_valid_lead( $entry, $form ) ) {
			return $confirmation;
		}

		$payload = self::build_payload( $form, $entry );

		// Redirect confirmation: hand the payload to the target page through a one-time token.
		if ( is_array( $confirmation ) && ! empty( $confirmation['redirect'] ) ) {
			$token = wp_generate_password( 20, false, false );
			set_transient( 'awd_lead_' . $token, $payload, self::TOKEN_TTL );
			$confirmation['redirect'] = add_query_arg( self::TOKEN_ARG, $token, $confirmation['redirect'] );
			return $confirmation;
		}

		// Text or page-content confirmation (AJAX or not): append the push.
		if ( is_string( $confirmation ) ) {
			$confirmation .= self::script( $payload );
		}

		return $confirmation;
	}

	public static function claim_token() {
		if ( empty( $_GET[ self::TOKEN_ARG ] ) ) {
			return;
		}
		$token = sanitize_key( wp_unslash( $_GET[ self::TOKEN_ARG ] ) );
		$key   = 'awd_lead_' . $token;
		$data  = get_transient( $key );
		if ( $data ) {
			delete_transient( $key ); // One use only: refreshes, shares and bots get nothing.
			self::$pending_payload = $data;
		}
		if ( ! headers_sent() ) {
			nocache_headers(); // Keep page caches from storing the tokenised URL.
		}
	}

	public static function print_pending() {
		if ( self::$pending_payload ) {
			echo self::script( self::$pending_payload ); // phpcs:ignore WordPress.Security.EscapeOutput
			// Remove the token from the address bar so it is not copied or bookmarked.
			echo "<script>try{var u=new URL(location.href);u.searchParams.delete('" . esc_js( self::TOKEN_ARG ) . "');history.replaceState(null,'',u.toString());}catch(e){}</script>\n";
		}
	}

	private static function build_payload( $form, $entry ) {
		$lead = array(
			'form_id'    => (int) rgar( $form, 'id' ),
			'form_title' => (string) rgar( $form, 'title' ),
			'entry_id'   => (string) rgar( $entry, 'id' ),
		);
		$lead = array_merge( $lead, self::hashed_identifiers( $form, $entry ) );

		return array(
			'event' => 'lead_valid',
			'lead'  => $lead,
		);
	}

	/**
	 * SHA-256 of the first email and phone fields, normalized the way Google asks.
	 * Used by the lead_valid event and by the closed sales sent to AWD Ads.
	 *
	 * @return array sha256_email_address and sha256_phone_number, when present.
	 */
	public static function hashed_identifiers( $form, $entry ) {
		$email = '';
		$phone = '';
		foreach ( (array) rgar( $form, 'fields' ) as $field ) {
			$type = is_object( $field ) ? $field->get_input_type() : '';
			if ( 'email' === $type && '' === $email ) {
				$email = (string) rgar( $entry, (string) $field->id );
			}
			if ( 'phone' === $type && '' === $phone ) {
				$phone = (string) rgar( $entry, (string) $field->id );
			}
		}

		return self::hash_contact( $email, $phone );
	}

	/**
	 * SHA-256 of an email and a phone number, normalized the way Google asks.
	 * Also used for WooCommerce billing details.
	 *
	 * @return array sha256_email_address and sha256_phone_number, when present.
	 */
	public static function hash_contact( $email, $phone ) {
		$out   = array();
		$email = self::normalize_email( (string) $email );
		if ( '' !== $email ) {
			$out['sha256_email_address'] = hash( 'sha256', $email );
		}
		$phone = self::normalize_phone( (string) $phone );
		if ( '' !== $phone ) {
			$out['sha256_phone_number'] = hash( 'sha256', $phone );
		}
		return $out;
	}

	private static function script( $payload ) {
		return "\n<script>window.dataLayer=window.dataLayer||[];window.dataLayer.push(" . wp_json_encode( $payload ) . ");</script>\n";
	}

	/** Google's rules: trim, lowercase; for gmail/googlemail remove dots in the local part. */
	private static function normalize_email( $email ) {
		$email = strtolower( trim( $email ) );
		if ( ! is_email( $email ) ) {
			return '';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		if ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ) {
			$local = str_replace( '.', '', $local );
		}
		return $local . '@' . $domain;
	}

	/** E.164. 10-digit numbers are treated as North American (+1). */
	private static function normalize_phone( $phone ) {
		$plus   = 0 === strpos( trim( $phone ), '+' );
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( ! $plus && 10 === strlen( $digits ) ) {
			$digits = '1' . $digits;
		}
		if ( strlen( $digits ) < 8 || strlen( $digits ) > 15 ) {
			return '';
		}
		return '+' . $digits;
	}

	/* ------------------------------------------------------------------ *
	 * Click ID capture (for offline conversion imports)
	 * ------------------------------------------------------------------ */

	public static function print_click_capture() {
		?>
<script>
(function(){try{
	var p=new URLSearchParams(location.search),keys=['gclid','gbraid','wbraid'],o={},hit=false;
	keys.forEach(function(k){var v=p.get(k);if(v){o[k]=v.slice(0,200);hit=true;}});
	if(!hit)return;
	o.ts=Math.floor(Date.now()/1000);
	document.cookie='<?php echo esc_js( self::CLICK_COOKIE ); ?>='+encodeURIComponent(JSON.stringify(o))+';path=/;max-age=<?php echo (int) ( self::CLICK_DAYS * DAY_IN_SECONDS ); ?>;SameSite=Lax'+(location.protocol==='https:'?';Secure':'');
}catch(e){}})();
</script>
		<?php
	}

	public static function save_click_ids( $entry, $form ) {
		if ( empty( $_COOKIE[ self::CLICK_COOKIE ] ) || empty( $entry['id'] ) ) {
			return;
		}
		$data = json_decode( wp_unslash( $_COOKIE[ self::CLICK_COOKIE ] ), true );
		if ( ! is_array( $data ) ) {
			return;
		}
		foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && preg_match( '/^[A-Za-z0-9_\-]{10,200}$/', $data[ $key ] ) ) {
				gform_update_meta( $entry['id'], 'awd_' . $key, $data[ $key ], $form['id'] );
			}
		}
	}

	/**
	 * Click IDs from the cookie set on the landing page, validated.
	 */
	private static function cookie_click_ids() {
		if ( empty( $_COOKIE[ self::CLICK_COOKIE ] ) ) {
			return array();
		}
		$data = json_decode( wp_unslash( $_COOKIE[ self::CLICK_COOKIE ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! is_array( $data ) ) {
			return array();
		}
		$ids = array();
		foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) && preg_match( '/^[A-Za-z0-9_\-]{10,200}$/', $data[ $key ] ) ) {
				$ids[ $key ] = $data[ $key ];
			}
		}
		return $ids;
	}

	/**
	 * Fills a field whose dynamic population parameter is gclid, gbraid or
	 * wbraid from the click cookie when the page URL didn't fill it (the
	 * visitor landed on another page first). Runs on submission, so cached
	 * pages never carry another visitor's click ID. A CRM feed can then map
	 * the field like any other.
	 */
	public static function fill_click_field( $value, $entry, $field, $form ) {
		if ( '' !== (string) $value || ! is_object( $field ) || empty( $field->inputName ) ) {
			return $value;
		}
		$key = strtolower( trim( (string) $field->inputName ) );
		if ( ! in_array( $key, array( 'gclid', 'gbraid', 'wbraid' ), true ) ) {
			return $value;
		}
		$ids = self::cookie_click_ids();
		return isset( $ids[ $key ] ) ? $ids[ $key ] : $value;
	}

	/**
	 * Merge tags {awd_gclid}, {awd_gbraid} and {awd_wbraid} for notifications
	 * and add-on feeds that accept merge tags.
	 */
	public static function replace_click_merge_tags( $text, $form, $entry ) {
		if ( false === strpos( (string) $text, '{awd_' ) ) {
			return $text;
		}
		foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
			$tag = '{awd_' . $key . '}';
			if ( false === strpos( $text, $tag ) ) {
				continue;
			}
			$val = ( is_array( $entry ) && ! empty( $entry['id'] ) ) ? (string) gform_get_meta( $entry['id'], 'awd_' . $key ) : '';
			if ( '' === $val ) {
				$ids = self::cookie_click_ids();
				$val = isset( $ids[ $key ] ) ? $ids[ $key ] : '';
			}
			$text = str_replace( $tag, $val, $text );
		}
		return $text;
	}

	public static function add_click_merge_tags( $merge_tags, $form_id, $fields, $element_id ) {
		foreach ( array( 'gclid' => 'GCLID', 'gbraid' => 'GBRAID', 'wbraid' => 'WBRAID' ) as $key => $label ) {
			$merge_tags[] = array( 'label' => $label . ' (AWD Lead Signal)', 'tag' => '{awd_' . $key . '}' );
		}
		return $merge_tags;
	}

	public static function register_entry_meta( $meta, $form_id ) {
		foreach ( array( 'gclid' => 'GCLID', 'gbraid' => 'GBRAID', 'wbraid' => 'WBRAID' ) as $key => $label ) {
			$meta[ 'awd_' . $key ] = array(
				'label'             => $label,
				'is_numeric'        => false,
				'is_default_column' => false,
			);
		}
		return $meta;
	}

	/* ------------------------------------------------------------------ *
	 * Junk filter: marks entries as spam (kept in the Spam folder for review)
	 * ------------------------------------------------------------------ */

	public static function junk_filter( $is_spam, $form, $entry ) {
		if ( $is_spam || ( defined( 'AWD_LEAD_SIGNAL_JUNK_FILTER' ) && ! AWD_LEAD_SIGNAL_JUNK_FILTER ) ) {
			return $is_spam;
		}

		$reason = self::junk_reason( $form, $entry );
		if ( $reason ) {
			if ( method_exists( 'GFCommon', 'set_spam_filter' ) ) {
				GFCommon::set_spam_filter( rgar( $form, 'id' ), 'AWD Lead Signal', $reason );
			}
			return true;
		}
		return false;
	}

	private static function junk_reason( $form, $entry ) {
		$blocked = defined( 'AWD_LEAD_SIGNAL_BLOCKED_DOMAINS' ) ? array_map( 'strtolower', (array) AWD_LEAD_SIGNAL_BLOCKED_DOMAINS ) : array();

		foreach ( (array) rgar( $form, 'fields' ) as $field ) {
			if ( ! is_object( $field ) ) {
				continue;
			}
			$type = $field->get_input_type();

			if ( 'name' === $type || ( 'text' === $type && false !== stripos( (string) $field->label, 'name' ) ) ) {
				$values = is_array( $field->inputs ) ? array_map( function ( $i ) use ( $entry ) {
					return rgar( $entry, (string) $i['id'] );
				}, $field->inputs ) : array( rgar( $entry, (string) $field->id ) );
				$name = implode( ' ', array_filter( $values ) );
				if ( preg_match( '#https?://|www\.|\.(com|net|ru|xyz|top)\b#i', $name ) ) {
					return 'Link in name field';
				}
			}

			if ( 'email' === $type ) {
				$email  = strtolower( trim( (string) rgar( $entry, (string) $field->id ) ) );
				$domain = substr( strrchr( $email, '@' ), 1 );
				if ( $domain && in_array( $domain, $blocked, true ) ) {
					return 'Blocked email domain: ' . $domain;
				}
			}

			if ( 'phone' === $type ) {
				$raw    = (string) rgar( $entry, (string) $field->id );
				$digits = preg_replace( '/\D+/', '', $raw );
				if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
					$digits = substr( $digits, 1 );
				}
				// North American numbers only: area code and exchange cannot start with 0 or 1.
				if ( 10 === strlen( $digits ) && 0 !== strpos( trim( $raw ), '+' ) ) {
					if ( in_array( $digits[0], array( '0', '1' ), true ) || in_array( $digits[3], array( '0', '1' ), true ) ) {
						return 'Invalid North American phone number';
					}
				}
			}
		}
		return '';
	}
}

add_action( 'plugins_loaded', function () {
	$forms = class_exists( 'GFForms' );
	$shop  = class_exists( 'WooCommerce' );
	if ( $forms || $shop ) {
		// Google Ads click IDs, for form leads and for orders alike.
		add_action( 'wp_footer', array( 'AWD_Lead_Signal', 'print_click_capture' ), 99 );
	}
	if ( $forms ) {
		AWD_Lead_Signal::init();
		AWD_Lead_Signal_Sales::init();
	}
	if ( $shop ) {
		AWD_Lead_Signal_Orders::init();
	}
}, 20 );

// Works with WooCommerce's order tables (HPOS) and the checkout block.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', AWD_LEAD_SIGNAL_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', AWD_LEAD_SIGNAL_FILE, true );
	}
} );
