<?php
/**
 * Pre-analysis: what the site already does without this plugin (security headers, XML-RPC, WordPress version).
 *
 * The site asks itself for its home page, feed and xmlrpc.php with a one-time token in a header: while that
 * token is valid this plugin's own fixes stay out of the answer, so what is measured is the server, the
 * hosting and the other plugins. Visitors cannot use it: the token lives two minutes and is never printed.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pre-analysis.
 */
final class Doorkeeper_Check {

	const TOKEN  = 'doorkeeper_check_token';
	const RESULT = 'doorkeeper_check';
	const HEADER = 'X-Doorkeeper-Check';

	/** True while the site is answering its own pre-analysis. */
	public static function running(): bool {
		static $running = null;
		if ( null === $running ) {
			$got     = isset( $_SERVER['HTTP_X_DOORKEEPER_CHECK'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_DOORKEEPER_CHECK'] ) ) : '';
			$want    = '' !== $got ? (string) get_transient( self::TOKEN ) : '';
			$running = '' !== $want && hash_equals( $want, $got );
		}
		return $running;
	}

	/** XML-RPC in these results: true it answers, false it is blocked, null when it could not be checked. */
	public static function xmlrpc( array $found ): ?bool {
		// Results saved by 1.0.0 said false also when the site could not ask itself.
		return isset( $found['error'] ) || ! isset( $found['xmlrpc_open'] ) ? null : (bool) $found['xmlrpc_open'];
	}

	/** WordPress Playground: a site that lives in the browser, with no server that others, or itself, can ask. */
	public static function playground(): bool {
		return str_contains( home_url( '/' ), '.wordpress.net/scope:' );
	}

	/** Last results (kept a day), or a new analysis. */
	public static function results( bool $fresh = false ): array {
		$saved = $fresh ? false : get_transient( self::RESULT );
		if ( is_array( $saved ) ) {
			return $saved;
		}
		$token = wp_generate_password( 32, false );
		set_transient( self::TOKEN, $token, 2 * MINUTE_IN_SECONDS );
		$args = [
			'timeout'     => 10,
			'redirection' => 3,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own filter.
			'headers'     => [ self::HEADER => $token, 'Cache-Control' => 'no-cache' ],
		];
		$nocache = 'dk_check=' . substr( md5( $token ), 0, 8 ); // A page no cache has kept.

		$home = wp_remote_get( home_url( '/?' . $nocache ), $args );
		$code = is_wp_error( $home ) ? 0 : (int) wp_remote_retrieve_response_code( $home );
		$out  = [ 'time' => time() ];
		if ( ! $code || $code >= 400 ) {
			$out['error'] = is_wp_error( $home ) ? $home->get_error_message() : 'HTTP ' . $code;
		} else {
			$h   = wp_remote_retrieve_headers( $home );
			$csp = (string) ( $h['content-security-policy'] ?? '' );
			$ssl = 0 === strpos( home_url(), 'https://' );
			$out['headers'] = [
				'X-Content-Type-Options'    => ! empty( $h['x-content-type-options'] ),
				'Referrer-Policy'           => ! empty( $h['referrer-policy'] ),
				'Permissions-Policy'        => ! empty( $h['permissions-policy'] ),
				'X-Frame-Options'           => ! empty( $h['x-frame-options'] ) || false !== stripos( $csp, 'frame-ancestors' ),
				'Strict-Transport-Security' => ! $ssl || ! empty( $h['strict-transport-security'] ),
				'X-Powered-By'              => empty( $h['x-powered-by'] ), // true = hidden
			];
			$wp   = get_bloginfo( 'version' );
			$body = (string) wp_remote_retrieve_body( $home );
			$feed = wp_remote_get( add_query_arg( 'dk_check', substr( md5( $token ), 0, 8 ), get_feed_link() ), $args );
			$fbody = is_wp_error( $feed ) ? '' : (string) wp_remote_retrieve_body( $feed );
			$out['version'] = [
				'home' => (bool) preg_match( '~<meta[^>]+name=["\']generator["\'][^>]+WordPress~i', $body ) || false !== strpos( $body, 'ver=' . $wp ),
				'feed' => (bool) preg_match( '~<generator>[^<]*wordpress\.org/\?v=~i', $fbody ),
			];
		}

		$rpc = wp_remote_post(
			site_url( 'xmlrpc.php' ),
			$args + [ 'body' => '<?xml version="1.0"?><methodCall><methodName>demo.sayHello</methodName></methodCall>' ]
		);
		// Without an answer (requests to itself refused, a server error) nothing is known: null, never "blocked".
		$code = is_wp_error( $rpc ) ? 0 : (int) wp_remote_retrieve_response_code( $rpc );
		if ( isset( $out['error'] ) || ! $code || $code >= 500 ) {
			$out['xmlrpc_open']  = null;
			$out['xmlrpc_error'] = is_wp_error( $rpc ) ? $rpc->get_error_message() : 'HTTP ' . $code;
		} else {
			$out['xmlrpc_open'] = 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $rpc ), 'methodResponse' );
		}

		delete_transient( self::TOKEN );
		set_transient( self::RESULT, $out, DAY_IN_SECONDS );
		return $out;
	}
}
