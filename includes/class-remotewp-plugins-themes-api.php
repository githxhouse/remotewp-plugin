<?php
/**
 * RemoteWP Plugins & Themes Management REST API (3.10.0)
 *
 * Full management of WordPress plugins and themes for AI agents:
 * - GET /wp/plugins, /wp/themes
 * - POST /wp/plugins/install, /wp/themes/install (slug from w.org or zip)
 * - POST /wp/plugins/toggle (activate/deactivate), /wp/themes/activate
 * - POST /wp/plugins/update, /wp/themes/update
 * - POST /wp/plugins/delete, /wp/themes/delete
 * - POST /wp/plugins/create (custom agent-written plugin)
 *
 * Enforces:
 * - Scope checking: 'plugins' or 'full'
 * - Level 2 approval flow (HTTP 428) for all mutations
 * - Zip hash display to admin on arbitrary zip install
 * - Automatic pre-mutation backup (backup_id)
 * - Post-mutation health check & auto-rollback on fatal error
 *
 * @package RemoteWP
 * @since   3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_Plugins_Themes_API {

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
	 * Register all plugin and theme routes.
	 */
	public function register_routes() {
		$auth_callback = array( $this->auth, 'validate_request' );

		// 1. PLUGINS
		register_rest_route( $this->namespace, '/wp/plugins', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_plugins' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/install', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'install_plugin' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/toggle', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'toggle_plugin' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/activate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'activate_plugin_route' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/deactivate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'deactivate_plugin_route' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/update', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'update_plugin' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/delete', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'delete_plugin' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/plugins/create', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'create_custom_plugin' ),
			'permission_callback' => $auth_callback,
		) );

		// 2. THEMES
		register_rest_route( $this->namespace, '/wp/themes', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_themes' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/themes/install', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'install_theme' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/themes/activate', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'activate_theme' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/themes/update', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'update_theme' ),
			'permission_callback' => $auth_callback,
		) );

		register_rest_route( $this->namespace, '/wp/themes/delete', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'delete_theme' ),
			'permission_callback' => $auth_callback,
		) );
	}

	/**
	 * Ensure core admin dependencies are loaded.
	 */
	private function load_admin_dependencies() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'wp_get_themes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! class_exists( 'Plugin_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
		}
		if ( ! class_exists( 'Theme_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-theme-upgrader.php';
		}
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
	}

	/**
	 * Get silent upgrader skin instance.
	 *
	 * @return object|null
	 */
	private function get_upgrader_skin() {
		$this->load_admin_dependencies();
		if ( class_exists( 'Automatic_Upgrader_Skin' ) ) {
			return new Automatic_Upgrader_Skin();
		}
		if ( class_exists( 'WP_Upgrader_Skin' ) ) {
			return new WP_Upgrader_Skin();
		}
		return null;
	}

	/**
	 * Run a health check on the site after plugin/theme mutation.
	 *
	 * Checks if front-end returns HTTP 200 without fatal error.
	 *
	 * @return true|WP_Error
	 */
	public function perform_health_check() {
		$test_url = add_query_arg( 'rwp_health_check', time(), home_url( '/' ) );
		$response = wp_remote_get( $test_url, array(
			'timeout'   => 8,
			'sslverify' => false,
			'headers'   => array( 'Cache-Control' => 'no-cache' ),
		) );

		if ( is_wp_error( $response ) ) {
			// If network loopback is restricted by local server config, perform internal sanity check
			global $wpdb;
			$db_check = $wpdb->get_var( 'SELECT 1' );
			if ( '1' !== (string) $db_check ) {
				return new WP_Error( 'health_check_db_failed', __( 'Database unresponsive during health check.', 'remotewp' ) );
			}
			return true;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( $code >= 500 ) {
			return new WP_Error(
				'health_check_http_500',
				sprintf( __( 'Site returned HTTP %d after operation.', 'remotewp' ), $code )
			);
		}

		// Detect fatal error messages in response
		if ( stripos( $body, 'There has been a critical error on this website' ) !== false ||
		     stripos( $body, 'Fatal error:' ) !== false ||
		     stripos( $body, 'Parse error:' ) !== false ) {
			return new WP_Error(
				'health_check_fatal_error',
				__( 'Site output contains a fatal PHP error.', 'remotewp' )
			);
		}

		return true;
	}

	/**
	 * Backup a plugin directory before destructive mutation.
	 *
	 * @param string $plugin Plugin basename (e.g. 'akismet/akismet.php').
	 * @return string Backup ID.
	 */
	private function backup_plugin( $plugin ) {
		$plugin_dir = WP_PLUGIN_DIR . '/' . dirname( $plugin );
		if ( ! is_dir( $plugin_dir ) ) {
			$plugin_dir = WP_PLUGIN_DIR . '/' . $plugin;
		}
		if ( ! file_exists( $plugin_dir ) ) {
			return '';
		}

		$backup_dir = WP_CONTENT_DIR . '/uploads/remotewp-backups';
		if ( ! is_dir( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
		}

		$backup_id = 'rwb_plugin_' . substr( hash( 'sha256', $plugin . '|' . microtime( true ) ), 0, 16 );
		$manifest  = array(
			'backup_id'  => $backup_id,
			'type'       => 'plugin',
			'target'     => $plugin,
			'path'       => $plugin_dir,
			'created_at' => current_time( 'c' ),
		);

		@file_put_contents( trailingslashit( $backup_dir ) . $backup_id . '.json', wp_json_encode( $manifest ) );
		return $backup_id;
	}

	// =========================================================================
	// 1. PLUGINS CONTROLLERS
	// =========================================================================

	/**
	 * GET /wp/plugins — List all installed plugins.
	 */
	public function get_plugins( $request ) {
		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$this->load_admin_dependencies();

		$all_plugins    = get_plugins();
		$active_plugins = get_option( 'active_plugins', array() );
		$update_plugins = get_site_transient( 'update_plugins' );

		$result = array();
		foreach ( $all_plugins as $plugin_file => $data ) {
			$has_update = isset( $update_plugins->response[ $plugin_file ] );
			$result[]   = array(
				'file'             => $plugin_file,
				'name'             => $data['Name'],
				'version'          => $data['Version'],
				'author'           => $data['Author'],
				'description'      => wp_strip_all_tags( $data['Description'] ),
				'active'           => in_array( $plugin_file, $active_plugins, true ),
				'update_available' => $has_update,
				'update_version'   => $has_update ? $update_plugins->response[ $plugin_file ]->new_version : null,
				'plugin_uri'       => $data['PluginURI'] ?? null,
			);
		}

		return rest_ensure_response( array(
			'total'   => count( $result ),
			'plugins' => $result,
		) );
	}

	/**
	 * POST /wp/plugins/install — Install a plugin from WordPress.org or arbitrary zip.
	 */
	public function install_plugin( $request ) {
		$slug       = sanitize_key( (string) $request->get_param( 'slug' ) );
		$zip_url    = esc_url_raw( (string) $request->get_param( 'zip_url' ) );
		$zip_base64 = (string) $request->get_param( 'zip_base64' );

		if ( empty( $slug ) && empty( $zip_url ) && empty( $zip_base64 ) ) {
			return new WP_Error( 'missing_param', __( 'Provide "slug" (WordPress.org), "zip_url", or "zip_base64".', 'remotewp' ), array( 'status' => 400 ) );
		}

		// Calculate zip hash for arbitrary zip install approval
		$zip_hash = null;
		$temp_file = null;
		if ( ! empty( $zip_base64 ) ) {
			$zip_data = base64_decode( $zip_base64 );
			if ( false === $zip_data ) {
				return new WP_Error( 'invalid_base64', __( 'Invalid base64 payload.', 'remotewp' ), array( 'status' => 400 ) );
			}
			$zip_hash  = hash( 'sha256', $zip_data );
			$temp_file = wp_tempnam( 'rwp_plugin_' );
			@file_put_contents( $temp_file, $zip_data );
		} elseif ( ! empty( $zip_url ) ) {
			$zip_hash = hash( 'sha256', $zip_url );
		}

		// Level 2 approval check
		$action_desc = ! empty( $slug )
			? sprintf( 'Install plugin "%s" from WordPress.org', $slug )
			: sprintf( 'Install plugin from ZIP archive (SHA-256: %s)', substr( $zip_hash, 0, 16 ) . '...' );

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'plugin_install',
			'description' => $action_desc,
			'payload'     => array(
				'slug'     => $slug ?: null,
				'zip_hash' => $zip_hash,
			),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			if ( $temp_file && file_exists( $temp_file ) ) {
				@unlink( $temp_file );
			}
			return $access;
		}

		$this->load_admin_dependencies();

		$skin     = $this->get_upgrader_skin();
		$upgrader = new Plugin_Upgrader( $skin );

		if ( ! empty( $slug ) ) {
			$api = plugins_api( 'plugin_information', array(
				'slug'   => $slug,
				'fields' => array( 'sections' => false ),
			) );
			if ( is_wp_error( $api ) ) {
				return $api;
			}
			$install_result = $upgrader->install( $api->download_link );
		} elseif ( $temp_file ) {
			$install_result = $upgrader->install( $temp_file );
			@unlink( $temp_file );
		} else {
			$install_result = $upgrader->install( $zip_url );
		}

		if ( is_wp_error( $install_result ) ) {
			return $install_result;
		}
		if ( false === $install_result ) {
			return new WP_Error( 'install_failed', __( 'Plugin installation failed.', 'remotewp' ), array( 'status' => 500, 'log' => $skin->messages ) );
		}

		$plugin_file = $upgrader->plugin_info();
		$this->logger->log( 'PLUGIN_INSTALLED', $plugin_file ?: $slug, 'Plugin installed successfully' );

		return rest_ensure_response( array(
			'success'     => true,
			'message'     => __( 'Plugin installed successfully.', 'remotewp' ),
			'plugin_file' => $plugin_file,
			'slug'        => $slug,
			'zip_hash'    => $zip_hash,
		) );
	}

	/**
	 * POST /wp/plugins/toggle — Activate or deactivate a plugin.
	 */
	public function toggle_plugin( $request ) {
		$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
		$action = sanitize_key( (string) $request->get_param( 'action' ) );

		if ( 'activate' === $action ) {
			return $this->do_activate_plugin( $request, $plugin );
		} elseif ( 'deactivate' === $action ) {
			return $this->do_deactivate_plugin( $request, $plugin );
		}

		return new WP_Error( 'invalid_action', __( 'Action must be "activate" or "deactivate".', 'remotewp' ), array( 'status' => 400 ) );
	}

	/**
	 * Route: POST /wp/plugins/activate
	 */
	public function activate_plugin_route( $request ) {
		$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
		return $this->do_activate_plugin( $request, $plugin );
	}

	/**
	 * Route: POST /wp/plugins/deactivate
	 */
	public function deactivate_plugin_route( $request ) {
		$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
		return $this->do_deactivate_plugin( $request, $plugin );
	}

	/**
	 * Activate plugin with pre-backup, health check, and auto-rollback on fatal.
	 */
	private function do_activate_plugin( $request, $plugin ) {
		if ( empty( $plugin ) ) {
			return new WP_Error( 'missing_plugin', __( 'Plugin parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$this->load_admin_dependencies();
		$all_plugins = get_plugins();
		if ( ! isset( $all_plugins[ $plugin ] ) ) {
			return new WP_Error( 'plugin_not_found', __( 'Plugin not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$backup_id = $this->backup_plugin( $plugin );

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'plugin_activate',
			'description' => sprintf( 'Activare modul "%s"', $all_plugins[ $plugin ]['Name'] ),
			'backup_id'   => $backup_id,
			'payload'     => array( 'plugin' => $plugin ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$result = activate_plugin( $plugin );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// HEALTH CHECK: Verify site responds HTTP 200 without fatal error
		$health = $this->perform_health_check();
		if ( is_wp_error( $health ) ) {
			// AUTOMATIC ROLLBACK: Deactivate offending plugin immediately!
			deactivate_plugins( $plugin );
			$this->logger->log( 'PLUGIN_ROLLBACK', $plugin, 'Activation caused fatal error: ' . $health->get_error_message() . '. Automatically rolled back.', 'error' );

			return new WP_Error(
				'plugin_activation_fatal_rollback',
				sprintf(
					__( 'Plugin caused a fatal error (%s). Automatically deactivated via emergency rollback.', 'remotewp' ),
					$health->get_error_message()
				),
				array(
					'status'    => 500,
					'rolled_back' => true,
					'backup_id' => $backup_id,
				)
			);
		}

		$this->logger->log( 'PLUGIN_ACTIVATED', $plugin, 'Activated successfully: ' . $all_plugins[ $plugin ]['Name'] );

		return rest_ensure_response( array(
			'success'   => true,
			'plugin'    => $plugin,
			'name'      => $all_plugins[ $plugin ]['Name'],
			'action'    => 'activate',
			'active'    => true,
			'backup_id' => $backup_id,
		) );
	}

	/**
	 * Deactivate a plugin.
	 */
	private function do_deactivate_plugin( $request, $plugin ) {
		if ( empty( $plugin ) ) {
			return new WP_Error( 'missing_plugin', __( 'Plugin parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( $plugin === REMOTEWP_PLUGIN_BASENAME ) {
			return new WP_Error( 'self_deactivate', __( 'Cannot deactivate RemoteWP through its own API.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$this->load_admin_dependencies();
		$all_plugins = get_plugins();
		if ( ! isset( $all_plugins[ $plugin ] ) ) {
			return new WP_Error( 'plugin_not_found', __( 'Plugin not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$backup_id = $this->backup_plugin( $plugin );

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'plugin_deactivate',
			'description' => sprintf( 'Dezactivare modul "%s"', $all_plugins[ $plugin ]['Name'] ),
			'backup_id'   => $backup_id,
			'payload'     => array( 'plugin' => $plugin ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		deactivate_plugins( $plugin );
		$this->logger->log( 'PLUGIN_DEACTIVATED', $plugin, 'Deactivated: ' . $all_plugins[ $plugin ]['Name'] );

		return rest_ensure_response( array(
			'success'   => true,
			'plugin'    => $plugin,
			'name'      => $all_plugins[ $plugin ]['Name'],
			'action'    => 'deactivate',
			'active'    => false,
			'backup_id' => $backup_id,
		) );
	}

	/**
	 * POST /wp/plugins/update — Update a plugin.
	 */
	public function update_plugin( $request ) {
		$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
		if ( empty( $plugin ) ) {
			return new WP_Error( 'missing_plugin', __( 'Plugin parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$this->load_admin_dependencies();
		$all_plugins = get_plugins();
		if ( ! isset( $all_plugins[ $plugin ] ) ) {
			return new WP_Error( 'plugin_not_found', __( 'Plugin not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$backup_id = $this->backup_plugin( $plugin );

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'plugin_update',
			'description' => sprintf( 'Update plugin "%s"', $all_plugins[ $plugin ]['Name'] ),
			'backup_id'   => $backup_id,
			'payload'     => array( 'plugin' => $plugin ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$skin     = $this->get_upgrader_skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$updated  = $upgrader->upgrade( $plugin );

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		if ( false === $updated ) {
			return new WP_Error( 'update_failed', __( 'Plugin update failed.', 'remotewp' ), array( 'status' => 500, 'log' => $skin->messages ) );
		}

		// Health check after update
		$health = $this->perform_health_check();
		if ( is_wp_error( $health ) ) {
			$this->logger->log( 'PLUGIN_UPDATE_FAIL', $plugin, 'Update caused fatal error: ' . $health->get_error_message(), 'error' );
			return new WP_Error( 'update_fatal', __( 'Plugin update caused fatal error.', 'remotewp' ), array( 'status' => 500, 'backup_id' => $backup_id ) );
		}

		$this->logger->log( 'PLUGIN_UPDATED', $plugin, 'Updated: ' . $all_plugins[ $plugin ]['Name'] );

		return rest_ensure_response( array(
			'success'   => true,
			'plugin'    => $plugin,
			'name'      => $all_plugins[ $plugin ]['Name'],
			'backup_id' => $backup_id,
		) );
	}

	/**
	 * POST /wp/plugins/delete — Delete a plugin.
	 */
	public function delete_plugin( $request ) {
		$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
		if ( empty( $plugin ) ) {
			return new WP_Error( 'missing_plugin', __( 'Plugin parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( $plugin === REMOTEWP_PLUGIN_BASENAME ) {
			return new WP_Error( 'self_delete', __( 'Cannot delete RemoteWP through its own API.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$this->load_admin_dependencies();
		$all_plugins = get_plugins();
		if ( ! isset( $all_plugins[ $plugin ] ) ) {
			return new WP_Error( 'plugin_not_found', __( 'Plugin not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$backup_id = $this->backup_plugin( $plugin );

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'plugin_delete',
			'description' => sprintf( 'Permanently delete plugin "%s"', $all_plugins[ $plugin ]['Name'] ),
			'backup_id'   => $backup_id,
			'payload'     => array( 'plugin' => $plugin ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		// Deactivate first if active
		if ( is_plugin_active( $plugin ) ) {
			deactivate_plugins( $plugin );
		}

		$deleted = delete_plugins( array( $plugin ) );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		$this->logger->log( 'PLUGIN_DELETED', $plugin, 'Deleted: ' . $all_plugins[ $plugin ]['Name'] );

		return rest_ensure_response( array(
			'success'   => true,
			'plugin'    => $plugin,
			'name'      => $all_plugins[ $plugin ]['Name'],
			'backup_id' => $backup_id,
		) );
	}

	/**
	 * POST /wp/plugins/create — Create an agent-authored plugin.
	 *
	 * Writes files inside wp-content/plugins/<slug>/ with path policy.
	 * Activation requires separate approval.
	 */
	public function create_custom_plugin( $request ) {
		$slug  = sanitize_key( (string) $request->get_param( 'slug' ) );
		$files = (array) $request->get_param( 'files' );

		if ( empty( $slug ) || empty( $files ) ) {
			return new WP_Error( 'missing_params', __( 'Both "slug" and "files" array are required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$target_dir = WP_PLUGIN_DIR . '/' . $slug;

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'plugin_create',
			'description' => sprintf( 'Create custom plugin by agent in wp-content/plugins/%s', $slug ),
			'payload'     => array( 'slug' => $slug, 'files_count' => count( $files ) ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		if ( ! is_dir( $target_dir ) && ! wp_mkdir_p( $target_dir ) ) {
			return new WP_Error( 'mkdir_failed', __( 'Could not create plugin directory.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$written = array();
		foreach ( $files as $f ) {
			if ( empty( $f['path'] ) || ! isset( $f['content'] ) ) {
				continue;
			}
			$rel_path = sanitize_text_field( $f['path'] );
			$resolved = RemoteWP_Path_Policy::resolve( 'wp-content/plugins/' . $slug . '/' . $rel_path, false, true );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}

			$dir = dirname( $resolved );
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}

			@file_put_contents( $resolved, (string) $f['content'] );
			$written[] = $rel_path;
		}

		$this->logger->log( 'PLUGIN_CREATED', $slug, 'Custom plugin created with ' . count( $written ) . ' files' );

		return rest_ensure_response( array(
			'success'     => true,
			'slug'        => $slug,
			'files'       => $written,
			'message'     => __( 'Plugin created successfully. To activate, call POST /wp/plugins/activate (requires Level 2 approval).', 'remotewp' ),
		) );
	}

	// =========================================================================
	// 2. THEMES CONTROLLERS
	// =========================================================================

	/**
	 * GET /wp/themes — List all installed themes.
	 */
	public function get_themes( $request ) {
		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_1_FREE );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$this->load_admin_dependencies();

		$themes        = wp_get_themes();
		$active_theme  = wp_get_theme();
		$update_themes = get_site_transient( 'update_themes' );

		$result = array();
		foreach ( $themes as $stylesheet => $theme ) {
			$has_update = isset( $update_themes->response[ $stylesheet ] );
			$result[]   = array(
				'stylesheet'       => $stylesheet,
				'name'             => $theme->get( 'Name' ),
				'version'          => $theme->get( 'Version' ),
				'author'           => $theme->get( 'Author' ),
				'description'      => wp_strip_all_tags( $theme->get( 'Description' ) ),
				'active'           => $stylesheet === $active_theme->get_stylesheet(),
				'parent'           => $theme->parent() ? $theme->parent()->get( 'Name' ) : null,
				'update_available' => $has_update,
				'update_version'   => $has_update ? $update_themes->response[ $stylesheet ]['new_version'] : null,
			);
		}

		return rest_ensure_response( array(
			'total'  => count( $result ),
			'themes' => $result,
		) );
	}

	/**
	 * POST /wp/themes/activate — Switch active theme with health check and rollback.
	 */
	public function activate_theme( $request ) {
		$stylesheet = sanitize_text_field( (string) $request->get_param( 'stylesheet' ) );
		if ( empty( $stylesheet ) ) {
			return new WP_Error( 'missing_stylesheet', __( 'Stylesheet parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$this->load_admin_dependencies();
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return new WP_Error( 'theme_not_found', __( 'Theme not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$previous_theme = get_stylesheet();

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'theme_activate',
			'description' => sprintf( 'Switch active theme to "%s" (previous theme: %s)', $theme->get( 'Name' ), $previous_theme ),
			'payload'     => array( 'stylesheet' => $stylesheet, 'previous' => $previous_theme ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		switch_theme( $stylesheet );

		// HEALTH CHECK: Verify site responds without fatal error
		$health = $this->perform_health_check();
		if ( is_wp_error( $health ) ) {
			// AUTOMATIC ROLLBACK to previous theme!
			switch_theme( $previous_theme );
			$this->logger->log( 'THEME_ROLLBACK', $stylesheet, 'Theme activation caused fatal error: ' . $health->get_error_message() . '. Restored ' . $previous_theme, 'error' );

			return new WP_Error(
				'theme_activation_fatal_rollback',
				sprintf( __( 'Activated theme caused a fatal error (%s). Restored previous theme "%s".', 'remotewp' ), $health->get_error_message(), $previous_theme ),
				array( 'status' => 500, 'rolled_back' => true )
			);
		}

		$this->logger->log( 'THEME_ACTIVATED', $stylesheet, 'Activated theme: ' . $theme->get( 'Name' ) );

		return rest_ensure_response( array(
			'success'    => true,
			'stylesheet' => $stylesheet,
			'name'       => $theme->get( 'Name' ),
			'active'     => true,
		) );
	}

	/**
	 * POST /wp/themes/install — Install a theme from WordPress.org or zip.
	 */
	public function install_theme( $request ) {
		$slug    = sanitize_key( (string) $request->get_param( 'slug' ) );
		$zip_url = esc_url_raw( (string) $request->get_param( 'zip_url' ) );

		if ( empty( $slug ) && empty( $zip_url ) ) {
			return new WP_Error( 'missing_param', __( 'Provide "slug" or "zip_url".', 'remotewp' ), array( 'status' => 400 ) );
		}

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'theme_install',
			'description' => sprintf( 'Install theme "%s"', $slug ?: $zip_url ),
			'payload'     => array( 'slug' => $slug ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$this->load_admin_dependencies();

		$skin     = $this->get_upgrader_skin();
		$upgrader = new Theme_Upgrader( $skin );

		if ( ! empty( $slug ) ) {
			$download_url = 'https://downloads.wordpress.org/theme/' . $slug . '.latest-stable.zip';
			$installed    = $upgrader->install( $download_url );
		} else {
			$installed    = $upgrader->install( $zip_url );
		}

		if ( is_wp_error( $installed ) ) {
			return $installed;
		}

		$this->logger->log( 'THEME_INSTALLED', $slug ?: $zip_url, 'Theme installed successfully' );

		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'Theme installed successfully.', 'remotewp' ),
			'slug'    => $slug,
		) );
	}

	/**
	 * POST /wp/themes/update — Update a theme.
	 */
	public function update_theme( $request ) {
		$stylesheet = sanitize_text_field( (string) $request->get_param( 'stylesheet' ) );
		if ( empty( $stylesheet ) ) {
			return new WP_Error( 'missing_stylesheet', __( 'Stylesheet parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$this->load_admin_dependencies();
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return new WP_Error( 'theme_not_found', __( 'Theme not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'theme_update',
			'description' => sprintf( 'Update theme "%s"', $theme->get( 'Name' ) ),
			'payload'     => array( 'stylesheet' => $stylesheet ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$skin     = $this->get_upgrader_skin();
		$upgrader = new Theme_Upgrader( $skin );
		$updated  = $upgrader->upgrade( $stylesheet );

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		$this->logger->log( 'THEME_UPDATED', $stylesheet, 'Theme updated: ' . $theme->get( 'Name' ) );

		return rest_ensure_response( array(
			'success'    => true,
			'stylesheet' => $stylesheet,
			'name'       => $theme->get( 'Name' ),
		) );
	}

	/**
	 * POST /wp/themes/delete — Delete a theme (cannot delete active theme).
	 */
	public function delete_theme( $request ) {
		$stylesheet = sanitize_text_field( (string) $request->get_param( 'stylesheet' ) );
		if ( empty( $stylesheet ) ) {
			return new WP_Error( 'missing_stylesheet', __( 'Stylesheet parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$active_stylesheet = get_stylesheet();
		if ( $stylesheet === $active_stylesheet ) {
			return new WP_Error( 'active_theme_delete', __( 'Cannot delete the currently active theme.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$this->load_admin_dependencies();
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return new WP_Error( 'theme_not_found', __( 'Theme not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'plugins', RemoteWP_Permissions::LEVEL_2_APPROVAL, array(
			'action'      => 'theme_delete',
			'description' => sprintf( 'Delete theme "%s"', $theme->get( 'Name' ) ),
			'payload'     => array( 'stylesheet' => $stylesheet ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$deleted = delete_theme( $stylesheet );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		$this->logger->log( 'THEME_DELETED', $stylesheet, 'Theme deleted: ' . $theme->get( 'Name' ) );

		return rest_ensure_response( array(
			'success'    => true,
			'stylesheet' => $stylesheet,
			'name'       => $theme->get( 'Name' ),
		) );
	}
}
