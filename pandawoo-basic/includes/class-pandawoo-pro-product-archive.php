<?php

defined( 'ABSPATH' ) || exit;

/** Archive products without deleting them or changing historic orders. */
final class PandaWoo_Pro_Product_Archive {
	const STATUS = 'pandawoo_archived';
	const PREVIOUS_STATUS_META = '_pandawoo_previous_status';
	private static $booted = false;

	public static function boot() {
		if ( self::$booted ) return;
		self::$booted = true;
		add_action( 'init', array( __CLASS__, 'register_status' ) );
		add_action( 'admin_init', static function () {
			register_setting( \PandaWoo\Basic\Catalog_Mode::GROUP, 'pandawoo_basic_archive_view', array( 'sanitize_callback' => static function ( $value ) {
				return in_array( $value, array( 'active', 'drafts', 'archived', 'all', 'all_except_archived' ), true ) ? $value : 'all_except_archived';
			} ) );
		} );
		add_action( 'pandawoo_shop_feature_controls', static function () {
			echo '<section class="pandawoo-basic-card"><h2>Produktverwaltung</h2><label>Produktliste beim Öffnen <select name="pandawoo_basic_archive_view">';
			foreach ( array( 'all_except_archived' => 'Alle außer archivierten', 'active' => 'Veröffentlicht', 'drafts' => 'Entwürfe', 'archived' => 'Archiviert', 'all' => 'Alle einschließlich Archiv' ) as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, self::default_view(), false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label></section>';
		} );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_product_list' ), 8 );
		add_filter( 'views_edit-product', array( __CLASS__, 'product_views' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 20, 2 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 20, 2 );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk_action' ), 20, 3 );
		add_action( 'admin_post_pandawoo_archive_product', array( __CLASS__, 'archive_product' ) );
		add_action( 'admin_post_pandawoo_restore_product', array( __CLASS__, 'restore_product' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	public static function register_status() {
		$label_count = array(
			'singular' => __( 'Archived <span class="count">(%s)</span>', 'pandawoo-pro' ),
			'plural'   => __( 'Archived <span class="count">(%s)</span>', 'pandawoo-pro' ),
			'context'  => null,
			'domain'   => 'pandawoo-pro',
		);
		register_post_status(
			self::STATUS,
			array(
				'label'                     => __( 'Archived', 'pandawoo-pro' ),
				'public'                    => false,
				'internal'                  => false,
				'protected'                 => true,
				'private'                   => false,
				'exclude_from_search'       => true,
				'publicly_queryable'        => false,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => true,
				'label_count'               => $label_count,
			)
		);
	}

	public static function default_view() {
		$settings = (array) get_option( 'contactpanda_woocommerce_settings', array() );
		$view = sanitize_key( get_option( 'pandawoo_basic_archive_view', $settings['product_list_default'] ?? 'all_except_archived' ) );
		return in_array( $view, array( 'active', 'all_except_archived', 'all', 'drafts', 'archived' ), true ) ? $view : 'all_except_archived';
	}

	public static function statuses_for_view( $view ) {
		$view = sanitize_key( $view );
		$non_archived = array( 'publish', 'future', 'draft', 'pending', 'private' );
		if ( 'active' === $view ) return 'publish';
		if ( 'drafts' === $view ) return 'draft';
		if ( 'archived' === $view ) return self::STATUS;
		if ( 'all' === $view ) return array_merge( $non_archived, array( self::STATUS ) );
		return $non_archived;
	}

	public static function filter_product_list( $query ) {
		global $pagenow;
		if ( ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) return;
		if ( isset( $_GET['post_status'] ) && '' !== sanitize_key( wp_unslash( $_GET['post_status'] ) ) ) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$requested = sanitize_key( wp_unslash( $_GET['pandawoo_product_view'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$view = in_array( $requested, array( 'all', 'all_except_archived' ), true ) ? $requested : self::default_view();
		$query->set( 'post_status', self::statuses_for_view( $view ) );
	}

	private static function view_count( $counts, $statuses ) {
		$total = 0;
		foreach ( (array) $statuses as $status ) $total += absint( $counts->{$status} ?? 0 );
		return $total;
	}

	private static function view_link( $label, $count, $args, $current ) {
		$url = add_query_arg( array_merge( array( 'post_type' => 'product' ), $args ), admin_url( 'edit.php' ) );
		return '<a href="' . esc_url( $url ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . esc_html( number_format_i18n( $count ) ) . ')</span></a>';
	}

	public static function product_views( $views ) {
		$counts = wp_count_posts( 'product', 'readable' );
		$requested_status = sanitize_key( wp_unslash( $_GET['post_status'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list state.
		$requested_view = sanitize_key( wp_unslash( $_GET['pandawoo_product_view'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list state.
		$default = self::default_view();
		$implicit = ! $requested_status && ! $requested_view;
		$non_archived = self::statuses_for_view( 'all_except_archived' );
		$all = self::statuses_for_view( 'all' );

		foreach ( $views as $key => $view ) $views[ $key ] = preg_replace( '/\s+(?:class="current"|aria-current="page")/', '', $view );
		$views['all'] = self::view_link( __( 'All products', 'pandawoo-pro' ), self::view_count( $counts, $all ), array( 'pandawoo_product_view' => 'all' ), 'all' === $requested_view || ( $implicit && 'all' === $default ) );
		$views['pandawoo_non_archived'] = self::view_link( __( 'All except archived', 'pandawoo-pro' ), self::view_count( $counts, $non_archived ), array( 'pandawoo_product_view' => 'all_except_archived' ), 'all_except_archived' === $requested_view || ( $implicit && 'all_except_archived' === $default ) );
		$views[ self::STATUS ] = self::view_link( __( 'Archived', 'pandawoo-pro' ), absint( $counts->{self::STATUS} ?? 0 ), array( 'post_status' => self::STATUS ), self::STATUS === $requested_status || ( $implicit && 'archived' === $default ) );

		$active_key = '';
		if ( $requested_status && isset( $views[ $requested_status ] ) ) $active_key = $requested_status;
		elseif ( $implicit && 'active' === $default ) $active_key = 'publish';
		elseif ( $implicit && 'drafts' === $default ) $active_key = 'draft';
		if ( $active_key && isset( $views[ $active_key ] ) ) $views[ $active_key ] = preg_replace( '/<a\s+/', '<a class="current" aria-current="page" ', $views[ $active_key ], 1 );
		return $views;
	}

	private static function action_url( $product_id, $restore = false ) {
		$action = $restore ? 'pandawoo_restore_product' : 'pandawoo_archive_product';
		return wp_nonce_url( add_query_arg( array( 'action' => $action, 'product_id' => absint( $product_id ) ), admin_url( 'admin-post.php' ) ), $action . '_' . absint( $product_id ) );
	}

	public static function row_actions( $actions, $post ) {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) return $actions;
		if ( self::STATUS === $post->post_status ) $actions['pandawoo_restore'] = '<a href="' . esc_url( self::action_url( $post->ID, true ) ) . '">' . esc_html__( 'Reactivate', 'pandawoo-pro' ) . '</a>';
		elseif ( ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) $actions['pandawoo_archive'] = '<a href="' . esc_url( self::action_url( $post->ID ) ) . '">' . esc_html__( 'Archive', 'pandawoo-pro' ) . '</a>';
		return $actions;
	}

	public static function post_states( $states, $post ) {
		if ( $post instanceof WP_Post && 'product' === $post->post_type && self::STATUS === $post->post_status ) $states['pandawoo_archived'] = __( 'Archived', 'pandawoo-pro' );
		return $states;
	}

	public static function bulk_actions( $actions ) {
		$actions['pandawoo_archive'] = __( 'Archive', 'pandawoo-pro' );
		$actions['pandawoo_restore'] = __( 'Reactivate', 'pandawoo-pro' );
		return $actions;
	}

	private static function change_status( $product_id, $restore ) {
		$product_id = absint( $product_id );
		if ( ! $product_id || 'product' !== get_post_type( $product_id ) || ! current_user_can( 'edit_post', $product_id ) ) return false;
		$current = get_post_status( $product_id );
		if ( $restore ) {
			if ( self::STATUS !== $current ) return false;
			$previous = sanitize_key( get_post_meta( $product_id, self::PREVIOUS_STATUS_META, true ) );
			if ( ! in_array( $previous, array( 'publish', 'future', 'draft', 'pending', 'private' ), true ) ) $previous = 'draft';
			$result = wp_update_post( array( 'ID' => $product_id, 'post_status' => $previous ), true );
			if ( ! is_wp_error( $result ) ) delete_post_meta( $product_id, self::PREVIOUS_STATUS_META );
			return ! is_wp_error( $result );
		}
		if ( self::STATUS === $current || ! in_array( $current, array( 'publish', 'future', 'draft', 'pending', 'private' ), true ) ) return false;
		update_post_meta( $product_id, self::PREVIOUS_STATUS_META, $current );
		$result = wp_update_post( array( 'ID' => $product_id, 'post_status' => self::STATUS ), true );
		return ! is_wp_error( $result );
	}

	private static function return_url( $notice, $count = 1 ) {
		$url = wp_get_referer();
		if ( ! $url ) $url = add_query_arg( 'post_type', 'product', admin_url( 'edit.php' ) );
		return add_query_arg( array( 'pandawoo_archive_notice' => sanitize_key( $notice ), 'pandawoo_archive_count' => absint( $count ) ), $url );
	}

	public static function archive_product() {
		$product_id = absint( $_GET['product_id'] ?? 0 );
		check_admin_referer( 'pandawoo_archive_product_' . $product_id );
		$ok = self::change_status( $product_id, false );
		wp_safe_redirect( self::return_url( $ok ? 'archived' : 'failed' ) ); exit;
	}

	public static function restore_product() {
		$product_id = absint( $_GET['product_id'] ?? 0 );
		check_admin_referer( 'pandawoo_restore_product_' . $product_id );
		$ok = self::change_status( $product_id, true );
		wp_safe_redirect( self::return_url( $ok ? 'restored' : 'failed' ) ); exit;
	}

	public static function handle_bulk_action( $redirect, $action, $product_ids ) {
		if ( ! in_array( $action, array( 'pandawoo_archive', 'pandawoo_restore' ), true ) ) return $redirect;
		$count = 0;
		foreach ( array_map( 'absint', (array) $product_ids ) as $product_id ) {
			if ( self::change_status( $product_id, 'pandawoo_restore' === $action ) ) $count++;
		}
		return add_query_arg( array( 'pandawoo_archive_notice' => 'pandawoo_restore' === $action ? 'restored' : 'archived', 'pandawoo_archive_count' => $count ), $redirect );
	}

	public static function admin_notice() {
		$notice = sanitize_key( wp_unslash( $_GET['pandawoo_archive_notice'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only result message.
		if ( ! $notice ) return;
		$count = absint( $_GET['pandawoo_archive_count'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only result message.
		$messages = array(
			'archived' => sprintf( __( 'Archived products: %d', 'pandawoo-pro' ), $count ),
			'restored' => sprintf( __( 'Reactivated products: %d', 'pandawoo-pro' ), $count ),
			'failed'   => __( 'The product status could not be changed.', 'pandawoo-pro' ),
		);
		if ( ! isset( $messages[ $notice ] ) ) return;
		echo '<div class="notice ' . ( 'failed' === $notice ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $messages[ $notice ] ) . '</p></div>';
	}
}
