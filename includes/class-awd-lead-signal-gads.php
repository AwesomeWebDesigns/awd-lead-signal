<?php
/**
 * Google Ads lead form webhook.
 *
 * Receives leads from a Google Ads lead form asset and saves each one as an
 * entry in a chosen Gravity Form. The form's notifications and add-on feeds
 * (ActiveCampaign and others) then run as if the visitor had used the website
 * form, so the same emails go out and the lead reaches the same lists.
 *
 * Google Ads setup: lead form asset > Lead delivery > Webhook integration.
 *   Webhook URL: https://example.com/wp-json/awd-lead-signal/v1/google-ads-lead
 *   Key: the key shown on the Lead Signal page.
 *
 * Multiple-choice answers fill checkbox, radio and select fields whose choices
 * match (e.g. "Kids"), so add-on feeds conditioned on those fields still work.
 *
 * Every entry is marked as coming from the Google Ads lead form:
 *   - Source URL "Google Ads lead form (external)"
 *   - an entry note with the campaign and lead IDs
 *   - entry meta: awd_gads_lead_id, awd_gads_campaign_id, awd_gads_campaign, awd_gads_form_id, awd_gclid
 *   - merge tag {gads_campaign} with the campaign name (names set on the Lead Signal page)
 *
 * Test leads (the "Send test data" button in Google Ads) create an entry
 * marked as a test, skip the add-on feeds and send every notification only to
 * the test recipient set on the Lead Signal page.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

final class AWD_Lead_Signal_GAds {

	const OPTION    = 'awd_lead_signal_gads';
	const NAMESPACE = 'awd-lead-signal/v1';
	const ROUTE     = '/google-ads-lead';
	const SOURCE    = 'Google Ads lead form (external)';

	/** Test recipient for the notifications of the request being processed. */
	private static $test_to = '';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_filter( 'gform_replace_merge_tags', array( __CLASS__, 'merge_tags' ), 10, 3 );
	}

	/** Settings: form_id, key, test_to. */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'form_id' => 0,
				'key'     => '',
				'test_to'   => '',
				'campaigns' => '',
			)
		);
	}

	/** Campaign name from the "ID = Name" list on the Lead Signal page. */
	public static function campaign_name( $id ) {
		$id = trim( (string) $id );
		if ( '' === $id ) {
			return '';
		}
		foreach ( preg_split( '/\r\n|\r|\n/', (string) self::settings()['campaigns'] ) as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) && $parts[0] === $id && '' !== $parts[1] ) {
				return $parts[1];
			}
		}
		return 'Campaign ID ' . $id;
	}

	/** {gads_campaign}: the Google Ads campaign of a lead form entry (empty for other entries). */
	public static function merge_tags( $text, $form, $entry ) {
		if ( false === strpos( (string) $text, '{gads_campaign}' ) ) {
			return $text;
		}
		$name = ( is_array( $entry ) && ! empty( $entry['id'] ) ) ? (string) gform_get_meta( $entry['id'], 'awd_gads_campaign' ) : '';
		return str_replace( '{gads_campaign}', $name, $text );
	}

	public static function url() {
		return rest_url( self::NAMESPACE . self::ROUTE );
	}

	public static function register_route() {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => '__return_true', // Checked with the shared key inside receive().
			)
		);
	}

	/**
	 * Google sends JSON: lead_id, form_id, campaign_id, adgroup_id, creative_id,
	 * gcl_id, google_key, is_test, user_column_data [{column_id, column_name, string_value}].
	 */
	public static function receive( WP_REST_Request $request ) {
		$s    = self::settings();
		$data = $request->get_json_params();

		if ( ! is_array( $data ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid JSON' ), 400 );
		}
		$key = isset( $data['google_key'] ) ? (string) $data['google_key'] : '';
		if ( '' === $s['key'] || '' === $key || ! hash_equals( (string) $s['key'], $key ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid key' ), 403 );
		}
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_REST_Response( array( 'error' => 'Gravity Forms is not active' ), 500 );
		}
		$form = $s['form_id'] ? GFAPI::get_form( (int) $s['form_id'] ) : false;
		if ( ! $form ) {
			return new WP_REST_Response( array( 'error' => 'No target form set' ), 500 );
		}

		$lead_id = isset( $data['lead_id'] ) ? sanitize_text_field( (string) $data['lead_id'] ) : '';
		$is_test = ! empty( $data['is_test'] );

		// Google retries until it gets a 200: never save the same real lead twice.
		if ( ! $is_test && '' !== $lead_id && self::lead_exists( $form['id'], $lead_id ) ) {
			return new WP_REST_Response( array( 'status' => 'duplicate' ), 200 );
		}

		$answers  = self::answers( $data );
		$campaign = self::campaign_name( isset( $data['campaign_id'] ) ? $data['campaign_id'] : '' );
		$entry    = self::build_entry( $form, $answers, $data, $is_test, $campaign );

		$entry_id = GFAPI::add_entry( $entry );
		if ( is_wp_error( $entry_id ) ) {
			return new WP_REST_Response( array( 'error' => $entry_id->get_error_message() ), 500 );
		}

		$meta = array(
			'awd_gads_lead_id'     => $lead_id,
			'awd_gads_campaign_id' => isset( $data['campaign_id'] ) ? (string) $data['campaign_id'] : '',
			'awd_gads_form_id'     => isset( $data['form_id'] ) ? (string) $data['form_id'] : '',
			'awd_gads_test'        => $is_test ? '1' : '',
			'awd_gads_campaign'    => $campaign,
		);
		if ( ! empty( $data['gcl_id'] ) && preg_match( '/^[A-Za-z0-9_\-]{10,200}$/', (string) $data['gcl_id'] ) ) {
			$meta['awd_gclid'] = (string) $data['gcl_id'];
		}
		foreach ( $meta as $k => $v ) {
			if ( '' !== $v ) {
				gform_update_meta( $entry_id, $k, $v, $form['id'] );
			}
		}

		GFAPI::add_note(
			$entry_id,
			0,
			'AWD Lead Signal',
			( $is_test ? 'TEST lead from the Google Ads lead form (Send test data). ' : 'Lead from the Google Ads lead form, not the website. ' )
				. 'Campaign: ' . ( $campaign ?: 'n/a' )
				. '. Lead ID: ' . ( $lead_id ?: 'n/a' ) . '.'
				. ( $answers ? "\n" . self::answers_text( $answers ) : '' ),
			'awd-lead-signal',
			$is_test ? 'warning' : 'success'
		);

		$entry = GFAPI::get_entry( $entry_id );
		self::run_submission_flow( $form, $entry, $is_test, $s );

		return new WP_REST_Response( array( 'status' => 'ok', 'entry_id' => (int) $entry_id ), 200 );
	}

	/** Answers as column_id => [label, value]. */
	private static function answers( $data ) {
		$out = array();
		foreach ( (array) ( $data['user_column_data'] ?? array() ) as $col ) {
			if ( ! is_array( $col ) ) {
				continue;
			}
			$id    = isset( $col['column_id'] ) ? strtoupper( sanitize_key( (string) $col['column_id'] ) ) : '';
			$label = isset( $col['column_name'] ) ? sanitize_text_field( (string) $col['column_name'] ) : $id;
			$value = isset( $col['string_value'] ) ? sanitize_textarea_field( (string) $col['string_value'] ) : '';
			if ( '' === $id || '' === $value ) {
				continue;
			}
			$label = $label ? $label : $id;
			if ( preg_match( '/^[A-Z0-9_]+$/', $label ) ) {
				// Google's test data and some fields send codes such as WHICH_PROGRAM_ARE_YOU_INTERESTED_IN.
				$label = ucfirst( strtolower( str_replace( '_', ' ', $label ) ) );
			}
			$out[ $id ] = array( $label, $value );
		}
		return $out;
	}

	private static function answers_text( $answers ) {
		$lines = array();
		foreach ( $answers as $a ) {
			$lines[] = $a[0] . ': ' . $a[1];
		}
		return implode( "\n", $lines );
	}

	private static function val( $answers, $ids ) {
		foreach ( (array) $ids as $id ) {
			if ( isset( $answers[ $id ] ) ) {
				return $answers[ $id ][1];
			}
		}
		return '';
	}

	/** Fill the target form's fields by type: name, email, phone, first paragraph field, a text field labelled Date. */
	private static function build_entry( $form, $answers, $data, $is_test, $campaign = '' ) {
		$first = self::val( $answers, 'FIRST_NAME' );
		$last  = self::val( $answers, 'LAST_NAME' );
		$full  = self::val( $answers, 'FULL_NAME' );
		if ( '' === $first && '' !== $full ) {
			$parts = preg_split( '/\s+/', trim( $full ), 2 );
			$first = $parts[0];
			$last  = isset( $parts[1] ) ? $parts[1] : '';
		}
		$email = sanitize_email( self::val( $answers, array( 'EMAIL', 'WORK_EMAIL' ) ) );
		$phone = self::val( $answers, array( 'PHONE_NUMBER', 'WORK_PHONE' ) );

		$message = ( $is_test ? '[TEST] ' : '' ) . 'Submitted through the Google Ads lead form (external, not the website).'
			. ( $campaign ? "\nCampaign: " . $campaign : '' );
		$other   = $answers;
		unset( $other['FIRST_NAME'], $other['LAST_NAME'], $other['FULL_NAME'], $other['EMAIL'], $other['WORK_EMAIL'], $other['PHONE_NUMBER'], $other['WORK_PHONE'] );
		if ( $other ) {
			$message .= "\n\n" . self::answers_text( $other );
		}

		$entry = array(
			'form_id'    => $form['id'],
			'source_url' => self::SOURCE,
			'ip'         => '',
			'user_agent' => 'Google Ads lead form webhook',
			'status'     => 'active',
		);

		$did_textarea = false;
		foreach ( $form['fields'] as $field ) {
			$type = $field->get_input_type();
			$fid  = (string) $field->id;
			if ( 'name' === $type && is_array( $field->inputs ) ) {
				foreach ( $field->inputs as $input ) {
					$suffix = substr( (string) $input['id'], strpos( (string) $input['id'], '.' ) + 1 );
					if ( '3' === $suffix ) {
						$entry[ $input['id'] ] = $first;
					} elseif ( '6' === $suffix ) {
						$entry[ $input['id'] ] = $last;
					}
				}
			} elseif ( 'name' === $type ) {
				$entry[ $fid ] = trim( $first . ' ' . $last );
			} elseif ( 'email' === $type && '' !== $email ) {
				$entry[ $fid ] = $email;
			} elseif ( 'phone' === $type && '' !== $phone ) {
				$entry[ $fid ] = $phone;
			} elseif ( 'textarea' === $type && ! $did_textarea ) {
				$entry[ $fid ] = $message;
				$did_textarea  = true;
			} elseif ( in_array( $type, array( 'checkbox', 'radio', 'select' ), true ) && is_array( $field->choices ) && $other ) {
				// Match answers to the field's choices, e.g. "Kids" to the "I'm inquiring for" checkbox.
				foreach ( $field->choices as $i => $choice ) {
					$text  = trim( (string) rgar( $choice, 'text' ) );
					$value = (string) rgar( $choice, 'value' );
					foreach ( $other as $a ) {
						if ( '' === $text || ! self::answer_matches( $a[1], $text ) ) {
							continue;
						}
						if ( 'checkbox' === $type && is_array( $field->inputs ) && isset( $field->inputs[ $i ] ) ) {
							$entry[ (string) $field->inputs[ $i ]['id'] ] = $value;
						} elseif ( 'checkbox' !== $type && ! isset( $entry[ $fid ] ) ) {
							$entry[ $fid ] = $value;
						}
					}
				}
			} elseif ( in_array( $type, array( 'text', 'hidden' ), true ) && preg_match( '/^date$/i', trim( (string) $field->label ) ) ) {
				$entry[ $fid ] = wp_date( 'Y-m-d' );
			} elseif ( in_array( $type, array( 'text', 'hidden' ), true ) && preg_match( '/source/i', (string) $field->label ) ) {
				$entry[ $fid ] = $is_test ? self::SOURCE . ' (test)' : self::SOURCE;
			}
		}
		return $entry;
	}

	/** An answer matches a choice when it equals it or names it as a whole word ("Adults (18+)" matches "Adults"). */
	private static function answer_matches( $answer, $choice ) {
		$answer = strtolower( trim( $answer ) );
		$choice = strtolower( $choice );
		return $answer === $choice || (bool) preg_match( '/\\b' . preg_quote( $choice, '/' ) . '\\b/u', $answer );
	}

	/** Same order as a website submission: post-save filter (add-on feeds), notifications, after-submission. */
	private static function run_submission_flow( $form, $entry, $is_test, $s ) {
		if ( $is_test ) {
			self::$test_to = is_email( $s['test_to'] ) ? $s['test_to'] : '';
			if ( '' === self::$test_to ) {
				return; // No test recipient: keep the entry, send nothing.
			}
			add_filter( 'gform_notification', array( __CLASS__, 'redirect_test_notification' ), 999, 3 );
			GFAPI::send_notifications( $form, $entry, 'form_submission' );
			remove_filter( 'gform_notification', array( __CLASS__, 'redirect_test_notification' ), 999 );
			return; // Tests never reach ActiveCampaign or other add-ons.
		}

		$entry = gf_apply_filters( array( 'gform_entry_post_save', $form['id'] ), $entry, $form );
		GFAPI::send_notifications( $form, $entry, 'form_submission' );
		gf_do_action( array( 'gform_after_submission', $form['id'] ), $entry, $form );
	}

	public static function redirect_test_notification( $notification, $form, $entry ) {
		$notification['toType']  = 'email';
		$notification['to']      = self::$test_to;
		$notification['bcc']     = '';
		$notification['cc']      = '';
		$notification['subject'] = '[TEST] ' . $notification['subject'];
		return $notification;
	}

	private static function lead_exists( $form_id, $lead_id ) {
		$count = GFAPI::count_entries(
			$form_id,
			array(
				'status'        => 'active',
				'field_filters' => array(
					array(
						'key'   => 'awd_gads_lead_id',
						'value' => $lead_id,
					),
				),
			)
		);
		return $count > 0;
	}

	/** Saves the settings form on the Lead Signal page. */
	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['awd_gads_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['awd_gads_nonce'] ) ), 'awd_gads_save' ) ) {
			return;
		}
		$s            = self::settings();
		$s['form_id'] = isset( $_POST['awd_gads_form_id'] ) ? absint( $_POST['awd_gads_form_id'] ) : 0;
		$s['test_to'] = isset( $_POST['awd_gads_test_to'] ) ? sanitize_email( wp_unslash( $_POST['awd_gads_test_to'] ) ) : '';
		if ( isset( $_POST['awd_gads_campaigns'] ) ) {
			$s['campaigns'] = sanitize_textarea_field( wp_unslash( $_POST['awd_gads_campaigns'] ) );
		}
		if ( '' === $s['key'] || ! empty( $_POST['awd_gads_new_key'] ) ) {
			$s['key'] = wp_generate_password( 32, false, false );
		}
		update_option( self::OPTION, $s, false );
		add_settings_error( 'awd_gads', 'saved', 'Google Ads lead form settings saved.', 'updated' );
	}
}
