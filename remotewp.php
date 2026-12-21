<?php
/**
 * Plugin Name: RemoteWP
 * Plugin URI:  https://remotewp.dev
 * Description: The AI-Ready WordPress Bridge. Let AI agents manage your WordPress site remotely through a secure REST API — no SSH or FTP needed.
 * Version:     3.10.4
 * Author:      X-HOUSE SRL
 * Author URI:  https://xhouse.ro
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: remotewp
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// --- WordPress version compatibility check ---
define( 'REMOTEWP_MIN_WP_VERSION', '5.8' );

if ( version_compare( get_bloginfo( 'version' ), REMOTEWP_MIN_WP_VERSION, '<' ) ) {
	add_action( 'admin_notices', function () {
		$current = get_bloginfo( 'version' );
		echo '<div class="notice notice-error" style="border-left-color:#dc3545;padding:12px 16px;">';
		echo '<p style="font-size:14px;margin:0 0 6px;"><strong>RemoteWP — WordPress Update Required</strong></p>';
		echo '<p style="margin:0;">RemoteWP requires <strong>WordPress ' . esc_html( REMOTEWP_MIN_WP_VERSION ) . '+</strong>. ';
		echo 'Your current version is <strong>' . esc_html( $current ) . '</strong>.</p>';
		echo '<p style="margin:8px 0 0;"><a href="' . esc_url( admin_url( 'update-core.php' ) ) . '" class="button button-primary" style="margin-right:8px;">Update WordPress Now</a>';
		echo '<a href="https://remotewp.dev/docs/requirements" target="_blank" rel="noopener" style="text-decoration:underline;">Learn more</a></p>';
		echo '</div>';
	} );



	return; // Stop loading the rest of the plugin
}

// Plugin constants
define( 'REMOTEWP_VERSION', '3.10.4' );
define( 'REMOTEWP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'REMOTEWP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'REMOTEWP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'REMOTEWP_API_NAMESPACE', 'helper/v1' );
define( 'REMOTEWP_API_V2_NAMESPACE', 'remotewp/v2' );


// Open Core: detect if Pro module is installed
// Full build: pro/ folder exists directly (internal/admin use)
// Pro build: module downloaded from server (stored encrypted in wp-content/remotewp-pro/)
define( 'REMOTEWP_IS_FULL', file_exists( REMOTEWP_PLUGIN_DIR . 'pro/full.txt' ) );
define( 'REMOTEWP_HAS_LOCAL_PRO', file_exists( REMOTEWP_PLUGIN_DIR . 'pro/class-remotewp-fs-api-pro.php' ) );
define( 'REMOTEWP_IS_PRO', REMOTEWP_HAS_LOCAL_PRO || file_exists( WP_CONTENT_DIR . '/remotewp-pro/module.enc' ) );

/**
 * Resolve an internal license key only when a private build injects it.
 * Public/Core packages never contain a key or an obfuscation secret.
 *
 * @return string Decoded key or empty string.
 */
function remotewp_decode_internal_key() {
	return defined( 'REMOTEWP_INTERNAL_LICENSE_KEY' )
		? (string) REMOTEWP_INTERNAL_LICENSE_KEY
		: '';
}

/**
 * Load plugin textdomain for translations.
 */
function remotewp_load_textdomain() {
	load_plugin_textdomain( 'remotewp', false, dirname( REMOTEWP_PLUGIN_BASENAME ) . '/languages' );
}
add_action( 'init', 'remotewp_load_textdomain' );

/**
 * Load all required class files.
 */
