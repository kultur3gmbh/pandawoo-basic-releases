<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

/**
 * Registers only the modules supplied by active editions. Stored WooCommerce
 * options, metadata, shortcodes and scheduled action names keep their identity.
 */
final class Editions {
	private static $modules = array();
	private static $files   = array();

	public static function register( $edition, $plugin_file, $modules ) {
		self::$files[ $edition ] = $plugin_file;
		foreach ( $modules as $module ) {
			if ( 'pro' === $edition && 'data-transfer' === $module && isset( self::$modules[ $module ] ) ) {
				continue;
			}
			self::$modules[ $module ] = dirname( $plugin_file ) . '/includes/class-pandawoo-pro-' . $module . '.php';
		}
	}

	public static function active( $edition ) {
		return isset( self::$files[ $edition ] ) && ! self::legacy_active();
	}

	public static function legacy_active() {
		return defined( 'PANDAWOO_PRO_VERSION' ) && ! isset( self::$files['pro'] );
	}

	public static function bundle_purchasable_without_pro( $purchasable, $product ) {
		$id = $product->get_parent_id() ?: $product->get_id();
		return $purchasable && ( 'buyer' !== get_post_meta( $id, '_pandawoo_bundle_selection', true ) || 'bundle' !== get_post_meta( $id, '_pandawoo_pro_commerce_type', true ) );
	}

