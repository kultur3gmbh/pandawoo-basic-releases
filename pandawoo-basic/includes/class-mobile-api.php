<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Mobile_API {
	const API = 'pandawoo/v1';
	const IPHONE_COMPAT = 'pandawoo-quick-app-test/v1';

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_cache' ), 10, 3 );
	}

	public static function native_endpoint() {
		return untrailingslashit( rest_url( self::IPHONE_COMPAT ) );
	}

	public static function routes() {
		self::native_routes( self::API );
		if ( ! class_exists( '\PandaWoo_Quick_IPhone_Test', false ) ) {
			self::native_routes( self::IPHONE_COMPAT );
		}
		register_rest_route( self::API, '/web/(?P<operation>list|get|save|delete|disconnect)', array(
			'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'authorize_web' ), 'callback' => array( __CLASS__, 'web' ),
		) );
	}

	private static function native_routes( $namespace ) {
		register_rest_route( $namespace, '/pair', array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'require_shop' ), 'callback' => array( __CLASS__, 'pair' ) ) );
		register_rest_route( $namespace, '/drafts', array(
			array( 'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'authorize_native' ), 'callback' => array( Mobile_Products::class, 'catalog' ) ),
			array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'authorize_native' ), 'callback' => array( __CLASS__, 'save_draft' ) ),
		) );
		register_rest_route( $namespace, '/disconnect', array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'authorize_native' ), 'callback' => array( __CLASS__, 'disconnect_native' ) ) );
	}

	public static function no_cache( $response, $server, $request ) {
		$route = $request->get_route();
		if ( 0 === strpos( $route, '/' . self::API . '/' ) || ( ! class_exists( '\PandaWoo_Quick_IPhone_Test', false ) && 0 === strpos( $route, '/' . self::IPHONE_COMPAT . '/' ) ) ) {
			$response->header( 'Cache-Control', 'private, no-store' );
		}
		return $response;
	}

	public static function require_shop( $request ) {
		if ( ! is_ssl() || ! hash_equals( Mobile_Access::shop()['id'], (string) $request->get_header( 'x-pandawoo-shop' ) ) ) {
			return Mobile_Access::error( 'wrong_shop', __( 'Use an HTTPS connection to the paired shop.', 'pandawoo-basic' ), 403 );
		}
		return true;
	}

	public static function pair( $request ) {
		$session = Mobile_Access::redeem( $request->get_param( 'code' ), 'native' );
		return is_wp_error( $session ) ? $session : array( 'shop' => Mobile_Access::shop(), 'token' => $session['token'] );
	}

	private static function native_session( $request ) {
		$authorization = (string) $request->get_header( 'authorization' );
		return preg_match( '/\ABearer ([A-Za-z0-9]{64})\z/i', $authorization, $matches ) ? Mobile_Access::session( $matches[1], 'native' ) : null;
	}

	public static function authorize_native( $request ) {
		$shop = self::require_shop( $request );
		if ( is_wp_error( $shop ) ) {
			return $shop;
		}
		return self::authorize_session( self::native_session( $request ) );
	}

	public static function authorize_web( $request ) {
		$session = Mobile_Access::browser_session();
		if ( $session && ! hash_equals( $session['csrf'], (string) $request->get_header( 'x-pandawoo-csrf' ) ) ) {
			return Mobile_Access::error( 'invalid_csrf', __( 'The app session could not be verified.', 'pandawoo-basic' ), 403 );
		}
		return self::authorize_session( $session );
	}

	private static function authorize_session( $session ) {
		if ( ! $session ) {
			return Mobile_Access::error( 'session_expired', __( 'The session has expired. Pair your device again.', 'pandawoo-basic' ), 401 );
		}
		wp_set_current_user( $session['user'] );
		return true;
	}

	public static function save_draft( $request ) {
		$input = $request->get_json_params();
		if ( ! is_array( $input ) || ( array_key_exists( 'productId', $input ) && null !== $input['productId'] && ( ! is_int( $input['productId'] ) || $input['productId'] < 1 ) ) ) {
			return Mobile_Access::error( 'invalid_draft', __( 'The draft data is invalid.', 'pandawoo-basic' ), 400 );
		}
		$product = Mobile_Products::save( $input, 'native' );
		return is_wp_error( $product ) ? $product : array( 'shopId' => Mobile_Access::shop()['id'], 'draft' => Mobile_Products::native_data( $product ) );
	}

	public static function disconnect_native( $request ) {
		$session = self::native_session( $request );
		if ( $session ) {
			delete_option( $session['key'] );
		}
		return array( 'shopId' => Mobile_Access::shop()['id'] );
	}

	public static function web( $request ) {
		$result = self::web_operation( $request );
		return is_wp_error( $result ) ? $result : array( 'success' => true, 'data' => $result );
	}

	private static function web_operation( $request ) {
		$operation = $request->get_url_params()['operation'];
		$input = $request->get_body_params();
		$id = absint( $input['product_id'] ?? 0 );
		switch ( $operation ) {
			case 'list':
				return Mobile_Products::list( max( 1, absint( $input['page'] ?? 1 ) ), sanitize_text_field( $input['search'] ?? '' ), sanitize_key( $input['status'] ?? '' ) );
			case 'get':
				$product = Mobile_Products::get( $id );
				return is_wp_error( $product ) ? $product : array( 'shop' => Mobile_Access::shop(), 'product' => Mobile_Products::web_data( $product ) );
			case 'save':
				$product = Mobile_Products::save( self::web_input( $id, $input, $request->get_file_params() ), 'web' );
				return is_wp_error( $product ) ? $product : array( 'shop' => Mobile_Access::shop(), 'product' => Mobile_Products::web_data( $product ), 'message' => __( 'The product has been saved.', 'pandawoo-basic' ) );
			case 'delete':
				if ( '1' !== ( $input['confirmed'] ?? null ) ) {
					return Mobile_Access::error( 'confirmation_required', __( 'Confirm that the product should be moved to the trash.', 'pandawoo-basic' ), 400 );
				}
				$product = Mobile_Products::get( $id );
				if ( is_wp_error( $product ) || ! current_user_can( 'delete_post', $id ) ) {
					return Mobile_Access::error( 'product_unavailable', __( 'Product not found or not editable.', 'pandawoo-basic' ), 404 );
				}
				if ( ! EMPTY_TRASH_DAYS || ! wp_trash_post( $id ) ) {
					return Mobile_Access::error( 'trash_unavailable', __( 'The product could not be moved to the trash. Use the WooCommerce administration.', 'pandawoo-basic' ), 409 );
				}
				return array( 'message' => __( 'The product was moved to the trash.', 'pandawoo-basic' ) );
			case 'disconnect':
				$session = Mobile_Access::browser_session();
				if ( $session ) {
					delete_option( $session['key'] );
				}
				Mobile_Access::browser_cookie( '', time() - HOUR_IN_SECONDS );
				return array( 'message' => __( 'The shop has been disconnected.', 'pandawoo-basic' ) );
		}
		return array();
	}

	private static function web_input( $id, $input, $file_params ) {
		$uploads = $file_params['new_images'] ?? array();
		$files = array();
		foreach ( (array) ( $uploads['name'] ?? array() ) as $index => $name ) {
			if ( is_string( $name ) && preg_match( '/\Ap[0-9]+\z/', (string) $index ) && isset( $uploads['tmp_name'][ $index ], $uploads['error'][ $index ] ) && is_string( $uploads['tmp_name'][ $index ] ) ) {
				$files[ $index ] = array( 'name' => sanitize_file_name( $name ), 'tmp_name' => $uploads['tmp_name'][ $index ], 'error' => (int) $uploads['error'][ $index ],
					'size' => (int) ( $uploads['size'][ $index ] ?? 0 ), 'type' => (string) ( $uploads['type'][ $index ] ?? '' ) );
			}
		}
		$clean = array( 'productId' => $id, 'requestId' => $input['request_id'] ?? '', 'name' => $input['product_name'] ?? '', 'price' => $input['regular_price'] ?? '',
			'category' => absint( $input['category_id'] ?? 0 ), 'status' => sanitize_key( $input['publish_mode'] ?? 'draft' ), 'publishAt' => $input['publish_at'] ?? '',
			'stockMode' => sanitize_key( $input['stock_mode'] ?? '' ), 'stockQuantity' => absint( $input['stock_quantity'] ?? 0 ), 'files' => $files,
			'imageOrder' => array_map( 'sanitize_text_field', (array) ( $input['image_order'] ?? array() ) ) );
		if ( isset( $input['brand_id'] ) ) {
			$clean['brand'] = absint( $input['brand_id'] );
		}
		if ( isset( $input['short_description'] ) ) {
			$clean['shortDescription'] = $input['short_description'];
		}
		if ( isset( $input['description'] ) && '1' !== ( $input['preserve_description'] ?? '' ) ) {
			$clean['description'] = $input['description'];
		}
		return $clean;
	}
}
