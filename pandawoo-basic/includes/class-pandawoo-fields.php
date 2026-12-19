<?php
defined( 'ABSPATH' ) || exit;

/** Shared order field catalog. Discovery returns labels only, never sample values. */
final class PandaWoo_Fields {
	const SOURCES = array(
		'order_meta'=>'Bestellung', 'user_meta'=>'Kundenkonto', 'item_meta'=>'Bestellposition',
		'product_meta'=>'Produkt', 'variation_meta'=>'Variante',
	);
	const ORDER = array(
		'order_number'=>'Bestellnummer', 'id'=>'Bestell-ID', 'status'=>'Status', 'currency'=>'Währung',
		'total'=>'Gesamtbetrag', 'total_tax'=>'Steuer', 'shipping_total'=>'Versandkosten',
		'discount_total'=>'Rabatt', 'customer_note'=>'Kundenhinweis', 'payment_method_title'=>'Zahlungsart',
		'customer_id'=>'Kundennummer', 'shipping_method'=>'Versandart',
	);
	const ADDRESS = array( 'first_name'=>'Vorname', 'last_name'=>'Nachname', 'company'=>'Firma', 'address_1'=>'Straße',
		'address_2'=>'Adresszusatz', 'postcode'=>'PLZ', 'city'=>'Ort', 'state'=>'Bundesland', 'country'=>'Land', 'phone'=>'Telefon' );
	const PATTERN = '~\{(wc|order_meta|item_meta|product_meta|variation_meta|user_meta):([^{}\r\n]{1,255})\}~u';

	/** Resolve display names without changing stored keys, values or visibility. */
	public static function display_label( $key, $label = '' ) {
		if ( ! is_string( $key ) || '' === $key ) return $label;
		if ( '' !== trim( (string) $label ) && $label !== $key ) return $label;
		$plain = ltrim( $key, '_' );
		if ( 0 !== strpos( $plain, 'pandawoo_' ) ) return $label ?: $key;
		$names = array(
			'pandawoo_product_woocommerce_price' => __( 'WooCommerce price', 'pandawoo-basic' ),
			'pandawoo_name_price_minimum' => __( 'Minimum price', 'pandawoo-basic' ),
			'pandawoo_name_price_suggested' => __( 'Suggested price', 'pandawoo-basic' ),
			'pandawoo_name_price_maximum' => __( 'Maximum price', 'pandawoo-basic' ),
			'pandawoo_provider_name' => __( 'Provider – name', 'pandawoo-basic' ),
			'pandawoo_provider_company' => __( 'Provider – company', 'pandawoo-basic' ),
			'pandawoo_provider_website' => __( 'Provider – website', 'pandawoo-basic' ),
			'pandawoo_provider_biography' => __( 'Provider – description', 'pandawoo-basic' ),
			'pandawoo_provider_value' => __( 'Provider – product value', 'pandawoo-basic' ),
			'pandawoo_provider_handover' => __( 'Provider – handover', 'pandawoo-basic' ),
			'pandawoo_product_badges' => __( 'Product badges', 'pandawoo-basic' ),
			'pandawoo_customer_price' => __( 'Chosen amount', 'pandawoo-basic' ),
			'pandawoo_selected_products' => __( 'Selected products', 'pandawoo-basic' ),
			'pandawoo_bundle_parent_product' => __( 'Bundle parent product', 'pandawoo-basic' ),
		);
		$name = $names[ $plain ] ?? ucwords( str_replace( array( '_', '-' ), ' ', substr( $plain, 9 ) ) );
		return wp_strip_all_tags( apply_filters( 'pandawoo_field_label', $name, $key ) );
	}

	public static function register_labels( $args, $defaults, $type, $key ) {
		if ( 'post' === $type && 'product' === ( $args['object_subtype'] ?? '' ) && 0 === strpos( $key, 'pandawoo_' ) ) {
			$args['label'] = self::display_label( $key, $args['label'] ?? '' );
		}
		return $args;
	}

	public static function order_label( $label, $meta ) {
		$key = $meta->key ?? '';
		if ( ! is_string( $key ) || $label !== $key ) return $label;
		$registered = get_registered_meta_keys( 'post', 'product' );
		return self::display_label( $key, $registered[ $key ]['label'] ?? $label );
	}

	public static function cart_labels( $rows ) {
		foreach ( $rows as &$row ) {
			if ( isset( $row['key'] ) && is_string( $row['key'] ) ) {
				$row['key'] = self::order_label( $row['key'], (object) $row );
			}
		}
		return $rows;
	}