	public static function boot() {
		if ( ! class_exists( '\WooCommerce' ) ) return;
		// A stored buyer bundle must keep its component and pricing requirements when Pro is deactivated.
		if ( ! self::active( 'pro' ) && ! self::legacy_active() ) {
			add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'bundle_purchasable_without_pro' ), 99, 2 );
			add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'bundle_purchasable_without_pro' ), 99, 2 );
		}
		if ( ! ( self::active( 'flow' ) || self::active( 'pro' ) ) ) {
			return;
		}

		$base = dirname( __DIR__ ) . '/';
		define( 'PANDAWOO_SHARED_PATH', $base );
		define( 'PANDAWOO_SHARED_URL', plugin_dir_url( $base . 'pandawoo-basic.php' ) );
		define( 'PANDAWOO_SHARED_ASSET_VERSION', (string) filemtime( __FILE__ ) );

		require_once __DIR__ . '/suite/functions.php';
		require_once __DIR__ . '/suite/shared/class-panda-license-center.php';
		load_plugin_textdomain( 'pandawoo-pro', false, dirname( plugin_basename( $base . 'pandawoo-basic.php' ) ) . '/languages' );

		if ( self::active( 'flow' ) ) {
			\Panda_License_Center::register( 'pandawoo-flow', array( 'label' => 'PandaWoo Flow', 'entitlement' => 'pandawoo-flow', 'version' => PANDAWOO_FLOW_VERSION ) );
			self::boot_module( 'field-integrations' );
			self::boot_module( 'digital-consent' );
			require_once __DIR__ . '/suite/class-pandawoo-purchase-layout.php';
			\PandaWoo_Purchase_Layout::register();
			self::boot_module( 'wishlist' );
			self::boot_module( 'product-tables' );
			// Old filter-set shortcodes still work alongside the Basic search.
			add_filter( 'pandawoo_basic_product_search_output', array( __CLASS__, 'advanced_search' ), 10, 2 );
		}
		if ( self::active( 'pro' ) ) {
			\Panda_License_Center::register( 'pandawoo-pro', array( 'label' => 'PandaWoo Pro', 'entitlement' => 'pandawoo-pro', 'version' => PANDAWOO_PRO_VERSION ) );
			self::register_invoice_template();
			self::load( 'commerce-products' );
			self::boot_module( 'buyer-bundles' );
			self::boot_module( 'reservations' );

			add_action( 'woocommerce_order_status_changed', static function ( $id, $old, $new ) {
				self::load( 'freefinance' );
				\PandaWoo_Pro_FreeFinance::order_status_changed( $id, $old, $new );
			}, 20, 3 );
			add_action( 'pandawoo_pro_freefinance_queue_worker', static function () {
				self::load( 'freefinance' );
				\PandaWoo_Pro_FreeFinance::process_queue();
			} );
			add_action( 'pandawoo_pro_eu_vat_sync', static function () {
				self::load( 'eu-vat' );
				\PandaWoo_Pro_EU_VAT::sync();
			} );
			add_action( 'pandawoo_pro_license_daily_check', static function () {
				self::load( 'license' );
				\PandaWoo_Pro_License::scheduled_check();
			} );
			// Earlier modular Pro versions depend on Basic to register their updater.
			if ( version_compare( PANDAWOO_PRO_VERSION, '0.5.0', '<' ) && self::load( 'updater' ) ) {
				new \PandaWoo_Pro_Updater();
			}
		}

		add_filter( 'woocommerce_add_cart_item_data', static function ( $data, $id, $variation ) {
			if ( 'buyer' !== get_post_meta( $id, '_pandawoo_bundle_selection', true ) ) return $data;
			self::load( 'commerce-products' );
			$config = \PandaWoo_Pro_Commerce_Products::config( $id, $variation );
			if ( 'bundle' === $config['commerce_type'] ) {
				$rows = \PandaWoo_Pro_Commerce_Products::selected_components( $id, $config, $data );
				$data['pandawoo_selected_products'] = array_map( 'intval', array_column( $rows, 'product_id' ) );
			}
			return $data;
		}, 10, 3 );
		self::boot_module( 'trials' );
		if ( ! self::active( 'pro' ) || version_compare( PANDAWOO_PRO_VERSION, '0.4.0', '>=' ) ) self::boot_module( 'price-agreements' );

		add_action( 'plugins_loaded', static function () {
			require_once __DIR__ . '/suite/class-pandawoo-pro-setup-access.php';
			\PandaWoo_Pro_Setup_Access::boot();
		}, 25 );

		if ( self::active( 'flow' ) && ( ! is_admin() || wp_doing_ajax() ) ) {
			add_filter( 'woocommerce_email_classes', static function ( $emails ) {
				self::boot_module( 'email-designer' );
				return \PandaWoo_Pro_Email_Designer::email_classes( $emails );
			}, 9998 );
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			self::boot_admin();
		} else {
			self::load( 'runtime' );
			\PandaWoo_Pro_Runtime::boot();

			// The designer also has authenticated AJAX handlers.
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			if ( wp_doing_ajax() ) {
				self::boot_ajax( $action );
			}
		}
	}

	// German Market treats even a pass-through filter as an explicit template override.
	private static function register_invoice_template() {
		$settings = (array) get_option( 'contactpanda_woocommerce_settings', array() );
		if ( empty( $settings['invoice_module_enabled'] ) || 'german_market' !== ( $settings['invoice_provider'] ?? '' ) || 'pandawoo' !== ( $settings['invoice_template_mode'] ?? '' ) ) {
			return;
		}
		if ( 'scheduled' === ( $settings['invoice_switch_mode'] ?? '' ) && ( $settings['invoice_switch_date'] ?? '' ) > current_time( 'Y-m-d' ) ) {
			return;
		}
		$bridge = dirname( self::$files['pro'] ) . '/templates/german-market-invoice-content.php';
		if ( is_readable( $bridge ) && self::load( 'document-templates' ) ) {
			add_filter( 'wp_wc_invoice_pdf_template_invoice_content', static function ( $original ) use ( $bridge ) {
				if ( is_callable( array( 'PandaWoo_Pro_Document_Templates', 'set_provider_template' ) ) ) \PandaWoo_Pro_Document_Templates::set_provider_template( $original );
				return $bridge;
			}, 20 );
		}
	}

	private static function boot_ajax( $action ) {
		if ( self::active( 'flow' ) && 0 === strpos( $action, 'pandawoo_email_designer_' ) ) {
			self::boot_module( 'email-designer' );
			return;
		}

		$modules = array(
			'pandawoo_document_layout' => 'document-templates',
			'pandawoo_pro_preview_visual_content' => 'visual-layouts',
			'pandawoo_rebuild_filter_index' => 'product-filters',
			'pandawoo_export_product_choices' => 'data-transfer',
			'pandawoo_save_transfer_preset' => 'data-transfer',
			'pandawoo_delete_transfer_preset' => 'data-transfer',
			'panda_transfer_preset' => 'data-transfer',
		);
		if ( isset( $modules[ $action ] ) ) {
			self::boot_module( $modules[ $action ] );
		}
		if ( in_array( $action, array( 'woocommerce_load_variations', 'woocommerce_save_variations', 'woocommerce_add_variation' ), true ) ) {
			self::boot_module( 'commerce-products' );
			self::boot_module( 'name-price' );
		}
	}

	private static function boot_admin() {
		if ( self::load( 'commerce-schema' ) ) {
			self::load( 'commerce-schema' );
			\PandaWoo_Pro_Commerce_Schema::maybe_upgrade();
			self::boot_module( 'subscriptions' );
		}
		self::boot_module( 'commerce-products' );
		self::boot_module( 'registration' );
		self::boot_module( 'core' );
		foreach ( array(
			'license', 'dynamic-content', 'document-templates', 'visual-layouts', 'sales-tools',
			'sales-promotion', 'data-transfer', 'accounting-export', 'order-transfer', 'product-filters',
			'migration-assistant', 'freefinance', 'eu-vat', 'email-designer', 'name-price',
			'gift-vouchers', 'contributors', 'product-archive', 'product-badges',
		) as $module ) {
			self::boot_module( $module );
		}
		if ( self::active( 'flow' ) ) {
			add_action( 'init', static function () {
				add_rewrite_endpoint( 'pandawoo-vouchers', EP_ROOT | EP_PAGES );
			} );
		}
	}

	private static function module_class( $module ) {
		if ( 'core' === $module ) {
			return 'PandaWoo_Pro';
		}
		if ( 'eu-vat' === $module ) {
			return 'PandaWoo_Pro_EU_VAT';
		}
		return 'PandaWoo_Pro_' . str_replace( ' ', '_', ucwords( str_replace( '-', ' ', $module ) ) );
	}

	public static function load( $module ) {
		if ( in_array( $module, array( 'visual-layouts', 'product-archive' ), true ) || self::legacy_active() || ! ( self::active( 'flow' ) || self::active( 'pro' ) ) ) {
			return false;
		}
		$shared = array(
			'commerce-schema' => 'class-pandawoo-pro-commerce-schema.php',
			'subscriptions' => 'class-pandawoo-pro-subscriptions.php',
			'trials' => 'class-pandawoo-pro-trials.php',
			'price-agreements' => 'class-pandawoo-pro-price-agreements.php',
			'core' => 'class-pandawoo-pro.php',
			'runtime' => 'class-pandawoo-pro-runtime.php',
			'dynamic-content' => 'class-pandawoo-pro-dynamic-content.php',
			'commerce-products' => 'class-pandawoo-pro-commerce-products.php',
		);
		$path = isset( $shared[ $module ] ) ? __DIR__ . '/suite/' . $shared[ $module ] : ( self::$modules[ $module ] ?? '' );
		if ( isset( self::$modules[ $module ] ) && in_array( $module, array( 'subscriptions', 'trials', 'commerce-schema' ), true ) && is_file( self::$modules[ $module ] ) ) {
			$path = self::$modules[ $module ];
		}
		if ( ! $path || ! is_file( $path ) ) {
			return false;
		}
		if ( 'freefinance' === $module ) {
			self::load( 'core' );
		}
		if ( 'subscriptions' === $module ) {
			self::load( 'commerce-schema' );
			self::load( 'commerce-products' );
		}
		require_once $path;
		return class_exists( self::module_class( $module ), false );
	}

	private static function boot_module( $module ) {
		if ( self::load( $module ) ) {
			$class = self::module_class( $module );
			$class::boot();
		}
	}

	public static function advanced_search( $output, $attributes ) {
		if ( '' !== $output || empty( $attributes['filter_set'] ) || ! self::load( 'product-search' ) ) {
			return $output;
		}
		return \PandaWoo_Pro_Product_Search::shortcode( $attributes );
	}

	public static function supports_license( $operation = 'use', $context = array(), $edition = 'flow' ) {
		if ( ! class_exists( '\ContactPanda_License', false ) ) {
			return false;
		}
		$entitlements = 'pro' === $edition ? array( 'pandawoo-pro' ) : array( 'pandawoo-flow', 'pandawoo-pro' );
		foreach ( $entitlements as $key ) {
			$allowed = 'use' === $operation
				? \ContactPanda_License::entitled( $key )
				: \ContactPanda_License::allows( $key, $operation, $context );
			if ( $allowed ) {
				return true;
			}
		}
		return false;
	}

	public static function asset( $name ) {
		foreach ( array_merge( array( __DIR__ . '/../pandawoo-basic.php' ), array_values( self::$files ) ) as $file ) {
			if ( is_file( dirname( $file ) . '/assets/' . $name ) ) {
				return plugins_url( 'assets/' . $name, $file );
			}
		}
		return '';
	}
}
