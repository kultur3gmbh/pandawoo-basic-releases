<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Simple_Checkout {
	const OPTION = 'pandawoo_basic_compact_checkout';

	public static function register( $plugin_file ) {
		add_action( 'pandawoo_basic_admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', static function () {
			register_setting( self::OPTION, self::OPTION, array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			) );
		} );
		add_filter( 'option_page_capability_' . self::OPTION, static function () {
			return 'manage_woocommerce';
		} );

		add_action( 'wp_enqueue_scripts', static function () use ( $plugin_file ) {
			if ( self::active() ) {
				wp_enqueue_style( 'pandawoo-basic-checkout', plugins_url( 'assets/checkout.css', $plugin_file ), array(), (string) filemtime( dirname( $plugin_file ) . '/assets/checkout.css' ) );
			}
		} );
		add_filter( 'body_class', static function ( $classes ) {
			if ( self::active() ) {
				$classes[] = 'pandawoo-basic-checkout';
			}
			return $classes;
		} );
	}

	private static function active() {
		return get_option( self::OPTION, false ) && is_checkout() && ! is_wc_endpoint_url()
			&& ( ! class_exists( '\PandaWoo_Purchase_Layout', false ) || ! \PandaWoo_Purchase_Layout::owns( 'checkout' ) );
	}

	public static function menu( $parent ) {
		$title = __( 'Checkout', 'pandawoo-basic' );
		$hook = add_submenu_page( $parent, $title, $title, 'manage_woocommerce', 'pandawoo-basic-checkout', array( __CLASS__, 'settings_page' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( Settings_UI::class, 'enqueue' ) );
		}
	}

	public static function settings_page() {
		Settings_UI::guard();
		?>
		<div class="wrap pandawoo-basic-settings">
			<h1><?php esc_html_e( 'Checkout', 'pandawoo-basic' ); ?></h1>
			<?php settings_errors(); ?>
			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::OPTION ); ?>
				<section class="pandawoo-basic-card">
					<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>" value="0">
					<?php Settings_UI::switch_control( self::OPTION, __( 'Use compact checkout layout', 'pandawoo-basic' ), (bool) get_option( self::OPTION, false ) ); ?>
					<p><?php esc_html_e( 'Aligns address fields and improves link contrast on the WooCommerce checkout page. The checkout block and the classic checkout are supported.', 'pandawoo-basic' ); ?></p>
				</section>
				<?php Settings_UI::save(); ?>
			</form>
		</div>
		<?php
	}
}
