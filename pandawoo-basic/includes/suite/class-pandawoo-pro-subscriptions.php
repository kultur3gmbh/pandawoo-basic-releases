<?php

defined( 'ABSPATH' ) || exit;

/**
 * Standalone subscription lifecycle for WooCommerce.
 *
 * WooCommerce remains authoritative for products, orders, totals, taxes, and
 * payments. This class stores the recurring agreement and creates new renewal
 * orders; it never rewrites a historical order.
 */
final class PandaWoo_Pro_Subscriptions {
	const ENDPOINT = 'pandawoo-subscriptions';
	private static $booted = false;

	public static function boot() {
		if ( self::$booted ) return;
		self::$booted = true;
		add_action( 'init', array( __CLASS__, 'endpoint' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'account_menu' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_account' ) );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'order_paid' ), 22 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'order_paid' ), 22 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'order_paid' ), 22 );
		add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'renewal_needs_payment' ), 100, 2 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'lock_manual_renewal' ) );
		add_action( 'contactpanda_woocommerce_process_renewal', array( __CLASS__, 'process_renewal' ) );
		add_filter( 'contactpanda_woocommerce_charge_renewal', array( __CLASS__, 'charge_with_saved_gateway' ), 50, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 31 );
		add_action( 'admin_post_contactpanda_cancel_subscription', array( __CLASS__, 'cancel_request' ) );
		add_action( 'admin_post_pandawoo_save_subscription', array( __CLASS__, 'save_admin_subscription' ) );
		add_action( 'admin_post_pandawoo_bulk_subscriptions', array( __CLASS__, 'bulk_admin_subscriptions' ) );
		add_action( 'admin_post_pandawoo_retry_subscription', array( __CLASS__, 'retry_admin_subscription' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'send_order_subscription_information' ), 40, 3 );
	}

	public static function endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function query_vars( $vars ) {
		$vars[] = self::ENDPOINT;
		return $vars;
	}

	public static function table() {
		$tables = PandaWoo_Pro_Commerce_Schema::tables();
		return $tables['subscriptions'];
	}

	public static function get( $subscription_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . self::table() . '` WHERE id=%d', absint( $subscription_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prefix-safe internal table.
	}

	/** Public read API for Pro and other optional integrations. */
	public static function query( $args = array() ) {
		global $wpdb;
		$args  = wp_parse_args( $args, array( 'customer_user_id' => 0, 'status' => '', 'limit' => 200, 'search' => '' ) );
		$where = array( '1=1' );
		$bind  = array();
		if ( absint( $args['customer_user_id'] ) ) { $where[] = 'customer_user_id=%d'; $bind[] = absint( $args['customer_user_id'] ); }
		if ( sanitize_key( $args['status'] ) ) { $where[] = 'status=%s'; $bind[] = sanitize_key( $args['status'] ); }
		if ( sanitize_text_field( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( sanitize_text_field( $args['search'] ) ) . '%';
			$where[] = '(product_name LIKE %s OR billing_email LIKE %s OR offer_key LIKE %s OR tariff_key LIKE %s OR license_product_key LIKE %s OR uuid LIKE %s OR CAST(id AS CHAR) LIKE %s OR CAST(initial_order_id AS CHAR) LIKE %s)';
			array_push( $bind, $like, $like, $like, $like, $like, $like, $like, $like );
		}
		$sql = 'SELECT * FROM `' . self::table() . '` WHERE ' . implode( ' AND ', $where ) . ' ORDER BY updated_at DESC LIMIT ' . min( 1000, max( 1, absint( $args['limit'] ) ) );
		if ( $bind ) $sql = $wpdb->prepare( $sql, $bind ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Conditions are fixed above.
		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above where required.
	}

	/** Aggregate dashboard values without hydrating up to 1,000 subscriptions. */
	public static function summary() {
		global $wpdb;
		$table = self::table();
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM `{$table}` GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prefix-safe internal table, one aggregate query.
		$counts = array_fill_keys( array( 'active', 'payment_due', 'cancel_scheduled', 'ended' ), 0 );
		foreach ( (array) $rows as $row ) {
			$status = sanitize_key( $row['status'] ?? '' );
			if ( isset( $counts[ $status ] ) ) $counts[ $status ] = absint( $row['total'] ?? 0 );
		}
		$now = current_time( 'mysql', true );
		$until = gmdate( 'Y-m-d H:i:s', strtotime( '+30 days' ) );
		$upcoming = absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE next_payment_at IS NOT NULL AND next_payment_at >= %s AND next_payment_at <= %s", $now, $until ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery -- Prefix-safe internal table and prepared values.
		return array( 'counts' => $counts, 'upcoming' => $upcoming );
	}

	public static function order_paid( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) return;
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() ) return;
		$renewal_id = absint( $order->get_meta( '_contactpanda_subscription_id', true ) );
		if ( $renewal_id ) {
			self::complete_renewal( $renewal_id, $order );
			return;
		}
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			// A paid upgrade must first pass the license service's revision check.
			// Otherwise an outdated quote could replace a still-valid agreement.
			if ( $item->get_meta( '_cpls_upgrade_quote', true ) && ! $item->get_meta( '_cpls_license_id', true ) ) continue;
			$config = $item->get_meta( '_pandawoo_contract_config', true );
			if ( ! is_array( $config ) ) $config = PandaWoo_Pro_Commerce_Products::config( absint( $item->get_product_id() ), absint( $item->get_variation_id() ) );
			if ( 'none' === $config['commerce_type'] || ! in_array( $config['billing_type'], array( 'subscription', 'fixed_term' ), true ) ) continue;
			self::create_from_order_item( $order, $item, $item_id, $config );
		}
	}

	private static function create_from_order_item( $order, $item, $item_id, $config ) {
		global $wpdb;
		$table = self::table();
		$id = absint( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE initial_order_id=%d AND initial_order_item_id=%d", $order->get_id(), $item_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table.
		if ( $id ) return $id;
		$paid = $order->get_date_paid();
		$start_ts = $paid ? $paid->getTimestamp() : time();
		$start = gmdate( 'Y-m-d H:i:s', $start_ts );
		$end = self::advance( $start, $config['billing_interval'], $config['interval_count'] );
		$term_end = 'fixed_term' === $config['billing_type'] && $config['term_months'] ? gmdate( 'Y-m-d H:i:s', strtotime( '+' . absint( $config['term_months'] ) . ' months', $start_ts ) ) : null;
		$tokens = method_exists( $order, 'get_payment_tokens' ) ? array_values( array_filter( array_map( 'absint', (array) $order->get_payment_tokens() ) ) ) : array();
		$token_id = absint( apply_filters( 'contactpanda_woocommerce_payment_token_id', $tokens ? $tokens[0] : 0, $order, $item ) );
		$replaces_id = absint( $item->get_meta( '_pandawoo_replaces_subscription_id', true ) ?: $order->get_meta( '_pandawoo_replaces_subscription_id', true ) );
		$change_type = sanitize_key( $item->get_meta( '_pandawoo_tariff_change_type', true ) ?: $order->get_meta( '_pandawoo_tariff_change_type', true ) );
		if ( ! in_array( $change_type, array( 'upgrade', 'crossgrade', 'downgrade' ), true ) ) $change_type = 'initial';
		if ( ! self::valid_replacement( $replaces_id, absint( $order->get_customer_id() ) ) ) { $replaces_id = 0; $change_type = 'initial'; }
		$trial = $item->get_meta( '_pandawoo_trial_terms', true );
		$trial = is_array( $trial ) ? $trial : array();
		if ( $trial ) {
			$token_id = PandaWoo_Pro_Trials::token_id( $order );
			if ( ! $token_id || (float) $order->get_total() > 0 ) return 0;
		}
		$trial_end = $trial ? gmdate( 'Y-m-d H:i:s', $start_ts + absint( $trial['days'] ) * DAY_IN_SECONDS ) : null;
		$terms = array(
			'retry_delays' => class_exists( 'PandaWoo_Pro_Trials' ) ? PandaWoo_Pro_Trials::retry_delays( $config['retry_days'] ?? '1,3,7' ) : array( DAY_IN_SECONDS, 3 * DAY_IN_SECONDS, 7 * DAY_IN_SECONDS ),
			'billing_interval' => sanitize_key( $config['billing_interval'] ),
			'interval_count' => max( 1, absint( $config['interval_count'] ) ),
		);
		$selected = $item->get_meta( '_pandawoo_selected_bundle_items', true );
		if ( $selected && is_array( $selected ) ) {
			$config['bundle_products'] = $selected;
			$terms['buyer_bundle_price_mode'] = $item->get_meta( '_pandawoo_selected_bundle_price_mode', true );
		}
		if ( $trial ) {
			$terms['trial_days'] = absint( $trial['days'] );
			$terms['trial_ends_at'] = $trial_end;
			$terms['gross_amount'] = (float) ( $trial['gross_amount'] ?? $trial['amount'] );
			$terms['currency'] = sanitize_text_field( $trial['currency'] ?? $order->get_currency() );
		}
		$agreement = PandaWoo_Pro_Price_Agreements::start( $item, $start );
		if ( ! $agreement && $replaces_id ) $agreement = PandaWoo_Pro_Price_Agreements::upgraded( $item, $order, $config, self::get( $replaces_id ), $start );
		if ( $agreement ) $terms['annual_prices'] = array( $agreement );
		$now = current_time( 'mysql', true );
		$subscription_amount = (float) $item->get_total();
		$bundle_key = sanitize_text_field( (string) $item->get_meta( '_pandawoo_bundle_key', true ) );
		if ( $bundle_key ) foreach ( $order->get_items( 'line_item' ) as $bundle_item ) if ( $bundle_key === (string) $bundle_item->get_meta( '_pandawoo_bundle_parent_key', true ) ) $subscription_amount += (float) $bundle_item->get_total();
		if ( $trial ) $subscription_amount = (float) $trial['amount'];
		$wpdb->insert(
			$table,
			array(
				'uuid' => wp_generate_uuid4(), 'customer_user_id' => absint( $order->get_customer_id() ), 'billing_email' => sanitize_email( $order->get_billing_email() ),
				'initial_order_id' => absint( $order->get_id() ), 'initial_order_item_id' => absint( $item_id ), 'product_id' => absint( $item->get_product_id() ), 'variation_id' => absint( $item->get_variation_id() ),
				'product_name' => sanitize_text_field( $item->get_name() ), 'commerce_type' => sanitize_key( $config['commerce_type'] ),
				'package_key' => sanitize_key( $config['offer_key'] ), 'product_key' => sanitize_key( $config['license_product_key'] ), 'bundle_json' => wp_json_encode( 'bundle' === $config['commerce_type'] ? $config['bundle_products'] : $config['bundle_items'] ),
				'offer_key' => sanitize_key( $config['offer_key'] ), 'tariff_key' => sanitize_key( $config['tariff_key'] ), 'license_product_key' => sanitize_key( $config['license_product_key'] ),
				'entitlements_json' => wp_json_encode( array_values( $config['entitlements'] ) ), 'site_limit' => absint( $config['site_limit'] ) ?: null,
				'change_type' => $change_type, 'replaces_subscription_id' => $replaces_id,
				'status' => 'active', 'billing_type' => sanitize_key( $config['billing_type'] ), 'billing_interval' => sanitize_key( $config['billing_interval'] ), 'interval_count' => max( 1, absint( $config['interval_count'] ) ), 'term_ends_at' => $term_end,
					'trial_ends_at' => $trial_end, 'first_payment_at' => $trial ? null : $start, 'terms_json' => wp_json_encode( $terms ), 'current_period_starts_at' => $start, 'current_period_ends_at' => $end, 'next_payment_at' => $trial_end ?: $end, 'amount' => $subscription_amount, 'currency' => sanitize_text_field( $order->get_currency() ), 'price_mode' => sanitize_key( $config['price_mode'] ), 'renewal_amount' => 'custom' === $config['price_mode'] && '' !== $config['renewal_price'] ? (float) $config['renewal_price'] : null,
				'payment_method' => sanitize_key( $order->get_payment_method() ), 'payment_token_id' => $token_id, 'created_at' => $now, 'updated_at' => $now,
			)
		);
		$id = absint( $wpdb->insert_id );
		if ( ! $id ) return 0;
		if ( $replaces_id ) self::replace_subscription( $replaces_id, $id, $change_type, $order );
		self::event( $id, 'subscription:' . $id . ':created', 'created', 'woocommerce_order', (string) $order->get_id(), array( 'order_id' => $order->get_id(), 'order_item_id' => $item_id, 'change_type' => $change_type, 'replaces_subscription_id' => $replaces_id ) );
		self::schedule( $id, $trial_end ?: $end );
		$subscription = self::get( $id );
		do_action( 'contactpanda_woocommerce_subscription_created', $subscription, $order, $item );
		return $id;
	}

	private static function valid_replacement( $subscription_id, $customer_user_id ) {
		if ( ! $subscription_id ) return false;
		$subscription = self::get( $subscription_id );
		return $subscription && in_array( $subscription['status'], array( 'active', 'payment_due', 'cancel_scheduled' ), true ) && absint( $subscription['customer_user_id'] ) === absint( $customer_user_id );
	}

	private static function replace_subscription( $old_id, $new_id, $change_type, $order ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->update( self::table(), array( 'status' => 'replaced', 'next_payment_at' => null, 'ended_at' => $now, 'replaced_by_subscription_id' => absint( $new_id ), 'updated_at' => $now ), array( 'id' => absint( $old_id ) ) );
		self::event( $old_id, 'subscription:' . absint( $old_id ) . ':replaced-by:' . absint( $new_id ), 'tariff_changed', 'woocommerce_order', (string) $order->get_id(), array( 'change_type' => $change_type, 'new_subscription_id' => absint( $new_id ), 'new_order_id' => absint( $order->get_id() ) ) );
		do_action( 'pandawoo_pro_subscription_replaced', self::get( $old_id ), self::get( $new_id ), $change_type, $order );
	}

	public static function process_renewal( $subscription_id ) {
		$key = 'pandawoo_renewal_lock_' . absint( $subscription_id );
		if ( ! add_option( $key, time(), '', false ) ) {
			// A stale worker is not retried automatically: its payment may still be in flight.
			return;
		}
		try { self::process_renewal_locked( $subscription_id ); } finally { delete_option( $key ); }
	}

	private static function process_renewal_locked( $subscription_id ) {
		$subscription = self::get( $subscription_id );
		if ( ! $subscription || ! in_array( $subscription['status'], array( 'active', 'payment_due', 'cancel_scheduled' ), true ) ) return;
		if ( ! empty( $subscription['cancel_at_period_end'] ) || ( $subscription['term_ends_at'] && strtotime( $subscription['current_period_ends_at'] ) >= strtotime( $subscription['term_ends_at'] ) ) ) {
			self::end_subscription( $subscription_id, 'period_ended' );
			return;
		}
		if ( $subscription['next_payment_at'] && strtotime( $subscription['next_payment_at'] . ' UTC' ) > time() ) return;
		if ( ! PandaWoo_Pro_Price_Agreements::agreement( $subscription ) ) $subscription = self::apply_pending_price( $subscription );
		if ( absint( $subscription['latest_renewal_order_id'] ) ) {
			$existing = wc_get_order( absint( $subscription['latest_renewal_order_id'] ) );
			if ( $existing && ! $existing->has_status( array( 'cancelled', 'failed', 'refunded' ) ) ) return;
		}
		$order = self::create_renewal_order( $subscription );
		if ( is_wp_error( $order ) ) {
			self::update_status( $subscription_id, 'payment_due' );
			self::event( $subscription_id, 'subscription:' . $subscription_id . ':renewal-error:' . time(), 'renewal_error', 'scheduler', '', array( 'message' => $order->get_error_message() ) );
			self::schedule_retry( $subscription_id );
			return;
		}
		self::set_latest_order( $subscription_id, $order->get_id() );
		do_action( 'contactpanda_woocommerce_renewal_order_created', $order, $subscription );
		$result = apply_filters( 'contactpanda_woocommerce_charge_renewal', null, $order, $subscription );
		if ( is_array( $result ) && ! empty( $result['paid'] ) ) {
			$order->payment_complete( sanitize_text_field( $result['transaction_id'] ?? '' ) );
		} elseif ( is_wp_error( $result ) ) {
			$order->update_status( 'failed', $result->get_error_message() );
			self::update_status( $subscription_id, 'payment_due' );
			self::schedule_retry( $subscription_id );
		} elseif ( is_array( $result ) && ! empty( $result['pending'] ) ) {
			$order->update_status( 'on-hold', __( 'Payment confirmation is pending at the payment provider.', 'pandawoo-pro' ) );
			self::update_status( $subscription_id, 'payment_due' );
		} else {
			$order->update_status( 'pending', __( 'Online payment is required for this subscription renewal.', 'pandawoo-pro' ) );
			self::update_status( $subscription_id, 'payment_due' );
			self::send_invoice( $order );
		}
	}

	private static function schedule_retry( $subscription_id ) {
		global $wpdb;
		$tables = PandaWoo_Pro_Commerce_Schema::tables();
		$attempts = absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$tables['events']}` WHERE subscription_id=%d AND event_type='renewal_retry_scheduled' AND created_at >= %s", absint( $subscription_id ), ( self::get( $subscription_id )['current_period_starts_at'] ?? '1970-01-01 00:00:00' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal prefix-safe table.
		$subscription = self::get( $subscription_id );
		$terms = json_decode( (string) ( $subscription['terms_json'] ?? '' ), true );
		$delays = is_array( $terms ) && isset( $terms['retry_delays'] ) ? $terms['retry_delays'] : (array) apply_filters( 'pandawoo_pro_renewal_retry_delays', array( DAY_IN_SECONDS, 3 * DAY_IN_SECONDS, 7 * DAY_IN_SECONDS ) );
		if ( ! isset( $delays[ $attempts ] ) ) return;
		$timestamp = time() + max( HOUR_IN_SECONDS, absint( $delays[ $attempts ] ) ); $args = array( absint( $subscription_id ) );
		if ( function_exists( 'as_schedule_single_action' ) ) as_schedule_single_action( $timestamp, 'contactpanda_woocommerce_process_renewal', $args, 'contactpanda-woocommerce' ); else wp_schedule_single_event( $timestamp, 'contactpanda_woocommerce_process_renewal', $args );
		self::event( $subscription_id, 'subscription:' . $subscription_id . ':retry:' . ( $attempts + 1 ) . ':' . $timestamp, 'renewal_retry_scheduled', 'scheduler', '', array( 'attempt' => $attempts + 1, 'scheduled_at' => gmdate( 'Y-m-d H:i:s', $timestamp ) ) );
	}

	private static function create_renewal_order( $subscription ) {
		$agreement = PandaWoo_Pro_Price_Agreements::agreement( $subscription );
		$decision = PandaWoo_Pro_Price_Agreements::decision( $subscription );
		if ( is_wp_error( $decision ) ) return $decision;
		$terms = json_decode( (string) ( $subscription['terms_json'] ?? '' ), true );
		$selected = array();
		if ( ! $agreement && isset( $terms['buyer_bundle_price_mode'] ) ) {
			$selected = json_decode( (string) $subscription['bundle_json'], true );
			if ( ! is_array( $selected ) || ! $selected ) return new WP_Error( 'bundle_selection_missing', __( 'Vertragliche Paketauswahl prüfen.', 'pandawoo-pro' ) );
			foreach ( $selected as $component ) {
				if ( ! wc_get_product( $component['product_id'] ) ) return new WP_Error( 'bundle_component_missing', __( 'Vertraglichen Paketbestandteil prüfen.', 'pandawoo-pro' ) );
			}
		}
		if ( $agreement ) {
			$initial = wc_get_order( $subscription['initial_order_id'] );
			if ( ! $initial || $initial->get_currency() !== $agreement['currency'] || $subscription['currency'] !== $agreement['currency'] ) {
				return new WP_Error( 'price_agreement_currency', __( 'Vertragswährung prüfen.', 'pandawoo-pro' ) );
			}
			foreach ( $agreement['bundle_products'] as $component ) {
				if ( ! wc_get_product( $component['product_id'] ) ) return new WP_Error( 'price_agreement_component', __( 'Vertraglichen Paketbestandteil prüfen.', 'pandawoo-pro' ) );
			}
		}
		$customer_id = absint( $subscription['customer_user_id'] );
		$order = wc_create_order( array( 'customer_id' => $customer_id, 'created_via' => 'contactpanda_woocommerce_subscription' ) );
		if ( is_wp_error( $order ) ) return $order;
		$initial = wc_get_order( absint( $subscription['initial_order_id'] ) );
		if ( $initial ) {
			$order->set_address( $initial->get_address( 'billing' ), 'billing' );
			$order->set_address( $initial->get_address( 'shipping' ), 'shipping' );
			$order->set_currency( $subscription['currency'] );
			$order->set_payment_method( $subscription['payment_method'] );
		}
		if ( absint( $subscription['payment_token_id'] ) && method_exists( $order, 'add_payment_token' ) ) {
			$order->add_payment_token( absint( $subscription['payment_token_id'] ) );
		}
		$product = wc_get_product( absint( $subscription['variation_id'] ?: $subscription['product_id'] ) );
		if ( ! $product ) return new WP_Error( 'contactpanda_subscription_product_missing', __( 'The subscription product is no longer available.', 'pandawoo-pro' ) );
		$item_id = $order->add_product( $product, 1 );
		if ( ! $item_id ) return new WP_Error( 'contactpanda_subscription_item_failed', __( 'The renewal item could not be created.', 'pandawoo-pro' ) );
		$item = $order->get_item( $item_id );
		$config = PandaWoo_Pro_Commerce_Products::config( absint( $subscription['product_id'] ), absint( $subscription['variation_id'] ) );
		if ( $selected ) {
			$config['commerce_type'] = 'bundle';
			$config['bundle_products'] = $selected;
			$config['bundle_price_mode'] = $terms['buyer_bundle_price_mode'];
		}
		if ( $agreement ) {
			$config['commerce_type'] = $subscription['commerce_type'];
			$config['bundle_products'] = $agreement['bundle_products'];
			$config['bundle_price_mode'] = $agreement['bundle_price_mode'];
			$order->update_meta_data( 'is_vat_exempt', $initial->get_meta( 'is_vat_exempt' ) );
		}
		if ( 'bundle' === $config['commerce_type'] ) {
			$bundle_key = 'renewal:' . absint( $order->get_id() ) . ':' . absint( $item_id );
			$item->add_meta_data( '_pandawoo_bundle_key', $bundle_key, true );
			if ( 'components' === $config['bundle_price_mode'] && 'current' === $subscription['price_mode'] ) { $item->set_subtotal( 0 ); $item->set_total( 0 ); }
			foreach ( $config['bundle_products'] as $bundle_product ) {
				$component = wc_get_product( absint( $bundle_product['product_id'] ?? 0 ) ); if ( ! $component ) continue;
				$component_item_id = $order->add_product( $component, max( 1, absint( $bundle_product['quantity'] ?? 1 ) ) );
				if ( ! $component_item_id || is_wp_error( $component_item_id ) ) {
					if ( ! $agreement ) continue;
					$order->update_status( 'cancelled' );
					return new WP_Error( 'price_agreement_component', __( 'Vertraglichen Paketbestandteil prüfen.', 'pandawoo-pro' ) );
				}
				$component_item = $order->get_item( $component_item_id );
				$component_item->add_meta_data( '_pandawoo_bundle_parent_key', $bundle_key, true );
				$component_item->add_meta_data( '_pandawoo_bundle_parent_product', absint( $subscription['product_id'] ), true );
				$license_id = self::initial_bundle_license_id( $initial, $component, $subscription['initial_order_item_id'] ); if ( $license_id ) $component_item->add_meta_data( '_cpls_renew_license_id', $license_id, true );
				if ( 'fixed' === $config['bundle_price_mode'] || 'locked' === $subscription['price_mode'] ) { $component_item->set_subtotal( 0 ); $component_item->set_total( 0 ); }
				$component_item->save();
			}
			$item->save();
		}
		if ( ! $decision && in_array( $subscription['price_mode'], array( 'locked', 'custom' ), true ) ) {
			$renewal_amount = 'custom' === $subscription['price_mode'] && null !== $subscription['renewal_amount'] ? (float) $subscription['renewal_amount'] : (float) $subscription['amount'];
			$item->set_subtotal( $renewal_amount );
			$item->set_total( $renewal_amount );
			$item->save();
		}
		$order->update_meta_data( '_contactpanda_subscription_renewal', 'yes' );
		$order->update_meta_data( '_contactpanda_subscription_id', absint( $subscription['id'] ) );
		$order->update_meta_data( '_contactpanda_initial_order_id', absint( $subscription['initial_order_id'] ) );
		$order->update_meta_data( '_contactpanda_initial_order_item_id', absint( $subscription['initial_order_item_id'] ) );
		if ( $decision ) {
			if ( ! PandaWoo_Pro_Price_Agreements::price_order( $order, $agreement, $decision ) ) {
				$order->update_status( 'cancelled', __( 'Vereinbarten Bruttobetrag und Steuer prüfen.', 'pandawoo-pro' ) );
				return new WP_Error( 'price_agreement_total', __( 'Vereinbarten Bruttobetrag und Steuer prüfen.', 'pandawoo-pro' ) );
			}
		} else {
			$order->calculate_totals();
		}
		$order->save();
		self::event( $subscription['id'], 'subscription:' . $subscription['id'] . ':renewal-order:' . $order->get_id(), 'renewal_order_created', 'woocommerce_order', (string) $order->get_id(), array( 'order_id' => $order->get_id() ) );
		return $order;
	}

	private static function initial_bundle_license_id( $initial_order, $component, $parent_item_id ) {
		if ( ! $initial_order || ! $component ) return 0;
		$parent = $initial_order->get_item( $parent_item_id );
		$key = $parent ? $parent->get_meta( '_pandawoo_bundle_key' ) : '';
		if ( ! $key ) return 0;
		foreach ( $initial_order->get_items( 'line_item' ) as $item ) {
			if ( $item->get_meta( '_pandawoo_bundle_parent_key', true ) !== $key ) continue;
			$matches = $component->is_type( 'variation' ) ? absint( $item->get_variation_id() ) === absint( $component->get_id() ) : absint( $item->get_product_id() ) === absint( $component->get_id() );
			if ( $matches && absint( $item->get_meta( '_cpls_license_id', true ) ) ) return absint( $item->get_meta( '_cpls_license_id', true ) );
		}
		return 0;
	}

	/**
	 * Use a gateway's documented recurring-payment adapter when one is present.
	 *
	 * The integration is deliberately capability based. Gateways without a
	 * saved-token renewal method fall back to a payable WooCommerce order, while
	 * Stripe/PayPal adapters that expose scheduled_subscription_payment() can
	 * charge the token stored with the original order.
	 */
	public static function charge_with_saved_gateway( $result, $order, $subscription ) {
		if ( null !== $result || ! $order || empty( $subscription['payment_method'] ) || empty( $subscription['payment_token_id'] ) ) return $result;
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) return null;
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ $subscription['payment_method'] ] ?? null;
		if ( ! $gateway || ! is_callable( array( $gateway, 'scheduled_subscription_payment' ) ) ) return null;

		try {
			$gateway_result = $gateway->scheduled_subscription_payment( (float) $order->get_total(), $order );
			if ( is_wp_error( $gateway_result ) ) return $gateway_result;
			$order = wc_get_order( $order->get_id() );
			if ( $order && $order->is_paid() ) {
				return array(
					'paid'           => true,
					'transaction_id' => (string) $order->get_transaction_id(),
				);
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'contactpanda_gateway_renewal_failed', __( 'The saved payment method could not be charged. The customer can complete the renewal online.', 'pandawoo-pro' ) );
		}
		return null;
	}

	public static function renewal_needs_payment( $needs_payment, $order ) {
		if ( ! $needs_payment || 'yes' !== $order->get_meta( '_contactpanda_subscription_renewal', true ) ) return $needs_payment;
		$subscription = self::get( absint( $order->get_meta( '_contactpanda_subscription_id', true ) ) );
		return self::current_renewal_order( $subscription, $order );
	}

	private static function current_renewal_order( $subscription, $order ) {
		return $subscription
			&& in_array( $subscription['status'], array( 'active', 'payment_due', 'cancel_scheduled' ), true )
			&& (int) $subscription['latest_renewal_order_id'] === (int) $order->get_id()
			&& (int) $subscription['customer_user_id'] === (int) $order->get_customer_id()
			&& (int) $subscription['initial_order_id'] === (int) $order->get_meta( '_contactpanda_initial_order_id', true )
			&& (int) $subscription['initial_order_item_id'] === (int) $order->get_meta( '_contactpanda_initial_order_item_id', true );
	}

	public static function lock_manual_renewal( $order ) {
		if ( 'yes' !== $order->get_meta( '_contactpanda_subscription_renewal', true ) ) return;
		$id = absint( $order->get_meta( '_contactpanda_subscription_id', true ) );
		$key = 'pandawoo_renewal_lock_' . $id;
		if ( ! $id || ! add_option( $key, time(), '', false ) ) {
			wp_die( esc_html__( 'This order cannot be paid for. Please contact us if you need assistance.', 'woocommerce' ), '', array( 'response' => 409 ) );
		}
		add_action( 'shutdown', static function () use ( $key ) { delete_option( $key ); } );
		if ( ! self::current_renewal_order( self::get( $id ), $order ) ) {
			wp_die( esc_html__( 'This order cannot be paid for. Please contact us if you need assistance.', 'woocommerce' ), '', array( 'response' => 409 ) );
		}
	}

	public static function renewal_payment_recorded( $order ) {
		$id = absint( $order->get_meta( '_contactpanda_subscription_id', true ) );
		return $id && self::event_exists( 'subscription:' . $id . ':renewal-paid:' . absint( $order->get_id() ) );
	}

	private static function complete_renewal( $subscription_id, $order ) {
		global $wpdb;
		$subscription = self::get( $subscription_id );
		if ( ! self::current_renewal_order( $subscription, $order ) ) return;
		$event_key = 'subscription:' . $subscription_id . ':renewal-paid:' . absint( $order->get_id() );
		if ( self::event_exists( $event_key ) ) return;
		$start = $subscription['current_period_ends_at'] && strtotime( $subscription['current_period_ends_at'] ) > time() ? $subscription['current_period_ends_at'] : current_time( 'mysql', true );
		$first_trial_payment = ! empty( $subscription['trial_ends_at'] ) && empty( $subscription['first_payment_at'] );
		$paid_at = $order->get_date_paid();
		$payment_date = $paid_at ? gmdate( 'Y-m-d H:i:s', $paid_at->getTimestamp() ) : current_time( 'mysql', true );
		if ( $first_trial_payment ) {
			$start = $payment_date;
		}
		$end = self::advance( $start, $subscription['billing_interval'], $subscription['interval_count'] );
		$cancel = $subscription['term_ends_at'] && strtotime( $end ) >= strtotime( $subscription['term_ends_at'] );
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) return;
		$committed = false;
		try {
			$updated = $wpdb->update( self::table(), array( 'first_payment_at' => $subscription['first_payment_at'] ?: $payment_date, 'status' => 'active', 'current_period_starts_at' => $start, 'current_period_ends_at' => $end, 'next_payment_at' => $cancel ? null : $end, 'cancel_at_period_end' => $cancel ? 1 : absint( $subscription['cancel_at_period_end'] ), 'latest_renewal_order_id' => 0, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => absint( $subscription_id ), 'latest_renewal_order_id' => $order->get_id(), 'status' => $subscription['status'] ) );
			if ( 1 !== $updated ) return;
			self::event( $subscription_id, $event_key, 'renewal_paid', 'woocommerce_order', (string) $order->get_id(), array( 'order_id' => $order->get_id() ) );
			if ( ! self::event_exists( $event_key ) || false === $wpdb->query( 'COMMIT' ) ) return;
			$committed = true;
		} finally {
			if ( ! $committed ) $wpdb->query( 'ROLLBACK' );
		}
		self::schedule( $subscription_id, $cancel ? null : $end, true );
		do_action( 'contactpanda_woocommerce_subscription_updated', self::get( $subscription_id ), 'renewal_paid', $order );
	}

	private static function schedule( $subscription_id, $date, $replace = false ) {
		$hook = 'contactpanda_woocommerce_process_renewal';
		$args = array( absint( $subscription_id ) );
		$group = 'contactpanda-woocommerce';
		if ( $replace ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) as_unschedule_all_actions( $hook, $args, $group );
			wp_clear_scheduled_hook( $hook, $args );
		}
		if ( ! $date ) return;
		$timestamp = max( time() + 60, strtotime( $date . ' UTC' ) );
		if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( $replace || ! as_next_scheduled_action( $hook, $args, $group ) ) as_schedule_single_action( $timestamp, $hook, $args, $group );
		} elseif ( ! wp_next_scheduled( $hook, $args ) ) {
			wp_schedule_single_event( $timestamp, $hook, $args );
		}
	}

	private static function send_invoice( $order ) {
		$mailer = WC()->mailer();
		$emails = $mailer ? $mailer->get_emails() : array();
		if ( isset( $emails['WC_Email_Customer_Invoice'] ) ) $emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
	}

	private static function advance( $start, $interval, $count ) {
		$unit = in_array( $interval, array( 'day', 'week', 'month', 'year' ), true ) ? $interval : 'month';
		return gmdate( 'Y-m-d H:i:s', strtotime( '+' . max( 1, absint( $count ) ) . ' ' . $unit, strtotime( $start . ' UTC' ) ) );
	}

	private static function set_latest_order( $id, $order_id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'latest_renewal_order_id' => absint( $order_id ), 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => absint( $id ) ) );
	}

	private static function update_status( $id, $status ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => sanitize_key( $status ), 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => absint( $id ) ) );
		do_action( 'contactpanda_woocommerce_subscription_updated', self::get( $id ), 'status_changed', null );
	}

	public static function cancel_unpaid_trial( $id ) {
		$row = self::get( $id );
		if ( $row && ! empty( $row['trial_ends_at'] ) && empty( $row['first_payment_at'] ) && 'ended' !== $row['status'] ) self::end_subscription( $id, 'trial_cancelled' );
	}

	private static function end_subscription( $id, $reason ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->update( self::table(), array( 'status' => 'ended', 'next_payment_at' => null, 'ended_at' => $now, 'updated_at' => $now ), array( 'id' => absint( $id ) ) );
		self::event( $id, 'subscription:' . $id . ':ended:' . $reason, 'ended', 'scheduler', '', array( 'reason' => $reason ) );
		do_action( 'contactpanda_woocommerce_subscription_updated', self::get( $id ), 'ended', null );
	}

	private static function event_exists( $event_key ) {
		global $wpdb;
		$tables = PandaWoo_Pro_Commerce_Schema::tables();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$tables['events']}` WHERE event_key=%s", $event_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table.
	}

	private static function event( $subscription_id, $event_key, $event_type, $source, $source_id, $payload ) {
		global $wpdb;
		if ( self::event_exists( $event_key ) ) return;
		$tables = PandaWoo_Pro_Commerce_Schema::tables();
		$wpdb->insert( $tables['events'], array( 'subscription_id' => absint( $subscription_id ), 'event_key' => sanitize_text_field( $event_key ), 'event_type' => sanitize_key( $event_type ), 'source' => sanitize_key( $source ), 'source_id' => sanitize_text_field( $source_id ), 'payload_json' => wp_json_encode( self::safe_payload( $payload ) ), 'created_at' => current_time( 'mysql', true ) ) );
	}

	private static function events( $subscription_id, $limit = 50 ) {
		global $wpdb; $tables = PandaWoo_Pro_Commerce_Schema::tables();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$tables['events']}` WHERE subscription_id=%d ORDER BY created_at DESC,id DESC LIMIT %d", absint( $subscription_id ), min( 100, max( 1, absint( $limit ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal prefix-safe table.
	}

	private static function safe_payload( $payload ) {
		$clean = array();
		foreach ( (array) $payload as $key => $value ) {
			if ( preg_match( '/(?:password|secret|token|authorization|card|iban|account)/i', (string) $key ) ) continue;
			$clean[ sanitize_key( $key ) ] = is_array( $value ) ? self::safe_payload( $value ) : ( is_scalar( $value ) || null === $value ? $value : (string) $value );
		}
		return $clean;
	}

	public static function account_menu( $items ) {
		if ( ! is_user_logged_in() || ! self::query( array( 'customer_user_id' => get_current_user_id(), 'limit' => 1 ) ) ) return $items;
		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );
		$items[ self::ENDPOINT ] = __( 'Subscriptions', 'pandawoo-pro' );
		if ( null !== $logout ) $items['customer-logout'] = $logout;
		return $items;
	}

	public static function render_account() {
		if ( ! is_user_logged_in() ) return;
		$detail_id = absint( $_GET['subscription'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only customer detail.
		if ( $detail_id ) { $detail = self::get( $detail_id ); if ( $detail && absint( $detail['customer_user_id'] ) === get_current_user_id() ) { self::render_account_detail( $detail ); return; } }
		$rows = self::query( array( 'customer_user_id' => get_current_user_id(), 'limit' => 200 ) );
		echo '<section class="pandawoo-pro-subscriptions"><h2>' . esc_html__( 'My subscriptions', 'pandawoo-pro' ) . '</h2>';
		if ( ! $rows ) { echo '<p>' . esc_html__( 'No subscriptions are assigned to this account.', 'pandawoo-pro' ) . '</p></section>'; return; }
		echo '<table class="shop_table shop_table_responsive"><thead><tr><th>' . esc_html__( 'Product', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Status', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Current period', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Next payment', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Amount', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Action', 'pandawoo-pro' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$cancel = '';
			if ( 'active' === $row['status'] && empty( $row['cancel_at_period_end'] ) ) {
				$url = wp_nonce_url( admin_url( 'admin-post.php?action=contactpanda_cancel_subscription&subscription_id=' . absint( $row['id'] ) ), 'contactpanda_cancel_subscription_' . absint( $row['id'] ) );
				$cancel = '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( self::is_unpaid_trial( $row ) ? __( 'End free trial', 'pandawoo-pro' ) : __( 'Cancel at period end', 'pandawoo-pro' ) ) . '</a>';
			} elseif ( ! empty( $row['cancel_at_period_end'] ) ) $cancel = esc_html__( 'Cancellation scheduled', 'pandawoo-pro' );
			$detail_url = add_query_arg( 'subscription', absint( $row['id'] ), wc_get_account_endpoint_url( self::ENDPOINT ) );
			$cancel = '<a class="button" href="' . esc_url( $detail_url ) . '">' . esc_html__( 'Details', 'pandawoo-pro' ) . '</a> ' . $cancel;
			echo '<tr><td data-title="' . esc_attr__( 'Product', 'pandawoo-pro' ) . '">' . esc_html( $row['product_name'] ) . '</td><td data-title="' . esc_attr__( 'Status', 'pandawoo-pro' ) . '">' . esc_html( self::row_status_label( $row ) ) . '</td><td data-title="' . esc_attr__( 'Current period', 'pandawoo-pro' ) . '">' . esc_html( self::date_label( $row['current_period_starts_at'] ) . ' – ' . self::date_label( $row['current_period_ends_at'] ) ) . '</td><td data-title="' . esc_attr__( 'Next payment', 'pandawoo-pro' ) . '">' . esc_html( self::date_label( $row['next_payment_at'] ) ) . '</td><td data-title="' . esc_attr__( 'Amount', 'pandawoo-pro' ) . '">' . wp_kses_post( self::display_amount( $row ) ) . '</td><td data-title="' . esc_attr__( 'Action', 'pandawoo-pro' ) . '">' . $cancel . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Action is escaped above.
		}
		echo '</tbody></table></section>';
	}

	private static function render_account_detail( $row ) {
		echo '<section class="pandawoo-pro-subscriptions"><p><a href="' . esc_url( wc_get_account_endpoint_url( self::ENDPOINT ) ) . '">&larr; ' . esc_html__( 'Back to subscriptions', 'pandawoo-pro' ) . '</a></p><h2>' . esc_html( $row['product_name'] ) . '</h2>';
		echo '<dl class="pandawoo-subscription-facts"><dt>' . esc_html__( 'Status', 'pandawoo-pro' ) . '</dt><dd>' . esc_html( self::row_status_label( $row ) ) . '</dd>';
		if ( self::is_unpaid_trial( $row ) ) echo '<dt>' . esc_html__( 'Due today', 'pandawoo-pro' ) . '</dt><dd>' . wp_kses_post( wc_price( 0, array( 'currency' => $row['currency'] ) ) ) . '</dd><dt>' . esc_html__( 'First charge', 'pandawoo-pro' ) . '</dt><dd>' . esc_html( self::date_label( $row['trial_ends_at'] ) ) . ' — ' . wp_kses_post( self::display_amount( $row ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Current period', 'pandawoo-pro' ) . '</dt><dd>' . esc_html( self::date_label( $row['current_period_starts_at'] ) . ' – ' . self::date_label( $row['current_period_ends_at'] ) ) . '</dd><dt>' . esc_html__( 'Next renewal', 'pandawoo-pro' ) . '</dt><dd>' . esc_html( self::date_label( $row['next_payment_at'] ) ) . '</dd><dt>' . esc_html__( 'Renewal price', 'pandawoo-pro' ) . '</dt><dd>' . wp_kses_post( self::display_amount( $row ) ) . ( self::is_unpaid_trial( $row ) ? ' ' . esc_html__( 'incl. VAT', 'pandawoo-pro' ) : '' ) . '</dd></dl>';
		PandaWoo_Pro_Price_Agreements::details( $row );
		echo '<h3>' . esc_html__( 'Subscription history', 'pandawoo-pro' ) . '</h3><ol class="pandawoo-subscription-history">'; foreach ( self::events( $row['id'], 30 ) as $event ) echo '<li><strong>' . esc_html( self::event_label( $event['event_type'] ) ) . '</strong><small>' . esc_html( self::date_label( $event['created_at'], true ) ) . '</small></li>'; echo '</ol></section>';
	}

	private static function event_label( $type ) {
		$labels = array( 'created' => __( 'Subscription created', 'pandawoo-pro' ), 'renewal_order_created' => __( 'Renewal order created', 'pandawoo-pro' ), 'renewal_paid' => __( 'Renewal paid', 'pandawoo-pro' ), 'renewal_error' => __( 'Renewal failed', 'pandawoo-pro' ), 'renewal_retry_scheduled' => __( 'Renewal retry scheduled', 'pandawoo-pro' ), 'renewal_retry_started' => __( 'Renewal retry started', 'pandawoo-pro' ), 'cancellation_scheduled' => __( 'Cancellation scheduled', 'pandawoo-pro' ), 'ended' => __( 'Subscription ended', 'pandawoo-pro' ), 'tariff_changed' => __( 'Tariff changed', 'pandawoo-pro' ), 'renewal_price_scheduled' => __( 'Price change announced', 'pandawoo-pro' ), 'renewal_price_applied' => __( 'New renewal price applied', 'pandawoo-pro' ) );
		return $labels[ sanitize_key( $type ) ] ?? ucwords( str_replace( '_', ' ', sanitize_key( $type ) ) );
	}

	public static function cancel_request() {
		if ( ! is_user_logged_in() ) auth_redirect();
		$id = absint( $_GET['subscription_id'] ?? 0 );
		check_admin_referer( 'contactpanda_cancel_subscription_' . $id );
		$row = self::get( $id );
		if ( ! $row || absint( $row['customer_user_id'] ) !== get_current_user_id() ) wp_die( esc_html__( 'This subscription is not available for your account.', 'pandawoo-pro' ), '', array( 'response' => 403 ) );
		if ( ! empty( $row['trial_ends_at'] ) && empty( $row['first_payment_at'] ) ) {
			self::end_subscription( $id, 'trial_cancelled' );
			wp_safe_redirect( wc_get_account_endpoint_url( self::ENDPOINT ) );
			exit;
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'cancel_at_period_end' => 1, 'status' => 'cancel_scheduled', 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
		self::event( $id, 'subscription:' . $id . ':cancel-scheduled', 'cancellation_scheduled', 'customer_account', (string) get_current_user_id(), array() );
		do_action( 'contactpanda_woocommerce_subscription_updated', self::get( $id ), 'cancellation_scheduled', null );
		wp_safe_redirect( wc_get_account_endpoint_url( self::ENDPOINT ) );
		exit;
	}

	public static function admin_menu() {
		// While an established subscription or membership system still owns live
		// contracts, its menu remains the only operational menu. PandaWoo becomes
		// visible after the controlled migration has explicitly been completed.
		if ( self::legacy_system_owns_subscriptions() ) return;
		add_submenu_page( \PandaWoo\Basic\Editions::active( 'flow' ) ? \PandaWoo\Basic\Quick_Web_App::MENU : pandawoo_pro_admin_parent(), __( 'Subscriptions', 'pandawoo-pro' ), __( 'Subscriptions', 'pandawoo-pro' ), 'manage_woocommerce', 'contactpanda-woocommerce-subscriptions', array( __CLASS__, 'render_admin' ) );
	}

	public static function legacy_system_owns_subscriptions() {
		if ( 'yes' === get_option( 'pandawoo_pro_subscription_migration_complete', 'no' ) ) return false;
		return class_exists( 'WC_Subscriptions' ) || class_exists( 'WC_Memberships' ) || defined( 'WCS_VERSION' ) || post_type_exists( 'shop_subscription' ) || post_type_exists( 'wc_user_membership' );
	}

	public static function render_admin() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( esc_html__( 'You do not have permission to view this page.', 'pandawoo-pro' ) );
		$id = absint( $_GET['subscription_id'] ?? 0 );
		if ( $id ) { self::render_admin_detail( $id ); return; }
		PandaWoo_Pro_Price_Agreements::campaign_form();
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		$rows = self::query( array( 'search' => $search, 'limit' => 1000 ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Subscriptions', 'pandawoo-pro' ) . '</h1><p>' . esc_html__( 'WooCommerce orders and the selected payment gateway remain authoritative. Cancellation always takes effect at the end of the paid period.', 'pandawoo-pro' ) . '</p><form method="get"><input type="hidden" name="page" value="contactpanda-woocommerce-subscriptions"><p class="search-box"><label class="screen-reader-text" for="contactpanda-subscription-search">' . esc_html__( 'Search subscriptions', 'pandawoo-pro' ) . '</label><input id="contactpanda-subscription-search" type="search" name="s" value="' . esc_attr( $search ) . '"><button class="button">' . esc_html__( 'Search', 'pandawoo-pro' ) . '</button></p></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="pandawoo_bulk_subscriptions">'; wp_nonce_field( 'pandawoo_bulk_subscriptions' );
		echo '<div class="tablenav top"><select name="bulk_action"><option value="">' . esc_html__( 'Bulk actions', 'pandawoo-pro' ) . '</option><option value="notify">' . esc_html__( 'Send renewal information', 'pandawoo-pro' ) . '</option><option value="cancel">' . esc_html__( 'Cancel at period end', 'pandawoo-pro' ) . '</option><option value="activate">' . esc_html__( 'Reactivate', 'pandawoo-pro' ) . '</option></select> <button class="button">' . esc_html__( 'Apply', 'pandawoo-pro' ) . '</button></div>';
		echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="document.querySelectorAll(\'[name=&quot;subscription_ids[]&quot;]\').forEach((box)=>box.checked=this.checked)"></td><th>' . esc_html__( 'Customer', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Product', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Start', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Term', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Next renewal', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Status', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Actions', 'pandawoo-pro' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) echo '<tr><td colspan="6">' . esc_html__( 'No subscriptions have been created.', 'pandawoo-pro' ) . '</td></tr>';
		foreach ( $rows as $row ) { $url = add_query_arg( array( 'page'=>'contactpanda-woocommerce-subscriptions', 'subscription_id'=>absint($row['id']) ), admin_url( 'admin.php' ) ); echo '<tr><th class="check-column"><input type="checkbox" name="subscription_ids[]" value="' . esc_attr( $row['id'] ) . '"></th><td>' . esc_html( $row['billing_email'] ) . '</td><td><strong>' . esc_html( $row['product_name'] ) . '</strong></td><td>' . esc_html( self::date_label( $row['current_period_starts_at'] ) ) . '</td><td>' . esc_html( self::term_label( $row ) ) . '</td><td>' . esc_html( self::date_label( $row['next_payment_at'] ) ) . '</td><td>' . esc_html( self::status_label( $row['status'] ) ) . '</td><td><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'View / Edit', 'pandawoo-pro' ) . '</a></td></tr>'; }
		echo '</tbody></table></form></div>';
	}

	private static function render_admin_detail( $id ) {
		$row = self::get( $id ); if ( ! $row ) wp_die( esc_html__( 'Subscription not found.', 'pandawoo-pro' ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Edit subscription', 'pandawoo-pro' ) . '</h1><p><a href="' . esc_url( admin_url( 'admin.php?page=contactpanda-woocommerce-subscriptions' ) ) . '">&larr; ' . esc_html__( 'Back to subscriptions', 'pandawoo-pro' ) . '</a></p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="pandawoo_save_subscription"><input type="hidden" name="subscription_id" value="' . esc_attr( $id ) . '">'; wp_nonce_field( 'pandawoo_save_subscription_' . $id );
		echo '<table class="form-table"><tr><th>' . esc_html__( 'Customer', 'pandawoo-pro' ) . '</th><td>' . esc_html( $row['billing_email'] ) . '</td></tr><tr><th>' . esc_html__( 'Product', 'pandawoo-pro' ) . '</th><td>' . esc_html( $row['product_name'] ) . '</td></tr><tr><th><label for="pandawoo-renewal-price">' . esc_html__( 'Renewal price', 'pandawoo-pro' ) . '</label></th><td><input id="pandawoo-renewal-price" type="number" min="0" step="0.01" name="renewal_amount" value="' . esc_attr( null === $row['renewal_amount'] ? $row['amount'] : $row['renewal_amount'] ) . '"> ' . esc_html( $row['currency'] ) . '</td></tr><tr><th><label for="pandawoo-effective-date">' . esc_html__( 'Effective from', 'pandawoo-pro' ) . '</label></th><td><input id="pandawoo-effective-date" type="date" name="effective_date" value="' . esc_attr( $row['pending_price_effective_at'] ? substr( $row['pending_price_effective_at'], 0, 10 ) : '' ) . '"><p class="description">' . esc_html__( 'The new amount is used from this date, for example after two years.', 'pandawoo-pro' ) . '</p></td></tr><tr><th>' . esc_html__( 'Customer notification', 'pandawoo-pro' ) . '</th><td><label><input type="checkbox" name="notify_customer" value="1" checked> ' . esc_html__( 'Inform the customer now and include the cancellation option.', 'pandawoo-pro' ) . '</label></td></tr></table>';
		submit_button( __( 'Save subscription', 'pandawoo-pro' ) ); echo '</form>';
		PandaWoo_Pro_Price_Agreements::individual_form( $row );
		if ( 'payment_due' === $row['status'] ) { $retry = wp_nonce_url( admin_url( 'admin-post.php?action=pandawoo_retry_subscription&subscription_id=' . absint( $id ) ), 'pandawoo_retry_subscription_' . absint( $id ) ); echo '<p><a class="button button-primary" href="' . esc_url( $retry ) . '">' . esc_html__( 'Retry renewal now', 'pandawoo-pro' ) . '</a></p>'; }
		echo '<h2>' . esc_html__( 'Subscription history', 'pandawoo-pro' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Event', 'pandawoo-pro' ) . '</th><th>' . esc_html__( 'Source', 'pandawoo-pro' ) . '</th></tr></thead><tbody>'; foreach ( self::events( $id, 100 ) as $event ) echo '<tr><td>' . esc_html( self::date_label( $event['created_at'], true ) ) . '</td><td>' . esc_html( self::event_label( $event['event_type'] ) ) . '</td><td>' . esc_html( $event['source'] ) . '</td></tr>'; echo '</tbody></table></div>';
	}

	public static function retry_admin_subscription() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( esc_html__( 'You do not have permission to change subscriptions.', 'pandawoo-pro' ), '', array( 'response' => 403 ) );
		$id = absint( $_GET['subscription_id'] ?? 0 ); check_admin_referer( 'pandawoo_retry_subscription_' . $id ); $row = self::get( $id );
		if ( ! $row || 'payment_due' !== $row['status'] ) wp_die( esc_html__( 'This subscription is not waiting for payment.', 'pandawoo-pro' ) );
		self::event( $id, 'subscription:' . $id . ':manual-retry:' . time(), 'renewal_retry_started', 'administrator', (string) get_current_user_id(), array() ); self::process_renewal( $id );
		wp_safe_redirect( add_query_arg( array( 'page' => 'contactpanda-woocommerce-subscriptions', 'subscription_id' => $id, 'retried' => 1 ), admin_url( 'admin.php' ) ) ); exit;
	}

	public static function save_admin_subscription() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( esc_html__( 'You do not have permission to change subscriptions.', 'pandawoo-pro' ), '', array( 'response'=>403 ) );
		$id = absint( $_POST['subscription_id'] ?? 0 ); check_admin_referer( 'pandawoo_save_subscription_' . $id );
		$row = self::get( $id ); if ( ! $row ) wp_die( esc_html__( 'Subscription not found.', 'pandawoo-pro' ) );
		if ( ! empty( self::row_terms( $row )['annual_prices'] ) ) wp_die( esc_html__( 'Bitte die Preisvereinbarungen dieses Abos verwenden.', 'pandawoo-pro' ) );
		$amount = (float) wc_format_decimal( wp_unslash( $_POST['renewal_amount'] ?? '' ) );
		$date = sanitize_text_field( wp_unslash( $_POST['effective_date'] ?? '' ) );
		$effective = $date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date . ' 00:00:00' : current_time( 'mysql', true );
		if ( empty( $_POST['notify_customer'] ) ) wp_die( esc_html__( 'The customer must be informed before a renewal price is changed.', 'pandawoo-pro' ) );
		global $wpdb; $now = current_time( 'mysql', true );
		$wpdb->update( self::table(), array( 'price_mode'=>'custom', 'pending_renewal_amount'=>$amount, 'pending_price_effective_at'=>$effective, 'price_notice_sent_at'=>$now, 'updated_at'=>$now ), array( 'id'=>$id ) );
		self::send_price_notice( self::get( $id ), $amount, $effective );
		self::event( $id, 'subscription:' . $id . ':price-change:' . time(), 'renewal_price_scheduled', 'administrator', (string) get_current_user_id(), array( 'old_amount'=>null === $row['renewal_amount'] ? $row['amount'] : $row['renewal_amount'], 'new_amount'=>$amount, 'effective_at'=>$effective, 'customer_notified'=>true ) );
		wp_safe_redirect( add_query_arg( array( 'page'=>'contactpanda-woocommerce-subscriptions', 'subscription_id'=>$id, 'updated'=>1 ), admin_url( 'admin.php' ) ) ); exit;
	}

	public static function bulk_admin_subscriptions() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( esc_html__( 'You do not have permission to change subscriptions.', 'pandawoo-pro' ), '', array( 'response'=>403 ) );
		check_admin_referer( 'pandawoo_bulk_subscriptions' ); $action = sanitize_key( wp_unslash( $_POST['bulk_action'] ?? '' ) ); $ids = array_values( array_unique( array_map( 'absint', (array) ( $_POST['subscription_ids'] ?? array() ) ) ) );
		global $wpdb; foreach ( $ids as $id ) { $row = self::get( $id ); if ( ! $row ) continue; $data = array( 'updated_at'=>current_time( 'mysql', true ) );
			if ( 'cancel' === $action && ! empty( $row['trial_ends_at'] ) && empty( $row['first_payment_at'] ) ) { self::cancel_unpaid_trial( $id ); continue; }
			if ( 'cancel' === $action ) $data += array( 'cancel_at_period_end'=>1, 'status'=>'cancel_scheduled' );
			elseif ( 'activate' === $action ) $data += array( 'cancel_at_period_end'=>0, 'status'=>'active' );
			elseif ( 'notify' === $action ) { self::send_subscription_information( $row ); self::event( $id, 'subscription:' . $id . ':information:' . time(), 'customer_information_sent', 'administrator', (string)get_current_user_id(), array() ); continue; }
			else continue; $wpdb->update( self::table(), $data, array( 'id'=>$id ) ); self::event( $id, 'subscription:' . $id . ':bulk:' . $action . ':' . time(), 'bulk_' . $action, 'administrator', (string)get_current_user_id(), array() ); }
		wp_safe_redirect( admin_url( 'admin.php?page=contactpanda-woocommerce-subscriptions' ) ); exit;
	}

	private static function apply_pending_price( $subscription ) {
		if ( null === $subscription['pending_renewal_amount'] || ! $subscription['pending_price_effective_at'] || strtotime( $subscription['pending_price_effective_at'] . ' UTC' ) > time() ) return $subscription;
		global $wpdb; $wpdb->update( self::table(), array( 'renewal_amount'=>(float)$subscription['pending_renewal_amount'], 'pending_renewal_amount'=>null, 'pending_price_effective_at'=>null, 'updated_at'=>current_time( 'mysql', true ) ), array( 'id'=>absint($subscription['id']) ) );
		self::event( $subscription['id'], 'subscription:' . $subscription['id'] . ':price-applied:' . time(), 'renewal_price_applied', 'scheduler', '', array( 'renewal_amount'=>$subscription['pending_renewal_amount'] ) ); return self::get( $subscription['id'] );
	}

	private static function send_price_notice( $row, $amount, $effective ) {
		if ( empty( $row['billing_email'] ) ) return false;
		$subject = sprintf( __( 'Renewal price change for %s', 'pandawoo-pro' ), $row['product_name'] );
		$message = sprintf( __( 'Hello,

the renewal price for %1$s will change to %2$s from %3$s. You can cancel the subscription at the end of the paid period in your customer account:
%4$s

Your current access remains unchanged until then.', 'pandawoo-pro' ), $row['product_name'], wp_strip_all_tags( wc_price( $amount, array( 'currency'=>$row['currency'] ) ) ), self::date_label( $effective ), wc_get_account_endpoint_url( self::ENDPOINT ) );
		return function_exists( 'pandawoo_suite_send_system_email' ) ? pandawoo_suite_send_system_email( $row['billing_email'], $subject, $message ) : wp_mail( $row['billing_email'], $subject, $message );
	}

	private static function send_subscription_information( $row ) {
		if ( empty( $row['billing_email'] ) ) return false;
		$subject = sprintf( __( 'Subscription information for %s', 'pandawoo-pro' ), $row['product_name'] );
		$message = sprintf( __( 'Hello,

here is the current information for your subscription to %1$s. The next renewal is on %2$s. You can manage or cancel it in your customer account:
%3$s', 'pandawoo-pro' ), $row['product_name'], self::date_label( $row['next_payment_at'] ), wc_get_account_endpoint_url( self::ENDPOINT ) );
		return function_exists( 'pandawoo_suite_send_system_email' ) ? pandawoo_suite_send_system_email( $row['billing_email'], $subject, $message ) : wp_mail( $row['billing_email'], $subject, $message );
	}

	public static function send_order_subscription_information( $order_id, $posted_data = array(), $order = null ) {
		unset( $posted_data ); if ( ! $order ) $order = wc_get_order( $order_id ); if ( ! $order || $order->get_meta( '_pandawoo_subscription_information_sent_at', true ) ) return;
		$products = array(); $trial_lines = array(); foreach ( $order->get_items( 'line_item' ) as $item ) { $config = PandaWoo_Pro_Commerce_Products::config( $item->get_product_id(), $item->get_variation_id() ); if ( in_array( $config['billing_type'], array( 'subscription','fixed_term' ), true ) ) $products[] = $item->get_name(); $trial = $item->get_meta( '_pandawoo_trial_terms', true ); if ( is_array( $trial ) && $trial && class_exists( 'PandaWoo_Pro_Trials' ) ) { foreach ( PandaWoo_Pro_Trials::display_rows( $trial ) as $row ) $trial_lines[] = wp_strip_all_tags( $row['key'] . ': ' . $row['value'] ); } }
		if ( ! $products || ! $order->get_billing_email() ) return;
		$subject = sprintf( __( 'Order and subscription information for order #%s', 'pandawoo-pro' ), $order->get_order_number() );
		$message = $trial_lines
			? sprintf( __( 'Thank you for your order #%1$s.

Subscriptions in this order: %2$s

%3$s

The payment method was stored securely for the first automatic charge. Cancelling during the trial prevents that charge. All displayed prices are gross prices including VAT.', 'pandawoo-pro' ), $order->get_order_number(), implode( ', ', $products ), implode( "\n", $trial_lines ) )
			: sprintf( __( 'Thank you for your order #%1$s.

Subscriptions in this order: %2$s

Your subscription starts after the first payment is confirmed. If the order contains licensed software, your license key will be sent in a separate email after payment.', 'pandawoo-pro' ), $order->get_order_number(), implode( ', ', $products ) );
		$sent = function_exists( 'pandawoo_suite_send_system_email' ) ? pandawoo_suite_send_system_email( $order->get_billing_email(), $subject, $message ) : wp_mail( $order->get_billing_email(), $subject, $message );
		if ( $sent ) { $order->update_meta_data( '_pandawoo_subscription_information_sent_at', current_time( 'mysql', true ) ); $order->save(); }
	}

	private static function term_label( $row ) {
		if ( $row['term_ends_at'] ) return self::date_label( $row['term_ends_at'] );
		return sprintf( _n( 'Every %1$d %2$s', 'Every %1$d %2$ss', max(1,absint($row['interval_count'])), 'pandawoo-pro' ), max(1,absint($row['interval_count'])), 'year' === $row['billing_interval'] ? __( 'year', 'pandawoo-pro' ) : __( 'month', 'pandawoo-pro' ) );
	}

	private static function is_unpaid_trial( $row ) {
		return ! empty( $row['trial_ends_at'] ) && empty( $row['first_payment_at'] );
	}

	private static function row_terms( $row ) {
		$terms = json_decode( (string) ( $row['terms_json'] ?? '' ), true );
		return is_array( $terms ) ? $terms : array();
	}

	private static function display_amount( $row ) {
		if ( $row['next_payment_at'] ) {
			$price = PandaWoo_Pro_Price_Agreements::decision( $row );
			if ( is_wp_error( $price ) ) return esc_html( $price->get_error_message() );
			if ( $price ) return wc_price( $price['gross'], array( 'currency' => $price['currency'] ) );
		}
		$terms = self::row_terms( $row );
		$amount = self::is_unpaid_trial( $row ) && isset( $terms['gross_amount'] ) ? (float) $terms['gross_amount'] : ( null === $row['renewal_amount'] ? (float) $row['amount'] : (float) $row['renewal_amount'] );
		return wc_price( $amount, array( 'currency' => $row['currency'] ) );
	}

	private static function row_status_label( $row ) {
		return self::is_unpaid_trial( $row ) && 'active' === $row['status'] ? __( 'Free trial', 'pandawoo-pro' ) : self::status_label( $row['status'] );
	}

	private static function date_label( $value, $with_time = false ) {
		return $value ? wp_date( $with_time ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) : get_option( 'date_format' ), strtotime( $value . ' UTC' ) ) : '—';
	}

	private static function status_label( $status ) {
		$labels = array( 'pending' => __( 'Pending', 'pandawoo-pro' ), 'active' => __( 'Active', 'pandawoo-pro' ), 'payment_due' => __( 'Payment due', 'pandawoo-pro' ), 'cancel_scheduled' => __( 'Cancellation scheduled', 'pandawoo-pro' ), 'ended' => __( 'Ended', 'pandawoo-pro' ), 'replaced' => __( 'Replaced by tariff change', 'pandawoo-pro' ) );
		return $labels[ $status ] ?? $status;
	}
}
