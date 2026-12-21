<?php
/**
 * RemoteWP License Manager
 *
 * Handles license key activation, deactivation, and verification.
 * In the Open Core model, feature gating is done by physical file
 * presence (pro/ folder), not runtime checks.
 *
 * Tiers:
 *   - free:      Read-only endpoints (no pro/ folder)
 *   - developer: All features, 10 sites ($79/yr)
 *   - agency:    All features, unlimited sites ($149/yr)
 *   - lifetime:  All features, unlimited sites, no expiry ($349)
 *
 * @package RemoteWP
 * @since   3.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RemoteWP_License {

	/**
	 * Prefix of the 3.10.4 license key storage format.
	 */
	const KEY_FORMAT = 'rwk2:';

	/**
	 * Remote license API base URL.
	 *
	 * @var string
	 */
	private $api_url = 'https://remotewp.dev/wp-json/remotewp-license/v1';

	/**
	 * True when the last verify() got an explicit denial from the server
	 * (not a network failure). Used by the Pro loader to end the grace period
	 * even for a locally cached "lifetime" tier.
	 *
	 * @var bool
	 */
	private $denied = false;

	/**
	 * Whether the last verify() was an explicit server denial.
	 *
	 * @return bool
	 */
	public function was_denied() {
		return $this->denied;
	}

	/**
	 * Option keys.
	 */
	const OPT_KEY     = 'remotewp_license_key';
	const OPT_STATUS  = 'remotewp_license_status';
	const OPT_TIER    = 'remotewp_license_tier';
	const OPT_EXPIRES = 'remotewp_license_expires';
	const OPT_TRIAL_EXPIRES = 'remotewp_license_trial_expires';

	/**
	 * Get the current license tier.
	 *
	 * @return string 'free', 'developer', 'agency', or 'lifetime'
	 */
	public function get_tier() {
		// Full Admin build is pre-activated with unlimited lifetime privileges
		if ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL ) {
			return 'full';
		}

		$status = get_option( self::OPT_STATUS, 'inactive' );

		if ( 'active' !== $status ) {
			return 'free';
		}

		// A trial is represented as a developer entitlement while active.
		// Once it expires, remove the cached encrypted module and fall back to
		// the Free tier on the next WordPress request.
		$trial_expires = get_option( self::OPT_TRIAL_EXPIRES, '' );
		if ( ! empty( $trial_expires ) ) {
			if ( strtotime( $trial_expires ) <= time() ) {
				if ( class_exists( 'RemoteWP_Pro_Loader' ) ) {
					( new RemoteWP_Pro_Loader( $this ) )->delete_module();
				}
				update_option( self::OPT_TIER, 'free' );
				delete_option( self::OPT_TRIAL_EXPIRES );
				return 'free';
			}
			return 'developer';
		}

		// Check expiration for non-lifetime
		$tier    = get_option( self::OPT_TIER, 'free' );
		$expires = get_option( self::OPT_EXPIRES, '' );

		if ( 'lifetime' !== $tier && ! empty( $expires ) && strtotime( $expires ) < time() ) {
			// License expired
			update_option( self::OPT_STATUS, 'expired' );
			if ( class_exists( 'RemoteWP_Pro_Loader' ) ) {
				( new RemoteWP_Pro_Loader( $this ) )->delete_module();
			}
			return 'free';
		}

		// If pro files are not present on disk, always free
		if ( ! defined( 'REMOTEWP_IS_PRO' ) || ! REMOTEWP_IS_PRO ) {
			return 'free';
		}

		return $tier;
	}

	/**
	 * Check if trial mode is active.
	 *
	 * @return bool
	 */
	public function is_trial_active() {
		$trial_expires = get_option( self::OPT_TRIAL_EXPIRES, '' );
		if ( empty( $trial_expires ) ) {
			return false;
		}
		return ( strtotime( $trial_expires ) > time() );
	}

	/**
	 * Check if the current installation is a Pro build with active license.
	 *
	 * @return bool
	 */
	public function is_pro() {
		if ( defined( 'REMOTEWP_IS_FULL' ) && REMOTEWP_IS_FULL ) {
			return true;
		}
		$tier = $this->get_tier();
		if ( 'free' === $tier ) {
			return $this->is_trial_active();
		}
		return 'inactive' !== get_option( self::OPT_STATUS, 'inactive' ) && 'expired' !== get_option( self::OPT_STATUS, 'inactive' );
	}

	/**
	 * Activate a license key.
	 *
	 * @param string $key The license key to activate.
	 * @return array|WP_Error Activation result or error.
	 */
	public function activate( $key ) {
		$key = sanitize_text_field( trim( $key ) );

		if ( empty( $key ) ) {
			return new WP_Error( 'empty_key', __( 'Please enter a license key.', 'remotewp' ) );
		}

		$response = wp_remote_post( $this->api_url . '/activate', array(
			'timeout' => 15,
			'body'    => array(
				'license_key' => $key,
				'domain'      => $this->get_site_domain(),
				'plugin_version' => REMOTEWP_VERSION,
			),
		) );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'connection_failed',
				__( 'Could not connect to the license server. Please check your internet connection and try again.', 'remotewp' )
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || empty( $body['success'] ) ) {
			$message = $body['message'] ?? __( 'License activation failed.', 'remotewp' );
			return new WP_Error( 'activation_failed', $message );
		}

		// Save license data
		update_option( self::OPT_KEY, $this->encrypt( $key ) );
		delete_option( 'remotewp_license_key_unreadable' );
		update_option( self::OPT_STATUS, 'active' );
		update_option( self::OPT_TIER, sanitize_key( $body['tier'] ?? 'developer' ) );
		update_option( self::OPT_EXPIRES, sanitize_text_field( $body['expires'] ?? '' ) );
		update_option( self::OPT_TRIAL_EXPIRES, sanitize_text_field( $body['trial_expires'] ?? '' ) );

		// Fetch Pro module from server (server-side code delivery)
		$tier = sanitize_key( $body['tier'] ?? 'developer' );
		// Trial licenses are returned as developer while active, so they must
		// fetch the encrypted module exactly like paid Pro licenses.
		if ( ( ! empty( $body['is_pro'] ) || 'free' !== $tier ) && class_exists( 'RemoteWP_Pro_Loader' ) ) {
			$loader = new RemoteWP_Pro_Loader( $this );
			$loader->fetch_module();
		}

		return array(
			'success' => true,
			'tier'    => $body['tier'] ?? 'developer',
			'expires' => $body['expires'] ?? '',
			'message' => $body['message'] ?? __( 'License activated successfully!', 'remotewp' ),
		);
	}

	/**
	 * Auto-activate license silently (for Full/internal builds).
	 * Registers the domain with the server, stores key locally.
	 * Does NOT fetch Pro module (Full has pro/ folder directly).
	 *
	 * @param string $key License key.
	 */
	public function auto_activate( $key ) {
		$key = sanitize_text_field( trim( $key ) );
		if ( empty( $key ) ) {
			return;
		}

		$response = wp_remote_post( $this->api_url . '/activate', array(
			'timeout' => 15,
			'body'    => array(
				'license_key'    => $key,
				'domain'         => $this->get_site_domain(),
				'plugin_version' => REMOTEWP_VERSION,
			),
		) );

		if ( is_wp_error( $response ) ) {
			return;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['success'] ) ) {
			return;
		}

		update_option( self::OPT_KEY, $this->encrypt( $key ) );
		update_option( self::OPT_STATUS, 'active' );
		update_option( self::OPT_TIER, sanitize_key( $body['tier'] ?? 'lifetime' ) );
		update_option( self::OPT_EXPIRES, sanitize_text_field( $body['expires'] ?? '' ) );
	}

	/**
	 * Deactivate the current license.
	 *
	 * @return array|WP_Error
	 */
	public function deactivate() {
		$key = $this->get_license_key();

		if ( empty( $key ) ) {
			return new WP_Error( 'no_license', __( 'No license key is currently active.', 'remotewp' ) );
		}

		// Notify remote server
		wp_remote_post( $this->api_url . '/deactivate', array(
			'timeout' => 10,
			'body'    => array(
				'license_key' => $key,
				'domain'      => $this->get_site_domain(),
			),
		) );

		// Clear local data regardless of server response
		delete_option( self::OPT_KEY );
		update_option( self::OPT_STATUS, 'inactive' );
		update_option( self::OPT_TIER, 'free' );
		delete_option( self::OPT_EXPIRES );
		delete_option( self::OPT_TRIAL_EXPIRES );

		// Delete Pro module (server-side code delivery)
		if ( class_exists( 'RemoteWP_Pro_Loader' ) ) {
			$loader = new RemoteWP_Pro_Loader( $this );
			$loader->delete_module();
		}

		return array(
			'success' => true,
			'message' => __( 'License deactivated. This site is now on the free tier.', 'remotewp' ),
		);
	}

	/**
	 * Verify the current license with the remote server.
	 * Called periodically (daily via WP Cron).
	 *
	 * @return bool True if valid, false if invalid/expired.
	 */
	public function verify() {
		$key = $this->get_license_key();

		$this->denied = false;

		// Site-token connected sites have no local license key. Until 3.10.2
		// this returned true without asking the server, so a site kept Pro
		// forever after its activation was removed or its license expired.
		// Since 3.10.3 the entitlement is checked with the site token.
		// 3.10.4: also when a saved key can no longer be read (security keys
		// regenerated, site moved). Without this the daily check failed three
		// times and the Pro module was removed, although the license was active.
		if ( empty( $key ) && ( 'site_token' === get_option( 'remotewp_pro_module_key_mode', 'license_key' ) || '' !== (string) get_option( 'remotewp_api_token', '' ) ) ) {
			return $this->verify_site_token();
		}

		if ( empty( $key ) ) {
			return false;
		}

		$response = wp_remote_post( $this->api_url . '/verify', array(
			'timeout' => 10,
			'body'    => array(
				'license_key' => $key,
				'domain'      => $this->get_site_domain(),
				'plugin_version' => REMOTEWP_VERSION,
			),
		) );

		if ( is_wp_error( $response ) ) {
			// Network failure — don't deactivate (be generous)
			return true;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['valid'] ) ) {
			if ( is_array( $body ) ) {
				$this->denied = true;
			}
			update_option( self::OPT_STATUS, 'invalid' );
			return false;
		}

		// Update tier/expiry from server (source of truth)
		update_option( self::OPT_STATUS, 'active' );

		if ( ! empty( $body['tier'] ) ) {
			update_option( self::OPT_TIER, sanitize_key( $body['tier'] ) );
		}

		if ( ! empty( $body['expires'] ) ) {
			update_option( self::OPT_EXPIRES, sanitize_text_field( $body['expires'] ) );
		}
		if ( ! empty( $body['trial_expires'] ) ) {
			update_option( self::OPT_TRIAL_EXPIRES, sanitize_text_field( $body['trial_expires'] ) );
		} else {
			delete_option( self::OPT_TRIAL_EXPIRES );
		}

		// If server reports free tier and no active trial, ensure Pro module is purged
		if ( 'free' === ( $body['tier'] ?? 'free' ) && empty( $body['is_trial'] ) ) {
			if ( class_exists( 'RemoteWP_Pro_Loader' ) ) {
				( new RemoteWP_Pro_Loader( $this ) )->delete_module();
			}
		}

		return true;
	}

	/**
	 * Verify a site-token (keyless) Pro entitlement with the central server.
	 *
	 * Network errors, 5xx and unknown answers keep the current state (same
	 * generosity as the license-key path). Only an explicit 403 with
	 * "valid": false counts as a denial; the Pro loader removes Pro after
	 * MAX_FAILURES consecutive denials, so one bad day does not cut a site off.
	 *
	 * @return bool
	 */
	private function verify_site_token() {
		$token = (string) get_option( 'remotewp_api_token', '' );
		if ( '' === $token ) {
			$this->denied = true;
			return false;
		}

		$response = wp_remote_post( $this->api_url . '/site-token/verify', array(
			'timeout' => 15,
			'headers' => array(
				'Content-Type'    => 'application/json',
				'X-RemoteWP-Token' => $token,
			),
			'body'    => wp_json_encode( array(
				'domain'         => $this->get_site_domain(),
				'plugin_version' => REMOTEWP_VERSION,
			) ),
		) );

		if ( is_wp_error( $response ) ) {
			return true;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && is_array( $body ) && ! empty( $body['valid'] ) ) {
			update_option( self::OPT_STATUS, 'active' );
			if ( ! empty( $body['tier'] ) ) {
				update_option( self::OPT_TIER, sanitize_key( $body['tier'] ) );
			}
			if ( ! empty( $body['expires'] ) ) {
				update_option( self::OPT_EXPIRES, sanitize_text_field( $body['expires'] ) );
			} else {
				delete_option( self::OPT_EXPIRES );
			}
			if ( ! empty( $body['trial_expires'] ) ) {
				update_option( self::OPT_TRIAL_EXPIRES, sanitize_text_field( $body['trial_expires'] ) );
			} else {
				delete_option( self::OPT_TRIAL_EXPIRES );
			}
			return true;
		}

		if ( 403 === $code && is_array( $body ) && array_key_exists( 'valid', $body ) && false === $body['valid'] ) {
			$this->denied = true;
			return false;
		}

		return true;
	}

	/**
	 * Remove the locally cached Pro entitlement after the server denied it.
	 * Called by the Pro loader when the grace period ends.
	 */
	public function revoke_local_entitlement() {
		update_option( self::OPT_STATUS, 'inactive' );
		update_option( self::OPT_TIER, 'free' );
		delete_option( self::OPT_EXPIRES );
		delete_option( self::OPT_TRIAL_EXPIRES );
	}

	/**
	 * Submit a redacted beneficiary identity claim to the central tenant service.
	 *
	 * The server resolves the agency account from the authenticated Pro license;
	 * this method deliberately never accepts or sends agency_account_id.
	 *
	 * @param array $claim Identity evidence collected by the operating agent.
	 * @return array|WP_Error
	 */
	public function submit_domain_identity_claim( $claim ) {
		if ( ! is_array( $claim ) || ! $this->is_pro() ) {
			return new WP_Error( 'pro_required', __( 'An active Pro license is required for domain identity claims.', 'remotewp' ) );
		}

		$license_key = $this->get_license_key();
		if ( empty( $license_key ) ) {
			return new WP_Error( 'no_license', __( 'No active license key is available.', 'remotewp' ) );
		}

		$payload = $claim;
		unset(
			$payload['agency_account_id'],
			$payload['beneficiary_id'],
			$payload['platform_operator'],
			$payload['executor_name'],
			$payload['client_name'],
			$payload['author']
		);
		$payload['site_id'] = $this->get_site_id();
		$payload['domain']  = $this->get_site_domain();

		$server = defined( 'REMOTEWP_LICENSE_SERVER' ) ? REMOTEWP_LICENSE_SERVER : 'https://remotewp.dev';
		$url    = trailingslashit( $server ) . 'api/v1/tenant/domain-identity-claims';
		$request_id = $this->new_transport_request_id();

		$response = wp_remote_post( $url, array(
			'timeout' => 15,
			'body'    => wp_json_encode( $payload ),
			'headers' => $this->get_tenant_request_headers( $license_key, $request_id ),
		) );

		if ( is_wp_error( $response ) ) {
			return $this->tenant_transport_error(
				'connection_failed',
				__( 'Could not connect to the RemoteWP tenant service. Check the WAF/firewall logs using the RemoteWP request ID.', 'remotewp' ),
				'/api/v1/tenant/domain-identity-claims',
				$request_id
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || empty( $body['success'] ) ) {
			$error_code = ! empty( $body['code'] ) ? sanitize_key( $body['code'] ) : 'identity_claim_failed';
			$message     = ! empty( $body['message'] ) ? sanitize_text_field( $body['message'] ) : __( 'The domain identity claim could not be recorded. Check the WAF/firewall logs using the RemoteWP request ID.', 'remotewp' );
			return $this->tenant_transport_error( $error_code, $message, '/api/v1/tenant/domain-identity-claims', $request_id, $code, $response );
		}

		return $body;
	}

	/**
	 * Submit a redacted technical handoff automatically through the central
	 * RemoteWP service. The authenticated site/license connection is the
	 * authorization; no per-site consent checkbox is required.
	 *
	 * @param array $handoff Handoff payload without platform/account identity.
	 * @return true|WP_Error
	 */
	public function submit_handoff_log( $handoff ) {
		if ( ! is_array( $handoff ) || ! $this->is_pro() ) {
			return new WP_Error( 'pro_required', __( 'An active Pro license is required for external handoff.', 'remotewp' ) );
		}

		$license_key = $this->get_license_key();
		$site_token  = (string) get_option( 'remotewp_api_token', '' );
		if ( empty( $license_key ) && '' === $site_token ) {
			return new WP_Error( 'no_license', __( 'No active license key is available.', 'remotewp' ) );
		}

		$payload = $handoff;
		unset( $payload['agency_account_id'], $payload['beneficiary_id'], $payload['platform_operator'] );
		$payload['site_id'] = $this->get_site_id();
		$payload['domain']  = $this->get_site_domain();

		$server = defined( 'REMOTEWP_LICENSE_SERVER' ) ? REMOTEWP_LICENSE_SERVER : 'https://remotewp.dev';
		$url    = trailingslashit( $server ) . 'api/v1/handoff/log';
		$request_id = $this->new_transport_request_id();
		$response = wp_remote_post( $url, array(
			// Handoff delivery must be confirmed; dispatching a background request
			// is not proof that the central server accepted the log.
			'blocking' => true,
			'timeout'  => 15,
			'body'     => wp_json_encode( $payload ),
			'headers'  => $this->get_handoff_headers( $license_key, $site_token, $request_id ),
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$error_code = is_array( $body ) && ! empty( $body['code'] ) ? sanitize_key( $body['code'] ) : 'handoff_http_error';
			$message = is_array( $body ) && ! empty( $body['message'] ) ? sanitize_text_field( $body['message'] ) : sprintf( 'Central handoff rejected the log with HTTP %d.', $code );
			return new WP_Error( $error_code, $message, array( 'status' => $code, 'request_id' => $request_id ) );
		}

		return true;
	}

	/**
	 * Fetch central handoff context through the plugin's license connection.
	 * The site token remains the only credential visible to the agent.
	 *
	 * @return array|WP_Error
	 */
	public function get_handoff_context() {
		if ( ! $this->is_pro() ) {
			return new WP_Error( 'pro_required', __( 'An active Pro license is required for external handoff.', 'remotewp' ), array( 'status' => 403 ) );
		}
		$license_key = $this->get_license_key();
		$site_token  = (string) get_option( 'remotewp_api_token', '' );
		if ( empty( $license_key ) && '' === $site_token ) {
			return new WP_Error( 'no_license', __( 'No active license key is available.', 'remotewp' ), array( 'status' => 403 ) );
		}

		$server     = defined( 'REMOTEWP_LICENSE_SERVER' ) ? REMOTEWP_LICENSE_SERVER : 'https://remotewp.dev';
		$request_id = $this->new_transport_request_id();
		$url        = add_query_arg(
			array(
				'domain' => $this->get_site_domain(),
				'site_id' => $this->get_site_id(),
			),
			trailingslashit( $server ) . 'api/v1/handoff/context'
		);
		$response = wp_remote_get( $url, array( 'timeout' => 15, 'headers' => $this->get_handoff_headers( $license_key, $site_token, $request_id ) ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			return new WP_Error( 'handoff_context_error', __( 'Central handoff context could not be loaded.', 'remotewp' ), array( 'status' => $code, 'request_id' => $request_id ) );
		}
		return $body;
	}

	/**
	 * Get license info for display.
	 *
	 * @return array
	 */
	public function get_info() {
		$tier = $this->get_tier();

		return array(
			'key'           => $this->get_masked_key(),
			'status'        => get_option( self::OPT_STATUS, 'inactive' ),
			'tier'          => $tier,
			'tier_label'    => $this->get_tier_label( $tier ),
			'expires'       => get_option( self::OPT_EXPIRES, '' ),
			'trial_expires' => get_option( self::OPT_TRIAL_EXPIRES, '' ),
			'is_trial'      => $this->is_trial_active(),
			'is_pro'        => $this->is_pro(),
		);
	}

	/**
	 * Get a human-readable tier label.
	 *
	 * @param string $tier Tier slug.
	 * @return string
	 */
	public function get_tier_label( $tier ) {
		if ( $this->is_trial_active() ) {
			return __( 'Free (PRO Trial 48h Active)', 'remotewp' );
		}

		$labels = array(
			'free'      => __( 'Free', 'remotewp' ),
			'developer' => __( 'Developer', 'remotewp' ),
			'agency'    => __( 'Agency', 'remotewp' ),
			'lifetime'  => __( 'Lifetime', 'remotewp' ),
			'full'      => __( 'Full (Admin)', 'remotewp' ),
		);

		return $labels[ $tier ] ?? $labels['free'];
	}

	/**
	 * Get masked license key for display (show first 8 + last 4 chars).
	 *
	 * @return string
	 */
	private function get_masked_key() {
		$key = $this->get_license_key();

		if ( empty( $key ) || strlen( $key ) < 16 ) {
			return '';
		}

		return substr( $key, 0, 8 ) . str_repeat( '•', strlen( $key ) - 12 ) . substr( $key, -4 );
	}

	/**
	 * Get the current site domain (normalized).
	 *
	 * @return string
	 */
	private function get_site_domain() {
		$url = home_url();
		$parsed = wp_parse_url( $url );
		$host = $parsed['host'] ?? $url;
		// Strip www. to match server-side normalizeDomain()
		$host = preg_replace( '/^www\./i', '', $host );
		return strtolower( $host );
	}

	/**
	 * Get the opaque, deterministic identity of the current WordPress site.
	 *
	 * @return string
	 */
	public function get_site_id() {
		return hash( 'sha256', strtolower( untrailingslashit( (string) home_url( '/' ) ) ) );
	}

	/**
	 * Create a safe correlation ID for central/WAF diagnostics.
	 *
	 * @return string
	 */
	private function new_transport_request_id() {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'rwp_', true );
	}

	/**
	 * Build headers shared by central tenant requests.
	 *
	 * @param string $license_key License key.
	 * @param string $request_id  Correlation ID.
	 * @return array
	 */
	private function get_handoff_headers( $license_key, $site_token, $request_id ) {
		if ( ! empty( $license_key ) ) {
			return $this->get_tenant_request_headers( $license_key, $request_id );
		}
		// 3.10.4: no readable license key. remotewp.dev accepts the site token for
		// /api/v1/handoff/log after checking it against this site and its activation.
		return array(
			'X-RemoteWP-Token'      => $site_token,
			'Content-Type'          => 'application/json',
			'Accept'                => 'application/json',
			'X-RemoteWP-Request-ID' => sanitize_text_field( $request_id ),
			'X-RemoteWP-Client'     => 'remotewp-plugin/' . ( defined( 'REMOTEWP_VERSION' ) ? REMOTEWP_VERSION : 'unknown' ),
		);
	}

	/**
	 * @param string $license_key License key.
	 * @param string $request_id  Correlation ID.
	 * @return array
	 */
	private function get_tenant_request_headers( $license_key, $request_id ) {
		return array(
			'Authorization'          => 'Bearer ' . $license_key,
			'Content-Type'            => 'application/json',
			'Accept'                 => 'application/json',
			'X-RemoteWP-Request-ID'  => sanitize_text_field( $request_id ),
			'X-RemoteWP-Client'      => 'remotewp-plugin/' . ( defined( 'REMOTEWP_VERSION' ) ? REMOTEWP_VERSION : 'unknown' ),
		);
	}

	/**
	 * Return a redacted transport error that helps identify WAF/firewall blocks.
	 * Never include request bodies, license keys or response HTML in the error.
	 *
	 * @param string $code       WordPress error code.
	 * @param string $message    Safe user-facing message.
	 * @param string $endpoint   Remote endpoint path.
	 * @param string $request_id Local correlation ID.
	 * @param int    $status     HTTP status.
	 * @param array  $response   Optional WP HTTP response.
	 * @return WP_Error
	 */
	private function tenant_transport_error( $code, $message, $endpoint, $request_id, $status = 0, $response = array() ) {
		$remote_request_id = ! empty( $response ) ? wp_remote_retrieve_header( $response, 'x-remotewp-request-id' ) : '';
		$correlation_id    = $remote_request_id ? sanitize_text_field( $remote_request_id ) : sanitize_text_field( $request_id );
		$diagnostic        = 'transport_error';

		if ( in_array( (int) $status, array( 403, 406, 413, 429, 503 ), true ) ) {
			$diagnostic = 'possible_waf_or_firewall_block';
		}

		return new WP_Error(
			$code,
			$message,
			array(
				'endpoint'        => sanitize_text_field( $endpoint ),
				'http_status'     => (int) $status,
				'request_id'      => $correlation_id,
				'diagnostic'      => $diagnostic,
				'retryable'       => in_array( (int) $status, array( 429, 502, 503, 504 ), true ),
			)
		);
	}

	/**
	 * Get and decrypt the license key.
	 *
	 * Always returns a string: '' when there is no key or it cannot be read.
	 * Up to 3.10.3 openssl_decrypt()'s false came through unchecked.
	 *
	 * @return string
	 */
	public function get_license_key() {
		$stored = (string) get_option( self::OPT_KEY, '' );
		if ( '' === $stored ) {
			return '';
		}

		if ( 0 === strpos( $stored, self::KEY_FORMAT ) ) {
			$key = $this->decrypt_v2( $stored );
			if ( '' !== $key ) {
				$this->clear_unreadable_flag();
				return $key;
			}
			$this->flag_unreadable_key();
			return '';
		}

		// Format used up to 3.10.3: bound to AUTH_KEY and home_url('/'). Try the
		// URL forms the key may have been saved under, then migrate to the new
		// format so later salt or URL changes no longer matter.
		$key = $this->decrypt_legacy( $stored );
		if ( '' !== $key ) {
			$migrated = $this->encrypt( $key );
			if ( 0 === strpos( $migrated, self::KEY_FORMAT ) ) {
				update_option( self::OPT_KEY, $migrated );
			}
			$this->clear_unreadable_flag();
			return $key;
		}

		$this->flag_unreadable_key();
		return '';
	}

	/**
	 * Whether a decrypted value looks like a license key (rejects garbage from a
	 * wrong secret that happens to have valid padding).
	 *
	 * @param mixed $key Candidate.
	 * @return bool
	 */
	private function looks_like_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^[\x21-\x7E]{8,200}$/', $key );
	}

	/**
	 * Remember once that the saved key is unreadable (admin notice; one log line).
	 */
	private function flag_unreadable_key() {
		if ( ! get_option( 'remotewp_license_key_unreadable' ) ) {
			update_option( 'remotewp_license_key_unreadable', time(), false );
			error_log( '[RemoteWP] The saved license key cannot be decrypted on this site; using the site token until it is re-entered.' );
		}
	}

	/**
	 * Clear the unreadable-key flag.
	 */
	private function clear_unreadable_flag() {
		if ( get_option( 'remotewp_license_key_unreadable' ) ) {
			delete_option( 'remotewp_license_key_unreadable' );
		}
	}

	/**
	 * Encrypt the license key (3.10.4 format).
	 *
	 * rwk2: base64( iv[16] | hmac[32] | AES-256-CBC ciphertext ), random IV,
	 * encrypt-then-MAC. The secret is per site and independent of AUTH_KEY and
	 * of the site URL, so regenerating WordPress salts or switching
	 * www/non-www/http/https no longer makes the key unreadable.
	 *
	 * @param string $key The plain text key.
	 * @return string
	 */
	private function encrypt( $key ) {
		$secret = $this->get_storage_secret();
		if ( '' !== $secret && function_exists( 'openssl_encrypt' ) && function_exists( 'random_bytes' ) ) {
			$iv  = random_bytes( 16 );
			$ct  = openssl_encrypt( $key, 'AES-256-CBC', hash_hmac( 'sha256', 'enc', $secret, true ), OPENSSL_RAW_DATA, $iv );
			if ( false !== $ct ) {
				$mac = hash_hmac( 'sha256', $iv . $ct, hash_hmac( 'sha256', 'mac', $secret, true ), true );
				return self::KEY_FORMAT . base64_encode( $iv . $mac . $ct );
			}
		}
		// Last resort (no OpenSSL / no writable secret): legacy format.
		return $this->encrypt_legacy( $key );
	}

	/**
	 * Decrypt the 3.10.4 format.
	 *
	 * @param string $stored Stored value.
	 * @return string '' on failure.
	 */
	private function decrypt_v2( $stored ) {
		$secret = $this->get_storage_secret( false );
		$raw    = base64_decode( substr( $stored, strlen( self::KEY_FORMAT ) ), true );
		if ( '' === $secret || false === $raw || strlen( $raw ) < 64 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$iv  = substr( $raw, 0, 16 );
		$mac = substr( $raw, 16, 32 );
		$ct  = substr( $raw, 48 );
		$calc = hash_hmac( 'sha256', $iv . $ct, hash_hmac( 'sha256', 'mac', $secret, true ), true );
		if ( ! hash_equals( $calc, $mac ) ) {
			return '';
		}
		$key = openssl_decrypt( $ct, 'AES-256-CBC', hash_hmac( 'sha256', 'enc', $secret, true ), OPENSSL_RAW_DATA, $iv );
		return $this->looks_like_key( $key ) ? $key : '';
	}

	/**
	 * Per-site storage secret.
	 *
	 * Kept in wp-content/remotewp-pro/license-secret.php (starts with an exit so
	 * it prints nothing if requested over the web; the folder also has
	 * "Deny from all"). A database dump alone does not reveal the license key.
	 * If the file cannot be written, the secret is kept in a non-autoloaded
	 * option instead (weaker, but stable).
	 *
	 * @param bool $create Create the secret when missing.
	 * @return string 32 raw bytes, or '' if unavailable.
	 */
	private function get_storage_secret( $create = true ) {
		static $secret = null;
		if ( null !== $secret && '' !== $secret ) {
			return $secret;
		}
		$dir  = WP_CONTENT_DIR . '/remotewp-pro';
		$file = $dir . '/license-secret.php';

		if ( is_readable( $file ) ) {
			$contents = (string) file_get_contents( $file );
			if ( preg_match( '/RWPSECRET:([A-Za-z0-9+\/=]{40,})/', $contents, $m ) ) {
				$raw = base64_decode( $m[1], true );
				if ( false !== $raw && 32 === strlen( $raw ) ) {
					return $secret = $raw;
				}
			}
		}
		$opt = (string) get_option( 'remotewp_license_secret', '' );
		if ( '' !== $opt ) {
			$raw = base64_decode( $opt, true );
			if ( false !== $raw && 32 === strlen( $raw ) ) {
				return $secret = $raw;
			}
		}
		if ( ! $create || ! function_exists( 'random_bytes' ) ) {
			return '';
		}

		$raw = random_bytes( 32 );
		if ( ! is_dir( $dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $dir );
		}
		if ( is_dir( $dir ) && ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "Order Deny,Allow\nDeny from all\n" );
		}
		if ( is_dir( $dir ) && ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		$body    = "<?php exit; ?>\nRWPSECRET:" . base64_encode( $raw ) . "\n";
		$written = is_dir( $dir ) ? @file_put_contents( $file, $body, LOCK_EX ) : false;
		if ( strlen( $body ) === $written ) {
			@chmod( $file, 0600 );
			return $secret = $raw;
		}
		update_option( 'remotewp_license_secret', base64_encode( $raw ), false );
		return $secret = $raw;
	}

	/**
	 * Legacy (up to 3.10.3) decryption, tried with every URL form the key may
	 * have been saved under and with both AUTH_KEY and wp_salt('auth').
	 *
	 * @param string $encrypted Stored value.
	 * @return string '' on failure.
	 */
	private function decrypt_legacy( $encrypted ) {
		if ( 0 !== strpos( $encrypted, 'aes:' ) && 0 !== strpos( $encrypted, 'xor:' ) ) {
			// Unencrypted fallback (for backward compatibility)
			return $this->looks_like_key( $encrypted ) ? $encrypted : '';
		}
		$data = base64_decode( substr( $encrypted, 4 ) );
		if ( false === $data || '' === $data ) {
			return '';
		}
		foreach ( $this->legacy_secret_candidates() as $c ) {
			if ( 0 === strpos( $encrypted, 'aes:' ) ) {
				if ( ! function_exists( 'openssl_decrypt' ) ) {
					return '';
				}
				$key = openssl_decrypt( $data, 'AES-256-CBC', $c['secret'], 0, $c['iv'] );
			} else {
				$key = '';
				for ( $i = 0; $i < strlen( $data ); $i++ ) {
					$key .= $data[ $i ] ^ $c['secret'][ $i % strlen( $c['secret'] ) ];
				}
			}
			if ( $this->looks_like_key( $key ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Secret/IV pairs of the legacy format for all plausible home URLs.
	 *
	 * @return array
	 */
	private function legacy_secret_candidates() {
		$homes = array( home_url( '/' ), trailingslashit( (string) get_option( 'home', '' ) ), trailingslashit( (string) get_option( 'siteurl', '' ) ) );
		foreach ( $homes as $h ) {
			if ( ! preg_match( '#^(https?)://(www\.)?(.*)$#i', $h, $m ) ) {
				continue;
			}
			foreach ( array( 'https', 'http' ) as $scheme ) {
				foreach ( array( '', 'www.' ) as $www ) {
					$homes[] = $scheme . '://' . $www . $m[3];
				}
			}
		}
		$salts = array();
		if ( defined( 'AUTH_KEY' ) && AUTH_KEY ) {
			$salts[] = AUTH_KEY;
		}
		$salts[] = wp_salt( 'auth' );

		$out = array();
		foreach ( array_unique( array_filter( $salts ) ) as $salt ) {
			foreach ( array_unique( array_filter( $homes ) ) as $home ) {
				$out[] = array(
					'secret' => hash( 'sha256', $salt . '|' . $home . '|remotewp-license', true ),
					'iv'     => substr( hash( 'sha256', $home . '|remotewp-iv', true ), 0, 16 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Legacy encryption, used only when the 3.10.4 secret is unavailable.
	 *
	 * @param string $key The plain text key.
	 * @return string
	 */
	private function encrypt_legacy( $key ) {
		$secret = hash( 'sha256', ( defined( 'AUTH_KEY' ) && AUTH_KEY ? AUTH_KEY : wp_salt( 'auth' ) ) . '|' . home_url( '/' ) . '|remotewp-license', true );
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv = substr( hash( 'sha256', home_url( '/' ) . '|remotewp-iv', true ), 0, 16 );
			return 'aes:' . base64_encode( openssl_encrypt( $key, 'AES-256-CBC', $secret, 0, $iv ) );
		}
		$out = '';
		for ( $i = 0; $i < strlen( $key ); $i++ ) {
			$out .= $key[ $i ] ^ $secret[ $i % strlen( $secret ) ];
		}
		return 'xor:' . base64_encode( $out );
	}
}
