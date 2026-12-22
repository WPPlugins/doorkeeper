<?php
/**
 * The hidden login: the custom address loads the real wp-login.php, the usual doors are refused (a 403, or the page chosen in the settings).
 *
 * Runs as soon as the plugin loads (before WordPress handles wp-login.php), only when an address is set.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hidden login.
 */
final class Doorkeeper_Login {

	/** Public actions that stay on wp-login.php: the password form of protected posts, privacy request confirmations. */
	const OPEN = [ 'postpass', 'confirmaction' ];

	/** Multisite-only scripts: on a single site they just redirect to the registration page (= the new address). */
	const SIGNUP = [ 'wp-signup.php', 'wp-activate.php' ];

	public static function init(): void {
		add_filter( 'site_url', [ __CLASS__, 'url' ] );
		add_filter( 'network_site_url', [ __CLASS__, 'url' ] );
		add_filter( 'wp_redirect', [ __CLASS__, 'url' ] );
		add_filter( 'logout_url', [ __CLASS__, 'logout_url' ], 10, 2 );
		add_filter( 'logout_redirect', [ __CLASS__, 'logout_redirect' ] );
		// WP-CLI: no web request to answer, but links (e.g. password reset emails) still get the new address.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		$slug   = Doorkeeper_Settings::slug();
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path   = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$home   = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		// The script being run, not the URL: this also covers /wp-login.php/anything (PATH_INFO).
		// Not $pagenow: WordPress sets it only after loading the must-use plugins.
		$script = isset( $_SERVER['SCRIPT_FILENAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) ) : '';
		if ( '' !== $home && str_starts_with( $path . '/', $home . '/' ) ) {
			$path = ltrim( substr( $path, strlen( $home ) ), '/' );
		}

		if ( $path === $slug ) {
			add_action( 'wp_loaded', [ __CLASS__, 'login' ], 1 );
		} elseif ( 'wp-login.php' === $script && ! self::open( self::action() ) && ! self::recovery() ) {
			self::deny();
		} elseif ( in_array( $script, self::SIGNUP, true ) ) {
			self::deny();
		}

		add_action( 'init', [ __CLASS__, 'guard_admin' ], 1 );
		add_action( 'login_init', [ __CLASS__, 'logged_in' ] );
		// The recovery mode email keeps WordPress's own address: always the same link, whichever plugin broke,
		// and the hidden login address never travels by email. recovery() lets that link through.
		add_filter( 'recovery_mode_begin_url', [ __CLASS__, 'recovery_url' ], 10, 3 );
		// The same for privacy requests: whoever asks for their data (often a visitor without an account)
		// gets a confirmation link on wp-login.php, which stays open for that action, not the hidden address.
		add_filter( 'user_request_action_email_content', [ __CLASS__, 'privacy_url' ], 10, 2 );
		// /login, /admin and /dashboard redirect to the login: they would reveal the new address.
		remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		// Last on template_redirect: the page is about to be printed, every redirect has already happened.
		$links = Doorkeeper_Settings::get( 'mask' );
		if ( 'remove' === $links ) {
			add_action( 'template_redirect', [ __CLASS__, 'remove' ], PHP_INT_MAX );
		} elseif ( 'script' === $links ) {
			add_action( 'template_redirect', [ __CLASS__, 'mask' ], PHP_INT_MAX );
			// The action has a name of its own on each site: no fixed address to ask every site for. Named on init:
			// wp_salt() is pluggable, defined only after the plugins are loaded (admin-ajax.php runs the action later).
			add_action( 'init', static fn() => add_action( 'wp_ajax_nopriv_' . self::ajax_action(), [ __CLASS__, 'ajax_url' ] ) );
		}
	}

	/** The AJAX action of the hidden links: from this site's salts, so it differs from site to site. */
	public static function ajax_action(): string {
		return 'doorkeeper_' . substr( hash_hmac( 'sha256', 'login-url', wp_salt( 'nonce' ) ), 0, 16 );
	}

	/**
	 * Links removed: for visitors WordPress's "Log in" and "Register" links print nothing, and whatever still
	 * asks for the login address (a theme, a plugin) gets '#'. No script, no AJAX: the address is given to nobody.
	 */
	public static function remove(): void {
		if ( is_user_logged_in() || is_feed() ) {
			return;
		}
		add_filter( 'loginout', '__return_empty_string', PHP_INT_MAX );
		add_filter( 'register', '__return_empty_string', PHP_INT_MAX );
		add_filter( 'login_url', fn() => '#', PHP_INT_MAX );
		add_filter( 'register_url', fn() => '#', PHP_INT_MAX );
	}

	/**
	 * Hidden links: only on pages of the site printed for visitors who are not logged in.
	 * The login page, wp-admin, AJAX, REST, cron and WP-CLI never get here (no template_redirect).
	 */
	public static function mask(): void {
		if ( is_user_logged_in() || is_feed() ) {
			return;
		}
		add_filter( 'login_url', fn() => '#hidden-login', PHP_INT_MAX );
		add_filter( 'register_url', fn() => '#hidden-register', PHP_INT_MAX );

		// The page carries no address at all, in any encoding: the script asks the server for it when the visitor
		// first touches the page. A bot that only reads the HTML finds nothing to recover.
		add_action( 'wp_enqueue_scripts', function () {
			wp_register_script( 'hidden-login', false, [], DOORKEEPER_VERSION, [ 'in_footer' => true ] );
			wp_enqueue_script( 'hidden-login' );
			wp_add_inline_script( 'hidden-login', 'var doorkeeperHidden=' . wp_json_encode( [ 'ajax' => add_query_arg( 'action', self::ajax_action(), admin_url( 'admin-ajax.php' ) ) ] ) . ';', 'before' );
			wp_add_inline_script( 'hidden-login', self::JS );
		} );
	}

	/** The real addresses, for the script above: only visitors who are not logged in, only with the option on. */
	public static function ajax_url(): void {
		wp_send_json_success(
			[
				'login'    => wp_login_url(),
				'register' => get_option( 'users_can_register' ) ? wp_registration_url() : '',
			]
		);
	}

	/**
	 * Turns #hidden-login (with a return to the current page) and #hidden-register into the real addresses.
	 * Registration closed: #hidden-register leads to the login.
	 */
	const JS = <<<'JS'
(function () {
	'use strict';
	var cfg = window.doorkeeperHidden;
	var sel = 'a[href="#hidden-login"],a[href="#hidden-register"]';
	if (!cfg || !document.querySelector(sel) || !window.fetch) return;
	var addr = null, asked = false, waiting = null;
	var ev = ['pointerdown', 'touchstart', 'keydown', 'mousemove', 'scroll'];
	var apply = function () {
		var login = addr.login + (addr.login.indexOf('?') < 0 ? '?' : '&') + 'redirect_to=' + encodeURIComponent(location.href.split('#')[0]);
		document.querySelectorAll(sel).forEach(function (a) {
			a.href = a.getAttribute('href') === '#hidden-register' && addr.register ? addr.register : login;
		});
	};
	var ask = function () {
		if (asked) return;
		asked = true;
		ev.forEach(function (e) { document.removeEventListener(e, ask, true); });
		fetch(cfg.ajax, { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j || !j.success || !j.data || !j.data.login) return;
				addr = j.data;
				apply();
				if (waiting) { location.href = waiting.href; }
			})
			.catch(function () {});
	};
	ev.forEach(function (e) { document.addEventListener(e, ask, { capture: true, passive: true }); });
	// A click that comes before the answer waits for it, then goes where the link now points.
	document.addEventListener('click', function (e) {
		var a = e.target.closest ? e.target.closest(sel) : null;
		if (!a) return;
		e.preventDefault();
		waiting = a;
		ask();
	});
})();
JS;

	/**
	 * Logout links without a destination: back to the current page; from the dashboard, the home page
	 * (wp-admin is refused once logged out). A destination chosen by whoever built the link is kept.
	 */
	public static function logout_url( $url, $redirect ) {
		if ( '' !== (string) $redirect || str_contains( (string) $url, 'redirect_to=' ) ) {
			return $url;
		}
		$to = home_url( '/' );
		if ( ! is_admin() && ! empty( $_SERVER['HTTP_HOST'] ) && ! empty( $_SERVER['REQUEST_URI'] ) ) {
			$to = esc_url_raw( ( is_ssl() ? 'https://' : 'http://' ) . wp_unslash( $_SERVER['HTTP_HOST'] ) . wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		return add_query_arg( 'redirect_to', urlencode( $to ), $url );
	}

	/** After logging out, never into wp-admin (refused): whatever plugin chose it, go to the home page instead. */
	public static function logout_redirect( $to ) {
		$path  = trim( (string) wp_parse_url( (string) $to, PHP_URL_PATH ), '/' ) . '/';
		$admin = trim( (string) wp_parse_url( admin_url(), PHP_URL_PATH ), '/' ) . '/';
		return str_starts_with( $path, $admin ) ? home_url( '/' ) : $to;
	}

	/** Loads the real wp-login.php on the custom address. */
	public static function login(): void {
		global $error, $interim_login, $action, $user_login, $pagenow;
		$pagenow = 'wp-login.php';
		// Names set by others, not by this plugin: no prefix possible.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // WordPress convention, honoured by cache plugins
		do_action( 'litespeed_control_set_nocache', 'login page' );        // LiteSpeed Cache API; no effect without it
		// phpcs:enable
		require_once ABSPATH . 'wp-login.php';
		exit;
	}

	/**
	 * wp-admin for visitors who are not logged in: refused (deny()) instead of a redirect to the login.
	 * Not only is_admin(): wp-admin/install.php and upgrade.php are not "admin" for WordPress,
	 * and install.php shows a "Log in" link (= the new address) on an installed site.
	 * So every script in WordPress's own wp-admin folder counts (not any folder with that name);
	 * admin-ajax.php and admin-post.php stay open.
	 */
	public static function guard_admin(): void {
		$script   = isset( $_SERVER['SCRIPT_FILENAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) : '';
		$in_admin = is_admin() || dirname( (string) realpath( $script ) ) === realpath( ABSPATH . 'wp-admin' );
		if ( $in_admin && ! wp_doing_ajax() && ! is_user_logged_in() && 'admin-post.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			self::deny();
		}
	}

	/**
	 * Logged-in users skip the login form: back to redirect_to (this site only), else the dashboard.
	 * Re-authentication (reauth), the pop-up login (interim-login) and the other actions
	 * (logout, lost password, etc.) are left alone.
	 */
	public static function logged_in(): void {
		// The login page has no nonce (WordPress's own neither): these parameters only choose where to send
		// someone already logged in, and wp_safe_redirect() keeps them on this site.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( in_array( self::action(), [ '', 'login' ], true )
			&& is_user_logged_in()
			&& empty( $_REQUEST['reauth'] )
			&& empty( $_REQUEST['interim-login'] ) ) {
			$to = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
			wp_safe_redirect( '' !== $to ? $to : admin_url() ); // external addresses fall back to the dashboard
			exit;
		}
		// phpcs:enable
	}

	/** wp-login.php → custom address in links, forms, emails and redirects (URLs of this site only). */
	public static function url( $url ) {
		if ( ! is_string( $url ) || ! str_contains( $url, 'wp-login.php' ) ) {
			return $url;
		}
		// No site_url() here: it would call this same filter again.
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host && 0 !== strcasecmp( $host, (string) wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST ) ) ) {
			return $url;
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		if ( self::open( $q['action'] ?? '' ) ) {
			return $url;
		}
		return str_replace( 'wp-login.php', Doorkeeper_Settings::slug(), $url );
	}

	private static function open( $action ): bool {
		return is_string( $action ) && in_array( $action, self::OPEN, true );
	}

	/**
	 * The action asked of wp-login.php, as WordPress reads it ($_REQUEST, case kept: "ConfirmAction" is not
	 * "confirmaction" for WordPress either). '' when missing or not text. Public URLs: no nonce exists.
	 */
	private static function action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';
	}

	/**
	 * The link of a recovery mode email. When DoorKeeper itself broke, WordPress wrote that link with
	 * wp-login.php (the new address was not known): once DoorKeeper works again it must still open.
	 * Only with a token WordPress really issued; the key is then checked by WordPress as usual.
	 * Anything else is still refused, so the hidden address stays hidden.
	 */
	private static function recovery(): bool {
		// The link carries its own proof (token and key), checked here and by WordPress: no nonce to add.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$token = isset( $_GET['rm_token'] ) && is_string( $_GET['rm_token'] ) ? sanitize_text_field( wp_unslash( $_GET['rm_token'] ) ) : '';
		if ( 'enter_recovery_mode' !== self::action() || '' === $token || empty( $_GET['rm_key'] ) ) {
			return false;
		}
		// phpcs:enable
		$keys = get_option( 'recovery_keys', [] );
		return is_array( $keys ) && isset( $keys[ $token ] );
	}

	/** wp-login.php with the token and key, built from siteurl: not through the filters that hide the login. */
	public static function recovery_url( $url, $token, $key ): string {
		$base = set_url_scheme( trailingslashit( (string) get_option( 'siteurl' ) ) . 'wp-login.php', 'login' );
		return add_query_arg(
			[
				'action'   => 'enter_recovery_mode',
				'rm_token' => rawurlencode( (string) $token ),
				'rm_key'   => rawurlencode( (string) $key ),
			],
			$base
		);
	}

	/**
	 * WordPress builds the confirmation link from wp_login_url() (already the hidden address) and puts it in
	 * the email in place of ###CONFIRM_URL### after this filter: here the placeholder gets the wp-login.php one.
	 */
	public static function privacy_url( $content, $data ) {
		$url = is_array( $data ) ? (string) ( $data['confirm_url'] ?? '' ) : '';
		if ( ! is_string( $content ) || '' === $url || ! str_contains( $content, '###CONFIRM_URL###' ) ) {
			return $content;
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$base  = set_url_scheme( trailingslashit( (string) get_option( 'siteurl' ) ) . 'wp-login.php', 'login' );
		return str_replace( '###CONFIRM_URL###', esc_url_raw( $base . ( '' !== $query ? '?' . $query : '' ) ), $content );
	}

	private static function deny(): void {
		// A destination chosen in the settings: a plain redirect there, on this site. wp_safe_redirect() is pluggable,
		// not defined yet this early: the header is sent by hand (the path was cleaned on save).
		$to = (string) Doorkeeper_Settings::get( 'refuse' );
		if ( '' !== $to ) {
			nocache_headers();
			// A page gets the closing slash of WordPress addresses, a file (403.php) does not.
			$path = '/' === $to ? '/' : '/' . $to . ( str_contains( basename( $to ), '.' ) ? '' : '/' );
			header( 'Location: ' . esc_url_raw( home_url( $path ) ), true, 302 );
			exit;
		}
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		$page = ABSPATH . '403.html';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- a static local page, sent as it is.
		is_readable( $page ) ? readfile( $page ) : print( '<!doctype html><title>403 Forbidden</title><h1>Forbidden</h1><p>You don\'t have permission to access this resource.</p>' );
		exit;
	}
}
