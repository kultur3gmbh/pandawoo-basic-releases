<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Settings_UI {
	private static $plugin_file;

	public static function register( $plugin_file ) {
		self::$plugin_file = $plugin_file;
	}

	public static function enqueue() {
		wp_enqueue_style( 'panda-action-buttons', plugins_url( 'assets/panda-action-buttons.css', self::$plugin_file ), array( 'dashicons' ), (string) filemtime( dirname( self::$plugin_file ) . '/assets/panda-action-buttons.css' ) );
		wp_enqueue_style( 'panda-switch', plugins_url( 'assets/panda-switch.css', self::$plugin_file ), array(), (string) filemtime( dirname( self::$plugin_file ) . '/assets/panda-switch.css' ) );
		wp_enqueue_style( 'pandawoo-basic-settings', plugins_url( 'assets/settings.css', self::$plugin_file ), array( 'panda-action-buttons', 'panda-switch' ), (string) filemtime( dirname( self::$plugin_file ) . '/assets/settings.css' ) );
		wp_enqueue_script( 'pandawoo-basic-settings', plugins_url( 'assets/settings.js', self::$plugin_file ), array(), (string) filemtime( dirname( self::$plugin_file ) . '/assets/settings.js' ), true );
	}

	public static function enqueue_search() {
		self::enqueue();
		wp_enqueue_script( 'contactpanda-admin-ui', plugins_url( 'assets/contactpanda-admin-ui.js', self::$plugin_file ), array( 'wp-api-fetch' ), (string) filemtime( dirname( self::$plugin_file ) . '/assets/contactpanda-admin-ui.js' ), true );
		wp_enqueue_style( 'panda-admin-controls', plugins_url( 'assets/panda-admin-controls.css', self::$plugin_file ), array( 'dashicons' ), (string) filemtime( dirname( self::$plugin_file ) . '/assets/panda-admin-controls.css' ) );
	}

	public static function tabs( $links, $active ) {
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $links as $key => list( $label, $url ) ) {
			$current = $key === $active;
			printf( '<a class="nav-tab%s" href="%s"%s>%s</a>', $current ? ' nav-tab-active' : '', esc_url( $url ), $current ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';
	}

	public static function guard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You need permission to manage WooCommerce.', 'pandawoo-basic' ), '', array( 'response' => 403 ) );
		}
	}

	public static function save() {
		?>
		<p class="submit"><button type="submit" class="button button-primary panda-button-regular" data-contactpanda-action="save">
			<span class="dashicons dashicons-saved" aria-hidden="true"></span>
			<span><?php esc_html_e( 'Save settings', 'pandawoo-basic' ); ?></span>
		</button></p>
		<?php
	}

	public static function switch_control( $name, $label, $on ) {
		$id = wp_unique_id( 'pwb-setting-' );
		?>
		<span class="pwb-switch-setting" data-pwb-switch>
			<input id="<?php echo esc_attr( $id ); ?>" type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1"<?php checked( $on ); ?>>
			<button type="button" class="panda-switch panda-switch-medium" role="switch" aria-labelledby="<?php echo esc_attr( $id . '-label' ); ?>" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" hidden>
				<span data-pwb-on aria-hidden="true"<?php echo $on ? '' : ' hidden'; ?>><?php esc_html_e( 'On', 'pandawoo-basic' ); ?></span>
				<span data-pwb-off aria-hidden="true"<?php echo $on ? ' hidden' : ''; ?>><?php esc_html_e( 'Off', 'pandawoo-basic' ); ?></span>
			</button>
			<label id="<?php echo esc_attr( $id . '-label' ); ?>" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		</span>
		<?php
	}
}
