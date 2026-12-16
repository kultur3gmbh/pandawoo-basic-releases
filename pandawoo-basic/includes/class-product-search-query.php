<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Product_Search_Query {
	public static function register() {
		add_filter( 'posts_search', array( __CLASS__, 'match_terms' ), 10, 2 );
		add_filter( 'posts_where', array( __CLASS__, 'match_prices_and_stock' ), 10, 2 );
	}

	public static function criteria( $input, $settings ) {
		$read = static function ( $key ) use ( $input ) {
			return is_scalar( $input[ $key ] ?? null ) ? trim( sanitize_text_field( (string) $input[ $key ] ) ) : '';
		};
		$term = wp_html_excerpt( $read( 'term' ), 120 );
		$categories = $settings['filter_category'] ? $read( 'category' ) : '';
		$min_price = $settings['filter_price'] ? self::price( $read( 'min_price' ) ) : '';
		$max_price = $settings['filter_price'] ? self::price( $read( 'max_price' ) ) : '';

		return array(
			'term' => $term,
			'category' => ctype_digit( $categories ) ? (int) $categories : 0,
			'min_price' => $min_price,
			'max_price' => $max_price,
			'in_stock' => $settings['filter_stock'] && '1' === $read( 'in_stock' ) ? 1 : 0,
		);
	}

	private static function price( $value ) {
		$value = str_replace( ',', '.', $value );
		return preg_match( '/\A\d{1,12}(?:\.\d{1,6})?\z/', $value ) ? $value : '';
	}

	public static function find( $criteria, $scope, $per_page, $page = 1, $count = true ) {
		$exclude = wc_get_product_visibility_term_ids();
		$hidden = array( $exclude['exclude-from-search'] ?? 0 );
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$hidden[] = $exclude['outofstock'] ?? 0;
		}
		$tax = array(
			'relation' => 'AND',
			array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => array_filter( $hidden ), 'operator' => 'NOT IN' ),
		);

		$categories = array_unique( array_filter( array( $scope, $criteria['category'] ) ) );
		foreach ( $categories as $id ) {
			if ( $id < 1 || ! term_exists( $id, 'product_cat' ) ) {
				return new \WP_Query( array( 'post_type' => 'product', 'post__in' => array( 0 ), 'no_found_rows' => true ) );
			}
			$tax[] = array( 'taxonomy' => 'product_cat', 'terms' => array( $id ), 'include_children' => true );
		}
		$terms = preg_split( '/\s+/u', $criteria['term'], 9, PREG_SPLIT_NO_EMPTY ) ?: array();

		// Read WooCommerce's standard lookup data. No custom fields or secondary index.
		return new \WP_Query( array(
			'post_type' => 'product',
			'post_status' => 'publish',
			'has_password' => false,
			'ignore_sticky_posts' => true,
			's' => $criteria['term'],
			'paged' => $page,
			'posts_per_page' => $per_page,
			'no_found_rows' => ! $count,
			'tax_query' => $tax,
			'pwb_search_terms' => $terms,
			'pwb_search_criteria' => $criteria,
		) );
	}

	public static function match_terms( $search, $query ) {
		$terms = $query->get( 'pwb_search_terms' );
		if ( ! $terms ) {
			return $search;
		}

		global $wpdb;
		$lookup = $wpdb->wc_product_meta_lookup;
		$posts = $wpdb->posts;
		$clauses = array();
		foreach ( $terms as $term ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			$clauses[] = $wpdb->prepare(
				"({$posts}.post_title LIKE %s OR {$posts}.post_excerpt LIKE %s OR {$posts}.post_content LIKE %s
				OR EXISTS (
					SELECT 1 FROM {$lookup} AS pwb_sku INNER JOIN {$posts} AS pwb_post ON pwb_post.ID = pwb_sku.product_id
					WHERE (pwb_post.ID = {$posts}.ID OR (pwb_post.post_parent = {$posts}.ID AND pwb_post.post_type = 'product_variation'))
						AND pwb_post.post_status = 'publish' AND pwb_sku.sku LIKE %s
				)
				OR EXISTS (
					SELECT 1 FROM {$wpdb->term_relationships} AS pwb_rel
					INNER JOIN {$wpdb->term_taxonomy} AS pwb_tax ON pwb_tax.term_taxonomy_id = pwb_rel.term_taxonomy_id
					INNER JOIN {$wpdb->terms} AS pwb_term ON pwb_term.term_id = pwb_tax.term_id
					WHERE pwb_rel.object_id = {$posts}.ID AND pwb_tax.taxonomy IN ('product_cat', 'product_tag') AND pwb_term.name LIKE %s
				))",
				$like, $like, $like, $like, $like
			);
		}
		return ' AND (' . implode( ' AND ', $clauses ) . ')';
	}

	public static function match_prices_and_stock( $where, $query ) {
		$c = $query->get( 'pwb_search_criteria' );
		if ( ! $c ) {
			return $where;
		}
		global $wpdb;
		$clauses = array();
		if ( '' !== $c['min_price'] ) {
			$clauses[] = $wpdb->prepare( 'pwb_lookup.max_price >= %f', (float) $c['min_price'] );
		}
		if ( '' !== $c['max_price'] ) {
			$clauses[] = $wpdb->prepare( 'pwb_lookup.min_price <= %f', (float) $c['max_price'] );
		}
		if ( $c['in_stock'] ) {
			$clauses[] = "pwb_lookup.stock_status = 'instock'";
		}
		if ( ! $clauses ) {
			return $where;
		}
		return $where . " AND EXISTS (
			SELECT 1 FROM {$wpdb->wc_product_meta_lookup} AS pwb_lookup
			WHERE pwb_lookup.product_id = {$wpdb->posts}.ID AND " . implode( ' AND ', $clauses ) . ' )';
	}
}
