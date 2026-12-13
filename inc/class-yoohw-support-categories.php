<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Private taxonomy for categories assigned directly to isolated topic rows. */
class YoOhw_Support_Categories {
	const TAXONOMY = 'yoohw_support_cat';
	const MENU     = 'edit-tags.php?taxonomy=' . self::TAXONOMY;
	const POLICY   = 'yoohw_isolated_category_access';

	public static function active_taxonomy(): string {
		return YoOhw_Support_Settings::uses_isolated_storage() ? self::TAXONOMY : 'category';
	}

	public static function register(): void {
		if ( ! YoOhw_Support_Settings::uses_isolated_storage() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || 'nav-menus.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core checks the corresponding nonce and term capability before acting.
			$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
			if ( ! in_array( $action, [ 'add-tag', 'delete-tag', 'inline-save-tax' ], true ) || ! current_user_can( YoOhw_Support_Capabilities::MANAGE_CATEGORIES ) ) {
				return;
			}
		}

		$manage = YoOhw_Support_Capabilities::MANAGE_CATEGORIES;
		register_taxonomy(
			self::TAXONOMY,
			[],
			[
				'labels' => [
					'name'                     => __( 'Support categories', 'yoohw-support-portal' ),
					'singular_name'            => __( 'Support category', 'yoohw-support-portal' ),
					'search_items'             => __( 'Search support categories', 'yoohw-support-portal' ),
					'all_items'                => __( 'All support categories', 'yoohw-support-portal' ),
					'edit_item'                => __( 'Edit support category', 'yoohw-support-portal' ),
					'update_item'              => __( 'Update support category', 'yoohw-support-portal' ),
					'add_new_item'             => __( 'Add new support category', 'yoohw-support-portal' ),
					'new_item_name'            => __( 'New support category name', 'yoohw-support-portal' ),
					'parent_item'              => __( 'Parent support category', 'yoohw-support-portal' ),
					'parent_field_description' => __( 'A child category also requires access to its parent categories. Move or delete the children before deleting their parent.', 'yoohw-support-portal' ),
				],
				'hierarchical'       => true,
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_menu'       => false,
				'show_in_nav_menus'  => false,
				'show_tagcloud'      => false,
				'show_in_rest'       => false,
				'rewrite'            => false,
				'query_var'          => false,
				'capabilities'       => [
					'manage_terms' => $manage,
					'edit_terms'   => $manage,
					'delete_terms' => $manage,
					'assign_terms' => 'do_not_allow',
				],
			]
		);

		add_action( 'rest_api_init', [ __CLASS__, 'hide_from_rest' ], 0 );
		add_filter( 'rest_pre_insert_nav_menu_item', [ __CLASS__, 'reject_rest_menu_item' ] );
		add_filter( 'wp_get_nav_menu_items', [ __CLASS__, 'exclude_menu_items' ] );
		add_filter( 'pre_insert_term', [ __CLASS__, 'validate_parent_on_create' ], 10, 3 );
		add_filter( 'wp_update_term_parent', [ __CLASS__, 'validate_parent_on_update' ], 20, 3 );
		add_action( 'pre_delete_term', [ __CLASS__, 'protect_parent' ], 10, 2 );
		add_filter( 'taxonomy_parent_dropdown_args', [ __CLASS__, 'parent_dropdown_args' ], 10, 2 );
		add_filter( 'manage_edit-' . self::TAXONOMY . '_columns', [ __CLASS__, 'category_columns' ] );
		add_filter( 'manage_' . self::TAXONOMY . '_custom_column', [ __CLASS__, 'category_column' ], 10, 3 );
	}

