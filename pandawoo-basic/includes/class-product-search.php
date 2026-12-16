<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Product_Search {
	private const SHORTCODE = 'pandawoo_product_search';
	private const ROUTE = '/product-search';
	private const PREFIX = 'pwb_';
	private static $plugin_file;
	private static $form_number = 0;

	public static function register( $plugin_file ) {
		self::$plugin_file = $plugin_file;
		add_action( 'init', static function () {
			add_shortcode( 'pandawoo_basic_product_search', array( __CLASS__, 'render' ) );
			if ( ! shortcode_exists( self::SHORTCODE ) ) {
				add_shortcode( self::SHORTCODE, array( __CLASS__, 'render' ) );
			}
		}, 30 );
		add_filter( 'get_product_search_form', array( __CLASS__, 'replace_form' ) );
		add_action( 'rest_api_init', static function () {
			register_rest_route( 'pandawoo/v1', self::ROUTE, array(
				'methods' => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback' => array( __CLASS__, 'suggest' ),
			) );
		} );
	}

	public static function replace_form( $html ) {
		$s = Product_Search_Settings::get();
		return $s['enabled'] && $s['auto_replace'] ? self::render() : $html;
	}

	private static function term_id( $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			return 0;
		}
		$key = trim( (string) $value );
		$term = ctype_digit( $key ) ? get_term( (int) $key, 'product_cat' ) : get_term_by( 'slug', sanitize_title( $key ), 'product_cat' );
		return $term instanceof \WP_Term ? $term->term_id : -1;
	}

	private static function scope_token( $scope ) {
		$value = (string) $scope;
		return $value . ':' . hash_hmac( 'sha256', 'pwb-product-search:' . $value, wp_salt( 'auth' ) );
	}

	public static function suggest( \WP_REST_Request $request ) {
		$s = Product_Search_Settings::get();
		if ( ! $s['enabled'] ) {
			return new \WP_Error( 'pwb_search_disabled', __( 'Product search is disabled.', 'pandawoo-basic' ), array( 'status' => 404 ) );
		}

		$token = $request->get_param( 'scope' );
		if ( ! is_string( $token ) || ! preg_match( '/\A(-1|0|[1-9][0-9]{0,15}):[a-f0-9]{64}\z/', $token, $match )
			|| ! hash_equals( self::scope_token( (int) $match[1] ), $token ) ) {
			return new \WP_Error( 'pwb_search_scope', __( 'Invalid search configuration.', 'pandawoo-basic' ), array( 'status' => 400 ) );
		}

		$criteria = Product_Search_Query::criteria( $request->get_query_params(), $s );
		if ( mb_strlen( $criteria['term'] ) < $s['min_chars'] ) {
			return rest_ensure_response( array() );
		}

		$query = Product_Search_Query::find( $criteria, (int) $match[1], $s['max_results'], 1, false );
		return rest_ensure_response( self::items( $query, $s ) );
	}

	private static function enqueue() {
		$dir = dirname( self::$plugin_file ) . '/assets/';
		wp_enqueue_style( 'pandawoo-basic-product-search', plugins_url( 'assets/product-search.css', self::$plugin_file ), array(), (string) filemtime( $dir . 'product-search.css' ) );
		wp_enqueue_script( 'pandawoo-basic-product-search', plugins_url( 'assets/product-search.js', self::$plugin_file ), array(), (string) filemtime( $dir . 'product-search.js' ), true );
	}

	private static function base_url() {
		// A GET form must resubmit the routing arguments on sites with plain permalinks.
		$request = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$raw_path = wp_parse_url( $request, PHP_URL_PATH );
		$path = wp_validate_redirect( '/' . ltrim( is_string( $raw_path ) ? $raw_path : '', '/' ), '/' );
		$args = array();
		foreach ( array( 'p', 'page_id', 'post_type', 'product_cat', 'product_tag', 's', 'lang' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		return array( $path, $args );
	}

	public static function render( $attributes = array() ) {
		$attributes = (array) $attributes;
		if ( ! empty( $attributes['filter_set'] ) ) {
			return (string) apply_filters( 'pandawoo_basic_product_search_output', '', $attributes );
		}
		$s = Product_Search_Settings::for_shortcode( $attributes );
		if ( ! $s['enabled'] ) {
			return '';
		}

		$scope = (int) $s['scope'];
		if ( isset( $attributes['category'] ) && '' !== $attributes['category'] ) {
			$scope = self::term_id( $attributes['category'] );
		}
		$initial_category = isset( $attributes['selected_category'] ) ? self::term_id( $attributes['selected_category'] ) : $s['initial_category'];

		// An explicit ID keeps results tied to the correct search when a page has several.
		$id = sanitize_title( $attributes['id'] ?? '' ) ?: 'catalog-' . ++self::$form_number;
		$anchor = 'pwb-search-' . $id;
		$input_id = wp_unique_id( $anchor . '-term-' );
		$request = array();
		foreach ( array( 'search', 'term', 'category', 'min_price', 'max_price', 'in_stock', 'page' ) as $key ) {
			$value = $_GET[ self::PREFIX . $key ] ?? '';
			$request[ $key ] = is_string( $value ) ? wp_unslash( $value ) : '';
		}
		$submitted = $id === $request['search'];
		$criteria = Product_Search_Query::criteria( $submitted ? $request : array( 'category' => $initial_category ), $s );
		$page = $submitted ? min( 10000, max( 1, (int) $request['page'] ) ) : 1;
		$query = $submitted ? Product_Search_Query::find( $criteria, $scope, $s['per_page'], $page ) : null;
		list( $path, $routing ) = self::base_url();
		$navigation = array_merge( $routing, array( self::PREFIX . 'search' => $id ), self::navigation_args( $criteria ) );
		self::enqueue();

		ob_start();
		?>
		<section id="<?php echo esc_attr( $anchor ); ?>"
			class="pwb-search pwb-view-<?php echo esc_attr( $s['view'] ); ?> pwb-layout-<?php echo esc_attr( $s['layout'] ); ?> pwb-side-<?php echo esc_attr( $s['sidebar_position'] ); ?><?php echo $s['inherit_theme'] ? ' pwb-theme' : ''; ?><?php echo $s['sidebar_sticky'] ? ' pwb-sticky' : ''; ?><?php echo $s['custom_buttons'] ? ' pwb-custom-buttons' : ''; ?>"
			style="<?php echo esc_attr( Product_Search_Settings::style( $s ) ); ?>"
			data-pwb-search data-live="<?php echo esc_attr( $s['live'] ); ?>" data-min-chars="<?php echo esc_attr( $s['min_chars'] ); ?>"
			data-instant="<?php echo esc_attr( $s['instant'] ); ?>" data-endpoint="<?php echo esc_url( rest_url( 'pandawoo/v1' . self::ROUTE ) ); ?>"
			data-scope="<?php echo esc_attr( self::scope_token( $scope ) ); ?>" data-pagination="<?php echo esc_attr( $s['pagination'] ); ?>">
			<div class="pwb-workspace">
				<form role="search" aria-label="<?php esc_attr_e( 'Product search', 'pandawoo-basic' ); ?>" method="get" action="<?php echo esc_url( $path . '#' . $anchor ); ?>" class="pwb-search-form">
					<?php foreach ( $routing as $key => $value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
					<?php endforeach; ?>
					<input type="hidden" name="pwb_search" value="<?php echo esc_attr( $id ); ?>">
					<div class="pwb-search-bar">
						<label class="pwb-sr" for="<?php echo esc_attr( $input_id ); ?>"><?php esc_html_e( 'Search products', 'pandawoo-basic' ); ?></label>
						<input id="<?php echo esc_attr( $input_id ); ?>" type="search" name="pwb_term" value="<?php echo esc_attr( $criteria['term'] ); ?>"
							placeholder="<?php echo esc_attr( $s['placeholder'] ); ?>" autocomplete="off" maxlength="120">
						<button class="pwb-button" type="submit"><?php esc_html_e( 'Search', 'pandawoo-basic' ); ?></button>
						<div class="pwb-suggestions" id="<?php echo esc_attr( $input_id . '-suggestions' ); ?>" hidden></div>
						<span class="pwb-sr" data-pwb-suggestion-status role="status"
							data-message="<?php esc_attr_e( 'Search suggestions are available.', 'pandawoo-basic' ); ?>"></span>
					</div>
					<?php self::filters( $s, $criteria, $scope ); ?>
				</form>

				<?php if ( $query ) : ?>
					<?php self::results( $s, $query, $path, $navigation, $anchor, $page ); ?>
				<?php endif; ?>
			</div>
		</section>
		<?php
		return ob_get_clean();
	}

	private static function navigation_args( $criteria ) {
		$args = array();
		foreach ( $criteria as $key => $value ) {
			if ( '' !== $value && 0 !== $value ) {
				$args[ self::PREFIX . $key ] = $value;
			}
		}
		return $args;
	}

	private static function filters( $s, $criteria, $scope ) {
		if ( ! ( $s['filter_category'] || $s['filter_price'] || $s['filter_stock'] ) ) {
			return;
		}
		$drawer = 'drawer' === $s['view'];
		?>
		<?php if ( $drawer ) : ?>
			<details class="pwb-filter-drawer">
				<summary class="pwb-button"><?php esc_html_e( 'Filters', 'pandawoo-basic' ); ?></summary>
		<?php endif; ?>
		<div class="pwb-filter-body">
			<?php if ( $drawer ) : ?>
				<button class="pwb-button pwb-drawer-close" type="button" hidden><?php esc_html_e( 'Close filters', 'pandawoo-basic' ); ?></button>
			<?php endif; ?>
			<div class="pwb-filters">
				<?php
				foreach ( explode( ',', $s['filter_order'] ) as $filter ) {
					if ( $s[ 'filter_' . $filter ] ) {
						self::filter_control( $filter, $s['view'], $criteria, $scope );
					}
				}
				?>
			</div>
			<button class="pwb-button pwb-apply" type="submit"><?php esc_html_e( 'Apply filters', 'pandawoo-basic' ); ?></button>
		</div>
		<?php if ( $drawer ) : ?>
			</details>
		<?php endif; ?>
		<?php
	}

	public static function filter_control( $filter, $view, $criteria, $scope ) {
		if ( 'category' === $filter ) {
			self::category_filter( $criteria['category'], $view, $scope );
			return;
		}
		if ( 'price' === $filter ) {
			self::filter_start( $view, __( 'Price range', 'pandawoo-basic' ) );
			?>
			<div class="pwb-price-fields">
				<label><span><?php esc_html_e( 'Minimum price', 'pandawoo-basic' ); ?></span>
					<input type="text" inputmode="decimal" name="pwb_min_price" value="<?php echo esc_attr( $criteria['min_price'] ); ?>"></label>
				<label><span><?php esc_html_e( 'Maximum price', 'pandawoo-basic' ); ?></span>
					<input type="text" inputmode="decimal" name="pwb_max_price" value="<?php echo esc_attr( $criteria['max_price'] ); ?>"></label>
			</div>
			<?php
		} else {
			self::filter_start( $view, __( 'Availability', 'pandawoo-basic' ) );
			?>
			<label class="pwb-checkbox"><input type="checkbox" name="pwb_in_stock" value="1"<?php checked( $criteria['in_stock'], 1 ); ?>>
				<?php esc_html_e( 'In stock only', 'pandawoo-basic' ); ?></label>
			<?php
		}
		self::filter_end( $view );
	}

	private static function category_filter( $selected, $view, $scope ) {
		$label = __( 'Category', 'pandawoo-basic' );
		self::filter_start( $view, $label );
		$args = array( 'taxonomy' => 'product_cat', 'hide_empty' => true );
		if ( $scope > 0 ) {
			$args['child_of'] = $scope;
		}
		$terms = get_terms( $args );
		$category = $scope > 0 ? get_term( $scope, 'product_cat' ) : null;
		$all = $category instanceof \WP_Term ? $category->name : __( 'Any', 'pandawoo-basic' );
		?>
		<label>
			<span<?php echo 'buttons' === $view ? ' class="pwb-sr"' : ''; ?>><?php echo esc_html( $label ); ?></span>
			<select name="pwb_category">
				<option value="0"><?php echo esc_html( $all ); ?></option>
				<?php foreach ( is_array( $terms ) ? $terms : array() as $term ) : ?>
					<option value="<?php echo esc_attr( $term->term_id ); ?>"<?php selected( $selected, $term->term_id ); ?>><?php echo esc_html( $term->name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
		self::filter_end( $view );
	}

	private static function filter_start( $view, $label ) {
		if ( 'buttons' === $view ) {
			printf( '<details class="pwb-filter-group"><summary class="pwb-button">%s</summary><div class="pwb-filter-popover">', esc_html( $label ) );
		} else {
			echo '<div class="pwb-filter-group">';
		}
	}

	private static function filter_end( $view ) {
		echo 'buttons' === $view ? '</div></details>' : '</div>';
	}

	private static function items( $query, $s ) {
		$items = array();
		foreach ( $query->posts as $post ) {
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				continue;
			}
			$categories = $s['show_categories'] ? get_the_terms( $product->get_id(), 'product_cat' ) : array();
			$items[] = array(
				'title' => $product->get_name(),
				'url' => esc_url_raw( $product->get_permalink(), array( 'http', 'https' ) ),
				'image' => $s['show_image'] ? esc_url_raw( wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src( 'woocommerce_thumbnail' ) ) : '',
				'price' => $s['show_price'] ? wp_kses_post( $product->get_price_html() ) : '',
				'sku' => $s['show_sku'] ? $product->get_sku() : '',
				'categories' => is_array( $categories ) ? implode( ', ', wp_list_pluck( $categories, 'name' ) ) : '',
			);
		}
		return $items;
	}

	private static function results( $s, $query, $path, $args, $anchor, $page ) {
		$items = self::items( $query, $s );
		?>
		<div class="pwb-results" data-pwb-results>
			<p class="pwb-results-status" aria-live="polite">
				<?php
				$count = (int) $query->found_posts;
				echo esc_html( sprintf( _n( '%s result', '%s results', $count, 'pandawoo-basic' ), number_format_i18n( $count ) ) );
				?>
			</p>
			<?php if ( $items ) : ?>
				<ul class="pwb-result-items pwb-items-<?php echo esc_attr( $s['result_layout'] ); ?>" data-pwb-items>
					<?php foreach ( $items as $item ) : ?>
						<li class="pwb-result">
							<a href="<?php echo esc_url( $item['url'] ); ?>">
								<?php if ( $item['image'] ) : ?><img src="<?php echo esc_url( $item['image'] ); ?>" alt="" loading="lazy"><?php endif; ?>
								<strong><?php echo esc_html( $item['title'] ); ?></strong>
							</a>
							<?php if ( $item['price'] ) : ?><div class="pwb-price"><?php echo wp_kses_post( $item['price'] ); ?></div><?php endif; ?>
							<?php if ( $item['sku'] ) : ?><small><?php echo esc_html( $item['sku'] ); ?></small><?php endif; ?>
							<?php if ( $item['categories'] ) : ?><small><?php echo esc_html( $item['categories'] ); ?></small><?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p><?php esc_html_e( 'No matching products found.', 'pandawoo-basic' ); ?></p>
			<?php endif; ?>
			<?php self::pagination( $s['pagination'], $path, $args, $anchor, $page, min( 10000, (int) $query->max_num_pages ) ); ?>
		</div>
		<?php
	}

	private static function pagination( $mode, $path, $args, $anchor, $page, $last ) {
		if ( $last < 2 ) {
			return;
		}
		$link = static function ( $number ) use ( $args, $path, $anchor ) {
			return add_query_arg( array_merge( $args, array( 'pwb_page' => $number ) ), $path ) . '#' . $anchor;
		};
		?>
		<nav class="pwb-pagination" aria-label="<?php esc_attr_e( 'Search result pages', 'pandawoo-basic' ); ?>" data-pwb-pages>
			<?php if ( $page > 1 ) : ?>
				<a class="pwb-button pwb-prev" href="<?php echo esc_url( $link( $page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'pandawoo-basic' ); ?></a>
			<?php endif; ?>
			<?php if ( 'normal' === $mode ) : ?>
				<?php $pages = array_unique( array_merge( array( 1 ), range( max( 1, min( $page, $last ) - 2 ), min( $last, $page + 2 ) ), array( $last ) ) ); ?>
				<?php $previous = 0; ?>
				<?php foreach ( $pages as $number ) : ?>
					<?php if ( $previous && $number > $previous + 1 ) : ?><span aria-hidden="true">…</span><?php endif; ?>
					<?php if ( $page === $number ) : ?>
						<span class="pwb-current-page" aria-current="page"><?php echo esc_html( number_format_i18n( $number ) ); ?></span>
					<?php else : ?>
						<a class="pwb-button" href="<?php echo esc_url( $link( $number ) ); ?>"><?php echo esc_html( number_format_i18n( $number ) ); ?></a>
					<?php endif; ?>
					<?php $previous = $number; ?>
				<?php endforeach; ?>
			<?php endif; ?>
			<?php if ( $page < $last ) : ?>
				<a class="pwb-button" data-pwb-next href="<?php echo esc_url( $link( $page + 1 ) ); ?>">
					<?php echo 'normal' === $mode ? esc_html__( 'Next', 'pandawoo-basic' ) : esc_html__( 'Load more products', 'pandawoo-basic' ); ?>
				</a>
			<?php endif; ?>
		</nav>
		<?php
	}
}
