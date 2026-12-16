<?php

namespace PandaWoo\Basic;

defined( 'ABSPATH' ) || exit;

final class Product_Search_Settings {
	const OPTION = 'pandawoo_basic_product_search';
	const PAGE = 'pandawoo-basic-product-search';
	const FILTERS = array( 'category', 'price', 'stock' );

	public static function register() {
		add_action( 'pandawoo_basic_admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', static function () {
			register_setting( self::OPTION, self::OPTION, array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			) );
		} );
		add_filter( 'option_page_capability_' . self::OPTION, static function () {
			return 'manage_woocommerce';
		} );
	}

	private static function defaults() {
		return array(
			'enabled' => 0, 'auto_replace' => 0, 'placeholder' => __( 'Search products…', 'pandawoo-basic' ),
			'min_chars' => 2, 'max_results' => 8, 'per_page' => 12, 'scope' => 0, 'initial_category' => 0,
			'layout' => 'horizontal', 'view' => 'direct', 'sidebar_position' => 'left', 'sidebar_width' => '280px',
			'sidebar_sticky' => 0, 'result_layout' => 'grid', 'pagination' => 'normal', 'inherit_theme' => 1,
			'instant' => 0, 'live' => 1, 'show_image' => 1, 'show_price' => 1, 'show_sku' => 1, 'show_categories' => 1,
			'filter_order' => implode( ',', self::FILTERS ),
			'filter_category' => 1, 'filter_price' => 1, 'filter_stock' => 1,
			'custom_buttons' => 0, 'button_bg' => '#5c5c5c', 'button_text' => '#ffffff', 'button_border' => '#5c5c5c',
			'button_hover_bg' => '#474747', 'button_hover_text' => '#ffffff', 'button_radius' => '5px',
		);
	}

	private static function choices() {
		return array(
			'layout' => array(
				'horizontal' => __( 'Horizontal', 'pandawoo-basic' ),
				'vertical'   => __( 'Vertical', 'pandawoo-basic' ),
			),
			'view' => array(
				'direct' => __( 'Visible filter controls', 'pandawoo-basic' ),
				'buttons' => __( 'Filter buttons with dropdowns', 'pandawoo-basic' ),
				'drawer' => __( 'Filter drawer', 'pandawoo-basic' ),
				'fixed' => __( 'Fixed filter column', 'pandawoo-basic' ),
			),
			'sidebar_position' => array(
				'left' => __( 'Left', 'pandawoo-basic' ),
				'right' => __( 'Right', 'pandawoo-basic' ),
			),
			'result_layout' => array(
				'grid' => __( 'Grid', 'pandawoo-basic' ),
				'list' => __( 'List', 'pandawoo-basic' ),
			),
			'pagination' => array(
				'normal' => __( 'Numbered pages', 'pandawoo-basic' ),
				'load_more' => __( 'Load more', 'pandawoo-basic' ),
				'infinite' => __( 'Load while scrolling', 'pandawoo-basic' ),
			),
		);
	}

	public static function get() {
		$stored = get_option( self::OPTION, null );
		if ( null === $stored && ! Editions::legacy_active() ) {
			$stored = array_intersect_key( (array) get_option( 'pandawoo_pro_product_search', array() ), self::defaults() );
		}
		return self::sanitize( array_replace( self::defaults(), (array) $stored ) );
	}

	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$s = self::defaults();

		foreach ( array( 'enabled', 'auto_replace', 'sidebar_sticky', 'inherit_theme', 'instant', 'live', 'show_image', 'show_price', 'show_sku', 'show_categories', 'filter_category', 'filter_price', 'filter_stock', 'custom_buttons' ) as $key ) {
			$s[ $key ] = ! empty( $input[ $key ] ) && rest_sanitize_boolean( $input[ $key ] ) ? 1 : 0;
		}
		$order = is_string( $input['filter_order'] ?? null ) ? explode( ',', $input['filter_order'] ) : array();
		$s['filter_order'] = implode( ',', array_unique( array_merge( array_intersect( $order, self::FILTERS ), self::FILTERS ) ) );
		foreach ( self::choices() as $key => $choices ) {
			$value = sanitize_key( $input[ $key ] ?? '' );
			$s[ $key ] = isset( $choices[ $value ] ) ? $value : $s[ $key ];
		}
		foreach ( array( 'scope', 'initial_category' ) as $key ) {
			$s[ $key ] = is_scalar( $input[ $key ] ?? null ) ? max( 0, (int) $input[ $key ] ) : 0;
		}
		$s['min_chars']   = self::int_range( $input, 'min_chars', 1, 5, $s['min_chars'] );
		$s['max_results'] = self::int_range( $input, 'max_results', 3, 20, $s['max_results'] );
		$s['per_page']    = self::int_range( $input, 'per_page', 4, 48, $s['per_page'] );
		$s['placeholder'] = sanitize_text_field( $input['placeholder'] ?? $s['placeholder'] );
		$s['sidebar_width'] = self::length( $input['sidebar_width'] ?? '', $s['sidebar_width'], false );
		$s['button_radius'] = self::length( $input['button_radius'] ?? '', $s['button_radius'], true );
		foreach ( array( 'button_bg', 'button_text', 'button_border', 'button_hover_bg', 'button_hover_text' ) as $key ) {
			$s[ $key ] = self::color( $input[ $key ] ?? '', $s[ $key ] );
		}
		return $s;
	}

	private static function length( $value, $default, $allow_zero ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/\A[0-9]{1,4}(?:\.[0-9]{1,2})?(?:px|%|em|rem)\z/', $value ) && ( $allow_zero || (float) $value > 0 ) ? $value : $default;
	}

	private static function color( $value, $default ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		$hex = sanitize_hex_color( $value );
		if ( $hex ) {
			return $hex;
		}
		if ( ! preg_match( '/\Argb(a)?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})(?:\s*,\s*(0|1|0?\.\d{1,4}))?\s*\)\z/i', $value, $color )
			|| ( '' !== $color[1] ) !== isset( $color[5] ) || max( $color[2], $color[3], $color[4] ) > 255 ) {
			return $default;
		}
		return isset( $color[5] )
			? sprintf( 'rgba(%d, %d, %d, %s)', $color[2], $color[3], $color[4], $color[5] )
			: sprintf( 'rgb(%d, %d, %d)', $color[2], $color[3], $color[4] );
	}

	public static function style( $s ) {
		$style = '--pwb-sidebar-width:' . $s['sidebar_width'] . ';';
		if ( $s['custom_buttons'] ) {
			foreach ( array( 'button_bg', 'button_text', 'button_border', 'button_hover_bg', 'button_hover_text', 'button_radius' ) as $key ) {
				$style .= '--pwb-' . str_replace( '_', '-', $key ) . ':' . $s[ $key ] . ';';
			}
		}
		return $style;
	}

	private static function int_range( $input, $key, $min, $max, $default ) {
		return is_numeric( $input[ $key ] ?? null ) ? min( $max, max( $min, (int) $input[ $key ] ) ) : $default;
	}

	public static function for_shortcode( $attributes ) {
		$settings = self::get();
		$keys = array( 'placeholder', 'layout', 'view', 'sidebar_position', 'sidebar_width', 'sidebar_sticky', 'result_layout', 'pagination', 'per_page', 'inherit_theme', 'instant', 'live' );
		return self::sanitize( array_replace( $settings, array_intersect_key( $attributes, array_flip( $keys ) ) ) );
	}

	public static function is_filtersets_page() {
		return self::PAGE === ( $_GET['page'] ?? '' ) && 'filtersets' === ( $_GET['search_tab'] ?? '' ) && class_exists( '\PandaWoo_Pro_Product_Filters', false );
	}

	public static function navigation( $active ) {
		if ( ! class_exists( '\PandaWoo_Pro_Product_Filters', false ) ) {
			return;
		}
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		Settings_UI::tabs( array(
			'standard' => array( __( 'Standard search', 'pandawoo-basic' ), $url ),
			'filtersets' => array( __( 'Filter sets', 'pandawoo-basic' ), add_query_arg( 'search_tab', 'filtersets', $url ) ),
		), $active );
	}

	public static function menu( $parent ) {
		$title = __( 'Product search & filters', 'pandawoo-basic' );
		$hook = add_submenu_page( $parent, $title, $title, 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'assets' ) );
		}
	}

	public static function assets() {
		Settings_UI::enqueue_search();
		if ( self::is_filtersets_page() ) {
			return;
		}
		$base = dirname( __DIR__ ) . '/pandawoo-basic.php';
		foreach ( array( 'panda-editor-ui', 'product-search', 'search-editor' ) as $asset ) {
			wp_enqueue_style( 'pwb-' . $asset, plugins_url( 'assets/' . $asset . '.css', $base ), array(), (string) filemtime( dirname( $base ) . '/assets/' . $asset . '.css' ) );
		}
		foreach ( array( 'panda-editor-ui', 'panda-editor-drag', 'search-editor' ) as $asset ) {
			$deps = 'search-editor' === $asset ? array( 'panda-editor-ui', 'panda-editor-drag' ) : array();
			wp_enqueue_script( $asset, plugins_url( 'assets/' . $asset . '.js', $base ), $deps, (string) filemtime( dirname( $base ) . '/assets/' . $asset . '.js' ), true );
		}
	}

	public static function render() {
		Settings_UI::guard();
		if ( self::is_filtersets_page() ) {
			\PandaWoo_Pro_Product_Filters::render_settings();
			return;
		}
		$s = self::get();
		$choices = self::choices();
		?>
		<div class="wrap pandawoo-basic-settings">
			<h1><?php esc_html_e( 'Product search & filters', 'pandawoo-basic' ); ?></h1>
			<?php self::navigation( 'standard' ); ?>
			<?php settings_errors(); ?>
			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::OPTION ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[filter_order]" value="<?php echo esc_attr( $s['filter_order'] ); ?>">
				<div class="pwb-search-editor" data-pwb-search-editor data-panda-editor>
					<?php self::preview( $s ); ?>
					<aside class="pwb-search-controls">
						<div class="panda-editor-tabs" role="tablist">
							<button type="button" class="is-active" role="tab" data-panda-editor-tab="elements"><?php esc_html_e( 'Add elements', 'pandawoo-basic' ); ?></button>
							<button type="button" role="tab" data-panda-editor-tab="edit"><?php esc_html_e( 'Edit element', 'pandawoo-basic' ); ?></button>
							<button type="button" role="tab" data-panda-editor-tab="settings"><?php esc_html_e( 'General settings', 'pandawoo-basic' ); ?></button>
						</div>
						<section class="pandawoo-basic-card" data-panda-editor-panel="settings">
							<h2><?php esc_html_e( 'Setup', 'pandawoo-basic' ); ?></h2>
							<div class="pandawoo-basic-checks">
								<?php
								self::checkbox( 'enabled', __( 'Enable PandaWoo product search', 'pandawoo-basic' ), $s );
								self::checkbox( 'auto_replace', __( 'Replace classic WooCommerce product search forms', 'pandawoo-basic' ), $s );
								self::checkbox( 'live', __( 'Show suggestions as you type', 'pandawoo-basic' ), $s );
								?>
							</div>
							<div class="pandawoo-basic-setting-grid">
								<?php
								self::input( 'placeholder', __( 'Placeholder', 'pandawoo-basic' ), $s );
								self::input( 'min_chars', __( 'Minimum characters for suggestions', 'pandawoo-basic' ), $s, 1, 5 );
								self::input( 'max_results', __( 'Maximum suggestions', 'pandawoo-basic' ), $s, 3, 20 );
								?>
							</div>
							<p><?php esc_html_e( 'Insert the shortcode in a page, the Shortcode block, or a page builder.', 'pandawoo-basic' ); ?></p>
							<code>[pandawoo_product_search]</code>
							<div class="pandawoo-basic-setting-grid">
								<?php
								self::category( 'scope', __( 'Restrict search to category', 'pandawoo-basic' ), $s );
								self::category( 'initial_category', __( 'Preselected category', 'pandawoo-basic' ), $s );
								?>
							</div>
							<p><?php esc_html_e( 'A category restriction includes its subcategories. Set it for an individual search using the category slug.', 'pandawoo-basic' ); ?></p>
							<code>[pandawoo_product_search category="category-slug"]</code>
						</section>
						<section class="pandawoo-basic-card" data-panda-editor-panel="edit">
							<h2><?php esc_html_e( 'Layout and results', 'pandawoo-basic' ); ?></h2>
							<div class="pandawoo-basic-setting-grid">
								<?php
								self::select( 'layout', __( 'Orientation', 'pandawoo-basic' ), $s, $choices['layout'] );
								self::select( 'view', __( 'Filter display', 'pandawoo-basic' ), $s, $choices['view'] );
								self::select( 'sidebar_position', __( 'Sidebar position', 'pandawoo-basic' ), $s, $choices['sidebar_position'] );
								self::input( 'sidebar_width', __( 'Sidebar width (px, %, em, or rem)', 'pandawoo-basic' ), $s );
								self::select( 'result_layout', __( 'Result layout', 'pandawoo-basic' ), $s, $choices['result_layout'] );
								self::select( 'pagination', __( 'Result navigation', 'pandawoo-basic' ), $s, $choices['pagination'] );
								self::input( 'per_page', __( 'Results per page', 'pandawoo-basic' ), $s, 4, 48 );
								?>
							</div>
							<fieldset class="pandawoo-basic-checks">
								<legend><?php esc_html_e( 'Display options', 'pandawoo-basic' ); ?></legend>
								<?php
								self::checkbox( 'sidebar_sticky', __( 'Keep the filter column visible while scrolling', 'pandawoo-basic' ), $s );
								self::checkbox( 'inherit_theme', __( 'Inherit theme styles', 'pandawoo-basic' ), $s );
								self::checkbox( 'custom_buttons', __( 'Customize search buttons', 'pandawoo-basic' ), $s );
								?>
							</fieldset>
							<fieldset data-pwb-custom-buttons>
								<legend><?php esc_html_e( 'Button style', 'pandawoo-basic' ); ?></legend>
								<div class="pandawoo-basic-setting-grid">
									<?php self::button_fields( $s ); ?>
								</div>
							</fieldset>
							<fieldset class="pandawoo-basic-checks">
								<legend><?php esc_html_e( 'Information in results', 'pandawoo-basic' ); ?></legend>
								<?php
								self::checkbox( 'show_image', __( 'Image', 'pandawoo-basic' ), $s );
								self::checkbox( 'show_price', __( 'Price', 'pandawoo-basic' ), $s );
								self::checkbox( 'show_sku', __( 'SKU', 'pandawoo-basic' ), $s );
								self::checkbox( 'show_categories', __( 'Categories', 'pandawoo-basic' ), $s );
								?>
							</fieldset>
						</section>
						<section class="pandawoo-basic-card" data-panda-editor-panel="elements">
							<h2><?php esc_html_e( 'Filters and preset', 'pandawoo-basic' ); ?></h2>
							<div class="pandawoo-basic-checks">
								<?php
								foreach ( self::filter_labels() as $key => $label ) {
									echo '<div class="pwb-palette-filter"><span class="dashicons dashicons-move" data-pwb-drag="' . esc_attr( $key ) . '" aria-hidden="true"></span>';
									self::checkbox( 'filter_' . $key, $label, $s );
									echo '</div>';
								}
								self::checkbox( 'instant', __( 'Apply filters immediately', 'pandawoo-basic' ), $s );
								?>
							</div>
						</section>
					</aside>
				</div>
				<?php Settings_UI::save(); ?>
			</form>
		</div>
		<?php
	}

	private static function filter_labels() {
		return array(
			'category' => __( 'Category', 'pandawoo-basic' ),
			'price' => __( 'Price range', 'pandawoo-basic' ),
			'stock' => __( 'Availability', 'pandawoo-basic' ),
		);
	}

	private static function preview( $s ) {
		$labels = self::filter_labels();
		?>
		<section class="pwb-preview-card" data-panda-editor-canvas>
			<h2><?php esc_html_e( 'Preview', 'pandawoo-basic' ); ?></h2>
			<div class="pwb-search" data-pwb-preview>
				<div class="pwb-workspace">
					<div class="pwb-search-form">
						<div class="pwb-search-bar" data-panda-editor-element>
							<input type="search" data-preview-placeholder aria-label="<?php esc_attr_e( 'Search products', 'pandawoo-basic' ); ?>">
							<button type="button" class="pwb-button"><?php esc_html_e( 'Search', 'pandawoo-basic' ); ?></button>
						</div>
						<details class="pwb-filter-drawer" open>
							<summary class="pwb-button"><?php esc_html_e( 'Filters', 'pandawoo-basic' ); ?></summary>
							<div class="pwb-filter-body">
								<div class="pwb-filters" data-pwb-filter-order>
									<?php foreach ( explode( ',', $s['filter_order'] ) as $filter ) : ?>
										<div class="pwb-preview-filter" data-pwb-filter="<?php echo esc_attr( $filter ); ?>">
											<div class="pwb-preview-filter-tools">
												<span class="dashicons dashicons-move" data-pwb-drag aria-hidden="true"></span>
												<button type="button" class="button" data-pwb-move="-1" aria-label="<?php esc_attr_e( 'Move earlier', 'pandawoo-basic' ); ?>">←</button>
												<button type="button" class="button" data-pwb-move="1" aria-label="<?php esc_attr_e( 'Move later', 'pandawoo-basic' ); ?>">→</button>
											</div>
											<?php foreach ( array( 'direct', 'buttons' ) as $view ) : ?>
												<div data-preview-filter-view="<?php echo esc_attr( $view ); ?>">
													<?php Product_Search::filter_control( $filter, $view, array( 'category' => $s['initial_category'], 'min_price' => '', 'max_price' => '', 'in_stock' => 0 ), $s['scope'] ); ?>
												</div>
											<?php endforeach; ?>
										</div>
									<?php endforeach; ?>
								</div>
								<button type="button" class="pwb-button pwb-apply"><?php esc_html_e( 'Apply filters', 'pandawoo-basic' ); ?></button>
							</div>
						</details>
					</div>
					<div class="pwb-results" data-panda-editor-element>
						<ul class="pwb-result-items">
							<?php for ( $i = 1; $i <= 3; ++$i ) : ?>
								<li class="pwb-result">
									<img data-preview-field="show_image" src="<?php echo esc_url( wc_placeholder_img_src( 'woocommerce_thumbnail' ) ); ?>" alt="">
									<strong><?php echo esc_html( sprintf( __( 'Sample product %d', 'pandawoo-basic' ), $i ) ); ?></strong>
									<small data-preview-field="show_price"><?php echo wp_kses_post( wc_price( $i * 19.9 ) ); ?></small>
									<small data-preview-field="show_sku"><?php echo esc_html( 'SKU-0' . $i ); ?></small>
									<small data-preview-field="show_categories"><?php echo esc_html( $labels['category'] ); ?></small>
								</li>
							<?php endfor; ?>
						</ul>
						<div class="pwb-pagination"><span data-pwb-page-nav="normal">1 &nbsp; 2 &nbsp; 3</span><button type="button" class="pwb-button" data-pwb-page-nav="load_more"><?php esc_html_e( 'Load more', 'pandawoo-basic' ); ?></button></div>
					</div>
				</div>
			</div>
		</section>
		<?php
	}

	private static function checkbox( $key, $label, $s ) {
		Settings_UI::switch_control( self::OPTION . '[' . $key . ']', $label, (bool) $s[ $key ] );
	}

	private static function button_fields( $s ) {
		$labels = array(
			'button_bg'         => __( 'Background', 'pandawoo-basic' ),
			'button_text'       => __( 'Text', 'pandawoo-basic' ),
			'button_border'     => __( 'Border color', 'pandawoo-basic' ),
			'button_hover_bg'   => __( 'Hover background', 'pandawoo-basic' ),
			'button_hover_text' => __( 'Hover text', 'pandawoo-basic' ),
		);
		$palette = array_merge( (array) wp_get_global_settings( array( 'color', 'palette' ), array( 'origin' => 'base' ) ), get_theme_support( 'editor-color-palette' )[0] ?? array() );
		$colors = array();
		array_walk_recursive( $palette, static function ( $value, $key ) use ( &$colors ) {
			if ( 'color' === $key && self::color( $value, '' ) ) {
				$colors[] = $value;
			}
		} );
		$colors = implode( ',', array_unique( $colors ) );
		foreach ( $labels as $key => $label ) {
			printf( '<label class="contactpanda-settings-color-field" data-colors="%s"><span>%s</span><input type="text" name="%s[%s]" data-pwb-color value="%s"></label>',
				esc_attr( $colors ), esc_html( $label ), esc_attr( self::OPTION ), esc_attr( $key ), esc_attr( $s[ $key ] ) );
		}
		self::input( 'button_radius', __( 'Corner radius (px, %, em, or rem)', 'pandawoo-basic' ), $s );
	}

	private static function input( $key, $label, $s, $min = null, $max = null ) {
		printf( '<label><span>%s</span><input name="%s[%s]" value="%s"', esc_html( $label ), esc_attr( self::OPTION ), esc_attr( $key ), esc_attr( $s[ $key ] ) );
		if ( null !== $min ) {
			printf( ' type="number" min="%d" max="%d"', $min, $max );
		}
		echo '></label>';
	}

	private static function select( $key, $label, $s, $choices ) {
		printf( '<label><span>%s</span><select name="%s[%s]">', esc_html( $label ), esc_attr( self::OPTION ), esc_attr( $key ) );
		foreach ( $choices as $value => $title ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $s[ $key ], $value, false ), esc_html( $title ) );
		}
		echo '</select></label>';
	}

	private static function category( $key, $label, $s ) {
		printf( '<label><span>%s</span>', esc_html( $label ) );
		$choices = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		// Keep a deleted restriction selected until an administrator changes it.
		$select_id = self::OPTION . '-' . $key;
		printf( '<select id="%s" name="%s[%s]" data-panda-searchable data-search-label="%s"><option value="0">%s</option>', esc_attr( $select_id ), esc_attr( self::OPTION ), esc_attr( $key ), esc_attr__( 'Find category', 'pandawoo-basic' ), esc_html__( 'No category selected', 'pandawoo-basic' ) );
		if ( $s[ $key ] && ! term_exists( $s[ $key ], 'product_cat' ) ) {
			printf( '<option value="%d" selected>%s</option>', $s[ $key ], esc_html__( 'Category no longer exists', 'pandawoo-basic' ) );
		}
		foreach ( is_array( $choices ) ? $choices : array() as $term ) {
			printf( '<option value="%d"%s>%s</option>', $term->term_id, selected( $s[ $key ], $term->term_id, false ), esc_html( $term->name ) );
		}
		echo '</select></label>';
	}
}
