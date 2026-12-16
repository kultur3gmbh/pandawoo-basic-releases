<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Mobile_Access {
	const COOKIE = 'pandawoo_basic_mobile';
	const PAIR = 'pandawoo_basic_pair_';
	const SESSION = 'pandawoo_basic_session_';
	const EXPIRE = 'pandawoo_basic_expire_mobile_option';

	public static function register() {
		add_action( self::EXPIRE, array( __CLASS__, 'expire' ) );
	}

	public static function shop() {
		$url = untrailingslashit( home_url( '/' ) );
		return array( 'id' => hash( 'sha256', $url ), 'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 'url' => $url );
	}

	public static function can_use( $user ) {
		return $user instanceof \WP_User && $user->exists() && user_can( $user, 'edit_products' ) && user_can( $user, 'upload_files' );
	}

	public static function issue( $channel ) {
		if ( ! self::can_use( wp_get_current_user() ) || ! is_ssl() ) {
			return self::error( 'pairing_unavailable', __( 'Pairing requires HTTPS and permission to edit products and upload images.', 'pandawoo-basic' ), 403 );
		}
		$code = wp_generate_password( 48, false, false );
		$key = self::PAIR . hash( 'sha256', $code );
		$expires = time() + 10 * MINUTE_IN_SECONDS;
		$record = array( 'user' => get_current_user_id(), 'shop' => self::shop()['id'], 'channel' => $channel, 'expires' => $expires );
		if ( ! add_option( $key, $record, '', false ) ) {
			return self::error( 'pairing_storage', __( 'The pairing code could not be saved.', 'pandawoo-basic' ), 503 );
		}
		wp_schedule_single_event( $expires, self::EXPIRE, array( $key ) );
		return $code;
	}

	public static function redeem( $code, $channel ) {
		if ( ! is_ssl() || ! is_string( $code ) || ! preg_match( '/\A[A-Za-z0-9]{48}\z/', $code ) ) {
			return self::error( 'invalid_code', __( 'The pairing code or HTTPS connection is invalid.', 'pandawoo-basic' ), 400 );
		}
		$key = self::PAIR . hash( 'sha256', $code );
		$record = get_option( $key );
		if ( ! is_array( $record ) || $record['expires'] <= time() || $record['channel'] !== $channel || $record['shop'] !== self::shop()['id'] || ! delete_option( $key ) ) {
			return self::error( 'expired_code', __( 'This pairing code has expired or has already been used.', 'pandawoo-basic' ), 410 );
		}
		if ( ! self::can_use( get_user_by( 'id', $record['user'] ) ) ) {
			return self::error( 'forbidden', __( 'The user no longer has permission to use PandaWoo Quick.', 'pandawoo-basic' ), 403 );
		}
		$token = wp_generate_password( 64, false, false );
		$record['expires'] = time() + ( 'web' === $channel ? 90 : 7 ) * DAY_IN_SECONDS;
		$record['csrf'] = wp_generate_password( 48, false, false );
		$key = self::SESSION . hash( 'sha256', $token );
		if ( ! add_option( $key, $record, '', false ) ) {
			return self::error( 'session_storage', __( 'The session could not be saved. Generate a new pairing code.', 'pandawoo-basic' ), 503 );
		}
		wp_schedule_single_event( $record['expires'], self::EXPIRE, array( $key ) );
		return array( 'token' => $token, 'expires' => $record['expires'] );
	}

	public static function session( $token, $channel ) {
		if ( ! is_ssl() || ! is_string( $token ) || ! preg_match( '/\A[A-Za-z0-9]{64}\z/', $token ) ) {
			return null;
		}
		$key = self::SESSION . hash( 'sha256', $token );
		$record = get_option( $key );
		if ( ! is_array( $record ) || $record['channel'] !== $channel || $record['shop'] !== self::shop()['id'] || $record['expires'] <= time() || ! self::can_use( get_user_by( 'id', $record['user'] ) ) ) {
			return null;
		}
		$record['key'] = $key;
		return $record;
	}

	public static function browser_session() {
		$cookie = $_COOKIE[ self::COOKIE ] ?? null;
		return self::session( is_string( $cookie ) ? wp_unslash( $cookie ) : null, 'web' );
	}

	public static function browser_cookie( $value, $expires ) {
		setcookie( self::COOKIE, $value, array( 'expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ) );
	}

	public static function expire( $key ) {
		if ( is_string( $key ) && preg_match( '/\Apandawoo_basic_(pair|session)_[a-f0-9]{64}\z/', $key ) ) {
			$record = get_option( $key );
			if ( is_array( $record ) && $record['expires'] <= time() ) {
				delete_option( $key );
			}
		}
	}

	public static function error( $code, $message, $status ) {
		return new \WP_Error( 'pandawoo_' . $code, $message, array( 'status' => $status ) );
	}
}
