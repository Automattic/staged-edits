<?php
/**
 * Tells a browser session's REST request from a token client's.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How a REST request was authenticated.
 *
 * A person in a browser and a script with an application password reach the
 * same route, and the plugin treats them differently: the person's save is
 * staged, and the script's first write may publish. Everything that asks the
 * question asks it here, so two parts of the plugin cannot disagree.
 *
 * @since 0.3.0
 */
final class Rest_Auth {

	/**
	 * Whether a request is a logged-in browser session's.
	 *
	 * Core accepts the `wp_rest` nonce that proves it in two places, the
	 * `X-WP-Nonce` header and a `_wpnonce` parameter, so both are read here.
	 * Core also records that it authenticated the request by cookie, which
	 * answers the question whichever way the nonce arrived.
	 *
	 * @since 0.3.0
	 *
	 * @param mixed $request The request.
	 * @return bool True when the request belongs to a browser session.
	 */
	public static function is_cookie_session( $request ): bool {
		global $wp_rest_auth_cookie;

		if ( ! $request instanceof WP_REST_Request || ! is_user_logged_in() ) {
			return false;
		}

		if ( true === $wp_rest_auth_cookie ) {
			return true;
		}

		foreach ( array( $request->get_header( 'X-WP-Nonce' ), $request->get_param( '_wpnonce' ) ) as $nonce ) {
			if ( is_string( $nonce ) && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return true;
			}
		}

		return false;
	}
}
