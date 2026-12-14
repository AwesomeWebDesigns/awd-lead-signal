<?php
/**
 * Sales by channel: paid WooCommerce orders and revenue by Medium and Source,
 * for a date range like WooCommerce's reports, with an optional comparison period.
 *
 * Totals come from the Medium and Source each order has stored, so long ranges
 * (All time) load quickly. Orders not yet sorted for this version are worked out live.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

class AWD_Lead_Signal_Report {

	/** Orders worked out live per load when the background run has not sorted them yet. */
	const LIVE_LIMIT = 300;

	/** Range presets in the order the menu lists them. */
	public static function presets() {
		return array(
			'today'           => 'Today',
			'yesterday'       => 'Yesterday',
			'week_to_date'    => 'Week to date',
			'last_week'       => 'Last week',
			'month_to_date'   => 'Month to date',
			'last_month'      => 'Last month',
			'quarter_to_date' => 'Quarter to date',
			'last_quarter'    => 'Last quarter',
			'year_to_date'    => 'Year to date',
			'last_year'       => 'Last year',
			'all_time'        => 'All time',
			'custom'          => 'Custom',
		);
	}

	public static function compares() {
		return array(
			'none'          => 'No comparison',
			'previous'      => 'Previous period',
			'previous_year' => 'Previous year',
		);
	}

	/**
	 * Start (inclusive) and end (exclusive) of a range, in the site's time zone.
	 *
	 * @param string            $preset One of presets().
	 * @param string            $from   Custom start, "Y-m-d".
	 * @param string            $to     Custom end, "Y-m-d" (included).
	 * @param DateTimeImmutable $now    Current time (tests pass their own).
	 * @return array( start, end, unit ) unit: day, week, month, quarter, year, custom or all.
	 */
	public static function range( $preset, $from = '', $to = '', $now = null ) {
		$tz    = wp_timezone();
		$now   = $now instanceof DateTimeImmutable ? $now->setTimezone( $tz ) : new DateTimeImmutable( 'now', $tz );
		$today = $now->setTime( 0, 0, 0 );
		$tomorrow = $today->modify( '+1 day' );
		$week_start = (int) get_option( 'start_of_week', 1 );
		$back       = ( (int) $today->format( 'w' ) - $week_start + 7 ) % 7;
		$this_week  = $today->modify( "-{$back} days" );
		$this_month = $today->modify( 'first day of this month' );
		$q          = intdiv( (int) $today->format( 'n' ) - 1, 3 ) * 3 + 1;
		$this_q     = $today->setDate( (int) $today->format( 'Y' ), $q, 1 );
		$this_year  = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
		switch ( $preset ) {
			case 'today':
				return array( $today, $tomorrow, 'day' );
			case 'yesterday':
				return array( $today->modify( '-1 day' ), $today, 'day' );
			case 'week_to_date':
				return array( $this_week, $tomorrow, 'week' );
			case 'last_week':
				return array( $this_week->modify( '-7 days' ), $this_week, 'week' );
			case 'last_month':
				return array( $this_month->modify( '-1 month' ), $this_month, 'month' );
			case 'quarter_to_date':
				return array( $this_q, $tomorrow, 'quarter' );
			case 'last_quarter':
				return array( $this_q->modify( '-3 months' ), $this_q, 'quarter' );
			case 'year_to_date':
				return array( $this_year, $tomorrow, 'year' );
			case 'last_year':
				return array( $this_year->modify( '-1 year' ), $this_year, 'year' );
			case 'all_time':
				return array( new DateTimeImmutable( '2000-01-01 00:00:00', $tz ), $tomorrow, 'all' );
			case 'custom':
				$start = self::day( $from, $tz );
				$end   = self::day( $to, $tz );
				if ( $start && $end ) {
					if ( $end < $start ) {
						list( $start, $end ) = array( $end, $start );
					}
					return array( $start, $end->modify( '+1 day' ), 'custom' );
				}
				return array( $this_month, $tomorrow, 'month' );
			case 'month_to_date':
			default:
				return array( $this_month, $tomorrow, 'month' );
		}
	}

	/** A "Y-m-d" day at midnight in the site's time zone, or null. */
	private static function day( $value, $tz ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $value ) ) {
			return null;
		}
		$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		return $d && $d->format( 'Y-m-d' ) === $value ? $d : null;
	}

	/**
	 * The period to compare with: the one before (same length, or the same part of the
	 * previous week, month, quarter or year), or the same dates a year earlier.
	 *
	 * @return array( start, end ) or null for no comparison.
	 */
	public static function compare_range( DateTimeImmutable $start, DateTimeImmutable $end, $unit, $compare ) {
		if ( 'all' === $unit || ! in_array( $compare, array( 'previous', 'previous_year' ), true ) ) {
			return null;
		}
		if ( 'previous_year' === $compare ) {
			$shift = '-1 year';
		} elseif ( 'custom' === $unit ) {
			$days = (int) $start->diff( $end )->days;
			return array( $start->modify( "-{$days} days" ), $start );
		} else {
			$shifts = array(
				'day'     => '-1 day',
				'week'    => '-7 days',
				'month'   => '-1 month',
				'quarter' => '-3 months',
				'year'    => '-1 year',
			);
			$shift = $shifts[ $unit ];
		}
		$prev_start = $start->modify( $shift );
		// Same length as the chosen range (Dec 1 to 14 compares with Nov 1 to 14), never past its start.
		$prev_end = $prev_start->add( $start->diff( $end ) );
		if ( 'previous_year' !== $compare && $prev_end > $start ) {
			$prev_end = $start;
		}
		return array( $prev_start, $prev_end );
	}

	/**
	 * Paid orders of a range by Medium and Source, and by month.
	 *
	 * @return array currency, total, mediums (label => orders, revenue, sources), months (Y-m => label => orders, revenue), pending
	 */
	public static function totals( DateTimeImmutable $start, DateTimeImmutable $end ) {
		$key    = 'awd_ls_range_' . md5( AWD_Lead_Signal_Orders::medium_stamp() . '|' . get_option( AWD_Lead_Signal_Orders::MEDIUM_OPTION ) . '|' . $start->format( 'c' ) . '|' . $end->format( 'c' ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$labels  = AWD_Lead_Signal_Orders::mediums();
		$stamp   = AWD_Lead_Signal_Orders::medium_stamp();
		$rows    = self::rows( $start, $end );
		$refunds = self::refunds( $start, $end );
		$mediums = array();
		$months  = array();
		$total   = array(
			'orders'  => 0,
			'revenue' => 0.0,
		);
		$live    = 0;
		$pending = 0;
		foreach ( $rows as $row ) {
			$id     = (int) $row['id'];
			$medium = (string) $row['medium'];
			$source = (string) $row['source'];
			if ( (string) $row['ver'] !== $stamp || null === $row['source'] || ! isset( $labels[ $medium ] ) ) {
				$order = $live < self::LIVE_LIMIT ? wc_get_order( $id ) : null;
				if ( $order instanceof WC_Order ) {
					$live++;
					$d      = AWD_Lead_Signal_Orders::describe( $order );
					$medium = AWD_Lead_Signal_Orders::medium_key( $d['channel'] );
					$source = AWD_Lead_Signal_Orders::source_label( $d );
					AWD_Lead_Signal_Orders::store_medium( $order, $d['channel'], false, $source );
				} else {
					$pending++;
				}
			}
			$label   = isset( $labels[ $medium ] ) ? $labels[ $medium ] : $labels['unknown'];
			$revenue = (float) $row['total'] - (float) ( $refunds[ $id ] ?? 0 );
			$month   = substr( (string) $row['local'], 0, 7 );
			if ( ! isset( $mediums[ $label ] ) ) {
				$mediums[ $label ] = array(
					'orders'  => 0,
					'revenue' => 0.0,
					'sources' => array(),
				);
			}
			$mediums[ $label ]['orders']++;
			$mediums[ $label ]['revenue'] += $revenue;
			if ( '' !== $source ) {
				if ( ! isset( $mediums[ $label ]['sources'][ $source ] ) ) {
					$mediums[ $label ]['sources'][ $source ] = array(
						'orders'  => 0,
						'revenue' => 0.0,
					);
				}
				$mediums[ $label ]['sources'][ $source ]['orders']++;
				$mediums[ $label ]['sources'][ $source ]['revenue'] += $revenue;
			}
			if ( ! isset( $months[ $month ][ $label ] ) ) {
				$months[ $month ][ $label ] = array(
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}
			$months[ $month ][ $label ]['orders']++;
			$months[ $month ][ $label ]['revenue'] += $revenue;
			$total['orders']++;
			$total['revenue'] += $revenue;
		}
		// Report order for Mediums, sources by revenue, newest month first.
		$sorted = array();
		foreach ( $labels as $label ) {
			if ( isset( $mediums[ $label ] ) ) {
				uasort(
					$mediums[ $label ]['sources'],
					function ( $a, $b ) {
						return $b['revenue'] <=> $a['revenue'];
					}
				);
				$sorted[ $label ] = $mediums[ $label ];
			}
		}
		krsort( $months );
		$result = array(
			'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'total'    => $total,
			'mediums'  => $sorted,
			'months'   => $months,
			'pending'  => $pending,
		);
		$recent = $end->getTimestamp() > time() - DAY_IN_SECONDS;
		if ( 0 === $pending ) {
			set_transient( $key, $result, $recent ? 15 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS );
		}
		return $result;
	}

	/** Paid order statuses as stored: "wc-processing". */
	private static function statuses() {
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		return array_map(
			function ( $s ) {
				return 'wc-' . $s;
			},
			$paid
		);
	}

	/** Paid orders of the range with their total, local date and stored Medium, Source and version. */
	private static function rows( DateTimeImmutable $start, DateTimeImmutable $end ) {
		global $wpdb;
		$statuses = self::statuses();
		$in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		if ( self::hpos() ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$meta   = $wpdb->prefix . 'wc_orders_meta';
			$sql    = "SELECT o.id, o.date_created_gmt AS gmt, o.total_amount AS total, m.meta_value AS medium, s.meta_value AS source, v.meta_value AS ver
				FROM {$orders} o
				LEFT JOIN {$meta} m ON m.order_id = o.id AND m.meta_key = %s
				LEFT JOIN {$meta} s ON s.order_id = o.id AND s.meta_key = %s
				LEFT JOIN {$meta} v ON v.order_id = o.id AND v.meta_key = %s
				WHERE o.type = 'shop_order' AND o.status IN ({$in}) AND o.date_created_gmt >= %s AND o.date_created_gmt < %s";
			$args   = array_merge(
				array( AWD_Lead_Signal_Orders::META_MEDIUM, AWD_Lead_Signal_Orders::META_SOURCE, AWD_Lead_Signal_Orders::META_MEDIUM_V ),
				$statuses,
				array( self::gmt( $start ), self::gmt( $end ) )
			);
		} else {
			$sql  = "SELECT p.ID AS id, p.post_date AS local, t.meta_value AS total, m.meta_value AS medium, s.meta_value AS source, v.meta_value AS ver
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_order_total'
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = %s
				WHERE p.post_type = 'shop_order' AND p.post_status IN ({$in}) AND p.post_date >= %s AND p.post_date < %s";
			$args = array_merge(
				array( AWD_Lead_Signal_Orders::META_MEDIUM, AWD_Lead_Signal_Orders::META_SOURCE, AWD_Lead_Signal_Orders::META_MEDIUM_V ),
				$statuses,
				array( $start->format( 'Y-m-d H:i:s' ), $end->format( 'Y-m-d H:i:s' ) )
			);
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( self::hpos() ) {
			$tz = wp_timezone();
			foreach ( $rows as $i => $row ) {
				$rows[ $i ]['local'] = ( new DateTimeImmutable( (string) $row['gmt'], new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz )->format( 'Y-m-d H:i:s' );
			}
		}
		return $rows;
	}

	/** Refunded amount per order of the range. */
	private static function refunds( DateTimeImmutable $start, DateTimeImmutable $end ) {
		global $wpdb;
		$statuses = self::statuses();
		$in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		if ( self::hpos() ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$sql    = "SELECT r.parent_order_id AS id, SUM(ABS(r.total_amount)) AS amount
				FROM {$orders} r INNER JOIN {$orders} o ON o.id = r.parent_order_id
				WHERE r.type = 'shop_order_refund' AND o.type = 'shop_order' AND o.status IN ({$in}) AND o.date_created_gmt >= %s AND o.date_created_gmt < %s
				GROUP BY r.parent_order_id";
			$args   = array_merge( $statuses, array( self::gmt( $start ), self::gmt( $end ) ) );
		} else {
			$sql  = "SELECT r.post_parent AS id, SUM(a.meta_value) AS amount
				FROM {$wpdb->posts} r
				INNER JOIN {$wpdb->postmeta} a ON a.post_id = r.ID AND a.meta_key = '_refund_amount'
				INNER JOIN {$wpdb->posts} p ON p.ID = r.post_parent
				WHERE r.post_type = 'shop_order_refund' AND p.post_type = 'shop_order' AND p.post_status IN ({$in}) AND p.post_date >= %s AND p.post_date < %s
				GROUP BY r.post_parent";
			$args = array_merge( $statuses, array( $start->format( 'Y-m-d H:i:s' ), $end->format( 'Y-m-d H:i:s' ) ) );
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
			$out[ (int) $row['id'] ] = (float) $row['amount'];
		}
		return $out;
	}

	private static function gmt( DateTimeImmutable $time ) {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private static function hpos() {
		return class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/* ------------------------------------------------------------------ *
	 * Page
	 * ------------------------------------------------------------------ */

	/** Change from the comparison period: "+12.5%", or a dash when there is nothing to compare. */
	public static function change( $now, $before ) {
		if ( $before <= 0 ) {
			return $now > 0 ? 'New' : '–';
		}
		$pct = 100 * ( $now - $before ) / $before;
		return ( $pct > 0 ? '+' : '' ) . number_format_i18n( $pct, 1 ) . '%';
	}

	/** Dates of a range as people read them: "Dec 1 – 14, 2026". */
	public static function dates( DateTimeImmutable $start, DateTimeImmutable $end ) {
		$last = $end->modify( '-1 day' );
		if ( $start->format( 'Y-m-d' ) === $last->format( 'Y-m-d' ) ) {
			return wp_date( 'M j, Y', $start->getTimestamp(), $start->getTimezone() );
		}
		$same_year = $start->format( 'Y' ) === $last->format( 'Y' );
		return wp_date( $same_year ? 'M j' : 'M j, Y', $start->getTimestamp(), $start->getTimezone() ) . ' – ' . wp_date( 'M j, Y', $last->getTimestamp(), $last->getTimezone() );
	}

	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only report filters.
		$presets = self::presets();
		$preset  = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : 'month_to_date';
		$preset  = isset( $presets[ $preset ] ) ? $preset : 'month_to_date';
		$from    = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to      = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$compare = isset( $_GET['compare'] ) ? sanitize_key( wp_unslash( $_GET['compare'] ) ) : 'previous';
		$compare = isset( self::compares()[ $compare ] ) ? $compare : 'previous';
		// phpcs:enable
		list( $start, $end, $unit ) = self::range( $preset, $from, $to );
		$other   = self::compare_range( $start, $end, $unit, $compare );
		$report  = self::totals( $start, $end );
		$prev    = $other ? self::totals( $other[0], $other[1] ) : null;
		$total   = $report['total'];
		$money   = function ( $amount ) use ( $report ) {
			return function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $report['currency'] ) ) ) ) : number_format_i18n( $amount, 2 );
		};
		$share   = function ( $revenue ) use ( $total ) {
			return $total['revenue'] > 0 ? number_format_i18n( 100 * $revenue / $total['revenue'], 1 ) . '%' : '–';
		};
		$right   = ' style="text-align:right"';
		$cols    = $prev ? 7 : 4;
		$custom  = 'custom' === $preset;
		?>
		<p>Paid orders (processing and completed) by where the shopper first came from, shown as Medium: Source, the same as the Origin column in WooCommerce &gt; Orders. Revenue is the order total less refunds, taxes and shipping included. Renewals count under the first order's source.</p>
		<form method="get" style="margin:0 0 12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
			<input type="hidden" name="page" value="<?php echo esc_attr( AWD_Lead_Signal_Admin::SLUG ); ?>">
			<input type="hidden" name="tab" value="channels">
			<label for="awd_range">Date range</label>
			<select id="awd_range" name="range" onchange="document.getElementById('awd_custom').style.display=this.value==='custom'?'inline-flex':'none'">
				<?php foreach ( $presets as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $preset ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span id="awd_custom" style="display:<?php echo $custom ? 'inline-flex' : 'none'; ?>;gap:6px;align-items:center">
				<input type="date" name="from" value="<?php echo esc_attr( $custom ? $start->format( 'Y-m-d' ) : $from ); ?>" aria-label="From">
				<span>to</span>
				<input type="date" name="to" value="<?php echo esc_attr( $custom ? $end->modify( '-1 day' )->format( 'Y-m-d' ) : $to ); ?>" aria-label="To">
			</span>
			<label for="awd_compare">Compare to</label>
			<select id="awd_compare" name="compare">
				<?php foreach ( self::compares() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $compare ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button">Show</button>
		</form>
		<p><strong><?php echo esc_html( $presets[ $preset ] . ( 'all_time' === $preset ? '' : ': ' . self::dates( $start, $end ) ) ); ?></strong>
			<?php if ( $other ) : ?>
				<span style="color:#646970">compared with <?php echo esc_html( self::dates( $other[0], $other[1] ) ); ?></span>
			<?php elseif ( 'all' === $unit && 'none' !== $compare ) : ?>
				<span style="color:#646970">(All time has nothing to compare with)</span>
			<?php endif; ?>
		</p>
		<?php if ( $report['pending'] || ( $prev && $prev['pending'] ) ) : ?>
			<div class="notice notice-info inline"><p>Some orders are still being sorted in the background, so a few totals may move. Reload the page in a few minutes.</p></div>
		<?php endif; ?>
		<table class="widefat striped" style="max-width:1100px">
			<thead><tr>
				<th>Channel (Medium: Source)</th>
				<th<?php echo $right; // phpcs:ignore WordPress.Security.EscapeOutput ?>>Orders</th>
				<?php if ( $prev ) : ?><th<?php echo $right; // phpcs:ignore WordPress.Security.EscapeOutput ?>>Orders before</th><?php endif; ?>
				<th<?php echo $right; // phpcs:ignore WordPress.Security.EscapeOutput ?>>Revenue</th>
				<?php if ( $prev ) : ?><th<?php echo $right; // phpcs:ignore WordPress.Security.EscapeOutput ?>>Revenue before</th><th<?php echo $right; // phpcs:ignore WordPress.Security.EscapeOutput ?>>Change</th><?php endif; ?>
				<th<?php echo $right; // phpcs:ignore WordPress.Security.EscapeOutput ?>>Share of revenue</th>
			</tr></thead>
			<tbody>
			<?php
			$labels = array_unique( array_merge( array_keys( $report['mediums'] ), $prev ? array_keys( $prev['mediums'] ) : array() ) );
			$order  = array_values( array_intersect( array_values( AWD_Lead_Signal_Orders::mediums() ), $labels ) );
			foreach ( $order as $medium ) :
				$row  = $report['mediums'][ $medium ] ?? array( 'orders' => 0, 'revenue' => 0.0, 'sources' => array() );
				$prow = $prev['mediums'][ $medium ] ?? array( 'orders' => 0, 'revenue' => 0.0, 'sources' => array() );
				$sources = array_keys( $row['sources'] );
				foreach ( array_keys( $prow['sources'] ) as $s ) {
					if ( ! in_array( $s, $sources, true ) ) {
						$sources[] = $s;
					}
				}
				self::line( '<strong>' . esc_html( $medium ) . '</strong>', $row, $prev ? $prow : null, $money, $share, true );
				foreach ( $sources as $source ) {
					$srow  = $row['sources'][ $source ] ?? array( 'orders' => 0, 'revenue' => 0.0 );
					$psrow = $prow['sources'][ $source ] ?? array( 'orders' => 0, 'revenue' => 0.0 );
					self::line( '<span style="padding-left:16px">' . esc_html( $medium . ': ' . $source ) . '</span>', $srow, $prev ? $psrow : null, $money, $share, false );
				}
			endforeach;
			?>
			<?php if ( ! $order ) : ?>
				<tr><td colspan="<?php echo (int) $cols; ?>">No paid orders in this range.</td></tr>
			<?php else : ?>
				<?php self::line( '<strong>Total</strong>', $total, $prev ? $prev['total'] : null, $money, function () { return ''; }, true ); ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
		self::render_months( $report, $start, $end, $money );
		?>
		<p class="description">Google Ads needs the ad's GCLID (auto-tagging) and social ads need UTM tags such as utm_medium=paid_social, otherwise their orders show as organic social or referral. The Origin column in WooCommerce &gt; Orders and the Order source box on each order show the details.</p>
		<?php
	}

	/** One table row: name, orders, revenue, and the comparison when there is one. */
	private static function line( $name_html, array $row, $prev, $money, $share, $bold ) {
		$wrap = function ( $text ) use ( $bold ) {
			return $bold ? '<strong>' . esc_html( $text ) . '</strong>' : esc_html( $text );
		};
		$r    = 'text-align:right';
		$m    = 'text-align:right;color:#646970';
		echo '<tr><td>' . $name_html . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the caller.
		echo '<td style="' . $r . '">' . $wrap( (string) (int) $row['orders'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( null !== $prev ) {
			echo '<td style="' . $m . '">' . esc_html( (string) (int) $prev['orders'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<td style="' . $r . '">' . $wrap( $money( $row['revenue'] ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( null !== $prev ) {
			$change = self::change( (float) $row['revenue'], (float) $prev['revenue'] );
			$color  = 0 === strpos( $change, '+' ) || 'New' === $change ? '#008a20' : ( 0 === strpos( $change, '-' ) ? '#b32d2e' : '#646970' );
			echo '<td style="' . $m . '">' . esc_html( $money( $prev['revenue'] ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td style="text-align:right;color:' . esc_attr( $color ) . '">' . $wrap( $change ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<td style="' . $r . '">' . $wrap( $share( $row['revenue'] ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Revenue by month for ranges longer than a month, Mediums side by side. */
	private static function render_months( array $report, DateTimeImmutable $start, DateTimeImmutable $end, $money ) {
		if ( (int) $start->diff( $end )->days <= 31 || count( $report['months'] ) < 2 ) {
			return;
		}
		$mediums = array_keys( $report['mediums'] );
		?>
		<h3 style="margin-top:24px">Revenue by month</h3>
		<p class="description">Each Medium's revenue and orders in each month of the range, newest first, so months can be compared side by side.</p>
		<div style="overflow-x:auto;max-width:100%">
		<table class="widefat striped" style="width:auto;min-width:600px">
			<thead><tr>
				<th>Month</th>
				<?php foreach ( $mediums as $medium ) : ?>
					<th style="text-align:right;white-space:nowrap"><?php echo esc_html( $medium ); ?></th>
				<?php endforeach; ?>
				<th style="text-align:right">Total</th>
			</tr></thead>
			<tbody>
			<?php foreach ( $report['months'] as $month => $cells ) : ?>
				<?php
				$sum = array(
					'orders'  => 0,
					'revenue' => 0.0,
				);
				?>
				<tr>
					<td style="white-space:nowrap"><?php echo esc_html( wp_date( 'M Y', ( new DateTimeImmutable( $month . '-15', $start->getTimezone() ) )->getTimestamp() ) ); ?></td>
					<?php foreach ( $mediums as $medium ) : ?>
						<?php
						$cell = $cells[ $medium ] ?? array( 'orders' => 0, 'revenue' => 0.0 );
						$sum['orders']  += $cell['orders'];
						$sum['revenue'] += $cell['revenue'];
						?>
						<td style="text-align:right;white-space:nowrap">
							<?php if ( $cell['orders'] ) : ?>
								<?php echo esc_html( $money( $cell['revenue'] ) ); ?><br><small style="color:#646970"><?php echo esc_html( sprintf( _n( '%d order', '%d orders', $cell['orders'] ), $cell['orders'] ) ); // phpcs:ignore WordPress.WP.I18n ?></small>
							<?php else : ?>
								<span style="color:#a7aaad">–</span>
							<?php endif; ?>
						</td>
					<?php endforeach; ?>
					<td style="text-align:right;white-space:nowrap"><strong><?php echo esc_html( $money( $sum['revenue'] ) ); ?></strong><br><small style="color:#646970"><?php echo esc_html( sprintf( _n( '%d order', '%d orders', $sum['orders'] ), $sum['orders'] ) ); // phpcs:ignore WordPress.WP.I18n ?></small></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}
}
