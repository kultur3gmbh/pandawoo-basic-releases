<?php

use PandaWoo\Basic\Editions;

defined( 'ABSPATH' ) || exit;

function pandawoo_suite_load_module( $module ) {
	return Editions::load( $module );
}

function pandawoo_suite_entitled() {
	return Editions::supports_license();
}

function pandawoo_suite_send_system_email( $to, $subject, $content, $headers = array(), $attachments = array() ) {
	$headers = is_array( $headers ) ? $headers : array( $headers );
	$html = preg_match( '/<[^>]+>/', (string) $content ) ? wp_kses_post( $content ) : wpautop( esc_html( $content ) );
	if ( is_callable( array( 'ContactPanda_System_Emails', 'send' ) ) ) {
		return (bool) ContactPanda_System_Emails::send( $to, $subject, $html, $headers, $attachments );
	}
	if ( Editions::load( 'email-designer' ) ) {
		return (bool) PandaWoo_Pro_Email_Designer::send_system( $to, $subject, $html, $headers, $attachments );
	}
	$headers[] = 'Content-Type: text/html; charset=UTF-8';
	return wp_mail( $to, $subject, $html, array_values( array_unique( $headers ) ), $attachments );
}

if ( ! function_exists( 'pandawoo_pro_subscriptions_available' ) ) {
	function pandawoo_pro_subscriptions_available() {
		return \PandaWoo\Basic\Editions::load( 'subscriptions' );
	}
}