	public static function hide_from_rest(): void {
		// This also keeps generic REST menu-item routes from resolving these terms.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			unregister_taxonomy( self::TAXONOMY );
		}
	}

	public static function reject_rest_menu_item( $item ) {
		if ( is_array( $item ) && 'taxonomy' === ( $item['menu-item-type'] ?? '' )
			&& self::TAXONOMY === ( $item['menu-item-object'] ?? '' ) ) {
			return new WP_Error( 'invalid_support_category_menu_item', __( 'Support categories cannot be used as navigation menu items.', 'yoohw-support-portal' ), [ 'status' => 400 ] );
		}
		return $item;
	}

	public static function exclude_menu_items( array $items ): array {
		// Core can store a classic menu item with an explicit taxonomy even when it is unregistered.
		return array_values( array_filter( $items, static function ( $item ): bool {
			return 'taxonomy' !== $item->type || self::TAXONOMY !== $item->object;
		} ) );
	}

	public static function validate_parent_on_create( $name, string $taxonomy, $args ) {
		if ( self::TAXONOMY === $taxonomy ) {
			$parent = wp_parse_args( $args )['parent'] ?? 0;
			if ( ( ! is_int( $parent ) && ( ! is_string( $parent ) || ! ctype_digit( $parent ) ) )
				|| (int) $parent < 0 || ( (int) $parent > 0 && ! get_term( (int) $parent, $taxonomy ) instanceof WP_Term ) ) {
				return new WP_Error( 'invalid_support_category_parent', __( 'Choose a parent from Support categories.', 'yoohw-support-portal' ) );
			}
		}
		return $name;
	}

	public static function validate_parent_on_update( int $parent, int $term_id, string $taxonomy ): int {
		if ( self::TAXONOMY === $taxonomy && ( $parent < 0 || ( $parent > 0 && ! get_term( $parent, $taxonomy ) instanceof WP_Term ) ) ) {
			$term = get_term( $term_id, $taxonomy );
			return $term instanceof WP_Term ? (int) $term->parent : 0;
		}
		return $parent;
	}

	public static function parent_dropdown_args( array $args, string $taxonomy ): array {
		if ( self::TAXONOMY === $taxonomy ) {
			$args['option_none_value'] = 0;
		}
		return $args;
	}

	public static function protect_parent( int $term_id, string $taxonomy ): void {
		if ( self::TAXONOMY !== $taxonomy ) {
			return;
		}
		$children = get_terms( [ 'taxonomy' => $taxonomy, 'parent' => $term_id, 'hide_empty' => false, 'fields' => 'ids', 'number' => 1 ] );
		if ( is_wp_error( $children ) || $children ) {
			wp_die( esc_html__( 'Move or delete all child support categories before deleting their parent.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
		}
	}

	public static function category_columns( array $columns ): array {
		unset( $columns['posts'] ); // Core counts WordPress post relationships.
		$columns['yoohw_access'] = __( 'Access method', 'yoohw-support-portal' );
		return $columns;
	}

	public static function category_column( string $value, string $column, int $term_id ): string {
		if ( 'yoohw_access' !== $column ) {
			return $value;
		}
		$term   = get_term( $term_id, self::TAXONOMY );
		$policy = $term instanceof WP_Term ? self::policy( $term ) : null;
		$labels = yoohw_category_access_types();
		return esc_html( $policy ? $labels[ $policy['type'] ] : __( 'Setup required', 'yoohw-support-portal' ) );
	}

	public static function policy( WP_Term $term, bool $match_parent = true ): ?array {
		$records = get_term_meta( $term->term_id, self::POLICY, false );
		$policy  = $records[0] ?? null;
		if ( ! is_array( $policy ) || ! is_int( $policy['parent'] ?? null )
			|| ( $match_parent && (int) $term->parent !== $policy['parent'] )
			|| ! in_array( $policy['type'] ?? '', [ 'access_code', 'user_role' ], true )
			|| ! is_string( $policy['code'] ?? null ) || ! is_array( $policy['roles'] ?? null )
			|| array_filter( $policy['roles'], 'is_string' ) !== $policy['roles'] ) {
			return null;
		}
		foreach ( $records as $record ) {
			if ( $policy !== $record ) {
				return null;
			}
		}
		return $policy;
	}

	public static function allows( WP_Term $term, array $codes, int $user_id, bool $manage ): bool {
		if ( self::TAXONOMY !== $term->taxonomy ) {
			return false;
		}
		$seen = [];
		while ( $term instanceof WP_Term ) {
			$policy = self::policy( $term );
			if ( isset( $seen[ $term->term_id ] ) || ! $policy
				|| ( ! $manage && ! YoOhw_Shortcode::user_can_access_category( $codes, $term->term_id, $user_id, $policy ) ) ) {
				return false;
			}
			if ( 0 === (int) $term->parent ) {
				return true;
			}
			$seen[ $term->term_id ] = true;
			$term = get_term( $term->parent, self::TAXONOMY );
		}
		return false;
	}
}
