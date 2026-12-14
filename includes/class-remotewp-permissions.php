<?php
/**
 * RemoteWP Permissions
 *
 * Handles granular permission control for API operations.
 * Supports three profiles: read-only, read-write, full.
 * Also supports path restrictions to limit access to specific directories.
 *
 * @package RemoteWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_Permissions {

	const LEVEL_1_FREE     = 1;
	const LEVEL_2_APPROVAL = 2;
	const LEVEL_3_CONSENT  = 3;

	/**
	 * @var RemoteWP_License|null
	 */
	private $license;

	/**
	 * @var RemoteWP_Logger|null
	 */
	private $logger;

	/**
	 * @var RemoteWP_Auth|null
	 */
	private $auth;

	/**
	 * Constructor.
	 *
	 * @param RemoteWP_License|null $license License instance.
	 * @param RemoteWP_Logger|null  $logger  Logger instance.
	 */
	public function __construct( $license = null, $logger = null ) {
		$this->license = $license;
		$this->logger  = $logger;
	}

	/**
	 * Set auth instance reference.
	 *
	 * @param RemoteWP_Auth $auth Auth instance.
	 */
	public function set_auth( $auth ) {
		$this->auth = $auth;
	}

	/**
	 * Check if Level 3 consent is active.
	 *
	 * @return bool
	 */
	public function is_level3_enabled() {
		return (bool) get_option( 'remotewp_personal_data_consent', 0 );
	}

	/**
	 * Return Level 3 consent audit info.
	 *
	 * @return array
	 */
	public function get_level3_consent_info() {
		return array(
			'enabled'      => $this->is_level3_enabled(),
			'consented_at' => get_option( 'remotewp_personal_data_consent_at', null ),
			'user'         => get_option( 'remotewp_personal_data_consent_user', null ),
			'ip'           => get_option( 'remotewp_personal_data_consent_ip', null ),
		);
	}

	/**
	 * Set or clear Level 3 consent with audit logging.
	 *
	 * @param bool   $enabled Enable or disable consent.
	 * @param int    $user_id Current WordPress user ID.
	 * @param string $ip      Client IP address.
	 */
	public function set_level3_consent( $enabled, $user_id = 0, $ip = '' ) {
		$enabled = (bool) $enabled;
		update_option( 'remotewp_personal_data_consent', $enabled ? 1 : 0 );
		if ( $enabled ) {
			$user_info = 'Admin';
			if ( $user_id > 0 && function_exists( 'get_userdata' ) ) {
				$ud = get_userdata( $user_id );
				if ( $ud ) {
					$user_info = $ud->user_login . ' (ID ' . $ud->ID . ')';
				}
			}
			update_option( 'remotewp_personal_data_consent_at', current_time( 'mysql' ) );
			update_option( 'remotewp_personal_data_consent_user', $user_info );
			update_option( 'remotewp_personal_data_consent_ip', sanitize_text_field( $ip ) );
		}
	}

	/**
	 * Mask email address (e.g. j***@d***.ro).
	 *
	 * @param string $email Raw email.
	 * @return string
	 */
	public static function mask_email( $email ) {
		if ( ! is_string( $email ) || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return '***@***.***';
		}
		list( $user, $domain ) = explode( '@', $email, 2 );
		$masked_user = mb_substr( $user, 0, 1 ) . '***';
		$domain_parts = explode( '.', $domain );
		$tld = count( $domain_parts ) > 1 ? array_pop( $domain_parts ) : '';
		$dom_name = implode( '.', $domain_parts );
		$masked_domain = mb_substr( $dom_name, 0, 1 ) . '***' . ( $tld ? '.' . $tld : '' );
		return $masked_user . '@' . $masked_domain;
	}

	/**
	 * Mask phone number (e.g. 073***335).
	 *
	 * @param string $phone Raw phone.
	 * @return string
	 */
	public static function mask_phone( $phone ) {
		$phone = trim( (string) $phone );
		if ( strlen( $phone ) <= 4 ) {
			return '***';
		}
		return substr( $phone, 0, 3 ) . '***' . substr( $phone, -3 );
	}

	/**
	 * Mask full name (e.g. I*** P***).
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	public static function mask_name( $name ) {
		$name = trim( (string) $name );
		if ( empty( $name ) ) {
			return '***';
		}
		$parts = preg_split( '/\s+/', $name );
		$masked = array();
		foreach ( $parts as $p ) {
			$masked[] = mb_substr( $p, 0, 1 ) . '***';
		}
		return implode( ' ', $masked );
	}

	/**
	 * Mask street address (e.g. Str*** 45).
	 *
	 * @param string $address Raw address.
	 * @return string
	 */
	public static function mask_address( $address ) {
		$address = trim( (string) $address );
		if ( strlen( $address ) <= 4 ) {
			return '***';
		}
		return substr( $address, 0, 3 ) . '*** ' . substr( $address, -4 );
	}

	/**
	 * Check if approval was passed for Level 2 or Level 3 write operations.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function is_approved( WP_REST_Request $request ) {
		$approved = $request->get_param( 'dangerous_operation_approved' );
		if ( null === $approved ) {
			$approved = $request->get_param( 'approved' );
		}
		if ( null === $approved ) {
			$approved = $request->get_header( 'x_remotewp_approved' );
		}
		if ( $approved && ( '1' === $approved || 1 === $approved || true === $approved || 'true' === $approved ) ) {
			return true;
		}
		$approval_id = $request->get_param( 'approval_request_id' );
		if ( empty( $approval_id ) ) {
			$approval_id = $request->get_header( 'x_remotewp_approval_id' );
		}
		if ( ! empty( $approval_id ) && is_string( $approval_id ) ) {
			$challenge = get_transient( 'remotewp_appr_' . sanitize_key( $approval_id ) );
			if ( false !== $challenge ) {
				delete_transient( 'remotewp_appr_' . sanitize_key( $approval_id ) );
				return true;
			}
		}
		return false;
	}

	/**
	 * Create an approval challenge response (HTTP 428).
	 *
	 * @param string $action      Action name.
	 * @param string $description Description of change.
	 * @param array  $payload     Summary of operation.
	 * @param string $backup_id   Backup identifier.
	 * @return WP_REST_Response
	 */
	public function create_approval_challenge( $action, $description = '', $payload = array(), $backup_id = '' ) {
		$approval_request_id = 'appr_' . wp_generate_password( 24, false );
		$challenge_data = array(
			'approval_request_id' => $approval_request_id,
			'action'              => sanitize_text_field( $action ),
			'description'         => sanitize_text_field( $description ),
			'created_at'          => time(),
			'backup_id'           => $backup_id,
		);
		set_transient( 'remotewp_appr_' . $approval_request_id, $challenge_data, 600 ); // 10 minutes

		return new WP_REST_Response( array(
			'code'                => 'approval_required',
			'message'             => $description ? $description : __( 'This operation requires explicit administrator approval (Level 2/3).', 'remotewp' ),
			'approval_request_id' => $approval_request_id,
			'backup_id'           => $backup_id ? $backup_id : null,
			'operation'           => $action,
			'payload_summary'     => $payload,
			'required_action'     => 'Resend request with parameter dangerous_operation_approved=true or header X-RemoteWP-Approved: 1 and approval_request_id.',
		), 428 );
	}

	/**
	 * Central access and authorization check for REST API routes.
	 *
	 * Verifies:
	 * 1. Token Scope (read, content, plugins, users, files, database, full)
	 * 2. License tier (Pro required for mutations and Pro scopes)
	 * 3. Level 3 checks (consent switch ON + mandatory reason)
	 * 4. Level 2 checks (approval required, 428 challenge)
	 *
	 * @param WP_REST_Request $request           Request object.
	 * @param string          $required_scope    Required scope name.
	 * @param int             $level             Level: 1 (free), 2 (approval), 3 (consent).
	 * @param array           $operation_details Operation metadata for challenge/logging.
	 * @return true|WP_Error|WP_REST_Response
	 */
	public function check_access( WP_REST_Request $request, $required_scope, $level = self::LEVEL_1_FREE, $operation_details = array() ) {
		// 1. Check token scope
		$active_scopes = array( 'full' );
		if ( $this->auth && method_exists( $this->auth, 'get_active_scopes' ) ) {
			$active_scopes = $this->auth->get_active_scopes();
		}
		if ( ! RemoteWP_V2_Token_Store::has_scope( $active_scopes, $required_scope ) ) {
			return new WP_Error(
				'scope_denied',
				sprintf(
					__( 'The token does not possess the required scope ("%s"). Active scopes: %s', 'remotewp' ),
					$required_scope,
					implode( ', ', $active_scopes )
				),
				array( 'status' => 403 )
			);
		}

		// 2. Enforce license check for Pro operations
		if ( $level >= self::LEVEL_2_APPROVAL || in_array( $required_scope, array( 'plugins', 'files', 'database' ), true ) ) {
			$license = $this->license ? $this->license : new RemoteWP_License();
			if ( 'free' === $license->get_tier() ) {
				return new WP_Error(
					'license_required',
					__( 'A valid Pro license is required to perform this action.', 'remotewp' ),
					array( 'status' => 402 )
				);
			}
		}

		// 3. Level 3 (Personal data & irreversible)
		if ( self::LEVEL_3_CONSENT === (int) $level ) {
			if ( ! $this->is_level3_enabled() ) {
				return new WP_Error(
					'personal_data_consent_required',
					__( 'Access to personal data or Level 3 operations is disabled. The site operator must enable "Allow AI agents to access personal data" in RemoteWP Settings.', 'remotewp' ),
					array( 'status' => 403 )
				);
			}

			$reason = $request->get_param( 'reason' );
			if ( empty( $reason ) ) {
				$reason = $request->get_header( 'x_remotewp_reason' );
			}
			$reason = is_string( $reason ) ? trim( $reason ) : '';
			if ( strlen( $reason ) < 5 ) {
				return new WP_Error(
					'reason_required',
					__( 'The "reason" parameter is mandatory for Level 3 operations (minimum 5 characters).', 'remotewp' ),
					array( 'status' => 400 )
				);
			}

			if ( $this->logger ) {
				$this->logger->log( 'LEVEL3_ACCESS', $request->get_route(), 'Reason: ' . $reason );
			}

			// If this Level 3 operation is destructive/write, also check approval
			if ( ! empty( $operation_details['is_mutation'] ) ) {
				if ( ! $this->is_approved( $request ) ) {
					return $this->create_approval_challenge(
						isset( $operation_details['action'] ) ? $operation_details['action'] : 'level3_mutation',
						isset( $operation_details['description'] ) ? $operation_details['description'] : 'Level 3 personal data operation',
						isset( $operation_details['payload'] ) ? $operation_details['payload'] : array(),
						isset( $operation_details['backup_id'] ) ? $operation_details['backup_id'] : ''
					);
				}
			}

			return true;
		}

		// 4. Level 2 (Approval required)
		if ( self::LEVEL_2_APPROVAL === (int) $level ) {
			if ( ! $this->is_approved( $request ) ) {
				return $this->create_approval_challenge(
					isset( $operation_details['action'] ) ? $operation_details['action'] : 'dangerous_operation',
					isset( $operation_details['description'] ) ? $operation_details['description'] : 'This Level 2 operation requires operator approval.',
					isset( $operation_details['payload'] ) ? $operation_details['payload'] : array(),
					isset( $operation_details['backup_id'] ) ? $operation_details['backup_id'] : ''
				);
			}
		}

		return true;
	}

	/**
	 * Permission profiles and their allowed operations.
	 *
	 * @var array
	 */
	private $profiles = array(
		'read-only'  => array( 'list', 'read', 'status', 'search', 'wp_info', 'wp_plugins', 'wp_options', 'instructions', 'content_read' ),
		'read-write' => array( 'list', 'read', 'write', 'mkdir', 'status', 'search', 'wp_info', 'wp_plugins', 'wp_options', 'wp_cache_clear', 'instructions', 'content_read', 'content_write' ),
		'full'       => array( 'list', 'read', 'write', 'delete', 'rename', 'mkdir', 'restore', 'status', 'search', 'wp_info', 'wp_plugins', 'wp_plugin_toggle', 'wp_options', 'wp_cache_clear', 'instructions', 'content_read', 'content_write' ),
	);

	/**
	 * Protected files that cannot be read or modified via API.
	 *
	 * @var array
	 */
	private $protected_files = array(
		'wp-config.php',
		'wp-config-sample.php',
		'.env',
		'.env.local',
		'.env.production',
		'.env.staging',
		'.env.deploy',
		'.htaccess',
		'.htpasswd',
		'.user.ini',
		'php.ini',
		'web.config',
	);

	/**
	 * Check if a specific operation is allowed.
	 *
	 * @param string $operation The operation to check (read, write, delete, etc.).
	 * @return true|WP_Error True if allowed, WP_Error if denied.
	 */
	public function can( $operation ) {
		// Capability entitlement is resolved by the RemoteWP central server and
		// represented locally only by the presence of the validated module. A
		// WordPress option must not be able to downgrade or unlock the bridge.
		$is_pro = class_exists( 'RemoteWP_FS_API_Pro' ) || ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL );
		$level  = $is_pro ? 'full' : 'read-only';
		$level  = apply_filters( 'remotewp_permission_profile', $level );
		if ( ! isset( $this->profiles[ $level ] ) ) {
			$level = 'read-only';
		}
		$allowed = $this->profiles[ $level ];

		if ( ! in_array( $operation, $allowed, true ) ) {
			return new WP_Error(
				'permission_denied',
				sprintf(
					/* translators: 1: operation name, 2: permission level */
					__( 'Operation "%1$s" is not allowed under the "%2$s" permission profile.', 'remotewp' ),
					$operation,
					$level
				),
				array( 'status' => 403 )
			);
		}

		// Enforce license verification for Pro operations
		$pro_operations = array(
			'write',
			'delete',
			'rename',
			'mkdir',
			'restore',
			'search',
			'wp_plugins',
			'wp_plugin_toggle',
			'wp_options',
			'wp_cache_clear',
			'content_write',
		);
		if ( in_array( $operation, $pro_operations, true ) ) {
			$license = new RemoteWP_License();
			if ( 'free' === $license->get_tier() ) {
				return new WP_Error(
					'license_required',
					__( 'A valid Pro license is required to perform this action.', 'remotewp' ),
					array( 'status' => 402 )
				);
			}
		}

		return true;
	}

	/**
	 * Sanitize and validate a filesystem path.
	 *
	 * Ensures the path stays within ABSPATH and is not a protected file.
	 *
	 * @param string $path       The relative path to validate.
	 * @param bool   $must_exist Whether the path must exist.
	 * @param bool   $is_write   Whether this is a write/modify operation.
	 * @return string|WP_Error Absolute real path on success, WP_Error on failure.
	 */
	public function sanitize_path( $path, $must_exist = true, $is_write = false ) {
		return RemoteWP_Path_Policy::resolve( $path, $must_exist, $is_write );
	}

	/**
	 * Check if a file is in the protected list.
	 *
	 * @param string $path File path to check.
	 * @return bool
	 */
	public function is_protected_file( $path ) {
		return RemoteWP_Path_Policy::is_protected( $path );
	}

	/**
	 * Legacy compatibility hook. Path access is centrally managed; local
	 * editable allowlists are intentionally ignored. Built-in protected-path
	 * and WordPress safety checks remain enforced by RemoteWP_Path_Policy.
	 *
	 * @param string $real_path The absolute path to check.
	 * @param string $real_base The ABSPATH.
	 * @return true|WP_Error True if allowed, WP_Error if restricted.
	 */
	private function check_path_restrictions( $real_path, $real_base ) {
		return true;
	}

	/**
	 * Verify that write operations are restricted strictly to wp-content.
	 *
	 * @param string $real_path Absolute real path.
	 * @return true|WP_Error
	 */
	private function check_write_restrictions( $real_path ) {
		$wp_content_dir = defined( 'WP_CONTENT_DIR' ) ? realpath( WP_CONTENT_DIR ) : false;
		if ( ! $wp_content_dir ) {
			$wp_content_dir = realpath( ABSPATH . 'wp-content' );
		}

		// Exception: Allow writing llms.txt or llms-full.txt in the WordPress root directory
		$basename = strtolower( basename( $real_path ) );
		if ( in_array( $basename, array( 'llms.txt', 'llms-full.txt' ), true ) ) {
			$real_base = realpath( ABSPATH );
			if ( dirname( $real_path ) === $real_base ) {
				return true;
			}
		}

		if ( $wp_content_dir ) {
			$real_path_normalized      = str_replace( '\\', '/', $real_path );
			$wp_content_dir_normalized = str_replace( '\\', '/', $wp_content_dir );

			if ( $real_path_normalized !== $wp_content_dir_normalized && 0 !== strpos( $real_path_normalized, $wp_content_dir_normalized . '/' ) ) {
				return new WP_Error(
					'core_modification_blocked',
					__( 'Access denied. Write operations are restricted strictly to the wp-content directory to protect WordPress core files.', 'remotewp' ),
					array( 'status' => 403 )
				);
			}
		}
		return true;

	}

	/**
	 * Get available permission profiles.
	 *
	 * @return array
	 */
	public function get_profiles() {
		return array(
			'read-only'  => __( 'Read Only — List and read files, view site info', 'remotewp' ),
			'read-write' => __( 'Read & Write — All read operations plus write and create', 'remotewp' ),
			'full'       => __( 'Full Access — All operations including delete, rename, and plugin management', 'remotewp' ),
		);
	}
}
