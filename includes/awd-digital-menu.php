<?php
/**
 * AWD Digital admin menu (shared).
 *
 * Every AWD Digital plugin ships this same file. The first one loaded sets it up:
 * an "AWD Digital" menu right below the theme menu (AWD Theme / Astra), with each
 * AWD plugin's pages listed under it, Overview first and the rest alphabetically.
 *
 * In a plugin:
 *   require_once __DIR__ . '/includes/awd-digital-menu.php';
 *   add_submenu_page( AWD_DIGITAL_MENU, 'Title', 'Menu title', 'cap', 'slug', 'callback' );
 *   register_post_type( ..., array( 'show_in_menu' => AWD_DIGITAL_MENU ) );
 *
 * Plugins without their own page can still appear on the Overview by adding
 * their main file to the awd_digital_menu_plugins filter. Plugins hidden from
 * the current user add their main file to awd_digital_menu_hidden, so the
 * Overview never names them to that user.
 *
 * The menu only shows when the current user can open at least one page in it
 * besides Overview, so a site with only hidden plugins shows no AWD Digital menu
 * to the client while AWD admins still see it.
 *
 * Keep this file identical in every plugin.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'AWD_DIGITAL_MENU' ) ) {

	define( 'AWD_DIGITAL_MENU', 'awd-digital' );

	/** AWD Digital favicon (royal tile), 64 px PNG shown at 20 px so it stays sharp on retina screens. */
	function awd_digital_menu_icon_png() {
		return 'data:image/png;base64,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';
	}

	/** Show the favicon as the menu icon. Set with CSS so WordPress does not repaint it grey. */
	function awd_digital_menu_icon_css() {
		echo '<style>#adminmenu #toplevel_page_awd-digital .wp-menu-image{background:url(' . esc_attr( awd_digital_menu_icon_png() ) . ') center/20px 20px no-repeat !important;}#adminmenu #toplevel_page_awd-digital .wp-menu-image:before{content:none;}</style>';
	}
	add_action( 'admin_head', 'awd_digital_menu_icon_css' );

	/** Register the parent menu and its Overview page. */
	function awd_digital_menu_register() {
		// Plugins can add a count (e.g. pending approvals) to the parent menu badge.
		$count = (int) apply_filters( 'awd_digital_menu_count', 0 );
		$title = 'AWD Digital' . ( $count ? ' <span class="awaiting-mod">' . $count . '</span>' : '' );

		add_menu_page( 'AWD Digital', $title, 'edit_posts', AWD_DIGITAL_MENU, 'awd_digital_menu_render', 'none', 3 );
		add_submenu_page( AWD_DIGITAL_MENU, 'AWD Digital', 'Overview', 'edit_posts', AWD_DIGITAL_MENU, 'awd_digital_menu_render' );
	}
	add_action( 'admin_menu', 'awd_digital_menu_register', 9 );

	/** Overview first, then the plugins' pages alphabetically. No visible pages: no menu. */
	function awd_digital_menu_sort() {
		global $submenu;
		if ( empty( $submenu[ AWD_DIGITAL_MENU ] ) ) {
			remove_menu_page( AWD_DIGITAL_MENU );
			return;
		}
		$visible = false;
		foreach ( $submenu[ AWD_DIGITAL_MENU ] as $item ) {
			if ( AWD_DIGITAL_MENU !== $item[2] && current_user_can( $item[1] ) ) {
				$visible = true;
				break;
			}
		}
		if ( ! $visible ) {
			remove_menu_page( AWD_DIGITAL_MENU );
			unset( $submenu[ AWD_DIGITAL_MENU ] );
			return;
		}
		$first = array();
		$rest  = array();
		foreach ( $submenu[ AWD_DIGITAL_MENU ] as $item ) {
			if ( AWD_DIGITAL_MENU === $item[2] ) {
				$first[] = $item;
			} else {
				$rest[] = $item;
			}
		}
		usort(
			$rest,
			function ( $a, $b ) {
				return strcasecmp( wp_strip_all_tags( $a[0] ), wp_strip_all_tags( $b[0] ) );
			}
		);
		$submenu[ AWD_DIGITAL_MENU ] = array_merge( $first, $rest ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	}
	add_action( 'admin_menu', 'awd_digital_menu_sort', 999 );

	/** Place the menu right below the theme menu (AWD Theme / Astra), or below Dashboard. */
	add_filter( 'custom_menu_order', '__return_true' );
	add_filter(
		'menu_order',
		function ( $order ) {
			$index = array_search( AWD_DIGITAL_MENU, $order, true );
			if ( false === $index ) {
				return $order;
			}
			array_splice( $order, $index, 1 );

			$after = null;
			foreach ( (array) apply_filters( 'awd_digital_menu_after', array( 'awd20theme', 'astra', 'index.php' ) ) as $slug ) {
				if ( in_array( $slug, $order, true ) ) {
					$after = $slug;
					break;
				}
			}
			$position = null === $after ? 0 : array_search( $after, $order, true ) + 1;
			array_splice( $order, $position, 0, array( AWD_DIGITAL_MENU ) );
			return $order;
		},
		999
	);

	/** Overview: the AWD Digital plugins on this site and their pages. */
	function awd_digital_menu_render() {
		global $submenu;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$extra   = (array) apply_filters( 'awd_digital_menu_plugins', array() );
		$hidden  = (array) apply_filters( 'awd_digital_menu_hidden', array() );
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( in_array( $file, $hidden, true ) ) {
				continue;
			}
			$ours = preg_match( '/AWD Digital|Awesome Web Designs/i', $data['Author'] ) || in_array( $file, $extra, true );
			if ( $ours && is_plugin_active( $file ) ) {
				$plugins[ $file ] = $data;
			}
		}
		uasort(
			$plugins,
			function ( $a, $b ) {
				return strcasecmp( $a['Name'], $b['Name'] );
			}
		);

		$pages = array();
		foreach ( (array) ( $submenu[ AWD_DIGITAL_MENU ] ?? array() ) as $item ) {
			if ( AWD_DIGITAL_MENU !== $item[2] && current_user_can( $item[1] ) ) {
				$url     = false !== strpos( $item[2], '.php' ) ? admin_url( $item[2] ) : admin_url( 'admin.php?page=' . $item[2] );
				$pages[] = '<a href="' . esc_url( $url ) . '">' . esc_html( wp_strip_all_tags( $item[0] ) ) . '</a>';
			}
		}
		?>
		<div class="wrap">
			<h1>AWD Digital</h1>
			<p>Plugins built for this site by <a href="https://awddigital.ca" target="_blank" rel="noopener">AWD Digital</a>. Questions or changes: <a href="mailto:info@awddigital.ca">info@awddigital.ca</a>.</p>
			<?php if ( $pages ) : ?>
				<p><strong>Pages:</strong> <?php echo implode( ' &middot; ', $pages ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
			<?php endif; ?>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th>Plugin</th><th>Version</th><th>Description</th></tr></thead>
				<tbody>
				<?php foreach ( $plugins as $data ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $data['Name'] ); ?></strong></td>
						<td><?php echo esc_html( $data['Version'] ); ?></td>
						<td><?php echo esc_html( wp_strip_all_tags( $data['Description'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
