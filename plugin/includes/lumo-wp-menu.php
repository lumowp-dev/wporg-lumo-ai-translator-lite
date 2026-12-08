<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Lumo_WP_Menu' ) ) {
	final class Lumo_WP_Menu {
		const PARENT_SLUG = 'lumo-wp';
		private static $submenus = array();
		private static $hooked = false;

		public static function add_submenu( array $args ): void {
			$args = wp_parse_args(
				$args,
				array(
					'page_title' => '',
					'menu_title' => '',
					'capability' => 'manage_options',
					'menu_slug'  => '',
					'callback'   => '__return_null',
				)
			);
			self::$submenus[] = $args;
			if ( ! self::$hooked ) {
				add_action( 'admin_menu', array( __CLASS__, 'build_menu' ), 99 );
				add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_menu_icon_assets' ) );
				self::$hooked = true;
			}
		}

		public static function build_menu(): void {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$icon = 'data:image/svg+xml;base64,' . base64_encode(
				'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">'
				. '<path fill="#8b5cf6" d="M5 1h10a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4H5a4 4 0 0 1-4-4V5a4 4 0 0 1 4-4Zm0 2A2 2 0 0 0 3 5v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2Z"/>'
				. '<path fill="#8b5cf6" d="M7 5v10h6.5v-2.2H9.2V5Z"/>'
				. '</svg>'
			);
			add_menu_page( 'Lumo WP', 'Lumo WP', 'manage_options', self::PARENT_SLUG, array( __CLASS__, 'redirect_to_first' ), $icon, 58 );
			usort(
				self::$submenus,
				function ( $a, $b ) {
					return strcasecmp( $a['menu_title'], $b['menu_title'] );
				}
			);
			foreach ( self::$submenus as $sub ) {
				add_submenu_page( self::PARENT_SLUG, $sub['page_title'], $sub['menu_title'], $sub['capability'], $sub['menu_slug'], $sub['callback'] );
			}
			remove_submenu_page( self::PARENT_SLUG, self::PARENT_SLUG );
		}

		public static function enqueue_menu_icon_assets(): void {
			$base = trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
			$ver  = defined( 'LUMO_AITR_LITE_VERSION' ) ? LUMO_AITR_LITE_VERSION : ( defined( 'LUMO_AI_TRANSLATOR_VERSION' ) ? LUMO_AI_TRANSLATOR_VERSION : '1.0.0' );

			wp_enqueue_style(
				'lumo-wp-menu-icon',
				$base . 'assets/css/lumo-wp-menu-icon.css',
				array(),
				$ver
			);
			wp_enqueue_script(
				'lumo-wp-menu-icon',
				$base . 'assets/js/lumo-wp-menu-icon.js',
				array(),
				$ver,
				true
			);
		}

		public static function redirect_to_first(): void {
			if ( ! empty( self::$submenus ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=' . self::$submenus[0]['menu_slug'] ) );
				exit;
			}
			wp_die( esc_html__( 'No Lumo plugins are currently active.', 'lumo-ai-translator-lite' ) );
		}

		public static function get_hook_suffix( string $menu_slug ): string {
			return self::PARENT_SLUG . '_page_' . $menu_slug;
		}
	}
}
