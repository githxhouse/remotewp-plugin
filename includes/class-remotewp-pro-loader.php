<?php
/**
 * RemoteWP Pro Module Loader
 *
 * Downloads, stores, decrypts, and includes the Pro module
 * from the RemoteWP license server. The Pro code is never
 * shipped in the plugin ZIP — it is fetched at runtime
 * after license activation and cached locally (encrypted).
 *
 * Security model:
 *   - Module is encrypted with AES-256-CBC
 *   - Key is derived from license_key + domain via PBKDF2
 *   - Only matching license+domain can decrypt
 *   - Daily cron verifies license; 3 consecutive failures = module deleted
 *
 * @package RemoteWP
 * @since   3.7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_Pro_Loader {

	/**
	 * Directory where encrypted module is stored.
	 */
	const MODULE_DIR = 'remotewp-pro';

	/**
	 * Filename for the encrypted module.
	 */
	const MODULE_FILE = 'module.enc';

	/**
	 * Filename for the module hash (version tracking).
	 */
	const HASH_FILE = 'module.hash';

	/** Filename storing which server-issued material decrypts the module. */
	const KEY_MODE_OPTION = 'remotewp_pro_module_key_mode';

	/**
	 * Option key for consecutive verification failures.
	 */
	const OPT_FAIL_COUNT = 'remotewp_pro_verify_fails';

	/**
	 * Max consecutive failures before module deletion.
	 */
	const MAX_FAILURES = 3;

	/**
	 * API endpoint for fetching the Pro module.
	 */
	private $api_url = 'https://remotewp.dev/wp-json/remotewp-license/v1/pro-module';

	/** Server-authoritative delivery path for connected sites. */
	private $site_token_api_url = 'https://remotewp.dev/wp-json/remotewp-license/v1/pro-module/site-token';

	/**
	 * @var RemoteWP_License
	 */
	private $license;

	/**
	 * Prefix of the per-request decrypted file (3.10.4).
	 */
	const TMP_PREFIX = 'rwp-module-';

	/**
	 * Reason of the last failed load in this request.
	 *
	 * @var string
	 */
	private $last_error = '';

	/**
	 * Constructor.
	 *
	 * @param RemoteWP_License $license License manager instance.
	 */
	public function __construct( RemoteWP_License $license ) {
		$this->license = $license;
	}

	/**
	 * Get the full path to the module storage directory.
	 *
	 * @return string
	 */
	private function get_module_dir() {
		return WP_CONTENT_DIR . '/' . self::MODULE_DIR;
	}

	/**
	 * Get the full path to the encrypted module file.
	 *
	 * @return string
	 */
	private function get_module_path() {
		return $this->get_module_dir() . '/' . self::MODULE_FILE;
	}

	/**
	 * Get the full path to the hash file.
	 *
	 * @return string
	 */
	private function get_hash_path() {
		return $this->get_module_dir() . '/' . self::HASH_FILE;
	}

	/**
	 * Check if a Pro module is available locally.
	 *
	 * @return bool
	 */
	public function has_module() {
		return file_exists( $this->get_module_path() );
	}

	/**
	 * Derive the decryption key from license_key + domain.
	 * Must match the server-side derivation exactly.
	 *
	 * @return string|false 32-byte binary key, or false if no license.
	 */
	private function derive_key() {
		$key_mode    = (string) get_option( self::KEY_MODE_OPTION, 'license_key' );
		$license_key = 'site_token' === $key_mode ? (string) get_option( 'remotewp_api_token', '' ) : $this->license->get_license_key();
		if ( empty( $license_key ) && 'site_token' !== $key_mode ) {
			$license_key = (string) get_option( 'remotewp_api_token', '' );
		}
		$domain      = $this->get_site_domain();

		if ( empty( $license_key ) || empty( $domain ) ) {
			return false;
		}

		$material = $license_key . '::' . $domain . '::remotewp_pro_2026';
		// PBKDF2 with 100k rounds is deliberate (server-side match) but costly:
		// compute it once per request and credential.
		static $cache = array();
		$id = hash( 'sha256', $material );
		if ( ! isset( $cache[ $id ] ) ) {
			$cache[ $id ] = hash_pbkdf2( 'sha256', $material, 'remotewp_salt_v1', 100000, 32, true );
		}
		return $cache[ $id ];
	}

	/**
	 * Get the normalized site domain.
	 *
	 * @return string
	 */
	private function get_site_domain() {
		$url    = home_url();
		$parsed = wp_parse_url( $url );
		$host   = $parsed['host'] ?? $url;
		// Strip www. to match server-side normalizeDomain()
		$host = preg_replace( '/^www\./i', '', $host );
		return strtolower( $host );
	}

	/**
	 * Fetch and store the Pro module from the license server.
	 * Called after successful license activation or during admin sync.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function fetch_module() {
		$license_key = $this->license->get_license_key();
		$domain      = $this->get_site_domain();
		$site_token  = (string) get_option( 'remotewp_api_token', '' );
		$requests    = array();

		if ( ! empty( $license_key ) ) {
			$requests[] = array(
				'url'     => $this->api_url,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => array( 'license_key' => $license_key, 'domain' => $domain, 'plugin_version' => REMOTEWP_VERSION ),
				'key_mode'=> 'license_key',
			);
		}
		if ( ! empty( $site_token ) ) {
			$requests[] = array(
				'url'     => $this->site_token_api_url,
				'headers' => array( 'Content-Type' => 'application/json', 'X-RemoteWP-Token' => $site_token ),
				'body'    => array( 'domain' => $domain, 'plugin_version' => REMOTEWP_VERSION ),
				'key_mode'=> 'site_token',
			);
		}

		if ( empty( $requests ) ) {
			return new WP_Error( 'site_not_connected', __( 'No connected RemoteWP site token is available.', 'remotewp' ) );
		}

		$response = false;
		$body     = array();
		$key_mode = 'license_key';
		foreach ( $requests as $request ) {
			$response = wp_remote_post( $request['url'], array(
				'timeout' => 8,
				'body'    => wp_json_encode( $request['body'] ),
				'headers' => $request['headers'],
			) );
			if ( is_wp_error( $response ) ) {
				continue;
			}
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === wp_remote_retrieve_response_code( $response ) && ! empty( $body['success'] ) && ! empty( $body['module'] ) ) {
				$key_mode = $request['key_mode'];
				break;
			}
		}

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'connection_failed', __( 'Could not connect to the RemoteWP server.', 'remotewp' ) );
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code || empty( $body['success'] ) || empty( $body['module'] ) ) {
			$message = $body['message'] ?? __( 'Failed to fetch Pro module.', 'remotewp' );
			return new WP_Error( 'fetch_failed', $message );
		}

		// Ensure directory exists with restricted permissions
		$dir = $this->get_module_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		// Write .htaccess to prevent direct access
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Order Deny,Allow\nDeny from all\n" );
		}

		// Write index.php to prevent directory listing
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		// Store encrypted module
		file_put_contents( $this->get_module_path(), $body['module'] );

		// Store hash for version tracking
		if ( ! empty( $body['hash'] ) ) {
			file_put_contents( $this->get_hash_path(), $body['hash'] );
		}
		update_option( self::KEY_MODE_OPTION, sanitize_key( $body['key_mode'] ?? $key_mode ) );
		if ( ! empty( $body['tier'] ) ) {
			update_option( 'remotewp_license_status', 'active' );
			update_option( 'remotewp_license_tier', sanitize_key( $body['tier'] ) );
		}
		if ( isset( $body['trial_expires'] ) ) {
			update_option( 'remotewp_license_trial_expires', sanitize_text_field( $body['trial_expires'] ) );
		}
		// 3.10.3: the site-token response carries the license expiry, so a
		// yearly license stops locally when it ends (get_tier() checks it).
		if ( array_key_exists( 'expires', (array) $body ) ) {
			if ( ! empty( $body['expires'] ) ) {
				update_option( 'remotewp_license_expires', sanitize_text_field( $body['expires'] ) );
			} else {
				delete_option( 'remotewp_license_expires' );
			}
		}

		// Reset failure counter and cooldown
		update_option( self::OPT_FAIL_COUNT, 0 );
		delete_transient( 'remotewp_pro_fetch_cooldown' );

		return true;
	}

	/**
	 * Load and execute the Pro module.
	 * Decrypts the stored module and includes it.
	 *
	 * @return bool True if module loaded successfully, false otherwise.
	 */
	public function load_module() {
		// 3.10.4: decrypt and include at most once per request. A second include
		// would redeclare the Pro classes; a second decryption is wasted work.
		if ( class_exists( 'RemoteWP_FS_API_Pro', false ) ) {
			return true;
		}

		if ( ! $this->has_module() ) {
			return false;
		}

		// Guard: If license is free and trial is expired, purge module and refuse to load
		$trial_expires = get_option( 'remotewp_license_trial_expires', '' );
		if ( ! empty( $trial_expires ) && strtotime( $trial_expires ) <= time() ) {
			$this->delete_module();
			update_option( 'remotewp_license_tier', 'free' );
			delete_option( 'remotewp_license_trial_expires' );
			return false;
		}

		$tier = get_option( 'remotewp_license_tier', 'free' );
		$is_trial = ! empty( $trial_expires ) && strtotime( $trial_expires ) > time();
		if ( 'free' === $tier && ! $is_trial && ! ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL ) ) {
			$this->delete_module();
			return false;
		}

		$key = $this->derive_key();
		if ( false === $key ) {
			return false;
		}

		$encrypted_b64 = file_get_contents( $this->get_module_path() );
		if ( empty( $encrypted_b64 ) ) {
			return false;
		}

		$payload = base64_decode( $encrypted_b64 );
		if ( false === $payload || strlen( $payload ) < 17 ) {
			return false;
		}

		// Extract IV (first 16 bytes) and ciphertext
		$iv         = substr( $payload, 0, 16 );
		$ciphertext = substr( $payload, 16 );

		$php_code = openssl_decrypt( $ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $php_code ) {
			// Key mismatch: the module was encrypted with another credential
			// (license key vs. site token) or the stored license key is unreadable.
			// load_or_refresh_module() fetches a module for the current credential.
			$this->last_error = 'decrypt_failed';
			return false;
		}

		return $this->include_decrypted( $php_code ) && class_exists( 'RemoteWP_FS_API_Pro', false );
	}

	/**
	 * Include decrypted Pro code without sharing a file between requests.
	 *
	 * Until 3.10.3 every request wrote the same `module.tmp.php`, included it and
	 * deleted it. Parallel requests (REST, admin-ajax, cron) deleted or truncated
	 * each other's file: "include(module.tmp.php): Failed to open stream" and,
	 * in the worst case, a half-written file. Such a request ran without the Pro
	 * classes, so Pro routes such as remotewp/v2/fs/search answered rest_no_route.
	 *
	 * Now: one unique file per request, written with LOCK_EX, size verified,
	 * included only if complete, removed from disk and OPcache right after.
	 * Nothing decrypted stays on disk; if no location is writable, Pro is skipped
	 * for this request and the reason is kept for the admin screen.
	 *
	 * @param string $php_code Decrypted module source.
	 * @return bool True if the code was included.
	 */
	private function include_decrypted( $php_code ) {
		$dirs = array( $this->get_module_dir() );
		if ( function_exists( 'get_temp_dir' ) ) {
			$dirs[] = untrailingslashit( get_temp_dir() );
		}

		foreach ( array_unique( $dirs ) as $dir ) {
			if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) {
				continue;
			}
			try {
				$suffix = bin2hex( random_bytes( 8 ) );
			} catch ( \Exception $e ) {
				$suffix = md5( uniqid( '', true ) . mt_rand() );
			}
			$file    = $dir . '/' . self::TMP_PREFIX . $suffix . '.php';
			$written = @file_put_contents( $file, $php_code, LOCK_EX );
			if ( strlen( $php_code ) !== $written ) {
				// Disk full, quota, permissions: never include a partial file.
				@unlink( $file );
				$this->last_error = 'write_failed';
				continue;
			}
			if ( ! is_file( $file ) ) {
				// Removed between write and include (e.g. a malware scanner).
				$this->last_error = 'removed_after_write';
				$this->remember_load_error();
				return false;
			}

			$included = false;
			try {
				$included = ( false !== ( include $file ) );
			} catch ( \Throwable $e ) {
				$this->last_error = 'include_failed';
				error_log( '[RemoteWP] Pro module include failed: ' . get_class( $e ) );
			} finally {
				if ( function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $file, true );
				}
				@unlink( $file );
			}
			if ( ! $included ) {
				$this->remember_load_error();
			}
			// Never retry in another location: classes may already be declared.
			return $included;
		}

		$this->remember_load_error();
		return false;
	}

	/**
	 * Keep the last load failure for the admin screen, without flooding error_log.
	 */
	private function remember_load_error() {
		if ( function_exists( 'get_transient' ) && ! get_transient( 'remotewp_pro_load_error' ) ) {
			set_transient( 'remotewp_pro_load_error', (string) $this->last_error, DAY_IN_SECONDS );
			error_log( '[RemoteWP] Pro module could not be loaded: ' . $this->last_error );
		}
	}

	/**
	 * Remove decrypted leftovers older than 10 minutes (a request killed between
	 * write and unlink) and the fixed-name file used up to 3.10.3.
	 */
	public function cleanup_stale_temp_files() {
		$patterns = array( $this->get_module_dir() . '/' . self::TMP_PREFIX . '*.php', $this->get_module_dir() . '/module.tmp.php' );
		if ( function_exists( 'get_temp_dir' ) ) {
			$patterns[] = untrailingslashit( get_temp_dir() ) . '/' . self::TMP_PREFIX . '*.php';
		}
		foreach ( $patterns as $pattern ) {
			foreach ( (array) glob( $pattern ) as $file ) {
				if ( $file && is_file( $file ) && ( time() - (int) @filemtime( $file ) ) > 10 * MINUTE_IN_SECONDS ) {
					@unlink( $file );
				}
			}
		}
	}

	/**
	 * Whether the current request can use Pro classes at all.
	 *
	 * Pro adds REST routes (helper/v1, remotewp/v2) and admin screens. Until
	 * 3.10.3 it was decrypted (PBKDF2, 100k rounds) and included on every PHP
	 * request: page views, admin-ajax heartbeat, cron. REST_REQUEST is not yet
	 * defined on plugins_loaded, so the REST route is read from the request.
	 *
	 * @return bool
	 */
	public static function is_needed_for_request() {
		$needed = false;
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$needed = true;
		} elseif ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			$needed = false;
		} elseif ( is_admin() ) {
			if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
				$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
				$needed = ( 0 === strpos( $action, 'remotewp' ) );
			} else {
				$needed = true;
			}
		} else {
			$namespaces = array( trim( REMOTEWP_API_NAMESPACE, '/' ), trim( REMOTEWP_API_V2_NAMESPACE, '/' ) );
			$route      = '';
			if ( isset( $_GET['rest_route'] ) ) {
				$route = ltrim( (string) wp_unslash( $_GET['rest_route'] ), '/' );
			} else {
				$prefix = trim( function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json', '/' );
				$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
				$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
				$pos    = stripos( $path, '/' . $prefix . '/' );
				if ( false !== $pos ) {
					$route = substr( $path, $pos + strlen( $prefix ) + 2 );
				}
			}
			foreach ( $namespaces as $ns ) {
				if ( '' !== $route && ( 0 === stripos( $route, $ns . '/' ) || 0 === strcasecmp( rtrim( $route, '/' ), $ns ) ) ) {
					$needed = true;
					break;
				}
			}
		}
		return (bool) apply_filters( 'remotewp_load_pro_module', $needed );
	}

	/**
	 * Load the cached module, or safely refresh it without blocking frontend traffic.
	 * Protected by a transient cooldown and restricted to administrative/REST contexts.
	 *
	 * @return bool True when the Pro module and its filesystem class are loaded.
	 */
	public function load_or_refresh_module() {
		// 1. Decrypt cached module if present locally
		if ( $this->has_module() ) {
			$loaded = $this->load_module();
			if ( $loaded && class_exists( 'RemoteWP_FS_API_Pro' ) ) {
				return true;
			}
		}

		// Do not fetch Pro module if site is on free tier with no active trial
		$tier = get_option( 'remotewp_license_tier', 'free' );
		$trial_expires = get_option( 'remotewp_license_trial_expires', '' );
		$is_trial = ! empty( $trial_expires ) && strtotime( $trial_expires ) > time();
		if ( 'free' === $tier && ! $is_trial && ! ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL ) ) {
			return false;
		}

		// 2. Guard against hammering: check transient cooldown
		if ( get_transient( 'remotewp_pro_fetch_cooldown' ) ) {
			return false;
		}

		// 3. Do not block public frontend page views with synchronous network fetches
		if ( ! is_admin() && ! defined( 'REST_REQUEST' ) && ! ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			return false;
		}

		// Set cooldown immediately to avoid concurrent worker stamps
		set_transient( 'remotewp_pro_fetch_cooldown', 1, 12 * HOUR_IN_SECONDS );

		$fetch = $this->fetch_module();
		if ( is_wp_error( $fetch ) ) {
			return false;
		}

		$loaded = $this->load_module();
		return $loaded && class_exists( 'RemoteWP_FS_API_Pro' );
	}

	/**
	 * Delete the stored Pro module.
	 * Called on license deactivation or after too many verification failures.
	 */
	public function delete_module() {
		$dir = $this->get_module_dir();

		$files = array(
			$this->get_module_path(),
			$this->get_hash_path(),
			$dir . '/module.tmp.php',
		);

		foreach ( $files as $file ) {
			if ( file_exists( $file ) ) {
				@unlink( $file );
			}
		}
		foreach ( (array) glob( $dir . '/' . self::TMP_PREFIX . '*.php' ) as $file ) {
			if ( $file && is_file( $file ) ) {
				@unlink( $file );
			}
		}

		delete_option( self::OPT_FAIL_COUNT );
		delete_option( self::KEY_MODE_OPTION );
	}

	/**
	 * Handle daily verification result.
	 * If verification fails for MAX_FAILURES consecutive days, delete the module.
	 *
	 * @param bool $is_valid Whether the license verification succeeded.
	 */
	public function handle_verification_result( $is_valid ) {
		$this->cleanup_stale_temp_files();
		if ( $is_valid ) {
			update_option( self::OPT_FAIL_COUNT, 0 );

			// Check for module updates
			$this->check_for_updates();
			return;
		}

		// Lifetime licenses keep an infinite grace period for failures that
		// are not an explicit server denial. Since 3.10.3 a denial (domain no
		// longer activated, license inactive/expired) is not covered: the
		// locally cached tier is not proof of a lifetime license.
		$denied = method_exists( $this->license, 'was_denied' ) && $this->license->was_denied();
		$tier   = get_option( 'remotewp_license_tier', 'free' );
		if ( 'lifetime' === $tier && ! $denied ) {
			return;
		}

		$fails = (int) get_option( self::OPT_FAIL_COUNT, 0 );
		$fails++;
		update_option( self::OPT_FAIL_COUNT, $fails );

		if ( $fails >= self::MAX_FAILURES ) {
			$this->delete_module();
			if ( $denied && method_exists( $this->license, 'revoke_local_entitlement' ) ) {
				$this->license->revoke_local_entitlement();
			}
		}
	}

	/**
	 * Check if a newer version of the Pro module is available.
	 * Downloads it if the hash differs.
	 */
	private function check_for_updates() {
		$local_hash = '';
		$hash_path  = $this->get_hash_path();

		if ( file_exists( $hash_path ) ) {
			$local_hash = trim( file_get_contents( $hash_path ) );
		}

		// Fetch fresh module (will have new hash if updated)
		$result = $this->fetch_module();

		if ( is_wp_error( $result ) ) {
			// Silently fail — module stays at current version
			return;
		}
	}
}
