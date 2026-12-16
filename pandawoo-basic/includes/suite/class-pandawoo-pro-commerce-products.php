<?php

defined( 'ABSPATH' ) || exit;

use PandaWoo\Basic\Editions;

/** Product metadata shared by one-time, software, bundle, and subscription offers. */
final class PandaWoo_Pro_Commerce_Products {
	const PREFIX        = '_pandawoo_pro_';
	const LEGACY_PREFIX = '_contactpanda_commerce_';
	private static $booted = false;
	private static $adding_bundle_items = false;
	private static $checking_registration = false;

	public static function boot() {
		if ( self::$booted ) return;
		self::$booted = true;
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'product_tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'product_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		if ( Editions::active( 'pro' ) ) {
			add_filter( 'woocommerce_loop_add_to_cart_link', array( __CLASS__, 'license_choice_card' ), 30, 3 );
			add_filter( 'woocommerce_variable_price_html', array( __CLASS__, 'license_choice_price' ), 30, 2 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'license_choice_assets' ) );
		}
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variation_fields' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation' ), 20, 2 );
		add_filter( 'woocommerce_checkout_registration_required', array( __CLASS__, 'registration_required' ) );
		if ( Editions::active( 'flow' ) ) {
			add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'general_price_fields' ), 9999 );
		}
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'add_bundle_items' ), 20, 6 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_bundle' ), 20, 6 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'price_bundle_items' ), 20 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'sync_bundle_quantity' ), 20, 4 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'remove_bundle_items' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_remove_link', array( __CLASS__, 'bundle_remove_link' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( __CLASS__, 'bundle_quantity_field' ), 20, 3 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'bundle_item_data' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'store_bundle_order_data' ), 20, 4 );
	}


	public static function license_choice_assets() {
		wp_enqueue_script( 'pandawoo-license-choice', \PandaWoo\Basic\Editions::asset( 'pandawoo-license-choice.js' ), array(), PANDAWOO_SHARED_ASSET_VERSION, true );
		wp_enqueue_style( 'pandawoo-license-choice', \PandaWoo\Basic\Editions::asset( 'pandawoo-license-choice.css' ), array(), PANDAWOO_SHARED_ASSET_VERSION );
	}

	/** Use WooCommerce's available variations and customer-specific tax display. */
	private static function license_choices( $product ) {
		static $cache = array();
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) ) return array();
		$id = $product->get_id();
		if ( isset( $cache[ $id ] ) ) return $cache[ $id ];
		$cache[ $id ] = array();
		$config = self::config( $id );
		$children = $product->get_children();
		if ( count( $children ) > 100 ) return array(); // Keep archive rendering bounded.
		foreach ( $product->get_available_variations( 'objects' ) as $variation ) {
			$offer = self::config( $id, $variation->get_id() );
			if ( ! $variation->is_purchasable() || ! $variation->is_in_stock() || ( ! $offer['license_product_key'] && ! in_array( $offer['commerce_type'], array( 'licensed', 'bundle' ), true ) ) ) continue;
			$attributes = $variation->get_variation_attributes();
			if ( in_array( '', $attributes, true ) ) continue; // Open-ended attributes require the full product form.
			$label = wc_get_formatted_variation( $variation, true, true, true );
			$sites = absint( $offer['site_limit'] );
			if ( ! $label ) $label = $sites === 1 ? __( 'Single-site license', 'pandawoo-pro' ) : sprintf( __( '%d websites', 'pandawoo-pro' ), $sites );
			$cache[ $id ][] = array( 'id' => $variation->get_id(), 'label' => wp_strip_all_tags( $label ), 'attributes' => $attributes, 'price' => wc_price( wc_get_price_to_display( $variation ) ) . $variation->get_price_suffix(), 'sites' => $sites );
		}
		usort( $cache[ $id ], static function( $a, $b ) { return ( $a['sites'] === 1 ? 0 : 1 ) <=> ( $b['sites'] === 1 ? 0 : 1 ); } );
		return $cache[ $id ];
	}

	public static function license_choice_price( $html, $product ) {
		if ( is_admin() || ( function_exists( 'is_product' ) && is_product() ) ) return $html;
		$choices = self::license_choices( $product );
		return $choices ? $choices[0]['price'] : $html;
	}

	public static function license_choice_card( $html, $product, $args = array() ) {
		unset( $args );
		$choices = self::license_choices( $product );
		if ( ! $choices ) return $html;
		$first = $choices[0];
		$out = '<form class="pandawoo-license-choice" method="post" action="' . esc_url( $product->get_permalink() ) . '"><label><span>' . esc_html__( 'License', 'pandawoo-pro' ) . '</span><select class="pandawoo-license-choice-select" aria-label="' . esc_attr__( 'Select license', 'pandawoo-pro' ) . '">';
		foreach ( $choices as $choice ) $out .= '<option value="' . absint( $choice['id'] ) . '" data-attributes="' . esc_attr( wp_json_encode( $choice['attributes'] ) ) . '" data-price="' . esc_attr( $choice['price'] ) . '">' . esc_html( $choice['label'] ) . '</option>';
		$out .= '</select></label><span class="pandawoo-license-choice-price" aria-live="polite">' . $first['price'] . '</span><input type="hidden" name="add-to-cart" value="' . absint( $product->get_id() ) . '"><input type="hidden" name="product_id" value="' . absint( $product->get_id() ) . '"><input type="hidden" name="variation_id" value="' . absint( $first['id'] ) . '"><span class="pandawoo-license-choice-attributes">';
		foreach ( $first['attributes'] as $key => $value ) $out .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		return $out . '</span><button type="submit" class="button"><span aria-hidden="true">＋</span> ' . esc_html__( 'Add to cart', 'pandawoo-pro' ) . '</button></form>';
	}

	public static function admin_assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || 'product' !== get_post_type() ) return;
		wp_enqueue_style( 'pandawoo-pro-admin', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-admin.css' ), array(), PANDAWOO_SHARED_ASSET_VERSION );
		wp_enqueue_script( 'pandawoo-pro-product-admin', \PandaWoo\Basic\Editions::asset( 'pandawoo-pro-product-admin.js' ), array( 'jquery', 'wc-enhanced-select' ), PANDAWOO_SHARED_ASSET_VERSION, true );
		wp_localize_script( 'pandawoo-pro-product-admin', 'pandawooProProduct', array( 'remove' => __( 'Remove product', 'pandawoo-pro' ), 'noTariff' => __( 'Select tariff', 'pandawoo-pro' ) ) );
	}

	public static function product_tabs( $tabs ) {
		$pandawoo_tabs = array(
			'pandawoo_overview' => array( __( 'PandaWoo', 'pandawoo-pro' ), 'pandawoo_overview_product_data', array( 'pandawoo-product-tab', 'pandawoo-overview-tab' ) ),
			'pandawoo_subscription' => array( __( 'Subscription', 'pandawoo-pro' ), 'pandawoo_subscription_product_data', array( 'pandawoo-product-tab', 'pandawoo-subscription-tab' ) ),
			'pandawoo_license' => array( __( 'License & download', 'pandawoo-pro' ), 'pandawoo_license_product_data', array( 'pandawoo-product-tab', 'pandawoo-license-tab' ) ),
			'pandawoo_bundle' => array( __( 'Bundle', 'pandawoo-pro' ), 'pandawoo_bundle_product_data', array( 'pandawoo-product-tab', 'pandawoo-bundle-tab' ) ),
			'pandawoo_vouchers' => array( __( 'Gift vouchers', 'pandawoo-pro' ), 'pandawoo_vouchers_product_data', array( 'pandawoo-product-tab', 'pandawoo-vouchers-tab' ) ),
			'pandawoo_donations' => array( __( 'Donations', 'pandawoo-pro' ), 'pandawoo_donations_product_data', array( 'pandawoo-product-tab', 'pandawoo-donations-tab' ) ),
			'pandawoo_content' => array( __( 'Appearance & content', 'pandawoo-pro' ), 'pandawoo_content_product_data', array( 'pandawoo-product-tab', 'pandawoo-content-tab' ) ),
			'pandawoo_accounting' => array( __( 'Accounting', 'pandawoo-pro' ), 'pandawoo_accounting_product_data', array( 'pandawoo-product-tab', 'pandawoo-accounting-tab' ) ),
		);
		if ( ! Editions::active( 'flow' ) ) {
			unset( $pandawoo_tabs['pandawoo_vouchers'], $pandawoo_tabs['pandawoo_donations'], $pandawoo_tabs['pandawoo_content'] );
		}
		if ( ! Editions::active( 'pro' ) ) {
			unset( $pandawoo_tabs['pandawoo_license'], $pandawoo_tabs['pandawoo_accounting'] );
		}
		$priority = 90;
		foreach ( $pandawoo_tabs as $key => $definition ) {
			$tabs[ $key ] = array( 'label' => $definition[0], 'target' => $definition[1], 'class' => $definition[2], 'priority' => $priority++ );
		}
		return $tabs;
	}

	public static function product_panel() {
		$product_id = get_the_ID();
		$config = $product_id ? self::raw_config( $product_id ) : self::defaults();

		self::panel_open( 'pandawoo_overview_product_data', 'pandawoo-overview-panel' );
		self::overview_fields( $config, false );
		echo '<p class="form-field pandawoo-product-guidance"><span class="description">' . esc_html__( 'WooCommerce remains authoritative for price, tax, stock, shipping, variations, linked products, checkout, payment, and orders. PandaWoo settings are grouped by purpose in the tabs on the left.', 'pandawoo-pro' ) . '</span></p>';
		self::panel_close();

		self::panel_open( 'pandawoo_subscription_product_data', 'pandawoo-subscription-panel' );
		self::subscription_fields( 'pandawoo_pro_', '', $config );
		self::panel_close();

		if ( Editions::active( 'pro' ) ) {
			self::panel_open( 'pandawoo_license_product_data', 'pandawoo-license-panel' );
			self::license_selects( 'pandawoo_pro_', '', $config );
			self::panel_close();
		}

		self::panel_open( 'pandawoo_bundle_product_data', 'pandawoo-bundle-panel' );
		self::bundle_fields( $product_id, $config );
		self::panel_close();

		if ( Editions::active( 'flow' ) ) {
			self::panel_open( 'pandawoo_vouchers_product_data', 'pandawoo-vouchers-panel' );
			if ( class_exists( 'PandaWoo_Pro_Gift_Vouchers' ) ) PandaWoo_Pro_Gift_Vouchers::product_fields();
			self::panel_close();

			self::panel_open( 'pandawoo_donations_product_data', 'pandawoo-donations-panel' );
			if ( class_exists( 'PandaWoo_Pro_Contributors' ) ) PandaWoo_Pro_Contributors::product_fields( $product_id );
			self::panel_close();

			self::panel_open( 'pandawoo_content_product_data', 'pandawoo-content-panel' );
			if ( class_exists( 'PandaWoo_Pro_Sales_Tools' ) ) PandaWoo_Pro_Sales_Tools::appearance_fields( $product_id );
			self::panel_close();
		}

		if ( Editions::active( 'pro' ) ) {
			self::panel_open( 'pandawoo_accounting_product_data', 'pandawoo-accounting-panel' );
			if ( class_exists( 'PandaWoo_Pro_FreeFinance' ) ) PandaWoo_Pro_FreeFinance::product_account_fields();
			self::panel_close();
		}


	}

	/** Keep optional PandaWoo price controls beside WooCommerce's own prices. */
	public static function general_price_fields() {
		$product_id = get_the_ID();
		if ( class_exists( 'PandaWoo_Pro_Visual_Layouts' ) ) PandaWoo_Pro_Visual_Layouts::render_rrp_field();
		if ( class_exists( 'PandaWoo_Pro_Name_Price' ) ) PandaWoo_Pro_Name_Price::product_fields( $product_id );
	}

	private static function panel_open( $id, $class ) { echo '<div id="' . esc_attr( $id ) . '" class="panel woocommerce_options_panel hidden pandawoo-product-panel ' . esc_attr( $class ) . '">'; }
	private static function panel_close() { echo '</div>'; }

	public static function variation_fields( $loop, $variation_data, $variation ) {
		echo '<div class="pandawoo-pro-variation form-row form-row-full"><h4>' . esc_html__( 'PandaWoo Pro', 'pandawoo-pro' ) . '</h4>';
		self::fields( absint( $variation->ID ), true, $loop );
		echo '</div>';
	}

	private static function fields( $object_id, $variation, $loop = 0 ) {
		$config = $object_id ? self::raw_config( $object_id ) : self::defaults();
		$suffix = $variation ? '[' . absint( $loop ) . ']' : '';
		$prefix = $variation ? 'pandawoo_pro_variation_' : 'pandawoo_pro_';
		self::overview_fields( $config, $variation, $prefix, $suffix );
		echo '<div class="pandawoo-license-fields" data-pandawoo-license-fields>';
		if ( Editions::active( 'pro' ) ) self::license_selects( $prefix, $suffix, $config );
		echo '</div>';
		self::subscription_fields( $prefix, $suffix, $config );
	}

	private static function overview_fields( $config, $variation = false, $prefix = 'pandawoo_pro_', $suffix = '' ) {
		$pro = Editions::active( 'pro' );
		$type_options = array( 'none' => __( 'Normal WooCommerce product', 'pandawoo-pro' ) );
		if ( ! $pro ) $type_options['standard'] = __( 'PandaWoo product', 'pandawoo-pro' );
		if ( $pro ) {
			$type_options += array( 'standard' => __( 'PandaWoo product', 'pandawoo-pro' ), 'service' => __( 'Service', 'pandawoo-pro' ), 'licensed' => __( 'Licensed product', 'pandawoo-pro' ) );
		}
		if ( ! $variation ) $type_options['bundle'] = __( 'Bundle', 'pandawoo-pro' );
		if ( ! $pro && in_array( $config['commerce_type'], array( 'service', 'licensed' ), true ) ) {
			echo '<p class="form-field"><span class="description">' . esc_html__( 'The product use is managed by another PandaWoo edition.', 'pandawoo-pro' ) . '</span></p>';
		} else {
			self::select( $prefix . 'commerce_type' . $suffix, __( 'Product use', 'pandawoo-pro' ), $config['commerce_type'], $type_options, 'pandawoo-commerce-type' );
		}
		
		self::select( $prefix . 'billing_type' . $suffix, __( 'Billing model', 'pandawoo-pro' ), $config['billing_type'], array( 'one_time' => __( 'One-time purchase', 'pandawoo-pro' ), 'subscription' => __( 'Recurring subscription', 'pandawoo-pro' ), 'fixed_term' => __( 'Fixed-term subscription', 'pandawoo-pro' ) ), 'pandawoo-billing-type' );
		self::text( $prefix . 'offer_key' . $suffix, __( 'Offer key', 'pandawoo-pro' ), $config['offer_key'], __( 'Optional stable internal identifier for this shop offer.', 'pandawoo-pro' ) );
	}

	private static function subscription_fields( $prefix, $suffix, $config ) {
		echo '<div data-pandawoo-subscription-fields><h4>' . esc_html__( 'Subscription settings', 'pandawoo-pro' ) . '</h4>';
		self::select( $prefix . 'billing_interval' . $suffix, __( 'Billing interval', 'pandawoo-pro' ), $config['billing_interval'], array( 'day' => __( 'Daily', 'pandawoo-pro' ), 'week' => __( 'Weekly', 'pandawoo-pro' ), 'month' => __( 'Monthly', 'pandawoo-pro' ), 'year' => __( 'Yearly', 'pandawoo-pro' ) ) );
		self::number( $prefix . 'interval_count' . $suffix, __( 'Interval count', 'pandawoo-pro' ), $config['interval_count'], 1 );
		self::select( $prefix . 'trial_enabled' . $suffix, __( 'Free trial', 'pandawoo-pro' ), $config['trial_enabled'], array( 'no' => __( 'Disabled', 'pandawoo-pro' ), 'yes' => __( 'Enabled', 'pandawoo-pro' ) ), 'pandawoo-trial-toggle' );
		echo '<p class="description">' . esc_html__( 'The duration is configured individually for this product or variation. Trials require the classic checkout and a supported saved Stripe or PayPal payment method for the later automatic charge.', 'pandawoo-pro' ) . '</p>';
		echo '<div class="pandawoo-trial-duration"' . ( 'yes' === $config['trial_enabled'] ? '' : ' hidden' ) . '>';
		self::number( $prefix . 'trial_days' . $suffix, __( 'Trial duration in days', 'pandawoo-pro' ), $config['trial_days'], 1 );
		echo '</div>';
		self::text( $prefix . 'retry_days' . $suffix, __( 'Payment retry delays in days', 'pandawoo-pro' ), $config['retry_days'], __( 'Comma-separated delays after each failed attempt, for example 1,3,7. An empty value disables automatic retries. Existing subscriptions retain their agreed settings.', 'pandawoo-pro' ) );
		self::number( $prefix . 'term_months' . $suffix, __( 'Fixed term in months', 'pandawoo-pro' ), $config['term_months'], 0 );
		self::select( $prefix . 'price_mode' . $suffix, __( 'Renewal price', 'pandawoo-pro' ), $config['price_mode'], array( 'locked' => __( 'Keep the agreed price', 'pandawoo-pro' ), 'current' => __( 'Use the current product price', 'pandawoo-pro' ), 'custom' => __( 'Use an individual renewal price', 'pandawoo-pro' ) ) );
		self::decimal( $prefix . 'renewal_price' . $suffix, __( 'Individual renewal price', 'pandawoo-pro' ), $config['renewal_price'], __( 'Used for every renewal when the individual price option is selected.', 'pandawoo-pro' ) );
		echo '</div>';
	}

	private static function field_name( $id ) {
		return str_replace( array( 'pandawoo_pro_', 'pandawoo_pro_variation_' ), '', preg_replace( '/\[.*$/', '', $id ) );
	}

	private static function select( $id, $label, $value, $options, $class = '' ) {
		echo '<p class="form-field"><label for="' . esc_attr( str_replace( array( '[', ']' ), '-', $id ) ) . '">' . esc_html( $label ) . '</label><select class="' . esc_attr( $class ) . '" id="' . esc_attr( str_replace( array( '[', ']' ), '-', $id ) ) . '" name="' . esc_attr( $id ) . '">';
		foreach ( $options as $key => $caption ) echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $caption ) . '</option>';
		echo '</select></p>';
	}

	private static function license_selects( $prefix, $suffix, $config ) {
		$catalog = self::license_catalog();
		if ( ! $catalog['products'] ) {
			echo '<p class="form-field"><span class="description">' . esc_html__( 'No active products from Panda License are available.', 'pandawoo-pro' ) . '</span></p>';
			return;
		}
		$product_options = array( '' => __( 'Select licensed product', 'pandawoo-pro' ) );
		foreach ( $catalog['products'] as $product ) $product_options[ $product['product_key'] ] = $product['name'];
		self::select( $prefix . 'license_product_key' . $suffix, __( 'Licensed product', 'pandawoo-pro' ), $config['license_product_key'], $product_options, 'pandawoo-license-product' );
		echo '<p class="form-field"><label>' . esc_html__( 'Tariff', 'pandawoo-pro' ) . '</label><select class="pandawoo-license-tariff" name="' . esc_attr( $prefix . 'license_tariff_id' . $suffix ) . '"><option value="">' . esc_html__( 'Select tariff', 'pandawoo-pro' ) . '</option>';
		foreach ( $catalog['tariffs'] as $tariff ) echo '<option value="' . esc_attr( $tariff['id'] ) . '" data-product="' . esc_attr( $tariff['product_key'] ) . '"' . selected( absint( $config['license_tariff_id'] ), absint( $tariff['id'] ), false ) . '>' . esc_html( $tariff['name'] ) . '</option>';
		echo '</select><span class="description">' . esc_html__( 'Only active tariffs for the selected licensed product are shown.', 'pandawoo-pro' ) . '</span></p>';
	}

	private static function license_catalog() {
		global $wpdb;
		$products_table = $wpdb->prefix . 'cpls_products';
		$tariffs_table = $wpdb->prefix . 'cpls_tariffs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $products_table ) ) ) !== $products_table || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tariffs_table ) ) ) !== $tariffs_table ) return array( 'products'=>array(), 'tariffs'=>array() );
		$products = $wpdb->get_results( "SELECT id,product_key,name FROM `{$products_table}` WHERE status='active' AND product_type<>'bundle' ORDER BY name", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress-prefixed internal table.
		$tariffs = $wpdb->get_results( "SELECT t.id,t.name,p.product_key FROM `{$tariffs_table}` t INNER JOIN `{$products_table}` p ON p.id=t.product_id WHERE t.status='active' AND p.status='active' AND p.product_type<>'bundle' ORDER BY p.name,t.name", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress-prefixed internal tables.
		return array( 'products'=>$products, 'tariffs'=>$tariffs );
	}

	private static function bundle_fields( $object_id, $config ) {
		$options = self::bundle_product_options( $object_id, array_column( $config['bundle_products'], 'product_id' ) );
		echo '<div class="pandawoo-bundle-fields" data-pandawoo-bundle-fields><h4>' . esc_html__( 'Bundle products', 'pandawoo-pro' ) . '</h4><p class="description">' . esc_html__( 'Combine any number of WooCommerce products. Licensed products retain their own license assignment; a bundle cannot have an additional license assignment.', 'pandawoo-pro' ) . '</p>';
		if ( Editions::active( 'pro' ) && Editions::supports_license( 'write', array(), 'pro' ) ) {
			self::select( 'pandawoo_bundle_selection', __( 'Paketzusammenstellung', 'pandawoo-pro' ), get_post_meta( $object_id, '_pandawoo_bundle_selection', true ), array( '' => __( 'Festes Paket', 'pandawoo-pro' ), 'buyer' => __( 'Auswahl durch Käufer', 'pandawoo-pro' ) ) );
		}
		self::select( 'pandawoo_pro_bundle_price_mode', __( 'Bundle price', 'pandawoo-pro' ), $config['bundle_price_mode'], array( 'fixed'=>__( 'Use the bundle product price', 'pandawoo-pro' ), 'components'=>__( 'Calculate from included products', 'pandawoo-pro' ) ) );
		echo '<table class="widefat striped pandawoo-bundle-table"><thead><tr><th class="pandawoo-order-column"><span class="screen-reader-text">' . esc_html__( 'Order', 'pandawoo-pro' ) . '</span></th><th>' . esc_html__( 'Included product or variation', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Quantity', 'pandawoo-pro' ) . '</th><th class="pandawoo-actions-column">' . esc_html__( 'Actions', 'pandawoo-pro' ) . '</th></tr></thead><tbody data-pandawoo-bundle-rows>';
		$rows = $config['bundle_products']; if ( ! $rows ) $rows = array( array( 'product_id'=>0, 'quantity'=>1 ) );
		foreach ( $rows as $row ) self::bundle_row( $options, absint( $row['product_id'] ?? 0 ), max( 1, absint( $row['quantity'] ?? 1 ) ) );
		echo '</tbody></table><p><button type="button" class="button" data-pandawoo-add-bundle><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> ' . esc_html__( 'Add product', 'pandawoo-pro' ) . '</button></p><template data-pandawoo-bundle-template>';
		self::bundle_row( $options, 0, 1 );
		echo '</template></div>';
	}

	private static function bundle_product_options( $current_id, $selected_ids = array() ) {
		$options = array( 0 => __( 'Select product or variation', 'pandawoo-pro' ) );
		foreach ( array_unique( array_map( 'absint', $selected_ids ) ) as $id ) {
			$product = $id && $id !== absint( $current_id ) ? wc_get_product( $id ) : false;
			if ( $product ) $options[ $id ] = $product->get_name();
		}
		return $options;
	}

	private static function bundle_row( $options, $selected_id, $quantity ) {
		echo '<tr draggable="true"><td><button type="button" class="button-link pandawoo-bundle-drag" title="' . esc_attr__( 'Change order using drag and drop', 'pandawoo-pro' ) . '"><span class="dashicons dashicons-move"></span></button></td><td><select name="pandawoo_pro_bundle_product_id[]" class="widefat wc-product-search" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true" data-minimum_input_length="1">'; foreach ( $options as $id=>$label ) echo '<option value="' . esc_attr( $id ) . '"' . selected( $selected_id, $id, false ) . '>' . esc_html( $label ) . '</option>'; echo '</select></td><td><input type="number" min="1" step="1" name="pandawoo_pro_bundle_quantity[]" value="' . esc_attr( $quantity ) . '"></td><td><button type="button" class="button pandawoo-list-action pandawoo-danger" data-pandawoo-remove-bundle title="' . esc_attr__( 'Remove product', 'pandawoo-pro' ) . '" aria-label="' . esc_attr__( 'Remove product', 'pandawoo-pro' ) . '"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Remove product', 'pandawoo-pro' ) . '</span></button></td></tr>';
	}

	private static function text( $id, $label, $value, $description = '' ) {
		echo '<p class="form-field"><label>' . esc_html( $label ) . '</label><input type="text" name="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '">';
		if ( $description ) echo '<span class="description">' . esc_html( $description ) . '</span>';
		echo '</p>';
	}

	private static function number( $id, $label, $value, $minimum ) {
		echo '<p class="form-field"><label>' . esc_html( $label ) . '</label><input type="number" min="' . esc_attr( $minimum ) . '" step="1" name="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '"></p>';
	}

	private static function decimal( $id, $label, $value, $description = '' ) {
		echo '<p class="form-field"><label>' . esc_html( $label ) . '</label><input type="number" min="0" step="0.01" name="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '">';
		if ( $description ) echo '<span class="description">' . esc_html( $description ) . '</span>';
		echo '</p>';
	}

	public static function save_product( $product_id ) {
		if ( ! current_user_can( 'edit_post', $product_id ) ) return;
		$input = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product nonce.
		$stored = self::raw_config( $product_id );
		$previous = $stored['commerce_type'];
		$type = sanitize_key( $input['pandawoo_pro_commerce_type'] ?? $previous );
		$bundle = 'bundle' === $type || 'bundle' === $previous;
		$can_edit_bundle = Editions::supports_license( 'write' );
		if ( $bundle && ( ! $can_edit_bundle || ( ! Editions::active( 'pro' ) && ! in_array( $previous, array( '', 'none', 'normal', 'bundle' ), true ) ) ) ) {
			unset( $input['pandawoo_pro_commerce_type'] );
		}
		if ( Editions::active( 'flow' ) && ! Editions::active( 'pro' ) ) self::save_flow_config( $product_id, $input, 'pandawoo_pro_' );
		if ( Editions::active( 'pro' ) && false !== self::save_config( $product_id, $input, 'pandawoo_pro_' ) && ( isset( $input['pandawoo_pro_license_product_key'] ) || $type !== $previous ) ) {
			self::sync_license_mapping( $product_id );
		}
		if ( $can_edit_bundle && $bundle && isset( $input['pandawoo_pro_commerce_type'], $input['pandawoo_pro_bundle_price_mode'] ) ) {
			if ( ! ( Editions::active( 'pro' ) && Editions::supports_license( 'write', array(), 'pro' ) ) ) {
				if ( ! in_array( $previous, array( '', 'none', 'normal', 'bundle' ), true ) || ! in_array( $type, array( 'none', 'bundle' ), true ) ) return;
				update_post_meta( $product_id, self::PREFIX . 'commerce_type', $type );
			}
			self::save_bundle_products( $product_id, $input );
			if ( Editions::active( 'pro' ) && Editions::supports_license( 'write', array(), 'pro' ) && isset( $input['pandawoo_bundle_selection'] ) ) {
				update_post_meta( $product_id, '_pandawoo_bundle_selection', 'buyer' === $input['pandawoo_bundle_selection'] ? 'buyer' : '' );
			}
		}
	}

	public static function save_variation( $variation_id, $loop ) {
		if ( ! current_user_can( 'edit_post', $variation_id ) ) return;
		$input = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$field = 'pandawoo_pro_variation_' . $key;
			if ( isset( $_POST[ $field ][ $loop ] ) ) $input[ $field ] = wp_unslash( $_POST[ $field ][ $loop ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies its variation nonce.
		}
		if ( ! Editions::active( 'pro' ) ) { self::save_flow_config( $variation_id, $input, 'pandawoo_pro_variation_' ); return; }
		if ( false === self::save_config( $variation_id, $input, 'pandawoo_pro_variation_' ) ) return;
		self::sync_license_mapping( $variation_id );
	}

	private static function save_flow_config( $id, $input, $prefix ) {
		if ( ! Editions::supports_license( 'write' ) ) return;
		$keys = array( 'billing_type', 'billing_interval', 'interval_count', 'term_months', 'offer_key', 'trial_enabled', 'trial_days', 'retry_days', 'renewal_price', 'price_mode' );
		$previous = get_post_meta( $id, self::PREFIX . 'commerce_type', true );
		$types = array( '', 'none', 'normal', 'standard', 'bundle' );
		if ( in_array( $previous, $types, true ) && in_array( $input[ $prefix . 'commerce_type' ] ?? '', $types, true ) ) $keys[] = 'commerce_type';
		foreach ( $keys as $key ) {
			if ( ! isset( $input[ $prefix . $key ] ) || ! is_scalar( $input[ $prefix . $key ] ) ) continue;
			$value = sanitize_text_field( $input[ $prefix . $key ] );
			if ( in_array( $key, array( 'interval_count', 'term_months', 'trial_days' ), true ) ) $value = absint( $value );
			if ( 'renewal_price' === $key ) $value = wc_format_decimal( $value );
			update_post_meta( $id, self::PREFIX . $key, $value );
		}
	}

	private static function save_config( $object_id, $input, $prefix ) {
		$existing_type = (string) get_post_meta( $object_id, self::PREFIX . 'commerce_type', true );
		if ( ! Editions::supports_license( 'write', array(), 'pro' ) ) {
			$requested_type = sanitize_key( $input[ $prefix . 'commerce_type' ] ?? $existing_type );
			if ( in_array( $existing_type, array( '', 'normal', 'none' ), true ) && in_array( $requested_type, array( '', 'normal', 'none' ), true ) ) return false;
			if ( ! $existing_type || $requested_type !== $existing_type || ! Editions::supports_license( 'maintain', array( 'existing' => true ), 'pro' ) ) { if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) WC_Admin_Meta_Boxes::add_error( ContactPanda_License::operation_error()->get_error_message() ); return false; }
		}
		$defaults = self::defaults();
		foreach ( $defaults as $key => $default ) {
			$field = $prefix . $key;
			if ( ! array_key_exists( $field, $input ) ) continue;
			$value = $input[ $field ];
			if ( in_array( $key, array( 'interval_count', 'term_months', 'site_limit', 'license_tariff_id', 'trial_days' ), true ) ) $value = absint( $value );
			elseif ( 'renewal_price' === $key ) $value = wc_format_decimal( $value );
			elseif ( in_array( $key, array( 'entitlements', 'bundle_items' ), true ) ) $value = implode( ',', self::clean_keys( $value ) );
			else $value = sanitize_text_field( $value );
			update_post_meta( $object_id, self::PREFIX . $key, $value );
		}
		$commerce_type = sanitize_key( (string) get_post_meta( $object_id, self::PREFIX . 'commerce_type', true ) );
		if ( 'software' === $commerce_type ) { $commerce_type = 'licensed'; update_post_meta( $object_id, self::PREFIX . 'commerce_type', $commerce_type ); }
		if ( 'bundle' === $commerce_type && Editions::active( 'flow' ) && isset( $input[ $prefix . 'commerce_type' ] ) ) {
			update_post_meta( $object_id, self::PREFIX . 'license_product_key', '' );
			update_post_meta( $object_id, self::PREFIX . 'license_tariff_id', 0 );
		}
	}

	private static function save_bundle_products( $product_id, $input ) {
		$type = sanitize_key( (string) get_post_meta( $product_id, self::PREFIX . 'commerce_type', true ) );
		$ids = array_map( 'absint', (array) ( $input['pandawoo_pro_bundle_product_id'] ?? array() ) );
		$quantities = array_map( 'absint', (array) ( $input['pandawoo_pro_bundle_quantity'] ?? array() ) );
		$items = array();
		if ( 'bundle' === $type ) foreach ( $ids as $index=>$item_id ) {
			if ( ! $item_id || $item_id === absint( $product_id ) ) continue;
			$item_product = wc_get_product( $item_id ); if ( ! $item_product ) continue;
			$config_id = $item_product->is_type( 'variation' ) ? $item_product->get_parent_id() : $item_id;
			if ( 'bundle' === self::config( $config_id, $item_product->is_type( 'variation' ) ? $item_id : 0 )['commerce_type'] ) continue;
			$items[ $item_id ] = array( 'product_id'=>$item_id, 'quantity'=>max( 1, absint( $quantities[ $index ] ?? 1 ) ) );
		}
		update_post_meta( $product_id, self::PREFIX . 'bundle_products', wp_json_encode( array_values( $items ) ) );
		$mode = sanitize_key( wp_unslash( $input['pandawoo_pro_bundle_price_mode'] ?? 'fixed' ) );
		update_post_meta( $product_id, self::PREFIX . 'bundle_price_mode', 'components' === $mode ? 'components' : 'fixed' );
	}

	private static function sync_license_mapping( $object_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'cpls_product_mappings';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) return;
		$product = wc_get_product( $object_id ); if ( ! $product ) return;
		$variation_id = $product->is_type( 'variation' ) ? absint( $object_id ) : 0;
		$product_id = $variation_id ? absint( $product->get_parent_id() ) : absint( $object_id );
		$config = self::config( $product_id, $variation_id );
		$now = current_time( 'mysql', true );
		$wpdb->update( $table, array( 'status'=>'archived', 'updated_at'=>$now ), array( 'provider'=>'woocommerce', 'external_product_id'=>(string)$product_id, 'external_variation_id'=>$variation_id ? (string)$variation_id : '' ) );
		if ( 'bundle' === $config['commerce_type'] || ! absint( $config['license_tariff_id'] ) || ! $config['license_product_key'] ) return;
		$tariffs = $wpdb->prefix . 'cpls_tariffs'; $products = $wpdb->prefix . 'cpls_products';
		$tariff_product = sanitize_key( (string) $wpdb->get_var( $wpdb->prepare( "SELECT p.product_key FROM `{$tariffs}` t INNER JOIN `{$products}` p ON p.id=t.product_id WHERE t.id=%d AND t.status='active' AND p.status='active'", absint( $config['license_tariff_id'] ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $tariff_product !== sanitize_key( $config['license_product_key'] ) ) return;
		$wpdb->replace( $table, array( 'provider'=>'woocommerce', 'external_product_id'=>(string)$product_id, 'external_variation_id'=>$variation_id ? (string)$variation_id : '', 'tariff_id'=>absint($config['license_tariff_id']), 'status'=>'active', 'created_at'=>$now, 'updated_at'=>$now ) );
	}

	public static function config( $product_id, $variation_id = 0 ) {
		$product = self::raw_config( absint( $product_id ) );
		if ( ! $variation_id ) return $product;
		$variation = self::raw_config( absint( $variation_id ), true );
		foreach ( array_keys( self::defaults() ) as $key ) {
			if ( metadata_exists( 'post', absint( $variation_id ), self::PREFIX . $key ) ) $product[ $key ] = $variation[ $key ];
		}
		return $product;
	}

	private static function raw_config( $object_id, $allow_empty = false ) {
		$result = array();
		foreach ( self::defaults() as $key => $default ) {
			$value = get_post_meta( $object_id, self::PREFIX . $key, true );
			if ( '' === $value ) $value = self::legacy_value( $object_id, $key );
			$result[ $key ] = '' === $value && ! $allow_empty ? $default : $value;
		}
		$result['interval_count'] = max( 1, absint( $result['interval_count'] ) );
		$result['term_months'] = absint( $result['term_months'] );
		$result['trial_days'] = max( 1, min( 365, absint( $result['trial_days'] ) ) );
		$result['site_limit'] = absint( $result['site_limit'] );
		$result['entitlements'] = self::clean_keys( $result['entitlements'] );
		$result['bundle_items'] = self::clean_keys( $result['bundle_items'] );
		$result['bundle_products'] = is_array( $result['bundle_products'] ) ? $result['bundle_products'] : json_decode( (string) $result['bundle_products'], true );
		if ( ! is_array( $result['bundle_products'] ) ) $result['bundle_products'] = array();
		if ( 'software' === $result['commerce_type'] ) $result['commerce_type'] = 'licensed';
		return $result;
	}

	private static function defaults() {
		return array( 'commerce_type' => 'none', 'billing_type' => 'one_time', 'billing_interval' => 'year', 'interval_count' => 1, 'term_months' => 0, 'offer_key' => '', 'tariff_key' => '', 'license_product_key' => '', 'license_tariff_id' => 0, 'license_action' => 'new', 'entitlements' => array(), 'bundle_items' => array(), 'bundle_products' => array(), 'bundle_price_mode' => 'fixed', 'site_limit' => 1, 'price_mode' => 'locked', 'renewal_price' => '', 'trial_enabled' => 'no', 'trial_days' => 7, 'retry_days' => '1,3,7' );
	}

	private static function clean_keys( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/[\s,;]+/', (string) $value );
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', $items ) ) ) );
	}

	private static function legacy_value( $object_id, $key ) {
		$map = array( 'offer_key' => 'package_key', 'license_product_key' => 'product_key', 'bundle_items' => 'bundle_packages' );
		return isset( $map[ $key ] ) ? get_post_meta( $object_id, self::LEGACY_PREFIX . $map[ $key ], true ) : '';
	}

	public static function selected_components( $id, $config, $data ) {
		if ( 'buyer' !== get_post_meta( $id, '_pandawoo_bundle_selection', true ) ) return $config['bundle_products'];
		$selection = $data['pandawoo_selected_products'] ?? ( $_POST['pandawoo_selected_products'] ?? array() );
		if ( ! Editions::active( 'pro' ) || ! Editions::supports_license( 'use', array(), 'pro' ) || ! is_array( $selection ) || ! $selection ) {
			throw new Exception( __( 'Bitte wähle die Produkte für dein Paket.', 'pandawoo-pro' ) );
		}
		$allowed = array_column( $config['bundle_products'], null, 'product_id' );
		$chosen = array();
		foreach ( $selection as $item_id ) {
			if ( ! is_scalar( $item_id ) || ! ctype_digit( (string) $item_id ) || ! isset( $allowed[ $item_id ] ) ) {
				throw new Exception( __( 'Diese Produktauswahl ist für das Paket ungültig.', 'pandawoo-pro' ) );
			}
			$chosen[ $item_id ] = $allowed[ $item_id ];
		}
		ksort( $chosen, SORT_NUMERIC );
		return array_values( $chosen );
	}

	public static function add_bundle_items( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( self::$adding_bundle_items || ! empty( $cart_item_data['pandawoo_bundle_parent'] ) || ! function_exists( 'WC' ) || ! WC()->cart ) return;
		$config = self::config( $product_id, $variation_id );
		if ( 'bundle' !== $config['commerce_type'] || ! $config['bundle_products'] ) return;
		// WooCommerce already synchronized children when it merged this parent into an existing line.
		$parent = WC()->cart->get_cart_item( $cart_item_key );
		if ( $parent['quantity'] > $quantity ) return;
		$config['bundle_products'] = self::selected_components( $product_id, $config, $cart_item_data );
		self::$adding_bundle_items = true;
		try {
			foreach ( $config['bundle_products'] as $item ) {
				$selected = wc_get_product( absint( $item['product_id'] ?? 0 ) ); if ( ! $selected ) continue;
				$child_product_id = $selected->is_type( 'variation' ) ? absint( $selected->get_parent_id() ) : absint( $selected->get_id() );
				$child_variation_id = $selected->is_type( 'variation' ) ? absint( $selected->get_id() ) : 0;
				$child_config = self::config( $child_product_id, $child_variation_id ); if ( 'bundle' === $child_config['commerce_type'] ) continue;
				$child_quantity = max( 1, absint( $item['quantity'] ?? 1 ) ) * max( 1, absint( $quantity ) );
				$added = WC()->cart->add_to_cart( $child_product_id, $child_quantity, $child_variation_id, $child_variation_id ? $selected->get_variation_attributes() : array(), array( 'pandawoo_bundle_parent'=>$cart_item_key, 'pandawoo_bundle_parent_product'=>absint($product_id), 'pandawoo_bundle_component_quantity'=>max(1,absint($item['quantity']??1)), 'pandawoo_bundle_unit_price'=>(float)$selected->get_price() ) );
				if ( ! $added ) throw new Exception( __( 'A bundle component could not be added.', 'pandawoo-pro' ) );
			}
		} catch ( Exception $error ) {
			WC()->cart->remove_cart_item( $cart_item_key );
			throw $error;
		} finally {
			self::$adding_bundle_items = false;
		}
	}

	public static function validate_bundle( $passed, $product_id, $quantity, $variation_id = 0, $variations = array(), $cart_item_data = array() ) {
		if ( ! $passed || ! empty( $cart_item_data['pandawoo_bundle_parent'] ) ) return $passed;
		$config = self::config( $product_id, $variation_id ); if ( 'bundle' !== $config['commerce_type'] ) return $passed;
		try {
			$config['bundle_products'] = self::selected_components( $product_id, $config, $cart_item_data );
		} catch ( Exception $error ) {
			wc_add_notice( $error->getMessage(), 'error' );
			return false;
		}
		if ( ! $config['bundle_products'] ) { wc_add_notice( __( 'This bundle does not contain any products.', 'pandawoo-pro' ), 'error' ); return false; }
		foreach ( $config['bundle_products'] as $item ) {
			$product = wc_get_product( absint( $item['product_id'] ?? 0 ) );
			$required = max( 1, absint( $item['quantity'] ?? 1 ) ) * max( 1, absint( $quantity ) );
			$component_config = $product ? self::config( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(), $product->is_type( 'variation' ) ? $product->get_id() : 0 ) : array();
			if ( ! $product || 'bundle' === ( $component_config['commerce_type'] ?? '' ) || ! $product->is_purchasable() || ! $product->is_in_stock() || ( $required > 1 && $product->is_sold_individually() ) || ( $product->managing_stock() && ! $product->has_enough_stock( $required ) ) ) {
				wc_add_notice( __( 'One or more products in this bundle are currently unavailable in the required quantity.', 'pandawoo-pro' ), 'error' );
				return false;
			}
		}
		return true;
	}

	public static function price_bundle_items( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) return;
		$items = $cart->get_cart();
		foreach ( $items as $key=>$item ) if ( ! empty( $item['pandawoo_bundle_parent'] ) ) {
			$parent = $items[ (string) $item['pandawoo_bundle_parent'] ] ?? array();
			$config = $parent ? self::config( absint( $parent['product_id'] ?? 0 ), absint( $parent['variation_id'] ?? 0 ) ) : array();
			$item['data']->set_price( 'components' === ( $config['bundle_price_mode'] ?? 'fixed' ) ? (float) ( $item['pandawoo_bundle_unit_price'] ?? 0 ) : 0 );
		}
		foreach ( $items as $key=>$item ) {
			$config = self::config( absint( $item['product_id'] ?? 0 ), absint( $item['variation_id'] ?? 0 ) );
			if ( 'bundle' === $config['commerce_type'] && 'components' === $config['bundle_price_mode'] ) $item['data']->set_price( 0 );
		}
	}

	public static function sync_bundle_quantity( $cart_item_key, $quantity, $old_quantity, $cart ) {
		foreach ( $cart->get_cart() as $key=>$item ) if ( ( $item['pandawoo_bundle_parent'] ?? '' ) === $cart_item_key ) $cart->set_quantity( $key, max( 1, absint( $item['pandawoo_bundle_component_quantity'] ?? 1 ) ) * max( 1, absint( $quantity ) ), false );
	}

	public static function remove_bundle_items( $cart_item_key, $cart ) {
		foreach ( $cart->get_cart() as $key=>$item ) if ( ( $item['pandawoo_bundle_parent'] ?? '' ) === $cart_item_key ) $cart->remove_cart_item( $key );
	}

	public static function bundle_remove_link( $link, $cart_item_key ) {
		$item = function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_cart_item( $cart_item_key ) : array();
		return ! empty( $item['pandawoo_bundle_parent'] ) ? '' : $link;
	}

	public static function bundle_quantity_field( $html, $cart_item_key, $cart_item ) {
		return ! empty( $cart_item['pandawoo_bundle_parent'] ) ? '<span class="pandawoo-bundle-quantity">' . esc_html( absint( $cart_item['quantity'] ?? 1 ) ) . '</span>' : $html;
	}

	public static function bundle_item_data( $data, $cart_item ) {
		if ( ! empty( $cart_item['pandawoo_bundle_parent'] ) ) $data[] = array( 'key'=>__( 'Bundle', 'pandawoo-pro' ), 'value'=>__( 'Included product', 'pandawoo-pro' ) );
		return $data;
	}

	public static function store_bundle_order_data( $item, $cart_item_key, $values, $order ) {
		if ( ! empty( $values['pandawoo_bundle_parent'] ) ) {
			$item->add_meta_data( '_pandawoo_bundle_parent_key', sanitize_text_field( $values['pandawoo_bundle_parent'] ), true );
			$item->add_meta_data( '_pandawoo_bundle_parent_product', absint( $values['pandawoo_bundle_parent_product'] ?? 0 ), true );
			return;
		}
		$config = self::config( absint( $values['product_id'] ?? 0 ), absint( $values['variation_id'] ?? 0 ) );
		if ( isset( $values['pandawoo_selected_products'] ) ) {
			$item->add_meta_data( '_pandawoo_selected_products', array_map( 'intval', $values['pandawoo_selected_products'] ), true );
			$item->add_meta_data( '_pandawoo_selected_bundle_items', self::selected_components( $values['product_id'], $config, $values ), true );
			$item->add_meta_data( '_pandawoo_selected_bundle_price_mode', $config['bundle_price_mode'], true );
		}
		if ( 'bundle' === $config['commerce_type'] ) $item->add_meta_data( '_pandawoo_bundle_key', sanitize_text_field( $cart_item_key ), true );
	}

	public static function cart_has_subscription() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) return false;
		foreach ( WC()->cart->get_cart() as $item ) {
			$config = self::config( absint( $item['product_id'] ?? 0 ), absint( $item['variation_id'] ?? 0 ) );
			if ( 'none' !== $config['commerce_type'] && in_array( $config['billing_type'], array( 'subscription', 'fixed_term' ), true ) ) return true;
		}
		return false;
	}

	public static function registration_required( $required ) {
		// WooCommerce and payment extensions may ask for the registration setting
		// while the cart is itself being filtered. Reading the cart from inside
		// that filter must not recursively trigger the same check.
		if ( self::$checking_registration ) return $required;
		self::$checking_registration = true;
		try {
			return $required || self::cart_has_subscription();
		} finally {
			self::$checking_registration = false;
		}
	}
}
