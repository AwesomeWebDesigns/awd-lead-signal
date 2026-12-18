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
 * next to GTM4WP, Conversion Bridge, Site Kit or another plugin that sends purchases.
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
	const META_MEDIUM   = '_awd_medium';
	const META_MEDIUM_V = '_awd_medium_v';
	const META_SOURCE   = '_awd_source';
	const MEDIUM_HOOK   = 'awd_lead_signal_medium_backfill';
	const MEDIUM_HOURLY = 'awd_lead_signal_medium_hourly';
	const MEDIUM_OPTION = 'awd_lead_signal_medium_version';
	const MEDIUM_PARAM  = 'awd_medium';
	const META_HUBSPOT  = '_awd_hubspot';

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

	/** Medium key of a channel, used to store and filter orders: "paid_search". */
	public static function medium_key( $channel ) {
		return str_replace( ' ', '_', strtolower( self::label( $channel ) ) );
	}

	/** Medium keys and labels, in report order, without repeats. */
	public static function mediums() {
		$out = array();
		foreach ( self::channels() as $channel => $label ) {
			$out[ self::medium_key( $channel ) ] = $label;
		}
		return $out;
	}

	/** Known places by word, in the order they are checked (AI and mail before the search engine that hosts them). */
	const SOURCE_NAMES = array(
		'chatgpt' => 'ChatGPT', 'openai' => 'ChatGPT', 'perplexity' => 'Perplexity', 'gemini' => 'Gemini', 'copilot' => 'Copilot',
		'claude' => 'Claude', 'deepseek' => 'DeepSeek', 'grok' => 'Grok', 'bard' => 'Gemini', 'mistral' => 'Mistral',
		'gmail' => 'Gmail', 'outlook' => 'Outlook', 'mailchimp' => 'Mailchimp', 'klaviyo' => 'Klaviyo', 'engagebay' => 'EngageBay',
		'brevo' => 'Brevo', 'sendinblue' => 'Brevo', 'constantcontact' => 'Constant Contact', 'activecampaign' => 'ActiveCampaign',
		'mailerlite' => 'MailerLite', 'campaignmonitor' => 'Campaign Monitor', 'omnisend' => 'Omnisend', 'convertkit' => 'Kit', 'hubspot' => 'HubSpot',
		'automatewoo' => 'AutomateWoo', 'mailpoet' => 'MailPoet', 'sendgrid' => 'SendGrid', 'woocommerce' => 'WooCommerce',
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
	 * Readable name of a UTM source or host: "Google", "Instagram", "Houzz.com".
	 * Pure function, easy to test.
	 */
	public static function pretty_source( $value, $is_host = false ) {
		$raw   = trim( (string) $value );
		$value = strtolower( $raw );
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
		// Unknown names keep their own spelling and always start with a capital letter.
		if ( $is_host ) {
			return ucfirst( $host );
		}
		return ucfirst( substr( $raw, 0, 60 ) );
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

	/** Channel key and full name of an order's first attribution, and the name of a later different one ('second', or ''). */
	public static function describe( WC_Order $order ) {
		$a       = self::attribution( $order );
		$channel = $a['first']['c'];
		return array(
			'channel' => $channel,
			'medium'  => self::label( $channel ),
			'source'  => self::source_for( $channel, $a['first']['t'] ),
			'second'  => $a['second'] ? self::name( $a['second']['c'], $a['second']['t'] ) : '',
			'landing' => 'direct' === $channel ? self::landing_page( $order ) : '',
		);
	}

	/** What follows the Medium in reports: the source, or for Direct the page the buyer landed on. */
	public static function source_label( array $d ) {
		if ( '' !== (string) ( $d['source'] ?? '' ) ) {
			return (string) $d['source'];
		}
		return self::landing_label( (string) ( $d['landing'] ?? '' ) );
	}

	/**
	 * How a landing page reads in the Origin column and the reports.
	 * A visit that starts on the cart or checkout is a buyer coming back
	 * (a timed-out visit, a bookmark or a payment link), not a first visit.
	 *
	 * @param string $landing Clean landing path.
	 * @return string
	 */
	public static function landing_label( $landing ) {
		$landing = (string) $landing;
		if ( '' === $landing ) {
			return '';
		}
		if ( preg_match( '#^/(checkout|finalizar-compra)(/|$)#', $landing ) ) {
			return 'Came back to checkout';
		}
		if ( preg_match( '#^/(cart|carrito)(/|$)#', $landing ) ) {
			return 'Came back to cart';
		}
		return 'Landed on ' . self::page_title( $landing );
	}

	/**
	 * The title of the page at a landing path, or the path itself when no page matches.
	 *
	 * @param string $path Clean landing path.
	 * @return string
	 */
	public static function page_with_title( $path ) {
		$path = (string) $path;
		if ( '' === $path ) {
			return '';
		}
		$title = self::page_title( self::clean_path( $path ) );
		return $title === self::clean_path( $path ) ? $path : $title . ' (' . $path . ')';
	}

	/**
	 * The title of the page at a landing path, or the path itself when no page matches.
	 *
	 * @param string $path Clean landing path.
	 * @return string
	 */
	public static function page_title( $path ) {
		static $titles = array();
		$path = (string) $path;
		if ( isset( $titles[ $path ] ) ) {
			return $titles[ $path ];
		}
		$title = '';
		if ( '/' === $path ) {
			$front = (int) get_option( 'page_on_front' );
			$title = $front ? get_the_title( $front ) : 'Home page';
			if ( '' === trim( (string) $title ) ) {
				$title = 'Home page';
			}
		} elseif ( function_exists( 'url_to_postid' ) ) {
			$id = (int) url_to_postid( home_url( $path ) );
			if ( $id ) {
				$title = get_the_title( $id );
			}
		}
		$title = trim( html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $title ) {
			$title = $path;
		}
		if ( count( $titles ) > 500 ) {
			$titles = array();
		}
		$titles[ $path ] = $title;
		return $title;
	}

	/**
	 * First page the buyer landed on: Lead Signal's first visit, WooCommerce's session entry,
	 * or the first page HubSpot saw. A renewal takes its first order's page.
	 *
	 * @param WC_Order $order       Order.
	 * @param bool     $use_hubspot Also use HubSpot's first page.
	 * @return string Path such as "/my-account/", or ''.
	 */
	public static function landing_page( WC_Order $order, $use_hubspot = true, $depth = 0 ) {
		$parent = $depth < 2 && '' === (string) $order->get_meta( self::META_CHANNEL ) ? self::renewal_parent( $order ) : null;
		if ( $parent ) {
			return self::landing_page( $parent, $use_hubspot, $depth + 1 );
		}
		foreach ( array( self::META_FIRST, self::META_TOUCH ) as $key ) {
			$t = json_decode( (string) $order->get_meta( $key ), true );
			if ( is_array( $t ) && ! empty( $t['lp'] ) ) {
				return self::clean_path( (string) $t['lp'] );
			}
		}
		$entry = self::touch_from_url( (string) $order->get_meta( self::WC_PREFIX . 'session_entry' ) );
		if ( ! empty( $entry['lp'] ) ) {
			return self::clean_path( $entry['lp'] );
		}
		if ( $use_hubspot ) {
			$hs = json_decode( (string) $order->get_meta( self::META_HUBSPOT ), true );
			if ( is_array( $hs ) && ! empty( $hs['u'] ) ) {
				return self::clean_path( (string) $hs['u'] );
			}
		}
		return '';
	}

	/** A landing page as a short path: no query, no host, at most 100 characters. */
	public static function clean_path( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$path = preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $value ) ? (string) parse_url( $value, PHP_URL_PATH ) : (string) strtok( $value, '?#' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$path = '/' . ltrim( rawurldecode( $path ), '/' );
		return substr( strtolower( $path ), 0, 100 );
	}

	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'print_touch_capture' ), 99 );
		// Classic checkout, after WooCommerce saved its own attribution (priority 10).
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'capture' ), 20 );
		// Checkout block (Store API).
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture' ), 20 );
		// Store the Medium on new orders, so the orders list can filter by it.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'store_medium' ), 30 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'store_medium' ), 30 );
		add_action( self::MEDIUM_HOOK, array( __CLASS__, 'backfill_mediums' ) );
		add_action( self::MEDIUM_HOURLY, array( __CLASS__, 'backfill_hourly' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule_backfill' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'refund_changed' ), 20, 2 );
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'refund_changed' ), 20, 2 );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 30 );
			add_action( 'admin_init', array( __CLASS__, 'register_column' ) );
			// Medium filter in the orders list (HPOS and the classic posts list).
			add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'medium_dropdown' ), 20 );
			add_action( 'restrict_manage_posts', array( __CLASS__, 'medium_dropdown_posts' ), 20 );
			add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'filter_hpos_query' ) );
			add_action( 'pre_get_posts', array( __CLASS__, 'filter_posts_query' ) );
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

	/**
	 * Where the order came from: the first attribution, and a later different one.
	 *
	 * The first known visit always wins. Its sources, in order: a subscription
	 * renewal follows its first order; a manual order is manual; our own
	 * first and last visit saved at checkout; the buyer's original and latest
	 * source in HubSpot; WooCommerce's own origin data. A Google Ads click ID
	 * (90-day cookie or another plugin) counts as a visit before the last one.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $depth Guard for renewals.
	 * @return array array( 'first' => array( 'c', 't' ), 'second' => array( 'c', 't' )|null, 'via' => string, 'parent' => WC_Order|null )
	 */
	public static function attribution( WC_Order $order, $depth = 0 ) {
		$type  = (string) $order->get_meta( self::WC_PREFIX . 'source_type' );
		$saved = (string) $order->get_meta( self::META_CHANNEL );
		$via   = 'none';
		$steps = array();
		if ( '' !== $saved && isset( self::channels()[ $saved ] ) ) {
			$via   = 'saved';
			$first = json_decode( (string) $order->get_meta( self::META_FIRST ), true );
			$last  = json_decode( (string) $order->get_meta( self::META_TOUCH ), true );
			if ( is_array( $first ) && $first ) {
				$steps[] = array( 'c' => self::classify( $first ), 't' => $first );
			}
			if ( is_array( $last ) && $last ) {
				$steps[] = array( 'c' => self::classify( $last ), 't' => $last );
			}
			if ( ! $steps ) {
				$steps[] = array( 'c' => $saved, 't' => array() );
			}
		} elseif ( 'admin' === $type || 'admin' === $order->get_created_via() ) {
			return array( 'first' => array( 'c' => 'manual', 't' => array() ), 'second' => null, 'via' => 'manual', 'parent' => null );
		} else {
			$parent = $depth < 2 ? self::renewal_parent( $order ) : null;
			if ( $parent ) {
				// A renewal is charged on a schedule, not caused by a visit.
				$a           = self::attribution( $parent, $depth + 1 );
				$a['via']    = 'renewal';
				$a['parent'] = $parent;
				// The visit that paid this renewal (an email reminder, an ad) is its second attribution.
				$own = self::touch_from_woocommerce( $order );
				$oc  = $own ? self::classify( $own ) : '';
				if ( '' !== $oc && ! in_array( $oc, array( 'direct', 'unknown', $a['first']['c'] ), true ) ) {
					$a['second'] = array( 'c' => $oc, 't' => $own );
				}
				return $a;
			}
			$wc = self::touch_from_woocommerce( $order );
			$hs = self::hubspot_result( $order );
			if ( $hs ) {
				$via     = 'hubspot';
				$steps[] = array( 'c' => $hs['c'], 't' => self::hubspot_touch( $hs['c'], (string) ( $hs['s'] ?? '' ), $wc, (string) ( $hs['m'] ?? '' ) ) );
				if ( ! empty( $hs['c2'] ) && isset( self::channels()[ $hs['c2'] ] ) ) {
					$steps[] = array( 'c' => $hs['c2'], 't' => self::hubspot_touch( $hs['c2'], (string) ( $hs['s2'] ?? '' ), $wc, (string) ( $hs['m2'] ?? '' ) ) );
				}
			} elseif ( $wc ) {
				$via     = 'woocommerce';
				$steps[] = array( 'c' => self::classify( $wc ), 't' => $wc );
			} elseif ( 'typein' === $type ) {
				$via     = 'woocommerce';
				$steps[] = array( 'c' => 'direct', 't' => array() );
			}
		}
		$steps = self::with_click( $steps, self::has_ads_click( $order ) );
		if ( ! $steps ) {
			return array( 'first' => array( 'c' => 'unknown', 't' => array() ), 'second' => null, 'via' => $via, 'parent' => null );
		}
		$first  = $steps[0];
		$second = null;
		for ( $i = count( $steps ) - 1; $i > 0; $i-- ) {
			if ( $steps[ $i ]['c'] !== $first['c'] ) {
				$second = $steps[ $i ];
				break;
			}
		}
		return array( 'first' => $first, 'second' => $second, 'via' => $via, 'parent' => null );
	}

	/**
	 * Put a Google Ads click among the visits. The click cookie lasts 90 days,
	 * so the ad visit came before the last visit; an unpaid last visit does not
	 * hide it. Pure function, easy to test.
	 *
	 * @param array $steps Visits, oldest first, each array( 'c', 't' ).
	 * @param bool  $click A Google Ads click ID is on the order.
	 * @return array
	 */
	public static function with_click( array $steps, $click ) {
		if ( ! $click ) {
			return $steps;
		}
		foreach ( $steps as $step ) {
			if ( in_array( $step['c'], array( 'google_ads', 'microsoft_ads' ), true ) ) {
				return $steps;
			}
		}
		$ad = array( 'c' => 'google_ads', 't' => array() );
		if ( ! $steps ) {
			return array( $ad );
		}
		$last = count( $steps ) - 1;
		if ( ! in_array( $steps[ $last ]['c'], self::ADS_OVERRIDES, true ) ) {
			return $steps;
		}
		array_splice( $steps, $last, 0, array( $ad ) );
		return $steps;
	}

	/** Touch for a HubSpot source: its name, or WooCommerce's details when both agree on the channel. */
	private static function hubspot_touch( $channel, $source, array $wc, $campaign = '' ) {
		if ( 'email' === $channel ) {
			return self::email_touch( $source, $campaign, $wc );
		}
		if ( 'organic_search' === $channel ) {
			// 1.4.5 kept HubSpot's search keyword here ("Unknown keywords (SSL)"); only an engine is a source.
			$source = self::search_engine( $source );
		}
		if ( '' !== $source ) {
			return array( 'source' => $source );
		}
		return ( $wc && self::classify( $wc ) === $channel ) ? $wc : array();
	}

	/**
	 * Touch for an email visit HubSpot reported. HubSpot names the email campaign,
	 * not the tool that sent it, so the tool comes from the name itself when it says,
	 * from this order's own email visit, from other orders of the same campaign,
	 * or from the tool that sends this site's emails most often.
	 */
	private static function email_touch( $source, $campaign, array $wc ) {
		$source   = trim( (string) $source );
		$campaign = trim( (string) $campaign );
		if ( '' !== $source && '' === self::known_source( $source ) && '' === $campaign ) {
			$campaign = $source; // 1.4.4 kept the campaign name as the source.
			$source   = '';
		}
		$campaign = self::fix_escapes( $campaign );
		if ( $wc && 'email' === self::classify( $wc ) && ! empty( $wc['source'] ) ) {
			return $wc;
		}
		$tool = '' !== $source ? $source : self::known_source( $campaign );
		if ( '' === $tool ) {
			$tool = self::email_tool( $campaign );
		}
		return array_filter( array( 'source' => $tool, 'medium' => 'email', 'campaign' => $campaign ) );
	}

	/** Our name for a value when it names a known place or tool, or ''. */
	public static function known_source( $value ) {
		$name = self::pretty_source( $value );
		return in_array( $name, self::SOURCE_NAMES, true ) ? $name : '';
	}

	/** Search engine named in a value ("google", "www.bing.com"), or '' (a keyword such as "Unknown keywords (SSL)" names none). */
	public static function search_engine( $value ) {
		$name = self::known_source( $value );
		return in_array( $name, array( 'Google', 'Bing', 'Yahoo', 'DuckDuckGo', 'Ecosia', 'Baidu', 'Yandex', 'Brave', 'Startpage', 'Qwant', 'AOL', 'Naver' ), true ) ? $name : '';
	}

	/** Undo "u2709ufe0f" left where a stored text lost its backslashes (emoji and symbols only). Pure function. */
	public static function fix_escapes( $text ) {
		return (string) preg_replace_callback(
			'/u(d[89ab][0-9a-f]{2})u(d[c-f][0-9a-f]{2})|u([2-9a-f][0-9a-f]{3})(?![0-9a-tv-z])|u(fe0f|200d)/i',
			function ( $m ) {
				$hex = '' !== $m[1] ? '\u' . $m[1] . '\u' . $m[2] : '\u' . ( '' !== ( $m[3] ?? '' ) ? $m[3] : $m[4] );
				$out = json_decode( '"' . $hex . '"' );
				return is_string( $out ) ? $out : $m[0];
			},
			$text
		);
	}

	/**
	 * The tool that sent an email campaign, from the UTM tags WooCommerce saved on this site's orders:
	 * the source most used with that campaign, else the source most used with medium email. Cached for a day.
	 */
	public static function email_tool( $campaign ) {
		static $memo = array();
		$key = strtolower( trim( (string) $campaign ) );
		if ( isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		$cache = 'awd_ls_email_tool_' . md5( $key );
		$found = get_transient( $cache );
		if ( false === $found ) {
			$found = '';
			foreach ( array_filter( array( '' !== $key ? $key : null, '' ) , 'is_string' ) as $match ) {
				$found = self::most_used_email_source( $match );
				if ( '' !== $found ) {
					break;
				}
			}
			set_transient( $cache, $found, DAY_IN_SECONDS );
		}
		$memo[ $key ] = self::known_source( $found ) ? self::known_source( $found ) : (string) $found;
		return $memo[ $key ];
	}

	/** Most used utm_source among this site's email orders, of one campaign when given. */
	private static function most_used_email_source( $campaign ) {
		global $wpdb;
		$src = self::WC_PREFIX . 'utm_source';
		if ( '' !== $campaign ) {
			$by  = self::WC_PREFIX . 'utm_campaign';
			$val = $campaign;
		} else {
			$by  = self::WC_PREFIX . 'utm_medium';
			$val = 'email';
		}
		if ( self::hpos() ) {
			$table = $wpdb->prefix . 'wc_orders_meta';
			$sql   = "SELECT s.meta_value AS v, COUNT(*) AS n FROM {$table} s JOIN {$table} b ON b.order_id = s.order_id AND b.meta_key = %s AND LOWER(b.meta_value) = %s WHERE s.meta_key = %s AND s.meta_value <> '' GROUP BY s.meta_value ORDER BY n DESC LIMIT 1";
		} else {
			$table = $wpdb->postmeta;
			$sql   = "SELECT s.meta_value AS v, COUNT(*) AS n FROM {$table} s JOIN {$table} b ON b.post_id = s.post_id AND b.meta_key = %s AND LOWER(b.meta_value) = %s WHERE s.meta_key = %s AND s.meta_value <> '' GROUP BY s.meta_value ORDER BY n DESC LIMIT 1";
		}
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $by, $val, $src ) ); // phpcs:ignore WordPress.DB
		return $row ? (string) $row->v : '';
	}

	/** The order's channel: its first attribution. */
	public static function channel_for( WC_Order $order ) {
		return self::attribution( $order )['first']['c'];
	}

	/** The touch behind the order's first attribution. */
	public static function touch_for( WC_Order $order ) {
		return self::attribution( $order )['first']['t'];
	}

	/** A later attribution that differs from the first, as array( 'c', 't' ), or null. */
	public static function second_for( WC_Order $order ) {
		return self::attribution( $order )['second'];
	}

	/**
	 * The first order of the subscription a renewal order belongs to, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order|null
	 */
	public static function renewal_parent( WC_Order $order ) {
		$sub_ids = array();
		if ( function_exists( 'wcs_order_contains_renewal' ) && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			if ( ! wcs_order_contains_renewal( $order ) ) {
				return null;
			}
			foreach ( (array) wcs_get_subscriptions_for_renewal_order( $order ) as $sub ) {
				if ( is_object( $sub ) && method_exists( $sub, 'get_parent_id' ) ) {
					$parent = wc_get_order( $sub->get_parent_id() );
					if ( $parent instanceof WC_Order && $parent->get_id() !== $order->get_id() ) {
						return $parent;
					}
				}
			}
			return null;
		}
		foreach ( (array) $order->get_meta( '_subscription_renewal', false ) as $m ) {
			$sub_ids[] = (int) ( is_object( $m ) && isset( $m->value ) ? $m->value : $m );
		}
		foreach ( array_filter( $sub_ids ) as $sub_id ) {
			$sub    = wc_get_order( $sub_id );
			$parent = $sub ? wc_get_order( $sub->get_parent_id() ) : null;
			if ( $parent instanceof WC_Order && $parent->get_id() !== $order->get_id() ) {
				return $parent;
			}
		}
		return null;
	}

	/** HubSpot's channel and source saved on an older order, or null. */
	public static function hubspot_result( WC_Order $order ) {
		$hs = json_decode( (string) $order->get_meta( self::META_HUBSPOT ), true );
		return ( is_array( $hs ) && ! empty( $hs['c'] ) && isset( self::channels()[ $hs['c'] ] ) ) ? $hs : null;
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
		$a       = self::attribution( $order );
		$channel = $a['first']['c'];
		$touch   = $a['first']['t'];
		$gclid   = self::has_ads_click( $order ) || in_array( $touch['click'] ?? '', array( 'gclid', 'gbraid', 'wbraid' ), true );
		$rows    = array(
			'Source'       => $touch['source'] ?? '',
			'Medium'       => $touch['medium'] ?? '',
			'Campaign'     => $touch['campaign'] ?? '',
			'Keyword'      => $touch['term'] ?? '',
			'Referrer'     => $touch['ref'] ?? '',
			'Landing page' => self::page_with_title( '' !== (string) ( $touch['lp'] ?? '' ) ? (string) $touch['lp'] : self::landing_page( $order ) ),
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
		if ( $a['second'] ) {
			echo '<tr><td style="color:#646970;padding:1px 6px 1px 0;vertical-align:top">Second attribution</td><td>' . esc_html( self::name( $a['second']['c'], $a['second']['t'] ) ) . '</td></tr>';
		}
		echo '<tr><td style="color:#646970;padding:1px 6px 1px 0">Google Ads click</td><td>' . ( $gclid ? 'Yes' : 'No' ) . '</td></tr>';
		echo '</table>';
		if ( 'renewal' === $a['via'] && $a['parent'] ) {
			echo '<p class="description">' . esc_html( sprintf( 'Subscription renewal: source taken from the first order, #%s.', $a['parent']->get_order_number() ) ) . '</p>';
		} elseif ( 'hubspot' === $a['via'] ) {
			echo '<p class="description">Worked out from the buyer\'s original source in HubSpot.</p>';
		} elseif ( 'woocommerce' === $a['via'] && 'unknown' !== $channel ) {
			echo '<p class="description">Worked out from WooCommerce\'s own origin data.</p>';
		}
	}

	public static function register_column() {
		$screen = self::order_screen();
		// Our result takes the place of WooCommerce's Origin column (same name), rather than a second column.
		$add    = function ( $columns ) {
			$out = array();
			foreach ( $columns as $key => $label ) {
				if ( 'origin' === $key ) {
					$out['awd_channel'] = 'Origin';
					continue;
				}
				$out[ $key ] = $label;
				if ( 'order_total' === $key && ! isset( $columns['origin'] ) ) {
					$out['awd_channel'] = 'Origin';
				}
			}
			if ( ! isset( $out['awd_channel'] ) ) {
				$out['awd_channel'] = 'Origin';
			}
			return $out;
		};
		// After WooCommerce adds its Origin column (priority 10).
		add_filter( "manage_{$screen}_columns", $add, 20 );
		add_filter( "manage_edit-{$screen}_columns", $add, 20 );
		$show = function ( $column, $order_or_id ) {
			if ( 'awd_channel' !== $column ) {
				return;
			}
			$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
			if ( $order ) {
				$d = self::describe( $order );
				$label = self::source_label( $d );
				if ( (string) $order->get_meta( self::META_MEDIUM ) !== self::medium_key( $d['channel'] ) || (string) $order->get_meta( self::META_SOURCE ) !== $label ) {
					self::store_medium( $order, $d['channel'], false, $label );
				}
				echo esc_html( $d['medium'] . ( '' !== $d['source'] ? ': ' . $d['source'] : '' ) );
				if ( '' !== $d['landing'] ) {
					echo '<br><small style="color:#646970">' . esc_html( self::landing_label( $d['landing'] ) ) . '</small>';
				}
				if ( '' !== $d['second'] ) {
					echo '<br><small style="color:#646970">' . esc_html( 'Second attribution: ' . $d['second'] ) . '</small>';
				}
			}
		};
		add_action( "manage_{$screen}_custom_column", $show, 10, 2 );
		add_action( "manage_{$screen}_posts_custom_column", $show, 10, 2 );
	}

	/* ------------------------------------------------------------------ *
	 * Medium filter in the orders list
	 * ------------------------------------------------------------------ */

	/**
	 * Save the order's Medium for the list filter.
	 *
	 * Written straight to the meta table, so the order is not saved again:
	 * no order hooks run, date_modified stays, and CRMs do not sync it again.
	 *
	 * @param WC_Order|int $order   Order or ID.
	 * @param string|null  $channel Channel key, worked out when null.
	 * @param bool         $stamp   Mark the order as sorted for this version (false: only fix the Medium, the background run still checks it).
	 * @param string|null  $source  Source name shown after the Medium, worked out when null.
	 */
	public static function store_medium( $order, $channel = null, $stamp = true, $source = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		if ( null === $channel || null === $source ) {
			$d       = self::describe( $order );
			$channel = null === $channel ? $d['channel'] : $channel;
			$source  = null === $source ? self::source_label( $d ) : $source;
		}
		$values = array(
			self::META_MEDIUM => self::medium_key( $channel ),
			self::META_SOURCE => (string) $source,
		);
		if ( $stamp ) {
			$values[ self::META_MEDIUM_V ] = self::medium_stamp();
		}
		self::write_meta( $order, $values );
	}

	/** Version mark of the stored Medium; changes when the plugin or the HubSpot connection does, so orders are sorted again. */
	public static function medium_stamp() {
		return AWD_LEAD_SIGNAL_VERSION . ( class_exists( 'AWD_Lead_Signal_HubSpot' ) && AWD_Lead_Signal_HubSpot::enabled() ? '+hs' : '' );
	}

	/** Write meta rows straight to the table, without saving the order. */
	private static function write_meta( WC_Order $order, array $values ) {
		self::write_meta_id( $order->get_id(), $values );
	}

	private static function write_meta_id( $id, array $values ) {
		$id = (int) $id;
		if ( self::hpos() ) {
			global $wpdb;
			$table = $wpdb->prefix . 'wc_orders_meta';
			foreach ( $values as $key => $value ) {
				$wpdb->delete( $table, array( 'order_id' => $id, 'meta_key' => $key ) ); // phpcs:ignore WordPress.DB
				$wpdb->insert( $table, array( 'order_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) ); // phpcs:ignore WordPress.DB
			}
		} else {
			foreach ( $values as $key => $value ) {
				update_post_meta( $id, $key, wp_slash( $value ) ); // update_post_meta strips one level of backslashes.
			}
		}
		// Drop the cached copy so the next read sees the new meta.
		if ( function_exists( 'wc_get_container' ) && class_exists( '\\Automattic\\WooCommerce\\Caches\\OrderCache' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	private static function hpos() {
		return class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/** Sort older orders in the background once per plugin version, and check hourly for missed ones. */
	public static function schedule_backfill() {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		// 1.4.3 kept its hourly run on the main hook; it now has its own.
		if ( function_exists( 'as_unschedule_all_actions' ) && as_has_scheduled_action( self::MEDIUM_HOOK, array( 'recurring' => 1 ), 'awd-lead-signal' ) ) {
			as_unschedule_all_actions( self::MEDIUM_HOOK, array( 'recurring' => 1 ), 'awd-lead-signal' );
		}
		if ( get_option( self::MEDIUM_OPTION ) !== self::medium_stamp() && ! as_has_scheduled_action( self::MEDIUM_HOOK, null, 'awd-lead-signal' ) ) {
			as_enqueue_async_action( self::MEDIUM_HOOK, array(), 'awd-lead-signal' );
		}
		if ( function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( self::MEDIUM_HOURLY, null, 'awd-lead-signal' ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::MEDIUM_HOURLY, array(), 'awd-lead-signal' );
		}
	}

	/**
	 * IDs of orders whose Medium is missing or from another version, newest first.
	 * Plain SQL: wc_get_orders() ignores meta queries on the classic posts storage.
	 *
	 * @param string $stamp  Current version mark.
	 * @param int    $before Only orders with a lower ID (0: from the newest).
	 * @param int    $limit  Batch size.
	 * @return int[]
	 */
	public static function unsorted_ids( $stamp, $before, $limit ) {
		global $wpdb;
		$before = (int) $before;
		if ( self::hpos() ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$meta   = $wpdb->prefix . 'wc_orders_meta';
			$sql    = "SELECT o.id FROM {$orders} o LEFT JOIN {$meta} m ON m.order_id = o.id AND m.meta_key = %s
				WHERE o.type = 'shop_order' AND o.status NOT IN ('trash','auto-draft','draft','checkout-draft')
				AND ( m.meta_value IS NULL OR m.meta_value <> %s )" . ( $before > 0 ? ' AND o.id < %d' : '' ) . '
				ORDER BY o.id DESC LIMIT %d';
		} else {
			$sql = "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'shop_order' AND p.post_status NOT IN ('trash','auto-draft','draft','checkout-draft')
				AND ( m.meta_value IS NULL OR m.meta_value <> %s )" . ( $before > 0 ? ' AND p.ID < %d' : '' ) . '
				ORDER BY p.ID DESC LIMIT %d';
		}
		$args = $before > 0 ? array( self::META_MEDIUM_V, $stamp, $before, (int) $limit ) : array( self::META_MEDIUM_V, $stamp, (int) $limit );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * One batch of orders whose Medium is missing or from another version.
	 * Walks down by order ID, so every run moves on and the chain always ends.
	 *
	 * @param int $before Lower than this order ID (0: start from the newest).
	 */
	public static function backfill_mediums( $before = 0 ) {
		$before  = (int) $before > 1 ? (int) $before : 0; // 1 was 1.4.3's hourly flag.
		$stamp   = self::medium_stamp();
		$hubspot = class_exists( 'AWD_Lead_Signal_HubSpot' ) && AWD_Lead_Signal_HubSpot::enabled();
		$batch   = $hubspot ? 25 : 200;
		$ids     = self::unsorted_ids( $stamp, $before, $batch );
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order ) {
				if ( $hubspot && ! self::ask_hubspot( $order ) ) {
					// HubSpot could not answer: stop here, the hourly run starts again.
					return;
				}
				self::store_medium( $order );
			} else {
				// Not an order WooCommerce can load: mark it so it is not picked again.
				self::write_meta_id( $id, array( self::META_MEDIUM_V => $stamp ) );
			}
		}
		if ( count( $ids ) >= $batch ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::MEDIUM_HOOK, array( 'before' => min( $ids ) ), 'awd-lead-signal' );
			}
		} else {
			update_option( self::MEDIUM_OPTION, $stamp, false );
		}
	}

	/** Hourly: one batch from the newest, for orders saved without a Medium. */
	public static function backfill_hourly() {
		if ( get_option( self::MEDIUM_OPTION ) !== self::medium_stamp() ) {
			return; // The full run is still going.
		}
		$stamp   = self::medium_stamp();
		$hubspot = class_exists( 'AWD_Lead_Signal_HubSpot' ) && AWD_Lead_Signal_HubSpot::enabled();
		foreach ( self::unsorted_ids( $stamp, 0, $hubspot ? 25 : 200 ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order ) {
				self::write_meta_id( $id, array( self::META_MEDIUM_V => $stamp ) );
				continue;
			}
			if ( $hubspot && ! self::ask_hubspot( $order ) ) {
				return;
			}
			self::store_medium( $order );
		}
	}

	/**
	 * Ask HubSpot for an older order's source, once per order.
	 * Orders Lead Signal tracked itself, and manual orders, are skipped.
	 *
	 * @return bool False when HubSpot could not answer.
	 */
	private static function ask_hubspot( WC_Order $order ) {
		$known = json_decode( (string) $order->get_meta( self::META_HUBSPOT ), true );
		if ( '' !== (string) $order->get_meta( self::META_CHANNEL ) || ( is_array( $known ) && ! self::ask_again( $known, '' === self::landing_page( $order, false ) ) ) ) {
			return true; // Our own data, or already asked.
		}
		if ( 'admin' === $order->get_created_via() || 'admin' === (string) $order->get_meta( self::WC_PREFIX . 'source_type' ) ) {
			return true;
		}
		if ( self::renewal_parent( $order ) ) {
			return true; // Renewals take the first order's source.
		}
		$contact = AWD_Lead_Signal_HubSpot::contact( $order->get_billing_email() );
		if ( is_wp_error( $contact ) ) {
			return false;
		}
		usleep( 250000 ); // HubSpot allows a few searches a second.
		$created = $order->get_date_created();
		$result  = is_array( $contact ) ? AWD_Lead_Signal_HubSpot::result( $contact, $created ? $created->getTimestamp() : time() ) : null;
		$value   = wp_json_encode(
			array(
				'v'  => 5,
				'c'  => $result['c'] ?? '',
				's'  => $result['s'] ?? '',
				'm'  => $result['m'] ?? '',
				'c2' => $result['c2'] ?? '',
				's2' => $result['s2'] ?? '',
				'm2' => $result['m2'] ?? '',
				'u'  => is_array( $contact ) ? self::clean_path( (string) ( $contact['hs_analytics_first_url'] ?? '' ) ) : '',
				't'  => time(),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		self::write_meta( $order, array( self::META_HUBSPOT => $value ) );
		// The loaded order must see it too, so its Medium is worked out from HubSpot.
		$order->add_meta_data( self::META_HUBSPOT, $value, true );
		return true;
	}

	/**
	 * Whether a stored HubSpot answer should be asked again: answers before 1.4.4 had no version,
	 * 1.4.4 email answers lacked the campaign, and 1.4.4 and 1.4.5 organic search answers
	 * kept the search keyword in place of the search engine.
	 */
	public static function ask_again( array $known, $needs_landing = false ) {
		$v = (int) ( $known['v'] ?? 0 );
		if ( $v >= 5 ) {
			return false;
		}
		// Before 1.4.7 HubSpot's first page was not kept; Direct orders with no other landing page need it.
		if ( $needs_landing && ! array_key_exists( 'u', $known ) && in_array( 'direct', array( (string) ( $known['c'] ?? '' ), (string) ( $known['c2'] ?? '' ) ), true ) ) {
			return true;
		}
		if ( 4 === $v ) {
			return false;
		}
		if ( $v < 2 ) {
			return true;
		}
		foreach ( array( '' , '2' ) as $n ) {
			$c = (string) ( $known[ 'c' . $n ] ?? '' );
			$s = (string) ( $known[ 's' . $n ] ?? '' );
			if ( 2 === $v && 'email' === $c ) {
				return true;
			}
			if ( 'organic_search' === $c && '' !== $s && '' === self::search_engine( $s ) ) {
				return true;
			}
		}
		return false;
	}

	/** Chosen Medium from the list URL, or ''. */
	private static function chosen_medium() {
		$value = isset( $_GET[ self::MEDIUM_PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::MEDIUM_PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::mediums()[ $value ] ) ? $value : '';
	}

	/** The dropdown (HPOS orders list). */
	public static function medium_dropdown( $order_type = 'shop_order' ) {
		if ( 'shop_order' !== $order_type ) {
			return;
		}
		$chosen = self::chosen_medium();
		echo '<select name="' . esc_attr( self::MEDIUM_PARAM ) . '" id="awd-medium-filter">';
		echo '<option value="">' . esc_html__( 'All mediums', 'awd-lead-signal' ) . '</option>';
		foreach ( self::mediums() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $chosen, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/** The dropdown (classic posts orders list). */
	public static function medium_dropdown_posts( $post_type = '' ) {
		if ( 'shop_order' === $post_type ) {
			self::medium_dropdown( 'shop_order' );
		}
	}

	/** Meta query for the chosen Medium. */
	private static function medium_clause( $medium ) {
		return array( 'key' => self::META_MEDIUM, 'value' => $medium, 'compare' => '=' );
	}

	public static function filter_hpos_query( $args ) {
		$medium = self::chosen_medium();
		if ( '' !== $medium ) {
			$args['meta_query']   = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery
			$args['meta_query'][] = self::medium_clause( $medium );
		}
		return $args;
	}

	public static function filter_posts_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) ) {
			return;
		}
		$medium = self::chosen_medium();
		if ( '' === $medium ) {
			return;
		}
		$meta   = $query->get( 'meta_query' );
		$meta   = is_array( $meta ) ? $meta : array();
		$meta[] = self::medium_clause( $medium );
		$query->set( 'meta_query', $meta );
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
		$key    = 'awd_ls_orders_' . md5( self::medium_stamp() . '|' . get_option( self::MEDIUM_OPTION ) . '|' . $month );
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
				$source = self::source_label( $d );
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
	/**
	 * A refund was made or deleted: mark its order as changed, so AWD Ads finds
	 * it in its next "since" read. Nothing happens on sites where AWD Ads does
	 * not upload orders.
	 *
	 * @param int $order_id  Order ID (woocommerce_order_refunded) or refund ID (woocommerce_refund_deleted).
	 * @param int $second_id Refund ID (woocommerce_order_refunded) or order ID (woocommerce_refund_deleted).
	 */
	public static function refund_changed( $order_id, $second_id = 0 ) {
		if ( ! self::uploads_enabled() ) {
			return;
		}
		$order = wc_get_order( 'woocommerce_refund_deleted' === current_filter() ? $second_id : $order_id );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_date_paid() ) {
			return;
		}
		$order->set_date_modified( time() );
		$order->save();
	}

	/**
	 * What AWD Ads should tell Google Ads about a paid order that was refunded
	 * or cancelled, or null when nothing changed. Pure function, easy to test.
	 *
	 * A full refund (or a paid order cancelled) is a retraction: the conversion
	 * is taken back. A part refund is a restatement: the conversion keeps its
	 * order ID and its value becomes what is left.
	 *
	 * @param string $status  Order status, without "wc-".
	 * @param float  $total   Order total.
	 * @param array  $refunds Refunds, each array( 'id' => int, 'amount' => float, 'time' => int ).
	 * @return array|null array( 'type', 'refunded', 'remaining_value', 'adjusted_at', 'refunds' )
	 */
	public static function adjustment( $status, $total, array $refunds ) {
		$refunded = 0.0;
		$last     = 0;
		$list     = array();
		foreach ( $refunds as $r ) {
			$amount    = round( abs( (float) $r['amount'] ), 2 );
			$refunded += $amount;
			$last      = max( $last, (int) $r['time'] );
			$list[]    = array(
				'refund_id' => (int) $r['id'],
				'amount'    => $amount,
				'time'      => $r['time'] ? gmdate( 'Y-m-d H:i:s', (int) $r['time'] ) : '',
			);
		}
		$refunded  = round( $refunded, 2 );
		$remaining = round( max( 0, (float) $total - $refunded ), 2 );
		$gone      = in_array( $status, array( 'refunded', 'cancelled' ), true ) || ( $refunded > 0 && $remaining <= 0 );
		if ( ! $gone && $refunded <= 0 ) {
			return null;
		}
		usort(
			$list,
			function ( $a, $b ) {
				return strcmp( $a['time'], $b['time'] );
			}
		);
		return array(
			'type'            => $gone ? 'retraction' : 'restatement',
			'refunded'        => $refunded,
			'remaining_value' => $gone ? 0.0 : $remaining,
			'adjusted_at'     => $last ? gmdate( 'Y-m-d H:i:s', $last ) : '',
			'refunds'         => $list,
		);
	}

	/** The refunds of an order in the shape adjustment() takes. */
	public static function refund_rows( WC_Order $order ) {
		$rows = array();
		foreach ( $order->get_refunds() as $refund ) {
			$created = $refund->get_date_created();
			$rows[]  = array(
				'id'     => $refund->get_id(),
				'amount' => (float) $refund->get_amount(),
				'time'   => $created ? $created->getTimestamp() : 0,
			);
		}
		return $rows;
	}

	public static function uploads_enabled() {
		return AWD_Lead_Signal_Settings::order_sales();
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
				'landing_page'    => $d['landing'],
				'conversion_time' => $paid->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:sP' ),
				'value'           => round( (float) $order->get_total() - $refunded, 2 ),
				'total'           => (float) $order->get_total(),
				'refunded'        => $refunded,
				'currency'        => $order->get_currency(),
				'updated'         => $order->get_date_modified() ? gmdate( 'Y-m-d H:i:s', $order->get_date_modified()->getTimestamp() ) : '',
			);
			// Refunds and cancellations, for Google Ads conversion adjustments (same order_id).
			$adjust = self::adjustment( $order->get_status(), (float) $order->get_total(), $refunded > 0 ? self::refund_rows( $order ) : array() );
			if ( $adjust ) {
				$row['adjustment'] = $adjust;
			}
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
