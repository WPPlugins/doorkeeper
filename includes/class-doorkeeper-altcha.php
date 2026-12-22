<?php
/**
 * Anti-bot check (ALTCHA): a small proof-of-work solved by the visitor's browser and verified by this site,
 * on comments, login, registration, lost password, bbPress topics and replies and Contact Form 7 forms. Each one only
 * when ticked, and the last two only with their plugin active.
 * No third-party service, no cookies: the challenge comes from this site's REST API, signed with keys derived
 * from the wp-config.php salts, and each solution is accepted once.
 *
 * Bundled (MIT), verbatim from upstream, one folder each, replaced as a whole. Sources: the "altcha" package on npm
 * (https://www.npmjs.com/package/altcha) and https://github.com/altcha-org/altcha-lib-php. They are updated with
 * bin/fetch-altcha.sh of the development repository (a developer tool, not part of the plugin package):
 *   vendor/altcha/          ALTCHA widget, UMD build. Upstream calls it altcha.umd.min.cjs (the npm package is an
 *                           ES module, so Node needs .cjs for it); here it is .js, same bytes: browsers go by the
 *                           Content-Type, and every server sends .js as JavaScript, while Apache without an AddType
 *                           sends .cjs as something else, which "nosniff" then refuses to run.
 *   vendor/altcha-lib-php/  altcha-lib-php, protocol V2 with PBKDF2 (src/V1 ships but is never loaded).
 * Their versions are DOORKEEPER_ALTCHA_WIDGET_VER and DOORKEEPER_ALTCHA_LIB_VER in doorkeeper.php (the script reads them and flags
 * any difference with what it downloads).
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Anti-bot check.
 */
final class Doorkeeper_Altcha {

	const WIDGET_JS  = 'vendor/altcha/altcha.umd.min.js';
	const ROUTE      = 'doorkeeper/v1';
	const TTL        = 1200; // 20 minutes: comments are written slowly.

	/** Difficulty → PBKDF2 cost and counter range. "medium" = altcha.org recommendation. */
	const LEVELS = [
		'low'    => [ 2000, 2000, 5000 ],
		'medium' => [ 5000, 5000, 10000 ],
		'high'   => [ 10000, 10000, 20000 ],
	];

	/**
	 * Other CAPTCHA plugins, by folder (their WordPress.org slug, the same in every version; each one checked on
	 * plugins.svn.wordpress.org, December 2026): with one of them active, a form could ask for two checks, and the
	 * one left unsolved would stop it. The whole section stays off while one is active. Names as on WordPress.org.
	 * More can be added with the "doorkeeper_altcha_conflicts" filter.
	 */
	const OTHERS = [
		'altcha-spam-protection'       => 'ALTCHA Spam Protection',
		'hcaptcha-for-forms-and-more'  => 'hCaptcha for WP',
		'simple-cloudflare-turnstile'  => 'Simple CAPTCHA with Cloudflare Turnstile',
		'friendly-captcha'             => 'Friendly Captcha for WordPress',
		'advanced-google-recaptcha'    => 'Advanced Google reCAPTCHA',
		'advanced-nocaptcha-recaptcha' => 'CAPTCHA 4WP',
		'google-captcha'               => 'reCaptcha by BestWebSoft',
		'captcha-bws'                  => 'Captcha by BestWebSoft',
		'login-recaptcha'              => 'Login No Captcha reCAPTCHA',
		'invisible-recaptcha'          => 'Invisible reCaptcha',
	];

	/**
	 * All-In-One Security (AIOS), slug all-in-one-wp-security-and-firewall: a security suite whose CAPTCHA is a setting
	 * per form, in the "aio_wp_security_configs" option. These keys are the forms this module protects too (checked
	 * on its 5.5.1 code); it counts only with one of them on.
	 */
	const AIOWPS = [ 'aiowps_enable_login_captcha', 'aiowps_enable_custom_login_captcha', 'aiowps_enable_registration_page_captcha', 'aiowps_enable_lost_password_captcha', 'aiowps_enable_comment_captcha', 'aiowps_enable_bbp_new_topic_captcha' ];

	/** The forms it can protect, as setting names, in the order of the settings page. */
	const FORMS = [ 'altcha_comments', 'altcha_login', 'altcha_register', 'altcha_lostpassword', 'altcha_bbpress', 'altcha_cf7' ];

	/** Set when the check of a Contact Form 7 submission failed: its "spam" answer then says what happened. */
	private static bool $cf7_failed = false;

