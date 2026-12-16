<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Mobile_Products {
	const REQUEST_ID = '_pandawoo_basic_mobile_request';
	const OLD_REQUEST_ID = '_pandawoo_iphone_test_request';
	const DRAFT_OWNER = '_pandawoo_basic_mobile_owner';
	const MAX_IMAGES = 12;

	public static function get( $id ) {
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product || ! $product->is_type( 'simple' ) || ! current_user_can( 'edit_post', $id ) || in_array( $product->get_status(), array( 'trash', 'auto-draft' ), true ) ) {
			return Mobile_Access::error( 'product_unavailable', __( 'Product not found or not editable.', 'pandawoo-basic' ), 404 );
		}
		return $product;
	}

	public static function list( $page, $search, $status ) {
		$statuses = array( 'publish', 'draft', 'future', 'pending', 'private' );
		$statuses = in_array( $status, $statuses, true ) ? array( $status ) : $statuses;
		$type = get_post_type_object( 'product' );
		$args = array( 'post_type' => 'product', 'post_status' => $statuses, 'posts_per_page' => 20, 'paged' => $page, 's' => $search,
			'fields' => 'ids', 'tax_query' => array( array( 'taxonomy' => 'product_type', 'field' => 'slug', 'terms' => array( 'simple' ) ) ) );
		if ( ! current_user_can( $type->cap->edit_others_posts ) ) {
			$args['author'] = get_current_user_id();
		}
		$query = new \WP_Query( $args );
		$products = array();
		foreach ( $query->posts as $id ) {
			$product = self::get( $id );
			if ( ! is_wp_error( $product ) ) {
				$products[] = self::web_data( $product, false );
			}
		}
		return array( 'shop' => Mobile_Access::shop(), 'products' => $products, 'page' => $page, 'pages' => (int) $query->max_num_pages );
	}

	private static function draft_ids( $marker = '', $limit = 50 ) {
		$markers = array( 'relation' => 'OR' );
		foreach ( array( self::REQUEST_ID, self::OLD_REQUEST_ID ) as $key ) {
			$markers[] = $marker ? array( 'key' => $key, 'value' => $marker ) : array( 'key' => $key, 'compare' => 'EXISTS' );
		}
		return get_posts( array( 'post_type' => 'product', 'post_status' => 'draft', 'author' => get_current_user_id(), 'fields' => 'ids', 'posts_per_page' => $limit, 'orderby' => 'modified', 'meta_query' => $markers ) );
	}

	private static function is_app_draft( $product ) {
		$id = $product->get_id();
		return 'draft' === $product->get_status() && get_current_user_id() === (int) get_post_field( 'post_author', $id ) &&
			( $product->get_meta( self::OLD_REQUEST_ID ) || get_current_user_id() === (int) $product->get_meta( self::DRAFT_OWNER ) );
	}

	public static function catalog() {
		$categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $categories ) ) {
			return $categories;
		}
		$drafts = array();
		foreach ( self::draft_ids() as $id ) {
			$product = self::get( $id );
			if ( ! is_wp_error( $product ) && self::is_app_draft( $product ) ) {
				$drafts[] = self::native_data( $product );
			}
		}
		return array( 'shopId' => Mobile_Access::shop()['id'], 'currency' => get_woocommerce_currency(), 'drafts' => $drafts, 'supportsDescriptions' => true,
			'categories' => array_values( array_map( static function ( $term ) { return array( 'id' => (int) $term->term_id, 'name' => $term->name ); }, $categories ) ) );
	}

	public static function native_data( $product ) {
		$plain_text = static function ( $html ) {
			$html = preg_replace( '#<br\s*/?>|</(?:p|div|li)>#i', "\n", $html );
			return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		};
		return array( 'id' => $product->get_id(), 'name' => $product->get_name( 'edit' ), 'price' => (string) $product->get_regular_price( 'edit' ),
			'category' => (int) ( $product->get_category_ids()[0] ?? 0 ), 'hasPhoto' => (bool) $product->get_image_id(),
			'shortDescription' => $plain_text( $product->get_short_description( 'edit' ) ), 'description' => $plain_text( $product->get_description( 'edit' ) ) );
	}

	public static function web_data( $product, $detail = true ) {
		$id = $product->get_id();
		$images = array();
		$image_ids = $detail ? array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) : array( $product->get_image_id() );
		foreach ( array_filter( $image_ids ) as $image_id ) {
			$url = wp_get_attachment_image_url( $image_id, 'medium' );
			if ( $url ) {
				$images[] = array( 'id' => (int) $image_id, 'url' => $url );
			}
		}
		$data = array( 'id' => $id, 'name' => $product->get_name( 'edit' ), 'price' => $product->get_regular_price( 'edit' ), 'status' => $product->get_status(), 'images' => $images );
		if ( ! $detail ) {
			return $data;
		}
		$brands = taxonomy_exists( 'product_brand' ) ? wp_get_object_terms( $id, 'product_brand', array( 'fields' => 'ids' ) ) : array();
		$description = $product->get_description( 'edit' );
		return $data + array( 'shortDescription' => $product->get_short_description( 'edit' ), 'description' => wp_kses_post( $description ),
			'descriptionProtected' => self::builder_content( $id, $description ), 'categoryId' => (string) ( $product->get_category_ids()[0] ?? '' ),
			'brandId' => is_array( $brands ) ? (string) ( $brands[0] ?? '' ) : '', 'publishAt' => 'future' === $data['status'] ? mysql2date( 'Y-m-d\TH:i', get_post_field( 'post_date', $id ), false ) : '',
			'stockMode' => $product->get_manage_stock() ? 'managed' : $product->get_stock_status(), 'stockQuantity' => max( 0, (int) $product->get_stock_quantity() ),
			'editUrl' => get_edit_post_link( $id, 'raw' ) );
	}

	private static function builder_content( $id, $description ) {
		if ( preg_match( '/\[(fusion_|avada_|vc_)|<!--\s*wp:|elementor-widget|fusion-builder/i', $description ) ) {
			return true;
		}
		foreach ( array( '_elementor_data', '_elementor_edit_mode', '_fusion_builder_status', 'fusion_builder_status', '_wpb_vc_js_status' ) as $key ) {
			if ( get_post_meta( $id, $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	public static function save( $input, $channel ) {
		$native = 'native' === $channel;
		$id = $input['productId'] ?? 0;
		$marker = $input['requestId'] ?? '';
		$marker = is_string( $marker ) ? strtolower( $marker ) : '';
		$name = $input['name'] ?? '';
		$name = is_string( $name ) ? sanitize_text_field( $name ) : '';
		$price = $input['price'] ?? '';
		$category = $input['category'] ?? 0;
		if ( ! is_int( $id ) || $id < 0 || ! wp_is_uuid( $marker, 4 ) || ! preg_match( '/\A.{1,190}\z/u', $name ) || ! is_string( $price ) || ! preg_match( '/\A[0-9]{1,12}(?:[.,][0-9]{1,6})?\z/', $price ) || ! is_int( $category ) || $category < 1 || ! term_exists( $category, 'product_cat' ) ) {
			return Mobile_Access::error( 'invalid_product', __( 'Check the product name, price and category, then try again.', 'pandawoo-basic' ), 422 );
		}
		foreach ( array( 'description', 'shortDescription' ) as $field ) {
			if ( isset( $input[ $field ] ) && ( ! is_string( $input[ $field ] ) || strlen( $input[ $field ] ) > 100000 ) ) {
				return Mobile_Access::error( 'invalid_description', __( 'A description is invalid or too long.', 'pandawoo-basic' ), 422 );
			}
		}
		$capability = get_post_type_object( 'product' )->cap;
		$status = $native ? 'draft' : ( $input['status'] ?? 'draft' );
		if ( ! in_array( $status, array( 'draft', 'future', 'publish', 'pending', 'private' ), true ) || ( in_array( $status, array( 'future', 'publish', 'private' ), true ) && ! current_user_can( $capability->publish_posts ) ) ) {
			return Mobile_Access::error( 'cannot_publish', __( 'You cannot set this publication status.', 'pandawoo-basic' ), 403 );
		}
		$scheduled = null;
		if ( 'future' === $status ) {
			$when = $input['publishAt'] ?? '';
			$scheduled = is_string( $when ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $when, wp_timezone() ) : false;
			if ( ! $scheduled || $scheduled->format( 'Y-m-d\TH:i' ) !== $when || $scheduled->getTimestamp() <= time() + 60 ) {
				return Mobile_Access::error( 'invalid_schedule', __( 'Choose a future publication time.', 'pandawoo-basic' ), 422 );
			}
		}
		$brand = $input['brand'] ?? 0;
		if ( $brand && ! term_exists( $brand, 'product_brand' ) ) {
			return Mobile_Access::error( 'invalid_brand', __( 'Choose an existing product brand.', 'pandawoo-basic' ), 422 );
		}

		$record = $id ? 'product-' . $id : 'new-' . get_current_user_id() . '-' . $marker;
		$lock_key = 'pandawoo_basic_save_' . hash( 'sha256', $record );
		$lease = self::lock( $lock_key );
		if ( ! $lease ) {
			return Mobile_Access::error( 'product_busy', __( 'This product is already being saved. Try again shortly.', 'pandawoo-basic' ), 409 );
		}
		$uploaded = array();
		$product = null;
		try {
			if ( ! $id ) {
				if ( $native ) {
					$id = (int) ( self::draft_ids( $marker, 1 )[0] ?? 0 );
					if ( $id ) {
						$product = self::get( $id );
						return ! is_wp_error( $product ) && self::is_app_draft( $product ) ? $product : Mobile_Access::error( 'draft_unavailable', __( 'This draft is no longer editable from the app.', 'pandawoo-basic' ), 404 );
					}
				} else {
					$matches = get_posts( array( 'post_type' => 'product', 'post_status' => array( 'publish', 'draft', 'future', 'pending', 'private' ), 'author' => get_current_user_id(), 'fields' => 'ids', 'posts_per_page' => 1, 'meta_key' => self::REQUEST_ID, 'meta_value' => $marker ) );
					if ( $matches ) {
						return self::get( $matches[0] );
					}
				}
			}
			if ( $id ) {
				$product = self::get( $id );
				if ( is_wp_error( $product ) ) {
					return $product;
				}
				if ( $native && ! self::is_app_draft( $product ) ) {
					return Mobile_Access::error( 'draft_unavailable', __( 'This draft is no longer editable from the app.', 'pandawoo-basic' ), 404 );
				}
			} else {
				if ( ! current_user_can( $capability->create_posts ) ) {
					return Mobile_Access::error( 'cannot_create', __( 'You do not have permission to create products.', 'pandawoo-basic' ), 403 );
				}
				$product = new \WC_Product_Simple();
				$product->add_meta_data( self::REQUEST_ID, $marker, true );
				if ( $native ) {
					$product->add_meta_data( self::DRAFT_OWNER, get_current_user_id(), true );
				}
			}

			$images = $native ? self::native_photo( $input['photo'] ?? null, $product, $uploaded ) : self::web_photos( $input, $product, $uploaded );
			if ( is_wp_error( $images ) ) {
				return $images;
			}
			$product->set_name( $name );
			$product->set_regular_price( wc_format_decimal( str_replace( ',', '.', $price ) ) );
			$categories = $product->get_category_ids();
			$product->set_category_ids( array_values( array_unique( array_merge( array( $category ), array_slice( $categories, 1 ) ) ) ) );
			if ( isset( $input['shortDescription'] ) ) {
				$product->set_short_description( $native ? sanitize_textarea_field( $input['shortDescription'] ) : wp_kses_post( $input['shortDescription'] ) );
			}
			if ( isset( $input['description'] ) && ! self::builder_content( $id, $product->get_description( 'edit' ) ) ) {
				$product->set_description( $native ? sanitize_textarea_field( $input['description'] ) : wp_kses_post( $input['description'] ) );
			}
			if ( ! $native ) {
				$stock_mode = $input['stockMode'] ?? '';
				if ( in_array( $stock_mode, array( 'instock', 'outofstock', 'managed', 'onbackorder' ), true ) ) {
					$product->set_manage_stock( 'managed' === $stock_mode );
					if ( 'managed' === $stock_mode ) {
						$product->set_stock_quantity( max( 0, (int) ( $input['stockQuantity'] ?? 0 ) ) );
					} else {
						$product->set_stock_status( $stock_mode );
					}
				}
				if ( isset( $input['brand'] ) && is_callable( array( $product, 'set_brand_ids' ) ) ) {
					$product->set_brand_ids( $brand ? array( $brand ) : array() );
				}
			}
			if ( is_array( $images ) ) {
				$product->set_image_id( array_shift( $images ) );
				if ( ! $native ) {
					$product->set_gallery_image_ids( $images );
				}
			}
			$product->set_status( $status );
			if ( $scheduled ) {
				$product->set_date_created( $scheduled->getTimestamp() );
			} elseif ( $id && 'publish' === $status && 'future' === get_post_status( $id ) ) {
				$product->set_date_created( time() );
			}
			$saved_id = $product->save();
			if ( ! $saved_id ) {
				return Mobile_Access::error( 'save_failed', __( 'WooCommerce could not save the product.', 'pandawoo-basic' ), 500 );
			}
			foreach ( $uploaded as $attachment ) {
				wp_update_post( array( 'ID' => $attachment, 'post_parent' => $saved_id ) );
			}
			$uploaded = array();
			return $product;
		} catch ( \Throwable $exception ) {
			return Mobile_Access::error( 'save_failed', __( 'WooCommerce could not complete the save.', 'pandawoo-basic' ), 500 );
		} finally {
			self::remove_unused_uploads( $product, $uploaded );
			self::unlock( $lock_key, $lease );
		}
	}

	private static function lock( $key ) {
		global $wpdb;
		$lease = ( time() + 300 ) . ':' . wp_generate_password( 24, false, false );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s", $key, time() . ':' ) );
		$result = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $lease ) );
		return 1 === $result ? $lease : '';
	}

	private static function unlock( $key, $lease ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $lease ) );
	}

	private static function native_photo( $photo, $product, &$uploaded ) {
		if ( null === $photo ) {
			return null;
		}
		$bytes = is_string( $photo ) && strlen( $photo ) <= 2666668 ? base64_decode( $photo, true ) : false;
		$info = $bytes ? @getimagesizefromstring( $bytes ) : false;
		if ( ! $info || IMAGETYPE_JPEG !== $info[2] || $info[0] > 1600 || $info[1] > 1600 || strlen( $bytes ) > 2000000 ) {
			return Mobile_Access::error( 'invalid_photo', __( 'Choose a JPEG of up to 2 MB and 1,600 pixels per side.', 'pandawoo-basic' ), 422 );
		}
		$hash = hash( 'sha256', $bytes );
		$current_image = $product->get_image_id();
		if ( $current_image && in_array( $hash, array( get_post_meta( $current_image, '_pandawoo_basic_photo_hash', true ), get_post_meta( $current_image, '_pwq_iphone_photo_hash', true ) ), true ) ) {
			return array( $current_image );
		}
		self::media_includes();
		$file = wp_tempnam( 'pandawoo-photo.jpg' );
		if ( ! $file ) {
			return Mobile_Access::error( 'photo_storage', __( 'The product photo could not be prepared.', 'pandawoo-basic' ), 500 );
		}
		try {
			if ( file_put_contents( $file, $bytes ) !== strlen( $bytes ) ) {
				return Mobile_Access::error( 'photo_storage', __( 'The product photo could not be prepared.', 'pandawoo-basic' ), 500 );
			}
			$id = media_handle_sideload( array( 'name' => 'pandawoo-photo.jpg', 'tmp_name' => $file ), 0 );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$uploaded[] = $id;
			update_post_meta( $id, '_pandawoo_basic_photo_hash', $hash );
			return array( $id );
		} finally {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	private static function web_photos( $input, $product, &$uploaded ) {
		$order = $input['imageOrder'] ?? array();
		$files = $input['files'] ?? array();
		if ( ! $order ) {
			return $product->get_image_id() ? null : Mobile_Access::error( 'photo_required', __( 'Add at least one product photo.', 'pandawoo-basic' ), 422 );
		}
		if ( count( $order ) > self::MAX_IMAGES ) {
			return Mobile_Access::error( 'too_many_photos', __( 'A product can have up to 12 photos.', 'pandawoo-basic' ), 422 );
		}
		$existing = array_map( 'intval', array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() ) );
		$images = array();
		foreach ( array_unique( $order ) as $entry ) {
			if ( preg_match( '/\Aexisting:([1-9][0-9]*)\z/', $entry, $matches ) && in_array( (int) $matches[1], $existing, true ) ) {
				$images[] = (int) $matches[1];
				continue;
			}
			$file = preg_match( '/\Anew:(p[0-9]+)\z/', $entry, $matches ) ? $files[ $matches[1] ] ?? null : null;
			if ( ! $file || UPLOAD_ERR_OK !== $file['error'] ) {
				return Mobile_Access::error( 'invalid_image_order', __( 'An image selection is invalid.', 'pandawoo-basic' ), 422 );
			}
			self::media_includes();
			$_FILES['pandawoo_basic_upload'] = $file;
			try {
				$image = media_handle_upload( 'pandawoo_basic_upload', 0, array(), array( 'test_form' => false, 'mimes' => array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ) ) );
			} finally {
				unset( $_FILES['pandawoo_basic_upload'] );
			}
			if ( is_wp_error( $image ) ) {
				return $image;
			}
			$uploaded[] = $image;
			$images[] = $image;
		}
		return $images;
	}

	private static function media_includes() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	private static function remove_unused_uploads( $product, $uploaded ) {
		if ( ! $uploaded ) {
			return;
		}
		$saved = $product instanceof \WC_Product && $product->get_id() ? wc_get_product( $product->get_id() ) : null;
		$retained = $saved ? array_merge( array( $saved->get_image_id() ), $saved->get_gallery_image_ids() ) : array();
		foreach ( array_diff( $uploaded, $retained ) as $id ) {
			wp_delete_attachment( $id, true );
		}
	}
}