function remotewp_load_classes() {
	$includes = REMOTEWP_PLUGIN_DIR . 'includes/';

	$core_files = array(
		'class-remotewp-logger.php',
		'class-remotewp-rate-limiter.php',
		'class-remotewp-permissions.php',
		'class-remotewp-license.php',
		'class-remotewp-operation-safety.php',
		'class-remotewp-operation-coordinator.php',
		'class-remotewp-data-redactor.php',
		'class-remotewp-content-handles.php',
		'class-remotewp-patch-engine.php',
		'class-remotewp-v2-response.php',
		'class-remotewp-v2-contract.php',
		'class-remotewp-connection-context.php',
		'class-remotewp-v2-token-store.php',
		'class-remotewp-rollout-policy.php',
		'class-remotewp-verification-manifest.php',
		'class-remotewp-path-policy.php',
		'class-remotewp-auth.php',
		'class-remotewp-fs-api.php',
		'class-remotewp-handoff-api.php',
		'class-remotewp-admin.php',
		'class-remotewp-updater.php',
		'class-remotewp-pro-loader.php',
		'class-remotewp-approval.php',
		'class-remotewp-wpconfig-editor.php',
		'class-remotewp-htaccess-editor.php',
		'class-remotewp-guarded-file.php',
		'class-remotewp-options-writer.php',
		'class-remotewp-maintenance.php',
		'class-remotewp-perf-api.php',
		'class-remotewp-content-api.php',
		'class-remotewp-plugins-themes-api.php',
		'class-remotewp-personal-data-api.php',
		'class-remotewp-system-api.php',
	);

	foreach ( $core_files as $file ) {
		$path = $includes . $file;
		if ( file_exists( $path ) ) {
			require_once $path;
		} else {
			return false;
		}
	}

	// Pro classes loading
	if ( REMOTEWP_HAS_LOCAL_PRO ) {
		$pro = REMOTEWP_PLUGIN_DIR . 'pro/';
		$pro_files = array(
			'class-remotewp-fs-api-pro.php',
			'class-remotewp-wp-api.php',
			'class-remotewp-admin-pro.php',
		);
		foreach ( $pro_files as $file ) {
			$path = $pro . $file;
			if ( file_exists( $path ) ) {
				require_once $path;
			}
		}
	}

	return true;
}

/**
 * Initialize the plugin after all classes are loaded.
 */
function remotewp_init() {
	if ( ! remotewp_load_classes() ) {
		return;
	}

	// Correlate every RemoteWP REST response with the caller's request. This
	// also covers authentication/permission failures that happen before a
	// route handler can build the v2 response envelope.
	add_filter( 'rest_post_dispatch', 'remotewp_attach_request_id_header', 10, 3 );

	$logger       = new RemoteWP_Logger();
	$rate_limiter = new RemoteWP_Rate_Limiter();
	$license      = new RemoteWP_License();
	$permissions  = new RemoteWP_Permissions( $license, $logger );
	$auth         = new RemoteWP_Auth( $rate_limiter, $logger, $permissions );
	$permissions->set_auth( $auth );

	// Core free endpoints (always active)
	new RemoteWP_FS_API( $auth, $permissions, $logger, $license );
	new RemoteWP_Handoff_API( $auth, $license );
	new RemoteWP_Admin( $auth, $permissions, $logger, $license );
	new RemoteWP_Content_API( $auth, $permissions, $logger, $license );
	new RemoteWP_Plugins_Themes_API( $auth, $permissions, $logger, $license );
	new RemoteWP_Personal_Data_API( $auth, $permissions, $logger, $license );
	new RemoteWP_System_API( $auth, $permissions, $logger, $license );

	// Auto-updater (Pro builds with active license)
	new RemoteWP_Updater();

	// Pro endpoints loading
	$pro_loaded = false;

	if ( REMOTEWP_HAS_LOCAL_PRO ) {
		// Full/internal build: classes already loaded directly
		$pro_loaded = true;
	} elseif ( class_exists( 'RemoteWP_Pro_Loader' ) ) {
		// Server-delivered Pro: decrypt cached module if present locally and license is active Pro.
		$loader = new RemoteWP_Pro_Loader( $license );
		if ( $loader->has_module() ) {
			if ( ! $license->is_pro() ) {
				// Expired or free tier: purge module
				$loader->delete_module();
			} elseif ( RemoteWP_Pro_Loader::is_needed_for_request() ) {
				// 3.10.4: only RemoteWP REST routes, wp-admin and WP-CLI need Pro.
				// load_or_refresh_module() also recovers a module that no longer
				// decrypts (license key unreadable -> module fetched via site token).
				$pro_loaded = $loader->load_or_refresh_module();
			}
		}
	}

	if ( $pro_loaded && class_exists( 'RemoteWP_FS_API_Pro' ) ) {
		new RemoteWP_FS_API_Pro( $auth, $permissions, $logger, $license );
		new RemoteWP_WP_API( $auth, $permissions, $logger, $license );
		new RemoteWP_Perf_API( $auth, $permissions, $logger );
		new RemoteWP_Admin_Pro( $auth, $permissions, $logger, $license );
	}
}
add_action( 'plugins_loaded', 'remotewp_init' );

