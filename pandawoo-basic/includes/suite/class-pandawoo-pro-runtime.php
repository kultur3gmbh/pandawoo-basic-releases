<?php

defined( 'ABSPATH' ) || exit;

/**
 * Low-memory runtime router.
 *
 * A busy WooCommerce site must not parse every PandaWoo Pro administration
 * class on every page. These proxies preserve the public hooks while loading
 * the owning class only for the request that uses it.
 */
final class PandaWoo_Pro_Runtime {
	private static $booted = false;

	public static function boot() {
		if ( self::$booted ) return;
		self::$booted = true;

		add_action( 'init', array( __CLASS__, 'endpoint' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		if ( \PandaWoo\Basic\Editions::active( 'flow' ) ) {
			add_shortcode( 'pandawoo_registration', array( __CLASS__, 'registration_shortcode' ) );
			add_shortcode( 'pandawoo_dynamic', array( __CLASS__, 'dynamic_shortcode' ) );
			add_shortcode( 'pandawoo_field', array( __CLASS__, 'dynamic_shortcode' ) );
			add_action( 'wp_ajax_pandawoo_pro_product_search', array( __CLASS__, 'product_search_ajax' ) );
			add_action( 'wp_ajax_nopriv_pandawoo_pro_product_search', array( __CLASS__, 'product_search_ajax' ) );
			add_shortcode( 'pandawoo_product_filters', array( __CLASS__, 'product_filters_shortcode' ) );
			add_action( 'wp_ajax_pandawoo_filter_products', array( __CLASS__, 'product_filters_ajax' ) );
			add_action( 'wp_ajax_nopriv_pandawoo_filter_products', array( __CLASS__, 'product_filters_ajax' ) );
			add_action( 'wp_ajax_pandawoo_save_product_filter', array( __CLASS__, 'product_filter_save' ) );
			add_action( 'wp_ajax_pandawoo_delete_product_filter', array( __CLASS__, 'product_filter_delete' ) );
			add_action( 'transition_post_status', array( __CLASS__, 'product_filter_product_published' ), 10, 3 );
			add_action( 'pandawoo_pro_product_filter_alerts', array( __CLASS__, 'product_filter_alerts' ) );
			add_action( 'pre_get_posts', array( __CLASS__, 'product_filter_query' ), 20 );
			add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'product_filter_automatic_shop' ), 7 );
			add_action( 'wp_body_open', array( __CLASS__, 'product_filter_automatic_header' ), 20 );
			add_action( 'wp_footer', array( __CLASS__, 'product_filter_automatic_fallback' ), 5 );
			add_action( 'init', array( __CLASS__, 'product_filter_block' ), 30 );
			add_action( 'widgets_init', array( __CLASS__, 'product_filter_widget' ) );
			add_action( 'elementor/widgets/register', array( __CLASS__, 'product_filter_elementor' ) );
			add_action( 'et_builder_ready', array( __CLASS__, 'product_filter_divi' ) );
			add_action( 'save_post_product', array( __CLASS__, 'product_filter_mark_dirty' ), 20 );
			add_action( 'save_post_product_variation', array( __CLASS__, 'product_filter_mark_dirty' ), 20 );
			add_action( 'before_delete_post', array( __CLASS__, 'product_filter_mark_dirty' ), 20 );
			add_action( 'pandawoo_pro_filter_index_check', array( __CLASS__, 'product_filter_index_check' ) );
			add_shortcode( 'pandawoo_product_news', array( __CLASS__, 'product_news_shortcode' ) );
			add_shortcode( 'pandawoo_product_badges', array( __CLASS__, 'product_badges_shortcode' ) );
			add_action( 'init', array( __CLASS__, 'product_badges_block' ), 30 );
			add_action( 'widgets_init', array( __CLASS__, 'product_badges_widget' ) );
			add_action( 'elementor/widgets/register', array( __CLASS__, 'product_badges_elementor' ) );
			add_action( 'et_builder_ready', array( __CLASS__, 'product_badges_divi' ) );
			add_action( 'fusion_builder_before_init', array( __CLASS__, 'product_badges_avada' ) );
			add_action( 'wp', array( __CLASS__, 'product_badges_hooks' ), 35 );
			add_action( 'wp', array( __CLASS__, 'sales_promotion_hooks' ), 30 );
			add_action( 'wp_ajax_pandawoo_order_bump', array( __CLASS__, 'order_bump_ajax' ) );
			add_action( 'wp_ajax_nopriv_pandawoo_order_bump', array( __CLASS__, 'order_bump_ajax' ) );
			self::proxy( 'woocommerce_before_calculate_totals', 'sales-promotion', 'PandaWoo_Pro_Sales_Promotion', 'apply_bump_prices', 35, 1 );
			self::proxy( 'woocommerce_checkout_create_order_line_item', 'sales-promotion', 'PandaWoo_Pro_Sales_Promotion', 'store_bump_order_data', 35, 4 );
			self::proxy( 'woocommerce_payment_complete', 'sales-promotion', 'PandaWoo_Pro_Sales_Promotion', 'record_bump_order', 35, 1 );
			self::proxy( 'woocommerce_order_status_processing', 'sales-promotion', 'PandaWoo_Pro_Sales_Promotion', 'record_bump_order', 35, 1 );
			self::proxy( 'woocommerce_order_status_completed', 'sales-promotion', 'PandaWoo_Pro_Sales_Promotion', 'record_bump_order', 35, 1 );

			// Presentation. Cheap guards prevent the 50 KB class from loading on
			// ordinary posts, pages, feeds, REST requests and unrelated AJAX calls.
			add_filter( 'the_content', array( __CLASS__, 'content' ), 8 );
			add_filter( 'body_class', array( __CLASS__, 'body_classes' ) );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
			add_filter( 'woocommerce_checkout_registration_enabled', array( __CLASS__, 'checkout_registration_enabled' ) );
			add_filter( 'woocommerce_create_account_default_checked', array( __CLASS__, 'create_account_default_checked' ) );
			add_action( 'woocommerce_before_checkout_registration_form', array( __CLASS__, 'render_account_information' ) );
			// Run after theme builders (including Avada) have registered their Woo hooks.
			add_action( 'wp', array( __CLASS__, 'prepare_woo_surface' ), 999 );

		}

		// Product/bundle lifecycle.
		if ( pandawoo_pro_subscriptions_available() ) {
			self::proxy( 'woocommerce_checkout_registration_required', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'registration_required', 10, 1, true );
		}
		if ( \PandaWoo\Basic\Editions::active( 'pro' ) ) {
			self::proxy( 'woocommerce_loop_add_to_cart_link', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'license_choice_card', 30, 3, true );
			self::proxy( 'woocommerce_variable_price_html', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'license_choice_price', 30, 2, true );
			add_action( 'wp_enqueue_scripts', static function () {
				PandaWoo_Pro_Commerce_Products::license_choice_assets();
			} );
		}
		if ( \PandaWoo\Basic\Editions::active( 'flow' ) || \PandaWoo\Basic\Editions::active( 'pro' ) ) {
			self::proxy( 'woocommerce_add_to_cart', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'add_bundle_items', 20, 6 );
			self::proxy( 'woocommerce_add_to_cart_validation', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'validate_bundle', 20, 6, true );
			self::proxy( 'woocommerce_before_calculate_totals', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'price_bundle_items', 20, 1 );
			self::proxy( 'woocommerce_after_cart_item_quantity_update', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'sync_bundle_quantity', 20, 4 );
			self::proxy( 'woocommerce_remove_cart_item', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'remove_bundle_items', 20, 2 );
			self::proxy( 'woocommerce_cart_item_remove_link', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'bundle_remove_link', 20, 2, true );
			self::proxy( 'woocommerce_cart_item_quantity', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'bundle_quantity_field', 20, 3, true );
			self::proxy( 'woocommerce_get_item_data', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'bundle_item_data', 20, 2, true );
			self::proxy( 'woocommerce_checkout_create_order_line_item', 'commerce-products', 'PandaWoo_Pro_Commerce_Products', 'store_bundle_order_data', 20, 4 );

		}
		if ( \PandaWoo\Basic\Editions::active( 'flow' ) ) {
			// Gift vouchers. The administration class is loaded only on voucher products,
			// paid voucher orders, voucher account screens, or voucher mail rendering.
			self::proxy( 'init', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'register_post_type', 10, 0 );
			self::proxy( 'woocommerce_before_add_to_cart_button', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'render_product_fields', 15, 0 );
			self::proxy( 'woocommerce_add_to_cart_validation', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'validate_cart_item', 40, 4, true );
			self::proxy( 'woocommerce_add_cart_item_data', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'cart_item_data', 40, 3, true );
			self::proxy( 'woocommerce_before_calculate_totals', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'apply_cart_price', 40, 1 );
			self::proxy( 'woocommerce_get_item_data', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'display_cart_item_data', 40, 2, true );
			self::proxy( 'woocommerce_checkout_create_order_line_item', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'store_order_item', 40, 3 );
			self::proxy( 'woocommerce_payment_complete', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'issue_order', 45, 1 );
			self::proxy( 'woocommerce_order_status_processing', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'issue_order', 45, 1 );
			self::proxy( 'woocommerce_order_status_completed', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'issue_order', 45, 1 );
			self::proxy( 'woocommerce_order_status_cancelled', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'cancel_order_vouchers', 45, 1 );
			self::proxy( 'woocommerce_order_status_refunded', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'cancel_order_vouchers', 45, 1 );
			self::proxy( 'woocommerce_account_menu_items', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'account_menu', 30, 1, true );
			self::proxy( 'woocommerce_account_pandawoo-vouchers_endpoint', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'render_account', 10, 0 );
			self::proxy( 'woocommerce_email_after_order_table', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'email_order_vouchers', 30, 2 );
			self::proxy( 'pandawoo_pro_send_voucher', 'gift-vouchers', 'PandaWoo_Pro_Gift_Vouchers', 'send_voucher', 10, 1 );

			// Donations and future provider relationships. Only the compact module is
			// loaded on affected product, checkout, order, and email requests.
			self::proxy( 'woocommerce_single_product_summary', 'contributors', 'PandaWoo_Pro_Contributors', 'render_public_attribution', 12, 0 );
			self::proxy( 'woocommerce_checkout_create_order_line_item', 'contributors', 'PandaWoo_Pro_Contributors', 'snapshot_order_item', 45, 4 );
			self::proxy( 'woocommerce_payment_complete', 'contributors', 'PandaWoo_Pro_Contributors', 'notify_order', 48, 1 );
			self::proxy( 'woocommerce_order_status_processing', 'contributors', 'PandaWoo_Pro_Contributors', 'notify_order', 48, 1 );
			self::proxy( 'woocommerce_order_status_completed', 'contributors', 'PandaWoo_Pro_Contributors', 'notify_order', 48, 1 );
			self::proxy( 'woocommerce_email_after_order_table', 'contributors', 'PandaWoo_Pro_Contributors', 'buyer_email_information', 48, 4 );
			self::proxy( 'woocommerce_order_details_after_order_table', 'contributors', 'PandaWoo_Pro_Contributors', 'buyer_account_information', 20, 1 );
			self::proxy( 'woocommerce_product_tabs', 'contributors', 'PandaWoo_Pro_Contributors', 'product_tabs', 25, 1, true );
			self::proxy( 'wp_ajax_pandawoo_provider_contact_search', 'contributors', 'PandaWoo_Pro_Contributors', 'contact_search', 10, 0 );
			self::proxy( 'wp_ajax_pandawoo_provider_contact_details', 'contributors', 'PandaWoo_Pro_Contributors', 'contact_details', 10, 0 );
			self::proxy( 'wp_ajax_pandawoo_provider_contact_update', 'contributors', 'PandaWoo_Pro_Contributors', 'contact_update', 10, 0 );
			self::proxy( 'wp_ajax_pandawoo_provider_contact_create', 'contributors', 'PandaWoo_Pro_Contributors', 'contact_create', 10, 0 );

			// Sales helpers. Each public hook loads only the compact owning module.
			self::proxy( 'template_redirect', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'coupon_redirect' );
			self::proxy( 'woocommerce_cart_loaded_from_session', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'auto_apply_coupons', 20, 0 );
			self::proxy( 'woocommerce_coupon_is_valid', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'coupon_valid', 20, 2, true );
			self::proxy( 'woocommerce_product_tabs', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'product_tabs', 20, 1, true );
			self::proxy( 'woocommerce_before_add_to_cart_button', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'name_price_field' );
			self::proxy( 'woocommerce_add_to_cart_validation', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'validate_name_price', 30, 4, true );
			self::proxy( 'woocommerce_add_cart_item_data', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'cart_item_price', 30, 4, true );
			self::proxy( 'woocommerce_before_calculate_totals', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'apply_cart_prices', 30, 1 );
			self::proxy( 'woocommerce_get_item_data', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'cart_item_data', 30, 2, true );
			self::proxy( 'woocommerce_checkout_create_order_line_item', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'order_item_price', 30, 3 );
			self::proxy( 'woocommerce_product_get_price', 'name-price', 'PandaWoo_Pro_Name_Price', 'minimum_price', 99, 2, true );
			self::proxy( 'woocommerce_product_variation_get_price', 'name-price', 'PandaWoo_Pro_Name_Price', 'minimum_price', 99, 2, true );
			self::proxy( 'woocommerce_get_price_html', 'name-price', 'PandaWoo_Pro_Name_Price', 'price_html', 99, 2, true );
			self::proxy( 'woocommerce_product_add_to_cart_url', 'name-price', 'PandaWoo_Pro_Name_Price', 'loop_url', 99, 2, true );
			self::proxy( 'woocommerce_product_add_to_cart_text', 'name-price', 'PandaWoo_Pro_Name_Price', 'loop_text', 99, 2, true );
			self::proxy( 'woocommerce_product_supports', 'name-price', 'PandaWoo_Pro_Name_Price', 'supports', 99, 3, true );
			self::proxy( 'woocommerce_after_cart_item_name', 'name-price', 'PandaWoo_Pro_Name_Price', 'cart_editor', 30, 2 );
			self::proxy( 'wp_ajax_panda_name_price_cart', 'name-price', 'PandaWoo_Pro_Name_Price', 'edit_cart', 10, 0 );
			self::proxy( 'wp_ajax_nopriv_panda_name_price_cart', 'name-price', 'PandaWoo_Pro_Name_Price', 'edit_cart', 10, 0 );

			self::proxy( 'woocommerce_store_api_validate_add_to_cart', 'name-price', 'PandaWoo_Pro_Name_Price', 'store_api_validate', 30, 2 );
			self::proxy( 'woocommerce_available_variation', 'name-price', 'PandaWoo_Pro_Name_Price', 'variation_data', 30, 3, true );
			self::proxy( 'woocommerce_check_cart_items', 'name-price', 'PandaWoo_Pro_Name_Price', 'check_cart', 30, 0 );
			self::proxy( 'woocommerce_coupon_is_valid_for_product', 'name-price', 'PandaWoo_Pro_Name_Price', 'coupon_product', 99, 4, true );
			self::proxy( 'woocommerce_coupon_get_discount_amount', 'name-price', 'PandaWoo_Pro_Name_Price', 'coupon_amount', 99, 3, true );

			self::proxy( 'woocommerce_email_styles', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'email_styles', 20, 1, true );
			self::proxy( 'woocommerce_email_header_image', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'email_logo', 20, 1, true );
			self::proxy( 'woocommerce_email_after_order_table', 'sales-tools', 'PandaWoo_Pro_Sales_Tools', 'email_footer', 20, 0 );

		}

		// Flow owns subscriptions. Existing Pro-only installations retain renewal processing.
		if ( pandawoo_pro_subscriptions_available() ) {
			self::proxy( 'woocommerce_account_menu_items', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'account_menu', 10, 1, true, true );
			self::proxy( 'woocommerce_account_pandawoo-subscriptions_endpoint', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'render_account', 10, 0, false, true );
			self::proxy( 'woocommerce_payment_complete', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'order_paid', 22, 1, false, true );
			self::proxy( 'woocommerce_order_status_processing', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'order_paid', 22, 1, false, true );
			self::proxy( 'woocommerce_order_status_completed', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'order_paid', 22, 1, false, true );
			add_filter( 'woocommerce_order_needs_payment', array( 'PandaWoo_Pro_Subscriptions', 'renewal_needs_payment' ), 100, 2 );
			add_action( 'woocommerce_before_pay_action', array( 'PandaWoo_Pro_Subscriptions', 'lock_manual_renewal' ) );
			self::proxy( 'contactpanda_woocommerce_process_renewal', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'process_renewal', 10, 1, false, true );
			self::proxy( 'contactpanda_woocommerce_charge_renewal', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'charge_with_saved_gateway', 50, 3, true, true );
			self::proxy( 'woocommerce_checkout_order_processed', 'subscriptions', 'PandaWoo_Pro_Subscriptions', 'send_order_subscription_information', 40, 3, false, true );

		}
		if ( \PandaWoo\Basic\Editions::active( 'flow' ) ) {
			// Registration bridge.
			self::proxy( 'woocommerce_after_customer_login_form', 'registration', 'PandaWoo_Pro_Registration', 'account_registration' );
			self::proxy( 'contactpanda/customer_registration_created', 'registration', 'PandaWoo_Pro_Registration', 'connect_customer', 10, 2 );
			self::proxy( 'contactpanda/business_registration_created', 'registration', 'PandaWoo_Pro_Registration', 'connect_business_customer', 10, 2 );
			self::proxy( 'woocommerce_checkout_create_order', 'registration', 'PandaWoo_Pro_Registration', 'snapshot_vat_on_order', 20, 2 );
		}
	}