	public static function init(): void {
		// The library needs PHP 8.1. "Requires PHP" stops activation below it; this covers a server moved to an
		// older PHP afterwards: the forms are left unprotected instead of failing.
		if ( PHP_VERSION_ID < 80100 ) {
			return;
		}
		// After every plugin is loaded: other CAPTCHA plugins may load after DoorKeeper.
		add_action( 'plugins_loaded', [ __CLASS__, 'start' ] );
	}

	/**
	 * Other CAPTCHAs active on this site, by name. Any of them keeps this module off: two checks on the same form
	 * would block it. Read from the active plugins, so it is right on the settings page too.
	 *
	 * @return array<string,string> slug => name
	 */
	public static function others(): array {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		$slugs = array_map( static fn( $f ) => dirname( (string) $f ), $active );
		$found = array_intersect_key( self::OTHERS, array_flip( $slugs ) );
		if ( in_array( 'all-in-one-wp-security-and-firewall', $slugs, true ) ) {
			$aio = get_option( 'aio_wp_security_configs' );
			foreach ( self::AIOWPS as $key ) {
				if ( is_array( $aio ) && ! empty( $aio[ $key ] ) ) {
					$found['all-in-one-wp-security-and-firewall'] = 'All-In-One Security (AIOS)';
					break;
				}
			}
		}
		/**
		 * Other CAPTCHAs that keep the anti-bot check off.
		 *
		 * @param array<string,string> $found Slug => name of each CAPTCHA found.
		 */
		return (array) apply_filters( 'doorkeeper_altcha_conflicts', $found );
	}

	/** At least one form is protected. */
	public static function active(): bool {
		foreach ( self::FORMS as $f ) {
			if ( Doorkeeper_Settings::get( $f ) ) {
				return true;
			}
		}
		return false;
	}

	public static function start(): void {
		if ( ! self::active() || self::others() ) {
			return;
		}
		spl_autoload_register(
			static function ( string $class ): void {
				$prefix = 'AltchaOrg\\Altcha\\';
				if ( str_starts_with( $class, $prefix ) ) {
					$file = dirname( DOORKEEPER_FILE ) . '/vendor/altcha-lib-php/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
					if ( is_file( $file ) ) {
						require $file;
					}
				}
			}
		);
		add_action( 'rest_api_init', [ __CLASS__, 'route' ] );

		$s = Doorkeeper_Settings::all();
		if ( $s['altcha_comments'] ) {
			add_filter( 'comment_form_submit_field', [ __CLASS__, 'comment_field' ], 10, 2 );
			add_filter( 'preprocess_comment', [ __CLASS__, 'check_comment' ], 1 );
		}
		if ( $s['altcha_login'] || $s['altcha_register'] || $s['altcha_lostpassword'] ) {
			add_action( 'login_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
		}
		if ( $s['altcha_login'] || $s['altcha_lostpassword'] ) {
			// "login_form" is also printed by the bbPress lost password form, with the "resetpass" argument.
			add_action( 'login_form', [ __CLASS__, 'login_form_field' ], 10, 1 );
		}
		if ( $s['altcha_login'] ) {
			add_filter( 'authenticate', [ __CLASS__, 'check_login' ], 30, 1 );
		}
		if ( $s['altcha_register'] ) {
			add_action( 'register_form', [ __CLASS__, 'login_field' ] );
			add_filter( 'registration_errors', [ __CLASS__, 'check_register' ], 10, 1 );
		}
		if ( $s['altcha_lostpassword'] ) {
			add_action( 'lostpassword_form', [ __CLASS__, 'login_field' ] );
			add_action( 'lostpassword_post', [ __CLASS__, 'check_lostpassword' ], 10, 1 );
		}
		if ( $s['altcha_bbpress'] ) {
			// New topics and replies. The hooks exist only with bbPress active: otherwise they never run.
			add_action( 'bbp_theme_before_topic_form_submit_wrapper', [ __CLASS__, 'forum_field' ] );
			add_action( 'bbp_theme_before_reply_form_submit_wrapper', [ __CLASS__, 'forum_field' ] );
			add_action( 'bbp_new_topic_pre_extras', [ __CLASS__, 'check_forum' ] );
			add_action( 'bbp_new_reply_pre_extras', [ __CLASS__, 'check_forum' ] );
		}
		if ( $s['altcha_cf7'] && defined( 'WPCF7_VERSION' ) ) {
			// Contact Form 7: the widget goes in the form, and a failed check marks the submission as spam, which
			// CF7 answers with its own error message (replaced below). Early, before the checks that call outside.
			add_filter( 'wpcf7_form_elements', [ __CLASS__, 'cf7_field' ] );
			add_filter( 'wpcf7_spam', [ __CLASS__, 'check_cf7' ], 8, 2 );
			add_filter( 'wpcf7_display_message', [ __CLASS__, 'cf7_message' ], 10, 2 );
		}
	}

	/**
	 * Forms of plugins that are not active: the settings page leaves them out, and what was chosen stays saved.
	 *
	 * @return string[] Setting names.
	 */
	public static function absent(): array {
		$a = [];
		if ( ! class_exists( 'bbPress', false ) ) {
			$a[] = 'altcha_bbpress';
		}
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			$a[] = 'altcha_cf7';
		}
		return $a;
	}

