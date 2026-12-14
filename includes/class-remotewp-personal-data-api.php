<?php
/**
 * RemoteWP Personal Data REST API (3.10.0) — Level 3
 *
 * Full management of WordPress personal data for AI agents:
 * - Users: list, get, create, update, delete (with reassign), reset password link, roles
 * - Comments: list, get, create, moderate (status update), trash/delete
 * - WooCommerce Orders (HPOS & Classic): list, get, update status, add notes
 *
 * Enforces:
 * - Central check_access() with scope 'users' (or 'full')
 * - Level 3 consent switch in Settings (remotewp_personal_data_consent == 1)
 * - Mandatory 'reason' parameter (min 5 chars) on all Level 3 requests
 * - Default data masking (email j***@d***.ro, phone 073***335, name I*** P***, address)
 * - Raw unmasking only when unmask=1 AND Level 3 authorized
 * - Level 3 mutation approval flow (HTTP 428) for writes, status changes, and deletions
 * - Absolute prohibition of user_pass exposure or direct password setting
 * - Normalized meta key blacklist filtering
 *
 * @package RemoteWP
 * @since   3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_Personal_Data_API {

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
	 * Blacklisted meta key substrings (normalized check).
	 *
	 * @var array
	 */
	private $blacklisted_meta_fragments = array(
		'secret',
		'token',
		'password',
		'passwd',
		'api_key',
		'auth',
		'private_key',
		'session',
		'credit_card',
		'card_number',
		'cvv',
		'cvc',
		'stripe_source',
		'stripe_customer',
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
	 * Register REST API routes for Level 3 Personal Data.
	 */
	public function register_routes() {
		// --- USERS ---
		register_rest_route( $this->namespace, '/wp/users', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_users' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_user' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/users/(?P<id>\d+)', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_user' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => array( 'PATCH', 'POST' ),
				'callback'            => array( $this, 'update_user' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_user' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/users/(?P<id>\d+)/reset-password', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reset_password_link' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/roles', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_roles' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- COMMENTS ---
		register_rest_route( $this->namespace, '/wp/comments', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_comments' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_comment' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/comments/(?P<id>\d+)', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_comment' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => array( 'PATCH', 'POST' ),
				'callback'            => array( $this, 'update_comment' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_comment' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		// --- WOOCOMMERCE ORDERS (HPOS & Classic) ---
		register_rest_route( $this->namespace, '/wp/orders', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_orders' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/orders/(?P<id>\d+)', array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_order' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
			array(
				'methods'             => array( 'PATCH', 'POST' ),
				'callback'            => array( $this, 'update_order' ),
				'permission_callback' => array( $this, 'check_auth' ),
			),
		) );

		register_rest_route( $this->namespace, '/wp/orders/(?P<id>\d+)/notes', array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_order_note' ),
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
	 * Check whether unmasking of personal data is requested.
	 *
	 * @param WP_REST_Request $request
	 * @return bool
	 */
	private function is_unmasked( $request ) {
		$unmask = $request->get_param( 'unmask' );
		return ( '1' === (string) $unmask || 'true' === strtolower( (string) $unmask ) );
	}

	/**
	 * Check if a meta key is blacklisted.
	 *
	 * @param string $key
	 * @return bool
	 */
	private function is_meta_key_blacklisted( $key ) {
		$normalized = strtolower( trim( $key ) );
		foreach ( $this->blacklisted_meta_fragments as $fragment ) {
			if ( false !== strpos( $normalized, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	// =========================================================================
	// USERS API
	// =========================================================================

	/**
	 * GET /wp/users — List WordPress users.
	 */
	public function list_users( $request ) {
		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$unmask = $this->is_unmasked( $request );
		$page   = max( 1, (int) $request->get_param( 'page' ) );
		$number = min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$offset = ( $page - 1 ) * $number;
		$search = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$role   = sanitize_text_field( (string) $request->get_param( 'role' ) );

		$args = array(
			'number' => $number,
			'offset' => $offset,
		);

		if ( ! empty( $search ) ) {
			$args['search'] = '*' . $search . '*';
		}
		if ( ! empty( $role ) ) {
			$args['role'] = $role;
		}

		$user_query = new WP_User_Query( $args );
		$users      = $user_query->get_results();
		$total      = $user_query->get_total_users();

		$data = array();
		foreach ( $users as $u ) {
			$data[] = $this->prepare_user_response( $u, $unmask );
		}

		return rest_ensure_response( array(
			'total'        => $total,
			'page'         => $page,
			'per_page'     => $number,
			'total_pages'  => ceil( $total / $number ),
			'unmasked'     => $unmask,
			'users'        => $data,
		) );
	}

	/**
	 * GET /wp/users/{id} — Get single user details.
	 */
	public function get_user( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$user = get_userdata( $id );
		if ( ! $user ) {
			return new WP_Error( 'user_not_found', __( 'User not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$unmask   = $this->is_unmasked( $request );
		$response = $this->prepare_user_response( $user, $unmask );

		// Load user meta filtered by blacklist
		$raw_meta  = get_user_meta( $id );
		$safe_meta = array();
		if ( is_array( $raw_meta ) ) {
			foreach ( $raw_meta as $key => $values ) {
				if ( $this->is_meta_key_blacklisted( $key ) ) {
					continue;
				}
				$val = count( $values ) === 1 ? maybe_unserialize( $values[0] ) : array_map( 'maybe_unserialize', $values );
				$safe_meta[ $key ] = $val;
			}
		}
		$response['meta'] = $safe_meta;

		return rest_ensure_response( $response );
	}

	/**
	 * POST /wp/users — Create a new WordPress user.
	 */
	public function create_user( $request ) {
		$username = sanitize_user( (string) $request->get_param( 'username' ) );
		$email    = sanitize_email( (string) $request->get_param( 'email' ) );
		$role     = sanitize_text_field( (string) ( $request->get_param( 'role' ) ?: 'subscriber' ) );

		if ( empty( $username ) || empty( $email ) ) {
			return new WP_Error( 'missing_fields', __( 'Username and email are required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( username_exists( $username ) ) {
			return new WP_Error( 'username_exists', __( 'Username already exists.', 'remotewp' ), array( 'status' => 400 ) );
		}

		if ( email_exists( $email ) ) {
			return new WP_Error( 'email_exists', __( 'Email already registered.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$desc = sprintf( 'Create user "%s" with role "%s"', $username, $role );
		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'user_create',
			'description' => $desc,
			'payload'     => array( 'username' => $username, 'role' => $role ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		// Security rule: Never set password directly via API. Generate strong random password.
		$random_pass = wp_generate_password( 24, true, true );
		$user_id     = wp_insert_user( array(
			'user_login'   => $username,
			'user_email'   => $email,
			'user_pass'    => $random_pass,
			'role'         => $role,
			'first_name'   => sanitize_text_field( (string) $request->get_param( 'first_name' ) ),
			'last_name'    => sanitize_text_field( (string) $request->get_param( 'last_name' ) ),
			'display_name' => sanitize_text_field( (string) $request->get_param( 'display_name' ) ),
		) );

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		if ( (bool) $request->get_param( 'send_notification' ) ) {
			wp_new_user_notification( $user_id, null, 'both' );
		}

		$this->logger->log( 'USER_CREATED', (string) $user_id, 'User created: ' . $username );

		$new_user = get_userdata( $user_id );
		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'User created successfully.', 'remotewp' ),
			'user'    => $this->prepare_user_response( $new_user, true ),
		) );
	}

	/**
	 * PATCH /wp/users/{id} — Update an existing user.
	 */
	public function update_user( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$user = get_userdata( $id );
		if ( ! $user ) {
			return new WP_Error( 'user_not_found', __( 'User not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		// Security rule: Reject password setting directly
		if ( $request->get_param( 'user_pass' ) || $request->get_param( 'password' ) ) {
			return new WP_Error(
				'password_update_forbidden',
				__( 'Passwords cannot be modified directly via API. Use POST /wp/users/{id}/reset-password to generate a password reset link.', 'remotewp' ),
				array( 'status' => 400 )
			);
		}

		$target_role = $request->get_param( 'role' );
		$desc        = sprintf( 'Update user profile #%d (%s)', $id, $user->user_login );
		if ( 'administrator' === $target_role && ! in_array( 'administrator', (array) $user->roles, true ) ) {
			$desc .= ' [WARNING: Privilege escalation to Administrator]';
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'user_update',
			'description' => $desc,
			'payload'     => array( 'id' => $id, 'login' => $user->user_login ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$userdata = array( 'ID' => $id );
		if ( $request->get_param( 'first_name' ) !== null ) {
			$userdata['first_name'] = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		}
		if ( $request->get_param( 'last_name' ) !== null ) {
			$userdata['last_name'] = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		}
		if ( $request->get_param( 'display_name' ) !== null ) {
			$userdata['display_name'] = sanitize_text_field( (string) $request->get_param( 'display_name' ) );
		}
		if ( $request->get_param( 'email' ) !== null ) {
			$new_email = sanitize_email( (string) $request->get_param( 'email' ) );
			if ( $new_email !== $user->user_email && email_exists( $new_email ) ) {
				return new WP_Error( 'email_exists', __( 'Email already in use.', 'remotewp' ), array( 'status' => 400 ) );
			}
			$userdata['user_email'] = $new_email;
		}
		if ( ! empty( $target_role ) ) {
			$userdata['role'] = sanitize_text_field( $target_role );
		}

		$updated_id = wp_update_user( $userdata );
		if ( is_wp_error( $updated_id ) ) {
			return $updated_id;
		}

		// Update user meta if provided
		$meta_input = $request->get_param( 'meta' );
		if ( is_array( $meta_input ) ) {
			foreach ( $meta_input as $m_key => $m_val ) {
				if ( ! $this->is_meta_key_blacklisted( $m_key ) ) {
					update_user_meta( $id, sanitize_key( $m_key ), $m_val );
				}
			}
		}

		$this->logger->log( 'USER_UPDATED', (string) $id, 'User updated: ' . $user->user_login );

		$updated_user = get_userdata( $id );
		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'User updated successfully.', 'remotewp' ),
			'user'    => $this->prepare_user_response( $updated_user, true ),
		) );
	}

	/**
	 * DELETE /wp/users/{id} — Delete user with optional content reassignment.
	 */
	public function delete_user( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$user = get_userdata( $id );
		if ( ! $user ) {
			return new WP_Error( 'user_not_found', __( 'User not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$reassign_param = $request->get_param( 'reassign' );
		$reassign_id    = null;
		if ( null !== $reassign_param && is_numeric( $reassign_param ) ) {
			$reassign_id = (int) $reassign_param;
			if ( $reassign_id === $id || ! get_userdata( $reassign_id ) ) {
				return new WP_Error( 'invalid_reassign', __( 'Invalid reassign user ID.', 'remotewp' ), array( 'status' => 400 ) );
			}
		}

		$desc = sprintf( 'Delete user #%d (%s)', $id, $user->user_login );
		if ( $reassign_id ) {
			$desc .= sprintf( ' with content reassigned to user #%d', $reassign_id );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'user_delete',
			'description' => $desc,
			'payload'     => array( 'id' => $id, 'reassign' => $reassign_id ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$deleted = wp_delete_user( $id, $reassign_id );
		if ( ! $deleted ) {
			return new WP_Error( 'user_delete_failed', __( 'Could not delete user.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->logger->log( 'USER_DELETED', (string) $id, 'User deleted: ' . $user->user_login );

		return rest_ensure_response( array(
			'success'  => true,
			'message'  => __( 'User deleted successfully.', 'remotewp' ),
			'id'       => $id,
			'reassign' => $reassign_id,
		) );
	}

	/**
	 * POST /wp/users/{id}/reset-password — Send password reset link to user email.
	 */
	public function reset_password_link( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$user = get_userdata( $id );
		if ( ! $user ) {
			return new WP_Error( 'user_not_found', __( 'User not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'user_reset_password',
			'description' => sprintf( 'Send password reset link for user #%d (%s)', $id, $user->user_login ),
			'payload'     => array( 'id' => $id ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$result = retrieve_password( $user->user_login );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->logger->log( 'PASSWORD_RESET_SENT', (string) $id, 'Password reset link sent to: ' . $user->user_login );

		return rest_ensure_response( array(
			'success' => true,
			'message' => __( 'Password reset link sent successfully to user email.', 'remotewp' ),
			'id'      => $id,
		) );
	}

	/**
	 * GET /wp/roles — List WordPress roles.
	 */
	public function list_roles( $request ) {
		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$wp_roles = wp_roles();
		$roles    = array();
		if ( $wp_roles && ! empty( $wp_roles->roles ) ) {
			foreach ( $wp_roles->roles as $slug => $data ) {
				$roles[ $slug ] = array(
					'name'         => $data['name'],
					'capabilities' => array_keys( array_filter( $data['capabilities'] ) ),
				);
			}
		}

		return rest_ensure_response( array(
			'roles' => $roles,
		) );
	}

	/**
	 * Format user response with optional data masking.
	 */
	private function prepare_user_response( $user, $unmask = false ) {
		$email = $user->user_email;
		$name  = $user->display_name;

		if ( ! $unmask ) {
			$email = RemoteWP_Permissions::mask_email( $email );
			$name  = RemoteWP_Permissions::mask_name( $name );
		}

		return array(
			'id'              => (int) $user->ID,
			'username'        => $user->user_login,
			'name'            => $name,
			'email'           => $email,
			'roles'           => (array) $user->roles,
			'registered_gmt'  => get_gmt_from_date( $user->user_registered ),
			'posts_count'     => (int) count_user_posts( $user->ID ),
		);
	}

	// =========================================================================
	// COMMENTS API
	// =========================================================================

	/**
	 * GET /wp/comments — List comments.
	 */
	public function list_comments( $request ) {
		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$unmask  = $this->is_unmasked( $request );
		$post_id = (int) $request->get_param( 'post_id' );
		$status  = sanitize_text_field( (string) $request->get_param( 'status' ) );
		$page    = max( 1, (int) $request->get_param( 'page' ) );
		$number  = min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$offset  = ( $page - 1 ) * $number;

		$args = array(
			'number' => $number,
			'offset' => $offset,
		);
		if ( $post_id > 0 ) {
			$args['post_id'] = $post_id;
		}
		if ( ! empty( $status ) ) {
			$args['status'] = $status;
		}

		$comments = get_comments( $args );
		$total    = get_comments( array_merge( $args, array( 'count' => true, 'number' => 0, 'offset' => 0 ) ) );

		$data = array();
		foreach ( $comments as $c ) {
			$data[] = $this->prepare_comment_response( $c, $unmask );
		}

		return rest_ensure_response( array(
			'total'       => (int) $total,
			'page'        => $page,
			'per_page'    => $number,
			'total_pages' => ceil( (int) $total / $number ),
			'unmasked'    => $unmask,
			'comments'    => $data,
		) );
	}

	/**
	 * GET /wp/comments/{id} — Get single comment.
	 */
	public function get_comment( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$comment = get_comment( $id );
		if ( ! $comment ) {
			return new WP_Error( 'comment_not_found', __( 'Comment not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$unmask = $this->is_unmasked( $request );
		return rest_ensure_response( $this->prepare_comment_response( $comment, $unmask ) );
	}

	/**
	 * POST /wp/comments — Create a comment.
	 */
	public function create_comment( $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$content = (string) $request->get_param( 'content' );
		if ( $post_id <= 0 || empty( $content ) ) {
			return new WP_Error( 'missing_fields', __( 'post_id and content are required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'comment_create',
			'description' => sprintf( 'Add comment to post #%d', $post_id ),
			'payload'     => array( 'post_id' => $post_id ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_content'      => wp_kses_post( $content ),
			'comment_author'       => sanitize_text_field( (string) ( $request->get_param( 'author' ) ?: 'Admin' ) ),
			'comment_author_email' => sanitize_email( (string) ( $request->get_param( 'email' ) ?: get_option( 'admin_email' ) ) ),
			'comment_approved'     => $request->get_param( 'status' ) === 'approve' ? 1 : 0,
		);

		$comment_id = wp_insert_comment( $comment_data );
		if ( ! $comment_id ) {
			return new WP_Error( 'comment_failed', __( 'Could not insert comment.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->logger->log( 'COMMENT_CREATED', (string) $comment_id, 'Comment created on post: ' . $post_id );

		$new_c = get_comment( $comment_id );
		return rest_ensure_response( array(
			'success' => true,
			'comment' => $this->prepare_comment_response( $new_c, true ),
		) );
	}

	/**
	 * PATCH /wp/comments/{id} — Moderate or update a comment.
	 */
	public function update_comment( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$comment = get_comment( $id );
		if ( ! $comment ) {
			return new WP_Error( 'comment_not_found', __( 'Comment not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$status = sanitize_text_field( (string) $request->get_param( 'status' ) );
		$desc   = sprintf( 'Update comment #%d', $id );
		if ( ! empty( $status ) ) {
			$desc .= sprintf( ' (change status to: %s)', $status );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'comment_update',
			'description' => $desc,
			'payload'     => array( 'id' => $id, 'status' => $status ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		if ( ! empty( $status ) ) {
			// Status can be: 'approve' (or '1'), 'hold' (or '0'), 'spam', 'trash'
			wp_set_comment_status( $id, $status );
		}

		$content = $request->get_param( 'content' );
		if ( null !== $content ) {
			wp_update_comment( array(
				'comment_ID'      => $id,
				'comment_content' => wp_kses_post( (string) $content ),
			) );
		}

		$this->logger->log( 'COMMENT_UPDATED', (string) $id, 'Comment updated: status ' . $status );

		$updated_c = get_comment( $id );
		return rest_ensure_response( array(
			'success' => true,
			'comment' => $this->prepare_comment_response( $updated_c, true ),
		) );
	}

	/**
	 * DELETE /wp/comments/{id} — Delete or trash a comment.
	 */
	public function delete_comment( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$comment = get_comment( $id );
		if ( ! $comment ) {
			return new WP_Error( 'comment_not_found', __( 'Comment not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$force = (bool) $request->get_param( 'force' );
		$desc  = $force ? sprintf( 'Permanently delete comment #%d', $id ) : sprintf( 'Move comment #%d to trash', $id );

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'comment_delete',
			'description' => $desc,
			'payload'     => array( 'id' => $id, 'force' => $force ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		if ( $force ) {
			$res = wp_delete_comment( $id, true );
		} else {
			$res = wp_trash_comment( $id );
		}

		if ( ! $res ) {
			return new WP_Error( 'delete_failed', __( 'Could not delete comment.', 'remotewp' ), array( 'status' => 500 ) );
		}

		$this->logger->log( 'COMMENT_DELETED', (string) $id, 'Comment deleted (force: ' . ( $force ? 'yes' : 'no' ) . ')' );

		return rest_ensure_response( array(
			'success' => true,
			'id'      => $id,
			'force'   => $force,
		) );
	}

	/**
	 * Prepare comment response with masking.
	 */
	private function prepare_comment_response( $c, $unmask = false ) {
		$author = $c->comment_author;
		$email  = $c->comment_author_email;
		$ip     = $c->comment_author_IP;

		if ( ! $unmask ) {
			$author = RemoteWP_Permissions::mask_name( $author );
			$email  = RemoteWP_Permissions::mask_email( $email );
			$ip     = RemoteWP_Permissions::mask_address( $ip );
		}

		return array(
			'id'             => (int) $c->comment_ID,
			'post_id'        => (int) $c->comment_post_ID,
			'author'         => $author,
			'email'          => $email,
			'ip'             => $ip,
			'content'        => $c->comment_content,
			'status'         => wp_get_comment_status( $c ),
			'date_gmt'       => get_gmt_from_date( $c->comment_date ),
		);
	}

	// =========================================================================
	// WOOCOMMERCE ORDERS API (HPOS & Classic)
	// =========================================================================

	/**
	 * Check if WooCommerce is installed and active.
	 */
	private function is_woocommerce_active() {
		return class_exists( 'WooCommerce' ) || function_exists( 'wc_get_order' );
	}

	/**
	 * GET /wp/orders — List WooCommerce orders.
	 */
	public function list_orders( $request ) {
		if ( ! $this->is_woocommerce_active() ) {
			return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce is not installed or active on this site.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$unmask   = $this->is_unmasked( $request );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$limit    = min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$status   = sanitize_text_field( (string) $request->get_param( 'status' ) );
		$customer = (int) $request->get_param( 'customer_id' );

		$query_args = array(
			'limit'    => $limit,
			'page'     => $page,
			'paginate' => true,
		);
		if ( ! empty( $status ) ) {
			$query_args['status'] = $status;
		}
		if ( $customer > 0 ) {
			$query_args['customer_id'] = $customer;
		}

		$results = wc_get_orders( $query_args );
		$orders  = is_object( $results ) && isset( $results->orders ) ? $results->orders : (array) $results;
		$total   = is_object( $results ) && isset( $results->total ) ? $results->total : count( $orders );

		$data = array();
		foreach ( $orders as $order ) {
			$data[] = $this->prepare_order_summary( $order, $unmask );
		}

		return rest_ensure_response( array(
			'total'       => (int) $total,
			'page'        => $page,
			'per_page'    => $limit,
			'total_pages' => ceil( (int) $total / $limit ),
			'unmasked'    => $unmask,
			'orders'      => $data,
		) );
	}

	/**
	 * GET /wp/orders/{id} — Detailed order view.
	 */
	public function get_order( $request ) {
		if ( ! $this->is_woocommerce_active() ) {
			return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce is not installed or active on this site.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$id    = (int) $request->get_param( 'id' );
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return new WP_Error( 'order_not_found', __( 'Order not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => false,
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$unmask = $this->is_unmasked( $request );
		return rest_ensure_response( $this->prepare_order_detail( $order, $unmask ) );
	}

	/**
	 * PATCH /wp/orders/{id} — Update order status.
	 */
	public function update_order( $request ) {
		if ( ! $this->is_woocommerce_active() ) {
			return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce is not installed or active on this site.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$id    = (int) $request->get_param( 'id' );
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return new WP_Error( 'order_not_found', __( 'Order not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$new_status = sanitize_text_field( (string) $request->get_param( 'status' ) );
		$note       = sanitize_text_field( (string) $request->get_param( 'note' ) );

		if ( empty( $new_status ) ) {
			return new WP_Error( 'missing_status', __( 'Status parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$desc   = sprintf( 'Update order status #%d from "%s" to "%s"', $id, $order->get_status(), $new_status );
		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'order_update_status',
			'description' => $desc,
			'payload'     => array( 'order_id' => $id, 'new_status' => $new_status ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$order->update_status( $new_status, $note ? $note : __( 'Status updated via RemoteWP AI Agent.', 'remotewp' ) );
		$order->save();

		$this->logger->log( 'ORDER_STATUS_UPDATED', (string) $id, sprintf( 'Status changed: %s -> %s', $order->get_status(), $new_status ) );

		return rest_ensure_response( array(
			'success'    => true,
			'order_id'   => $id,
			'status'     => $order->get_status(),
			'message'    => __( 'Order status updated successfully.', 'remotewp' ),
		) );
	}

	/**
	 * POST /wp/orders/{id}/notes — Add a note to an order.
	 */
	public function add_order_note( $request ) {
		if ( ! $this->is_woocommerce_active() ) {
			return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce is not installed or active on this site.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$id    = (int) $request->get_param( 'id' );
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return new WP_Error( 'order_not_found', __( 'Order not found.', 'remotewp' ), array( 'status' => 404 ) );
		}

		$note             = sanitize_textarea_field( (string) $request->get_param( 'note' ) );
		$is_customer_note = (bool) $request->get_param( 'customer_note' );

		if ( empty( $note ) ) {
			return new WP_Error( 'missing_note', __( 'Note parameter is required.', 'remotewp' ), array( 'status' => 400 ) );
		}

		$desc   = sprintf( 'Add note to order #%d (%s)', $id, $is_customer_note ? 'customer-visible' : 'private' );
		$access = $this->permissions->check_access( $request, 'users', RemoteWP_Permissions::LEVEL_3_CONSENT, array(
			'is_mutation' => true,
			'action'      => 'order_add_note',
			'description' => $desc,
			'payload'     => array( 'order_id' => $id, 'customer_note' => $is_customer_note ),
		) );
		if ( is_wp_error( $access ) || ( is_object( $access ) && method_exists( $access, 'get_status' ) && 428 === $access->get_status() ) ) {
			return $access;
		}

		$comment_id = $order->add_order_note( $note, $is_customer_note ? 1 : 0, true );

		$this->logger->log( 'ORDER_NOTE_ADDED', (string) $id, 'Order note added' );

		return rest_ensure_response( array(
			'success'  => true,
			'note_id'  => $comment_id,
			'order_id' => $id,
			'message'  => __( 'Note added to order successfully.', 'remotewp' ),
		) );
	}

	/**
	 * Prepare order summary.
	 */
	private function prepare_order_summary( $order, $unmask = false ) {
		$billing_name = $order->get_formatted_billing_full_name();
		if ( ! $unmask ) {
			$billing_name = RemoteWP_Permissions::mask_name( $billing_name );
		}

		$date_created = $order->get_date_created();

		return array(
			'id'           => $order->get_id(),
			'status'       => $order->get_status(),
			'currency'     => $order->get_currency(),
			'total'        => $order->get_total(),
			'customer_id'  => $order->get_customer_id(),
			'billing_name' => $billing_name,
			'date_created' => $date_created ? $date_created->date( 'Y-m-d H:i:s' ) : null,
			'items_count'  => $order->get_item_count(),
		);
	}

	/**
	 * Prepare complete order details.
	 */
	private function prepare_order_detail( $order, $unmask = false ) {
		$summary = $this->prepare_order_summary( $order, $unmask );

		// Line items
		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$product = $item->get_product();
			$items[] = array(
				'id'           => $item_id,
				'name'         => $item->get_name(),
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'quantity'     => $item->get_quantity(),
				'subtotal'     => $item->get_subtotal(),
				'total'        => $item->get_total(),
				'sku'          => $product ? $product->get_sku() : null,
			);
		}

		// Billing address
		$b_email = $order->get_billing_email();
		$b_phone = $order->get_billing_phone();
		$b_addr1 = $order->get_billing_address_1();
		$b_addr2 = $order->get_billing_address_2();
		$b_first = $order->get_billing_first_name();
		$b_last  = $order->get_billing_last_name();

		// Shipping address
		$s_phone = method_exists( $order, 'get_shipping_phone' ) ? $order->get_shipping_phone() : '';
		$s_addr1 = $order->get_shipping_address_1();
		$s_addr2 = $order->get_shipping_address_2();
		$s_first = $order->get_shipping_first_name();
		$s_last  = $order->get_shipping_last_name();

		if ( ! $unmask ) {
			$b_email = RemoteWP_Permissions::mask_email( $b_email );
			$b_phone = RemoteWP_Permissions::mask_phone( $b_phone );
			$b_addr1 = RemoteWP_Permissions::mask_address( $b_addr1 );
			$b_addr2 = RemoteWP_Permissions::mask_address( $b_addr2 );
			$b_first = RemoteWP_Permissions::mask_name( $b_first );
			$b_last  = RemoteWP_Permissions::mask_name( $b_last );

			$s_phone = RemoteWP_Permissions::mask_phone( $s_phone );
			$s_addr1 = RemoteWP_Permissions::mask_address( $s_addr1 );
			$s_addr2 = RemoteWP_Permissions::mask_address( $s_addr2 );
			$s_first = RemoteWP_Permissions::mask_name( $s_first );
			$s_last  = RemoteWP_Permissions::mask_name( $s_last );
		}

		// Filter order meta
		$safe_meta = array();
		foreach ( $order->get_meta_data() as $meta_obj ) {
			$m_data = $meta_obj->get_data();
			if ( ! $this->is_meta_key_blacklisted( $m_data['key'] ) ) {
				$safe_meta[ $m_data['key'] ] = $m_data['value'];
			}
		}

		return array_merge( $summary, array(
			'payment_method'       => $order->get_payment_method(),
			'payment_method_title' => $order->get_payment_method_title(),
			'shipping_total'       => $order->get_shipping_total(),
			'discount_total'       => $order->get_discount_total(),
			'customer_note'        => $order->get_customer_note(),
			'billing'              => array(
				'first_name' => $b_first,
				'last_name'  => $b_last,
				'company'    => $order->get_billing_company(),
				'address_1'  => $b_addr1,
				'address_2'  => $b_addr2,
				'city'       => $order->get_billing_city(),
				'state'      => $order->get_billing_state(),
				'postcode'   => $order->get_billing_postcode(),
				'country'    => $order->get_billing_country(),
				'email'      => $b_email,
				'phone'      => $b_phone,
			),
			'shipping'             => array(
				'first_name' => $s_first,
				'last_name'  => $s_last,
				'company'    => $order->get_shipping_company(),
				'address_1'  => $s_addr1,
				'address_2'  => $s_addr2,
				'city'       => $order->get_shipping_city(),
				'state'      => $order->get_shipping_state(),
				'postcode'   => $order->get_shipping_postcode(),
				'country'    => $order->get_shipping_country(),
				'phone'      => $s_phone,
			),
			'line_items'           => $items,
			'meta'                 => $safe_meta,
		) );
	}
}
