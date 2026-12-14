<?php
/**
 * Order channels for WooCommerce stores.
 *
 * Turns on only when WooCommerce is active. Records where each order came
 * from (Google Ads, organic search, paid or organic social, email, referral,
 * direct and so on), keeps the Google Ads click ID on the order, shows orders
 * and revenue by channel per month on the Lead Signal page, and, when the
 * site opts in, lets AWD Ads read paid orders to upload them to Google Ads
 * with their real value.
 *
 * How the channel is found
 *   A small script remembers the last visit that came from somewhere (a click
 *   ID, UTM tags or another site) in the awd_touch cookie, and the very first
 *   one in awd_touch_first, for 90 days. Visits with no source (typed URL,
 *   bookmark, internal page) do not replace it, so an order placed days after
 *   an ad click still counts for the ad ("last non-direct click", like GA4).
 *   When the order is placed the touch is saved on the order and classified.
 *   Orders without our cookie (placed before this version, or with the cookie
 *   blocked) are classified from WooCommerce's own order attribution data,
 *   reading the click ID from the session's landing page URL, because
 *   WooCommerce's own source type calls a Google Ads click "organic" when the
 *   ad has no UTM tags.
 *
 *   Google Ads click wins (like Google Ads' own attribution): when the shopper
 *   clicked a Google ad in the last 90 days, a later organic, social, referral
 *   or direct visit does not take the order away from Google Ads. Another paid
 *   click (Microsoft Ads, paid social, tagged ads) or an email still does.
 *
 * No dataLayer events or tags are added, so this never counts a purchase twice
 * next to GTM4WP, EngageBay, Site Kit or another plugin that sends purchases.
 *
 * Order meta (HPOS compatible):
 *   _awd_channel       Channel key, see channels(). Shown as "Medium: Source", see name().
 *   _awd_touch         JSON of the last touch (source, medium, campaign, term, content, click, ref, lp, ts).
 *   _awd_touch_first   JSON of the first touch.
 *   _awd_gclid, _awd_gbraid, _awd_wbraid  Google Ads click IDs (90 days, same cookie as the form leads).
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

final class AWD_Lead_Signal_Orders {

	const COOKIE_LAST  = 'awd_touch';
	const COOKIE_FIRST = 'awd_touch_first';
	const META_CHANNEL = '_awd_channel';
	const META_TOUCH   = '_awd_touch';
	const META_FIRST   = '_awd_touch_first';
	const DAYS         = 90;
	const WC_PREFIX    = '_wc_order_attribution_';

	/** Click IDs read from the landing page URL, strongest first. */
	const CLICK_KEYS = array( 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid', 'li_fat_id', 'twclid', 'ScCid', 'fbclid', 'epik' );

	/** Click IDs that only exist on ad clicks in social networks (TikTok, LinkedIn, X, Snapchat). */
	const PAID_SOCIAL_CLICKS = array( 'ttclid', 'li_fat_id', 'twclid', 'ScCid' );

	/** Channels a Google Ads click in the last 90 days takes the order from. */
	const ADS_OVERRIDES = array( 'organic_search', 'organic_social', 'ai', 'referral', 'direct', 'other_campaign', 'unknown' );

	/**
	 * Channel keys and their Medium label, in the order the report lists them.
	 * The full name shown to people is "Medium: Source", see name().
	 */
	public static function channels() {
		return array(
			'google_ads'     => 'Paid search',
			'microsoft_ads'  => 'Paid search',
			'paid_social'    => 'Paid social',
			'other_paid'     => 'Paid other',
			'organic_search' => 'Organic search',
			'organic_social' => 'Organic social',
			'ai'             => 'AI',
			'email'          => 'Email',
			'referral'       => 'Referral',
			'other_campaign' => 'Campaign',
			'direct'         => 'Direct',
			'manual'         => 'Manual order',
			'unknown'        => 'Unknown',
		);
	}

	/** Medium label of a channel key. */
	public static function label( $channel ) {
		$all = self::channels();
		return isset( $all[ $channel ] ) ? $all[ $channel ] : $all['unknown'];
	}

	/** Known places by word, in the order they are checked (AI and mail before the search engine that hosts them). */
	const SOURCE_NAMES = array(
		'chatgpt' => 'ChatGPT', 'openai' => 'ChatGPT', 'perplexity' => 'Perplexity', 'gemini' => 'Gemini', 'copilot' => 'Copilot',
		'claude' => 'Claude', 'deepseek' => 'DeepSeek', 'grok' => 'Grok', 'bard' => 'Gemini', 'mistral' => 'Mistral',
		'gmail' => 'Gmail', 'outlook' => 'Outlook', 'mailchimp' => 'Mailchimp', 'klaviyo' => 'Klaviyo', 'engagebay' => 'EngageBay',
		'brevo' => 'Brevo', 'sendinblue' => 'Brevo', 'constantcontact' => 'Constant Contact', 'activecampaign' => 'ActiveCampaign',
		'mailerlite' => 'MailerLite', 'campaignmonitor' => 'Campaign Monitor', 'omnisend' => 'Omnisend', 'convertkit' => 'Kit', 'hubspot' => 'HubSpot',
		'facebook' => 'Facebook', 'fb' => 'Facebook', 'meta' => 'Facebook', 'messenger' => 'Messenger', 'instagram' => 'Instagram', 'ig' => 'Instagram',
		'threads' => 'Threads', 'twitter' => 'X', 'linkedin' => 'LinkedIn', 'lnkd' => 'LinkedIn', 'pinterest' => 'Pinterest', 'reddit' => 'Reddit',
		'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'youtu' => 'YouTube', 'snapchat' => 'Snapchat', 'quora' => 'Quora', 'tumblr' => 'Tumblr',
		'whatsapp' => 'WhatsApp', 'nextdoor' => 'Nextdoor', 'bsky' => 'Bluesky', 'bluesky' => 'Bluesky', 'telegram' => 'Telegram', 'discord' => 'Discord',
		'google' => 'Google', 'adwords' => 'Google', 'bing' => 'Bing', 'microsoft' => 'Bing', 'msn' => 'Bing', 'yahoo' => 'Yahoo',
		'duckduckgo' => 'DuckDuckGo', 'ecosia' => 'Ecosia', 'baidu' => 'Baidu', 'yandex' => 'Yandex', 'brave' => 'Brave', 'startpage' => 'Startpage',
		'qwant' => 'Qwant', 'aol' => 'AOL', 'naver' => 'Naver',
	);

	/** Click IDs that name their network by themselves. */
	const CLICK_SOURCES = array(
		'gclid' => 'Google', 'gbraid' => 'Google', 'wbraid' => 'Google', 'msclkid' => 'Bing', 'ttclid' => 'TikTok',
		'li_fat_id' => 'LinkedIn', 'twclid' => 'X', 'ScCid' => 'Snapchat', 'fbclid' => 'Facebook', 'epik' => 'Pinterest',
	);

	/** Channels shown without a source. */
	const NO_SOURCE = array( 'direct', 'manual', 'unknown' );

	/**
	 * Readable name of a UTM source or host: "Google", "Instagram", "houzz.com".
	 * Pure function, easy to test.
	 */
	public static function pretty_source( $value, $is_host = false ) {
		$value = strtolower( trim( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		$host = preg_replace( '/^(www|m|l|lm|mobile)\./', '', $value );
		if ( in_array( $host, array( 't.co', 'x', 'x.com' ), true ) ) {
			return 'X';
		}
		if ( 'pin.it' === $host ) {
			return 'Pinterest';
		}
		if ( 'meta.ai' === $host ) {
			return 'Meta AI';
		}
		if ( 'mail.google.com' === $host ) {
			return 'Gmail';
		}
		if ( 'mail.yahoo.com' === $host ) {
			return 'Yahoo Mail';
		}
		$tokens = preg_split( '/[^a-z0-9]+/', $host, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( self::SOURCE_NAMES as $word => $name ) {
			if ( in_array( $word, $tokens, true ) ) {
				return $name;
			}
		}
		if ( $is_host ) {
			return $host;
		}
		return substr( (string) $value, 0, 60 );
	}

	/**
	 * Source of an order for its channel. Pure function, easy to test.
	 *
	 * @param string $channel Channel key.
	 * @param array  $t       Touch: source, medium, click, ref.
	 * @return string Readable source, or '' when the channel has none.
	 */
	public static function source_for( $channel, array $t ) {
		if ( in_array( $channel, self::NO_SOURCE, true ) ) {
			return '';
		}
		if ( 'google_ads' === $channel ) {
			return 'Google';
		}
		if ( 'microsoft_ads' === $channel ) {
			return 'Bing';
		}
		$source = trim( (string) ( $t['source'] ?? '' ) );
		$ref    = trim( (string) ( $t['ref'] ?? '' ) );
		$click  = (string) ( $t['click'] ?? '' );
		if ( '' !== $source && ! in_array( strtolower( $source ), array( '(direct)', '(none)', '(not set)' ), true ) ) {
			// A referral's UTM source is often the referring host; keep it readable either way.
			return self::pretty_source( $source, (bool) preg_match( '/\.[a-z]{2,}$/i', $source ) );
		}
		if ( isset( self::CLICK_SOURCES[ $click ] ) ) {
			return self::CLICK_SOURCES[ $click ];
		}
		if ( '' !== $ref ) {
			return self::pretty_source( $ref, true );
		}
		return '';
	}

	/** Full name of an order's channel: "Medium: Source", or the Medium alone. */
	public static function name( $channel, array $touch = array() ) {
		$source = self::source_for( $channel, $touch );
		return self::label( $channel ) . ( '' !== $source ? ': ' . $source : '' );
	}

	/** Channel key and full name of an order. */
	public static function describe( WC_Order $order ) {
		$channel = self::channel_for( $order );
		return array(
			'channel' => $channel,
			'medium'  => self::label( $channel ),
			'source'  => self::source_for( $channel, self::touch_for( $order ) ),
		);
	}

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'print_touch_capture' ), 99 );
		// Classic checkout, after WooCommerce saved its own attribution (priority 10).
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'capture' ), 20 );
		// Checkout block (Store API).
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 30 );
			add_action( 'admin_init', array( __CLASS__, 'register_column' ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Front end: remember where the visit came from
	 * ------------------------------------------------------------------ */

	/** Hosts that send shoppers back from paying; never a source. */
	private static function excluded_hosts() {
		$hosts = array( 'paypal.com', 'stripe.com', 'squareup.com', 'square.site', 'moneris.com', 'klarna.com', 'afterpay.com', 'clearpay.co.uk', 'affirm.com', 'sezzle.com', 'payfast.co.za', 'authorize.net', 'helcim.com', 'bambora.com', 'globalpay.com', 'elavon.com', 'pay.google.com', 'shop.app' );
		/**
		 * Hosts that are never counted as a referral (payment pages, the client's own other domains).
		 *
		 * @param string[] $hosts Host names without www.
		 */
		return array_values( array_filter( array_map( 'strtolower', (array) apply_filters( 'awd_lead_signal_excluded_referrers', $hosts ) ) ) );
	}

	public static function print_touch_capture() {
		$max_age = (int) ( self::DAYS * DAY_IN_SECONDS );
		?>
<script>
(function(){try{
	if(typeof window.wp_has_consent==='function'&&!window.wp_has_consent('marketing'))return;
	var L=location,p=new URLSearchParams(L.search),t={},hit=false,i,v;
	['source','medium','campaign','term','content'].forEach(function(n){var x=p.get('utm_'+n);if(x){t[n]=x.slice(0,100);hit=true;}});
	var k=<?php echo wp_json_encode( self::CLICK_KEYS ); ?>;
	for(i=0;i<k.length;i++){v=p.get(k[i]);if(v){t.click=k[i];t.click_id=v.slice(0,200);hit=true;break;}}
	var r='';try{r=document.referrer?new URL(document.referrer).hostname.toLowerCase():'';}catch(e){}
	var own=L.hostname.toLowerCase().replace(/^www\./,''),rh=r.replace(/^www\./,''),skip=<?php echo wp_json_encode( self::excluded_hosts() ); ?>;
	var sub=function(a,b){return a===b||a.slice(-b.length-1)==='.'+b;};
	var ext=!!rh&&!sub(rh,own)&&!sub(own,rh)&&!skip.some(function(h){return sub(rh,h);});
	if(ext){t.ref=rh;hit=true;}
	if(!hit)return;
	t.lp=L.pathname.slice(0,150);
	t.ts=Math.floor(Date.now()/1000);
	var c=encodeURIComponent(JSON.stringify(t)),a=';path=/;max-age=<?php echo $max_age; // phpcs:ignore WordPress.Security.EscapeOutput ?>;SameSite=Lax'+(L.protocol==='https:'?';Secure':'');
	document.cookie='<?php echo esc_js( self::COOKIE_LAST ); ?>='+c+a;
	if(document.cookie.indexOf('<?php echo esc_js( self::COOKIE_FIRST ); ?>=')<0)document.cookie='<?php echo esc_js( self::COOKIE_FIRST ); ?>='+c+a;
}catch(e){}})();
</script>
		<?php
	}

	/** Reads and cleans a touch cookie. Only known keys, short plain strings. */
	public static function read_touch( $name ) {
		if ( empty( $_COOKIE[ $name ] ) ) {
			return array();
		}
		$data = json_decode( wp_unslash( $_COOKIE[ $name ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return is_array( $data ) ? self::clean_touch( $data ) : array();
	}

	public static function clean_touch( array $data ) {
		$out = array();
		foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== trim( (string) $data[ $key ] ) ) {
				$out[ $key ] = substr( sanitize_text_field( (string) $data[ $key ] ), 0, 100 );
			}
		}
		if ( ! empty( $data['click'] ) && in_array( $data['click'], self::CLICK_KEYS, true ) ) {
			$out['click'] = $data['click'];
			if ( ! empty( $data['click_id'] ) && preg_match( '/^[A-Za-z0-9_.\-]{4,200}$/', (string) $data['click_id'] ) ) {
				$out['click_id'] = (string) $data['click_id'];
			}
		}
		if ( ! empty( $data['ref'] ) && preg_match( '/^[a-z0-9.\-]{1,253}$/', strtolower( (string) $data['ref'] ) ) ) {
			$out['ref'] = strtolower( (string) $data['ref'] );
		}
		if ( ! empty( $data['lp'] ) ) {
			$out['lp'] = substr( esc_url_raw( '/' . ltrim( (string) $data['lp'], '/' ) ), 0, 150 );
		}
		if ( ! empty( $data['ts'] ) && ctype_digit( (string) $data['ts'] ) ) {
			$out['ts'] = (int) $data['ts'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Checkout: save the source on the order
	 * ------------------------------------------------------------------ */

	public static function capture( $order ) {
		if ( ! $order instanceof WC_Order || $order->meta_exists( self::META_CHANNEL ) ) {
			return;
		}
		$last  = self::read_touch( self::COOKIE_LAST );
		$first = self::read_touch( self::COOKIE_FIRST );

		// Google Ads click IDs come from the same cookie as the form leads (90 days).
		$clicks = array();
		if ( ! empty( $_COOKIE[ AWD_Lead_Signal::CLICK_COOKIE ] ) ) {
			$data = json_decode( wp_unslash( $_COOKIE[ AWD_Lead_Signal::CLICK_COOKIE ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
				if ( is_array( $data ) && ! empty( $data[ $key ] ) && preg_match( '/^[A-Za-z0-9_\-]{10,200}$/', $data[ $key ] ) ) {
					$clicks[ $key ] = $data[ $key ];
				}
			}
		}
		// The last touch may carry the click ID itself.
		if ( ! empty( $last['click_id'] ) && in_array( $last['click'] ?? '', array( 'gclid', 'gbraid', 'wbraid' ), true ) && empty( $clicks[ $last['click'] ] ) ) {
			$clicks[ $last['click'] ] = $last['click_id'];
		}

		if ( $last ) {
			$order->update_meta_data( self::META_TOUCH, wp_json_encode( $last ) );
			$order->update_meta_data( self::META_CHANNEL, self::prefer_ads( self::classify( $last ), (bool) $clicks ) );
		} elseif ( $clicks ) {
			$order->update_meta_data( self::META_CHANNEL, 'google_ads' );
		}
		if ( $first ) {
			$order->update_meta_data( self::META_FIRST, wp_json_encode( $first ) );
		}
		foreach ( $clicks as $key => $id ) {
			$order->update_meta_data( '_awd_' . $key, $id );
		}
		if ( $last || $first || $clicks ) {
			$order->save();
		}
	}

	/* ------------------------------------------------------------------ *
	 * Channel rules
	 * ------------------------------------------------------------------ */

	/** The order's channel: saved at checkout, or worked out from WooCommerce's attribution data. */
	public static function channel_for( WC_Order $order ) {
		$has_click = self::has_ads_click( $order );
		$saved     = (string) $order->get_meta( self::META_CHANNEL );
		if ( '' !== $saved && isset( self::channels()[ $saved ] ) ) {
			return self::prefer_ads( $saved, $has_click );
		}
		$type = (string) $order->get_meta( self::WC_PREFIX . 'source_type' );
		if ( 'admin' === $type || 'admin' === $order->get_created_via() ) {
			return 'manual';
		}
		$touch = self::touch_from_woocommerce( $order );
		if ( $touch ) {
			return self::prefer_ads( self::classify( $touch ), $has_click );
		}
		if ( 'typein' === $type ) {
			return self::prefer_ads( 'direct', $has_click );
		}
		return $has_click ? 'google_ads' : 'unknown';
	}

	/** Google Ads click ID saved on the order (from our 90-day click cookie, or another plugin's order data). */
	public static function has_ads_click( WC_Order $order ) {
		foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
			if ( '' !== (string) $order->get_meta( '_awd_' . $key ) ) {
				return true;
			}
		}
		return self::other_plugin_click( $order );
	}

	/**
	 * Google Ads click ID that another plugin (Conversion Bridge, a UTM or
	 * click-ID tracker...) saved on the order: a meta key ending in gclid,
	 * gbraid or wbraid, or a saved URL or JSON that carries one.
	 */
	public static function other_plugin_click( WC_Order $order ) {
		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			$key  = (string) ( $data['key'] ?? '' );
			if ( 0 === strpos( $key, '_awd_' ) || 0 === strpos( $key, self::WC_PREFIX ) ) {
				continue;
			}
			if ( self::click_in_meta( $key, $data['value'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Does one meta row carry a Google Ads click ID? Pure function, easy to test. */
	public static function click_in_meta( $key, $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = wp_json_encode( $value );
		}
		$value = (string) $value;
		if ( '' === $value || strlen( $value ) > 20000 ) {
			return false;
		}
		if ( preg_match( '/(gclid|gbraid|wbraid)$/i', ltrim( $key, '_' ) ) && preg_match( '/^[A-Za-z0-9_\-]{10,200}$/', trim( $value ) ) ) {
			return true;
		}
		return (bool) preg_match( '/(^|[?&"\x27\s{,])(gclid|gbraid|wbraid)("\s*:\s*"|=)[A-Za-z0-9_\-]{10,}/i', $value );
	}

	/**
	 * A Google Ads click in the last 90 days wins over a later unpaid visit.
	 * Pure function, easy to test.
	 */
	public static function prefer_ads( $channel, $has_click ) {
		return ( $has_click && in_array( $channel, self::ADS_OVERRIDES, true ) ) ? 'google_ads' : $channel;
	}

	/** The last touch saved on the order, or one built from WooCommerce's attribution data. */
	public static function touch_for( WC_Order $order ) {
		$saved = json_decode( (string) $order->get_meta( self::META_TOUCH ), true );
		return is_array( $saved ) ? $saved : self::touch_from_woocommerce( $order );
	}

	/** WooCommerce (8.5+) stores its own origin on each order; read it in the same shape as our touch. */
	public static function touch_from_woocommerce( WC_Order $order ) {
		$type  = (string) $order->get_meta( self::WC_PREFIX . 'source_type' );
		$entry = self::touch_from_url( (string) $order->get_meta( self::WC_PREFIX . 'session_entry' ) );
		if ( '' === $type || in_array( $type, array( 'typein', 'admin', 'unknown' ), true ) ) {
			// WooCommerce saw no source, but the landing page may still carry a click ID or tags.
			return ( 'admin' !== $type && ( ! empty( $entry['click'] ) || ! empty( $entry['source'] ) || ! empty( $entry['medium'] ) ) ) ? $entry : array();
		}
		$touch = array();
		$map   = array(
			'source'   => 'utm_source',
			'medium'   => 'utm_medium',
			'campaign' => 'utm_campaign',
			'term'     => 'utm_term',
			'content'  => 'utm_content',
		);
		foreach ( $map as $key => $wc ) {
			$value = trim( (string) $order->get_meta( self::WC_PREFIX . $wc ) );
			if ( '' !== $value && '(none)' !== $value && '(direct)' !== $value ) {
				$touch[ $key ] = $value;
			}
		}
		$referrer = (string) $order->get_meta( self::WC_PREFIX . 'referrer' );
		$host     = $referrer ? wp_parse_url( $referrer, PHP_URL_HOST ) : '';
		if ( $host ) {
			$touch['ref'] = strtolower( preg_replace( '/^www\./i', '', $host ) );
		}
		if ( 'organic' === $type ) {
			$touch['medium'] = 'organic';
		}
		if ( 'referral' === $type ) {
			$touch['medium'] = 'referral';
			if ( empty( $touch['ref'] ) && ! empty( $touch['source'] ) ) {
				$touch['ref'] = strtolower( $touch['source'] );
			}
		}
		if ( 'mobile_app' === $type && empty( $touch['source'] ) ) {
			$touch['source'] = 'mobile_app';
		}
		// The landing page URL keeps the click ID (gclid, msclkid, fbclid...) that WooCommerce's source type ignores.
		if ( ! empty( $entry['click'] ) ) {
			$touch['click'] = $entry['click'];
			if ( ! empty( $entry['click_id'] ) ) {
				$touch['click_id'] = $entry['click_id'];
			}
			if ( 'organic' === ( $touch['medium'] ?? '' ) ) {
				unset( $touch['medium'] ); // "organic" was WooCommerce's guess from the referrer, not a tag.
			}
		}
		if ( ! empty( $entry['lp'] ) ) {
			$touch['lp'] = $entry['lp'];
		}
		return self::clean_touch( $touch );
	}

	/**
	 * Click ID, UTM tags and path from a landing page URL. Pure function, easy to test.
	 *
	 * @param string $url Full URL, as WooCommerce saves it in session_entry.
	 * @return array Touch keys found (click, click_id, source, medium, campaign, term, content, lp).
	 */
	public static function touch_from_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return array();
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $parts ) ) {
			return array();
		}
		$touch = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( html_entity_decode( $parts['query'] ), $q );
			foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $key ) {
				if ( isset( $q[ 'utm_' . $key ] ) && is_scalar( $q[ 'utm_' . $key ] ) && '' !== trim( (string) $q[ 'utm_' . $key ] ) ) {
					$touch[ $key ] = substr( (string) $q[ 'utm_' . $key ], 0, 100 );
				}
			}
			foreach ( self::CLICK_KEYS as $key ) {
				if ( isset( $q[ $key ] ) && is_scalar( $q[ $key ] ) && '' !== (string) $q[ $key ] ) {
					$touch['click']    = $key;
					$touch['click_id'] = substr( (string) $q[ $key ], 0, 200 );
					break;
				}
			}
		}
		if ( ! empty( $parts['path'] ) ) {
			$touch['lp'] = substr( (string) $parts['path'], 0, 150 );
		}
		return $touch;
	}

	/**
	 * Channel for a touch. Pure function, no WordPress calls, so it is easy to test.
	 *
	 * Order of the rules: Google and Microsoft click IDs, ad click IDs of social
	 * networks, UTM tags, Facebook/Pinterest click IDs without tags (shared on
	 * organic posts too), the referring site, then direct.
	 *
	 * @param array $t Touch: source, medium, campaign, click, ref.
	 * @return string Channel key.
	 */
	public static function classify( array $t ) {
		$click  = isset( $t['click'] ) ? (string) $t['click'] : '';
		$source = strtolower( trim( (string) ( $t['source'] ?? '' ) ) );
		$medium = strtolower( trim( (string) ( $t['medium'] ?? '' ) ) );
		$ref    = strtolower( trim( (string) ( $t['ref'] ?? '' ) ) );
		if ( in_array( $medium, array( '(none)', '(not set)', 'none' ), true ) ) {
			$medium = '';
		}

		if ( in_array( $click, array( 'gclid', 'gbraid', 'wbraid' ), true ) ) {
			return 'google_ads';
		}
		if ( 'msclkid' === $click ) {
			return 'microsoft_ads';
		}
		if ( in_array( $click, self::PAID_SOCIAL_CLICKS, true ) ) {
			return 'paid_social';
		}

		if ( '' !== $source || '' !== $medium ) {
			$kind = self::kind( $source );

			if ( preg_match( '/^(e-?mail|e_mail|newsletter|mailing|email_marketing)$/', $medium ) ) {
				return 'email';
			}
			if ( preg_match( '/^(.*cp.*|ppc|retargeting|remarketing|paid.*|display|banner|ads?|sponsored|boosted|shopping|pmax)$/', $medium ) ) {
				if ( 'social' === $kind ) {
					return 'paid_social';
				}
				if ( preg_match( '/(^|[^a-z])(google|adwords|youtube)([^a-z]|$)/', $source ) ) {
					return 'google_ads';
				}
				if ( preg_match( '/(^|[^a-z])(bing|microsoft|msn)([^a-z]|$)/', $source ) ) {
					return 'microsoft_ads';
				}
				return 'other_paid';
			}
			if ( preg_match( '/^(social|social[-_ ]?(network|media|post)|sm|organic[-_ ]?social)$/', $medium ) ) {
				return 'organic_social';
			}
			if ( 'organic' === $medium ) {
				if ( in_array( $kind, array( 'social', 'ai' ), true ) ) {
					return 'social' === $kind ? 'organic_social' : 'ai';
				}
				return 'organic_search';
			}
			if ( preg_match( '/^affiliates?$/', $medium ) ) {
				return 'referral';
			}
			if ( '' === $medium || 'referral' === $medium ) {
				$host_kind = $ref ? self::kind( $ref ) : $kind;
				if ( $host_kind ) {
					return self::kind_channel( $host_kind );
				}
				if ( $ref || 'referral' === $medium ) {
					return 'referral';
				}
			}
			if ( $kind ) {
				return self::kind_channel( $kind );
			}
			return 'other_campaign';
		}

		if ( 'fbclid' === $click || 'epik' === $click ) {
			return 'organic_social';
		}

		if ( '' !== $ref ) {
			$kind = self::kind( $ref );
			return $kind ? self::kind_channel( $kind ) : 'referral';
		}

		return 'direct';
	}

	private static function kind_channel( $kind ) {
		$map = array(
			'email'  => 'email',
			'ai'     => 'ai',
			'search' => 'organic_search',
			'social' => 'organic_social',
		);
		return $map[ $kind ];
	}

	/**
	 * What kind of place a host name or UTM source is: email, ai, search, social, or ''.
	 * Checked in that order, so mail.google.com is email and gemini.google.com is AI.
	 */
	public static function kind( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		$host   = preg_replace( '/^(www|m|l|lm|mobile)\./', '', $value );
		$tokens = preg_split( '/[^a-z0-9]+/', $host, -1, PREG_SPLIT_NO_EMPTY );

		$lists = array(
			'email'  => array( 'email', 'e-mail', 'newsletter', 'mailchimp', 'klaviyo', 'engagebay', 'brevo', 'sendinblue', 'constantcontact', 'activecampaign', 'mailerlite', 'campaignmonitor', 'gmail', 'outlook', 'webmail', 'omnisend', 'convertkit' ),
			'ai'     => array( 'chatgpt', 'openai', 'perplexity', 'gemini', 'copilot', 'claude', 'bard', 'deepseek', 'grok' ),
			'search' => array( 'google', 'bing', 'yahoo', 'duckduckgo', 'ecosia', 'baidu', 'yandex', 'brave', 'startpage', 'qwant', 'aol', 'naver', 'seznam', 'msn' ),
			'social' => array( 'facebook', 'fb', 'meta', 'instagram', 'ig', 'messenger', 'threads', 'twitter', 'linkedin', 'lnkd', 'pinterest', 'reddit', 'tiktok', 'youtube', 'youtu', 'snapchat', 'quora', 'tumblr', 'whatsapp', 'nextdoor', 'bsky', 'bluesky', 'mastodon', 'vk', 'wechat', 'telegram', 'discord' ),
		);

		// Exact hosts and one-word sources the token lists cannot tell apart.
		if ( preg_match( '/^(mail\.|outlook\.(live|office)|.*\.mail\.)/', $host ) || 'mail.yahoo.com' === $host ) {
			return 'email';
		}
		if ( in_array( $host, array( 'meta.ai', 'chat.mistral.ai', 'you.com' ), true ) ) {
			return 'ai';
		}
		if ( in_array( $host, array( 't.co', 'x', 'x.com', 'fb.me', 'pin.it', 'ig.me' ), true ) ) {
			return 'social';
		}
		foreach ( $lists as $kind => $words ) {
			foreach ( $tokens as $token ) {
				if ( in_array( $token, $words, true ) ) {
					return $kind;
				}
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ *
	 * Admin: box on the order page and a Channel column
	 * ------------------------------------------------------------------ */

	private static function order_screen() {
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			return wc_get_page_screen_id( 'shop-order' );
		}
		$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return $hpos ? 'woocommerce_page_wc-orders' : 'shop_order';
	}

	public static function add_meta_box() {
		add_meta_box( 'awd-lead-signal-channel', 'Order source (AWD Lead Signal)', array( __CLASS__, 'render_box' ), self::order_screen(), 'side', 'default' );
	}

	public static function render_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order ) {
			return;
		}
		$channel = self::channel_for( $order );
		$touch   = self::touch_for( $order );
		$first   = json_decode( (string) $order->get_meta( self::META_FIRST ), true );
		$gclid   = self::has_ads_click( $order ) || in_array( $touch['click'] ?? '', array( 'gclid', 'gbraid', 'wbraid' ), true );
		$from_wc = '' === (string) $order->get_meta( self::META_CHANNEL );
		$rows    = array(
			'Source'       => $touch['source'] ?? '',
			'Medium'       => $touch['medium'] ?? '',
			'Campaign'     => $touch['campaign'] ?? '',
			'Keyword'      => $touch['term'] ?? '',
			'Referrer'     => $touch['ref'] ?? '',
			'Landing page' => $touch['lp'] ?? '',
			'Click ID'     => $touch['click'] ?? '',
			'Visit'        => ! empty( $touch['ts'] ) ? wp_date( 'Y-m-d H:i', (int) $touch['ts'] ) : '',
		);
		echo '<p style="font-size:14px;margin:0 0 8px"><strong>' . esc_html( self::name( $channel, $touch ) ) . '</strong></p>';
		echo '<table style="width:100%;font-size:12px">';
		foreach ( $rows as $label => $value ) {
			if ( '' !== (string) $value ) {
				echo '<tr><td style="color:#646970;padding:1px 6px 1px 0;vertical-align:top">' . esc_html( $label ) . '</td><td style="word-break:break-all">' . esc_html( (string) $value ) . '</td></tr>';
			}
		}
		if ( is_array( $first ) && $first ) {
			echo '<tr><td style="color:#646970;padding:1px 6px 1px 0">First visit</td><td>' . esc_html( self::name( self::classify( $first ), $first ) ) . '</td></tr>';
		}
		echo '<tr><td style="color:#646970;padding:1px 6px 1px 0">Google Ads click</td><td>' . ( $gclid ? 'Yes' : 'No' ) . '</td></tr>';
		echo '</table>';
		if ( $from_wc && 'unknown' !== $channel ) {
			echo '<p class="description">Worked out from WooCommerce\'s own origin data.</p>';
		}
	}

	public static function register_column() {
		$screen = self::order_screen();
		$add    = function ( $columns ) {
			$out = array();
			foreach ( $columns as $key => $label ) {
				$out[ $key ] = $label;
				if ( 'order_total' === $key ) {
					$out['awd_channel'] = 'Channel';
				}
			}
			if ( ! isset( $out['awd_channel'] ) ) {
				$out['awd_channel'] = 'Channel';
			}
			return $out;
		};
		add_filter( "manage_{$screen}_columns", $add );
		add_filter( "manage_edit-{$screen}_columns", $add );
		$show = function ( $column, $order_or_id ) {
			if ( 'awd_channel' !== $column ) {
				return;
			}
			$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
			if ( $order ) {
				$d = self::describe( $order );
				echo esc_html( $d['medium'] . ( '' !== $d['source'] ? ': ' . $d['source'] : '' ) );
			}
		};
		add_action( "manage_{$screen}_custom_column", $show, 10, 2 );
		add_action( "manage_{$screen}_posts_custom_column", $show, 10, 2 );
	}

	/* ------------------------------------------------------------------ *
	 * Report: orders and revenue by channel for one month
	 * ------------------------------------------------------------------ */

	/**
	 * Paid orders of a month by channel.
	 *
	 * @param string $month "Y-m" in the site's time zone.
	 * @return array channel => array( orders, revenue ), plus totals and currency.
	 */
	public static function report( $month ) {
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			$month = wp_date( 'Y-m' );
		}
		$key    = 'awd_ls_orders_' . str_replace( array( '-', '.' ), '_', AWD_LEAD_SIGNAL_VERSION . '_' . $month );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$tz    = wp_timezone();
		$start = new DateTimeImmutable( $month . '-01 00:00:00', $tz );
		$end   = $start->modify( 'first day of next month' );
		$rows    = array();
		$mediums = array();
		$total   = array(
			'orders'  => 0,
			'revenue' => 0.0,
		);
		$page = 1;
		do {
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => array_map( function ( $s ) { return 'wc-' . $s; }, wc_get_is_paid_statuses() ),
					'date_created' => $start->getTimestamp() . '...' . ( $end->getTimestamp() - 1 ),
					'limit'        => 200,
					'page'         => $page,
					'orderby'      => 'ID',
					'order'        => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				$d       = self::describe( $order );
				$channel = $d['channel'];
				$revenue = (float) $order->get_total() - (float) $order->get_total_refunded();
				if ( ! isset( $rows[ $channel ] ) ) {
					$rows[ $channel ] = array(
						'orders'  => 0,
						'revenue' => 0.0,
					);
				}
				$rows[ $channel ]['orders']++;
				$rows[ $channel ]['revenue'] += $revenue;
				$medium = $d['medium'];
				$source = '' !== $d['source'] ? $d['source'] : '';
				if ( ! isset( $mediums[ $medium ] ) ) {
					$mediums[ $medium ] = array(
						'orders'  => 0,
						'revenue' => 0.0,
						'sources' => array(),
					);
				}
				$mediums[ $medium ]['orders']++;
				$mediums[ $medium ]['revenue'] += $revenue;
				if ( '' !== $source ) {
					if ( ! isset( $mediums[ $medium ]['sources'][ $source ] ) ) {
						$mediums[ $medium ]['sources'][ $source ] = array(
							'orders'  => 0,
							'revenue' => 0.0,
						);
					}
					$mediums[ $medium ]['sources'][ $source ]['orders']++;
					$mediums[ $medium ]['sources'][ $source ]['revenue'] += $revenue;
				}
				$total['orders']++;
				$total['revenue'] += $revenue;
			}
			$page++;
		} while ( count( $orders ) === 200 );

		// Keep the report's channel order; sources by revenue.
		$sorted = array();
		foreach ( array_keys( self::channels() ) as $channel ) {
			if ( isset( $rows[ $channel ] ) ) {
				$sorted[ $channel ] = $rows[ $channel ];
			}
		}
		$by_medium = array();
		foreach ( array_unique( array_values( self::channels() ) ) as $medium ) {
			if ( isset( $mediums[ $medium ] ) ) {
				uasort(
					$mediums[ $medium ]['sources'],
					function ( $a, $b ) {
						return $b['revenue'] <=> $a['revenue'];
					}
				);
				$by_medium[ $medium ] = $mediums[ $medium ];
			}
		}
		$result = array(
			'month'    => $month,
			'currency' => get_woocommerce_currency(),
			'channels' => $sorted,
			'mediums'  => $by_medium,
			'total'    => $total,
		);
		$current = wp_date( 'Y-m' ) === $month;
		set_transient( $key, $result, $current ? 15 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS );
		return $result;
	}

	/* ------------------------------------------------------------------ *
	 * REST endpoint for AWD Ads: paid orders with their value and click ID
	 * ------------------------------------------------------------------ */

	/** Off by default, so a store whose purchase tag already reports sales to Google Ads is not counted twice. */
	public static function uploads_enabled() {
		return defined( 'AWD_LEAD_SIGNAL_ORDER_SALES' ) && AWD_LEAD_SIGNAL_ORDER_SALES;
	}

	public static function routes() {
		register_rest_route(
			AWD_Lead_Signal_Sales::REST_NS,
			'/orders',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_orders' ),
				'permission_callback' => array( 'AWD_Lead_Signal_Sales', 'rest_permission' ),
				'args'                => array(
					'since'    => array(
						'type'        => 'string',
						'description' => 'Only orders changed after this UTC time, "Y-m-d H:i:s".',
						'default'     => '',
					),
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 100,
						'minimum' => 1,
						'maximum' => 500,
					),
				),
			)
		);
		register_rest_route(
			AWD_Lead_Signal_Sales::REST_NS,
			'/orders/report',
			array(
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $request ) {
					return rest_ensure_response( self::report( (string) $request->get_param( 'month' ) ) );
				},
				'permission_callback' => array( 'AWD_Lead_Signal_Sales', 'rest_permission' ),
				'args'                => array(
					'month' => array(
						'type'        => 'string',
						'description' => 'Month in the site time zone, "Y-m". Default: this month.',
						'default'     => '',
					),
				),
			)
		);
	}

	public static function rest_orders( WP_REST_Request $request ) {
		$base = array(
			'site'            => home_url( '/' ),
			'uploads_enabled' => self::uploads_enabled(),
			'timezone'        => wp_timezone_string(),
		);
		if ( ! self::uploads_enabled() ) {
			// Turned off on this site: no orders, so AWD Ads never uploads a purchase the site's own tag already counts.
			return rest_ensure_response( $base + array( 'total' => 0, 'orders' => array() ) );
		}
		$since = trim( (string) $request->get_param( 'since' ) );
		if ( '' === $since ) {
			$since = '1970-01-01 00:00:00';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $since ) ) {
			return new WP_Error( 'awd_orders_since', 'since must be a UTC time like 2026-12-01 00:00:00.', array( 'status' => 400 ) );
		}
		if ( 10 === strlen( $since ) ) {
			$since .= ' 00:00:00';
		}
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = (int) $request->get_param( 'page' );

		$result = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'status'        => array_merge( array_map( function ( $s ) { return 'wc-' . $s; }, wc_get_is_paid_statuses() ), array( 'wc-refunded', 'wc-cancelled' ) ),
				'date_modified' => '>' . strtotime( $since . ' UTC' ),
				'date_paid'     => '>0', // Paid orders only (cash on delivery counts once it is marked paid or completed).
				'orderby'       => 'modified',
				'order'         => 'ASC',
				'limit'         => $per_page,
				'page'          => $page,
				'paginate'      => true,
			)
		);

		$rows = array();
		foreach ( $result->orders as $order ) {
			$paid = $order->get_date_paid();
			if ( ! $paid ) {
				continue; // Never paid (for example cancelled at the payment step): nothing to report.
			}
			$refunded = (float) $order->get_total_refunded();
			$d        = self::describe( $order );
			$row      = array(
				'order_id'        => 'awd-order-' . $order->get_id(),
				'transaction_id'  => (string) $order->get_order_number(),
				'status'          => $order->get_status(),
				'channel'         => $d['channel'],
				'medium'          => $d['medium'],
				'source'          => $d['source'],
				'conversion_time' => $paid->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:sP' ),
				'value'           => round( (float) $order->get_total() - $refunded, 2 ),
				'total'           => (float) $order->get_total(),
				'refunded'        => $refunded,
				'currency'        => $order->get_currency(),
				'updated'         => $order->get_date_modified() ? gmdate( 'Y-m-d H:i:s', $order->get_date_modified()->getTimestamp() ) : '',
			);
			foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
				$id = (string) $order->get_meta( '_awd_' . $key );
				if ( '' !== $id ) {
					$row[ $key ] = $id;
				}
			}
			// Hashed only. The plain email and phone never leave the site.
			$rows[] = array_merge( $row, AWD_Lead_Signal::hash_contact( $order->get_billing_email(), $order->get_billing_phone() ) );
		}

		return rest_ensure_response(
			$base + array(
				'since'    => $since,
				'page'     => $page,
				'per_page' => $per_page,
				'total'    => (int) $result->total,
				'orders'   => $rows,
			)
		);
	}
}
