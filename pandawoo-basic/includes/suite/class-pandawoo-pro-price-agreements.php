<?php

defined( 'ABSPATH' ) || exit;

/** Annual renewal prices. Only a new checkout quote or an explicit individual agreement opts in. */
final class PandaWoo_Pro_Price_Agreements {
	const OPTION = 'pandawoo_pro_annual_price_campaign';
	const META = '_pandawoo_annual_price_agreement';
	const NOTICE = 'pandawoo_pro_annual_price_notice';

	public static function boot() {
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'cart_info' ), 35, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'snapshot' ), 100, 4 );
		add_action( 'admin_post_pandawoo_save_price_rule', array( __CLASS__, 'save_rule' ) );
		add_action( 'admin_post_pandawoo_individual_price', array( __CLASS__, 'save_individual' ) );
		add_action( 'contactpanda_woocommerce_subscription_created', array( __CLASS__, 'schedule' ) );
		add_action( 'contactpanda_woocommerce_subscription_updated', array( __CLASS__, 'schedule' ) );
		add_action( 'contactpanda_woocommerce_subscription_updated', array( __CLASS__, 'record_paid' ), 10, 3 );
		add_action( self::NOTICE, array( __CLASS__, 'notify' ), 10, 2 );
	}

	public static function campaign() {
		return wp_parse_args( get_option( self::OPTION, array() ), array(
			'name' => 'Early Bird', 'status' => 'draft', 'revision' => '', 'from' => '', 'until' => '',
			'years' => 5, 'notice_days' => 30, 'terms' => '', 'ids' => array(), 'prices' => array(), 'currency' => '',
		) );
	}

	public static function eligible( $config ) {
		return in_array( $config['commerce_type'] ?? '', array( 'licensed', 'bundle' ), true )
			&& 'subscription' === ( $config['billing_type'] ?? '' ) && 1 === (int) ( $config['interval_count'] ?? 0 )
			&& 'year' === ( $config['billing_interval'] ?? '' );
	}

	public static function quote( $values ) {
		$rule = self::campaign();
		if ( 'active' !== $rule['status'] || ! empty( $values['pandawoo_bundle_parent'] ) || 1 !== (int) $values['quantity'] ) return null;
		$today = current_datetime()->format( 'Y-m-d' );
		if ( $today < $rule['from'] || $today > $rule['until'] || ! $rule['revision'] ) return null;
		$id = absint( $values['variation_id'] ?: $values['product_id'] );
		if ( $rule['ids'] && ! in_array( $id, $rule['ids'], true ) && ! in_array( (int) $values['product_id'], $rule['ids'], true ) ) return null;
		$config = PandaWoo_Pro_Trials::config( $values['product_id'], $values['variation_id'] );
		if ( ! \PandaWoo\Basic\Editions::supports_license( 'use', array(), 'flow' ) || ! self::eligible( $config ) || ! self::native_checkout() ) return null;
		if ( 'bundle' === $config['commerce_type'] && isset( $values['pandawoo_selected_products'] ) ) {
			$config['bundle_products'] = PandaWoo_Pro_Commerce_Products::selected_components( $values['product_id'], $config, $values );
		}
		$parts = self::parts( $id, $config );
		if ( ! $parts ) return null;
		$weights = array();
		foreach ( $parts as $part => $qty ) {
			$product = wc_get_product( $part );
			if ( ! $product ) return null;
			$weights[ $part ] = wc_get_price_including_tax( $product, array( 'qty' => $qty ) );
		}
		$gross = array_sum( $weights );
		if ( 'custom' === $config['price_mode'] && '' !== $config['renewal_price'] ) {
			// Existing custom renewal prices are net, independently of shop input settings.
			$product = wc_get_product( $id );
			$net = (float) $config['renewal_price'];
			$rates = $product->is_taxable() && ! WC()->customer->get_is_vat_exempt() ? WC_Tax::get_rates( $product->get_tax_class() ) : array();
			$gross = $net + array_sum( WC_Tax::calc_tax( $net, $rates, false ) );
		}
		if ( isset( $rule['prices'][ $id ] ) ) {
			if ( $rule['currency'] !== get_woocommerce_currency() ) return null;
			$gross = $rule['prices'][ $id ];
		}
		if ( $gross <= 0 || ! array_sum( $weights ) ) return null;
		return array(
			'source' => 'campaign', 'revision' => $rule['revision'], 'name' => $rule['name'], 'conditions' => $rule['terms'],
			'gross' => wc_format_decimal( $gross, wc_get_price_decimals() ), 'currency' => get_woocommerce_currency(),
			'years' => $rule['years'], 'notice_days' => $rule['notice_days'], 'parts' => $parts, 'weights' => $weights,
			'product' => $id, 'tariff' => $config['tariff_key'], 'site_limit' => $config['site_limit'],
			'bundle_products' => 'bundle' === $config['commerce_type'] ? $config['bundle_products'] : array(), 'bundle_price_mode' => $config['bundle_price_mode'],
		);
	}

	private static function native_checkout() {
		pandawoo_suite_load_module( 'subscriptions' );
		return ! PandaWoo_Pro_Subscriptions::legacy_system_owns_subscriptions();
	}

	private static function parts( $id, $config ) {
		if ( 'bundle' !== $config['commerce_type'] || 'components' !== $config['bundle_price_mode'] ) return array( $id => 1 );
		$result = array();
		foreach ( $config['bundle_products'] as $part ) {
			$key = absint( $part['product_id'] );
			$result[ $key ] = ( $result[ $key ] ?? 0 ) + max( 1, absint( $part['quantity'] ) );
		}
		return $result;
	}

	public static function cart_info( $data, $values ) {
		$quote = self::quote( $values );
		if ( $quote ) $data[] = array( 'key' => $quote['name'], 'value' => sprintf( __( '%1$s brutto je jährlicher Verlängerung. Die Preisgarantie gilt %2$d Jahre ab Lizenzbeginn. Bei einem bestätigten Upgrade gilt der neue Jahrespreis bis zum ursprünglichen Garantieende. %3$s', 'pandawoo-pro' ), wp_strip_all_tags( wc_price( $quote['gross'], array( 'currency' => $quote['currency'] ) ) ), $quote['years'], $quote['conditions'] ) );
		return $data;
	}

	public static function snapshot( $item, $key, $values, $order ) {
		$quote = self::quote( $values );
		if ( ! $quote || $order->get_currency() !== $quote['currency'] || $item->get_meta( self::META ) || $item->get_meta( '_cpls_upgrade_quote' ) ) return;
		$quote['id'] = wp_generate_uuid4();
		$quote['timezone'] = wp_timezone_string();
		$item->add_meta_data( self::META, $quote, true );
		$trial = $item->get_meta( '_pandawoo_trial_terms' );
		if ( is_array( $trial ) ) {
			$trial['gross_amount'] = $quote['gross'];
			$item->update_meta_data( '_pandawoo_trial_terms', $trial );
		}
	}

	public static function start( $item, $start ) {
		$q = $item->get_meta( self::META );
		if ( ! is_array( $q ) || empty( $q['id'] ) ) return null;
		if ( isset( $q['from'], $q['until'] ) ) return $q;
		$local = ( new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( $q['timezone'] ) );
		$end = $local->modify( '+' . (int) $q['years'] . ' years' );
		if ( $end->format( 'm' ) !== $local->format( 'm' ) ) $end = $end->modify( '-1 day' );
		$q['from'] = $start;
		$q['until'] = gmdate( 'Y-m-d H:i:s', $end->getTimestamp() );
		return $q;
	}

	public static function upgraded( $item, $order, $config, $old, $start ) {
		$q = $item->get_meta( '_cpls_upgrade_quote' );
		if ( ! $old || ! is_array( $q ) || ! $item->get_meta( '_cpls_license_id' ) || ! self::eligible( $config ) || (int) $q['subscription_id'] !== (int) $old['id'] || (int) $q['user_id'] !== (int) $order->get_customer_id() || $order->get_currency() !== $q['currency'] ) return null;
		$source = self::agreement( $old, $start );
		if ( ! $source || $start >= $source['until'] || $source['currency'] !== $order->get_currency() ) return null;
		$product = $item->get_product();
		if ( ! $product || (int) $q['product_id'] !== $product->get_id() ) return null;
		$net = $q['price'] / pow( 10, $q['precision'] );
		$gross = $net + array_sum( WC_Tax::calc_tax( $net, self::rates( $order, $product ), false ) );
		$next = array_merge( $source, array(
			'id' => wp_generate_uuid4(), 'previous' => $source['id'], 'source' => 'upgrade', 'from' => $start,
			'gross' => wc_format_decimal( $gross, wc_get_price_decimals() ), 'product' => $product->get_id(),
			'tariff' => $config['tariff_key'], 'site_limit' => $config['site_limit'], 'bundle_price_mode' => 'fixed',
			'bundle_products' => $config['bundle_products'], 'parts' => array( $product->get_id() => 1 ), 'weights' => array( $product->get_id() => 1 ),
		) );
		$item->update_meta_data( self::META, $next );
		$item->save_meta_data();
		return $next;
	}

	public static function agreement( $row, $due = null ) {
		$terms = json_decode( (string) ( $row['terms_json'] ?? '' ), true );
		$due = $due ?? ( $row['next_payment_at'] ?: current_time( 'mysql', true ) );
		foreach ( array_reverse( $terms['annual_prices'] ?? array() ) as $a ) {
			if ( $a['from'] <= $due ) return $a;
		}
		return null;
	}

	/** Read-only bridge; licenses inherit the priced parent of their own bundle only. */
	public static function license_reference( $order, $item ) {
		if ( ! $order instanceof WC_Order || ! $item instanceof WC_Order_Item_Product || ! $item->get_id() || (int) $item->get_order_id() !== (int) $order->get_id() ) return '';
		$price = $item->get_meta( self::META );
		if ( is_array( $price ) && ! empty( $price['id'] ) ) return $price['id'];
		$parent = $item->get_meta( '_pandawoo_bundle_parent_key' );
		if ( $parent ) foreach ( $order->get_items() as $line ) {
			if ( $parent === $line->get_meta( '_pandawoo_bundle_key' ) ) {
				$price = $line->get_meta( self::META );
				return is_array( $price ) ? ( $price['id'] ?? '' ) : '';
			}
		}
		return '';
	}

	/** Read the historical agreement referenced by Panda License's WooCommerce provider metadata. */
	public static function for_license( $license ) {
		if ( 'woocommerce' !== ( $license['provider'] ?? '' ) || empty( $license['id'] ) ) return '';
		$meta = $license['provider_metadata'] ?? array();
		$order = wc_get_order( absint( $meta['order_id'] ?? 0 ) );
		if ( ! $order ) return '';
		$owner = $order->get_customer_id() ?: $order->get_meta( '_cpls_owner_user_id' );
		if ( ! $owner || (int) $owner !== (int) ( $license['owner_user_id'] ?? 0 ) ) return '';
		$item = $order->get_item( absint( $meta['order_item_id'] ?? 0 ) );
		if ( ! $item || (int) $item->get_meta( '_cpls_license_id' ) !== (int) $license['id'] ) return '';
		return self::license_reference( $order, $item );
	}

	private static function rates( $order, $product ) {
		if ( ! wc_tax_enabled() || ! $product->is_taxable() || apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) return array();
		$location = $order->get_taxable_location();
		$location['tax_class'] = $product->get_tax_class();
		return WC_Tax::find_rates( $location );
	}

	private static function regular( $row, $a ) {
		$order = wc_get_order( $row['initial_order_id'] );
		if ( ! $order || $order->get_currency() !== $a['currency'] || get_option( 'woocommerce_currency' ) !== $a['currency'] ) return null;
		$config = PandaWoo_Pro_Trials::config( $row['product_id'], $row['variation_id'] );
		if ( 'custom' === $config['price_mode'] && '' !== $config['renewal_price'] ) {
			$product = wc_get_product( $a['product'] );
			if ( ! $product || (float) $config['renewal_price'] <= 0 ) return null;
			$net = (float) $config['renewal_price'];
			return wc_format_decimal( $net + array_sum( WC_Tax::calc_tax( $net, self::rates( $order, $product ), false ) ), wc_get_price_decimals() );
		}
		$sum = 0;
		foreach ( $a['parts'] as $id => $qty ) {
			$p = wc_get_product( $id );
			if ( ! $p || '' === $p->get_regular_price() ) return null;
			$net = (float) $p->get_regular_price() * $qty;
			if ( wc_prices_include_tax() && $p->is_taxable() ) $net -= array_sum( WC_Tax::calc_tax( $net, WC_Tax::get_base_tax_rates( $p->get_tax_class() ), true ) );
			$sum += $net + array_sum( WC_Tax::calc_tax( $net, self::rates( $order, $p ), false ) );
		}
		return $sum > 0 ? wc_format_decimal( $sum, wc_get_price_decimals() ) : null;
	}

	private static function notice_key( $a, $due ) {
		return 'pandawoo_price_notice_' . md5( $a['id'] . '|' . $due );
	}

	public static function record_paid( $row, $event, $order ) {
		if ( 'renewal_paid' !== $event || ! $order ) return;
		$decision = $order->get_meta( '_pandawoo_period_price' );
		if ( ! is_array( $decision ) || empty( $decision['id'] ) ) return;
		$key = 'pandawoo_annual_last_' . $decision['id'];
		$previous = get_option( $key, array() );
		if ( ( $previous['due'] ?? '' ) < $decision['due'] ) update_option( $key, $decision, false );
	}

	public static function schedule( $row ) {
		$a = self::agreement( $row );
		$due = $row['next_payment_at'];
		if ( ! $a || ! $due || $due < $a['until'] || $row['cancel_at_period_end'] ) return;
		$args = array( (int) $row['id'], $due );
		if ( ! wp_next_scheduled( self::NOTICE, $args ) ) {
			wp_schedule_single_event( max( time() + 1, strtotime( $due . ' UTC' ) - ( $a['notice_days'] + 2 ) * DAY_IN_SECONDS ), self::NOTICE, $args );
		}
	}

	public static function notify( $id, $due ) {
		pandawoo_suite_load_module( 'subscriptions' );
		$row = PandaWoo_Pro_Subscriptions::get( $id );
		if ( ! $row || 'active' !== $row['status'] || $row['cancel_at_period_end'] || $row['next_payment_at'] !== $due ) return;
		$a = self::agreement( $row );
		if ( ! $a || $due < $a['until'] || time() > strtotime( $due . ' UTC' ) - $a['notice_days'] * DAY_IN_SECONDS ) return;
		$key = self::notice_key( $a, $due );
		$gross = self::regular( $row, $a );
		$prior = get_option( $key, array() );
		$paid = get_option( 'pandawoo_annual_last_' . $a['id'], array() );
		if ( 'regular' === ( $paid['source'] ?? '' ) && $paid['gross'] === $gross ) return;
		if ( ( $prior['gross'] ?? '' ) === $gross ) return;
		if ( null === $gross ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::NOTICE, array( (int) $id, $due ) );
			return;
		}
		$message = sprintf( __( 'Für %1$s beträgt der reguläre Jahrespreis am %2$s %3$s %4$s brutto. Der garantierte Jahrespreis war %5$s %4$s. Ihr Abo können Sie im Kundenkonto zum Periodenende kündigen.', 'pandawoo-pro' ), $row['product_name'], substr( $due, 0, 10 ), $gross, $a['currency'], $a['gross'] );
		if ( pandawoo_suite_send_system_email( $row['billing_email'], __( 'Jahrespreis nach der Preisgarantie', 'pandawoo-pro' ), $message ) ) {
			update_option( $key, array( 'gross' => $gross, 'sent' => time() ), false );
		} else {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::NOTICE, array( (int) $id, $due ) );
		}
	}

	public static function decision( $row ) {
		$a = self::agreement( $row );
		if ( ! $a ) return null;
		$due = $row['next_payment_at'];
		if ( ! empty( $row['latest_renewal_order_id'] ) ) {
			$previous = wc_get_order( $row['latest_renewal_order_id'] );
			$decision = $previous ? $previous->get_meta( '_pandawoo_period_price' ) : null;
			if ( is_array( $decision ) && $decision['due'] === $due && $decision['id'] === $a['id'] ) return $decision;
		}
		$gross = $a['gross'];
		$source = 'agreement';
		if ( $due >= $a['until'] ) {
			$paid = get_option( 'pandawoo_annual_last_' . $a['id'], array() );
			$gross = $paid['gross'] ?? $gross;
			$regular = self::regular( $row, $a );
			if ( null === $regular ) return new WP_Error( 'pandawoo_regular_price_unknown', __( 'Regulären Jahrespreis und Währung prüfen.', 'pandawoo-pro' ) );
			$notice = get_option( self::notice_key( $a, $due ), array() );
			$announced = ( $notice['gross'] ?? '' ) === $regular && (int) $notice['sent'] <= strtotime( $due . ' UTC' ) - $a['notice_days'] * DAY_IN_SECONDS;
			if ( $announced || (float) $regular <= (float) $gross ) {
				$gross = $regular;
				$source = 'regular';
			} else {
				$source = 'notice_grace_period';
			}
		}
		return array( 'id' => $a['id'], 'due' => $due, 'gross' => $gross, 'currency' => $a['currency'], 'source' => $source );
	}

	public static function price_order( $order, $a, $decision ) {
		$precision = wc_get_price_decimals();
		$factor = pow( 10, $precision );
		$total = (int) round( (float) $decision['gross'] * $factor );
		$weights = $a['weights'];
		$weight_total = array_sum( $weights );
		$assigned = 0;
		$cumulative = 0;
		if ( $weight_total <= 0 || $order->get_currency() !== $decision['currency'] ) return false;
		foreach ( $order->get_items() as $item ) {
			$id = $item->get_variation_id() ?: $item->get_product_id();
			$gross = 0;
			if ( isset( $weights[ $id ] ) ) {
				$cumulative += $weights[ $id ];
				$target = (int) round( $total * $cumulative / $weight_total );
				$gross = ( $target - $assigned ) / $factor;
				$assigned = $target;
				unset( $weights[ $id ] );
			}
			$product = $item->get_product();
			if ( ! $product ) return false;
			$net = $gross - array_sum( WC_Tax::calc_tax( $gross, self::rates( $order, $product ), true ) );
			$item->set_subtotal( $net );
			$item->set_total( $net );
			$item->update_meta_data( self::META, $decision );
			$item->save();
		}
		$order->update_meta_data( '_pandawoo_period_price', $decision );
		$order->calculate_totals();
		return ! $weights && $total === (int) round( $factor * (float) $order->get_total() );
	}

	private static function can_manage() {
		return current_user_can( 'manage_woocommerce' ) && \PandaWoo\Basic\Editions::supports_license( 'write', array(), 'flow' );
	}

	private static function date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) return null;
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $date && $value === $date->format( 'Y-m-d' ) ? $date : null;
	}

	private static function error( $message ) {
		return new WP_Error( 'pandawoo_price_agreement', $message );
	}

	public static function rule( $input ) {
		$from = self::date( $input['from'] ?? '' );
		$until = self::date( $input['until'] ?? '' );
		$status = $input['status'] ?? 'draft';
		$years = filter_var( $input['years'] ?? 5, FILTER_VALIDATE_INT );
		$days = filter_var( $input['notice_days'] ?? 30, FILTER_VALIDATE_INT );
		$name = sanitize_text_field( $input['name'] ?? '' );
		$terms = sanitize_textarea_field( $input['terms'] ?? '' );
		if ( ! in_array( $status, array( 'draft', 'active' ), true ) || ! $name || $years < 1 || $years > 50 || $days < 1 || $days > 365 ) return self::error( 'Name, Garantiedauer und Vorlauf prüfen.' );
		if ( ( ! empty( $input['from'] ) && ! $from ) || ( ! empty( $input['until'] ) && ! $until ) ) return self::error( 'Ungültiges Aktionsdatum.' );
		if ( $from && ! $until ) {
			$month = $from->modify( 'first day of this month' )->modify( '+6 months' );
			$day = min( (int) $from->format( 'j' ), (int) $month->format( 't' ) );
			$until = $month->modify( '+' . ( $day - 1 ) . ' days' )->modify( '-1 day' );
		}
		if ( ( $from && $until && $until < $from ) || ( 'active' === $status && ( ! $from || ! $until || ! $terms ) ) ) return self::error( 'Für die Freigabe Aktionszeitraum und Bedingungen festlegen.' );
		$ids = array();
		foreach ( preg_split( '/[\s,]+/', trim( $input['ids'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $id ) {
			if ( ! ctype_digit( $id ) || ! wc_get_product( $id ) ) return self::error( 'Unbekannte Produkt- oder Varianten-ID.' );
			$ids[] = (int) $id;
		}
		$prices = array();
		foreach ( preg_split( '/\R/', trim( $input['prices'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
			if ( ! preg_match( '/^\s*([1-9]\d*)\s*=\s*(\d+(?:[.,]\d+)?)\s*$/D', $line, $match ) || ! wc_get_product( $match[1] ) ) return self::error( 'Tarif-ID und Bruttopreis prüfen.' );
			$amount = wc_format_decimal( str_replace( ',', '.', $match[2] ), wc_get_price_decimals() );
			if ( (float) $amount <= 0 || isset( $prices[ $match[1] ] ) ) return self::error( 'Jeder Tarif benötigt genau einen positiven Preis.' );
			$prices[ $match[1] ] = $amount;
		}
		return array( 'prices' => $prices, 'currency' => get_woocommerce_currency(), 'name' => $name, 'terms' => $terms, 'status' => $status, 'years' => $years, 'notice_days' => $days, 'revision' => wp_generate_uuid4(),
			'from' => $from ? $from->format( 'Y-m-d' ) : '', 'until' => $until ? $until->format( 'Y-m-d' ) : '', 'ids' => array_unique( $ids ) );
	}

	private static function field( $title, $key, $value, $type = 'text' ) {
		echo '<p><label>' . esc_html( $title ) . '<br><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '"></label></p>';
	}

	public static function campaign_form() {
		if ( ! self::can_manage() || ! self::native_checkout() ) return;
		$r = self::campaign();
		echo '<details class="wrap"><summary><strong>Preisvereinbarungen für Jahreslizenzen</strong></summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="pandawoo_save_price_rule">';
		wp_nonce_field( 'pandawoo_save_price_rule' );
		self::field( 'Aktionsname', 'name', $r['name'] );
		self::field( 'Abschluss ab', 'from', $r['from'], 'date' );
		self::field( 'Abschluss bis einschließlich (ohne Eingabe sechs Monate)', 'until', $r['until'], 'date' );
		self::field( 'Garantiedauer in Jahren ab Lizenzbeginn', 'years', $r['years'], 'number' );
		self::field( 'Vorlauf für die Preisankündigung in Tagen', 'notice_days', $r['notice_days'], 'number' );
		self::field( 'Produkt- oder Varianten-IDs (leer für alle berechtigten Jahreslizenzen)', 'ids', implode( ', ', $r['ids'] ) );
		$prices = array();
		foreach ( $r['prices'] as $id => $price ) $prices[] = $id . ' = ' . $price;
		echo '<p><label>Optionaler Jahresbruttopreis je Tarif in ' . esc_html( get_woocommerce_currency() ) . ' (je Zeile Produkt- oder Varianten-ID = Betrag)<br><textarea name="prices" rows="3">' . esc_textarea( implode( "\n", $prices ) ) . '</textarea></label></p>';
		echo '<p><label>Bedingungen<br><textarea name="terms" rows="3" class="large-text">' . esc_textarea( $r['terms'] ) . '</textarea></label></p>';
		echo '<label>Status <select name="status"><option value="draft">Entwurf</option><option value="active" ' . selected( $r['status'], 'active', false ) . '>Für neue Abschlüsse freigeben</option></select></label>';
		submit_button( 'Aktionsregel speichern' );
		echo '</form></details>';
	}

	public static function save_rule() {
		if ( ! self::can_manage() ) wp_die( 'Keine Berechtigung.', '', array( 'response' => 403 ) );
		check_admin_referer( 'pandawoo_save_price_rule' );
		$r = self::rule( wp_unslash( $_POST ) );
		if ( is_wp_error( $r ) ) wp_die( esc_html( $r->get_error_message() ) );
		update_option( self::OPTION, $r, false );
		wp_safe_redirect( admin_url( 'admin.php?page=contactpanda-woocommerce-subscriptions' ) );
		exit;
	}

	public static function details( $row ) {
		$terms = json_decode( (string) $row['terms_json'], true );
		foreach ( $terms['annual_prices'] ?? array() as $a ) {
			$from = get_date_from_gmt( $a['from'], get_option( 'date_format' ) );
			$end = get_date_from_gmt( $a['until'], get_option( 'date_format' ) . ' H:i' );
			echo '<p><strong>' . esc_html( $a['name'] ) . '</strong> · ' . wp_kses_post( wc_price( $a['gross'], array( 'currency' => $a['currency'] ) ) ) . ' brutto pro Jahr. ' . esc_html( sprintf( 'Gültig ab %s. Die Preisgarantie endet am %s (Shopzeit).', $from, $end ) ) . '</p>';
			$notice = get_option( self::notice_key( $a, $row['next_payment_at'] ), array() );
			if ( isset( $notice['gross'] ) ) {
				echo '<p>' . esc_html( sprintf( 'Angekündigter Jahrespreis am %s', get_date_from_gmt( $row['next_payment_at'], get_option( 'date_format' ) ) ) ) . ' · ' . wp_kses_post( wc_price( $notice['gross'], array( 'currency' => $a['currency'] ) ) ) . ' brutto</p>';
			}
		}
	}

	public static function individual_form( $row ) {
		self::details( $row );
		if ( ! self::can_manage() || ! self::eligible( $row ) || 'active' !== $row['status'] || $row['cancel_at_period_end'] ) return;
		echo '<details><summary>Individuelle Preisvereinbarung</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="pandawoo_individual_price"><input type="hidden" name="subscription_id" value="' . absint( $row['id'] ) . '">';
		wp_nonce_field( 'pandawoo_individual_price_' . $row['id'] );
		self::field( 'Vereinbarter Jahresbruttopreis in ' . $row['currency'], 'amount', '' );
		self::field( 'Gültig ab', 'from', '', 'date' );
		self::field( 'Garantie endet zu Beginn dieses Tages', 'until', '', 'date' );
		self::field( 'Referenz der Kundenvereinbarung (intern)', 'reason', '' );
		echo '<label><input type="checkbox" required name="confirmed" value="1"> Der Kunde hat dieser Preisvereinbarung zugestimmt.</label>';
		submit_button( 'Preisvereinbarung hinterlegen' );
		echo '</form></details>';
	}

	public static function assign_individual( $row, $input ) {
		global $wpdb;
		if ( ! self::can_manage() ) return self::error( 'Keine Berechtigung.' );
		if ( ! $row || ! self::eligible( $row ) || 'active' !== $row['status'] || $row['cancel_at_period_end'] || $row['latest_renewal_order_id'] || $row['pending_price_effective_at'] || ! self::native_checkout() ) return self::error( 'Bitte Abostatus und ausstehende Aktionen prüfen.' );
		$from = self::date( $input['from'] ?? '' );
		$end = self::date( $input['until'] ?? '' );
		$reason = sanitize_text_field( $input['reason'] ?? '' );
		$amount = str_replace( ',', '.', trim( $input['amount'] ?? '' ) );
		if ( ! $from || ! $end || $from <= current_datetime() || $end <= $from || ! $reason || empty( $input['confirmed'] ) || ! preg_match( '/^\d{1,9}(?:\.\d{1,' . max( 1, wc_get_price_decimals() ) . '})?$/D', $amount ) || (float) $amount <= 0 ) return self::error( 'Zustimmung, Betrag, zukünftigen Zeitraum und Referenz prüfen.' );
		$start = gmdate( 'Y-m-d H:i:s', $from->getTimestamp() );
		$terms = json_decode( (string) $row['terms_json'], true ) ?: array();
		$list = $terms['annual_prices'] ?? array();
		$last = $list ? end( $list ) : null;
		if ( $last && $last['until'] > $start ) return self::error( 'Der Zeitraum überschneidet sich mit einer bestehenden Garantie.' );
		$product_id = (int) ( $row['variation_id'] ?: $row['product_id'] );
		$initial = wc_get_order( $row['initial_order_id'] );
		$item = $initial ? $initial->get_item( $row['initial_order_item_id'] ) : null;
		if ( ! $item ) return self::error( 'Ursprüngliche Bestellposition prüfen.' );
		$config = $item->get_meta( '_pandawoo_contract_config' );
		if ( ! is_array( $config ) ) $config = PandaWoo_Pro_Trials::config( $row['product_id'], $row['variation_id'] );
		$config['commerce_type'] = $row['commerce_type'];
		if ( 'bundle' === $row['commerce_type'] ) $config['bundle_products'] = json_decode( (string) $row['bundle_json'], true ) ?: array();
		$parts = $last['parts'] ?? self::parts( $product_id, $config );
		$weights = $last['weights'] ?? array();
		if ( ! $weights ) foreach ( $parts as $id => $qty ) {
			$p = wc_get_product( $id );
			if ( ! $p ) return self::error( 'Produktzuordnung prüfen.' );
			$weights[ $id ] = (float) $p->get_price() * $qty;
		}
		if ( array_sum( $weights ) <= 0 ) return self::error( 'Preisanteile prüfen.' );
		$terms['annual_prices'][] = array(
			'id' => wp_generate_uuid4(), 'source' => 'individual', 'name' => 'Individuelle Preisvereinbarung',
			'previous' => $last['id'] ?? '', 'reason' => $reason, 'author' => get_current_user_id(), 'created_at' => current_time( 'mysql', true ),
			'from' => $start, 'until' => gmdate( 'Y-m-d H:i:s', $end->getTimestamp() ), 'notice_days' => self::campaign()['notice_days'],
			'gross' => wc_format_decimal( $amount, wc_get_price_decimals() ), 'currency' => $row['currency'], 'product' => $product_id,
			'tariff' => $row['tariff_key'], 'site_limit' => $row['site_limit'], 'parts' => $parts, 'weights' => $weights,
			'bundle_products' => $last['bundle_products'] ?? $config['bundle_products'], 'bundle_price_mode' => $last['bundle_price_mode'] ?? $config['bundle_price_mode'],
		);
		$updated = $wpdb->update( PandaWoo_Pro_Subscriptions::table(), array( 'terms_json' => wp_json_encode( $terms ) ), array( 'id' => $row['id'], 'terms_json' => $row['terms_json'], 'status' => 'active', 'cancel_at_period_end' => 0, 'latest_renewal_order_id' => $row['latest_renewal_order_id'], 'pending_price_effective_at' => $row['pending_price_effective_at'], 'next_payment_at' => $row['next_payment_at'] ) );
		if ( 1 !== $updated ) return self::error( 'Das Abo wurde inzwischen geändert. Bitte neu laden.' );
		self::schedule( PandaWoo_Pro_Subscriptions::get( $row['id'] ) );
		return true;
	}

	public static function save_individual() {
		$id = absint( $_POST['subscription_id'] ?? 0 );
		check_admin_referer( 'pandawoo_individual_price_' . $id );
		pandawoo_suite_load_module( 'subscriptions' );
		$result = self::assign_individual( PandaWoo_Pro_Subscriptions::get( $id ), wp_unslash( $_POST ) );
		if ( is_wp_error( $result ) ) wp_die( esc_html( $result->get_error_message() ) );
		wp_safe_redirect( add_query_arg( array( 'page' => 'contactpanda-woocommerce-subscriptions', 'subscription_id' => $id ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
