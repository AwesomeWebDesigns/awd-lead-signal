<?php
/**
 * Closed sales for AWD Ads.
 *
 * Someone at the client marks a Gravity Forms lead as a closed sale, with its
 * value and date, in a box on the entry's page. Only those sales are exposed,
 * through an authenticated REST endpoint, so AWD Ads can upload them to Google
 * Ads as offline conversions. No Google Ads credentials live in this plugin:
 * AWD Ads pulls the sales and does the upload.
 *
 * Entry meta:
 *   awd_sale_value     Sale value (number, may be empty: Google then uses the conversion action's default value).
 *   awd_sale_currency  ISO 4217 code, for example CAD.
 *   awd_sale_time      When the sale closed, UTC "Y-m-d H:i:s". Never before the lead, never in the future.
 *   awd_sale_updated   When the sale was last saved or changed, UTC "Y-m-d H:i:s". AWD Ads reads sales by this.
 *
 * One source of sales per site, so a sale is never uploaded twice:
 *   AWD_LEAD_SIGNAL_SALES_SOURCE 'lead_signal' (default): sales are marked here.
 *   AWD_LEAD_SIGNAL_SALES_SOURCE 'crm': sales come from the client's CRM (for
 *   example Pipedrive). The box is hidden and the endpoint returns no sales.
 *
 * Endpoint (only when AWD_LEAD_SIGNAL_ADS_KEY is set in wp-config.php, or for an
 * administrator signed in with an application password):
 *   GET /wp-json/awd-lead-signal/v1/sales?since=2026-12-01 00:00:00&page=1&per_page=100
 *   Header: X-AWD-Key: <AWD_LEAD_SIGNAL_ADS_KEY>
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

final class AWD_Lead_Signal_Sales {

	const META_VALUE    = 'awd_sale_value';
	const META_CURRENCY = 'awd_sale_currency';
	const META_TIME     = 'awd_sale_time';
	const META_UPDATED  = 'awd_sale_updated';
	const NONCE         = 'awd_lead_signal_sale_';
	const REST_NS       = 'awd-lead-signal/v1';
	const KEY_MIN       = 32;

	/** Where this site's sales come from: 'lead_signal' (marked on entries) or 'crm'. */
	public static function source() {
		$source = defined( 'AWD_LEAD_SIGNAL_SALES_SOURCE' ) ? strtolower( (string) AWD_LEAD_SIGNAL_SALES_SOURCE ) : 'lead_signal';
		return 'crm' === $source ? 'crm' : 'lead_signal';
	}

	public static function init() {
		add_filter( 'gform_entry_detail_meta_boxes', array( __CLASS__, 'meta_box' ), 10, 3 );
		add_filter( 'gform_entry_meta', array( __CLASS__, 'register_entry_meta' ), 11, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Saving and reading a sale (also usable from other code, for example
	 * a CRM integration that knows when a deal was won)
	 * ------------------------------------------------------------------ */

	/**
	 * Mark an entry as a closed sale.
	 *
	 * @param int          $entry_id Gravity Forms entry ID.
	 * @param float|string $value    Sale value; '' for none.
	 * @param string       $currency ISO 4217 code; '' for the Gravity Forms currency.
	 * @param string       $date     Sale date "Y-m-d" in the site's time zone; '' for now.
	 * @return array|WP_Error The saved sale.
	 */
	public static function mark( $entry_id, $value = '', $currency = '', $date = '' ) {
		$entry = GFAPI::get_entry( (int) $entry_id );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		$value = self::clean_value( $value );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		$currency = strtoupper( trim( (string) $currency ) );
		if ( '' === $currency ) {
			$currency = self::default_currency();
		}
		if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return new WP_Error( 'awd_sale_currency', 'Currency must be a three-letter code such as CAD.' );
		}
		$date = trim( (string) $date );
		if ( '' !== $date && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return new WP_Error( 'awd_sale_date', 'Sale date must look like 2026-12-11.' );
		}

		$before = self::get( $entry_id );
		// Keep the saved time when the date did not change, so a re-save does not move it.
		if ( $before && '' !== $date && $date === self::local_date( $before['time'] ) ) {
			$time = $before['time'];
		} else {
			$time = self::conversion_time( $date, (string) rgar( $entry, 'date_created' ), time(), wp_timezone() );
		}

		$sale = array(
			'value'    => $value,
			'currency' => $currency,
			'time'     => $time,
		);
		$changed = ! $before || (string) $before['value'] !== (string) $value || $before['currency'] !== $currency || $before['time'] !== $time;
		if ( ! $changed ) {
			return $before;
		}

		$form_id = (int) rgar( $entry, 'form_id' );
		gform_update_meta( $entry_id, self::META_VALUE, $value, $form_id );
		gform_update_meta( $entry_id, self::META_CURRENCY, $currency, $form_id );
		gform_update_meta( $entry_id, self::META_TIME, $time, $form_id );
		gform_update_meta( $entry_id, self::META_UPDATED, gmdate( 'Y-m-d H:i:s' ), $form_id );

		if ( class_exists( 'GFFormsModel' ) && method_exists( 'GFFormsModel', 'add_note' ) ) {
			$user = wp_get_current_user();
			GFFormsModel::add_note(
				$entry_id,
				(int) $user->ID,
				$user->ID ? $user->display_name : 'AWD Lead Signal',
				sprintf( 'Marked as a closed sale: %s, %s.', '' === $value ? 'no value' : $value . ' ' . $currency, self::local_date( $time ) )
			);
		}

		$sale = self::get( $entry_id );
		do_action( 'awd_lead_signal_sale_saved', (int) $entry_id, $sale );
		return $sale;
	}

	/** Remove the sale from an entry. Sales AWD Ads already uploaded stay in Google Ads. */
	public static function clear( $entry_id ) {
		if ( ! self::get( $entry_id ) ) {
			return false;
		}
		foreach ( array( self::META_VALUE, self::META_CURRENCY, self::META_TIME, self::META_UPDATED ) as $key ) {
			gform_delete_meta( (int) $entry_id, $key );
		}
		if ( class_exists( 'GFFormsModel' ) && method_exists( 'GFFormsModel', 'add_note' ) ) {
			$user = wp_get_current_user();
			GFFormsModel::add_note( (int) $entry_id, (int) $user->ID, $user->ID ? $user->display_name : 'AWD Lead Signal', 'No longer marked as a closed sale.' );
		}
		do_action( 'awd_lead_signal_sale_cleared', (int) $entry_id );
		return true;
	}

	/** The sale on an entry, or null when it is not marked as one. */
	public static function get( $entry_id ) {
		$time = (string) gform_get_meta( (int) $entry_id, self::META_TIME );
		if ( '' === $time ) {
			return null;
		}
		return array(
			'value'    => (string) gform_get_meta( (int) $entry_id, self::META_VALUE ),
			'currency' => (string) gform_get_meta( (int) $entry_id, self::META_CURRENCY ),
			'time'     => $time,
			'updated'  => (string) gform_get_meta( (int) $entry_id, self::META_UPDATED ),
		);
	}

	/**
	 * When the conversion happened, in UTC.
	 *
	 * A date in the past becomes 23:59 that day (site time zone), today or a
	 * future date becomes now. Google Ads rejects a conversion that is earlier
	 * than its click or in the future, so the result is kept between one minute
	 * after the lead came in and now.
	 *
	 * @param string       $date          "Y-m-d" in $tz, or '' for now.
	 * @param string       $entry_created Entry date_created, UTC "Y-m-d H:i:s".
	 * @param int          $now           Current Unix time.
	 * @param DateTimeZone $tz            Site time zone.
	 * @return string UTC "Y-m-d H:i:s".
	 */
	public static function conversion_time( $date, $entry_created, $now, DateTimeZone $tz ) {
		$ts    = $now;
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->format( 'Y-m-d' );
		if ( '' !== $date && $date < $today ) {
			$end = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' 23:59:00', $tz );
			if ( $end ) {
				$ts = $end->getTimestamp();
			}
		}
		$created = '' !== $entry_created ? strtotime( $entry_created . ' UTC' ) : false;
		if ( $created && $ts < $created + 60 ) {
			$ts = $created + 60;
		}
		$ts = min( $ts, $now );
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	private static function clean_value( $value ) {
		$value = trim( str_replace( array( '$', ',', ' ' ), '', (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! is_numeric( $value ) || (float) $value < 0 ) {
			return new WP_Error( 'awd_sale_value', 'Sale value must be a number, for example 1500 or 1500.50.' );
		}
		return (string) round( (float) $value, 2 );
	}

	private static function default_currency() {
		$currency = class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'get_currency' ) ? (string) GFCommon::get_currency() : '';
		return preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : 'CAD';
	}

	/** UTC "Y-m-d H:i:s" to "Y-m-d" in the site's time zone. */
	private static function local_date( $utc ) {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/** UTC "Y-m-d H:i:s" to Google Ads' format "Y-m-d H:i:s+hh:mm" in the site's time zone. */
	private static function google_time( $utc ) {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:sP' );
	}

	/* ------------------------------------------------------------------ *
	 * Box on the Gravity Forms entry page
	 * ------------------------------------------------------------------ */

	private static function can_edit() {
		return current_user_can( 'gravityforms_edit_entries' ) || current_user_can( 'manage_options' );
	}

	public static function meta_box( $meta_boxes, $entry, $form ) {
		if ( ! self::can_edit() || 'crm' === self::source() ) {
			return $meta_boxes;
		}
		$meta_boxes['awd_lead_signal_sale'] = array(
			'title'    => 'Closed sale (AWD Ads)',
			'callback' => array( __CLASS__, 'render_box' ),
			'context'  => 'side',
		);
		return $meta_boxes;
	}

	/** Saves on submit (the box sits inside Gravity Forms' entry form), then shows the current sale. */
	public static function render_box( $args ) {
		$entry    = rgar( $args, 'entry' );
		$entry_id = (int) rgar( $entry, 'id' );
		if ( ! $entry_id ) {
			return;
		}
		$message = '';
		$nonce   = isset( $_POST['awd_sale_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['awd_sale_nonce'] ) ) : '';
		if ( $nonce && wp_verify_nonce( $nonce, self::NONCE . $entry_id ) && self::can_edit() ) {
			if ( ! empty( $_POST['awd_sale_closed'] ) ) {
				$result = self::mark(
					$entry_id,
					isset( $_POST['awd_sale_value'] ) ? sanitize_text_field( wp_unslash( $_POST['awd_sale_value'] ) ) : '',
					isset( $_POST['awd_sale_currency'] ) ? sanitize_text_field( wp_unslash( $_POST['awd_sale_currency'] ) ) : '',
					isset( $_POST['awd_sale_date'] ) ? sanitize_text_field( wp_unslash( $_POST['awd_sale_date'] ) ) : ''
				);
				$message = is_wp_error( $result ) ? '<p style="color:#b32d2e">' . esc_html( $result->get_error_message() ) . '</p>' : '';
			} else {
				self::clear( $entry_id );
			}
		}

		$sale     = self::get( $entry_id );
		$value    = $sale ? $sale['value'] : '';
		$currency = $sale && $sale['currency'] ? $sale['currency'] : self::default_currency();
		$date     = $sale ? self::local_date( $sale['time'] ) : wp_date( 'Y-m-d' );
		$has_ids  = '' !== (string) gform_get_meta( $entry_id, 'awd_gclid' ) || '' !== (string) gform_get_meta( $entry_id, 'awd_gbraid' ) || '' !== (string) gform_get_meta( $entry_id, 'awd_wbraid' );

		echo $message; // phpcs:ignore WordPress.Security.EscapeOutput
		wp_nonce_field( self::NONCE . $entry_id, 'awd_sale_nonce', false );
		?>
		<p><label><input type="checkbox" name="awd_sale_closed" value="1" <?php checked( (bool) $sale ); ?>> This lead became a sale</label></p>
		<p>
			<label for="awd_sale_value">Value</label><br>
			<input type="text" inputmode="decimal" id="awd_sale_value" name="awd_sale_value" value="<?php echo esc_attr( $value ); ?>" style="width:110px" placeholder="1500">
			<input type="text" name="awd_sale_currency" value="<?php echo esc_attr( $currency ); ?>" maxlength="3" style="width:56px" aria-label="Currency">
		</p>
		<p>
			<label for="awd_sale_date">Sale date</label><br>
			<input type="date" id="awd_sale_date" name="awd_sale_date" value="<?php echo esc_attr( $date ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>">
		</p>
		<p><button type="submit" class="button" name="awd_sale_save" value="1">Save sale</button></p>
		<p class="description">
			<?php if ( $has_ids ) : ?>
				This lead came from a Google Ads click, so AWD Ads can report the sale to Google Ads.
			<?php else : ?>
				No Google Ads click ID on this lead. AWD Ads can still try to match it by the hashed email or phone.
			<?php endif; ?>
		</p>
		<?php
	}

	public static function register_entry_meta( $meta, $form_id ) {
		$meta[ self::META_VALUE ] = array(
			'label'             => 'Sale value',
			'is_numeric'        => true,
			'is_default_column' => false,
		);
		$meta[ self::META_TIME ]  = array(
			'label'             => 'Sale date (UTC)',
			'is_numeric'        => false,
			'is_default_column' => false,
		);
		$meta[ self::META_UPDATED ] = array(
			'label'             => 'Sale updated (UTC)',
			'is_numeric'        => false,
			'is_default_column' => false,
		);
		return $meta;
	}

	/* ------------------------------------------------------------------ *
	 * REST endpoint for AWD Ads
	 * ------------------------------------------------------------------ */

	/** Whether the shared key is set in wp-config.php and long enough. */
	public static function key_configured() {
		return defined( 'AWD_LEAD_SIGNAL_ADS_KEY' ) && strlen( (string) AWD_LEAD_SIGNAL_ADS_KEY ) >= self::KEY_MIN;
	}

	public static function routes() {
		register_rest_route(
			self::REST_NS,
			'/sales',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_sales' ),
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'args'                => array(
					'since'    => array(
						'type'        => 'string',
						'description' => 'Only sales saved or changed after this UTC time, "Y-m-d H:i:s".',
						'default'     => '',
					),
					'form_id'  => array(
						'type'    => 'integer',
						'default' => 0,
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
	}

	public static function rest_permission( WP_REST_Request $request ) {
		if ( self::key_configured() ) {
			$given = (string) $request->get_header( 'x_awd_key' );
			if ( '' !== $given && hash_equals( (string) AWD_LEAD_SIGNAL_ADS_KEY, $given ) ) {
				return true;
			}
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new WP_Error( 'awd_sales_forbidden', 'Not allowed.', array( 'status' => 401 ) );
	}

	public static function rest_sales( WP_REST_Request $request ) {
		if ( 'crm' === self::source() ) {
			// Sales come from the CRM on this site; returning none keeps AWD Ads from uploading a sale twice.
			return rest_ensure_response(
				array(
					'site'         => home_url( '/' ),
					'sales_source' => 'crm',
					'total'        => 0,
					'sales'        => array(),
				)
			);
		}
		$since = trim( (string) $request->get_param( 'since' ) );
		if ( '' === $since ) {
			$since = '1970-01-01 00:00:00';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $since ) ) {
			return new WP_Error( 'awd_sales_since', 'since must be a UTC time like 2026-12-01 00:00:00.', array( 'status' => 400 ) );
		}
		if ( 10 === strlen( $since ) ) {
			$since .= ' 00:00:00';
		}
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = (int) $request->get_param( 'page' );
		$form_id  = (int) $request->get_param( 'form_id' );

		$search = array(
			'status'        => 'active',
			'field_filters' => array(
				array(
					'key'      => self::META_UPDATED,
					'operator' => '>',
					'value'    => $since,
				),
			),
		);
		$sorting = array(
			'key'        => self::META_UPDATED,
			'direction'  => 'ASC',
			'is_numeric' => false,
		);
		$paging  = array(
			'offset'    => ( $page - 1 ) * $per_page,
			'page_size' => $per_page,
		);
		$total   = 0;
		$entries = GFAPI::get_entries( $form_id, $search, $sorting, $paging, $total );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}

		$forms = array();
		$sales = array();
		foreach ( $entries as $entry ) {
			$sale = self::get( $entry['id'] );
			if ( ! $sale ) {
				continue;
			}
			$fid = (int) $entry['form_id'];
			if ( ! isset( $forms[ $fid ] ) ) {
				$forms[ $fid ] = GFAPI::get_form( $fid );
			}
			$row = array(
				'entry_id'        => (string) $entry['id'],
				'order_id'        => 'awd-lead-' . $entry['id'],
				'form_id'         => $fid,
				'form_title'      => (string) rgar( $forms[ $fid ], 'title' ),
				'lead_time'       => self::google_time( (string) $entry['date_created'] ),
				'conversion_time' => self::google_time( $sale['time'] ),
				'value'           => '' === $sale['value'] ? null : (float) $sale['value'],
				'currency'        => $sale['currency'],
				'updated'         => $sale['updated'],
			);
			foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
				$id = (string) gform_get_meta( $entry['id'], 'awd_' . $key );
				if ( '' !== $id ) {
					$row[ $key ] = $id;
				}
			}
			// Hashed only. The plain email and phone never leave the site.
			$row     = array_merge( $row, $forms[ $fid ] ? AWD_Lead_Signal::hashed_identifiers( $forms[ $fid ], $entry ) : array() );
			$sales[] = $row;
		}

		return rest_ensure_response(
			array(
				'site'         => home_url( '/' ),
				'sales_source' => 'lead_signal',
				'timezone'     => wp_timezone_string(),
				'since'    => $since,
				'page'     => $page,
				'per_page' => $per_page,
				'total'    => (int) $total,
				'sales'    => $sales,
			)
		);
	}

	/** Entries marked as sales whose sale was saved in the last $days days. */
	public static function count_recent( $days = 90 ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return 0;
		}
		$search = array(
			'status'        => 'active',
			'field_filters' => array(
				array(
					'key'      => self::META_UPDATED,
					'operator' => '>',
					'value'    => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
				),
			),
		);
		return (int) GFAPI::count_entries( 0, $search );
	}
}
