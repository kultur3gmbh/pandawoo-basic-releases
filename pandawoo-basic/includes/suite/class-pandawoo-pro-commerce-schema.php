<?php

defined( 'ABSPATH' ) || exit;

/** Database schema for the standalone WooCommerce subscription engine. */
final class PandaWoo_Pro_Commerce_Schema {
	const VERSION = '3.1.0';
	const OPTION  = 'contactpanda_woocommerce_schema_version';

	public static function tables() {
		global $wpdb;
		return array(
			'subscriptions' => $wpdb->prefix . 'contactpanda_woo_subscriptions',
			'events'        => $wpdb->prefix . 'contactpanda_woo_subscription_events',
		);
	}

	public static function maybe_upgrade() {
		if ( self::VERSION !== get_option( self::OPTION ) ) self::install();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$t['subscriptions']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				customer_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				billing_email varchar(190) NOT NULL DEFAULT '',
				initial_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				initial_order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
				latest_renewal_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				product_name text NOT NULL,
				commerce_type varchar(30) NOT NULL DEFAULT 'service',
				package_key varchar(60) NOT NULL DEFAULT '',
				product_key varchar(120) NOT NULL DEFAULT '',
				bundle_json longtext NULL,
				offer_key varchar(120) NOT NULL DEFAULT '',
				tariff_key varchar(120) NOT NULL DEFAULT '',
				license_product_key varchar(120) NOT NULL DEFAULT '',
				entitlements_json longtext NULL,
				site_limit bigint(20) unsigned DEFAULT NULL,
				change_type varchar(30) NOT NULL DEFAULT 'initial',
				replaces_subscription_id bigint(20) unsigned NOT NULL DEFAULT 0,
				replaced_by_subscription_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(30) NOT NULL DEFAULT 'pending',
				billing_type varchar(30) NOT NULL DEFAULT 'subscription',
				billing_interval varchar(20) NOT NULL DEFAULT 'month',
				interval_count smallint unsigned NOT NULL DEFAULT 1,
				trial_ends_at datetime DEFAULT NULL,
				first_payment_at datetime DEFAULT NULL,
				terms_json longtext NULL,
				term_ends_at datetime DEFAULT NULL,
				current_period_starts_at datetime DEFAULT NULL,
				current_period_ends_at datetime DEFAULT NULL,
				next_payment_at datetime DEFAULT NULL,
				cancel_at_period_end tinyint(1) NOT NULL DEFAULT 0,
				ended_at datetime DEFAULT NULL,
				amount decimal(18,6) NOT NULL DEFAULT 0,
				currency char(3) NOT NULL DEFAULT 'EUR',
				price_mode varchar(20) NOT NULL DEFAULT 'locked',
				renewal_amount decimal(18,6) DEFAULT NULL,
				pending_renewal_amount decimal(18,6) DEFAULT NULL,
				pending_price_effective_at datetime DEFAULT NULL,
				price_notice_sent_at datetime DEFAULT NULL,
				payment_method varchar(100) NOT NULL DEFAULT '',
				payment_token_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY source_order_item (initial_order_id,initial_order_item_id),
				KEY customer_status (customer_user_id,status),
				KEY tariff_status (tariff_key,status),
				KEY replacement (replaces_subscription_id,replaced_by_subscription_id),
				KEY renewal_queue (status,next_payment_at)
			) $charset;"
		);
		dbDelta(
			"CREATE TABLE {$t['events']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				subscription_id bigint(20) unsigned NOT NULL DEFAULT 0,
				event_key varchar(190) NOT NULL,
				event_type varchar(60) NOT NULL,
				source varchar(60) NOT NULL DEFAULT 'contactpanda_woocommerce',
				source_id varchar(190) NOT NULL DEFAULT '',
				payload_json longtext NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_key (event_key),
				KEY subscription_id (subscription_id)
			) $charset;"
		);
		update_option( self::OPTION, self::VERSION, false );
	}
}
