<?php
/**
 * The other doors: WordPress version, XML-RPC, security headers. Each one only when ticked.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Version, XML-RPC, headers.
 */
final class Doorkeeper_Fixes {

	public static function init(): void {
		// The pre-analysis measures the site without these fixes; that answer is never cached.
		if ( Doorkeeper_Check::running() ) {
			do_action( 'litespeed_control_set_nocache', 'doorkeeper check' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- LiteSpeed Cache API.
			return;
		}
		if ( Doorkeeper_Settings::get( 'version' ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
			add_filter( 'script_loader_src', [ __CLASS__, 'ver' ] );
			add_filter( 'style_loader_src', [ __CLASS__, 'ver' ] );
		}
		if ( Doorkeeper_Settings::get( 'xmlrpc' ) && ! self::jetpack() ) {
			// xmlrpc.php loads WordPress, so this plugin, before handling the request.
			if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
				status_header( 403 );
				header( 'Content-Type: text/plain; charset=utf-8' );
				exit( 'XML-RPC is disabled on this site.' );
			}
			// The EditURI link in the page head points to xmlrpc.php: nothing to announce.
			remove_action( 'wp_head', 'rsd_link' );
			add_filter( 'xmlrpc_enabled', '__return_false' );
		}
		if ( Doorkeeper_Settings::get( 'headers' ) ) {
			// template_redirect, not send_headers: WordPress already knows the page, so is_embed() works.
			add_action( 'template_redirect', [ __CLASS__, 'headers' ], 0 );
		}
	}

	/** Jetpack needs XML-RPC: active on this site, or network-activated. */
	public static function jetpack(): bool {
		return in_array( 'jetpack/jetpack.php', (array) get_option( 'active_plugins', [] ), true )
			|| ( is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', [] ) )['jetpack/jetpack.php'] ) );
	}

	/** ?ver= of core files: the version becomes a short code of it, still new at every update, so caches renew. */
	public static function ver( $src ) {
		$wp = get_bloginfo( 'version' );
		if ( is_string( $src ) && str_contains( $src, 'ver=' . $wp ) ) {
			$src = str_replace( 'ver=' . $wp, 'ver=' . substr( md5( $wp . wp_salt( 'nonce' ) ), 0, 8 ), $src );
		}
		return $src;
	}

	/**
	 * On pages, posts, archives and feeds (not on images, CSS, JS: that is the server's job).
	 * /embed/ pages exist to be shown inside other sites: no frame limits there.
	 * HSTS without includeSubDomains or preload: only this host, and reversible.
	 * Nothing already set is replaced: a header sent by PHP (another plugin, the theme) stays as it is, and the
	 * Content-Security-Policy is added next to any existing one, never over it, and only with the directives that one
	 * does not already have. Browsers enforce every policy sent, so a site's own policy keeps all its protections.
	 */
	public static function headers(): void {
		if ( headers_sent() ) {
			return;
		}
		header_remove( 'X-Powered-By' );
		self::add( 'X-Content-Type-Options', 'nosniff' );
		self::add( 'Referrer-Policy', 'strict-origin-when-cross-origin' );
		self::add( 'Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()' );
		// Directives a Content-Security-Policy already sent by PHP sets are left to it: ours only adds what is missing,
		// so the two never disagree (a site that chose who may frame it keeps its choice).
		$csp = '';
		foreach ( headers_list() as $sent ) {
			if ( 0 === stripos( $sent, 'Content-Security-Policy:' ) ) {
				$csp .= ' ' . strtolower( $sent );
			} elseif ( 0 === stripos( $sent, 'X-Frame-Options:' ) ) {
				$csp .= ' frame-ancestors'; // Framing already decided by an X-Frame-Options: our frame-ancestors would override it.
			}
		}
		$policy = [];
		if ( ! is_embed() ) {
			if ( ! str_contains( $csp, 'frame-ancestors' ) ) {
				self::add( 'X-Frame-Options', 'SAMEORIGIN' );
				$policy[] = "frame-ancestors 'self'";
			}
		}
		if ( ! str_contains( $csp, 'upgrade-insecure-requests' ) ) {
			$policy[] = 'upgrade-insecure-requests';
		}
		if ( $policy ) {
			header( 'Content-Security-Policy: ' . implode( '; ', $policy ), false );
		}
		// Behind a proxy (e.g. Cloudflare) WordPress may not see HTTPS: the proxy header counts too.
		$proto = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) : '';
		if ( is_ssl() || 'https' === $proto ) {
			self::add( 'Strict-Transport-Security', 'max-age=31536000' );
		}
	}

	/** Sends a header only when PHP has not already set one with that name. */
	private static function add( string $name, string $value ): void {
		foreach ( headers_list() as $sent ) {
			if ( 0 === stripos( $sent, $name . ':' ) ) {
				return;
			}
		}
		header( $name . ': ' . $value );
	}
}
