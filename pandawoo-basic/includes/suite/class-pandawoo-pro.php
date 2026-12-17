<?php

defined( 'ABSPATH' ) || exit;

/**
 * Optional WooCommerce checkout presentation integration.
 *
 * WooCommerce remains responsible for the cart, checkout validation, payment,
 * customer account, order, and session lifecycle. ContactPanda only changes the
 * presentation when an administrator explicitly enables it.
 */
use PandaWoo\Basic\Editions;

require_once __DIR__ . '/class-pandawoo-purchase-layout.php';

final class PandaWoo_Pro {
	const MENU = 'pandawoo-pro';
	const OPTION = PandaWoo_Purchase_Layout::OPTION;
	const LOG_OPTION = 'pandawoo_pro_activity_log';

	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		if ( Editions::active( 'flow' ) ) add_action( 'admin_init', array( __CLASS__, 'redirect_legacy_presentation' ), 1 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'admin_body_class' ) );
		if ( Editions::active( 'pro' ) ) {
			add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'settings_updated' ), 10, 3 );
		}
		if ( ! Editions::active( 'flow' ) ) return;
		add_action( 'pandawoo_basic_overview', array( __CLASS__, 'subscription_cards' ) );

		add_filter( 'the_content', array( __CLASS__, 'commerce_content' ), 8 );
		add_filter( 'body_class', array( __CLASS__, 'body_classes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'woocommerce_checkout_registration_enabled', array( __CLASS__, 'checkout_registration_enabled' ) );
		add_filter( 'woocommerce_create_account_default_checked', array( __CLASS__, 'create_account_default_checked' ) );
		add_action( 'woocommerce_before_checkout_registration_form', array( __CLASS__, 'render_account_information' ) );
	}

	private static function defaults() {
		return array(
			'cart_layout'              => 'standard',
			'checkout_layout'          => 'standard',
			'checkout_flow'            => 'accordion',
			'checkout_style'           => 'theme',
			'theme_stylesheet'         => '',
			'theme_name'               => '',
			'express_checkout'         => 1,
			'guest_account'            => 1,
			'guest_account_description' => __( 'Create a customer account to manage orders and addresses more easily.', 'pandawoo-pro' ),
			'digital_consent_enabled'    => 1,
			'digital_consent_behavior'   => 'require',
			'digital_consent_delay_days' => 14,
			'digital_consent_text_at'    => 'Ich ersuche ausdrücklich um die sofortige Bereitstellung der digitalen Inhalte vor Ablauf der Rücktrittsfrist. Mir ist bekannt, dass ich mit Beginn des Downloads mein Rücktrittsrecht verliere.',
			'digital_consent_text_de'    => 'Ich ersuche ausdrücklich um die sofortige Bereitstellung der digitalen Inhalte vor Ablauf der Widerrufsfrist. Mir ist bekannt, dass ich mit Beginn des Downloads mein Widerrufsrecht verliere.',
			'digital_consent_text_default' => 'I expressly request the immediate provision of the digital content before the withdrawal period expires. I acknowledge that I lose my right of withdrawal when the download begins.',
			'cart_css'                  => '',
			'checkout_css'              => '',
			'shop_loop_css'             => '',
			'product_css'               => '',
			'shop_loop_layout_source'   => 'theme',
			'product_page_layout_source'=> 'theme',
			'featured_first'            => 0,
			'category_headings'         => 0,
			'variable_price_display'    => 'range',
			'hide_free_products'        => 1,
			'show_product_sku'          => 1,
			'show_product_stock'        => 1,
			'show_related_products'     => 1,
			'product_list_default'      => 'all_except_archived',
			'independent_product_scroll'=> 0,
			'primary_color'             => '#3858e9',
			'accent_color'              => '#243342',
			'text_color'                => '#1d2327',
			'surface_color'             => '#ffffff',
			'border_radius'             => 8,
			'invoice_module_enabled'    => 0,
			'invoice_provider'          => 'auto',
			'invoice_switch_mode'       => 'immediate',
			'invoice_switch_date'       => '',
			'invoice_archive_mode'      => 'keep_provider_read_only',
			'invoice_template_mode'     => 'provider',
		);
	}

	private static function settings() {
		$stored = (array) get_option( self::OPTION, array() );
		$settings = wp_parse_args( $stored, self::defaults() );
		if ( ! isset( $stored['shop_loop_layout_source'] ) ) $settings['shop_loop_layout_source'] = self::layout_source( 'shop-loop' );
		if ( ! isset( $stored['product_page_layout_source'] ) ) $settings['product_page_layout_source'] = self::layout_source( 'product-page' );
		return $settings;
	}

	public static function register_settings() {
		foreach ( array( 'flow', 'pro' ) as $edition ) {
			if ( Editions::active( $edition ) ) {
				register_setting( 'pandawoo_' . $edition, self::OPTION, array(
					'type' => 'array',
					'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				) );
			}
		}
	}

	public static function sanitize_settings( $input ) {
		$group = sanitize_key( wp_unslash( $_POST['option_page'] ?? '' ) ); // options.php checks the group nonce and capability.
		$edition = 'pandawoo_pro' === $group ? 'pro' : 'flow';
		$old = (array) get_option( self::OPTION, array() );
		if ( ! Editions::active( $edition ) || ! current_user_can( 'manage_options' ) ) return $old;
		$owns_key = static function ( $key ) use ( $edition ) {
			return ( 0 === strpos( $key, 'invoice_' ) ) === ( 'pro' === $edition );
		};
		$owned_input = array_filter( (array) $input, $owns_key, ARRAY_FILTER_USE_KEY );
		$owned_old = array_filter( $old, $owns_key, ARRAY_FILTER_USE_KEY );
		if ( ! PandaWoo_Pro_Setup_Access::allowed( $owned_old, $owned_input, $edition ) ) {
			add_settings_error( self::OPTION, 'panda_license_setup', ContactPanda_License::operation_error()->get_error_message() );
			return $old;
		}
		$input = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$cart_layout = isset( $input['cart_layout'] ) ? sanitize_key( $input['cart_layout'] ) : $defaults['cart_layout'];
		$layout = isset( $input['checkout_layout'] ) ? sanitize_key( $input['checkout_layout'] ) : $defaults['checkout_layout'];
		$flow = isset( $input['checkout_flow'] ) ? sanitize_key( $input['checkout_flow'] ) : $defaults['checkout_flow'];
		$style = isset( $input['checkout_style'] ) ? sanitize_key( $input['checkout_style'] ) : $defaults['checkout_style'];
		$theme = wp_get_theme();
		$price_display = isset( $input['variable_price_display'] ) ? sanitize_key( $input['variable_price_display'] ) : $defaults['variable_price_display'];
		$invoice_provider = isset( $input['invoice_provider'] ) ? sanitize_key( $input['invoice_provider'] ) : $defaults['invoice_provider'];
		$invoice_switch_mode = isset( $input['invoice_switch_mode'] ) ? sanitize_key( $input['invoice_switch_mode'] ) : $defaults['invoice_switch_mode'];
		$invoice_archive_mode = isset( $input['invoice_archive_mode'] ) ? sanitize_key( $input['invoice_archive_mode'] ) : $defaults['invoice_archive_mode'];
		$invoice_template_mode = isset( $input['invoice_template_mode'] ) ? sanitize_key( $input['invoice_template_mode'] ) : $defaults['invoice_template_mode'];
		$shop_loop_source = isset( $input['shop_loop_layout_source'] ) ? sanitize_key( $input['shop_loop_layout_source'] ) : self::layout_source( 'shop-loop' );
		$product_page_source = isset( $input['product_page_layout_source'] ) ? sanitize_key( $input['product_page_layout_source'] ) : self::layout_source( 'product-page' );
		$digital_behavior = sanitize_key( $input['digital_consent_behavior'] ?? $defaults['digital_consent_behavior'] );
		$product_list_default = sanitize_key( $input['product_list_default'] ?? $defaults['product_list_default'] );
		$normalized = array(
			'cart_layout'               => in_array( $cart_layout, array( 'standard', 'contactpanda' ), true ) ? $cart_layout : 'standard',
			'checkout_layout'           => in_array( $layout, array( 'standard', 'contactpanda' ), true ) ? $layout : 'standard',
			'checkout_flow'             => in_array( $flow, array( 'accordion', 'steps' ), true ) ? $flow : 'accordion',
			'checkout_style'            => in_array( $style, array( 'theme', 'contactpanda' ), true ) ? $style : 'theme',
			'theme_stylesheet'          => 'theme' === $style ? sanitize_key( $theme->get_stylesheet() ) : '',
			'theme_name'                => 'theme' === $style ? sanitize_text_field( $theme->get( 'Name' ) ?: $theme->get_stylesheet() ) : '',
			'express_checkout'          => empty( $input['express_checkout'] ) ? 0 : 1,
			'guest_account'             => empty( $input['guest_account'] ) ? 0 : 1,
			'guest_account_description' => isset( $input['guest_account_description'] ) ? sanitize_text_field( $input['guest_account_description'] ) : $defaults['guest_account_description'],
			'digital_consent_enabled'    => empty( $input['digital_consent_enabled'] ) ? 0 : 1,
			'digital_consent_behavior'   => in_array( $digital_behavior, array( 'require', 'delay' ), true ) ? $digital_behavior : 'require',
			'digital_consent_delay_days' => min( 30, max( 1, absint( $input['digital_consent_delay_days'] ?? 14 ) ) ),
			'digital_consent_text_at'    => sanitize_textarea_field( $input['digital_consent_text_at'] ?? $defaults['digital_consent_text_at'] ),
			'digital_consent_text_de'    => sanitize_textarea_field( $input['digital_consent_text_de'] ?? $defaults['digital_consent_text_de'] ),
			'digital_consent_text_default' => sanitize_textarea_field( $input['digital_consent_text_default'] ?? $defaults['digital_consent_text_default'] ),
			'cart_css'                  => self::sanitize_css( $input['cart_css'] ?? '' ),
			'checkout_css'              => self::sanitize_css( $input['checkout_css'] ?? '' ),
			'shop_loop_css'             => self::sanitize_css( $input['shop_loop_css'] ?? '' ),
			'product_css'               => self::sanitize_css( $input['product_css'] ?? '' ),
			'shop_loop_layout_source'   => in_array( $shop_loop_source, array( 'woocommerce', 'theme', 'pandawoo' ), true ) ? $shop_loop_source : 'theme',
			'product_page_layout_source'=> in_array( $product_page_source, array( 'woocommerce', 'theme', 'pandawoo' ), true ) ? $product_page_source : 'theme',
			'featured_first'            => empty( $input['featured_first'] ) ? 0 : 1,
			'category_headings'         => empty( $input['category_headings'] ) ? 0 : 1,
			'variable_price_display'    => in_array( $price_display, array( 'range', 'from' ), true ) ? $price_display : 'range',
			'hide_free_products'        => empty( $input['hide_free_products'] ) ? 0 : 1,
			'show_product_sku'          => empty( $input['show_product_sku'] ) ? 0 : 1,
			'show_product_stock'        => empty( $input['show_product_stock'] ) ? 0 : 1,
			'show_related_products'     => empty( $input['show_related_products'] ) ? 0 : 1,
			'product_list_default'      => in_array( $product_list_default, array( 'active', 'all_except_archived', 'all', 'drafts', 'archived' ), true ) ? $product_list_default : 'all_except_archived',
			'independent_product_scroll'=> empty( $input['independent_product_scroll'] ) ? 0 : 1,
			'primary_color'             => self::sanitize_color( $input['primary_color'] ?? '', $defaults['primary_color'] ),
			'accent_color'              => self::sanitize_color( $input['accent_color'] ?? '', $defaults['accent_color'] ),
			'text_color'                => self::sanitize_color( $input['text_color'] ?? '', $defaults['text_color'] ),
			'surface_color'             => self::sanitize_color( $input['surface_color'] ?? '', $defaults['surface_color'] ),
			'border_radius'             => min( 40, max( 0, absint( $input['border_radius'] ?? $defaults['border_radius'] ) ) ),
			'invoice_module_enabled'    => empty( $input['invoice_module_enabled'] ) ? 0 : 1,
			'invoice_provider'          => in_array( $invoice_provider, array_keys( self::invoice_providers() ), true ) ? $invoice_provider : 'auto',
			'invoice_switch_mode'       => in_array( $invoice_switch_mode, array( 'immediate', 'scheduled' ), true ) ? $invoice_switch_mode : 'immediate',
			'invoice_switch_date'       => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $input['invoice_switch_date'] ?? '' ) ) ? sanitize_text_field( $input['invoice_switch_date'] ) : '',
			'invoice_archive_mode'      => in_array( $invoice_archive_mode, array( 'keep_provider_read_only', 'export_copy', 'keep_active' ), true ) ? $invoice_archive_mode : 'keep_provider_read_only',
			'invoice_template_mode'     => in_array( $invoice_template_mode, array( 'provider', 'pandawoo' ), true ) ? $invoice_template_mode : 'provider',
		);
		return array_replace( $old, array_filter( $normalized, $owns_key, ARRAY_FILTER_USE_KEY ) );
	}

	/** Return the single authoritative layout source for a shop surface. */
	public static function layout_source( $context ) {
		$context = 'product-page' === $context ? 'product-page' : 'shop-loop';
		$key = 'product-page' === $context ? 'product_page_layout_source' : 'shop_loop_layout_source';
		$stored = (array) get_option( self::OPTION, array() );
		if ( isset( $stored[ $key ] ) && in_array( $stored[ $key ], array( 'woocommerce', 'theme', 'pandawoo' ), true ) ) return $stored[ $key ];
		$legacy = (array) get_option( 'pandawoo_pro_visual_layouts', array() );
		return ! empty( $legacy[ $context ]['enabled'] ) ? 'pandawoo' : 'theme';
	}

	public static function invoice_providers() {
		$providers = array( 'auto' => __( 'Automatically use the detected invoice provider', 'pandawoo-pro' ) );
		if ( class_exists( 'Woocommerce_German_Market' ) || defined( 'WGM_PLUGIN_VERSION' ) ) $providers['german_market'] = 'German Market';
		if ( class_exists( 'WooCommerce_Germanized' ) || defined( 'WC_GZD_VERSION' ) ) $providers['germanized'] = 'Germanized';
		return (array) apply_filters( 'pandawoo_pro_invoice_providers', $providers );
	}

	public static function invoice_provider() {
		$settings = self::settings();
		if ( ! empty( $settings['invoice_module_enabled'] ) && 'scheduled' === $settings['invoice_switch_mode'] && $settings['invoice_switch_date'] && strtotime( $settings['invoice_switch_date'] . ' 00:00:00' ) > current_time( 'timestamp' ) ) return 'auto';
		return ! empty( $settings['invoice_module_enabled'] ) ? $settings['invoice_provider'] : 'auto';
	}


	private static function sanitize_css( $value ) {
		$value = is_string( $value ) ? wp_unslash( $value ) : '';
		$value = wp_check_invalid_utf8( str_replace( "\0", '', $value ) );
		$value = preg_replace( '/<\/?style\b[^>]*>/i', '', $value );
		$value = preg_replace( '/@import\s+[^;]+;/i', '', $value );
		$value = preg_replace( '/(?:expression\s*\(|javascript\s*:)/i', '', $value );
		return trim( $value );
	}

	private static function sanitize_color( $value, $fallback ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^#[0-9a-f]{3,8}$/i', $value ) ) return strtolower( $value );
		if ( preg_match( '/^rgba?\(\s*[0-9.]+%?\s*,\s*[0-9.]+%?\s*,\s*[0-9.]+%?(?:\s*,\s*(?:0|1|0?\.[0-9]+))?\s*\)$/i', $value ) ) return $value;
		return $fallback;
	}

	public static function admin_menu() {
		$parent = \PandaWoo\Basic\Quick_Web_App::MENU;
		if ( Editions::active( 'flow' ) ) {
			add_submenu_page( $parent, __( 'Shop settings', 'pandawoo-pro' ), __( 'Shop settings', 'pandawoo-pro' ), 'manage_options', 'pandawoo-flow-settings', array( __CLASS__, 'render_settings' ) );
		}
		if ( Editions::active( 'pro' ) ) {
			add_menu_page( 'PandaWoo Pro', 'PandaWoo Pro', 'manage_woocommerce', self::MENU, array( __CLASS__, 'render_dashboard' ), 'dashicons-chart-area', 55.56 );
			add_submenu_page( self::MENU, 'PandaWoo Pro', __( 'Overview', 'pandawoo-pro' ), 'manage_woocommerce', self::MENU, array( __CLASS__, 'render_dashboard' ) );
			add_submenu_page( self::MENU, __( 'Accounting', 'pandawoo-pro' ), __( 'Accounting', 'pandawoo-pro' ), 'manage_options', 'pandawoo-pro-integrations', array( __CLASS__, 'render_integrations' ) );
			add_submenu_page( null, __( 'Activity log', 'pandawoo-pro' ), __( 'Activity log', 'pandawoo-pro' ), 'manage_options', 'pandawoo-pro-log', array( __CLASS__, 'render_log' ) );
			add_submenu_page( self::MENU, __( 'Settings', 'pandawoo-pro' ), __( 'Settings', 'pandawoo-pro' ), 'manage_woocommerce', 'pandawoo-pro-settings', array( __CLASS__, 'render_settings' ) );
		} else {
			add_submenu_page( null, __( 'Shop settings', 'pandawoo-pro' ), __( 'Shop settings', 'pandawoo-pro' ), 'manage_options', 'pandawoo-pro-settings', array( __CLASS__, 'render_settings' ) );
		}
	}

	public static function render_dashboard() {
		\PandaWoo\Basic\Settings_UI::guard();
		echo '<div class="wrap"><h1>PandaWoo Pro</h1>';
		if ( current_user_can( 'manage_options' ) ) {
			self::render_dashboard_cards();
		} else {
			echo '<ul class="pandawoo-task-list"><li><a href="' . esc_url( admin_url( 'admin.php?page=pandawoo-pro-document-templates' ) ) . '">' . esc_html__( 'Document templates', 'pandawoo-pro' ) . '</a></li><li><a href="' . esc_url( admin_url( 'admin.php?page=pandawoo-pro-order-transfer' ) ) . '">' . esc_html__( 'Order import and export', 'pandawoo-pro' ) . '</a></li></ul>';
		}
		echo '</div>';
	}

	private static function render_dashboard_cards() {
		$queue = (array) get_option( 'pandawoo_pro_freefinance_queue', array() );
		$queue_review = count( array_filter( $queue, static function ( $job ) { return in_array( $job['status'] ?? '', array( 'review', 'retry' ), true ); } ) );
		$license_available = class_exists( 'CPLS_Commerce' ) || class_exists( 'CPLS_Repository' );
		echo '<section class="pandawoo-pro-admin" aria-label="' . esc_attr__( 'Overview', 'pandawoo-pro' ) . '">';
		echo '<div class="pandawoo-dashboard-grid">';
		if ( ! Editions::active( 'flow' ) ) self::subscription_cards();
		self::dashboard_card( __( 'FreeFinance review queue', 'pandawoo-pro' ), (string) $queue_review, __( 'Open FreeFinance', 'pandawoo-pro' ), admin_url( 'admin.php?page=pandawoo-pro-integrations&integration_tab=freefinance' ) );
		echo '</div><div class="pandawoo-dashboard-columns"><section class="contactpanda-card"><h2>' . esc_html__( 'Software and licenses', 'pandawoo-pro' ) . '</h2><p>' . esc_html( $license_available ? __( 'Panda Licensing is available. License keys, websites, current downloads, and rollback versions are managed centrally.', 'pandawoo-pro' ) : __( 'Panda Licensing is not active. Product assignments remain stored and become available when the license module is activated.', 'pandawoo-pro' ) ) . '</p>';
		if ( $license_available ) echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=cpls-licenses' ) ) . '">' . esc_html__( 'Open Panda Licensing', 'pandawoo-pro' ) . '</a>';
		echo '</section><section class="contactpanda-card"><h2>' . esc_html__( 'Next configuration steps', 'pandawoo-pro' ) . '</h2><ul class="pandawoo-task-list"><li><a href="' . esc_url( admin_url( 'admin.php?page=pandawoo-pro-settings&settings_tab=license' ) ) . '">' . esc_html__( 'Check license activation', 'pandawoo-pro' ) . '</a></li><li><a href="' . esc_url( admin_url( 'admin.php?page=pandawoo-pro-integrations&integration_tab=freefinance' ) ) . '">' . esc_html__( 'Test FreeFinance mappings', 'pandawoo-pro' ) . '</a></li><li><a href="' . esc_url( admin_url( 'admin.php?page=pandawoo-pro-document-templates' ) ) . '">' . esc_html__( 'Complete document templates', 'pandawoo-pro' ) . '</a></li></ul></section></div></section>';
	}

	public static function subscription_cards() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) return;
		if ( class_exists( 'PandaWoo_Pro_Subscriptions' ) && ! PandaWoo_Pro_Subscriptions::legacy_system_owns_subscriptions() ) {
			$summary = PandaWoo_Pro_Subscriptions::summary();
			$counts = $summary['counts'];
			self::dashboard_card( __( 'Active subscriptions', 'pandawoo-pro' ), (string) $counts['active'], __( 'Manage subscriptions', 'pandawoo-pro' ), admin_url( 'admin.php?page=contactpanda-woocommerce-subscriptions' ) );
			self::dashboard_card( __( 'Renewals in the next 30 days', 'pandawoo-pro' ), (string) absint( $summary['upcoming'] ), __( 'Open subscriptions', 'pandawoo-pro' ), admin_url( 'admin.php?page=contactpanda-woocommerce-subscriptions' ) );
			self::dashboard_card( __( 'Payment attention required', 'pandawoo-pro' ), (string) $counts['payment_due'], __( 'Review payments', 'pandawoo-pro' ), admin_url( 'admin.php?page=contactpanda-woocommerce-subscriptions&s=payment_due' ) );
		}
	}

	private static function dashboard_card( $title, $value, $action, $url ) {
		echo '<section class="contactpanda-card pandawoo-dashboard-card"><span>' . esc_html( $title ) . '</span><strong>' . esc_html( $value ) . '</strong><a href="' . esc_url( $url ) . '">' . esc_html( $action ) . '</a></section>';
	}

	public static function admin_assets( $hook ) {
		$page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- asset routing only.
		if ( 0 !== strpos( $page, 'pandawoo-pro' ) && 0 !== strpos( $page, 'pandawoo-flow' ) && 'pandawoo-settings' !== $page && ! \PandaWoo\Basic\Product_Search_Settings::is_filtersets_page() ) {
			return;
		}
		\PandaWoo\Basic\Settings_UI::enqueue();
		if ( defined( 'CONTACTPANDA_URL' ) && defined( 'CONTACTPANDA_ASSET_VERSION' ) ) {
			wp_enqueue_style( 'contactpanda-admin', CONTACTPANDA_URL . 'assets/contactpanda-admin.css', array(), CONTACTPANDA_ASSET_VERSION );
			wp_enqueue_script( 'contactpanda-admin-ui', CONTACTPANDA_URL . 'assets/contactpanda-admin-ui.js', array( 'wp-api-fetch' ), CONTACTPANDA_ASSET_VERSION, true );
			wp_enqueue_style( 'panda-editor-ui', CONTACTPANDA_URL . 'assets/panda-editor-ui.css', array( 'contactpanda-admin' ), CONTACTPANDA_ASSET_VERSION );
			wp_enqueue_script( 'panda-editor-ui', CONTACTPANDA_URL . 'assets/panda-editor-ui.js', array( 'contactpanda-admin-ui' ), CONTACTPANDA_ASSET_VERSION, true );
			// ContactPanda normally localizes the shared controls only on its own
			// menu pages. PandaWoo is a family screen as well, so provide the same
			// central theme palette here. Without this bridge the globe button has
			// no colors and is hidden by the shared picker.
			wp_localize_script(
				'contactpanda-admin-ui',
				'CONTACTPANDA_ADMIN_UI',
				array(
					'themeColors' => self::detected_theme_colors(),
					'i18n'        => array(
						'chooseColor'  => __( 'Select color', 'pandawoo-pro' ),
						'colorValue'   => __( 'Color value', 'pandawoo-pro' ),
						'themeColors'  => __( 'Theme and template colors', 'pandawoo-pro' ),
						'invalidColor' => __( 'Enter a valid HEX, RGB, or RGBA color.', 'pandawoo-pro' ),
						'chooseImage'  => __( 'Select image', 'pandawoo-pro' ),
						'useImage'     => __( 'Use image', 'pandawoo-pro' ),
						'dropImage'    => __( 'Click or drop an image here', 'pandawoo-pro' ),
						'changeImage'  => __( 'Change image', 'pandawoo-pro' ),
						'removeImage'  => __( 'Remove image', 'pandawoo-pro' ),
					),
				)
			);
		} else {
			wp_enqueue_style( 'panda-action-buttons', \PandaWoo\Basic\Editions::asset( 'panda-action-buttons.css' ), array(), PANDAWOO_SHARED_ASSET_VERSION );
			wp_enqueue_script( 'pandawoo-action-buttons', \PandaWoo\Basic\Editions::asset( 'panda-action-buttons.js' ), array(), PANDAWOO_SHARED_ASSET_VERSION, true );
			wp_enqueue_style( 'panda-editor-ui', \PandaWoo\Basic\Editions::asset( 'panda-editor-ui.css' ), array(), PANDAWOO_SHARED_ASSET_VERSION );
			wp_enqueue_script( 'panda-editor-ui', \PandaWoo\Basic\Editions::asset( 'panda-editor-ui.js' ), array(), PANDAWOO_SHARED_ASSET_VERSION, true );
		}
		// Always load the small PandaWoo adapter. ContactPanda may provide the base
		// control library, but it cannot know about color fields added by a newer
		// PandaWoo release. The adapter enhances only controls that are still raw.
		$control_dependencies = array( 'wp-api-fetch' );
		if ( wp_script_is( 'contactpanda-admin-ui', 'enqueued' ) ) $control_dependencies[] = 'contactpanda-admin-ui';
		wp_enqueue_script( 'pandawoo-admin-controls', \PandaWoo\Basic\Editions::asset( 'panda-admin-controls.js' ), $control_dependencies, PANDAWOO_SHARED_ASSET_VERSION, true );
		wp_localize_script(
			'pandawoo-admin-controls',
			'PANDAWOO_ADMIN_UI',
			array(
				'chooseImage'         => __( 'Select image', 'pandawoo-pro' ),
				'useImage'            => __( 'Use image', 'pandawoo-pro' ),
				'dropImage'           => __( 'Click or drop an image here', 'pandawoo-pro' ),
				'imageFormats'        => __( 'JPG, PNG, WebP or SVG', 'pandawoo-pro' ),
				'image'               => __( 'Image', 'pandawoo-pro' ),
				'changeImage'         => __( 'Change image', 'pandawoo-pro' ),
				'editImage'           => __( 'Edit image', 'pandawoo-pro' ),
				'removeImage'         => __( 'Remove image', 'pandawoo-pro' ),
				'selectedImage'       => __( 'Selected image', 'pandawoo-pro' ),
				'externalImage'       => __( 'Link external image', 'pandawoo-pro' ),
				'externalImagePrompt' => __( 'Enter the external image URL:', 'pandawoo-pro' ),
				'uploading'           => __( 'Uploading image…', 'pandawoo-pro' ),
				'uploadFailed'        => __( 'The image could not be uploaded.', 'pandawoo-pro' ),
			)
		);
		wp_add_inline_script( 'pandawoo-admin-controls', 'window.PandaWooAdminPalette=' . wp_json_encode( self::detected_theme_colors() ) . ';', 'before' );
		wp_enqueue_style( 'pandawoo-pro-admin', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-admin.css' ), array(), PANDAWOO_SHARED_ASSET_VERSION );
		wp_enqueue_style( 'pandawoo-pro-workspace', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-workspace.css' ), array( 'pandawoo-pro-admin' ), PANDAWOO_SHARED_ASSET_VERSION );
		wp_enqueue_style( 'pandawoo-pro-settings', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-settings.css' ), array( 'pandawoo-pro-admin' ), PANDAWOO_SHARED_ASSET_VERSION );
		if ( 'pandawoo-pro-shop-builder' === $page ) {
			$layout_version = defined( 'PANDAWOO_FLOW_ASSET_VERSION' ) ? PANDAWOO_FLOW_ASSET_VERSION : PANDAWOO_SHARED_ASSET_VERSION;
			wp_enqueue_editor();
			wp_enqueue_media();
			wp_enqueue_style( 'pandawoo-pro-layout-editor', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-layout-editor.css' ), array( 'pandawoo-pro-admin' ), $layout_version );
			wp_enqueue_style( 'pandawoo-pro-editor-workspaces', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-editor-workspaces.css' ), array( 'pandawoo-pro-layout-editor' ), PANDAWOO_SHARED_ASSET_VERSION );
			wp_enqueue_script( 'panda-rich-text', PANDAWOO_SHARED_URL . 'assets/panda-rich-text.js', array( 'jquery' ), PANDAWOO_BASIC_VERSION, true );
			if ( function_exists( 'wp_get_global_settings' ) ) {
				$panda_fonts = wp_get_global_settings( array( 'typography', 'fontFamilies', 'theme' ) );
				$panda_names = array();
				foreach ( (array) $panda_fonts as $panda_font ) {
					if ( ! empty( $panda_font['fontFamily'] ) ) $panda_names[] = trim( explode( ',', $panda_font['fontFamily'] )[0], " \"'" );
				}
				wp_add_inline_script( 'panda-rich-text', 'window.PandaEditorFonts=' . wp_json_encode( $panda_names, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
			}
			wp_enqueue_script( 'pandawoo-pro-layout-editor', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-layout-editor.js' ), array( 'panda-rich-text', 'jquery', 'editor', 'pandawoo-admin-controls', 'panda-editor-ui' ), $layout_version, true );
		}
	}

	public static function admin_body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'product' === $screen->post_type && ! empty( self::settings()['independent_product_scroll'] ) ) $classes .= ' pandawoo-independent-product-scroll';
		return $classes;
	}

	public static function render_presentation() {
		self::redirect_legacy_presentation();
		self::guard_admin();
		echo '<div class="wrap pandawoo-pro-admin"><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=pandawoo-flow-settings&settings_tab=appearance' ) ) . '">' . esc_html__( 'Open appearance settings', 'pandawoo-pro' ) . '</a></p></div>';
	}

	public static function redirect_legacy_presentation() {
		if ( ! is_admin() || 'pandawoo-pro-presentation' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compatibility navigation only.
		self::guard_admin();
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'cart' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( ! in_array( $tab, array( 'cart', 'checkout', 'shop-loop', 'product-page' ), true ) ) $tab = 'cart';
		wp_safe_redirect( add_query_arg( array( 'page' => \PandaWoo\Basic\Shop_Settings::PAGE, 'settings_tab' => 'appearance', 'appearance_section' => $tab ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function render_appearance_section( $tab, $settings ) {
		if ( 'cart' === $tab ) {
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Cart', 'pandawoo-pro' ) . '</h2>';
		echo '<p>' . esc_html__( 'WooCommerce continues to control the cart, prices, taxes, shipping, validation, payment methods, orders, and sessions. PandaWoo provides the selected cart and checkout layouts.', 'pandawoo-pro' ) . '</p>';
		echo '<div class="contactpanda-setting-row"><strong>' . esc_html__( 'Cart layout', 'pandawoo-pro' ) . '</strong><div class="contactpanda-style-switch">';
		self::radio_card( 'cart_layout', 'standard', __( 'WooCommerce standard cart', 'pandawoo-pro' ), __( 'Keep the cart page and layout currently configured in WooCommerce.', 'pandawoo-pro' ), $settings );
		self::radio_card( 'cart_layout', 'contactpanda', __( 'PandaWoo cart', 'pandawoo-pro' ), __( 'PandaWoo takes over the cart layout and uses WooCommerce for products, shipping and totals.', 'pandawoo-pro' ), $settings );
		echo '</div></div>';
		self::textarea( 'cart_css', __( 'Custom CSS', 'pandawoo-pro' ), __( 'Loaded only on the WooCommerce cart page.', 'pandawoo-pro' ), $settings );
		echo '</section>';
		} elseif ( 'checkout' === $tab ) {
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Checkout', 'pandawoo-pro' ) . '</h2><div class="contactpanda-setting-row"><strong>' . esc_html__( 'Checkout layout', 'pandawoo-pro' ) . '</strong>';
		echo '<div class="contactpanda-style-switch">';
		self::radio_card( 'checkout_layout', 'standard', __( 'WooCommerce standard checkout', 'pandawoo-pro' ), __( 'Keep the checkout page and layout currently configured in WooCommerce.', 'pandawoo-pro' ), $settings );
		self::radio_card( 'checkout_layout', 'contactpanda', __( 'PandaWoo checkout', 'pandawoo-pro' ), __( 'PandaWoo takes over the checkout layout. WooCommerce and the enabled payment methods process the order.', 'pandawoo-pro' ), $settings );
		echo '</div></div>';
		echo '<div class="contactpanda-setting-row"><strong>' . esc_html__( 'PandaWoo checkout flow', 'pandawoo-pro' ) . '</strong><div class="contactpanda-style-switch">';
		self::radio_card( 'checkout_flow', 'accordion', __( 'Editable sections', 'pandawoo-pro' ), __( 'Show the checkout in expandable sections. Completed sections can be opened again at any time.', 'pandawoo-pro' ), $settings );
		self::radio_card( 'checkout_flow', 'steps', __( 'Multi-step checkout', 'pandawoo-pro' ), __( 'Guide customers through contact, addresses, and payment with a progress indicator.', 'pandawoo-pro' ), $settings );
		echo '</div></div>';
		self::checkbox( 'express_checkout', __( 'Show express payment buttons', 'pandawoo-pro' ), __( 'Show Apple Pay, Google Pay, PayPal Express, and similar buttons when an installed payment provider supplies them. Disable this option to hide only the express buttons; regular checkout payment methods remain available.', 'pandawoo-pro' ), $settings );
		self::textarea( 'checkout_css', __( 'Custom CSS', 'pandawoo-pro' ), __( 'Loaded only on the WooCommerce checkout page.', 'pandawoo-pro' ), $settings );
		echo '</section>';
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Customer account at checkout', 'pandawoo-pro' ) . '</h2>';
		self::checkbox( 'guest_account', __( 'Offer account registration to guests', 'pandawoo-pro' ), __( 'WooCommerce creates the customer account only when the guest explicitly selects the account option.', 'pandawoo-pro' ), $settings );
		self::text( 'guest_account_description', __( 'Account registration information', 'pandawoo-pro' ), $settings );
		echo '</section>';
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Digital content and withdrawal right', 'pandawoo-pro' ) . '</h2>';
		self::checkbox( 'digital_consent_enabled', __( 'Request the express consent for immediate digital provision', 'pandawoo-pro' ), __( 'Automatically applies to downloadable products. Individual products can override the automatic classification.', 'pandawoo-pro' ), $settings );
		echo '<div class="contactpanda-setting-row"><label for="pandawoo-digital-behavior"><strong>' . esc_html__( 'Without consent', 'pandawoo-pro' ) . '</strong></label><select id="pandawoo-digital-behavior" name="' . esc_attr( self::OPTION ) . '[digital_consent_behavior]"><option value="require"' . selected( $settings['digital_consent_behavior'], 'require', false ) . '>' . esc_html__( 'Do not allow the immediate order', 'pandawoo-pro' ) . '</option><option value="delay"' . selected( $settings['digital_consent_behavior'], 'delay', false ) . '>' . esc_html__( 'Allow the order and delay the download', 'pandawoo-pro' ) . '</option></select></div>';
		echo '<div class="contactpanda-setting-row"><label for="pandawoo-digital-delay"><strong>' . esc_html__( 'Delay in days', 'pandawoo-pro' ) . '</strong></label><input id="pandawoo-digital-delay" type="number" min="1" max="30" name="' . esc_attr( self::OPTION ) . '[digital_consent_delay_days]" value="' . esc_attr( $settings['digital_consent_delay_days'] ) . '"><p class="description">' . esc_html__( 'Used only when orders without consent are allowed.', 'pandawoo-pro' ) . '</p></div>';
		self::textarea( 'digital_consent_text_at', __( 'Text for Austria', 'pandawoo-pro' ), __( 'The wording and its version are stored with the order.', 'pandawoo-pro' ), $settings );
		self::textarea( 'digital_consent_text_de', __( 'Text for Germany', 'pandawoo-pro' ), __( 'The wording and its version are stored with the order.', 'pandawoo-pro' ), $settings );
		self::textarea( 'digital_consent_text_default', __( 'Text for other countries', 'pandawoo-pro' ), __( 'Use a legally reviewed translation for the countries you sell to.', 'pandawoo-pro' ), $settings );
		echo '</section>';
		} elseif ( 'shop-loop' === $tab ) {
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Shop loop', 'pandawoo-pro' ) . '</h2>';
		self::checkbox( 'featured_first', __( 'Show featured products first', 'pandawoo-pro' ), __( 'Featured products are prioritized in the normal shop ordering.', 'pandawoo-pro' ), $settings );
		self::checkbox( 'category_headings', __( 'Prepare category headings', 'pandawoo-pro' ), __( 'Marks the shop loop for category-based sections that can be styled by the theme or a later layout module.', 'pandawoo-pro' ), $settings );
		echo '<div class="contactpanda-setting-row"><strong>' . esc_html__( 'Variable product price display', 'pandawoo-pro' ) . '</strong><div class="contactpanda-style-switch">';
		self::radio_card( 'variable_price_display', 'range', __( 'From – to', 'pandawoo-pro' ), __( 'Show the lowest and highest variation price in the shop loop.', 'pandawoo-pro' ), $settings );
		self::radio_card( 'variable_price_display', 'from', __( 'From price', 'pandawoo-pro' ), __( 'Show only the lowest variation price prefixed with “From”.', 'pandawoo-pro' ), $settings );
		echo '</div></div>';
		self::checkbox( 'hide_free_products', __( 'Hide free products in the shop', 'pandawoo-pro' ), __( 'Products with a price of zero are excluded from the normal shop loop and category archives.', 'pandawoo-pro' ), $settings );
		self::textarea( 'shop_loop_css', __( 'Custom CSS', 'pandawoo-pro' ), __( 'Loaded only in product archives and the shop loop.', 'pandawoo-pro' ), $settings ); echo '</section>';
		} else {
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Product page', 'pandawoo-pro' ) . '</h2>';
		self::checkbox( 'show_product_sku', __( 'Show SKU', 'pandawoo-pro' ), __( 'Keep the WooCommerce product number visible.', 'pandawoo-pro' ), $settings );
		self::checkbox( 'show_product_stock', __( 'Show stock status', 'pandawoo-pro' ), __( 'Keep the WooCommerce stock information visible.', 'pandawoo-pro' ), $settings );
		self::checkbox( 'show_related_products', __( 'Show related products', 'pandawoo-pro' ), __( 'Keep the WooCommerce related-products section visible.', 'pandawoo-pro' ), $settings );
		self::textarea( 'product_css', __( 'Custom CSS', 'pandawoo-pro' ), __( 'Loaded only on WooCommerce product pages.', 'pandawoo-pro' ), $settings ); echo '</section>';
		}
	}

	public static function render_shop_builder() {
		self::guard_admin();
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'shop-loop' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( ! in_array( $tab, array( 'shop-loop', 'product-page' ), true ) ) $tab = 'shop-loop';
		echo '<div class="wrap pandawoo-pro-admin"><h1>' . esc_html__( 'Shop builder', 'pandawoo-pro' ) . '</h1>';
		self::shop_builder_tabs( $tab );
		if ( class_exists( 'PandaWoo_Pro_Visual_Layouts' ) ) PandaWoo_Pro_Visual_Layouts::render_editor( $tab );
		echo '</div>';
	}

	public static function render_settings( $embedded_tab = '' ) {
		$settings = self::settings();
		$page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
		$tab = sanitize_key( wp_unslash( $_GET['settings_tab'] ?? '' ) );
		$flow = '' !== $embedded_tab || ( Editions::active( 'flow' ) && ( ! Editions::active( 'pro' ) || 'pandawoo-flow-settings' === $page || in_array( $tab, array( 'general', 'appearance' ), true ) ) );
		$tab = $embedded_tab ?: $tab;
		$tabs = $flow ? array( 'general', 'appearance' ) : array( 'documents', 'license', 'migration', 'log', 'eu_vat' );
		if ( ! in_array( $tab, $tabs, true ) ) $tab = ! $flow && ! current_user_can( 'manage_options' ) ? 'migration' : $tabs[0];
		if(in_array($tab,array('migration','eu_vat'),true)){if(!current_user_can('manage_woocommerce'))wp_die(esc_html__('You do not have permission.','pandawoo-pro'));}else self::guard_admin();
		$appearance_section = sanitize_key( wp_unslash( $_GET['appearance_section'] ?? 'overview' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( ! in_array( $appearance_section, array( 'overview', 'cart', 'checkout' ), true ) ) $appearance_section = 'overview';
		echo '<div class="' . ( $embedded_tab ? 'pandawoo-pro-admin' : 'wrap pandawoo-pro-admin' ) . '">';
		if ( ! $embedded_tab ) {
			echo '<h1>' . esc_html__( 'Settings', 'pandawoo-pro' ) . '</h1>';
			self::settings_tabs( $tab, $flow );
		}
		if('migration'===$tab){PandaWoo_Pro_Migration_Assistant::render();echo '</div>';return;}if('eu_vat'===$tab){PandaWoo_Pro_EU_VAT::render();echo '</div>';return;}if('log'===$tab){self::render_log();echo '</div>';return;}
		if ( 'license' === $tab ) {
			PandaWoo_Pro_License::render_settings();
			echo '</div>';
			return;
		}
		echo '<form method="post" action="options.php">';
		settings_fields( $flow ? 'pandawoo_flow' : 'pandawoo_pro' );
		if ( 'general' === $tab ) {
			self::hidden_settings( $settings, array( 'independent_product_scroll' ) );
			echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'General settings', 'pandawoo-pro' ) . '</h2>';

			echo '<div class="contactpanda-setting-row"><label for="pandawoo-independent-product-scroll"><strong>' . esc_html__( 'Scroll product columns independently', 'pandawoo-pro' ) . '</strong></label><label><input type="checkbox" id="pandawoo-independent-product-scroll" name="' . esc_attr( self::OPTION ) . '[independent_product_scroll]" value="1"' . checked( ! empty( $settings['independent_product_scroll'] ), true, false ) . '> ' . esc_html__( 'Keep the product content and the right sidebar independently scrollable on large screens.', 'pandawoo-pro' ) . '</label><p class="description">' . esc_html__( 'On tablets, phones, and print views, WordPress continues to use normal page scrolling.', 'pandawoo-pro' ) . '</p></div></section>';
			\PandaWoo\Basic\Settings_UI::save();
			echo '</form></div>';
			return;
		}
		if ( 'appearance' === $tab ) {
			self::appearance_sections( $appearance_section );
			$visible = 'overview' === $appearance_section ? array( 'checkout_style' ) : self::presentation_keys( $appearance_section );
			self::hidden_settings( $settings, $visible );
			if ( 'overview' !== $appearance_section ) {
				self::render_appearance_section( $appearance_section, $settings );
				\PandaWoo\Basic\Settings_UI::save();
				echo '</form></div>';
				return;
			}
			$theme = wp_get_theme();
			$theme_name = $theme->get( 'Name' ) ?: $theme->get_stylesheet();
			$active = 'theme' === $settings['checkout_style'];
			echo '<section class="contactpanda-card contactpanda-settings-card contactpanda-theme-settings"><h2>' . esc_html__( 'Appearance', 'pandawoo-pro' ) . '</h2>';
			echo '<div class="contactpanda-active-theme"><span><strong>' . esc_html__( 'Active theme', 'pandawoo-pro' ) . '</strong><small>' . esc_html( $theme_name ) . '</small></span><span class="pandawoo-status is-active">' . esc_html( $active ? sprintf( __( '%s theme style', 'pandawoo-pro' ), $theme_name ) : __( 'PandaWoo style', 'pandawoo-pro' ) ) . '</span></div>';
			if ( defined( 'CONTACTPANDA_VERSION' ) || class_exists( 'ContactPanda_Basic_Newsletters' ) ) echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The central design and theme color selection is inherited from ContactPanda Basic. PandaWoo uses the same controls and palette.', 'pandawoo-pro' ) . '</p></div>';
			echo '<p class="description">' . esc_html__( 'PandaWoo can inherit the theme typography, colors, form fields, buttons, borders, corner radii, and spacing. Its functional layout remains intact.', 'pandawoo-pro' ) . '</p><div class="contactpanda-style-switch">';
			echo '<label class="contactpanda-style-option"><input type="radio" name="' . esc_attr( self::OPTION ) . '[checkout_style]" value="contactpanda"' . checked( ! $active, true, false ) . '><span><strong>' . esc_html__( 'PandaWoo style', 'pandawoo-pro' ) . '</strong><small>' . esc_html__( 'Use the clear PandaWoo shop and account design.', 'pandawoo-pro' ) . '</small></span></label>';
			echo '<label class="contactpanda-style-option"><input type="radio" name="' . esc_attr( self::OPTION ) . '[checkout_style]" value="theme"' . checked( $active, true, false ) . '><span><strong>' . esc_html( sprintf( __( '%s theme style', 'pandawoo-pro' ), $theme_name ) ) . '</strong><small>' . esc_html__( 'Inherit compatible typography, colors, fields, buttons, borders, and spacing from the active theme.', 'pandawoo-pro' ) . '</small><span class="contactpanda-style-theme-colors">';
			foreach ( self::detected_theme_colors() as $color ) echo '<i title="' . esc_attr( $color ) . '" style="background:' . esc_attr( $color ) . '"></i>';
			echo '</span></span></label></div></section>';
		} else {
			self::hidden_settings( $settings, array( 'invoice_module_enabled', 'invoice_provider', 'invoice_template_mode' ) );
			echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html__( 'Documents and invoices', 'pandawoo-pro' ) . '</h2>';
			self::checkbox( 'invoice_module_enabled', __( 'Enable document integration', 'pandawoo-pro' ), __( 'The selected invoice system remains responsible for invoice numbers, creation, taxes, cancellations, storage, and email attachments.', 'pandawoo-pro' ), $settings );
			echo '<div class="contactpanda-setting-row"><label for="pandawoo-invoice-provider"><strong>' . esc_html__( 'Existing invoice system', 'pandawoo-pro' ) . '</strong></label><select id="pandawoo-invoice-provider" name="' . esc_attr( self::OPTION ) . '[invoice_provider]">';
			foreach ( self::invoice_providers() as $value => $label ) echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['invoice_provider'], $value, false ) . '>' . esc_html( $label ) . '</option>';
			echo '</select><p class="description">' . esc_html__( 'PandaWoo does not replace the invoice system. The selected system continues to create, number, store, cancel, and send invoices.', 'pandawoo-pro' ) . '</p></div>';
			echo '<div class="contactpanda-setting-row"><label for="pandawoo-invoice-template-mode"><strong>' . esc_html__( 'Invoice appearance', 'pandawoo-pro' ) . '</strong></label><select id="pandawoo-invoice-template-mode" name="' . esc_attr( self::OPTION ) . '[invoice_template_mode]"><option value="provider"' . selected( $settings['invoice_template_mode'], 'provider', false ) . '>' . esc_html__( 'Use the provider template', 'pandawoo-pro' ) . '</option><option value="pandawoo"' . selected( $settings['invoice_template_mode'], 'pandawoo', false ) . '>' . esc_html__( 'Use a PandaWoo document template', 'pandawoo-pro' ) . '</option></select><p class="description">' . esc_html__( 'With German Market, only the visual invoice-content template is replaced. German Market continues to own numbering and the complete invoice workflow.', 'pandawoo-pro' ) . '</p></div>';
			if ( 'german_market' === $settings['invoice_provider'] && 'pandawoo' === $settings['invoice_template_mode'] ) echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Data and processing: German Market – Design: PandaWoo', 'pandawoo-pro' ) . '</strong></p></div>';
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Only the visual content template can be supplied by PandaWoo. Existing invoices and the provider archive remain unchanged.', 'pandawoo-pro' ) . '</p></div></section>';
		}
		\PandaWoo\Basic\Settings_UI::save();
		echo '</form></div>';
	}

	private static function settings_tabs( $active, $flow ) {
		$tabs = array( 'general' => __( 'General settings', 'pandawoo-pro' ), 'appearance' => __( 'Appearance', 'pandawoo-pro' ), 'documents' => __( 'Documents and invoices', 'pandawoo-pro' ), 'license' => __( 'License and automatic updates', 'pandawoo-pro' ) );
		$tabs['migration']=__('Migration assistant','pandawoo-pro');$tabs['eu_vat']=__('EU VAT rates','pandawoo-pro');$tabs['log']=__('Activity log','pandawoo-pro');if(!current_user_can('manage_options'))$tabs=array_intersect_key($tabs,array_flip(array('migration','eu_vat')));
		$pages = $flow ? array( 'general', 'appearance' ) : array( 'documents', 'license', 'migration', 'log', 'eu_vat' );
		$tabs = array_intersect_key( $tabs, array_flip( $pages ) );
		$page = $flow ? 'pandawoo-flow-settings' : 'pandawoo-pro-settings';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) echo '<a class="nav-tab ' . ( $active === $key ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => $page, 'settings_tab' => $key ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
		echo '</nav>';
	}

	private static function appearance_sections( $active ) {
		$tabs = array(
			'overview'     => __( 'Overview', 'pandawoo-pro' ),
			'cart'          => __( 'Cart', 'pandawoo-pro' ),
			'checkout'      => __( 'Checkout', 'pandawoo-pro' ),
		);
		echo '<nav class="nav-tab-wrapper pandawoo-settings-subtabs">';
		foreach ( $tabs as $key => $label ) echo '<a class="nav-tab ' . ( $active === $key ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => \PandaWoo\Basic\Shop_Settings::PAGE, 'settings_tab' => 'appearance', 'appearance_section' => $key ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
		echo '</nav>';
	}

	private static function layout_source_settings( $context, $title, $current, $theme_name ) {
		$key = 'product-page' === $context ? 'product_page_layout_source' : 'shop_loop_layout_source';
		echo '<section class="contactpanda-card contactpanda-settings-card"><h2>' . esc_html( $title ) . '</h2><p class="description">' . esc_html__( 'Choose exactly one owner for this layout. The selection is changed only here.', 'pandawoo-pro' ) . '</p><div class="contactpanda-style-switch">';
		$options = array(
			'woocommerce' => array( __( 'WooCommerce standard', 'pandawoo-pro' ), __( 'Restore the canonical WooCommerce template hooks.', 'pandawoo-pro' ) ),
			'theme' => array( sprintf( __( '%s theme layout', 'pandawoo-pro' ), $theme_name ), __( 'Leave the complete layout to the active theme or its builder.', 'pandawoo-pro' ) ),
			'pandawoo' => array( __( 'PandaWoo layout', 'pandawoo-pro' ), __( 'Use the published layout from the PandaWoo Shop builder.', 'pandawoo-pro' ) ),
		);
		foreach ( $options as $value => $labels ) echo '<label class="contactpanda-style-option"><input type="radio" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"' . checked( $current, $value, false ) . '><span><strong>' . esc_html( $labels[0] ) . '</strong><small>' . esc_html( $labels[1] ) . '</small></span></label>';
		echo '</div><p><a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'pandawoo-pro-shop-builder', 'tab' => $context ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Open Shop builder', 'pandawoo-pro' ) . '</a></p></section>';
	}

	public static function detected_theme_colors() {
		if ( class_exists( 'ContactPanda_Basic_Newsletters' ) && is_callable( array( 'ContactPanda_Basic_Newsletters', 'detected_theme_colors' ) ) ) return array_slice( ContactPanda_Basic_Newsletters::detected_theme_colors(), 0, 8 );
		$colors = array();
		if ( function_exists( 'wp_get_global_settings' ) ) {
			$palette = wp_get_global_settings( array( 'color', 'palette' ) );
			foreach ( (array) ( $palette['theme'] ?? $palette ) as $entry ) if ( ! empty( $entry['color'] ) && sanitize_hex_color( $entry['color'] ) ) $colors[] = sanitize_hex_color( $entry['color'] );
		}
		foreach ( array( 'accent_color', 'primary_color', 'content_bg_color', 'header_bg_color' ) as $mod ) { $color = sanitize_hex_color( get_theme_mod( $mod, '' ) ); if ( $color ) $colors[] = $color; }
		return array_slice( array_values( array_unique( $colors ?: array( '#3858e9', '#243342', '#ffffff' ) ) ), 0, 8 );
	}

	public static function render_integrations() {
		self::guard_admin();
		$active = sanitize_key( wp_unslash( $_GET['integration_tab'] ?? 'overview' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tabs = array( 'overview' => __( 'Overview', 'pandawoo-pro' ), 'freefinance' => __( 'FreeFinance', 'pandawoo-pro' ), 'sevdesk' => __( 'sevdesk', 'pandawoo-pro' ), 'export' => __( 'Accounting export', 'pandawoo-pro' ) );
		if ( ! isset( $tabs[ $active ] ) ) $active = 'overview';
		echo '<div class="wrap pandawoo-pro-admin"><h1>' . esc_html__( 'Accounting', 'pandawoo-pro' ) . '</h1><p>' . esc_html__( 'Connections to accounting, invoicing, and other external systems are managed here.', 'pandawoo-pro' ) . '</p><nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) echo '<a class="nav-tab ' . ( $active === $key ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => 'pandawoo-pro-integrations', 'integration_tab' => $key ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
		echo '</nav>';
		if ( 'freefinance' === $active ) {
			PandaWoo_Pro_FreeFinance::render();
		} elseif ( 'export' === $active ) {
			PandaWoo_Pro_Accounting_Export::render();
		} elseif ( 'sevdesk' === $active ) {
			if ( is_callable( array( 'PandaWoo_Pro_Accounting_Export', 'render_sevdesk' ) ) ) PandaWoo_Pro_Accounting_Export::render_sevdesk();
			else PandaWoo_Pro_Accounting_Export::render();
		} else {
			$country = PandaWoo_Pro_Accounting_Export::company_country();
			$policy = PandaWoo_Pro_Accounting_Export::provider_policy( $country );
			echo '<section class="contactpanda-card"><h2>' . esc_html__( 'Country-based recommendation', 'pandawoo-pro' ) . '</h2><p><strong>' . esc_html__( 'Company country', 'pandawoo-pro' ) . ':</strong> <code>' . esc_html( $country ?: '—' ) . '</code></p><p>' . esc_html( 'AT' === $country ? __( 'FreeFinance and sevdesk are relevant direct destinations. EU VAT remains a separate WooCommerce responsibility.', 'pandawoo-pro' ) : ( 'DE' === $country ? __( 'sevdesk is the relevant direct destination. EU VAT remains a separate WooCommerce responsibility.', 'pandawoo-pro' ) : __( 'No country-specific direct connector is enabled. Use the universal CSV/XML/UBL handover.', 'pandawoo-pro' ) ) ) . '</p></section>';
			$providers = array( array( 'WooCommerce', true, __( 'WooCommerce remains the authoritative source for products, orders, taxes, payments, and customers.', 'pandawoo-pro' ) ), array( 'FreeFinance', in_array( 'freefinance', $policy, true ) && PandaWoo_Pro_FreeFinance::available(), in_array( 'freefinance', $policy, true ) ? __( 'Direct synchronization of invoices, customers, products, and payments for Austrian companies.', 'pandawoo-pro' ) : __( 'FreeFinance is not offered as a country-specific destination for this company country.', 'pandawoo-pro' ) ), array( 'sevdesk', in_array( 'sevdesk', $policy, true ) && (bool) apply_filters( 'pandawoo_pro_sevdesk_available', defined( 'PANDAWOO_SEVDESK_API_TOKEN' ) && PANDAWOO_SEVDESK_API_TOKEN ), in_array( 'sevdesk', $policy, true ) ? __( 'Connection check and accounting export for Austrian and German companies.', 'pandawoo-pro' ) : __( 'sevdesk is not offered as a country-specific destination for this company country.', 'pandawoo-pro' ) ), array( __( 'Accounting export', 'pandawoo-pro' ), true, __( 'Country-neutral ZIP handover with CSV and UBL 2.1 exchange data.', 'pandawoo-pro' ) ) );
			echo '<div class="pandawoo-integration-grid">'; foreach ( $providers as $provider ) echo '<section class="contactpanda-card"><h2>' . esc_html( $provider[0] ) . '</h2><p><span class="pandawoo-status ' . ( $provider[1] ? 'is-active' : '' ) . '">' . esc_html( $provider[1] ? __( 'Available', 'pandawoo-pro' ) : __( 'Not connected', 'pandawoo-pro' ) ) . '</span></p><p>' . esc_html( $provider[2] ) . '</p></section>'; echo '</div>';
		}
		echo '</div>';
	}

	public static function render_log() {
		self::guard_admin(); $rows = array_reverse( (array) get_option( self::LOG_OPTION, array() ) );
		echo '<div class="wrap pandawoo-pro-admin"><h1>' . esc_html__( 'Activity log', 'pandawoo-pro' ) . '</h1><p>' . esc_html__( 'Important configuration changes in PandaWoo Pro are recorded here.', 'pandawoo-pro' ) . '</p><section class="contactpanda-card"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Event', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'User', 'pandawoo-pro' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) echo '<tr><td>' . esc_html( $row['time'] ?? '' ) . '</td><td>' . esc_html( $row['event'] ?? '' ) . '</td><td>' . esc_html( $row['user'] ?? '' ) . '</td></tr>';
		if ( ! $rows ) echo '<tr><td colspan="3">' . esc_html__( 'No activity has been recorded yet.', 'pandawoo-pro' ) . '</td></tr>'; echo '</tbody></table></section></div>';
	}

	private static function radio_card( $key, $value, $label, $description, $settings ) {
		echo '<label class="contactpanda-style-option"><input type="radio" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"' . checked( $settings[ $key ], $value, false ) . '><span><strong>' . esc_html( $label ) . '</strong><small>' . esc_html( $description ) . '</small></span></label>';
	}

	private static function checkbox( $key, $label, $description, $settings ) {
		echo '<div class="contactpanda-setting-row">';
		\PandaWoo\Basic\Settings_UI::switch_control( self::OPTION . '[' . $key . ']', $label, ! empty( $settings[ $key ] ) );
		echo '<p class="description">' . esc_html( $description ) . '</p></div>';
	}

	private static function text( $key, $label, $settings ) {
		echo '<div class="contactpanda-setting-row"><label for="contactpanda-woocommerce-' . esc_attr( $key ) . '"><strong>' . esc_html( $label ) . '</strong></label><input id="contactpanda-woocommerce-' . esc_attr( $key ) . '" class="large-text" type="text" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $settings[ $key ] ) . '"></div>';
	}

	private static function textarea( $key, $label, $description, $settings ) {
		echo '<div class="contactpanda-setting-row"><label for="pandawoo-pro-' . esc_attr( $key ) . '"><strong>' . esc_html( $label ) . '</strong></label><p class="description">' . esc_html( $description ) . '</p><textarea class="large-text code" rows="8" id="pandawoo-pro-' . esc_attr( $key ) . '" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']">' . esc_textarea( $settings[ $key ] ) . '</textarea></div>';
	}

	private static function guard_admin() { if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'You do not have permission to view this page.', 'pandawoo-pro' ) ); }
	private static function shop_builder_tabs( $active ) {
		$tabs = array( 'shop-loop' => __( 'ShopLoop', 'pandawoo-pro' ), 'product-page' => __( 'Detail view', 'pandawoo-pro' ) );
		echo '<nav class="nav-tab-wrapper">'; foreach ( $tabs as $key => $label ) echo '<a class="nav-tab ' . ( $active === $key ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => 'pandawoo-pro-shop-builder', 'tab' => $key ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>'; echo '</nav>';
	}
	private static function presentation_keys( $tab ) {
		if ( 'cart' === $tab ) return array( 'cart_layout', 'cart_css' );
		if ( 'checkout' === $tab ) return array( 'checkout_layout', 'checkout_flow', 'express_checkout', 'guest_account', 'guest_account_description', 'digital_consent_enabled', 'digital_consent_behavior', 'digital_consent_delay_days', 'digital_consent_text_at', 'digital_consent_text_de', 'digital_consent_text_default', 'checkout_css' );
		if ( 'shop-loop' === $tab ) return array( 'featured_first', 'category_headings', 'variable_price_display', 'hide_free_products', 'shop_loop_css' );
		return array( 'show_product_sku', 'show_product_stock', 'show_related_products', 'product_css' );
	}
	private static function hidden_settings( $settings, $visible ) {
		foreach ( $settings as $key => $value ) { if ( in_array( $key, $visible, true ) || is_array( $value ) ) continue; echo '<input type="hidden" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '">'; }
	}
	private static function color( $key, $label, $settings ) { $colors = array_values( array_unique( array_merge( self::detected_theme_colors(), array( '#3858e9', '#243342', '#1d2327', '#ffffff', '#000000' ) ) ) ); echo '<label class="contactpanda-settings-color-field" data-colors="' . esc_attr( implode( ',', $colors ) ) . '"><span>' . esc_html( $label ) . '</span><input type="color" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $settings[ $key ] ) . '" data-contactpanda-color-value="' . esc_attr( $settings[ $key ] ) . '"></label>'; }
	private static function number_field( $key, $label, $settings, $min, $max ) { echo '<label><span>' . esc_html( $label ) . '</span><input type="number" min="' . esc_attr( $min ) . '" max="' . esc_attr( $max ) . '" name="' . esc_attr( self::OPTION ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $settings[ $key ] ) . '"></label>'; }
	public static function settings_updated( $old_value, $value, $option ) { unset( $old_value, $value, $option ); self::log( __( 'Settings changed', 'pandawoo-pro' ) ); }
	public static function log( $event ) { $rows = (array) get_option( self::LOG_OPTION, array() ); $user = wp_get_current_user(); $rows[] = array( 'time' => current_time( 'mysql' ), 'event' => sanitize_text_field( $event ), 'user' => $user && $user->exists() ? $user->display_name : __( 'System', 'pandawoo-pro' ) ); if ( count( $rows ) > 500 ) $rows = array_slice( $rows, -500 ); update_option( self::LOG_OPTION, $rows, false ); }

	private static function is_checkout_root() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return false;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) {
			return false;
		}
		return true;
	}

	private static function is_cart_root() {
		return function_exists( 'is_cart' ) && is_cart();
	}

	private static function is_account_surface() {
		return function_exists( 'is_account_page' ) && is_account_page() && function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'pandawoo-subscriptions' );
	}

	public static function featured_products_first( $clauses, $query ) {
		if ( is_admin() || ! $query->is_main_query() || empty( self::settings()['featured_first'] ) || ! function_exists( 'is_shop' ) || ( ! is_shop() && ! is_product_taxonomy() ) ) return $clauses;
		global $wpdb;
		$clauses['join'] .= " LEFT JOIN {$wpdb->term_relationships} pw_featured_rel ON {$wpdb->posts}.ID=pw_featured_rel.object_id LEFT JOIN {$wpdb->term_taxonomy} pw_featured_tax ON pw_featured_rel.term_taxonomy_id=pw_featured_tax.term_taxonomy_id AND pw_featured_tax.taxonomy='product_visibility' LEFT JOIN {$wpdb->terms} pw_featured_term ON pw_featured_tax.term_id=pw_featured_term.term_id";
		$clauses['groupby'] = $clauses['groupby'] ? $clauses['groupby'] . ", {$wpdb->posts}.ID" : "{$wpdb->posts}.ID";
		$clauses['orderby'] = "MAX(CASE WHEN pw_featured_term.slug='featured' THEN 1 ELSE 0 END) DESC" . ( $clauses['orderby'] ? ', ' . $clauses['orderby'] : '' );
		return $clauses;
	}

	public static function hide_free_products( $query ) {
		if ( is_admin() || ! $query->is_main_query() || empty( self::settings()['hide_free_products'] ) || ! function_exists( 'is_shop' ) || ( ! is_shop() && ! is_product_taxonomy() ) ) return;
		$meta_query = (array) $query->get( 'meta_query' );
		$meta_query[] = array( 'key' => '_price', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC' );
		$query->set( 'meta_query', $meta_query );
	}

	public static function variable_loop_price( $price_html, $product ) {
		if ( is_admin() || ! $product instanceof WC_Product_Variable || ! function_exists( 'is_shop' ) || ( ! is_shop() && ! is_product_taxonomy() ) ) return $price_html;
		$prices = $product->get_variation_prices( true );
		if ( empty( $prices['price'] ) ) return $price_html;
		$minimum = (float) current( $prices['price'] );
		$maximum = (float) end( $prices['price'] );
		if ( $minimum === $maximum ) return wc_price( $minimum ) . $product->get_price_suffix();
		if ( 'from' === self::settings()['variable_price_display'] ) return sprintf( esc_html__( 'From %s', 'pandawoo-pro' ), wc_price( $minimum ) ) . $product->get_price_suffix();
		return sprintf( esc_html__( '%1$s – %2$s', 'pandawoo-pro' ), wc_price( $minimum ), wc_price( $maximum ) ) . $product->get_price_suffix();
	}

	public static function commerce_content( $content ) {
		if ( is_admin() || wp_doing_ajax() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( PandaWoo_Purchase_Layout::owns( 'checkout' ) ) {
			return '<div class="pandawoo-pro-shell">' . do_shortcode( '[woocommerce_checkout]' ) . '</div>';
		}
		if ( PandaWoo_Purchase_Layout::owns( 'cart' ) ) {
			return '<div class="contactpanda-cart-shell">' . do_shortcode( '[woocommerce_cart]' ) . '</div>';
		}
		return $content;
	}

	public static function body_classes( $classes ) {
		$settings = self::settings();
		$is_woo_surface = ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) || self::is_checkout_root() || self::is_cart_root() || ( function_exists( 'is_account_page' ) && is_account_page() );
		if ( $is_woo_surface ) {
			$classes[] = 'theme' === $settings['checkout_style'] ? 'pandawoo-pro-theme' : 'pandawoo-pro-neutral';
			if ( 'theme' === $settings['checkout_style'] && $settings['theme_stylesheet'] ) $classes[] = 'pandawoo-theme-' . sanitize_html_class( $settings['theme_stylesheet'] );
		}
		if ( PandaWoo_Purchase_Layout::owns( 'checkout' ) ) {
			$classes[] = 'pandawoo-pro-active';
			$classes[] = 'pandawoo-pro-flow-' . self::settings()['checkout_flow'];
		}
		if ( PandaWoo_Purchase_Layout::owns( 'cart' ) ) {
			$classes[] = 'contactpanda-cart-active';
		}
		if ( self::is_account_surface() ) {
			$classes[] = 'pandawoo-pro-account';
		}
		if ( empty( $settings['express_checkout'] ) && PandaWoo_Purchase_Layout::active() ) {
			$classes[] = 'contactpanda-hide-express-payments';
		}
		return $classes;
	}

	public static function assets() {
		$is_checkout = PandaWoo_Purchase_Layout::owns( 'checkout' );
		$is_cart = PandaWoo_Purchase_Layout::owns( 'cart' );
		$is_account = self::is_account_surface();
		if ( ! $is_checkout && ! $is_cart && ! $is_account ) {
			return;
		}
		$path = PANDAWOO_SHARED_PATH . 'assets/';
		wp_enqueue_style( 'pandawoo-pro', Editions::asset( 'pandawoo-pro.css' ), array(), (string) filemtime( $path . 'pandawoo-pro.css' ) );
		if ( $is_checkout ) {
			wp_enqueue_style( 'pandawoo-checkout-fields', Editions::asset( 'checkout.css' ), array( 'pandawoo-pro' ), (string) filemtime( $path . 'checkout.css' ) );
		}
		wp_enqueue_script( 'pandawoo-pro', Editions::asset( 'pandawoo-pro.js' ), array( 'jquery' ), (string) filemtime( $path . 'pandawoo-pro.js' ), true );
		$settings = self::settings();
		$custom_css = $is_checkout ? $settings['checkout_css'] : ( $is_cart ? $settings['cart_css'] : '' );
		$manual_tokens = '.pandawoo-pro-neutral{--contactpanda-commerce-accent:' . $settings['primary_color'] . ';--contactpanda-commerce-accent-contrast:#fff;--contactpanda-commerce-text:' . $settings['text_color'] . ';--contactpanda-commerce-surface:' . $settings['surface_color'] . ';--contactpanda-commerce-soft:' . $settings['accent_color'] . ';--contactpanda-commerce-radius:' . absint( $settings['border_radius'] ) . 'px}';
		$custom_css = $manual_tokens . $custom_css;
		if ( $custom_css ) {
			wp_add_inline_style( $is_checkout ? 'pandawoo-checkout-fields' : 'pandawoo-pro', $custom_css );
		}
		$login_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url();
		$needs_shipping = function_exists( 'WC' ) && WC()->cart && method_exists( WC()->cart, 'needs_shipping' ) && WC()->cart->needs_shipping();
		wp_localize_script(
			'pandawoo-pro',
			'PANDAWOO_PRO',
			array(
				'flow'        => self::settings()['checkout_flow'],
				'next'        => __( 'Continue', 'pandawoo-pro' ),
				'back'        => __( 'Back', 'pandawoo-pro' ),
				'edit'        => __( 'Edit', 'pandawoo-pro' ),
				'step'        => __( 'Step', 'pandawoo-pro' ),
				'of'          => __( 'of', 'pandawoo-pro' ),
				'contact'     => __( 'Contact', 'pandawoo-pro' ),
				'shipping'    => __( 'Shipping address and shipping method', 'pandawoo-pro' ),
				'billing'     => __( 'Billing address', 'pandawoo-pro' ),
				'payment'     => __( 'Payment method', 'pandawoo-pro' ),
				'shippingMethod' => __( 'Shipping method', 'pandawoo-pro' ),
				'sameBilling' => __( 'Billing address is the same as shipping address', 'pandawoo-pro' ),
				'loginQuestion' => __( 'Already a customer?', 'pandawoo-pro' ),
				'logIn'       => __( 'Log in', 'pandawoo-pro' ),
				'continueGuest' => __( 'Continue as a guest or create an account during checkout.', 'pandawoo-pro' ),
				'isLoggedIn'  => is_user_logged_in() ? '1' : '0',
				'needsShipping' => $needs_shipping ? '1' : '0',
				'loginUrl'    => $login_url,
				'required'    => __( 'Please complete the required fields in this section.', 'pandawoo-pro' ),
				'increase'    => __( 'Increase quantity', 'pandawoo-pro' ),
				'decrease'    => __( 'Decrease quantity', 'pandawoo-pro' ),
				'coupon'      => __( 'Add coupon code', 'pandawoo-pro' ),
				'closeCoupon' => __( 'Hide coupon code', 'pandawoo-pro' ),
				'couponType'  => __( 'Voucher type', 'pandawoo-pro' ),
				'giftVoucher' => __( 'Add gift voucher', 'pandawoo-pro' ),
				'addCompany'  => __( 'Add company name', 'pandawoo-pro' ),
				'addAddress2' => __( 'Add address details', 'pandawoo-pro' ),
				'addNotes'    => __( 'Add order notes', 'pandawoo-pro' ),
				'applyCoupon' => __( 'Apply coupon', 'pandawoo-pro' ),
				'sum'         => __( 'Sum', 'pandawoo-pro' ),
				'orderSummary' => __( 'Order summary', 'woocommerce' ),
				'toggleSummary' => __( 'Show or hide order summary', 'pandawoo-pro' ),
			)
		);
	}

	public static function checkout_registration_enabled( $enabled ) {
		if ( PandaWoo_Purchase_Layout::owns( 'checkout' ) && ! empty( self::settings()['guest_account'] ) ) {
			return true;
		}
		return $enabled;
	}

	public static function create_account_default_checked( $checked ) {
		if ( PandaWoo_Purchase_Layout::owns( 'checkout' ) && ! empty( self::settings()['guest_account'] ) ) {
			return false;
		}
		return $checked;
	}

	public static function render_account_information() {
		if ( ! PandaWoo_Purchase_Layout::owns( 'checkout' ) || empty( self::settings()['guest_account'] ) ) {
			return;
		}
		$description = trim( (string) self::settings()['guest_account_description'] );
		if ( $description ) {
			echo '<p class="pandawoo-pro-account-info">' . esc_html( $description ) . '</p>';
		}
	}

	/** Apply the related-products preference after the main query is known. */
	public static function maybe_remove_related_products() {
		if ( function_exists( 'is_product' ) && is_product() && empty( self::settings()['show_related_products'] ) ) {
			remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );
		}
	}

}