	/**
	 * Contact Form 7 has its own reCAPTCHA and Turnstile (Contact → Integration). With one on, its forms already
	 * ask for a check and a second one would block them: this one steps aside.
	 *
	 * @return string Name of the service that is on, or an empty string.
	 */
	public static function cf7_service(): string {
		foreach ( [ 'WPCF7_RECAPTCHA' => 'reCAPTCHA', 'WPCF7_Turnstile' => 'Turnstile' ] as $class => $name ) {
			if ( class_exists( $class, false ) && method_exists( $class, 'get_instance' ) ) {
				$service = $class::get_instance();
				if ( is_object( $service ) && method_exists( $service, 'is_active' ) && $service->is_active() ) {
					return $name;
				}
			}
		}
		return '';
	}

	/**
	 * Forms ticked that do not apply right now, with the reason shown next to them on the settings page.
	 * They stay as chosen, so they work the day the feature is turned on. Login and lost password always apply.
	 * Forms of a plugin that is not active are not here: see absent().
	 *
	 * @return array<string,string>
	 */
	public static function unavailable(): array {
		$u = [];
		if ( 'open' !== get_option( 'default_comment_status' ) ) {
			$u['altcha_comments'] = __( 'Comments are closed by default (Settings → Discussion).', 'doorkeeper' );
		}
		if ( ! get_option( 'users_can_register' ) ) {
			$u['altcha_register'] = __( 'Registration is off (Settings → General).', 'doorkeeper' );
		}
		$service = defined( 'WPCF7_VERSION' ) ? self::cf7_service() : '';
		if ( '' !== $service ) {
			/* translators: %s: reCAPTCHA or Turnstile */
			$u['altcha_cf7'] = sprintf( __( 'Contact Form 7 already has its own %s on (Contact → Integration): turn it off there to use this one.', 'doorkeeper' ), $service );
		}
		return $u;
	}

	/** A difficulty from the form, "medium" when unknown. */
	public static function level( $value ): string {
		return is_string( $value ) && isset( self::LEVELS[ $value ] ) ? $value : 'medium';
	}

	/** The widget's address, with its file date as version: a new widget is never served from a stale cache. */
	public static function widget_url(): string {
		$file = dirname( DOORKEEPER_FILE ) . '/' . self::WIDGET_JS;
		return plugins_url( self::WIDGET_JS, DOORKEEPER_FILE ) . '?ver=' . ( is_file( $file ) ? (int) filemtime( $file ) : 0 );
	}

	/* ------------------------------------------------------------------
	 * Challenge and verification
	 * ---------------------------------------------------------------- */

	private static function lib(): \AltchaOrg\Altcha\Altcha {
		// Secrets derived from the wp-config.php keys: nothing to configure or store.
		return new \AltchaOrg\Altcha\Altcha(
			hmacSignatureSecret: hash_hmac( 'sha256', 'doorkeeper-altcha-signature', wp_salt( 'auth' ) ),
			hmacKeySignatureSecret: hash_hmac( 'sha256', 'doorkeeper-altcha-key', wp_salt( 'secure_auth' ) ),
		);
	}