	private static function standard() {
		$fields = self::ORDER + array( 'billing_email'=>'Rechnung · E-Mail', 'item_name'=>'Artikel', 'item_quantity'=>'Menge', 'item_sku'=>'Artikelnummer' );
		foreach ( array( 'billing'=>'Rechnung', 'shipping'=>'Lieferung' ) as $prefix=>$label ) {
			foreach ( self::ADDRESS as $key=>$name ) $fields[$prefix.'_'.$key] = $label.' · '.$name;
		}
		return $fields;
	}

	private static function password_field( $key ) {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) return false;
		static $protected = null;
		if ( null === $protected ) {
			$protected = array();
			$fields = array();
			foreach ( acf_get_field_groups() as $group ) self::acf( $fields, acf_get_fields( $group ), '', $protected );
		}
		return isset( $protected[$key] );
	}

	private static function allowed( $source, $key ) {
		if ( ! isset( self::SOURCES[$source] ) || ! is_string( $key ) || ! preg_match( '~^[\pL\pN_.:/ -]{1,255}$~uD', $key ) ) return false;
		$flat = strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', $key ) );
		if ( ! $flat || preg_match( '/password|passwd|passwort|userpass|secret|token|key|nonce|auth|credential|session|cookie|salt|hash|license|licen[cs]e|lizenz|payment|stripe|paypal|card|credit|cvv|cvc|iban|bank|accountnumber|routingnumber|capabilities|userlevel|applicationpass|transaction|download|reset|private|security|webhook|password|customerip|useragent|adminemail|dashboard|metabox|userroles|apikey|accesscode|twofactor|recovery|backupcode|otpseed|2fa|pincode|accesspin|bearer|apikey|creditcard|bankkonto|passwordreset|securitycode|geheim|(^pin$)/', $flat ) ) return false;
		// Hidden metadata requires explicit registration by the owning integration.
		if ( self::password_field( $key ) ) return false;
		$checkout = 'order_meta' === $source && preg_match( '~^_wc_(billing|shipping|other)/~', $key );
		$public = '_' !== $key[0] && 'wp_' !== substr( $key, 0, 3 );
		return (bool) apply_filters( 'pandawoo_field_allowed', $checkout || $public, $source, $key );
	}

	private static function objects( $order, $source ) {
		if ( ! $order ) return;
		if ( 'order_meta' === $source ) { yield $order; return; }
		if ( 'user_meta' === $source ) {
			if ( $order->get_customer_id() ) yield (int) $order->get_customer_id();
			return;
		}
		foreach ( $order->get_items() as $item ) {
			if ( 'item_meta' === $source ) { yield $item; continue; }
			$id = 'variation_meta' === $source ? $item->get_variation_id() : $item->get_product_id();
			if ( $id && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $id );
				if ( $product ) yield $product;
			}
		}
	}

	private static function acf( &$keys, $fields, $prefix = '', &$protected = array() ) {
		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) ) continue;
			if ( ( $field['type'] ?? '' ) === 'password' ) $protected[$prefix.$field['name']] = true;
			if ( empty( $field['name'] ) || in_array( $field['type'], array( 'password','tab','message','accordion' ), true ) ) continue;
			$key = $prefix.$field['name'];
			if ( 'group' === $field['type'] ) {
				self::acf( $keys, $field['sub_fields'] ?? array(), $key.'_', $protected );
			} else $keys[$key] = 'ACF · '.wp_strip_all_tags( $field['label'] ).' ('.$key.')';
		}
	}

	public static function enqueue() {
		static $done = false;
		if ( $done || ! current_user_can( 'manage_woocommerce' ) ) return;
		$done = true;
		$catalog = array();
		foreach ( self::standard() as $key=>$label ) $catalog[] = array( 'code'=>'{wc:'.$key.'}', 'label'=>$label, 'category'=>'WooCommerce' );
		$orders = function_exists( 'wc_get_orders' ) ? wc_get_orders( array( 'limit'=>12, 'type'=>'shop_order', 'orderby'=>'date', 'order'=>'DESC' ) ) : array();
		$acf = array();
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			foreach ( acf_get_field_groups() as $group ) self::acf( $acf, acf_get_fields( $group ) );
		}
		foreach ( self::SOURCES as $source=>$category ) {
			$keys = 'item_meta' === $source ? array() : $acf;
			foreach ( $orders as $order ) {
				if ( ! current_user_can( 'edit_shop_order', $order->get_id() ) ) continue;
				$limit = 10;
				foreach ( self::objects( $order, $source ) as $object ) {
					if ( is_int( $object ) ) $names = array_keys( get_user_meta( $object ) );
					else {
						$names = array();
						foreach ( $object->get_meta_data() as $meta ) $names[] = $meta->key;
					}
					foreach ( $names as $key ) if ( ! isset( $keys[$key] ) ) $keys[$key] = $key;
					if ( ! --$limit ) break;
				}
			}
			$keys = apply_filters( 'pandawoo_field_catalog', $keys, $source );
			ksort( $keys );
			foreach ( $keys as $key=>$label ) {
				if ( self::allowed( $source, $key ) ) $catalog[] = array( 'code'=>'{'.$source.':'.$key.'}', 'label'=>$category.' · '.self::display_label( $key, $label ), 'category'=>$category );
			}
		}
		wp_enqueue_script( 'panda-rich-text', PANDAWOO_SHARED_URL.'assets/panda-rich-text.js', array(), PANDAWOO_BASIC_VERSION, true );
		wp_add_inline_script( 'panda-rich-text', 'window.PandaWooFields='.wp_json_encode( array( 'items'=>$catalog, 'sources'=>self::SOURCES ), JSON_HEX_TAG | JSON_HEX_AMP ).';', 'before' );
	}

	private static function scalar( $value ) {
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $key=>$part ) {
				if ( ! is_int( $key ) && ! self::allowed( 'order_meta', $key ) ) continue;
				if ( is_scalar( $part ) && '' !== (string) $part ) $parts[] = self::scalar( $part );
			}
			return implode( ', ', $parts );
		}
		if ( ! is_scalar( $value ) || is_serialized( (string) $value ) ) return '';
		$value = trim( wp_strip_all_tags( (string) $value ) );
		if ( preg_match( '/^(?:[\[{]|Bearer |sk_(?:live|test)_|eyJ[A-Za-z0-9_-]+\.)/i', $value ) ) return '';
		return $value;
	}

	private static function value( $order, $source, $key ) {
		if ( ! $order ) return '';
		if ( 'wc' === $source ) {
			if ( ! isset( self::standard()[$key] ) ) return '';
			if ( 0 !== strpos( $key, 'item_' ) ) {
				$method = 'get_'.$key;
				return is_callable( array( $order, $method ) ) ? self::scalar( $order->$method() ) : '';
			}
			$source = 'item_meta';
			$standard = true;
		}
		if ( ! self::allowed( $source, $key ) ) return '';
		$values = array();
		foreach ( self::objects( $order, $source ) as $object ) {
			if ( isset( $standard ) ) {
				if ( 'item_sku' === $key ) {
					$product = $object->get_product();
					$value = $product ? $product->get_sku() : '';
				} else $value = 'item_name' === $key ? $object->get_name() : $object->get_quantity();
			} else {
				$value = is_int( $object ) ? get_user_meta( $object, $key, true ) : $object->get_meta( $key, true );
				$value = apply_filters( 'pandawoo_field_value', $value, $source, $key, $object, $order );
			}
			$value = self::scalar( $value );
			if ( '' !== $value ) $values[] = $value;
		}
		return implode( ', ', $values );
	}

	/** Resolve only template tokens. Values cannot introduce more tokens or shortcodes. */
	public static function render( $template, $order, $html = false, $legacy = null ) {
		if ( ! preg_match( self::PATTERN, $template ) ) return $legacy ? $legacy( $template ) : $template;
		$map = array();
		$prefix = 'PW'.wp_generate_password( 16, false, false );
		$empty = $prefix.'EMPTY';
		$masked = preg_replace_callback( self::PATTERN, static function ( $m ) use ( &$map, $prefix, $empty, $order, $html ) {
			$value = self::value( $order, $m[1], $m[2] );
			if ( '' === $value ) return $empty;
			$id = $prefix.count( $map ).'X';
			$map[$id] = $html ? esc_attr( $value ) : $value;
			return $id;
		}, $template );
		$sep = '[ \t]*(?:[|,;·–—/]| - )[ \t]*';
		$masked = preg_replace( '~(?:'.$sep.')?'.$empty.'~u', '', preg_replace( '~'.$empty.$sep.'~u', '', $masked ) );
		if ( $legacy ) $masked = $legacy( $masked );
		return strtr( $masked, $map );
	}
}
