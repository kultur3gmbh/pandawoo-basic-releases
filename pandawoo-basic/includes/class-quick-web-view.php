<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Quick_Web_View {
	public static function render() {
		echo '<div class="pwq pwq-app">';
		$shop = Mobile_Access::shop();
		echo '<div class="pwq-topbar"><div class="pwq-shop-identity"><img class="pwq-shop-logo" src="' . esc_url( Quick_Web_App::logo() ) . '" alt=""><div class="pwq-brand"><strong>PandaWoo Quick</strong><small class="pwq-active-shop">' . esc_html( $shop['name'] ?? $shop['url'] ) . '</small></div></div>';
		echo '<div class="pwq-topbar-actions">' . '<button type="button" class="pwq-button pwq-install-app" aria-expanded="false" hidden>' . esc_html__( 'Install app', 'pandawoo-quick' ) . '</button>' . '<button type="button" class="pwq-button pwq-new">+ ' . esc_html__( 'New product', 'pandawoo-quick' ) . '</button>' . '<button type="button" class="pwq-disconnect">' . esc_html__( 'Disconnect shop', 'pandawoo-quick' ) . '</button>' . '<img class="pwq-header-mascot" src="' . esc_url( Quick_Web_App::assets() . 'pandawoo-quick-header-96.png' ) . '" alt="PandaWoo Quick"></div></div>';
		echo '<div class="pwq-install-fallback" role="status" hidden><strong>' . esc_html__( 'Open the browser menu', 'pandawoo-quick' ) . '</strong><span>' . esc_html__( 'Open the browser menu on your phone and choose “Add to Home Screen” or “Install app”.', 'pandawoo-quick' ) . '</span></div>';
		echo '<main class="pwq-main"><section class="pwq-list-view"><div class="pwq-list-tools"><label><span class="screen-reader-text">' . esc_html__( 'Search products', 'pandawoo-quick' ) . '</span><input class="pwq-product-search" type="search" placeholder="' . esc_attr__( 'Search products…', 'pandawoo-quick' ) . '"></label><select class="pwq-status-filter" aria-label="' . esc_attr__( 'Filter by status', 'pandawoo-quick' ) . '"><option value="">' . esc_html__( 'All statuses', 'pandawoo-quick' ) . '</option><option value="publish">' . esc_html__( 'Published', 'pandawoo-quick' ) . '</option><option value="draft">' . esc_html__( 'Drafts', 'pandawoo-quick' ) . '</option><option value="future">' . esc_html__( 'Scheduled', 'pandawoo-quick' ) . '</option></select></div><p class="pwq-list-message" aria-live="polite"></p><div class="pwq-product-list"></div><button type="button" class="pwq-button pwq-more" hidden>' . esc_html__( 'Load more', 'pandawoo-quick' ) . '</button></section>';
		self::editor();
		echo '</main></div>';
	}

	private static function editor() {
		$categories = self::taxonomy_choices( 'product_cat' );
		$brands = taxonomy_exists( 'product_brand' ) ? self::taxonomy_choices( 'product_brand' ) : array();
		$min = ( new \DateTimeImmutable( '+5 minutes', wp_timezone() ) )->format( 'Y-m-d\TH:i' );
		echo '<section class="pwq-editor-view" hidden><button type="button" class="pwq-back">← ' . esc_html__( 'Products', 'pandawoo-quick' ) . '</button><h2 class="pwq-editor-title">' . esc_html__( 'New product', 'pandawoo-quick' ) . '</h2><form class="pwq-form" enctype="multipart/form-data"><input type="hidden" name="product_id" value="0"><input type="hidden" name="request_id">';
		echo '<section class="pwq-card"><h2>1. ' . esc_html__( 'Photos', 'pandawoo-quick' ) . '</h2><label class="pwq-dropzone"><strong>' . esc_html__( 'Take or select photos', 'pandawoo-quick' ) . '</strong><small>' . esc_html__( 'JPEG, PNG or WebP; up to 12 photos.', 'pandawoo-quick' ) . '</small><input class="pwq-images" type="file" accept="image/jpeg,image/png,image/webp" multiple></label><p class="pwq-photo-summary" aria-live="polite"></p><div class="pwq-photo-list"></div></section>';
		echo '<section class="pwq-card"><h2>2. ' . esc_html__( 'Product', 'pandawoo-quick' ) . '</h2>';
		echo '<div class="pwq-fields">';
		echo '<label class="wide"><span>' . esc_html__( 'Product name', 'pandawoo-quick' ) . '</span><input name="product_name" type="text" maxlength="190" required></label>';
		echo '<label><span>' . esc_html__( 'Search category', 'pandawoo-quick' ) . '</span><input class="pwq-category-search" type="search" autocomplete="off"></label>';
		echo '<label><span>' . esc_html__( 'Category', 'pandawoo-quick' ) . '</span><select class="pwq-category" name="category_id" required><option value="">' . esc_html__( 'Please select', 'pandawoo-quick' ) . '</option>';
		foreach ( $categories as $category ) echo '<option value="' . esc_attr( $category['id'] ) . '">' . esc_html( $category['label'] ) . '</option>';
		echo '</select></label>';
		if ( taxonomy_exists( 'product_brand' ) ) {
			echo '<label><span>' . esc_html__( 'Brand', 'pandawoo-quick' ) . '</span><select class="pwq-brand" name="brand_id"><option value="">' . esc_html__( 'No brand', 'pandawoo-quick' ) . '</option>';
			foreach ( $brands as $brand ) echo '<option value="' . esc_attr( $brand['id'] ) . '">' . esc_html( $brand['label'] ) . '</option>';
			echo '</select></label>';
		}
		echo '<label><span>' . esc_html__( 'Regular price', 'pandawoo-quick' ) . '</span><div class="pwq-price"><input name="regular_price" type="number" min="0" step="0.01" inputmode="decimal" required><b>' . esc_html( get_woocommerce_currency_symbol() ) . '</b></div></label>';
		echo '<label><span>' . esc_html__( 'Availability', 'pandawoo-quick' ) . '</span><select class="pwq-stock-mode" name="stock_mode"><option value="instock">' . esc_html__( 'Available', 'pandawoo-quick' ) . '</option><option value="outofstock">' . esc_html__( 'Not available', 'pandawoo-quick' ) . '</option><option value="onbackorder">' . esc_html__( 'On backorder', 'woocommerce' ) . '</option><option value="managed">' . esc_html__( 'Manage stock quantity', 'pandawoo-quick' ) . '</option></select></label>';
		echo '<label class="pwq-stock-quantity" hidden><span>' . esc_html__( 'Stock quantity', 'pandawoo-quick' ) . '</span><input name="stock_quantity" type="number" min="0" step="1" inputmode="numeric" value="0"></label>';
		echo '<label class="wide"><span>' . esc_html__( 'Short description', 'pandawoo-quick' ) . '</span><textarea name="short_description" rows="3"></textarea></label>';
		echo '<div class="wide pwq-rich-field"><span>' . esc_html__( 'Detailed description', 'pandawoo-quick' ) . '</span><input type="hidden" name="description"><input type="hidden" name="preserve_description" value="0"><p class="pwq-builder-warning" hidden>' . esc_html__( 'This description was created with a page builder. PandaWoo Quick displays it but leaves the original builder content unchanged.', 'pandawoo-quick' ) . '</p>';
		echo '<div class="pwq-rich-toolbar" role="toolbar" aria-label="' . esc_attr__( 'Description formatting', 'pandawoo-quick' ) . '"><button type="button" data-rich-command="bold"><strong>B</strong></button><button type="button" data-rich-command="italic"><em>I</em></button><button type="button" data-rich-command="insertUnorderedList">• ' . esc_html__( 'List', 'pandawoo-quick' ) . '</button><button type="button" data-rich-command="createLink">🔗</button></div><div class="pwq-rich-editor" contenteditable="true" role="textbox" aria-multiline="true"></div></div></div></section>';
		echo '<section class="pwq-card"><h2>3. ' . esc_html__( 'Publication', 'pandawoo-quick' ) . '</h2>';
		echo '<div class="pwq-modes"><label><input type="radio" name="publish_mode" value="publish" checked><strong>' . esc_html__( 'Publish now', 'pandawoo-quick' ) . '</strong></label><label><input type="radio" name="publish_mode" value="future"><strong>' . esc_html__( 'Schedule', 'pandawoo-quick' ) . '</strong></label><label><input type="radio" name="publish_mode" value="draft"><strong>' . esc_html__( 'Save as draft', 'pandawoo-quick' ) . '</strong></label><label><input type="radio" name="publish_mode" value="pending"><strong>' . esc_html__( 'Pending review', 'woocommerce' ) . '</strong></label><label><input type="radio" name="publish_mode" value="private"><strong>' . esc_html__( 'Private', 'woocommerce' ) . '</strong></label></div>';
		echo '<label class="pwq-schedule" hidden><span>' . esc_html__( 'Publication date and time', 'pandawoo-quick' ) . '</span><input type="datetime-local" name="publish_at" min="' . esc_attr( $min ) . '"></label></section>';
		echo '<div class="pwq-submit"><div class="pwq-submit-actions"><button class="pwq-button primary" type="submit">' . esc_html__( 'Save product', 'pandawoo-quick' ) . '</button><button class="pwq-button danger pwq-delete-product" type="button" hidden>' . esc_html__( 'Move to trash', 'pandawoo-basic' ) . '</button></div><p class="pwq-message" aria-live="polite"></p></div></form></section>';
	}

	private static function taxonomy_choices( $taxonomy ) {
		$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ) );
		if ( is_wp_error( $terms ) ) return array();
		$by_parent = array();
		foreach ( $terms as $term ) $by_parent[ absint( $term->parent ) ][] = $term;
		$choices = array();
		$append = function ( $parent, $path = array() ) use ( &$append, &$choices, $by_parent ) {
			foreach ( $by_parent[ $parent ] ?? array() as $term ) {
				$current_path = array_merge( $path, array( $term->name ) );
				$choices[] = array( 'id' => absint( $term->term_id ), 'label' => implode( ' › ', $current_path ), 'depth' => count( $path ) );
				$append( absint( $term->term_id ), $current_path );
			}
		};
		$append( 0 );
		return $choices;
	}
}