/**
 * 3.10.4: one clear admin message instead of repeated error_log lines when the
 * stored license key can no longer be read (e.g. WordPress security keys were
 * regenerated in wp-config.php before 3.10.4, or the site was moved).
 */
function remotewp_license_admin_notice() {
	if ( ! current_user_can( 'manage_options' ) || ! get_option( 'remotewp_license_key_unreadable' ) ) {
		return;
	}
	$url = admin_url( 'admin.php?page=remotewp&tab=license' );
	echo '<div class="notice notice-warning"><p><strong>RemoteWP:</strong> ';
	echo esc_html__( 'The saved license key can no longer be read on this site (WordPress security keys changed or the site was moved). Pro keeps working through the site token while the license is active on remotewp.dev. Please re-enter your license key.', 'remotewp' );
	echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Re-enter license key', 'remotewp' ) . '</a></p></div>';
}
add_action( 'admin_notices', 'remotewp_license_admin_notice' );

/**
 * Add a safe correlation header to RemoteWP REST responses.
 *
 * A web application firewall may reject a request before WordPress runs; in
 * that case no PHP response header is possible and the WAF audit log remains
 * the source of truth. If WordPress receives the request, this header gives
 * the agent one value to use when matching site logs and the central log.
 *
 * @param WP_HTTP_Response|WP_Error $response REST response.
 * @param WP_REST_Server            $server   REST server.
 * @param WP_REST_Request           $request  Incoming request.
 * @return WP_HTTP_Response|WP_Error
 */
function remotewp_attach_request_id_header( $response, $server, $request ) {
	if ( ! $request instanceof WP_REST_Request ) {
		return $response;
	}

	$route    = (string) $request->get_route();
	$prefixes = array(
		'/' . trim( REMOTEWP_API_NAMESPACE, '/' ),
		'/' . trim( REMOTEWP_API_V2_NAMESPACE, '/' ),
	);
	$is_remote_wp_route = false;
	foreach ( $prefixes as $prefix ) {
		if ( $route === $prefix || 0 === strpos( $route, $prefix . '/' ) ) {
			$is_remote_wp_route = true;
			break;
		}
	}

	if ( ! $is_remote_wp_route ) {
		return $response;
	}

	if ( ! headers_sent() ) {
		@header( 'X-LiteSpeed-Cache-Control: no-cache' );
		@header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
		@header( 'Pragma: no-cache' );
	}

	if ( $response instanceof WP_REST_Response ) {
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
	}

	return RemoteWP_V2_Response::attach_request_id_header( $response, $request );
}

/**
 * Activation: generate initial token and set default options.
 */
