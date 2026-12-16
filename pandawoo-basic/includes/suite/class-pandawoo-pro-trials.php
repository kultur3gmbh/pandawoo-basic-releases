<?php

defined( 'ABSPATH' ) || exit;

/** Native trial agreements; card details and payment authorization remain with the gateway. */
final class PandaWoo_Pro_Trials {
	public static function boot() {
		add_action( 'wp_enqueue_scripts', static function () {
			if ( is_checkout() && ! is_wc_endpoint_url() && self::apple_trial() && wp_script_is( 'wc-stripe-actions', 'registered' ) ) {
				wp_enqueue_script( 'pandawoo-apple-trial', PANDAWOO_SHARED_URL . 'assets/trial-apple-pay.js', array( 'wc-stripe-actions' ), PANDAWOO_SHARED_ASSET_VERSION, true );
			}
		}, 100 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'cart_prices' ), 9999 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'validate_cart' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'reject_block_trial' ), 1 );
		add_action( 'cpls_trial_ended', array( __CLASS__, 'license_ended' ), 40, 2 );
		add_filter( 'woocommerce_cart_needs_payment', array( __CLASS__, 'needs_payment' ), 99 );
		add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'order_needs_payment' ), 99, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'gateways' ), 99 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'cart_item_data' ), 30, 2 );
		add_filter( 'wc_stripe_force_save_payment_method', array( __CLASS__, 'force_save' ), 99, 2 );
		add_filter( 'wc_ppcp_add_payment_method_data', array( __CLASS__, 'paypal_payment_method_data' ), 99, 3 );
		add_filter( 'wc_ppcp_checkout_payment_method_save_required', array( __CLASS__, 'paypal_save_required' ), 99, 3 );
		add_filter( 'wc_ppcp_process_payment_result', array( __CLASS__, 'process_paypal_trial' ), 5, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'snapshot' ), 99, 4 );
		add_action( 'woocommerce_order_item_meta_end', array( __CLASS__, 'order_item_summary' ), 30, 4 );
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'checkout_notice' ) );
		add_action( 'admin_footer', array( __CLASS__, 'admin_script' ) );
		add_filter( 'contactpanda_woocommerce_charge_renewal', array( __CLASS__, 'charge_stripe' ), 40, 3 );
		add_filter( 'contactpanda_woocommerce_charge_renewal', array( __CLASS__, 'charge_paypal' ), 41, 3 );
	}

	public static function config( $product_id, $variation_id = 0 ) {
		pandawoo_suite_load_module( 'commerce-products' );
		return PandaWoo_Pro_Commerce_Products::config( $product_id, $variation_id );
	}

	public static function enabled( $config ) {
		return 'yes' === ( $config['trial_enabled'] ?? 'no' ) && 'none' !== ( $config['commerce_type'] ?? 'none' ) && 'subscription' === ( $config['billing_type'] ?? '' );
	}

	public static function retry_delays( $value ) {
		$values = preg_split( '/[\s,;]+/', trim( (string) $value ), -1, PREG_SPLIT_NO_EMPTY );
		return array_map( static function ( $days ) { return min( 365, max( 1, absint( $days ) ) ) * DAY_IN_SECONDS; }, array_slice( $values, 0, 12 ) );
	}

	public static function cart_trials() {
		$result = array();
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) return $result;
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$config = self::config( absint( $item['product_id'] ?? 0 ), absint( $item['variation_id'] ?? 0 ) );
			if ( self::enabled( $config ) ) $result[ $key ] = array( 'item' => $item, 'config' => $config );
		}
		return $result;
	}

	public static function cart_prices( $cart ) {
		foreach ( $cart->get_cart() as $key => $item ) {
			$config = self::config( absint( $item['product_id'] ?? 0 ), absint( $item['variation_id'] ?? 0 ) );
			if ( ! self::enabled( $config ) ) continue;
			// Cart product objects are mutable clones; never save a zero price on the product.
			$cart->cart_contents[ $key ]['data'] = clone $item['data'];
			$cart->cart_contents[ $key ]['data']->set_price( 0 );
		}
	}

	public static function validate_cart() {
		$trials = self::cart_trials();
		if ( ! $trials ) return;
		if ( count( WC()->cart->get_cart() ) !== 1 || count( $trials ) !== 1 || 1 !== (int) reset( $trials )['item']['quantity'] ) {
			wc_add_notice( __( 'A free trial must be ordered separately with a quantity of one.', 'pandawoo-pro' ), 'error' );
		}
		foreach ( $trials as $trial ) {
			$config = $trial['config'];
			$product = wc_get_product( absint( $trial['item']['variation_id'] ?: $trial['item']['product_id'] ) );
			if ( ! $product || ! $product->is_virtual() || (float) $product->get_price() <= 0 ) wc_add_notice( __( 'A trial requires a virtual subscription product with a regular positive price.', 'pandawoo-pro' ), 'error' );
			$unit = in_array( $config['billing_interval'], array( 'day', 'week', 'month', 'year' ), true ) ? $config['billing_interval'] : 'month';
			if ( time() + absint( $config['trial_days'] ) * DAY_IN_SECONDS >= strtotime( '+' . absint( $config['interval_count'] ) . ' ' . $unit ) ) {
				wc_add_notice( __( 'The trial duration must be shorter than the billing period.', 'pandawoo-pro' ), 'error' );
			}
		}
	}

	/** Block checkout must never silently complete a trial without its saved-card agreement. */
	public static function reject_block_trial( $order ) {
		if ( self::cart_trials() || self::order_has_trial( $order ) ) throw new Exception( __( 'Please use the classic checkout for this free trial.', 'pandawoo-pro' ) );
	}

	public static function license_ended( $license, $reason ) {
		if ( 'deactivated' !== $reason || 'woocommerce' !== ( $license['provider'] ?? '' ) ) return;
		pandawoo_suite_load_module( 'subscriptions' );
		$id = absint( $license['provider_metadata']['subscription_id'] ?? 0 );
		PandaWoo_Pro_Subscriptions::cancel_unpaid_trial( $id );
	}

	public static function validate_checkout() {
		if ( ! self::cart_trials() ) return;
		$customer_id = get_current_user_id();
		$email = sanitize_email( wp_unslash( $_POST['billing_email'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce validates checkout.
		if ( ! $customer_id ) wc_add_notice( __( 'An account is required for a free trial so the saved payment method and later cancellation remain securely assigned.', 'pandawoo-pro' ), 'error' );
		foreach ( self::cart_trials() as $trial ) {
			$product_id = absint( $trial['item']['product_id'] ?? 0 );
			$variation_id = absint( $trial['item']['variation_id'] ?? 0 );
			if ( self::trial_already_used( $customer_id, $email, $product_id, $variation_id, $trial['config'] ) ) {
				wc_add_notice( __( 'The free trial has already been used for this licensee and product. Please choose the regular annual license.', 'pandawoo-pro' ), 'error' );
			}
		}
		$method = sanitize_key( wp_unslash( $_POST['payment_method'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce validates checkout.
		$supported = ( 'stripe_cc' === $method && self::stripe_gateway() ) || ( 'stripe_applepay' === $method && self::apple_trial() && self::stripe_gateway( $method ) ) || ( 'ppcp' === $method && self::paypal_gateway() );
		if ( ! $supported ) wc_add_notice( __( 'This trial requires a supported Stripe or PayPal payment method that can be saved for the later automatic charge.', 'pandawoo-pro' ), 'error' );
	}

	/** A trial remains consumed after cancellation, expiry or paid conversion. */
	public static function trial_already_used( $customer_id, $email, $product_id, $variation_id, $config = array() ) {
		if ( ! pandawoo_pro_subscriptions_available() ) return false;
		$customer_id = absint( $customer_id );
		$email = strtolower( sanitize_email( $email ) );
		if ( ! $customer_id && ! $email ) return true;
		global $wpdb;
		$table = PandaWoo_Pro_Subscriptions::table();
		$identity = array(); $args = array();
		if ( $customer_id ) { $identity[] = 'customer_user_id=%d'; $args[] = $customer_id; }
		if ( $email ) { $identity[] = 'LOWER(billing_email)=%s'; $args[] = $email; }
		$product_key = sanitize_key( $config['license_product_key'] ?? '' );
		if ( $product_key ) { $product = 'license_product_key=%s'; $args[] = $product_key; }
		else { $product = 'product_id=%d'; $args[] = absint( $product_id ?: $variation_id ); }
		$sql = "SELECT id FROM `{$table}` WHERE trial_ends_at IS NOT NULL AND (" . implode( ' OR ', $identity ) . ") AND {$product} LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prefix-safe internal table; conditions are fixed.
		return (bool) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
	}

	public static function needs_payment( $needed ) { return $needed || (bool) self::cart_trials(); }
	public static function force_save( $save, $order = null ) { return $save || ( $order ? self::order_has_trial( $order ) : (bool) self::cart_trials() ); }
	public static function order_has_trial( $order ) {
		foreach ( $order->get_items( 'line_item' ) as $item ) if ( $item->get_meta( '_pandawoo_trial_terms', true ) ) return true;
		return false;
	}
	public static function order_needs_payment( $needed, $order ) {
		return $needed || ( $order && $order->has_status( array( 'pending', 'failed' ) ) && self::order_has_trial( $order ) );
	}
	public static function gateways( $gateways ) {
		if ( is_admin() || ! self::cart_trials() ) return $gateways;
		$supported = array();
		if ( self::stripe_gateway() && isset( $gateways['stripe_cc'] ) ) $supported['stripe_cc'] = $gateways['stripe_cc'];
		if ( isset( $gateways['stripe_applepay'] ) && self::apple_trial() && self::stripe_gateway( 'stripe_applepay' ) ) $supported['stripe_applepay'] = $gateways['stripe_applepay'];
		if ( self::paypal_gateway() && isset( $gateways['ppcp'] ) ) $supported['ppcp'] = $gateways['ppcp'];
		return $supported;
	}
	// The wallet pilot is available in Stripe's test environment until an end-to-end authorization has been verified.
	private static function apple_trial() {
		if ( ! function_exists( 'wc_stripe_mode' ) || 'test' !== wc_stripe_mode() || ! function_exists( 'wc_stripe_add_number_precision' ) ) return false;
		$trials = self::cart_trials();
		if ( count( $trials ) !== 1 || count( WC()->cart->get_cart() ) !== 1 ) return false;
		$trial = reset( $trials );
		return 1 === (int) $trial['item']['quantity'] && 'year' === $trial['config']['billing_interval'] && 1 === (int) $trial['config']['interval_count'];
	}

	private static function stripe_gateway( $method = 'stripe_cc' ) {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) return null;
		$gateway = WC()->payment_gateways()->payment_gateways()[ $method ] ?? null;
		return $gateway && isset( $gateway->client, $gateway->payment_controller ) && ( is_callable( array( $gateway->payment_controller, 'get_payment_intent_args' ) ) || function_exists( 'wc_stripe_add_number_precision' ) ) && class_exists( 'WC_Stripe_Constants' ) ? $gateway : null;
	}
	private static function paypal_gateway() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) return null;
		$gateway = WC()->payment_gateways()->payment_gateways()['ppcp'] ?? null;
		return $gateway && isset( $gateway->payment_handler->client ) && is_callable( array( $gateway, 'get_payment_method_token_instance' ) ) && is_callable( array( $gateway, 'get_payment_token_id_from_request' ) ) ? $gateway : null;
	}

	/** Tell Payment Plugins for PayPal to create a setup token for a zero-total trial. */
	public static function paypal_payment_method_data( $data, $context, $payment_method ) {
		if ( self::cart_trials() && $payment_method && 'ppcp' === ( $payment_method->id ?? '' ) ) $data['needsSetupToken'] = true;
		return $data;
	}
	public static function paypal_save_required( $required, $payment_method, $order ) {
		return $required || ( $payment_method && 'ppcp' === ( $payment_method->id ?? '' ) && $order && self::order_has_trial( $order ) );
	}

	/** Complete the initial 0 EUR order only after PayPal returned a customer-owned vault token. */
	public static function process_paypal_trial( $result, $order, $payment_method ) {
		if ( $result || ! $order || ! self::order_has_trial( $order ) || ! $payment_method || 'ppcp' !== ( $payment_method->id ?? '' ) ) return $result;
		if ( ! $order->get_customer_id() ) return new WP_Error( 'pandawoo_paypal_customer', __( 'An account is required so the saved PayPal payment method can be assigned securely.', 'pandawoo-pro' ) );
		if ( ! class_exists( '\\PaymentPlugins\\WooCommerce\\PPCP\\Utils' ) || ! class_exists( '\\PaymentPlugins\\WooCommerce\\PPCP\\Customer' ) || ! class_exists( '\\PaymentPlugins\\WooCommerce\\PPCP\\Constants' ) || ! function_exists( 'wc_ppcp_get_container' ) ) return new WP_Error( 'pandawoo_paypal_version', __( 'The installed PayPal plugin does not provide the required vault interface.', 'pandawoo-pro' ) );
		try {
			$client = $payment_method->payment_handler->client;
			$container = wc_ppcp_get_container();
			$factories = $container->get( \PaymentPlugins\WooCommerce\PPCP\Factories\CoreFactories::class );
			$factories->initialize( $order, $payment_method );
			$using_saved = is_callable( array( $payment_method, 'should_use_saved_payment_method' ) ) && $payment_method->should_use_saved_payment_method();
			if ( $using_saved ) {
				$token_remote = (string) $payment_method->get_saved_payment_method_token_id_from_request( $order );
			} else {
				$token_remote = (string) $payment_method->get_payment_token_id_from_request();
				if ( ! $token_remote ) {
					$setup_token = $client->orderMode( $order )->setupTokens->create( $factories->setupToken->create( 'checkout' ) );
					if ( is_wp_error( $setup_token ) || ! is_callable( array( $setup_token, 'getApprovalUrl' ) ) ) throw new Exception( __( 'The PayPal payment authorization could not be created.', 'pandawoo-pro' ) );
					return array( 'result' => 'success', 'redirect' => $setup_token->getApprovalUrl() );
				}
				$programmatic = is_callable( array( $payment_method, 'get_payment_token_id' ) ) && $payment_method->get_payment_token_id();
				$nonce = is_callable( array( $payment_method, 'get_payment_token_nonce_from_request' ) ) ? (string) $payment_method->get_payment_token_nonce_from_request() : '';
				if ( ! $programmatic && ! \PaymentPlugins\WooCommerce\PPCP\Utils::verify_payment_token_hash( $token_remote, $nonce ) ) throw new Exception( __( 'The PayPal payment authorization could not be verified.', 'pandawoo-pro' ) );
			}
			$paypal_token = $client->orderMode( $order )->paymentTokensV3->retrieve( $token_remote );
			if ( is_wp_error( $paypal_token ) ) throw new Exception( $paypal_token->get_error_message() );
			$customer = \PaymentPlugins\WooCommerce\PPCP\Customer::instance( $order->get_customer_id(), $client->getEnvironment() );
			$remote_customer = (string) $paypal_token->getCustomer()->getId();
			if ( ! $customer->has_id() ) { $customer->set_id( $remote_customer ); $customer->save(); }
			elseif ( ! hash_equals( (string) $customer->get_id(), $remote_customer ) ) throw new Exception( __( 'The PayPal customer does not match the purchasing account.', 'pandawoo-pro' ) );
			$token = $payment_method->get_payment_method_token_instance();
			$token->set_user_id( $order->get_customer_id() );
			$token->initialize_from_payment_token( $paypal_token );
			if ( ! $using_saved ) $token->save();
			$order->set_payment_method_title( $token->get_payment_method_title() );
			if ( $token->get_id() ) $order->add_payment_token( $token );
			$order->update_meta_data( \PaymentPlugins\WooCommerce\PPCP\Constants::PAYMENT_METHOD_TOKEN, $token->get_token() );
			$order->update_meta_data( \PaymentPlugins\WooCommerce\PPCP\Constants::PPCP_ENVIRONMENT, $client->getEnvironment() );
			$order->save();
			$order->payment_complete();
			return true;
		} catch ( Throwable $error ) {
			return new WP_Error( 'pandawoo_paypal_trial', $error->getMessage() ?: __( 'The PayPal payment authorization could not be saved.', 'pandawoo-pro' ) );
		}
	}

	public static function snapshot( $item, $cart_key, $values, $order ) {
		$config = self::config( absint( $values['product_id'] ?? 0 ), absint( $values['variation_id'] ?? 0 ) );
		if ( 'bundle' === $config['commerce_type'] && isset( $values['pandawoo_selected_products'] ) ) {
			$config['bundle_products'] = PandaWoo_Pro_Commerce_Products::selected_components( $values['product_id'], $config, $values );
		}
		if ( 'none' !== $config['commerce_type'] && in_array( $config['billing_type'], array( 'subscription', 'fixed_term' ), true ) ) $item->update_meta_data( '_pandawoo_contract_config', $config );
		if ( ! self::enabled( $config ) ) return;
		$product = wc_get_product( absint( $values['variation_id'] ?: $values['product_id'] ) );
		if ( ! $product || ! $product->is_virtual() || (float) $product->get_price() <= 0 ) throw new Exception( __( 'A trial requires a virtual subscription product with a regular positive price.', 'pandawoo-pro' ) );
		$days = max( 1, min( 365, absint( $config['trial_days'] ) ) );
		$terms = array(
			'config' => $config,
			'days' => $days,
			'amount' => (float) wc_get_price_excluding_tax( $product, array( 'qty' => 1 ) ),
			'gross_amount' => (float) wc_get_price_including_tax( $product, array( 'qty' => 1 ) ),
			'currency' => get_woocommerce_currency(),
			'first_payment_at' => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ),
			'retry_delays' => self::retry_delays( $config['retry_days'] ),
		);
		$item->update_meta_data( '_pandawoo_trial_terms', $terms );
	}

	public static function cart_item_data( $data, $cart_item ) {
		$config = self::config( absint( $cart_item['product_id'] ?? 0 ), absint( $cart_item['variation_id'] ?? 0 ) );
		if ( ! self::enabled( $config ) ) return $data;
		$product = wc_get_product( absint( $cart_item['variation_id'] ?: $cart_item['product_id'] ) );
		if ( ! $product ) return $data;
		$days = max( 1, min( 365, absint( $config['trial_days'] ) ) );
		$terms = array( 'config' => $config, 'days' => $days, 'gross_amount' => (float) wc_get_price_including_tax( $product, array( 'qty' => 1 ) ), 'currency' => get_woocommerce_currency(), 'first_payment_at' => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) );
		$agreement = PandaWoo_Pro_Price_Agreements::quote( $cart_item );
		if ( $agreement ) $terms['gross_amount'] = $agreement['gross'];
		foreach ( self::display_rows( $terms ) as $row ) $data[] = $row;
		return $data;
	}

	public static function order_item_summary( $item_id, $item, $order, $plain_text = false ) {
		unset( $item_id, $order );
		$terms = $item instanceof WC_Order_Item_Product ? $item->get_meta( '_pandawoo_trial_terms', true ) : array();
		if ( ! is_array( $terms ) || ! $terms ) return;
		$rows = self::display_rows( $terms );
		if ( $plain_text ) {
			foreach ( $rows as $row ) echo "\n" . wp_strip_all_tags( $row['key'] . ': ' . $row['value'] );
			return;
		}
		echo '<div class="pandawoo-trial-order-summary">';
		foreach ( $rows as $row ) echo '<p><strong>' . esc_html( $row['key'] ) . ':</strong> ' . wp_kses_post( $row['value'] ) . '</p>';
		echo '</div>';
	}

	public static function display_rows( $terms ) {
		$config = is_array( $terms['config'] ?? null ) ? $terms['config'] : array();
		$currency = sanitize_text_field( $terms['currency'] ?? get_woocommerce_currency() );
		$gross = (float) ( $terms['gross_amount'] ?? 0 );
		$timestamp = ! empty( $terms['first_payment_at'] ) ? strtotime( (string) $terms['first_payment_at'] . ' UTC' ) : false;
		$date = $timestamp ? wp_date( get_option( 'date_format' ), $timestamp ) : '—';
		$count = max( 1, absint( $config['interval_count'] ?? 1 ) );
		$unit = sanitize_key( $config['billing_interval'] ?? 'year' );
		$cadence = 'year' === $unit && 1 === $count ? __( 'annually', 'pandawoo-pro' ) : sprintf( __( 'every %1$d %2$s', 'pandawoo-pro' ), $count, $unit );
		$price = wc_price( $gross, array( 'currency' => $currency ) ) . ' ' . esc_html__( 'incl. VAT', 'pandawoo-pro' );
		return array(
			array( 'key' => __( 'Due today', 'pandawoo-pro' ), 'value' => wc_price( 0, array( 'currency' => $currency ) ) ),
			array( 'key' => __( 'First charge', 'pandawoo-pro' ), 'value' => esc_html( $date ) . ' — ' . $price ),
			array( 'key' => __( 'Thereafter', 'pandawoo-pro' ), 'value' => esc_html( $cadence ) . ' — ' . $price ),
		);
	}

	/** Resolve only a gateway-issued token belonging to the purchasing customer. */
	public static function token_id( $order ) {
		if ( ! $order->get_customer_id() || ! class_exists( 'WC_Payment_Tokens' ) ) return 0;
		foreach ( (array) $order->get_payment_tokens() as $id ) {
			$token = WC_Payment_Tokens::get( absint( $id ) );
			if ( $token && (int) $token->get_user_id() === (int) $order->get_customer_id() && $token->get_gateway_id() === $order->get_payment_method() ) return absint( $token->get_id() );
		}
		$remote = '';
		if ( in_array( $order->get_payment_method(), array( 'stripe_cc', 'stripe_applepay' ), true ) && class_exists( 'WC_Stripe_Constants' ) ) $remote = (string) $order->get_meta( WC_Stripe_Constants::PAYMENT_METHOD_TOKEN, true );
		elseif ( 'ppcp' === $order->get_payment_method() && class_exists( '\\PaymentPlugins\\WooCommerce\\PPCP\\Constants' ) ) $remote = (string) $order->get_meta( \PaymentPlugins\WooCommerce\PPCP\Constants::PAYMENT_METHOD_TOKEN, true );
		if ( ! $remote ) return 0;
		foreach ( WC_Payment_Tokens::get_customer_tokens( $order->get_customer_id(), $order->get_payment_method() ) as $token ) {
			if ( hash_equals( $remote, (string) $token->get_token() ) ) return absint( $token->get_id() );
		}
		return 0;
	}

	/** Native Payment Plugins Stripe adapter; no WooCommerce Subscriptions dependency. */
	public static function charge_stripe( $result, $order, $subscription ) {
		$method = $subscription['payment_method'] ?? '';
		if ( null !== $result || ! in_array( $method, array( 'stripe_cc', 'stripe_applepay' ), true ) ) return $result;
		$gateway = self::stripe_gateway( $method );
		$token = class_exists( 'WC_Payment_Tokens' ) ? WC_Payment_Tokens::get( absint( $subscription['payment_token_id'] ?? 0 ) ) : null;
		if ( ! $gateway || ! $token || (int) $token->get_user_id() !== (int) $subscription['customer_user_id'] || $token->get_gateway_id() !== $method ) return new WP_Error( 'pandawoo_trial_token', __( 'A valid saved payment method is required.', 'pandawoo-pro' ) );
		$initial = wc_get_order( absint( $subscription['initial_order_id'] ) );
		if ( ! $initial || ! $initial->get_customer_id() || (int) $initial->get_customer_id() !== (int) $order->get_customer_id() || (int) $initial->get_customer_id() !== (int) $subscription['customer_user_id'] || $initial->get_payment_method() !== $order->get_payment_method() ) return new WP_Error( 'pandawoo_trial_order', __( 'The initial subscription order is unavailable.', 'pandawoo-pro' ) );
		try {
			$args = is_callable( array( $gateway->payment_controller, 'get_payment_intent_args' ) )
				? $gateway->payment_controller->get_payment_intent_args( $order )
				: array( 'amount' => wc_stripe_add_number_precision( $order->get_total(), $order->get_currency() ), 'currency' => strtolower( $order->get_currency() ), 'payment_method_types' => array( 'card' ) );
			unset( $args['setup_future_usage'] );
			$args['amount'] = (int) $args['amount'];
			$args['currency'] = strtolower( $order->get_currency() );
			$args['payment_method'] = $token->get_token();
			$args['customer'] = $initial->get_meta( WC_Stripe_Constants::CUSTOMER_ID, true );
			if ( ! $args['customer'] && method_exists( $token, 'get_customer_id' ) ) $args['customer'] = $token->get_customer_id();
			if ( ! $args['customer'] ) return new WP_Error( 'pandawoo_trial_customer', __( 'The saved payment customer is unavailable.', 'pandawoo-pro' ) );
			$args['confirm'] = true;
			$args['off_session'] = true;
			$args['metadata']['order_id'] = $order->get_id();
			$client = $gateway->client->mode( $initial );
			$intent_id = (string) $order->get_meta( '_pandawoo_payment_intent', true );
			// The stable key prevents duplicate debits even if the response is lost.
			$intent = $intent_id ? $client->paymentIntents->retrieve( $intent_id ) : $client->paymentIntents->create( $args, array( 'idempotency_key' => 'pandawoo-order-' . $order->get_id() . '-' . $order->get_order_key() ) );
			if ( is_wp_error( $intent ) || empty( $intent->id ) ) return array( 'pending' => true );
			$order->update_meta_data( '_pandawoo_payment_intent', $intent->id );
			$order->update_meta_data( WC_Stripe_Constants::PAYMENT_INTENT_ID, $intent->id );
			$order->save();
			if ( 'succeeded' === $intent->status ) {
				if ( (int) ( $intent->amount_received ?? -1 ) !== $args['amount'] || strtolower( $intent->currency ?? '' ) !== $args['currency']
					|| ( $intent->customer ?? '' ) !== $args['customer'] || (int) ( $intent->metadata->order_id ?? 0 ) !== $order->get_id() ) return array( 'pending' => true );
				return array( 'paid' => true, 'transaction_id' => $intent->id );
			}
			if ( in_array( $intent->status, array( 'processing', 'requires_capture' ), true ) ) return array( 'pending' => true );
			return new WP_Error( 'pandawoo_payment_action', __( 'The payment requires customer action. The renewal can be paid from the customer account.', 'pandawoo-pro' ) );
		} catch ( Throwable $error ) {
			// An ambiguous network result must never create a second debit automatically.
			return array( 'pending' => true );
		}
	}

	/** Payment Plugins for PayPal adapter for PandaWoo's own subscription scheduler. */
	public static function charge_paypal( $result, $order, $subscription ) {
		if ( null !== $result || 'ppcp' !== ( $subscription['payment_method'] ?? '' ) ) return $result;
		$gateway = self::paypal_gateway();
		$token = class_exists( 'WC_Payment_Tokens' ) ? WC_Payment_Tokens::get( absint( $subscription['payment_token_id'] ?? 0 ) ) : null;
		if ( ! $gateway || ! $token || (int) $token->get_user_id() !== (int) $subscription['customer_user_id'] || 'ppcp' !== $token->get_gateway_id() || ! function_exists( 'wc_ppcp_get_container' ) ) return new WP_Error( 'pandawoo_paypal_token', __( 'A valid saved PayPal payment method is required.', 'pandawoo-pro' ) );
		$initial = wc_get_order( absint( $subscription['initial_order_id'] ) );
		if ( ! $initial || ! $initial->get_customer_id() || (int) $initial->get_customer_id() !== (int) $order->get_customer_id() || (int) $initial->get_customer_id() !== (int) $subscription['customer_user_id'] || $initial->get_payment_method() !== $order->get_payment_method() ) return new WP_Error( 'pandawoo_paypal_order', __( 'The initial subscription order is unavailable.', 'pandawoo-pro' ) );
		try {
			$order->add_payment_token( $token );
			$order->update_meta_data( \PaymentPlugins\WooCommerce\PPCP\Constants::PAYMENT_METHOD_TOKEN, $token->get_token() );
			$order->update_meta_data( \PaymentPlugins\WooCommerce\PPCP\Constants::PPCP_ENVIRONMENT, $initial->get_meta( \PaymentPlugins\WooCommerce\PPCP\Constants::PPCP_ENVIRONMENT, true ) );
			$order->save();
			$container = wc_ppcp_get_container();
			$factories = $container->get( \PaymentPlugins\WooCommerce\PPCP\Factories\CoreFactories::class );
			$factories->initialize( $order, $gateway );
			$request = $factories->order->from_order( $gateway->get_option( 'intent' ) );
			$request->setPaymentSource( $factories->paymentSource->from_order( 'recurring' ) );
			\PaymentPlugins\WooCommerce\PPCP\Utilities\OrderFilterUtil::filter_order( $request );
			$request = apply_filters( 'wc_ppcp_renewal_order_params', $request, $order, $gateway->payment_handler );
			$client = $gateway->payment_handler->client->orderMode( $initial );
			$remote_id = $order->get_meta( \PaymentPlugins\WooCommerce\PPCP\Constants::ORDER_ID, true );
			// A repeated callback must query the original order or reuse the original request identity.
			$response = $remote_id ? $client->orders->retrieve( $remote_id ) : $client->orders->post(
				'v2/checkout/orders', \PaymentPlugins\PayPalSDK\Order::class, $request,
				array( 'headers' => array( 'PayPal-Request-Id' => substr( hash( 'sha256', $order->get_order_key() . ':renewal' ), 0, 38 ) ) )
			);
			if ( is_wp_error( $response ) ) {
				$details = $response->get_error_data();
				if ( 422 === (int) ( $details['status'] ?? 0 ) && in_array( $response->get_error_code(), array( 'INSTRUMENT_DECLINED', 'TRANSACTION_REFUSED', 'PAYMENT_DENIED' ), true ) ) {
					return new WP_Error( 'pandawoo_paypal_charge', __( 'PayPal declined the renewal. The customer can pay it from their account.', 'pandawoo-pro' ) );
				}
				return array( 'pending' => true );
			}
			if ( ! $response || ! $response->getId() ) return array( 'pending' => true );
			$order->update_meta_data( \PaymentPlugins\WooCommerce\PPCP\Constants::ORDER_ID, $response->getId() );
			$order->save();
			$result = new \PaymentPlugins\WooCommerce\PPCP\PaymentResult( $response, $order, $gateway );
			if ( ! $result->success() ) return array( 'pending' => true );
			if ( $result->is_authorized() ) {
				$order->update_meta_data( \PaymentPlugins\WooCommerce\PPCP\Constants::AUTHORIZATION_ID, $result->get_authorization_id() );
				$order->save();
				return array( 'pending' => true );
			}
			$capture = $result->get_capture();
			if ( 'COMPLETED' !== $capture->getStatus() || ! $capture->getId() || ! $capture->getAmount()
				|| $order->get_currency() !== $capture->getAmount()->getCurrencyCode()
				|| wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) !== wc_format_decimal( $capture->getAmount()->getValue(), wc_get_price_decimals() ) ) return array( 'pending' => true );
			if ( $capture->getSellerReceivableBreakdown() ) \PaymentPlugins\WooCommerce\PPCP\Utilities\PayPalFee::add_fee_to_order( $order, $capture->getSellerReceivableBreakdown(), false );
			return array( 'paid' => true, 'transaction_id' => $capture->getId() );
		} catch ( Throwable $error ) {
			// An ambiguous provider response must not be repeated immediately.
			return array( 'pending' => true );
		}
	}

	public static function checkout_notice() {
		foreach ( self::cart_trials() as $trial ) {
			$config = $trial['config'];
			$product = wc_get_product( absint( $trial['item']['variation_id'] ?: $trial['item']['product_id'] ) );
			if ( ! $product ) continue;
			$days = max( 1, min( 365, absint( $config['trial_days'] ) ) );
			$terms = array( 'config' => $config, 'days' => $days, 'gross_amount' => (float) wc_get_price_including_tax( $product, array( 'qty' => 1 ) ), 'currency' => get_woocommerce_currency(), 'first_payment_at' => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) );
			$agreement = PandaWoo_Pro_Price_Agreements::quote( $trial['item'] );
			if ( $agreement ) $terms['gross_amount'] = $agreement['gross'];
			if ( self::apple_trial() ) {
				$sheet = array( 'product' => $product->get_name(), 'manage' => wc_get_account_endpoint_url( 'pandawoo-subscriptions' ), 'amount' => wc_stripe_add_number_precision( $terms['gross_amount'], $terms['currency'] ), 'firstCharge' => str_replace( ' ', 'T', $terms['first_payment_at'] ) . 'Z', 'trialLabel' => sprintf( __( '%d-day free trial', 'pandawoo-pro' ), $days ) );
				echo '<span hidden data-pandawoo-apple-trial="' . esc_attr( wp_json_encode( $sheet ) ) . '"></span>';
			}
			$rows = self::display_rows( $terms );
			echo '<div class="woocommerce-info pandawoo-trial-checkout"><strong>' . esc_html( sprintf( __( '%d-day free trial', 'pandawoo-pro' ), $days ) ) . '</strong><ul>';
			foreach ( $rows as $row ) echo '<li><strong>' . esc_html( $row['key'] ) . ':</strong> ' . wp_kses_post( $row['value'] ) . '</li>';
			echo '</ul><p>' . esc_html__( 'The payment method is stored securely for the first automatic charge. Cancelling during the trial prevents that charge.', 'pandawoo-pro' ) . '</p></div>';
		}
	}
	public static function admin_script() {
		if ( ! current_user_can( 'edit_products' ) ) return;
		echo '<script>document.addEventListener("change",function(e){if(e.target.matches(".pandawoo-trial-toggle")){var row=e.target.closest(".form-field").nextElementSibling;while(row&&!row.classList.contains("pandawoo-trial-duration"))row=row.nextElementSibling;if(row)row.hidden=e.target.value!=="yes";}});</script>';
	}
}