	private static function proxy( $hook, $module, $class, $method, $priority = 10, $accepted = 0, $filter = false, $schema = false ) {
		$callback = static function () use ( $module, $class, $method, $schema ) {
			$args = func_get_args();
			if ( $schema ) pandawoo_suite_load_module( 'commerce-schema' );
			if ( ! pandawoo_suite_load_module( $module ) ) return $args[0] ?? null;
			return call_user_func_array( array( $class, $method ), $args );
		};
		if ( $filter ) add_filter( $hook, $callback, $priority, max( 1, $accepted ) );
		else add_action( $hook, $callback, $priority, $accepted );
	}

	private static function call_core( $method, $args = array() ) {
		if ( ! pandawoo_suite_load_module( 'core' ) ) return $args[0] ?? null;
		return call_user_func_array( array( 'PandaWoo_Pro', $method ), $args );
	}

	private static function woo_surface() {
		return ( function_exists( 'is_cart' ) && is_cart() ) ||
			( function_exists( 'is_checkout' ) && is_checkout() ) ||
			( function_exists( 'is_account_page' ) && is_account_page() );
	}

	private static function product_query( $query ) {
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) return false;
		$post_type = $query->get( 'post_type' );
		if ( 'product' === $post_type || ( is_array( $post_type ) && in_array( 'product', $post_type, true ) ) ) return true;
		if ( method_exists( $query, 'is_post_type_archive' ) && $query->is_post_type_archive( 'product' ) ) return true;
		if ( $query->get( 'product_cat' ) || $query->get( 'product_tag' ) ) return true;
		return (bool) $query->get( 'product_query' );
	}

	private static function is_shop_loop() {
		return function_exists( 'is_shop' ) && ( is_shop() || is_product_taxonomy() );
	}

	private static function is_checkout() {
		return function_exists( 'is_checkout' ) && is_checkout();
	}

	public static function endpoint() {
		if ( pandawoo_pro_subscriptions_available() ) add_rewrite_endpoint( 'pandawoo-subscriptions', EP_ROOT | EP_PAGES );
		if ( \PandaWoo\Basic\Editions::active( 'flow' ) ) add_rewrite_endpoint( 'pandawoo-vouchers', EP_ROOT | EP_PAGES );
	}
	public static function query_vars( $vars ) { $vars[] = 'pandawoo-subscriptions'; $vars[] = 'pandawoo-vouchers'; $vars[] = 'pw_filters'; $vars[] = 'pw_filter_set'; return $vars; }
	public static function registration_shortcode( $atts = array() ) {
		if ( ! pandawoo_suite_load_module( 'registration' ) ) return '';
		return PandaWoo_Pro_Registration::shortcode( $atts );
	}
	public static function dynamic_shortcode( $atts = array() ) {
		if ( ! pandawoo_suite_load_module( 'dynamic-content' ) ) return '';
		return PandaWoo_Pro_Dynamic_Content::shortcode( $atts );
	}
	public static function product_search_ajax() {
		if ( ! pandawoo_suite_load_module( 'product-search' ) ) wp_send_json_error( array( 'message' => __( 'Product search is unavailable.', 'pandawoo-pro' ) ), 503 );
		PandaWoo_Pro_Product_Search::ajax_search();
	}
	public static function product_filters_shortcode( $atts = array() ) { if ( ! pandawoo_suite_load_module( 'product-filters' ) ) return ''; return PandaWoo_Pro_Product_Filters::shortcode( $atts ); }
	public static function product_filters_ajax() { if ( ! pandawoo_suite_load_module( 'product-filters' ) ) wp_send_json_error( array( 'message' => 'Unavailable' ), 503 ); PandaWoo_Pro_Product_Filters::ajax_products(); }
	public static function product_filter_save() { if ( ! pandawoo_suite_load_module( 'product-filters' ) ) wp_send_json_error( array( 'message' => 'Unavailable' ), 503 ); PandaWoo_Pro_Product_Filters::ajax_save(); }
	public static function product_filter_delete() { if ( ! pandawoo_suite_load_module( 'product-filters' ) ) wp_send_json_error( array( 'message' => 'Unavailable' ), 503 ); PandaWoo_Pro_Product_Filters::ajax_delete(); }
	public static function product_filter_product_published( $new, $old, $post ) { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::product_published( $new, $old, $post ); }
	public static function product_filter_alerts( $product_id ) { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::send_alerts( $product_id ); }
	public static function product_filter_query( $query ) { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::filter_existing_product_query( $query ); }
	public static function product_filter_automatic_shop() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::automatic_shop_filters(); }
	public static function product_filter_automatic_header() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::automatic_header_filters(); }
	public static function product_filter_automatic_fallback() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::automatic_shop_filters_fallback(); }
	public static function product_filter_block() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::register_block(); }
	public static function product_filter_widget() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::register_widget(); }
	public static function product_filter_elementor( $manager ) { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::register_elementor_widget( $manager ); }
	public static function product_filter_divi() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::register_divi_module(); }
	public static function product_filter_mark_dirty( $post_id ) { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::mark_index_dirty( $post_id ); }
	public static function product_filter_index_check() { if ( pandawoo_suite_load_module( 'product-filters' ) ) PandaWoo_Pro_Product_Filters::scheduled_index_check(); }
	public static function product_news_shortcode( $atts = array() ) { return pandawoo_suite_load_module( 'sales-promotion' ) ? PandaWoo_Pro_Sales_Promotion::ticker_shortcode( $atts ) : ''; }
	public static function product_badges_shortcode( $atts = array() ) { return pandawoo_suite_load_module( 'product-badges' ) ? PandaWoo_Pro_Product_Badges::shortcode( $atts ) : ''; }
	public static function product_badges_block() { if ( pandawoo_suite_load_module( 'product-badges' ) ) PandaWoo_Pro_Product_Badges::register_block(); }
	public static function product_badges_widget() { if ( pandawoo_suite_load_module( 'product-badges' ) ) PandaWoo_Pro_Product_Badges::register_widget(); }
	public static function product_badges_elementor( $manager ) { if ( pandawoo_suite_load_module( 'product-badges' ) ) PandaWoo_Pro_Product_Badges::register_elementor_widget( $manager ); }
	public static function product_badges_divi() { if ( pandawoo_suite_load_module( 'product-badges' ) ) PandaWoo_Pro_Product_Badges::register_divi_module(); }
	public static function product_badges_avada() { if ( pandawoo_suite_load_module( 'product-badges' ) ) PandaWoo_Pro_Product_Badges::register_avada_element(); }
	public static function product_badges_hooks() { if ( pandawoo_suite_load_module( 'product-badges' ) ) PandaWoo_Pro_Product_Badges::register_public_hooks(); }
	public static function sales_promotion_hooks() { if ( pandawoo_suite_load_module( 'sales-promotion' ) ) PandaWoo_Pro_Sales_Promotion::register_public_hooks(); }
	public static function order_bump_ajax() { if ( ! pandawoo_suite_load_module( 'sales-promotion' ) ) wp_send_json_error( array( 'message'=>'Unavailable' ), 503 ); PandaWoo_Pro_Sales_Promotion::ajax_bump(); }
	public static function content( $content ) { return self::woo_surface() ? self::call_core( 'commerce_content', array( $content ) ) : $content; }
	public static function body_classes( $classes ) { return self::woo_surface() ? self::call_core( 'body_classes', array( $classes ) ) : $classes; }
	public static function assets() { if ( self::woo_surface() ) self::call_core( 'assets' ); }
	public static function checkout_registration_enabled( $value ) { return self::is_checkout() ? self::call_core( 'checkout_registration_enabled', array( $value ) ) : $value; }
	public static function create_account_default_checked( $value ) { return self::is_checkout() ? self::call_core( 'create_account_default_checked', array( $value ) ) : $value; }
	public static function featured_products_first( $clauses, $query ) {
		return self::is_shop_loop() && self::product_query( $query ) && method_exists( $query, 'is_main_query' ) && $query->is_main_query()
			? self::call_core( 'featured_products_first', array( $clauses, $query ) )
			: $clauses;
	}
	public static function hide_free_products( $query ) {
		if ( self::is_shop_loop() && self::product_query( $query ) && method_exists( $query, 'is_main_query' ) && $query->is_main_query() ) self::call_core( 'hide_free_products', array( $query ) );
	}
	public static function variable_loop_price( $html, $product ) { return self::is_shop_loop() ? self::call_core( 'variable_loop_price', array( $html, $product ) ) : $html; }
	public static function render_account_information() { self::call_core( 'render_account_information' ); }

	public static function prepare_woo_surface() {
		if ( ! self::woo_surface() ) return;
		if ( ( is_shop() || is_product_taxonomy() || is_product() ) && pandawoo_suite_load_module( 'core' ) && pandawoo_suite_load_module( 'visual-layouts' ) ) {
			PandaWoo_Pro_Visual_Layouts::activate_frontend_layouts();
			PandaWoo_Pro::maybe_remove_related_products();
		}
	}
}
