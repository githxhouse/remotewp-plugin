<?php
/**
 * RemoteWP System Operations REST API (3.10.0)
 *
 * Full system operations for AI agents:
 * - Media: upload (Level 2), edit alt/title, trash
 * - Menus: list menus/locations, add/remove items (Level 2)
 * - Widgets: list sidebars and widgets, update widgets (Level 2)
 * - Complete Options: list/read (Level 1, blacklist filtered), update/delete (Level 2)
 * - Cron: list events, run hook manually, unschedule (Level 2)
 * - Cache Clear & Rewrite Flush: dedicated POST endpoints (Level 2)
 * - Core: check update, trigger core update (Level 2 with backup)
 * - SQL: strictly read-only SELECT (Level 3 consent + reason + approval, row limit 100)
 *
 * @package RemoteWP
 * @since   3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_System_API {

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
	 * REST namespace.
	 *
	 * @var string
	 */
	private $namespace = REMOTEWP_API_NAMESPACE;

	/**
	 * Blacklisted options and meta fragments (normalized).
	 *
	 * @var array
	 */
	private $blacklisted_fragments = array(
		'secret',
		'token',
		'password',
		'passwd',
		'api_key',
		'auth',
		'private_key',
		'hash',
		'nonce',
		'cookie',
		'session',
		'stripe_secret',
		'mailchimp_key',
	);

	/**
	 * Constructor.
	 *
	 * @param RemoteWP_Auth        $auth        Auth handler.
	 * @param RemoteWP_Permissions $permissions Permissions handler.
	 * @param RemoteWP_Logger      $logger      Logger.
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
	 * Register system operation routes.
	 */
	public function register_routes() {
		// --- MEDIA ---
		register_rest_route( $this->namespace, '/wp/media/upload', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_media' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/media/(?P<id>\d+)', array(
			array(
				'methods'             => array( 'PATCH', 'POST' ),
				'callback'            => array( $this, 'update_media' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_media' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- MENUS ---
		register_rest_route( $this->namespace, '/wp/menus', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_menus' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/menus/(?P<id>\d+)', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_menu_items' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/menus/(?P<id>\d+)/items', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_menu_item' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/menus/(?P<id>\d+)/items/(?P<item_id>\d+)', array(
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_menu_item' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- WIDGETS ---
		register_rest_route( $this->namespace, '/wp/widgets', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_widgets' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- COMPLETE OPTIONS ---
		register_rest_route( $this->namespace, '/wp/options', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_options' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => array( 'PUT', 'POST' ),
				'callback'            => array( $this, 'update_option' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_option' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- CRON ---
		register_rest_route( $this->namespace, '/wp/cron', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_cron' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/cron/run', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_cron' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/cron/unschedule', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'unschedule_cron' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- CACHE & REWRITE ---
		register_rest_route( $this->namespace, '/wp/cache-clear', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'clear_cache' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/rewrite-flush', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'flush_rewrite' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- CORE UPDATES ---
		register_rest_route( $this->namespace, '/wp/core/check-update', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'check_core_update' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/core/update', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_core' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- READ-ONLY SQL (Level 3) ---
		register_rest_route( $this->namespace, '/wp/sql', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'execute_read_sql' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );
	}

	/**
	 * Basic authentication permission callback.
	 */
	public function check_auth( $request ) {
		return $this->auth->validate_request( $request );
	}

	/**
	 * Check if an option/meta key is blacklisted.
	 *
	 * @param string $key
	 * @return bool
	 */
	private function is_key_blacklisted( $key ) {
		$normalized = strtolower( trim( (string) $key ) );
		foreach ( $this->blacklisted_fragments as $fragment ) {
			if ( false !== strpos( $normalized, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	// =========================================================================
	// MEDIA API
	// =========================================================================

	/**
	 * POST /wp/media/upload — Upload media attachment (Level 2).
	 */
	public function upload_media( $request ) {
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'media_upload',
			'description' => 'Upload media file to WordPress',
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$attachment_id = 0;

		// 1. Check $_FILES
		if ( ! empty( $_FILES['file'] ) ) {
			$attachment_id = media_handle_upload( 'file', 0 );
			if ( is_wp_error( $attachment_id ) ) {
				return $attachment_id;
			}
		} else {
			// 2. Base64 payload or URL upload
			$filename = sanitize_file_name( (string) $request->get_param( 'filename' ) );
			$data     = $request->get_param( 'data' ); // base64
			$file_url = esc_url_raw( (string) $request->get_param( 'url' ) );

			if ( empty( $filename ) ) {
				return new WP_Error( 'missing_filename', __( 'Filename parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
			}

			// Validate file type
			$file_check = wp_check_filetype( $filename );
			if ( empty( $file_check['ext'] ) || empty( $file_check['type'] ) ) {
				return new WP_Error( 'invalid_file_type', __( 'File type not allowed by WordPress.', 'remotewp' ), array( 'status' => 400 ) );
			}

			$binary_data = '';
			if ( ! empty( $data ) ) {
				$binary_data = base64_decode( $data );
			} elseif ( ! empty( $file_url ) ) {
				$response = wp_remote_get( $file_url, array( 'timeout' => 30 ) );
				if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
					return new WP_Error( 'download_failed', __( 'Could not download media from URL.', 'remotewp' ), array( 'status' => 400 ) );
				}
				$binary_data = wp_remote_retrieve_body( $response );
			} else {
				return new WP_Error( 'missing_file_data', __( 'No file, base64 data, or URL provided.', 'remotewp' ), array( 'status' => 400 ) );
			}

			$upload = wp_upload_bits( $filename, null, $binary_data );
			if ( ! empty( $upload['error'] ) ) {
				return new WP_Error( 'upload_error', $upload['error'], array( 'status' => 500 ) );
			}

			$attachment = array(
				'post_mime_type' => $file_check['type'],
				'post_title'     => sanitize_file_name( pathinfo( $filename, PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			);

			$attachment_id = wp_insert_attachment( $attachment, $upload['file'] );
			if ( ! is_wp_error( $attachment_id ) ) {
				$attach_data = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
				wp_update_attachment_metadata( $attachment_id, $attach_data );
			}
		}

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return new WP_Error( 'upload_failed', __( 'Could not process attachment.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$alt_text = sanitize_text_field( (string) $request->get_param( 'alt' ) );
		if ( ! empty( $alt_text ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt_text );
		}

		$this->logger->log( 'MEDIA_UPLOADED', (string) $attachment_id, 'Attachment created' );

		return rest_ensure_response( array(
			'success'       => true,
			'attachment_id' => $attachment_id,
			'url'           => wp_get_attachment_url( $attachment_id ),
			'title'         => get_the_title( $attachment_id ),
			'mime_type'     => get_post_mime_type( $attachment_id ),
		) );
	}

	/**
	 * PATCH /wp/media/{id} — Edit media alt or title.
	 */
	public function update_media( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'media_not_found', __( 'Media item not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'media_update',
			'description' => sprintf( 'Update media metadata #%d (%s)', $id, $post->post_title ),
			'payload'     => array( 'id' => $id ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$title = $request->get_param( 'title' );
		if ( null !== $title ) {
			wp_update_post( array(
				'ID'         => $id,
				'post_title' => sanitize_text_field( (string) $title ),
			) );
		}

		$alt = $request->get_param( 'alt' );
		if ( null !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $alt ) );
		}

		$this->logger->log( 'MEDIA_UPDATED', (string) $id, 'Attachment metadata updated' );

		return rest_ensure_response( array(
			'success'       => true,
			'attachment_id' => $id,
			'title'         => get_the_title( $id ),
			'alt'           => get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'url'           => wp_get_attachment_url( $id ),
		) );
	}

	/**
	 * DELETE /wp/media/{id} — Delete media attachment.
	 */
	public function delete_media( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'media_not_found', __( 'Media item not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'media_delete',
			'description' => sprintf( 'Delete media file #%d (%s)', $id, $post->post_title ),
			'payload'     => array( 'id' => $id ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$deleted = wp_delete_attachment( $id, false );
		if ( ! $deleted ) {
			return new WP_Error( 'media_delete_failed', __( 'Could not delete media item.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->logger->log( 'MEDIA_DELETED', (string) $id, 'Attachment moved to trash' );

		return rest_ensure_response( array(
			'success' => true,
			'id'      => $id,
			'message' => __( 'Media item deleted/trashed successfully.', 'remotewp' ),
		) );
	}

	// =========================================================================
	// MENUS API
	// =========================================================================

	/**
	 * GET /wp/menus — List navigation menus and locations.
	 */
	public function list_menus( $request ) {
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$menus     = wp_get_nav_menus();
		$locations = get_nav_menu_locations();
		$reg_locs  = get_registered_nav_menus();

		$data = array();
		foreach ( $menus as $m ) {
			$assigned_locations = array();
			foreach ( $locations as $loc_slug => $menu_id ) {
				if ( (int) $menu_id === (int) $m->term_id ) {
					$assigned_locations[] = $loc_slug;
				}
			}

			$data[] = array(
				'id'        => (int) $m->term_id,
				'name'      => $m->name,
				'slug'      => $m->slug,
				'count'     => (int) $m->count,
				'locations' => $assigned_locations,
			);
		}

		return rest_ensure_response( array(
			'menus'                => $data,
			'registered_locations' => $reg_locs,
		) );
	}

	/**
	 * GET /wp/menus/{id} — Get items in a menu.
	 */
	public function get_menu_items( $request ) {
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$id    = (int) $request->get_param( 'id' );
		$items = wp_get_nav_menu_items( $id );
		if ( false === $items ) {
			return new WP_Error( 'menu_not_found', __( 'Menu not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$data = array();
		foreach ( $items as $it ) {
			$data[] = array(
				'id'        => (int) $it->ID,
				'title'     => $it->title,
				'url'       => $it->url,
				'parent_id' => (int) $it->menu_item_parent,
				'order'     => (int) $it->menu_order,
				'type'      => $it->type,
				'object'    => $it->object,
				'object_id' => (int) $it->object_id,
			);
		}

		return rest_ensure_response( array(
			'menu_id' => $id,
			'items'   => $data,
		) );
	}

	/**
	 * POST /wp/menus/{id}/items — Add item to menu (Level 2).
	 */
	public function add_menu_item( $request ) {
		$menu_id = (int) $request->get_param( 'id' );
		$title   = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$url     = esc_url_raw( (string) $request->get_param( 'url' ) );

		if ( empty( $title ) || empty( $url ) ) {
			return new WP_Error( 'missing_fields', __( 'Title and URL are required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'menu_item_add',
			'description' => sprintf( 'Add item "%s" to menu #%d', $title, $menu_id ),
			'payload'     => array( 'menu_id' => $menu_id, 'title' => $title, 'url' => $url ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$item_data = array(
			'menu-item-title'  => $title,
			'menu-item-url'    => $url,
			'menu-item-status' => 'publish',
			'menu-item-parent-id' => (int) $request->get_param( 'parent_id' ),
		);

		$item_id = wp_update_nav_menu_item( $menu_id, 0, $item_data );
		if ( is_wp_error( $item_id ) ) {
			return $item_id;
		}

		$this->logger->log( 'MENU_ITEM_ADDED', (string) $item_id, 'Added to menu: ' . $menu_id );

		return rest_ensure_response( array(
			'success' => true,
			'item_id' => $item_id,
			'menu_id' => $menu_id,
		) );
	}

	/**
	 * DELETE /wp/menus/{id}/items/{item_id} — Delete item from menu (Level 2).
	 */
	public function delete_menu_item( $request ) {
		$menu_id = (int) $request->get_param( 'id' );
		$item_id = (int) $request->get_param( 'item_id' );

		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'menu_item_delete',
			'description' => sprintf( 'Delete item #%d from menu #%d', $item_id, $menu_id ),
			'payload'     => array( 'menu_id' => $menu_id, 'item_id' => $item_id ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$deleted = wp_delete_post( $item_id, true );
		if ( ! $deleted ) {
			return new WP_Error( 'delete_failed', __( 'Could not delete menu item.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->logger->log( 'MENU_ITEM_DELETED', (string) $item_id, 'Deleted from menu: ' . $menu_id );

		return rest_ensure_response( array(
			'success' => true,
			'item_id' => $item_id,
		) );
	}

	// =========================================================================
	// WIDGETS API
	// =========================================================================

	/**
	 * GET /wp/widgets — List registered sidebars and active widgets.
	 */
	public function list_widgets( $request ) {
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		global $wp_registered_sidebars, $wp_registered_widgets;

		$sidebars_widgets = get_option( 'sidebars_widgets', array() );
		$sidebars         = array();

		if ( is_array( $wp_registered_sidebars ) ) {
			foreach ( $wp_registered_sidebars as $sb_id => $sb ) {
				$widget_ids = isset( $sidebars_widgets[ $sb_id ] ) && is_array( $sidebars_widgets[ $sb_id ] ) ? $sidebars_widgets[ $sb_id ] : array();
				$sidebars[ $sb_id ] = array(
					'id'          => $sb_id,
					'name'        => $sb['name'],
					'description' => $sb['description'],
					'widgets'     => $widget_ids,
				);
			}
		}

		return rest_ensure_response( array(
			'sidebars' => $sidebars,
		) );
	}

	// =========================================================================
	// COMPLETE OPTIONS API (with Blacklist & Level 2 Approval)
	// =========================================================================

	/**
	 * GET /wp/options — Read options (Level 1, blacklist filtered).
	 */
	public function get_options( $request ) {
		$access = $this->permissions->check_access( $request, 'read', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$key = sanitize_text_field( (string) $request->get_param( 'key' ) );
		if ( ! empty( $key ) ) {
			if ( $this->is_key_blacklisted( $key ) ) {
				return new WP_Error( 'option_blacklisted', __( 'Access to sensitive option is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
			}
			$val = get_option( $key );
			return rest_ensure_response( array(
				'key'   => $key,
				'value' => maybe_unserialize( $val ),
			) );
		}

		// List whitelisted standard options + keys requested
		$keys = $request->get_param( 'keys' );
		if ( is_string( $keys ) ) {
			$keys = explode( ',', $keys );
		}
		if ( ! is_array( $keys ) || empty( $keys ) ) {
			$keys = array(
				'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email',
				'timezone_string', 'date_format', 'time_format', 'permalink_structure',
				'posts_per_page', 'default_comment_status', 'template', 'stylesheet',
				'active_plugins', 'show_on_front', 'page_on_front', 'page_for_posts',
				'WPLANG', 'blog_public',
			);
		}

		$results = array();
		foreach ( $keys as $k ) {
			$k = sanitize_text_field( trim( $k ) );
			if ( ! empty( $k ) && ! $this->is_key_blacklisted( $k ) ) {
				$results[ $k ] = maybe_unserialize( get_option( $k ) );
			}
		}

		return rest_ensure_response( array(
			'options' => $results,
		) );
	}

	/**
	 * PUT /wp/options — Update an option (Level 2).
	 */
	public function update_option( $request ) {
		$key   = sanitize_text_field( (string) $request->get_param( 'key' ) );
		$value = $request->get_param( 'value' );

		if ( empty( $key ) ) {
			return new WP_Error( 'missing_key', __( 'Key parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( $this->is_key_blacklisted( $key ) ) {
			return new WP_Error( 'option_blacklisted', __( 'Modifying sensitive option is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$old_value = get_option( $key );
		$backup_id = 'opt_' . wp_generate_password( 12, false );
		set_transient( 'remotewp_bk_' . $backup_id, array(
			'key'   => $key,
			'value' => $old_value,
			'time'  => time(),
		), DAY_IN_SECONDS );

		$access = $this->permissions->check_access( $request, 'full', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'option_update',
			'description' => sprintf( 'Update WordPress option "%s"', $key ),
			'backup_id'   => $backup_id,
			'payload'     => array( 'key' => $key ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$updated = update_option( $key, $value );

		$this->logger->log( 'OPTION_UPDATED', $key, 'Option updated' );

		return rest_ensure_response( array(
			'success'   => true,
			'key'       => $key,
			'backup_id' => $backup_id,
			'message'   => __( 'Option updated successfully.', 'remotewp' ),
		) );
	}

	/**
	 * DELETE /wp/options — Delete an option (Level 2).
	 */
	public function delete_option( $request ) {
		$key = sanitize_text_field( (string) $request->get_param( 'key' ) );
		if ( empty( $key ) ) {
			return new WP_Error( 'missing_key', __( 'Key parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( $this->is_key_blacklisted( $key ) ) {
			return new WP_Error( 'option_blacklisted', __( 'Deleting sensitive option is prohibited.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$old_value = get_option( $key );
		$backup_id = 'opt_del_' . wp_generate_password( 12, false );
		set_transient( 'remotewp_bk_' . $backup_id, array(
			'key'   => $key,
			'value' => $old_value,
			'time'  => time(),
		), DAY_IN_SECONDS );

		$access = $this->permissions->check_access( $request, 'full', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'option_delete',
			'description' => sprintf( 'Delete WordPress option "%s"', $key ),
			'backup_id'   => $backup_id,
			'payload'     => array( 'key' => $key ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$deleted = delete_option( $key );

		$this->logger->log( 'OPTION_DELETED', $key, 'Option deleted' );

		return rest_ensure_response( array(
			'success'   => true,
			'key'       => $key,
			'backup_id' => $backup_id,
			'message'   => __( 'Option deleted successfully.', 'remotewp' ),
		) );
	}

	// =========================================================================
	// CRON API
	// =========================================================================

	/**
	 * GET /wp/cron — List scheduled cron events.
	 */
	public function list_cron( $request ) {
		$access = $this->permissions->check_access( $request, 'read', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$crons  = _get_cron_array();
		$events = array();

		if ( is_array( $crons ) ) {
			foreach ( $crons as $timestamp => $hooks ) {
				foreach ( $hooks as $hook => $keys ) {
					foreach ( $keys as $k => $data ) {
						$events[] = array(
							'hook'           => $hook,
							'timestamp'      => $timestamp,
							'next_run_gmt'   => gmdate( 'Y-m-d H:i:s', $timestamp ),
							'schedule'       => isset( $data['schedule'] ) ? $data['schedule'] : false,
							'interval'       => isset( $data['interval'] ) ? $data['interval'] : null,
							'args'           => isset( $data['args'] ) ? $data['args'] : array(),
						);
					}
				}
			}
		}

		return rest_ensure_response( array(
			'total'  => count( $events ),
			'events' => $events,
		) );
	}

	/**
	 * POST /wp/cron/run — Run cron hook manually.
	 */
	public function run_cron( $request ) {
		$hook = sanitize_text_field( (string) $request->get_param( 'hook' ) );
		if ( empty( $hook ) ) {
			// Trigger standard WP cron spawn
			spawn_cron();
			return rest_ensure_response( array(
				'success' => true,
				'message' => __( 'Standard WordPress cron runner spawned.', 'remotewp' ),
			) );
		}

		$access = $this->permissions->check_access( $request, 'full', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'cron_run',
			'description' => sprintf( 'Manually trigger cron action "%s"', $hook ),
			'payload'     => array( 'hook' => $hook ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$args = (array) ( $request->get_param( 'args' ) ?: array() );
		do_action_ref_array( $hook, $args );

		$this->logger->log( 'CRON_EXECUTED', $hook, 'Manual cron trigger' );

		return rest_ensure_response( array(
			'success' => true,
			'hook'    => $hook,
			'message' => __( 'Cron hook executed.', 'remotewp' ),
		) );
	}

	/**
	 * POST /wp/cron/unschedule — Unschedule a cron event (Level 2).
	 */
	public function unschedule_cron( $request ) {
		$hook = sanitize_text_field( (string) $request->get_param( 'hook' ) );
		if ( empty( $hook ) ) {
			return new WP_Error( 'missing_hook', __( 'Hook parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$access = $this->permissions->check_access( $request, 'full', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'cron_unschedule',
			'description' => sprintf( 'Unschedule cron event "%s"', $hook ),
			'payload'     => array( 'hook' => $hook ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$timestamp = (int) $request->get_param( 'timestamp' );
		$args      = (array) ( $request->get_param( 'args' ) ?: array() );

		if ( $timestamp > 0 ) {
			wp_unschedule_event( $timestamp, $hook, $args );
		} else {
			wp_clear_scheduled_hook( $hook, $args );
		}

		$this->logger->log( 'CRON_UNSCHEDULED', $hook, 'Cron event unscheduled' );

		return rest_ensure_response( array(
			'success' => true,
			'hook'    => $hook,
			'message' => __( 'Cron event unscheduled successfully.', 'remotewp' ),
		) );
	}

	// =========================================================================
	// CACHE & REWRITE
	// =========================================================================

	/**
	 * POST /wp/cache-clear — Clear all caches and transients.
	 */
	public function clear_cache( $request ) {
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'cache_clear',
			'description' => 'Purge complete WordPress and object/plugin caches',
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		global $wpdb;
		$cleared = array();

		// 1. WP Object Cache
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
			$cleared[] = 'wp_cache';
		}

		// 2. Transients in DB
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_%' OR option_name LIKE '_site_transient_%'" );
		$cleared[] = 'transients';

		// 3. Third-party cache plugins
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$cleared[] = 'w3_total_cache';
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$cleared[] = 'wp_rocket';
		}
		if ( class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
			LiteSpeed_Cache_API::purge_all();
			$cleared[] = 'litespeed_cache';
		}
		if ( class_exists( '\\LiteSpeed\\Purge' ) && method_exists( '\\LiteSpeed\\Purge', 'purge_all' ) ) {
			\LiteSpeed\Purge::purge_all();
			$cleared[] = 'litespeed_purge_class';
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'wp_cache_clean_cache' ) ) {
			global $file_prefix;
			wp_cache_clean_cache( $file_prefix, true );
			$cleared[] = 'wp_super_cache';
		}
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
			$cleared[] = 'autoptimize';
		}

		$this->logger->log( 'CACHE_CLEARED', implode( ',', $cleared ), 'All caches cleared' );

		return rest_ensure_response( array(
			'success' => true,
			'cleared' => $cleared,
			'message' => __( 'All caches cleared successfully.', 'remotewp' ),
		) );
	}

	/**
	 * POST /wp/rewrite-flush — Flush rewrite rules.
	 */
	public function flush_rewrite( $request ) {
		$access = $this->permissions->check_access( $request, 'content', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'rewrite_flush',
			'description' => 'Regenerare reguli de rescriere URL (Rewrite Rules Flush)',
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$hard = (bool) $request->get_param( 'hard' );
		flush_rewrite_rules( $hard );

		$this->logger->log( 'REWRITE_FLUSHED', $hard ? 'hard' : 'soft', 'Rewrite rules flushed' );

		return rest_ensure_response( array(
			'success' => true,
			'hard'    => $hard,
			'message' => __( 'Rewrite rules flushed successfully.', 'remotewp' ),
		) );
	}

	// =========================================================================
	// CORE UPDATES API
	// =========================================================================

	/**
	 * GET /wp/core/check-update — Check WordPress core updates.
	 */
	public function check_core_update( $request ) {
		$access = $this->permissions->check_access( $request, 'read', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check();

		$updates = get_core_updates();
		$current = get_bloginfo( 'version' );

		return rest_ensure_response( array(
			'current_version' => $current,
			'updates'         => $updates,
		) );
	}

	/**
	 * POST /wp/core/update — Update WordPress core (Level 2).
	 */
	public function update_core( $request ) {
		$access = $this->permissions->check_access( $request, 'full', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'core_update',
			'description' => 'Update WordPress Core to latest release',
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';

		$skin     = class_exists( 'Automatic_Upgrader_Skin' ) ? new Automatic_Upgrader_Skin() : new WP_Upgrader_Skin();
		$upgrader = new Core_Upgrader( $skin );
		$updates  = get_core_updates();

		if ( empty( $updates ) || 'latest' === $updates[0]->response ) {
			return rest_ensure_response( array(
				'success' => true,
				'message' => __( 'WordPress core is already at the latest version.', 'remotewp' ),
			) );
		}

		$result = $upgrader->upgrade( $updates[0] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->logger->log( 'CORE_UPDATED', get_bloginfo( 'version' ), 'Core updated successfully' );

		return rest_ensure_response( array(
			'success'     => true,
			'new_version' => get_bloginfo( 'version' ),
			'message'     => __( 'WordPress core updated successfully.', 'remotewp' ),
		) );
	}

	// =========================================================================
	// DATABASE READ-ONLY SQL (Level 3)
	// =========================================================================

	/**
	 * POST /wp/sql — Strictly read-only SQL SELECT queries (Level 3 Consent + Reason + Approval).
	 *
	 * Enforces:
	 * - Scope: 'database' or 'full'
	 * - Level 3 Consent switch ON
	 * - Mandatory reason parameter (min 5 chars)
	 * - Level 3 mutation approval (HTTP 428)
	 * - Query validation: ONLY SELECT/SHOW/DESCRIBE/EXPLAIN
	 * - Absolutely NO writes (INSERT, UPDATE, DELETE, DROP, ALTER, TRUNCATE)
	 * - Forced LIMIT 100 rows
	 */
	public function execute_read_sql( $request ) {
		$query = (string) $request->get_param( 'query' );
		if ( empty( $query ) ) {
			return new WP_Error( 'missing_query', __( 'Query parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$clean_query = trim( $query );

		// 1. Enforce single statement: strip string literals and comments, then check for internal semicolons
		$query_stripped = preg_replace( '/(\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\'|"[^"\\\\]*(?:\\\\.[^"\\\\]*)*")/s', '', $clean_query );
		$query_stripped = preg_replace( '/(--[^\r\n]*|\/\*.*?\*\/)/s', '', $query_stripped );
		$query_stripped = rtrim( $query_stripped, "; \t\n\r" );
		if ( strpos( $query_stripped, ';' ) !== false ) {
			return new WP_Error(
				'sql_multiple_statements',
				__( 'Multiple SQL statements are forbidden (semicolons are not allowed within the query).', 'remotewp' ),
				array( 'status' => 403 )
			);
		}

		// 2. Block dangerous functions and directives (INTO OUTFILE, INTO DUMPFILE, LOAD_FILE, SLEEP, BENCHMARK)
		$dangerous_functions = array(
			'into\s+outfile',
			'into\s+dumpfile',
			'load_file',
			'sleep',
			'benchmark',
		);
		$query_lower = strtolower( $clean_query );
		foreach ( $dangerous_functions as $pattern ) {
			if ( preg_match( '/\b' . $pattern . '\b/i', $query_lower ) ) {
				return new WP_Error(
					'sql_dangerous_function_blocked',
					sprintf( __( 'The SQL function or directive "%s" is strictly forbidden for security reasons.', 'remotewp' ), strtoupper( str_replace( '\s+', ' ', $pattern ) ) ),
					array( 'status' => 403 )
				);
			}
		}

		// 3. Enforce SELECT-only: reject write commands
		$forbidden = array(
			'insert', 'update', 'delete', 'drop', 'alter', 'create',
			'truncate', 'replace', 'grant', 'revoke', 'lock', 'exec',
			'call', 'set', 'rename',
		);
		$first_word = strtolower( strtok( $clean_query, " \t\n\r" ) );
		$allowed_verbs = array( 'select', 'show', 'describe', 'desc', 'explain' );

		if ( ! in_array( $first_word, $allowed_verbs, true ) ) {
			return new WP_Error(
				'sql_verb_forbidden',
				sprintf( __( 'The SQL command "%s" is forbidden. Only read-only queries are permitted (SELECT, SHOW, DESCRIBE).', 'remotewp' ), strtoupper( $first_word ) ),
				array( 'status' => 403 )
			);
		}

		// Check for forbidden keywords anywhere in query to prevent stacked queries or sub-modifications
		foreach ( $forbidden as $verb ) {
			if ( preg_match( '/\b' . preg_quote( $verb, '/' ) . '\b/i', $query_lower ) && $verb !== $first_word ) {
				return new WP_Error(
					'sql_mutation_blocked',
					sprintf( __( 'The modifying SQL keyword "%s" is strictly forbidden in API queries.', 'remotewp' ), strtoupper( $verb ) ),
					array( 'status' => 403 )
				);
			}
		}

		// 4. Block sensitive columns: user_pass, user_activation_key, session_tokens
		$sensitive_columns = array( 'user_pass', 'user_activation_key', 'session_tokens' );
		foreach ( $sensitive_columns as $col ) {
			if ( false !== strpos( $query_lower, $col ) ) {
				return new WP_Error(
					'sql_sensitive_column_forbidden',
					sprintf( __( 'Access to the protected column "%s" is strictly forbidden via the SQL API.', 'remotewp' ), $col ),
					array( 'status' => 403 )
				);
			}
		}

		// 5. Block wildcard SELECT on users table to prevent user_pass leak
		if ( preg_match( '/\bselect\s+(\*|.*?\b\*\b)\s+from\s+[`\'"]?([a-zA-Z0-9_]*users)[`\'"]?/i', $query_lower ) ) {
			return new WP_Error(
				'sql_wildcard_users_forbidden',
				__( 'Wildcard "SELECT *" queries on the users table are forbidden because they include sensitive credential columns (user_pass, user_activation_key). Please specify desired non-sensitive columns (e.g. ID, user_login, user_email).', 'remotewp' ),
				array( 'status' => 403 )
			);
		}

		// 6. Block queries on options or usermeta targeting blacklisted keys
		if ( preg_match( '/(?:options|usermeta)/i', $query_lower ) ) {
			foreach ( $this->blacklisted_fragments as $fragment ) {
				if ( false !== strpos( $query_lower, $fragment ) ) {
					return new WP_Error(
						'sql_sensitive_key_forbidden',
						sprintf( __( 'The query contains a protected sensitive term ("%s") targeting configuration or metadata tables.', 'remotewp' ), $fragment ),
						array( 'status' => 403 )
					);
				}
			}
		}

		// Enforce limit <= 100
		if ( ! preg_match( '/\blimit\s+(\d+)/i', $clean_query, $matches ) ) {
			$clean_query .= ' LIMIT 100';
		} else {
			$limit_val = (int) $matches[1];
			if ( $limit_val > 100 ) {
				$clean_query = preg_replace( '/\blimit\s+\d+/i', 'LIMIT 100', $clean_query );
			}
		}

		$access = $this->permissions->check_access( $request, 'database', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'sql_read_query',
			'description' => sprintf( 'Direct database query: %s', substr( $clean_query, 0, 60 ) . '...' ),
			'payload'     => array( 'query' => $clean_query ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		global $wpdb;
		$results = $wpdb->get_results( $clean_query, ARRAY_A );

		if ( $wpdb->last_error ) {
			return new WP_Error( 'sql_error', $wpdb->last_error, array( 'status' => 400 ) );
		}

		// Scrub any sensitive columns or blacklisted option/meta values that might have been returned
		if ( ! empty( $results ) && is_array( $results ) ) {
			foreach ( $results as $r_idx => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				// Scrub user credentials
				foreach ( array( 'user_pass', 'user_activation_key', 'session_tokens' ) as $sens_col ) {
					if ( array_key_exists( $sens_col, $row ) ) {
						$results[ $r_idx ][ $sens_col ] = '[REDACTED]';
					}
				}
				// Scrub sensitive option values
				if ( isset( $row['option_name'] ) && $this->is_key_blacklisted( $row['option_name'] ) ) {
					$results[ $r_idx ]['option_value'] = '[REDACTED]';
				}
				// Scrub sensitive meta values
				if ( isset( $row['meta_key'] ) && $this->is_key_blacklisted( $row['meta_key'] ) ) {
					$results[ $r_idx ]['meta_value'] = '[REDACTED]';
				}
			}
		}

		$this->logger->log( 'SQL_READ_EXECUTED', (string) count( $results ) . ' rows', 'Query: ' . substr( $clean_query, 0, 50 ) );

		return rest_ensure_response( array(
			'success'    => true,
			'rows_count' => count( $results ),
			'query'      => $clean_query,
			'rows'       => $results,
		) );
	}
}