	public static function route(): void {
		register_rest_route(
			self::ROUTE,
			'/altcha',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'challenge' ],
			]
		);
	}

	/** A new challenge, never cached: each one is used once. */
	public static function challenge(): WP_REST_Response {
		[ $cost, $min, $max ] = self::LEVELS[ self::level( Doorkeeper_Settings::get( 'altcha_difficulty' ) ) ];
		$challenge = self::lib()->createChallenge(
			new \AltchaOrg\Altcha\CreateChallengeOptions(
				algorithm: new \AltchaOrg\Altcha\Algorithm\Pbkdf2(),
				cost: $cost,
				counter: random_int( $min, $max ),
				expiresAt: time() + self::TTL,
			)
		)->toArray();
		// Names set by others, not by this plugin: no prefix possible.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
		do_action( 'litespeed_control_set_nocache', 'doorkeeper altcha' ); // LiteSpeed Cache API; no effect without it
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );   // WordPress convention, honoured by cache plugins
		// phpcs:enable
		$res = new WP_REST_Response( $challenge );
		$res->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$res->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $res;
	}

	/** True when the solution is valid, not expired and never used before. */
	private static function verified(): bool {
		// The forms checked here are public and have no nonce: the proof-of-work is the check.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( Doorkeeper_Settings::get( 'altcha_honeypot' ) && ! empty( $_POST['dk_hp_url'] ) ) {
			return false; // Only a bot fills in the hidden field.
		}
		$token = isset( $_POST['altcha'] ) && is_string( $_POST['altcha'] ) ? sanitize_text_field( wp_unslash( $_POST['altcha'] ) ) : '';
		// phpcs:enable
		// A real solution is well under 1 KB: anything far larger is not worth decoding.
		if ( '' === $token || strlen( $token ) > 4096 ) {
			return false;
		}
		try {
			$options = new \AltchaOrg\Altcha\VerifySolutionOptions( payload: $token, algorithm: new \AltchaOrg\Altcha\Algorithm\Pbkdf2() );
			$params  = $options->payload->challenge->parameters;
			// Only challenges as challenge() makes them, always with an expiry: without one the library would accept
			// it forever, after its burnt signature is gone. Any level's cost, so that a difficulty changed in the
			// settings does not fail the challenges already handed out.
			if ( 'PBKDF2/SHA-256' !== $params->algorithm || ! in_array( $params->cost, array_column( self::LEVELS, 0 ), true ) || ! is_int( $params->expiresAt ) ) {
				return false;
			}
			if ( ! self::lib()->verifySolution( $options )->verified ) {
				return false;
			}
		} catch ( \Throwable ) {
			return false;
		}
		return self::burn( (string) ( $options->payload->challenge->signature ?? '' ), $params->expiresAt );
	}

	/**
	 * Single use: records the challenge signature until it expires, false if it already was. Atomic, so that two
	 * submissions of the same solution at the same moment cannot both pass.
	 *
	 * @param string $sig     The challenge signature, checked by the library.
	 * @param int    $expires The challenge expiry (Unix time).
	 */
	private static function burn( string $sig, int $expires ): bool {
		if ( '' === $sig ) {
			return false;
		}
		$key = 'doorkeeper_altcha_' . substr( hash( 'sha256', $sig ), 0, 40 );
		$ttl = max( 60, $expires - time() + 60 );
		if ( wp_using_ext_object_cache() ) {
			// Where transients live with a persistent object cache. add() fails when the key exists, atomically.
			return wp_cache_add( $key, 1, 'doorkeeper_altcha', $ttl );
		}
		global $wpdb;
		// option_name is unique: of two concurrent inserts, one only succeeds. Written as a transient (timeout row
		// first), so WordPress's daily cleanup of expired transients removes it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- an atomic insert, which the options API cannot do.
		$first = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", '_transient_timeout_' . $key, (string) ( time() + $ttl ) ) );
		if ( 1 !== $first ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", '_transient_' . $key, '1' ) );
		// phpcs:enable
		return true;
	}

	private static function message(): string {
		return __( 'Anti-bot check failed. Wait until “I’m not a robot” is verified and try again.', 'doorkeeper' );
	}

	private static function error_html(): string {
		return '<strong>' . esc_html__( 'Error', 'doorkeeper' ) . '</strong>: ' . esc_html( self::message() );
	}

	/* ------------------------------------------------------------------
	 * Widget
	 * ---------------------------------------------------------------- */

	/** The widget and, if chosen, the honeypot. $auto: "onload", or "off" to wait until the form is touched. */
	private static function widget( string $auto, bool $ajax = false ): string {
		$s       = Doorkeeper_Settings::all();
		$strings = [
			'ariaLinkLabel'        => __( 'ALTCHA (official website)', 'doorkeeper' ),
			'cancel'               => __( 'Cancel', 'doorkeeper' ),
			'enterCode'            => __( 'Enter code', 'doorkeeper' ),
			'enterCodeAria'        => __( 'Enter the code you hear. Press Space to play the audio.', 'doorkeeper' ),
			'enterCodeFromImage'   => __( 'To continue, enter the code from the image below.', 'doorkeeper' ),
			'error'                => __( 'Verification failed. Try again later.', 'doorkeeper' ),
			'expired'              => __( 'Verification expired. Try again.', 'doorkeeper' ),
			'footer'               => __( 'Protected by ALTCHA', 'doorkeeper' ),
			'getAudioChallenge'    => __( 'Get an audio challenge', 'doorkeeper' ),
			'label'                => __( 'I’m not a robot', 'doorkeeper' ),
			'loading'              => __( 'Loading…', 'doorkeeper' ),
			'reload'               => __( 'Reload', 'doorkeeper' ),
			'verificationRequired' => __( 'Verification required!', 'doorkeeper' ),
			'verified'             => __( 'Verified', 'doorkeeper' ),
			'verifying'            => __( 'Verifying…', 'doorkeeper' ),
			'verify'               => __( 'Verify', 'doorkeeper' ),
			'waitAlert'            => __( 'Verifying… please wait.', 'doorkeeper' ),
		];
		$conf = $s['altcha_hide_logo'] ? [ 'hideFooter' => true, 'hideLogo' => true ] : [];
		$hp   = $s['altcha_honeypot']
			// A span, not a paragraph: inside a paragraph (Contact Form 7 wraps its fields in them) a <p> would close it.
			// Inline style too: on forms outside wp-login.php (bbPress) the stylesheet may arrive later, in the footer.
			? '<span class="dk-altcha-hp" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden"><label>' . esc_html__( 'Leave this field empty', 'doorkeeper' ) . ' <input type="text" name="dk_hp_url" value="" tabindex="-1" autocomplete="off"></label></span>'
			: '';
		return $hp . '<altcha-widget class="dk-altcha" name="altcha" auto="' . esc_attr( $auto ) . '"'
			. ' challenge="' . esc_url( rest_url( self::ROUTE . '/altcha' ) ) . '"'
			. ( $conf ? ' configuration="' . esc_attr( (string) wp_json_encode( $conf ) ) . '"' : '' )
			. ' data-dk-strings="' . esc_attr( (string) wp_json_encode( $strings, JSON_UNESCAPED_UNICODE ) ) . '"'
			. ( $s['altcha_lock'] ? ' data-dk-lock="1"' : '' )
			. ( $ajax ? ' data-dk-ajax="1"' : '' )
			. ' data-dk-wait="' . esc_attr__( 'Wait for the anti-bot check to finish', 'doorkeeper' ) . '"'
			. ' data-dk-src="' . esc_url( self::widget_url() ) . '"'
			. '></altcha-widget>';
	}

	/** Script and style that load the widget when needed. Also on forms printed outside wp-login.php. */
	public static function enqueue(): void {
		$url = plugin_dir_url( DOORKEEPER_FILE ) . 'assets/';
		$dir = dirname( DOORKEEPER_FILE ) . '/assets/';
		wp_enqueue_style( 'doorkeeper-altcha', $url . 'altcha.css', [], DOORKEEPER_VERSION . '.' . filemtime( $dir . 'altcha.css' ) );
		wp_enqueue_script( 'doorkeeper-altcha', $url . 'altcha.js', [], DOORKEEPER_VERSION . '.' . filemtime( $dir . 'altcha.js' ), [ 'in_footer' => true, 'strategy' => 'defer' ] );
	}

	/** Logged-in users are not asked (comments, forum, contact forms: the forms they can reach), if so chosen. */
	private static function skip_user(): bool {
		return is_user_logged_in() && Doorkeeper_Settings::get( 'altcha_skip_logged_in' );
	}

	/** Comments and forum: right away, or only when the visitor touches the form ("off"). */
	private static function auto(): string {
		return 'page' === Doorkeeper_Settings::get( 'altcha_load' ) ? 'onload' : 'off';
	}

	public static function comment_field( $submit, $args ) {
		if ( self::skip_user() ) {
			return $submit;
		}
		self::enqueue();
		return self::widget( self::auto() ) . $submit;
	}

	public static function login_field(): void {
		// Also on forms printed outside wp-login.php (bbPress, shortcodes): there the assets are not loaded yet.
		self::enqueue();
		echo self::widget( 'onload' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in widget().
	}

	/** "login_form": the login form, or the bbPress lost password form ("resetpass"). */
	public static function login_form_field( $context = '' ): void {
		if ( Doorkeeper_Settings::get( 'resetpass' === $context ? 'altcha_lostpassword' : 'altcha_login' ) ) {
			self::login_field();
		}
	}

	/** bbPress: new topic or reply form, right before the submit button. */
	public static function forum_field(): void {
		if ( self::skip_user() ) {
			return;
		}
		self::enqueue();
		echo self::widget( self::auto() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in widget().
	}

	/**
	 * Contact Form 7: the widget right before the submit button (the form's own tags are already replaced here),
	 * or at the end when the template has none. Its script re-arms the widget after each submission, as CF7 sends
	 * the form without reloading the page.
	 *
	 * @param string $content The form's HTML.
	 */
	public static function cf7_field( $content ) {
		if ( ! is_string( $content ) || self::skip_user() || '' !== self::cf7_service() ) {
			return $content;
		}
		self::enqueue();
		$widget = self::widget( self::auto(), true );
		$done   = preg_replace_callback(
			'/<(?:input|button)\b[^>]*\bwpcf7-submit\b[^>]*>/i',
			static fn( array $m ): string => $widget . $m[0],
			$content,
			1,
			$found
		);
		return $found && null !== $done ? $done : $content . $widget;
	}

	/* ------------------------------------------------------------------
	 * Checks
	 * ---------------------------------------------------------------- */

	public static function check_comment( $data ) {
		$type = is_array( $data ) ? ( $data['comment_type'] ?? '' ) : '';
		if ( self::skip_user() || in_array( $type, [ 'pingback', 'trackback' ], true ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $data;
		}
		if ( ! self::verified() ) {
			wp_die( esc_html( self::message() ), esc_html__( 'Comment not sent', 'doorkeeper' ), [ 'response' => 403, 'back_link' => true ] );
		}
		return $data;
	}

	/**
	 * Only the wp-login.php form: XML-RPC, REST and application passwords are left alone.
	 * $pagenow too: the hidden login address loads wp-login.php from index.php, so SCRIPT_NAME is "/index.php"
	 * there, but Doorkeeper_Login::login() (and other hide-login plugins) set $pagenow to "wp-login.php".
	 */
	private static function is_login_form(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		return 'post' === $method && ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) || str_contains( $script, 'wp-login.php' ) );
	}

	public static function check_login( $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the login form has no nonce; only its presence is read.
		if ( ! self::is_login_form() || empty( $_POST['log'] ) ) {
			return $user;
		}
		return self::verified() ? $user : new WP_Error( 'doorkeeper_altcha', self::error_html() );
	}

	public static function check_register( $errors ) {
		if ( self::is_login_form() && ! self::verified() ) {
			$errors->add( 'doorkeeper_altcha', self::error_html() );
		}
		return $errors;
	}

	public static function check_lostpassword( $errors ): void {
		if ( self::is_login_form() && is_wp_error( $errors ) && ! self::verified() ) {
			$errors->add( 'doorkeeper_altcha', self::error_html() );
		}
	}

	/**
	 * Contact Form 7: a submission without a valid solution is spam, and CF7 does not send the mail. Skipped when
	 * another check already called it spam (the solution is then not used up) or when CF7's own CAPTCHA is on.
	 *
	 * @param bool             $spam       Spam so far.
	 * @param WPCF7_Submission $submission The submission.
	 */
	public static function check_cf7( $spam, $submission ) {
		if ( $spam || self::skip_user() || '' !== self::cf7_service() || self::verified() ) {
			return $spam;
		}
		self::$cf7_failed = true;
		if ( is_object( $submission ) && method_exists( $submission, 'add_spam_log' ) ) {
			$submission->add_spam_log(
				[
					'agent'  => 'doorkeeper',
					'reason' => __( 'Anti-bot check failed.', 'doorkeeper' ),
				]
			);
		}
		return true;
	}

	/** The answer CF7 shows for spam says what to do, when the cause was this check. */
	public static function cf7_message( $message, $status ) {
		return 'spam' === $status && self::$cf7_failed ? self::message() : $message;
	}

	/** bbPress: an error here stops the new topic or reply, and bbPress shows it above the form. */
	public static function check_forum(): void {
		if ( self::skip_user() || ! function_exists( 'bbp_add_error' ) ) {
			return;
		}
		if ( ! self::verified() ) {
			bbp_add_error( 'doorkeeper_altcha', self::error_html() );
		}
	}
}
