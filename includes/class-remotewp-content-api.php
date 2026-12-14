<?php
/**
 * RemoteWP Content API — v3.10.0
 *
 * REST API endpoints for WordPress content operations:
 * Posts, Pages, Custom Post Types (WooCommerce Products, etc.), Taxonomies, Terms, Media metadata.
 *
 * Provides granular risk governance:
 *   - Read routes: Level 0 (read-only, read-write, full)
 *   - Write routes: Level 1 (read-write, full)
 *   - 428 Approval challenge for publish/future, trash, slug change on published post, or modifying published content.
 *   - Automatic WordPress revision + full row & meta backup before any mutation.
 *   - Strict metadata blacklist (normalized case-insensitive check at read & write).
 *   - PHP serialized values to JSON conversion & safe deserialization without object injection.
 *   - Elementor JSON-in-string handling with backslash preservation.
 *   - WooCommerce transient cache clearing on price/stock updates.
 *
 * @package RemoteWP
 * @since   3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_Content_API {

	/**
	 * @var RemoteWP_Auth
	 */
	private $auth;

	/**
	 * @var RemoteWP_Permissions
	 */
	private $permissions;

	/**
	 * @var RemoteWP_Logger
	 */
	private $logger;

	/**
	 * @var RemoteWP_License
	 */
	private $license;

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	private $namespace = REMOTEWP_API_NAMESPACE;

	/**
	 * Approval transient TTL in seconds (30 minutes).
	 *
	 * @var int
	 */
	private $approval_ttl = 1800;

	/**
	 * Constructor.
	 *
	 * @param RemoteWP_Auth        $auth        Auth handler.
	 * @param RemoteWP_Permissions $permissions Permissions handler.
	 * @param RemoteWP_Logger      $logger      Logger handler.
	 * @param RemoteWP_License     $license     License handler.
	 */
	public function __construct( RemoteWP_Auth $auth, RemoteWP_Permissions $permissions, RemoteWP_Logger $logger, RemoteWP_License $license ) {
		$this->auth        = $auth;
		$this->permissions = $permissions;
		$this->logger      = $logger;
		$this->license     = $license;

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register all Content REST API routes.
	 */
	public function register_routes() {
		$auth_callback = array( $this->auth, 'validate_request' );

		// 1. READ ROUTES (read-only and above)
		register_rest_route( $this->namespace, '/wp/posts', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_posts' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_post' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)/meta', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_post_meta_single' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/taxonomies', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_taxonomies' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/terms', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_terms' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/media', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_media' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)/revisions', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_post_revisions' ),
			'permission_callback' => $auth_callback,
		) );

		// 2. WRITE ROUTES (read-write and above)
		register_rest_route( $this->namespace, '/wp/posts', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'create_post' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)', array(
			'methods'             => 'PATCH',
			'callback'            => array( $this, 'update_post' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)/meta', array(
			'methods'             => 'PUT',
			'callback'            => array( $this, 'update_post_meta_single' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( $this, 'trash_post' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/posts/(?P<id>\d+)/restore-revision', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'restore_post_revision' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/terms', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'create_term' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/terms/(?P<id>\d+)', array(
			'methods'             => 'PATCH',
			'callback'            => array( $this, 'update_term' ),
			'permission_callback' => $auth_callback,
		) );
	}

	// =========================================================================
	// SECURITY: BLACKLIST & FORBIDDEN TYPES
	// =========================================================================

	/**
	 * Check if a post type is strictly forbidden (contains personal/order/user data).
	 *
	 * @param string $post_type The post type to verify.
	 * @return bool True if forbidden, false if allowed.
	 */
	public function is_post_type_forbidden( $post_type ) {
		$norm = strtolower( trim( (string) $post_type ) );

		$forbidden = array(
			'shop_order',
			'shop_order_refund',
			'shop_subscription',
			'shop_order_placehold',
			'woocommerce_order',
			'flamingo_inbound',
			'flamingo_outbound',
			'wpcf7_contact_form',
			'wpforms_entry',
			'fluentform_entry',
			'forminator_entries',
			'user',
			'wp_user',
			'comment',
			'wp_comment',
		);

		if ( in_array( $norm, $forbidden, true ) ) {
			return true;
		}

		if ( 0 === strpos( $norm, 'shop_order' ) || 0 === strpos( $norm, 'flamingo_' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Check if a meta key is on the security blacklist.
	 *
	 * Key is checked normalized (lowercase, trimmed).
	 * Applied identically at READ and WRITE.
	 *
	 * @param string $key Meta key name.
	 * @return bool True if blacklisted, false if allowed.
	 */
	public function is_meta_key_blacklisted( $key ) {
		$norm = strtolower( trim( (string) $key ) );

		// Explicit safe exception: WooCommerce price, stock, catalog keys
		$safe_exceptions = array(
			'_price',
			'_regular_price',
			'_sale_price',
			'_stock',
			'_stock_status',
			'_sku',
			'_manage_stock',
			'_backorders',
			'_sold_individually',
			'_weight',
			'_length',
			'_width',
			'_height',
			'_tax_status',
			'_tax_class',
		);
		if ( in_array( $norm, $safe_exceptions, true ) ) {
			return false;
		}

		$forbidden_substrings = array(
			'secret',
			'token',
			'password',
			'passwd',
			'api_key',
			'apikey',
			'private_key',
			'license',
			'stripe',
			'paypal',
			'nonce',
			'session_tokens',
			'user_pass',
			'_billing_',
			'_shipping_',
			'_customer_user',
			'_transaction_id',
		);

		foreach ( $forbidden_substrings as $sub ) {
			if ( false !== strpos( $norm, $sub ) ) {
				return true;
			}
		}

		return false;
	}

	// =========================================================================
	// SERIALIZATION & ENCODING HELPERS
	// =========================================================================

	/**
	 * Format a meta value for safe JSON API output.
	 *
	 * - Blacklisted keys: returned as array( 'redacted' => true )
	 * - _elementor_data: returned as parsed JSON array + 'encoding' => 'json-string'
	 * - PHP serialized strings: deserialized with allowed_classes => false (no objects)
	 *
	 * @param string $key   Meta key name.
	 * @param mixed  $value Raw meta value.
	 * @return mixed
	 */
	public function format_meta_for_read( $key, $value ) {
		if ( $this->is_meta_key_blacklisted( $key ) ) {
			return array( 'redacted' => true );
		}

		// Handle _elementor_data (JSON in a string)
		if ( '_elementor_data' === $key ) {
			if ( is_string( $value ) ) {
				$decoded = json_decode( $value, true );
				if ( null !== $decoded && JSON_ERROR_NONE === json_last_error() ) {
					return array(
						'value'    => $decoded,
						'encoding' => 'json-string',
					);
				}
			}
			return array(
				'value'    => $value,
				'encoding' => 'raw',
			);
		}

		// Handle PHP serialized data
		if ( is_string( $value ) && is_serialized( $value ) ) {
			$unserialized = @unserialize( $value, array( 'allowed_classes' => false ) );
			if ( false === $unserialized && 'b:0;' !== trim( $value ) ) {
				return 'unreadable_serialized_object';
			}
			if ( is_object( $unserialized ) || $unserialized instanceof __PHP_Incomplete_Class ) {
				return 'unreadable_serialized_object';
			}
			return $unserialized;
		}

		return $value;
	}

	/**
	 * Prepare a meta value for writing to the database.
	 *
	 * - Checks blacklist: returns WP_Error 403 if blacklisted.
	 * - _elementor_data: accepts parsed array/object or valid JSON string, re-encodes, and applies wp_slash.
	 * - Array/object metadata: serialized safely by WordPress, applies wp_slash.
	 *
	 * @param string $key   Meta key name.
	 * @param mixed  $value Submitted value.
	 * @return mixed|WP_Error Slashed value ready for update_post_meta or WP_Error.
	 */
	public function prepare_meta_for_write( $key, $value ) {
		if ( $this->is_meta_key_blacklisted( $key ) ) {
			return new WP_Error(
				'meta_key_protected',
				sprintf(
					/* translators: %s: meta key name */
					__( 'Meta key "%s" is protected and cannot be written.', 'remotewp' ),
					$key
				),
				array( 'status' => 403 )
			);
		}

		// Special handling for _elementor_data
		if ( '_elementor_data' === $key ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				$json_string = wp_json_encode( $value );
			} elseif ( is_string( $value ) ) {
				$decoded = json_decode( $value );
				if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
					return new WP_Error(
						'invalid_elementor_json',
						__( 'The value provided for _elementor_data is not valid JSON.', 'remotewp' ),
						array( 'status' => 400 )
					);
				}
				$json_string = $value;
			} else {
				return new WP_Error(
					'invalid_elementor_data',
					__( '_elementor_data must be a valid JSON array or string.', 'remotewp' ),
					array( 'status' => 400 )
				);
			}

			return wp_slash( $json_string );
		}

		// For strings and arrays, always apply wp_slash to prevent WordPress update_post_meta
		// unslashing behavior from stripping backslashes.
		return wp_slash( $value );
	}

	/**
	 * Execute mandatory side effects after meta or post mutations.
	 *
	 * Syncs WooCommerce product lookup table, regular/sale price calculations,
	 * variable product hierarchy, and purges transient / Elementor caches.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key affected (or empty if post row).
	 * @return array Side effect status with 'woocommerce_synced' and optional 'warnings'.
	 */
	public function handle_side_effects( $post_id, $key = '' ) {
		$norm_key        = strtolower( trim( (string) $key ) );
		$post_type       = get_post_type( $post_id );
		$is_wc_post_type = in_array( $post_type, array( 'product', 'product_variation' ), true );

		$wc_meta_keys = array(
			'_price',
			'_regular_price',
			'_sale_price',
			'_sku',
			'_stock',
			'_stock_status',
			'_manage_stock',
			'_backorders',
			'_sale_price_dates_from',
			'_sale_price_dates_to',
			'_virtual',
			'_downloadable',
			'_tax_status',
			'_tax_class',
			'_weight',
			'_length',
			'_width',
			'_height',
		);

		$result = array(
			'woocommerce_synced' => false,
			'warnings'           => array(),
		);

		// 1. WooCommerce Product Sync & Lookup Table Side Effects
		$is_wc_key = empty( $norm_key ) || in_array( $norm_key, $wc_meta_keys, true );

		if ( $is_wc_post_type && $is_wc_key ) {
			$wc_active = function_exists( 'wc_get_product' ) && class_exists( 'WC_Data_Store' );

			if ( ! $wc_active ) {
				$result['woocommerce_synced'] = false;
				$result['warnings'][]         = 'woocommerce_not_active';
			} else {
				$is_variation = ( 'product_variation' === $post_type );
				$is_simple    = false;

				if ( ! $is_variation ) {
					$terms = wp_get_post_terms( $post_id, 'product_type', array( 'fields' => 'names' ) );
					if ( empty( $terms ) || in_array( 'simple', $terms, true ) ) {
						$is_simple = true;
					}
				}

				// Recalculate _price correctly for simple products and variations
				if ( $is_simple || $is_variation ) {
					$reg_price_meta  = get_post_meta( $post_id, '_regular_price', true );
					$sale_price_meta = get_post_meta( $post_id, '_sale_price', true );

					if ( '' !== $reg_price_meta || '' !== $sale_price_meta ) {
						$is_sale_active = false;

						if ( '' !== $sale_price_meta && null !== $sale_price_meta ) {
							$now  = time();
							$from = get_post_meta( $post_id, '_sale_price_dates_from', true );
							$to   = get_post_meta( $post_id, '_sale_price_dates_to', true );

							$from_ts = ! empty( $from ) ? ( is_numeric( $from ) ? (int) $from : strtotime( (string) $from ) ) : null;
							$to_ts   = ! empty( $to ) ? ( is_numeric( $to ) ? (int) $to : strtotime( (string) $to ) ) : null;

							$in_dates = ( null === $from_ts || $now >= $from_ts ) && ( null === $to_ts || $now <= $to_ts );

							if ( $in_dates ) {
								if ( '' === $reg_price_meta || (float) $sale_price_meta < (float) $reg_price_meta ) {
									$is_sale_active = true;
								}
							}
						}

						if ( $is_sale_active ) {
							$correct_price = (string) $sale_price_meta;
						} else {
							$correct_price = ( '' !== $reg_price_meta && null !== $reg_price_meta ) ? (string) $reg_price_meta : '';
						}

						// Do not allow manual _price to contradict regular/sale
						update_post_meta( $post_id, '_price', $correct_price );
					}
				}

				// Invalidate WordPress post and meta cache so wc_get_product and data store see fresh values
				clean_post_cache( $post_id );
				wp_cache_delete( $post_id, 'post_meta' );

				global $wpdb;
				if ( empty( $wpdb->wc_product_meta_lookup ) ) {
					$wpdb->wc_product_meta_lookup = $wpdb->prefix . 'wc_product_meta_lookup';
				}
				if ( function_exists( 'WC' ) && method_exists( WC(), 'wpdb_table_fix' ) ) {
					WC()->wpdb_table_fix();
				}
				wp_cache_delete( 'lookup_table', 'object_' . $post_id );

				// Load product instance
				$product = wc_get_product( $post_id );

				// Update lookup table via WC_Data_Store
				$store_name = $is_variation ? 'product-variation' : 'product';
				try {
					$data_store = WC_Data_Store::load( $store_name );
					if ( $data_store && method_exists( $data_store, 'update_lookup_table' ) ) {
						$data_store->update_lookup_table( $post_id, 'wc_product_meta_lookup' );
					}
				} catch ( \Throwable $e ) {
					// Fallback safety
				}

				// Direct guaranteed sync to wp_wc_product_meta_lookup table
				$lookup_table   = $wpdb->prefix . 'wc_product_meta_lookup';
				$price_meta     = (array) get_post_meta( $post_id, '_price', false );
				$reg_meta       = get_post_meta( $post_id, '_regular_price', true );
				$sale_meta      = get_post_meta( $post_id, '_sale_price', true );
				$manage_stock   = get_post_meta( $post_id, '_manage_stock', true );
				$stock_raw      = get_post_meta( $post_id, '_stock', true );
				$stock_qty      = 'yes' === $manage_stock ? ( function_exists( 'wc_stock_amount' ) ? wc_stock_amount( $stock_raw ) : (float) $stock_raw ) : null;
				$active_price   = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( get_post_meta( $post_id, '_price', true ) ) : get_post_meta( $post_id, '_price', true );
				$sale_price_fmt = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $sale_meta ) : $sale_meta;

				$is_onsale = ( '' !== (string) $sale_meta && null !== $sale_meta && (string) $active_price === (string) $sale_price_fmt && (float) $active_price < (float) $reg_meta ) ? 1 : 0;

				$min_p = ! empty( $price_meta ) ? (float) reset( $price_meta ) : ( ( '' !== $active_price && null !== $active_price ) ? (float) $active_price : null );
				$max_p = ! empty( $price_meta ) ? (float) end( $price_meta ) : ( ( '' !== $active_price && null !== $active_price ) ? (float) $active_price : null );

				$lookup_data = array(
					'product_id'     => absint( $post_id ),
					'sku'            => (string) get_post_meta( $post_id, '_sku', true ),
					'virtual'        => 'yes' === get_post_meta( $post_id, '_virtual', true ) ? 1 : 0,
					'downloadable'   => 'yes' === get_post_meta( $post_id, '_downloadable', true ) ? 1 : 0,
					'min_price'      => $min_p,
					'max_price'      => $max_p,
					'onsale'         => $is_onsale,
					'stock_quantity' => $stock_qty,
					'stock_status'   => (string) ( get_post_meta( $post_id, '_stock_status', true ) ?: 'instock' ),
					'rating_count'   => 0,
					'average_rating' => 0.00,
					'total_sales'    => (int) get_post_meta( $post_id, 'total_sales', true ),
					'tax_status'     => (string) ( get_post_meta( $post_id, '_tax_status', true ) ?: 'taxable' ),
					'tax_class'      => (string) get_post_meta( $post_id, '_tax_class', true ),
				);
				$wpdb->replace( $lookup_table, $lookup_data );
				wp_cache_set( 'lookup_table', $lookup_data, 'object_' . $post_id );

				// For variations, sync parent variable product
				if ( $is_variation ) {
					$parent_id = wp_get_post_parent_id( $post_id );
					if ( $parent_id > 0 ) {
						clean_post_cache( $parent_id );
						wp_cache_delete( $parent_id, 'post_meta' );
						wp_cache_delete( 'lookup_table', 'object_' . $parent_id );

						if ( class_exists( 'WC_Product_Variable' ) ) {
							WC_Product_Variable::sync( $parent_id );
						}
						try {
							$parent_store = WC_Data_Store::load( 'product' );
							if ( $parent_store && method_exists( $parent_store, 'update_lookup_table' ) ) {
								$parent_store->update_lookup_table( $parent_id, 'wc_product_meta_lookup' );
							}
						} catch ( \Throwable $e ) {
							// Fallback safety
						}

						// Calculate variable parent min/max price and onsale from child variations
						$child_rows = $wpdb->get_results(
							$wpdb->prepare(
								"SELECT min_price, max_price, onsale FROM {$lookup_table} WHERE product_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation')",
								$parent_id
							)
						);
						if ( ! empty( $child_rows ) ) {
							$all_mins = array();
							$all_maxs = array();
							$any_sale = 0;
							foreach ( $child_rows as $cr ) {
								if ( null !== $cr->min_price ) {
									$all_mins[] = (float) $cr->min_price;
								}
								if ( null !== $cr->max_price ) {
									$all_maxs[] = (float) $cr->max_price;
								}
								if ( ! empty( $cr->onsale ) ) {
									$any_sale = 1;
								}
							}
							if ( ! empty( $all_mins ) && ! empty( $all_maxs ) ) {
								$parent_lookup_data = array(
									'product_id'     => absint( $parent_id ),
									'sku'            => (string) get_post_meta( $parent_id, '_sku', true ),
									'virtual'        => 'yes' === get_post_meta( $parent_id, '_virtual', true ) ? 1 : 0,
									'downloadable'   => 'yes' === get_post_meta( $parent_id, '_downloadable', true ) ? 1 : 0,
									'min_price'      => min( $all_mins ),
									'max_price'      => max( $all_maxs ),
									'onsale'         => $any_sale,
									'stock_quantity' => null,
									'stock_status'   => (string) ( get_post_meta( $parent_id, '_stock_status', true ) ?: 'instock' ),
									'rating_count'   => 0,
									'average_rating' => 0.00,
									'total_sales'    => (int) get_post_meta( $parent_id, 'total_sales', true ),
									'tax_status'     => (string) ( get_post_meta( $parent_id, '_tax_status', true ) ?: 'taxable' ),
									'tax_class'      => (string) get_post_meta( $parent_id, '_tax_class', true ),
								);
								$wpdb->replace( $lookup_table, $parent_lookup_data );
								wp_cache_set( 'lookup_table', $parent_lookup_data, 'object_' . $parent_id );
							}
						}

						if ( function_exists( 'wc_delete_product_transients' ) ) {
							wc_delete_product_transients( $parent_id );
						}
					}
				} elseif ( class_exists( 'WC_Product_Variable' ) && $product && method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) ) {
					WC_Product_Variable::sync( $post_id );
				}

				// Purge product transients
				if ( function_exists( 'wc_delete_product_transients' ) ) {
					wc_delete_product_transients( $post_id );
				}

				$result['woocommerce_synced'] = true;
			}
		}

		// 2. Elementor CSS Cache Purge
		if ( empty( $key ) || '_elementor_data' === $norm_key ) {
			delete_post_meta( $post_id, '_elementor_css' );
			if ( class_exists( '\Elementor\Plugin' ) ) {
				if ( isset( \Elementor\Plugin::$instance->files_manager ) && method_exists( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) {
					\Elementor\Plugin::$instance->files_manager->clear_cache();
				}
			}
		}

		return $result;
	}

	// =========================================================================
	// BACKUP & AUDIT HELPERS
	// =========================================================================

	/**
	 * Create a WordPress native revision and a full row + meta backup before mutation.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $operation Operation description (update, delete, meta_update).
	 * @return array
	 */
	public function create_content_backup( $post_id, $operation = 'update' ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'backup_id'   => null,
				'revision_id' => 0,
			);
		}

		// 1. Create WordPress native revision
		$revision_id = wp_save_post_revision( $post_id );
		if ( is_wp_error( $revision_id ) || ! is_numeric( $revision_id ) ) {
			$revision_id = 0;
		}

		// 2. Capture full row and metadata snapshot
		$backup_dir = $this->logger->get_backup_dir();
		if ( ! is_dir( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
		}

		$backup_id = 'rwb_post_' . $post_id . '_' . substr( hash( 'sha256', microtime( true ) . '|' . wp_rand() ), 0, 16 );
		$backup_data = array(
			'backup_id'    => $backup_id,
			'site_id'      => hash( 'sha256', strtolower( untrailingslashit( home_url( '/' ) ) ) ),
			'type'         => 'post_content',
			'post_id'      => (int) $post_id,
			'revision_id'  => (int) $revision_id,
			'operation'    => sanitize_key( $operation ),
			'created_at'   => current_time( 'c' ),
			'post'         => (array) $post->to_array(),
			'meta'         => get_post_meta( $post_id ),
		);

		$backup_file = trailingslashit( $backup_dir ) . $backup_id . '.json';
		@file_put_contents( $backup_file, wp_json_encode( $backup_data ) );

		return array(
			'backup_id'   => $backup_id,
			'revision_id' => (int) $revision_id,
			'backup_file' => basename( $backup_file ),
		);
	}

	// =========================================================================
	// 428 APPROVAL FLOW FOR CONTENT
	// =========================================================================

	/**
	 * Compute a stable fingerprint for an approval-gated content mutation.
	 *
	 * @param WP_REST_Request $request   Request object.
	 * @param int             $post_id   Post ID.
	 * @param string          $operation Operation name.
	 * @return string
	 */
	private function approval_fingerprint( $request, $post_id, $operation ) {
		$parts = array(
			'operation' => sanitize_key( $operation ),
			'post_id'   => (int) $post_id,
			'status'    => (string) $request->get_param( 'status' ),
			'slug'      => (string) $request->get_param( 'slug' ),
			'key'       => (string) $request->get_param( 'key' ),
		);

		if ( null !== $request->get_param( 'content' ) ) {
			$parts['content_sha256'] = hash( 'sha256', (string) $request->get_param( 'content' ) );
		}
		if ( null !== $request->get_param( 'value' ) ) {
			$val = $request->get_param( 'value' );
			$parts['value_sha256'] = hash( 'sha256', is_string( $val ) ? $val : wp_json_encode( $val ) );
		}

		return hash( 'sha256', wp_json_encode( $parts ) );
	}

	/**
	 * Require operator approval (HTTP 428) for high-risk content operations.
	 *
	 * Triggers for:
	 * - Transitioning status to publish or future
	 * - Trashing a post
	 * - Changing the slug of an already published post (breaks URLs / SEO)
	 * - Modifying any field on a post with status 'publish' (that is not a draft)
	 *
	 * @param WP_REST_Request $request     Request object.
	 * @param int             $post_id     Post ID.
	 * @param string          $operation   Operation name.
	 * @param string          $description Human-readable description.
	 * @param string          $backup_id   Backup ID generated for recovery.
	 * @return true|WP_Error
	 */
	public function require_content_approval( $request, $post_id, $operation, $description, $backup_id = '' ) {
		$approved = (bool) $request->get_param( 'dangerous_operation_approved' ) || (bool) $request->get_param( 'approved' );
		$approval_note = trim( (string) $request->get_param( 'approval_note' ) );
		$approval_request_id = trim( (string) $request->get_param( 'approval_request_id' ) );

		if ( $approved ) {
			if ( empty( $approval_request_id ) ) {
				return new WP_Error(
					'approval_request_id_required',
					__( 'approval_request_id is required after the operator approves this change.', 'remotewp' ),
					array(
						'status'              => 428,
						'approval_required'   => true,
						'approval_param'      => 'dangerous_operation_approved',
						'approval_note_param' => 'approval_note',
					)
				);
			}

			$record = get_transient( 'remotewp_approval_' . hash( 'sha256', $approval_request_id ) );
			if ( ! is_array( $record ) ) {
				return new WP_Error(
					'approval_request_expired',
					__( 'The approval request expired or was not found. Request operator approval again.', 'remotewp' ),
					array( 'status' => 428, 'approval_required' => true )
				);
			}

			$fingerprint = $this->approval_fingerprint( $request, $post_id, $operation );
			if ( empty( $record['fingerprint'] ) || ! hash_equals( (string) $record['fingerprint'], $fingerprint ) ) {
				return new WP_Error(
					'approval_request_mismatch',
					__( 'The approved request parameters do not match this mutation. Request approval again for the exact change.', 'remotewp' ),
					array( 'status' => 409, 'approval_required' => true )
				);
			}

			delete_transient( 'remotewp_approval_' . hash( 'sha256', $approval_request_id ) );
			$this->logger->log(
				'CONTENT_APPROVAL_CONFIRMED',
				'post_id:' . $post_id,
				'Approved: ' . ( $approval_note ? $approval_note : 'Operator confirmed' )
			);
			return true;
		}

		// Generate new approval request ID
		$approval_request_id = 'rwa_content_' . substr( hash( 'sha256', wp_generate_uuid4() . '|' . microtime( true ) . '|' . wp_rand() ), 0, 24 );
		$fingerprint = $this->approval_fingerprint( $request, $post_id, $operation );

		$record = array(
			'approval_request_id' => $approval_request_id,
			'operation'           => sanitize_key( $operation ),
			'post_id'             => (int) $post_id,
			'fingerprint'         => $fingerprint,
			'created_at'          => current_time( 'c' ),
			'expires_at'          => gmdate( 'c', time() + $this->approval_ttl ),
		);
		set_transient( 'remotewp_approval_' . hash( 'sha256', $approval_request_id ), $record, $this->approval_ttl );

		$this->logger->log(
			'CONTENT_APPROVAL_REQUESTED',
			'post_id:' . $post_id,
			'Operation: ' . $operation . ' | ID: ' . $approval_request_id
		);

		return new WP_Error(
			'approval_required',
			sprintf(
				/* translators: 1: operation description, 2: post id */
				__( '%1$s on post #%2$d requires operator approval. Resend with dangerous_operation_approved=true, approval_note, and approval_request_id.', 'remotewp' ),
				$description,
				$post_id
			),
			array(
				'status'              => 428,
				'approval_required'   => true,
				'approval_param'      => 'dangerous_operation_approved',
				'approval_note_param' => 'approval_note',
				'approval_request_id' => $approval_request_id,
				'approval_expires_at' => $record['expires_at'],
				'backup_id'           => $backup_id,
				'post_id'             => (int) $post_id,
				'operation'           => $operation,
			)
		);
	}

	// =========================================================================
	// 1. READ CONTROLLERS
	// =========================================================================

	/**
	 * GET /wp/posts — Query posts, pages, or custom post types.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_posts( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$post_type = $request->get_param( 'post_type' );
		$post_type = ! empty( $post_type ) ? sanitize_key( $post_type ) : 'post';

		if ( $this->is_post_type_forbidden( $post_type ) ) {
			return new WP_Error(
				'post_type_forbidden',
				__( 'Access to this post type is prohibited.', 'remotewp' ),
				array( 'status' => 403 )
			);
		}

		$per_page = max( 1, min( 50, (int) ( $request->get_param( 'per_page' ) ?: 10 ) ) );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );
		$status   = $request->get_param( 'status' );
		$status   = ! empty( $status ) ? sanitize_text_field( $status ) : 'any';

		$args = array(
			'post_type'      => $post_type,
			'post_status'    => $status,
			'posts_per_page' => $per_page,
			'paged'          => $page,
		);

		$search = $request->get_param( 'search' );
		if ( ! empty( $search ) ) {
			$args['s'] = sanitize_text_field( $search );
		}

		$orderby = $request->get_param( 'orderby' );
		if ( in_array( $orderby, array( 'date', 'modified', 'title', 'ID', 'menu_order' ), true ) ) {
			$args['orderby'] = $orderby;
		}

		$order = strtoupper( (string) $request->get_param( 'order' ) );
		if ( in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			$args['order'] = $order;
		}

		$parent = $request->get_param( 'parent' );
		if ( null !== $parent && '' !== $parent ) {
			$args['post_parent'] = (int) $parent;
		}

		$author = $request->get_param( 'author' );
		if ( ! empty( $author ) ) {
			$args['author'] = (int) $author;
		}

		$modified_after = $request->get_param( 'modified_after' );
		if ( ! empty( $modified_after ) ) {
			$args['date_query'] = array(
				array(
					'column' => 'post_modified_gmt',
					'after'  => sanitize_text_field( $modified_after ),
				),
			);
		}

		$include_content = (bool) $request->get_param( 'include_content' );

		$query = new WP_Query( $args );
		$posts = array();

		foreach ( $query->posts as $p ) {
			$item = array(
				'id'           => (int) $p->ID,
				'type'         => $p->post_type,
				'title'        => $p->post_title,
				'slug'         => $p->post_name,
				'status'       => $p->post_status,
				'parent'       => (int) $p->post_parent,
				'modified_gmt' => mysql2date( 'c', $p->post_modified_gmt ),
				'edit_url'     => get_edit_post_link( $p->ID, 'raw' ) ?: admin_url( 'post.php?post=' . $p->ID . '&action=edit' ),
			);
			if ( $include_content ) {
				$item['content'] = $p->post_content;
			}
			$posts[] = $item;
		}

		$response = rest_ensure_response( $posts );
		$response->header( 'X-WP-Total', (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (int) $query->max_num_pages );

		return $response;
	}

	/**
	 * GET /wp/posts/{id} — Retrieve complete post data with formatted meta.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_post( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		// Group terms by taxonomy
		$terms = array();
		$taxonomies = get_object_taxonomies( $post->post_type );
		foreach ( $taxonomies as $tax ) {
			$post_terms = wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'all' ) );
			if ( ! is_wp_error( $post_terms ) && ! empty( $post_terms ) ) {
				$terms[ $tax ] = array_map( function ( $t ) {
					return array(
						'id'   => (int) $t->term_id,
						'name' => $t->name,
						'slug' => $t->slug,
					);
				}, $post_terms );
			}
		}

		// Featured media
		$featured_media = null;
		$thumbnail_id   = (int) get_post_thumbnail_id( $post->ID );
		if ( $thumbnail_id > 0 ) {
			$featured_media = array(
				'id'  => $thumbnail_id,
				'url' => (string) wp_get_attachment_url( $thumbnail_id ),
				'alt' => (string) get_post_meta( $thumbnail_id, '_wp_attachment_image_alt', true ),
			);
		}

		// Formatted metadata
		$all_meta       = get_post_meta( $post->ID );
		$formatted_meta = array();
		foreach ( is_array( $all_meta ) ? $all_meta : array() as $key => $values ) {
			if ( 'post_password' === $key ) {
				continue; // Absolute security rule: never expose post_password
			}
			$raw_val = ( is_array( $values ) && count( $values ) === 1 ) ? $values[0] : $values;
			$formatted_meta[ $key ] = $this->format_meta_for_read( $key, $raw_val );
		}

		$data = array(
			'id'              => (int) $post->ID,
			'type'            => $post->post_type,
			'title'           => $post->post_title,
			'content'         => $post->post_content,
			'excerpt'         => $post->post_excerpt,
			'status'          => $post->post_status,
			'slug'            => $post->post_name,
			'parent'          => (int) $post->post_parent,
			'menu_order'      => (int) $post->menu_order,
			'template'        => (string) ( get_page_template_slug( $post->ID ) ?: get_post_meta( $post->ID, '_wp_page_template', true ) ),
			'author_id'       => (int) $post->post_author, // STRICT PRIVACY: only ID, never login or email
			'date_gmt'        => mysql2date( 'c', $post->post_date_gmt ),
			'modified_gmt'    => mysql2date( 'c', $post->post_modified_gmt ),
			'terms'           => $terms,
			'featured_media'  => $featured_media,
			'meta'            => $formatted_meta,
			'revisions_count' => count( (array) wp_get_post_revisions( $post->ID ) ),
			'edit_url'        => get_edit_post_link( $post->ID, 'raw' ) ?: admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
		);

		return rest_ensure_response( $data );
	}

	/**
	 * GET /wp/posts/{id}/meta?key=... — Read single meta key.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_post_meta_single( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$key = (string) $request->get_param( 'key' );
		if ( empty( $key ) ) {
			return new WP_Error( 'missing_key', __( 'The "key" parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( $this->is_meta_key_blacklisted( $key ) ) {
			return rest_ensure_response( array(
				'key'      => $key,
				'redacted' => true,
			) );
		}

		$val = get_post_meta( $post->ID, $key, true );
		return rest_ensure_response( array(
			'key'   => $key,
			'value' => $this->format_meta_for_read( $key, $val ),
		) );
	}

	/**
	 * GET /wp/taxonomies — Discover public taxonomies.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_taxonomies( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$taxes  = get_taxonomies( array( 'public' => true ), 'objects' );
		$result = array();

		foreach ( $taxes as $tax ) {
			$result[] = array(
				'name'         => $tax->name,
				'label'        => $tax->label,
				'hierarchical' => (bool) $tax->hierarchical,
				'post_types'   => (array) $tax->object_type,
			);
		}

		return rest_ensure_response( $result );
	}

	/**
	 * GET /wp/terms?taxonomy=... — Query terms for a taxonomy.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_terms( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$taxonomy = $request->get_param( 'taxonomy' );
		$taxonomy = ! empty( $taxonomy ) ? sanitize_key( $taxonomy ) : 'category';

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new WP_Error( 'taxonomy_not_found', __( 'Taxonomy not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$per_page   = max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ?: 50 ) ) );
		$page       = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );
		$hide_empty = (bool) $request->get_param( 'hide_empty' );

		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => $hide_empty,
			'number'     => $per_page,
			'offset'     => ( $page - 1 ) * $per_page,
		);

		$search = $request->get_param( 'search' );
		if ( ! empty( $search ) ) {
			$args['search'] = sanitize_text_field( $search );
		}

		$parent = $request->get_param( 'parent' );
		if ( null !== $parent && '' !== $parent ) {
			$args['parent'] = (int) $parent;
		}

		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$result = array();
		foreach ( $terms as $t ) {
			$result[] = array(
				'id'          => (int) $t->term_id,
				'name'        => $t->name,
				'slug'        => $t->slug,
				'taxonomy'    => $t->taxonomy,
				'count'       => (int) $t->count,
				'parent'      => (int) $t->parent,
				'description' => $t->description,
			);
		}

		return rest_ensure_response( $result );
	}

	/**
	 * GET /wp/media — Query media library metadata (read-only metadata, no uploads).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_media( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$per_page = max( 1, min( 50, (int) ( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?: 1 ) );

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $per_page,
			'paged'          => $page,
		);

		$search = $request->get_param( 'search' );
		if ( ! empty( $search ) ) {
			$args['s'] = sanitize_text_field( $search );
		}

		$mime_type = $request->get_param( 'mime_type' );
		if ( ! empty( $mime_type ) ) {
			$args['post_mime_type'] = sanitize_text_field( $mime_type );
		}

		$query = new WP_Query( $args );
		$items = array();

		foreach ( $query->posts as $p ) {
			$meta = wp_get_attachment_metadata( $p->ID );
			$items[] = array(
				'id'         => (int) $p->ID,
				'url'        => wp_get_attachment_url( $p->ID ),
				'mime'       => $p->post_mime_type,
				'alt'        => (string) get_post_meta( $p->ID, '_wp_attachment_image_alt', true ),
				'title'      => $p->post_title,
				'dimensions' => array(
					'width'  => isset( $meta['width'] ) ? (int) $meta['width'] : null,
					'height' => isset( $meta['height'] ) ? (int) $meta['height'] : null,
				),
				'date_gmt'   => mysql2date( 'c', $p->post_date_gmt ),
			);
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (int) $query->max_num_pages );

		return $response;
	}

	/**
	 * GET /wp/posts/{id}/revisions — List revisions for a post.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_post_revisions( $request ) {
		$can = $this->permissions->can( 'content_read' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$revisions = wp_get_post_revisions( $id );
		$result    = array();

		foreach ( (array) $revisions as $rev ) {
			$result[] = array(
				'id'           => (int) $rev->ID,
				'post_id'      => (int) $rev->post_parent,
				'author_id'    => (int) $rev->post_author, // Strict privacy: only ID
				'title'        => $rev->post_title,
				'date_gmt'     => mysql2date( 'c', $rev->post_date_gmt ),
				'modified_gmt' => mysql2date( 'c', $rev->post_modified_gmt ),
			);
		}

		return rest_ensure_response( $result );
	}

	// =========================================================================
	// 2. WRITE CONTROLLERS
	// =========================================================================

	/**
	 * POST /wp/posts — Create a new post/page/CPT.
	 *
	 * Default status is 'draft'.
	 * If status is 'publish' or 'future', operator approval (428) is required.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_post( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$post_type = $request->get_param( 'post_type' );
		$post_type = ! empty( $post_type ) ? sanitize_key( $post_type ) : 'post';

		if ( $this->is_post_type_forbidden( $post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Creating this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$status = $request->get_param( 'status' );
		$status = ! empty( $status ) ? sanitize_key( $status ) : 'draft';

		// Publishing directly requires approval
		if ( in_array( $status, array( 'publish', 'future' ), true ) ) {
			$approval_check = $this->require_content_approval(
				$request,
				0,
				'create_post_publish',
				sprintf( 'Publishing new %s directly', $post_type )
			);
			if ( is_wp_error( $approval_check ) ) {
				return $approval_check;
			}
		}

		$title   = (string) $request->get_param( 'title' );
		$content = (string) $request->get_param( 'content' );
		$excerpt = (string) $request->get_param( 'excerpt' );
		$slug    = (string) $request->get_param( 'slug' );
		$parent  = (int) $request->get_param( 'parent' );
		$order   = (int) $request->get_param( 'menu_order' );

		// Reject completely empty post creation with 400 Bad Request
		if ( '' === trim( $title ) && '' === trim( $content ) && '' === trim( $excerpt ) ) {
			return new WP_Error(
				'empty_content',
				__( 'Content, title, and excerpt are empty.', 'remotewp' ),
				array( 'status' => 400 )
			);
		}

		$postarr = array(
			'post_type'    => $post_type,
			'post_status'  => $status,
			'post_title'   => wp_slash( $title ),
			'post_content' => wp_slash( $content ),
			'post_excerpt' => wp_slash( $excerpt ),
			'post_name'    => sanitize_title( $slug ),
			'post_parent'  => $parent,
			'menu_order'   => $order,
		);

		// Never set post_password
		unset( $postarr['post_password'] );

		$post_id = wp_insert_post( $postarr, true );
		if ( is_wp_error( $post_id ) ) {
			$err_data = $post_id->get_error_data();
			if ( empty( $err_data['status'] ) ) {
				$post_id->add_data( array( 'status' => 400 ) );
			}
			return $post_id;
		}

		$warnings = array();

		// Save meta if provided
		$meta_input = $request->get_param( 'meta' );
		if ( is_array( $meta_input ) ) {
			foreach ( $meta_input as $m_key => $m_val ) {
				if ( 'post_password' === $m_key ) {
					continue;
				}
				$prepared = $this->prepare_meta_for_write( $m_key, $m_val );
				if ( is_wp_error( $prepared ) ) {
					return $prepared;
				}
				update_post_meta( $post_id, $m_key, $prepared );
				$side_res = $this->handle_side_effects( $post_id, $m_key );
				if ( ! empty( $side_res['warnings'] ) ) {
					$warnings = array_merge( $warnings, $side_res['warnings'] );
				}
			}
		}

		// Featured media
		$featured_media = (int) $request->get_param( 'featured_media' );
		if ( $featured_media > 0 ) {
			set_post_thumbnail( $post_id, $featured_media );
		}

		// Taxonomies terms
		$terms = $request->get_param( 'terms' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $tax => $term_ids ) {
				if ( taxonomy_exists( $tax ) ) {
					wp_set_object_terms( $post_id, array_map( 'intval', (array) $term_ids ), $tax );
				}
			}
		}

		// Create backup record
		$backup = $this->create_content_backup( $post_id, 'create_post' );

		// Check KSES filter differences
		$saved_post = get_post( $post_id );
		if ( null !== $content && '' !== $content && $saved_post->post_content !== $content ) {
			$warnings[] = 'content_modified_by_filters';
		}

		$this->logger->log(
			'CONTENT_CREATE',
			'post_id:' . $post_id,
			sprintf( 'Type: %s | Status: %s | Backup: %s', $post_type, $status, $backup['backup_id'] )
		);

		$response_arr = array(
			'success'     => true,
			'id'          => $post_id,
			'type'        => $post_type,
			'title'       => $saved_post->post_title,
			'slug'        => $saved_post->post_name,
			'status'      => $saved_post->post_status,
			'revision_id' => $backup['revision_id'],
			'backup_id'   => $backup['backup_id'],
			'edit_url'    => get_edit_post_link( $post_id, 'raw' ) ?: admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
			'warnings'    => array_values( array_unique( $warnings ) ),
		);

		if ( in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
			$side_res = $this->handle_side_effects( $post_id );
			$response_arr['woocommerce_synced'] = ! empty( $side_res['woocommerce_synced'] );
			if ( ! empty( $side_res['warnings'] ) ) {
				$response_arr['warnings'] = array_values( array_unique( array_merge( $response_arr['warnings'], $side_res['warnings'] ) ) );
			}
		}

		return rest_ensure_response( $response_arr );
	}

	/**
	 * PATCH /wp/posts/{id} — Update post fields with concurrency & approval check.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_post( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		// Concurrency check: if_modified
		$if_modified = $request->get_param( 'if_modified' );
		if ( ! empty( $if_modified ) ) {
			$current_time = strtotime( $post->post_modified_gmt );
			$expected_time = strtotime( $if_modified );
			if ( false !== $expected_time && false !== $current_time && abs( $current_time - $expected_time ) > 1 ) {
				return new WP_Error(
					'conflict',
					__( 'Post was modified by another process since last read.', 'remotewp' ),
					array(
						'status'               => 409,
						'current_modified_gmt' => mysql2date( 'c', $post->post_modified_gmt ),
					)
				);
			}
		}

		$current_status = $post->post_status;
		$new_status     = $request->get_param( 'status' );
		$new_slug       = $request->get_param( 'slug' );

		// Pre-create backup so backup_id is available even if 428 is triggered
		$backup = $this->create_content_backup( $id, 'update_post' );

		// 428 APPROVAL CHECKS
		$needs_approval = false;
		$reason         = '';

		// A. Transition to publish or future
		if ( ! empty( $new_status ) && in_array( $new_status, array( 'publish', 'future' ), true ) && $current_status !== $new_status ) {
			$needs_approval = true;
			$reason         = sprintf( 'Publishing post (status transition %s -> %s)', $current_status, $new_status );
		}

		// B. Changing slug of an already published post (breaks URLs / SEO)
		if ( 'publish' === $current_status && ! empty( $new_slug ) && sanitize_title( $new_slug ) !== $post->post_name ) {
			$needs_approval = true;
			$reason         = sprintf( 'Changing URL slug of published post from "%s" to "%s"', $post->post_name, sanitize_title( $new_slug ) );
		}

		// C. Modifying any content on a published post
		if ( 'publish' === $current_status && ! $needs_approval ) {
			$needs_approval = true;
			$reason         = 'Modifying an already published post';
		}

		if ( $needs_approval ) {
			$approval_check = $this->require_content_approval(
				$request,
				$id,
				'update_post',
				$reason,
				$backup['backup_id']
			);
			if ( is_wp_error( $approval_check ) ) {
				return $approval_check;
			}
		}

		// Prepare updates
		$postarr = array( 'ID' => $id );
		$touched = array();

		if ( null !== $request->get_param( 'title' ) ) {
			$postarr['post_title'] = wp_slash( (string) $request->get_param( 'title' ) );
			$touched[] = 'title';
		}
		if ( null !== $request->get_param( 'content' ) ) {
			$postarr['post_content'] = wp_slash( (string) $request->get_param( 'content' ) );
			$touched[] = 'content';
		}
		if ( null !== $request->get_param( 'excerpt' ) ) {
			$postarr['post_excerpt'] = wp_slash( (string) $request->get_param( 'excerpt' ) );
			$touched[] = 'excerpt';
		}
		if ( null !== $request->get_param( 'slug' ) ) {
			$postarr['post_name'] = sanitize_title( (string) $request->get_param( 'slug' ) );
			$touched[] = 'slug';
		}
		if ( null !== $request->get_param( 'parent' ) ) {
			$postarr['post_parent'] = (int) $request->get_param( 'parent' );
			$touched[] = 'parent';
		}
		if ( null !== $request->get_param( 'menu_order' ) ) {
			$postarr['menu_order'] = (int) $request->get_param( 'menu_order' );
			$touched[] = 'menu_order';
		}
		if ( null !== $request->get_param( 'status' ) ) {
			$postarr['post_status'] = sanitize_key( (string) $request->get_param( 'status' ) );
			$touched[] = 'status';
		}

		// Never modify post_password
		unset( $postarr['post_password'] );

		if ( count( $postarr ) > 1 ) {
			$updated = wp_update_post( $postarr, true );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}

		// Featured media
		if ( null !== $request->get_param( 'featured_media' ) ) {
			$media_id = (int) $request->get_param( 'featured_media' );
			if ( $media_id > 0 ) {
				set_post_thumbnail( $id, $media_id );
			} else {
				delete_post_thumbnail( $id );
			}
			$touched[] = 'featured_media';
		}

		// Terms
		$terms = $request->get_param( 'terms' );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $tax => $term_ids ) {
				if ( taxonomy_exists( $tax ) ) {
					wp_set_object_terms( $id, array_map( 'intval', (array) $term_ids ), $tax );
				}
			}
			$touched[] = 'terms';
		}

		// Execute WooCommerce / cache side effects
		$side_res = $this->handle_side_effects( $id );

		// KSES check
		$saved_post = get_post( $id );
		$warnings   = array();
		$submitted_content = $request->get_param( 'content' );
		if ( null !== $submitted_content && $saved_post->post_content !== $submitted_content ) {
			$warnings[] = 'content_modified_by_filters';
		}
		if ( ! empty( $side_res['warnings'] ) ) {
			$warnings = array_merge( $warnings, $side_res['warnings'] );
		}

		$this->logger->log(
			'CONTENT_UPDATE',
			'post_id:' . $id,
			sprintf( 'Fields: %s | Backup: %s', implode( ',', $touched ), $backup['backup_id'] )
		);

		$resp_arr = array(
			'success'      => true,
			'id'           => $id,
			'title'        => $saved_post->post_title,
			'slug'         => $saved_post->post_name,
			'status'       => $saved_post->post_status,
			'modified_gmt' => mysql2date( 'c', $saved_post->post_modified_gmt ),
			'revision_id'  => $backup['revision_id'],
			'backup_id'    => $backup['backup_id'],
			'edit_url'     => get_edit_post_link( $id, 'raw' ) ?: admin_url( 'post.php?post=' . $id . '&action=edit' ),
			'warnings'     => array_values( array_unique( $warnings ) ),
		);

		if ( in_array( $saved_post->post_type, array( 'product', 'product_variation' ), true ) ) {
			$resp_arr['woocommerce_synced'] = ! empty( $side_res['woocommerce_synced'] );
		}

		return rest_ensure_response( $resp_arr );
	}

	/**
	 * PUT /wp/posts/{id}/meta — Update a single post meta key.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_post_meta_single( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$key   = (string) $request->get_param( 'key' );
		$value = $request->get_param( 'value' );

		if ( empty( $key ) ) {
			return new WP_Error( 'missing_key', __( 'The "key" parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		// Security: Blacklist check
		if ( $this->is_meta_key_blacklisted( $key ) ) {
			return new WP_Error(
				'meta_key_protected',
				sprintf(
					/* translators: %s: meta key name */
					__( 'Meta key "%s" is protected and cannot be written.', 'remotewp' ),
					$key
				),
				array( 'status' => 403 )
			);
		}

		// Concurrency check: if_modified
		$if_modified = $request->get_param( 'if_modified' );
		if ( ! empty( $if_modified ) ) {
			$current_time  = strtotime( $post->post_modified_gmt );
			$expected_time = strtotime( $if_modified );
			if ( false !== $expected_time && false !== $current_time && abs( $current_time - $expected_time ) > 1 ) {
				return new WP_Error(
					'conflict',
					__( 'Post was modified by another process since last read.', 'remotewp' ),
					array(
						'status'               => 409,
						'current_modified_gmt' => mysql2date( 'c', $post->post_modified_gmt ),
					)
				);
			}
		}

		// Prepare value (handles Elementor JSON validation, array serialization, wp_slash)
		$prepared_value = $this->prepare_meta_for_write( $key, $value );
		if ( is_wp_error( $prepared_value ) ) {
			return $prepared_value;
		}

		// Backup
		$backup = $this->create_content_backup( $id, 'update_meta_' . $key );

		// 428 Approval check on published posts
		if ( 'publish' === $post->post_status ) {
			$approval_check = $this->require_content_approval(
				$request,
				$id,
				'update_meta',
				sprintf( 'Updating meta "%s" on published post', $key ),
				$backup['backup_id']
			);
			if ( is_wp_error( $approval_check ) ) {
				return $approval_check;
			}
		}

		// Update meta in database
		update_post_meta( $id, $key, $prepared_value );

		// Side effects: WooCommerce lookup table sync, transient cache, Elementor CSS purge
		$side_res = $this->handle_side_effects( $id, $key );

		$this->logger->log(
			'CONTENT_META_UPDATE',
			'post_id:' . $id,
			sprintf( 'Key: %s | Backup: %s', $key, $backup['backup_id'] )
		);

		$response_data = array(
			'success'     => true,
			'post_id'     => $id,
			'key'         => $key,
			'revision_id' => $backup['revision_id'],
			'backup_id'   => $backup['backup_id'],
		);

		$post_type = get_post_type( $id );
		if ( in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
			$response_data['woocommerce_synced'] = ! empty( $side_res['woocommerce_synced'] );
			if ( ! empty( $side_res['warnings'] ) ) {
				$response_data['warnings'] = $side_res['warnings'];
			}
		}

		return rest_ensure_response( $response_data );
	}

	/**
	 * DELETE /wp/posts/{id} — Move post to trash (NEVER force delete).
	 *
	 * Always requires operator approval (428).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function trash_post( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		// Create backup before trashing
		$backup = $this->create_content_backup( $id, 'trash_post' );

		// Always require approval for trashing
		$approval_check = $this->require_content_approval(
			$request,
			$id,
			'trash_post',
			sprintf( 'Moving %s "%s" to trash', $post->post_type, $post->post_title ),
			$backup['backup_id']
		);
		if ( is_wp_error( $approval_check ) ) {
			return $approval_check;
		}

		// Move to trash (strictly no force delete!)
		$result = wp_trash_post( $id );
		if ( ! $result ) {
			return new WP_Error( 'trash_failed', __( 'Could not move post to trash.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->logger->log(
			'CONTENT_TRASH',
			'post_id:' . $id,
			sprintf( 'Moved to trash | Backup: %s', $backup['backup_id'] )
		);

		return rest_ensure_response( array(
			'success'   => true,
			'post_id'   => $id,
			'status'    => 'trash',
			'backup_id' => $backup['backup_id'],
		) );
	}

	/**
	 * POST /wp/posts/{id}/restore-revision — Restore a previous revision.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_post_revision( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		if ( $this->is_post_type_forbidden( $post->post_type ) ) {
			return new WP_Error( 'post_type_forbidden', __( 'Access to this post type is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$revision_id = (int) $request->get_param( 'revision_id' );
		if ( empty( $revision_id ) ) {
			return new WP_Error( 'missing_revision_id', __( 'The "revision_id" parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$revision = wp_get_post_revision( $revision_id );
		if ( ! $revision || (int) $revision->post_parent !== $id ) {
			return new WP_Error(
				'invalid_revision',
				__( 'Revision not found or does not belong to this post.', 'remotewp' ),
				array( 'status' => 400 )
			);
		}

		// Create backup of current state before restoration
		$backup = $this->create_content_backup( $id, 'restore_revision' );

		// 428 Approval check if post is published
		if ( 'publish' === $post->post_status ) {
			$approval_check = $this->require_content_approval(
				$request,
				$id,
				'restore_revision',
				sprintf( 'Restoring post to revision #%d', $revision_id ),
				$backup['backup_id']
			);
			if ( is_wp_error( $approval_check ) ) {
				return $approval_check;
			}
		}

		$restored = wp_restore_post_revision( $revision_id );
		if ( ! $restored ) {
			return new WP_Error( 'restore_failed', __( 'Could not restore post revision.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->handle_side_effects( $id );

		$this->logger->log(
			'CONTENT_RESTORE_REVISION',
			'post_id:' . $id,
			sprintf( 'Restored revision #%d | Pre-restore backup: %s', $revision_id, $backup['backup_id'] )
		);

		return rest_ensure_response( array(
			'success'              => true,
			'post_id'              => $id,
			'restored_revision_id' => $revision_id,
			'backup_id'            => $backup['backup_id'],
			'edit_url'             => get_edit_post_link( $id, 'raw' ) ?: admin_url( 'post.php?post=' . $id . '&action=edit' ),
		) );
	}

	/**
	 * POST /wp/terms — Create a new term.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_term( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$name     = sanitize_text_field( (string) $request->get_param( 'name' ) );
		$taxonomy = sanitize_key( (string) $request->get_param( 'taxonomy' ) );

		if ( empty( $name ) || empty( $taxonomy ) ) {
			return new WP_Error( 'missing_params', __( 'Both "name" and "taxonomy" are required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new WP_Error( 'taxonomy_not_found', __( 'Taxonomy not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$args = array();
		if ( null !== $request->get_param( 'slug' ) ) {
			$args['slug'] = sanitize_title( (string) $request->get_param( 'slug' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$args['description'] = sanitize_textarea_field( (string) $request->get_param( 'description' ) );
		}
		if ( null !== $request->get_param( 'parent' ) ) {
			$args['parent'] = (int) $request->get_param( 'parent' );
		}

		$inserted = wp_insert_term( $name, $taxonomy, $args );
		if ( is_wp_error( $inserted ) ) {
			return $inserted;
		}

		$term = get_term( (int) $inserted['term_id'], $taxonomy );

		$this->logger->log(
			'CONTENT_TERM_CREATE',
			'term_id:' . $term->term_id,
			sprintf( 'Taxonomy: %s | Name: %s', $taxonomy, $name )
		);

		return rest_ensure_response( array(
			'success'     => true,
			'id'          => (int) $term->term_id,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'taxonomy'    => $term->taxonomy,
			'parent'      => (int) $term->parent,
			'description' => $term->description,
		) );
	}

	/**
	 * PATCH /wp/terms/{id} — Update a term. (NO delete in 3.10.0).
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_term( $request ) {
		$can = $this->permissions->can( 'content_write' );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id   = (int) $request->get_param( 'id' );
		$term = get_term( $id );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'term_not_found', __( 'Term not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$taxonomy = $request->get_param( 'taxonomy' );
		$taxonomy = ! empty( $taxonomy ) ? sanitize_key( $taxonomy ) : $term->taxonomy;

		$args = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$args['name'] = sanitize_text_field( (string) $request->get_param( 'name' ) );
		}
		if ( null !== $request->get_param( 'slug' ) ) {
			$args['slug'] = sanitize_title( (string) $request->get_param( 'slug' ) );
		}
		if ( null !== $request->get_param( 'description' ) ) {
			$args['description'] = sanitize_textarea_field( (string) $request->get_param( 'description' ) );
		}
		if ( null !== $request->get_param( 'parent' ) ) {
			$args['parent'] = (int) $request->get_param( 'parent' );
		}

		$updated = wp_update_term( $id, $taxonomy, $args );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$fresh_term = get_term( $id, $taxonomy );

		$this->logger->log(
			'CONTENT_TERM_UPDATE',
			'term_id:' . $id,
			sprintf( 'Taxonomy: %s | Name: %s', $taxonomy, $fresh_term->name )
		);

		return rest_ensure_response( array(
			'success'     => true,
			'id'          => (int) $fresh_term->term_id,
			'name'        => $fresh_term->name,
			'slug'        => $fresh_term->slug,
			'taxonomy'    => $fresh_term->taxonomy,
			'parent'      => (int) $fresh_term->parent,
			'description' => $fresh_term->description,
		) );
	}
}