function remotewp_activate() {
	// Load core classes to prevent Class 'RemoteWP_License' not found fatal error during activation
	remotewp_load_classes();

	// Generate token if not exists
	if ( ! get_option( 'remotewp_api_token' ) ) {
		$token = '';
		if ( function_exists( 'random_bytes' ) ) {
			try {
				$token = bin2hex( random_bytes( 32 ) );
			} catch ( Exception $e ) {
				$token = '';
			}
		}
		
		if ( empty( $token ) ) {
			// Fallback to a safe WordPress random generator
			$token = wp_generate_password( 64, false );
		}
		
		update_option( 'remotewp_api_token', $token );
		update_option( 'remotewp_token_created_at', time() );
	}

	// Default settings
	$defaults = array(
		'remotewp_rate_limit'          => 60,
		'remotewp_ip_whitelist'        => '',
		'remotewp_permission_level'    => 'full',
		'remotewp_path_restrictions'   => '',
		'remotewp_lockout_threshold'   => 5,
		'remotewp_lockout_duration'    => 15,
		'remotewp_trust_proxy'         => 0,
		'remotewp_token_ttl'           => 0,  // 0 = never expire (backward compatible)
		'remotewp_token_created_at'    => time(),
		'remotewp_master_password'     => '',  // Owner lock: empty = disabled (Full build only)
		'remotewp_safety_kill_switch'  => 0,
		'remotewp_v2_mutations_enabled'=> 1,
		'remotewp_v2_mutation_allowlist' => '',
		'remotewp_redaction_extra_keys' => '',
		'remotewp_backup_retention_days' => 0,
		'remotewp_backup_max_records' => 0,
	);

	foreach ( $defaults as $key => $value ) {
		if ( false === get_option( $key ) ) {
			add_option( $key, $value );
		}
	}

	// License defaults
	if ( false === get_option( 'remotewp_license_status' ) ) {
		add_option( 'remotewp_license_status', 'inactive' );
		add_option( 'remotewp_license_tier', 'free' );
	}

	// Full build: auto-activate with internal key (no manual entry needed)
	$internal_key = remotewp_decode_internal_key();
	if ( REMOTEWP_IS_FULL && ! empty( $internal_key ) && 'active' !== get_option( 'remotewp_license_status' ) ) {
		$license = new RemoteWP_License();
		$license->auto_activate( $internal_key );
	}

	// Firewall configuration remains administrator-owned. RemoteWP exposes
	// request IDs and safe diagnostics, but never changes Wordfence/ModSecurity
	// rules automatically during activation.

	// Schedule daily license verification (only for Pro builds)
	if ( REMOTEWP_IS_PRO && ! wp_next_scheduled( 'remotewp_daily_license_check' ) ) {
		wp_schedule_event( time(), 'daily', 'remotewp_daily_license_check' );
	}
}
register_activation_hook( __FILE__, 'remotewp_activate' );

/**
 * Deactivation: cleanup transients.
 */
function remotewp_deactivate() {
	// Clean rate limit transients
	global $wpdb;
	$wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_remotewp_%' OR option_name LIKE '_transient_timeout_remotewp_%'"
	);

	// Remove cron
	wp_clear_scheduled_hook( 'remotewp_daily_license_check' );
}

/**
 * Daily license verification cron callback.
 */
function remotewp_cron_verify_license() {
	// Full (admin) builds carry Pro locally and are not license-checked.
	if ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL ) {
		return;
	}
	$license  = new RemoteWP_License();
	$is_valid = $license->verify();

	// Forward result to Pro loader for grace period tracking
	if ( class_exists( 'RemoteWP_Pro_Loader' ) ) {
		$loader = new RemoteWP_Pro_Loader( $license );
		$loader->handle_verification_result( $is_valid );
	}
}
add_action( 'remotewp_daily_license_check', 'remotewp_cron_verify_license' );

/**
 * 3.10.3: the daily check used to be scheduled only on plugin activation, and
 * only if Pro was already present. A site that received Pro later (site token,
 * activation after install) never verified its license again. Schedule it
 * whenever Pro is present; the first run is spread over a few hours so an
 * update does not make every site call the server at once.
 */
function remotewp_ensure_license_cron() {
	if ( ! REMOTEWP_IS_PRO || ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL ) ) {
		return;
	}
	if ( ! wp_next_scheduled( 'remotewp_daily_license_check' ) ) {
		wp_schedule_event( time() + wp_rand( 5 * MINUTE_IN_SECONDS, 6 * HOUR_IN_SECONDS ), 'daily', 'remotewp_daily_license_check' );
	}
}
add_action( 'init', 'remotewp_ensure_license_cron' );
register_deactivation_hook( __FILE__, 'remotewp_deactivate' );

/**
 * Add settings link on plugins page.
 */
function remotewp_plugin_action_links( $links ) {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		admin_url( 'admin.php?page=remotewp' ),
		__( 'Settings', 'remotewp' )
	);
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . REMOTEWP_PLUGIN_BASENAME, 'remotewp_plugin_action_links' );
