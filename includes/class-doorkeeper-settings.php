<?php
/**
 * Settings: one option, one page under Settings.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page and stored values.
 */
final class Doorkeeper_Settings {

	const OPTION = 'doorkeeper';
	const PAGE   = 'doorkeeper';

	/** Every switch, off until chosen. */
	const DEFAULTS = [
		'slug'    => '',
		'refuse'  => '', // where refused requests go: '' a 403, '/' the home page, or a path of the site
		'mask'    => '', // login links for visitors: '' as WordPress prints them, 'script' or 'remove'
		// Limit on failed logins, by address: wrong passwords allowed and minutes of block, among fixed choices.
		'limit'         => false,
		'limit_tries'   => 5,
		'limit_minutes' => 15,
		'users'   => false,
		'users_uniform' => true, // part of 'users': on with it, untick to keep WordPress's own messages
		'version' => false,
		'xmlrpc'  => false,
		'headers' => false,
		// Anti-bot check (ALTCHA): the forms off until chosen; how it behaves, as recommended.
		'altcha_comments'       => false,
		'altcha_login'          => false,
		'altcha_register'       => false,
		'altcha_lostpassword'   => false,
		'altcha_bbpress'        => false,
		'altcha_cf7'            => false,
		'altcha_skip_logged_in' => true,
		'altcha_difficulty'     => 'medium',
		'altcha_load'           => 'focus',
		'altcha_honeypot'       => true,
		'altcha_hide_logo'      => true,
		'altcha_lock'           => true,
	];

	/** Addresses the login must not take: WordPress's own, and the obvious guesses. */
	const RESERVED = [ 'login', 'log-in', 'signin', 'sign-in', 'accedi', 'accesso', 'admin', 'administrator', 'dashboard', 'wp-admin', 'wp-login', 'wp-login-php', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'embed', 'page', 'author', 'search', 'category', 'tag', 'comments', 'trackback' ];

	/**
	 * Two-factor plugins, by folder (WordPress.org slug, each checked on plugins.svn.wordpress.org, December 2026).
	 * Only Two Factor says whether the current account uses it; for the others, being active is all that is known.
	 */
	const TWO_FACTOR = [
		'two-factor'                         => 'Two Factor',
		'wp-2fa'                             => 'WP 2FA',
		'two-factor-authentication'          => 'Two Factor Authentication',
		'miniorange-2-factor-authentication' => 'miniOrange 2FA',
	];

	/** The markup of descriptions and status lines on the settings page, for wp_kses() when they are printed. */
	const HTML = [
		'a'      => [ 'href' => true, 'target' => true, 'rel' => true ],
		'code'   => [],
		'details' => [ 'class' => true ],
		'summary' => [],
		'div'    => [ 'class' => true ],
		'li'     => [],
		'p'      => [ 'class' => true ],
		'strong' => [],
		'ul'     => [ 'class' => true ],
	];

	/** Login names every bot tries first. */
	const WEAK_LOGINS = [ 'admin', 'administrator', 'root', 'user', 'test', 'demo', 'webmaster', 'wordpress', 'editor', 'guest' ];

	private static ?array $values = null;

	public static function all(): array {
		if ( null === self::$values ) {
			$saved        = get_option( self::OPTION, [] );
			self::$values = array_merge( self::DEFAULTS, is_array( $saved ) ? array_intersect_key( $saved, self::DEFAULTS ) : [] );
			self::$values['mask'] = self::links( self::$values['mask'] );
		}
		return self::$values;
	}

	/** What to do with the login links in the pages: '' (leave them), 'script' or 'remove'. */
	public static function links( $value ): string {
		return in_array( $value, [ 'script', 'remove' ], true ) ? $value : '';
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/** The login address, '' when the hidden login is off. */
	public static function slug(): string {
		return trim( (string) self::get( 'slug' ), '/' );
	}

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
		add_action( 'admin_post_doorkeeper_save', [ __CLASS__, 'save' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( DOORKEEPER_FILE ), [ __CLASS__, 'action_link' ] );
		add_filter( 'plugin_row_meta', [ __CLASS__, 'plugin_row_meta' ], 10, 2 );
		// As WordPress does with ?updated: the address loses it once the page opens, so a reload does not check again.
		add_filter( 'removable_query_args', fn( array $args ): array => array_merge( $args, [ 'dk_recheck' ] ) );
	}

	/** Styles and script of the settings page, only there. The version follows the file, so no cache keeps an old copy. */
	public static function assets( string $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		$url = plugin_dir_url( DOORKEEPER_FILE ) . 'assets/';
		$dir = dirname( DOORKEEPER_FILE ) . '/assets/';
		wp_enqueue_style( 'doorkeeper-admin', $url . 'admin.css', [], DOORKEEPER_VERSION . '.' . filemtime( $dir . 'admin.css' ) );
		wp_enqueue_script( 'doorkeeper-admin', $url . 'admin.js', [], DOORKEEPER_VERSION . '.' . filemtime( $dir . 'admin.js' ), true );
		wp_localize_script(
			'doorkeeper-admin',
			'doorkeeperAdmin',
			[
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'doorkeeper_log' ),
				'view'    => __( 'View', 'doorkeeper' ),
				'hide'    => __( 'Hide', 'doorkeeper' ),
				'empty'   => __( '(empty)', 'doorkeeper' ),
				'loading' => __( 'Loading…', 'doorkeeper' ),
				'error'   => __( 'Request failed.', 'doorkeeper' ),
				'widget'  => Doorkeeper_Altcha::widget_url(),
			]
		);
	}

	public static function url( array $args = [] ): string {
		return add_query_arg( $args, admin_url( 'options-general.php?page=' . self::PAGE ) );
	}

	public static function menu(): void {
		$hook = add_options_page( 'DoorKeeper', 'DoorKeeper', 'manage_options', self::PAGE, [ __CLASS__, 'page' ] );
		add_action( 'load-' . $hook, [ __CLASS__, 'help' ] );
	}

	/**
	 * The Help tab of WordPress. "About" first, so it is the tab open by default; a tab rather than
	 * the Help sidebar, because WordPress hides the sidebar on small screens.
	 */
	public static function help(): void {
		$screen = get_current_screen();
		$screen->add_help_tab(
			[
				'id'      => 'doorkeeper-about',
				'title'   => __( 'About', 'doorkeeper' ),
				/* translators: 1: plugin name and version, 2: author linked to the site */
				'content' => '<p>' . sprintf( esc_html__( '%1$s by %2$s.', 'doorkeeper' ), esc_html( 'DoorKeeper ' . DOORKEEPER_VERSION ), '<a href="https://salvatorenoschese.it/" target="_blank" rel="noopener">Salvatore Noschese</a>' ) . '</p>'
					/* translators: %s: plugin name */
					. '<p>' . esc_html( sprintf( __( '%s is free. If it is useful to you, you can support its development.', 'doorkeeper' ), 'DoorKeeper' ) ) . '</p>'
					. '<p><a class="button button-primary" href="https://donate.salvatorenoschese.it/" target="_blank" rel="noopener">' . esc_html__( 'Support me', 'doorkeeper' ) . '</a></p>',
			]
		);
		$screen->add_help_tab(
			[
				'id'      => 'doorkeeper-overview',
				'title'   => __( 'Overview', 'doorkeeper' ),
				'content' => '<p>' . esc_html__( 'DoorKeeper closes the ways in that bots try first: the login moves to an address you choose, usernames cannot be listed or guessed, and the other doors (WordPress version, XML-RPC, security headers) are checked against what the server already does.', 'doorkeeper' ) . '</p>'
					. '<p>' . esc_html__( 'Each option says, under it, how the site behaves without it: turn on only what is still missing, then Save. Bookmark the new login address and try it in a private window before logging out.', 'doorkeeper' ) . '</p>'
					. '<p>' . esc_html__( 'Locked out? Rename the plugin folder via FTP or the hosting file manager: the usual login comes back.', 'doorkeeper' ) . '</p>'
					. '<p>' . esc_html__( 'Limit failed logins makes an IP address wait after a few wrong passwords, on the login form and on XML-RPC. You choose how many and for how long; no account is ever locked.', 'doorkeeper' ) . '</p>'
					. '<p>' . esc_html__( 'The anti-bot check (ALTCHA) asks the visitor\'s browser for a small proof-of-work on the forms you choose, and this site verifies it: no third-party service, no cookies.', 'doorkeeper' ) . '</p>'
					. '<p>' . esc_html__( 'File integrity (button next to the title) compares the files of WordPress and of the plugins from WordPress.org with the official checksums, and lists the error logs.', 'doorkeeper' ) . '</p>',
			]
		);
	}

	/** In the line under the description (version, author), as WordPress puts informative links. */
	public static function plugin_row_meta( array $links, string $file ): array {
		if ( plugin_basename( DOORKEEPER_FILE ) === $file ) {
			$links[] = '<a href="https://donate.salvatorenoschese.it/" target="_blank" rel="noopener">' . esc_html__( 'Support me', 'doorkeeper' ) . '</a>';
		}
		return $links;
	}

	public static function action_link( array $links ): array {
		// After Deactivate, as WordPress and most plugins place it.
		$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'doorkeeper' ) . '</a>';
		// Its second screen, as DataKeeper has Open and Settings.
		$links[] = '<a href="' . esc_url( Doorkeeper_Integrity::url() ) . '">' . esc_html__( 'File integrity', 'doorkeeper' ) . '</a>';
		return $links;
	}

	/**
	 * Why a typed address cannot be the login, or '' when it can. Already cleaned with clean_slug().
	 */
	public static function slug_problem( string $slug ): string {
		if ( '' === $slug ) {
			return '';
		}
		if ( in_array( $slug, self::RESERVED, true ) || str_starts_with( $slug, 'wp-' ) ) {
			return __( 'it is a WordPress address or an obvious guess: pick a word nobody would try.', 'doorkeeper' );
		}
		if ( strlen( $slug ) < 6 ) {
			return __( 'at least 6 characters.', 'doorkeeper' );
		}
		$post = get_page_by_path( $slug, OBJECT, get_post_types( [ 'public' => true ] ) );
		if ( $post ) {
			/* translators: %s: title of the content */
			return sprintf( __( 'a content already uses this address ("%s").', 'doorkeeper' ), get_the_title( $post ) );
		}
		return '';
	}

	/** Where refused requests go: '' (a 403), '/' (the home page) or a path of this site, cleaned like an address. */
	public static function clean_refuse( string $raw ): string {
		$raw = trim( $raw );
		if ( preg_match( '~^https?://~i', $raw ) ) {
			$raw = (string) wp_parse_url( $raw, PHP_URL_PATH );
		}
		if ( '' !== $raw && '' === trim( $raw, '/ ' ) ) {
			return '/';
		}
		// Like the login address, plus dots, for a file such as 403.php; no '.' or '..' steps.
		$clean = static fn( string $part ): string => trim( (string) preg_replace( '/[^a-z0-9._-]+/', '-', strtolower( remove_accents( trim( $part ) ) ) ), '-.' );
		$path  = implode( '/', array_filter( array_map( $clean, explode( '/', $raw ) ), 'strlen' ) );
		// The 403.html page in the WordPress folder is what an empty field already shows, with a real 403:
		// a redirect to it would answer 200 instead.
		return preg_match( '/^403[.-]html?$/', $path ) ? '' : $path;
	}

	/** Why a destination for refused requests cannot be used, or '' when it can. */
	public static function refuse_problem( string $to, string $slug ): string {
		$first = explode( '/', $to )[0];
		if ( str_starts_with( $first, 'wp-' ) || ( '' !== $slug && $first === $slug ) ) {
			return __( 'it leads back to a refused address or to the login.', 'doorkeeper' );
		}
		return '';
	}

	/** Lowercase letters, digits and hyphens, as an address. */
	public static function clean_slug( string $raw ): string {
		return trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( remove_accents( trim( $raw ) ) ) ), '-' );
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'doorkeeper' ), 403 );
		}
		check_admin_referer( 'doorkeeper_save' );
		$old  = self::all();
		$slug = self::clean_slug( isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '' );
		$why  = self::slug_problem( $slug );
		if ( '' !== $why ) {
			/* translators: 1: the address typed, 2: the reason */
			$msg = sprintf( __( 'The login address "%1$s" cannot be used: %2$s Nothing was saved.', 'doorkeeper' ), $slug, $why );
			self::notice( 'error', $msg );
			wp_safe_redirect( self::url() );
			exit;
		}
		$refuse = self::clean_refuse( isset( $_POST['refuse'] ) ? sanitize_text_field( wp_unslash( $_POST['refuse'] ) ) : '' );
		$why    = self::refuse_problem( $refuse, $slug );
		if ( '' !== $why ) {
			/* translators: 1: the address typed, 2: the reason */
			$msg = sprintf( __( 'Refused requests cannot go to "%1$s": %2$s Nothing was saved.', 'doorkeeper' ), $refuse, $why );
			self::notice( 'error', $msg );
			wp_safe_redirect( self::url() );
			exit;
		}
		$new = [
			'slug'   => $slug,
			'refuse' => $refuse,
		];
		// Every switch is a checkbox: a missing one is off.
		foreach ( self::DEFAULTS as $key => $default ) {
			if ( is_bool( $default ) ) {
				$new[ $key ] = ! empty( $_POST[ $key ] );
			}
		}
		$new['altcha_difficulty'] = Doorkeeper_Altcha::level( isset( $_POST['altcha_difficulty'] ) ? sanitize_key( wp_unslash( $_POST['altcha_difficulty'] ) ) : '' );
		$new['limit_tries']       = Doorkeeper_Limit::tries( isset( $_POST['limit_tries'] ) ? absint( $_POST['limit_tries'] ) : 0 );
		$new['limit_minutes']     = Doorkeeper_Limit::minutes( isset( $_POST['limit_minutes'] ) ? absint( $_POST['limit_minutes'] ) : 0 );
		$new['mask']              = self::links( isset( $_POST['mask'] ) ? sanitize_key( wp_unslash( $_POST['mask'] ) ) : '' );
		$new['altcha_load']       = isset( $_POST['altcha_load'] ) && 'page' === sanitize_key( wp_unslash( $_POST['altcha_load'] ) ) ? 'page' : 'focus';
		// A plugin that is not active shows no checkbox: what was chosen for it stays.
		foreach ( Doorkeeper_Altcha::absent() as $key ) {
			$new[ $key ] = ! empty( $old[ $key ] );
		}
		// Folded by another CAPTCHA, the section sends no fields: its choices stay as they were.
		if ( Doorkeeper_Altcha::others() ) {
			foreach ( $old as $key => $value ) {
				if ( str_starts_with( $key, 'altcha_' ) ) {
					$new[ $key ] = $value;
				}
			}
		}
		update_option( self::OPTION, $new, true );
		self::$values = null;
		// With a new login address the notice says where it is.
		self::notice( 'success', __( 'Settings saved.', 'doorkeeper' ), $slug !== $old['slug'] && '' !== $slug );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * The notice for the page after the redirect: kept for this user a minute, shown once.
	 * Not in the address, so a reload or a shared link never shows it again.
	 */
	private static function notice( string $type, string $text, bool $moved = false ): void {
		set_transient( 'doorkeeper_notice_' . get_current_user_id(), [ $type, $text, $moved ], MINUTE_IN_SECONDS );
	}

	/** Users worth a look: a login name bots try first, or an author slug that is the login name. */
	public static function checks(): array {
		$out = [];
		foreach ( get_users( [ 'number' => 500, 'orderby' => 'ID', 'fields' => [ 'ID', 'user_login', 'user_nicename', 'display_name' ] ] ) as $u ) {
			$issues = [];
			if ( in_array( strtolower( $u->user_login ), self::WEAK_LOGINS, true ) ) {
				$issues[] = __( 'login name every bot tries first', 'doorkeeper' );
			}
			if ( $u->user_nicename === sanitize_title( $u->user_login ) ) {
				$issues[] = __( 'the author address shows the login name', 'doorkeeper' );
			}
			if ( $issues ) {
				$out[] = [ $u, $issues ];
			}
		}
		return $out;
	}

	/**
	 * Under the login address: moving the login cuts the noise of bots, a second factor is what stops someone who
	 * has the password. Says whether a two-factor plugin is active and, with Two Factor, whether this account uses it.
	 */
	private static function two_factor_status(): string {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		$found = array_intersect_key( self::TWO_FACTOR, array_flip( array_map( static fn( $f ) => dirname( (string) $f ), $active ) ) );
		if ( isset( $found['two-factor'] ) && class_exists( 'Two_Factor_Core' ) && method_exists( 'Two_Factor_Core', 'is_user_using_two_factor' ) ) {
			if ( Two_Factor_Core::is_user_using_two_factor( get_current_user_id() ) ) {
				return '<p class="dk-status is-ok">✓ ' . esc_html__( 'Two-factor authentication is on for your account (Two Factor).', 'doorkeeper' ) . '</p>';
			}
			return '<p class="dk-status is-todo">' . sprintf(
				/* translators: %s: link to the user's profile */
				esc_html__( 'Two Factor is active, but not on your account yet: turn it on in %s.', 'doorkeeper' ),
				'<a href="' . esc_url( self_admin_url( 'profile.php' ) ) . '">' . esc_html__( 'your profile', 'doorkeeper' ) . '</a>'
			) . '</p>';
		}
		if ( $found ) {
			return '<p class="dk-status is-ok">✓ ' . esc_html( sprintf(
				/* translators: %s: name of the two-factor plugin */
				__( 'Two-factor authentication: %s is active. Check that it is on for every administrator.', 'doorkeeper' ),
				implode( ', ', $found )
			) ) . '</p>';
		}
		$install = current_user_can( 'install_plugins' )
			? ' <a href="' . esc_url( self_admin_url( 'plugin-install.php?s=two-factor&tab=search&type=term' ) ) . '">' . esc_html__( 'Install Two Factor', 'doorkeeper' ) . '</a>'
			: '';
		return '<p class="dk-status is-tip">' . esc_html__( 'Recommended: a second factor at login, such as the Two Factor plugin, and for each account a strong password used nowhere else. Moving the login cuts the noise of bots; a second factor stops whoever has the password.', 'doorkeeper' ) . $install . '</p>';
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Which of the two screens: a link, not a form, and nothing changes (as with WordPress's own tabs).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$integrity = isset( $_GET['view'] ) && 'integrity' === sanitize_key( wp_unslash( $_GET['view'] ) );
		echo '<div class="wrap"><header class="dk-head"><span class="dk-logo dashicons dashicons-lock" aria-hidden="true"></span><h1>DoorKeeper</h1>'
			// On the right: File integrity from the main screen; from there, the way back to it.
			. '<a href="' . esc_url( $integrity ? self::url() : Doorkeeper_Integrity::url() ) . '" class="page-title-action dk-integrity-link">' . esc_html( $integrity ? __( '← DoorKeeper', 'doorkeeper' ) : __( 'File integrity', 'doorkeeper' ) ) . '</a></header>';
		// The tagline says what the plugin does: only on its main screen.
		if ( ! $integrity ) {
			echo '<p class="dk-tagline">' . esc_html__( 'Keeps the ways in closed: a login address of your choice, usernames that cannot be listed or guessed, the other doors checked.', 'doorkeeper' ) . '</p>';
		}
		// WordPress moves admin notices (ours and other plugins') right after this marker, not inside the header.
		echo '<hr class="wp-header-end">';
		if ( $integrity ) {
			Doorkeeper_Integrity::page();
			echo '</div>';
			return;
		}
		$s     = self::all();
		$fresh = isset( $_GET['dk_recheck'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['dk_recheck'] ) ), 'dk_recheck' );
		$found = Doorkeeper_Check::results( $fresh );

		// The notice of the save just made: stays until closed (×), as WordPress's own.
		$notice = get_transient( 'doorkeeper_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( 'doorkeeper_notice_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( 'error' === $notice[0] ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $notice[1] );
			if ( ! empty( $notice[2] ) && '' !== self::slug() ) {
				/* translators: %s: login address */
				echo ' <strong>' . wp_kses( sprintf( __( 'The login is now at %s: bookmark it and try it in a private window before you log out.', 'doorkeeper' ), '<code>' . esc_html( home_url( '/' . self::slug() ) ) . '</code>' ), [ 'code' => [] ] ) . '</strong>';
			}
			echo '</p></div>';
		}

		// One card per section, with its title inside; each option is a row, rows split by a thin line.
		$open  = static function ( string $title, string $id = '' ): void {
			echo '<div class="dk-card"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '><h2 class="dk-card-h">' . esc_html( $title ) . '</h2>';
		};
		$close = static function (): void {
			echo '</div>';
		};
		// An option: its checkbox and title, what it does, and how the site is doing without it.
		$box   = static function ( string $name, bool $on, string $title, string $desc, string $status = '', ?bool $shown = null ): void {
			// $shown: null for a normal option; for one that depends on the option above, whether that one is on.
			echo '<div class="dk-row"' . ( null === $shown ? '' : ' data-dk-needs="users"' . ( $shown ? '' : ' hidden' ) ) . '><div class="dk-card-head"><input type="checkbox" id="dk-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="1"' . ( $on ? ' checked' : '' ) . '>'
				. '<span class="dk-card-title"><label for="dk-' . esc_attr( $name ) . '">' . esc_html( $title ) . '</label></span></div>'
				. ( '' !== $desc ? '<p class="dk-desc">' . wp_kses( $desc, self::HTML ) . '</p>' : '' ) . wp_kses( $status, self::HTML ) . '</div>';
		};
		$ok    = static fn( string $t ): string => '<p class="dk-status is-ok">✓ ' . esc_html( $t ) . '</p>';
		$todo  = static fn( string $t ): string => '<p class="dk-status is-todo">✗ ' . esc_html( $t ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="doorkeeper_save">';
		wp_nonce_field( 'doorkeeper_save' );

		// ── Login ──
		$open( __( 'Login', 'doorkeeper' ) );
		// Hidden from screenshots, not a secret: a plain text field. Without JavaScript it is just a normal field;
		// with it the real value moves to a hidden input and the field shows dots until the eye or a tap shows it.
		echo '<div class="dk-row"><div class="dk-card-head"><label class="dk-card-title" for="dk-slug">' . esc_html__( 'Login address', 'doorkeeper' ) . '</label></div>';
		echo '<span class="dk-url"><code>' . esc_html( home_url( '/' ) ) . '</code><span class="dk-secret">'
			// Dots from the server, the real value in a hidden field: the address never shows, not even for the
			// instant before the script runs (a screenshot or a screen recording would catch it).
			. '<input type="hidden" name="slug" id="dk-slug-real" value="' . esc_attr( $s['slug'] ) . '">'
			// type="search": password managers skip search fields before reading anything else. Bitwarden took
			// this one for a username ("Login" in its label and heading) and now honours data-bwignore only when
			// the user opts in; filling a username here would move the login on Save. Looks the same: admin.css.
			. '<input type="search" enterkeyhint="done" id="dk-slug" value="' . esc_attr( '' === $s['slug'] ? '' : str_repeat( '•', min( strlen( $s['slug'] ), 12 ) ) ) . '" class="code" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore placeholder="' . esc_attr__( 'empty = off', 'doorkeeper' ) . '">'
			. '<button type="button" class="button dk-eye" aria-controls="dk-slug" aria-pressed="false" title="' . esc_attr__( 'Hold to show', 'doorkeeper' ) . '"><svg class="dk-eye-open" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3" fill="currentColor"/></svg><svg class="dk-eye-shut" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12zM4 4l16 16"/></svg><span class="screen-reader-text">' . esc_html__( 'Hold to show', 'doorkeeper' ) . '</span></button>'
			. '</span></span>';
		if ( '' !== $s['slug'] ) {
			// Back to WordPress's own login in one click: the field is emptied, Save does the rest.
			echo '<p class="dk-slug-reset"><button type="button" class="button-link dk-reset" data-done="' . esc_attr__( 'Save the changes to go back to wp-login.php.', 'doorkeeper' ) . '">' . esc_html__( 'Restore default (wp-login.php)', 'doorkeeper' ) . '</button></p>';
		}
		echo '<p class="dk-desc">' . esc_html__( 'The login opens only here: wp-login.php, wp-signup.php, wp-activate.php and, for visitors, wp-admin are refused. Pick a word used nowhere on the site and keep it out of menus and widgets.', 'doorkeeper' ) . '</p>';
		echo '<p class="dk-note">' . esc_html__( 'Locked out? Rename the plugin folder by FTP or with the hosting file manager.', 'doorkeeper' ) . '</p></div>';

		// Where the refused addresses send visitors.
		echo '<div class="dk-row"><div class="dk-card-head"><label class="dk-card-title" for="dk-refuse">' . esc_html__( 'Refused requests', 'doorkeeper' ) . '</label></div>';
		echo '<span class="dk-url"><code>' . esc_html( home_url( '/' ) ) . '</code><input type="text" name="refuse" id="dk-refuse" class="code dk-refuse" value="' . esc_attr( $s['refuse'] ) . '" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="' . esc_attr__( 'empty = 403', 'doorkeeper' ) . '"></span>';
		echo '<p class="dk-desc">' . esc_html__( 'Where wp-login.php, wp-signup.php, wp-activate.php and wp-admin send visitors. Empty: a 403 refusal. A page of the site (for example 404, or / for the home page): a redirect there.', 'doorkeeper' )
			. ' ' . ( is_readable( ABSPATH . '403.html' ) ? esc_html__( 'The 403 shows your 403.html page.', 'doorkeeper' ) : esc_html__( 'For a 403 page of your own, put a 403.html file in the WordPress folder.', 'doorkeeper' ) ) . '</p></div>';
		// Login links in the pages: a choice of three, with a hint from what visitors need them for.
		$need = [];
		if ( get_option( 'users_can_register' ) ) {
			$need[] = __( 'registration is open', 'doorkeeper' );
		}
		if ( get_option( 'comment_registration' ) ) {
			$need[] = __( 'comments need a login', 'doorkeeper' );
		}
		echo '<div class="dk-row"><div class="dk-card-head"><span class="dk-card-title">' . esc_html__( 'Login links in the pages', 'doorkeeper' ) . '</span></div>'
			. '<p class="dk-desc">' . esc_html__( 'The "Log in" and "Register" links WordPress prints for visitors, for example in comments, widgets or the Login/out block.', 'doorkeeper' ) . '</p><div class="dk-opts">';
		foreach ( [
			''       => [ __( 'Leave them as they are', 'doorkeeper' ), __( 'The new address is in the page, readable by anyone.', 'doorkeeper' ) ],
			'script' => [ __( 'Hidden, the address given by a script', 'doorkeeper' ), __( 'The login address is not in the page, not even encoded: the page carries only a script and the name of an AJAX action (different on each site) that asks this site for the address when the visitor first touches the page. It stops the bots that only read the HTML, not those that run scripts.', 'doorkeeper' ) ],
			'remove' => [ __( 'Removed for visitors', 'doorkeeper' ), __( 'No link and no address anywhere: you log in from your bookmark. For sites where visitors never log in.', 'doorkeeper' ) ],
		] as $value => [ $label, $note ] ) {
			echo '<label><input type="radio" name="mask" value="' . esc_attr( $value ) . '"' . checked( $s['mask'], $value, false ) . '> <span>' . esc_html( $label ) . '<small>' . esc_html( $note ) . '</small></span></label>';
		}
		echo '</div>';
		if ( $need ) {
			/* translators: %s: why visitors need to log in (registration is open, comments need a login) */
			$why = sprintf( __( 'Visitors need the link: %s.', 'doorkeeper' ), implode( ', ', $need ) );
			echo 'remove' === $s['mask']
				? '<p class="dk-status is-todo">✗ ' . esc_html( $why . ' ' . __( 'With the links removed they cannot find the login.', 'doorkeeper' ) ) . '</p>'
				: '<p class="dk-status is-tip">' . esc_html( $why . ' ' . __( 'Hidden is the choice that keeps them working.', 'doorkeeper' ) ) . '</p>';
		} else {
			echo 'remove' === $s['mask']
				? '<p class="dk-status is-ok">✓ ' . esc_html__( 'Registration is closed and comments need no login: visitors have no reason to log in.', 'doorkeeper' ) . '</p>'
				: '<p class="dk-status is-tip">' . esc_html__( 'Registration is closed and comments need no login: visitors have no reason to log in, so the links can be removed.', 'doorkeeper' ) . '</p>';
		}
		echo '</div>';
		// Failed logins: the switch, and two choices that show only while it is on.
		echo '<div class="dk-row"><div class="dk-card-head"><input type="checkbox" id="dk-limit" name="limit" value="1"' . checked( $s['limit'], true, false ) . '>'
			. '<span class="dk-card-title"><label for="dk-limit">' . esc_html__( 'Limit failed logins', 'doorkeeper' ) . '</label></span></div>'
			. '<p class="dk-desc">' . esc_html__( 'After a few wrong passwords from the same IP address, that address is blocked for the time chosen here. The count starts over 15 minutes after the first one. It covers the login form and XML-RPC, which the anti-bot check does not reach. No account is ever locked, so nobody can lock you out by trying your name.', 'doorkeeper' ) . '</p>';
		echo '<div class="dk-pair" data-dk-needs="limit"' . ( $s['limit'] ? '' : ' hidden' ) . '><label for="dk-limit-tries">' . esc_html__( 'Wrong passwords allowed', 'doorkeeper' ) . '<select id="dk-limit-tries" name="limit_tries" class="dk-select">';
		foreach ( Doorkeeper_Limit::TRIES as $n ) {
			echo '<option value="' . esc_attr( (string) $n ) . '"' . selected( Doorkeeper_Limit::tries( $s['limit_tries'] ), $n, false ) . '>' . esc_html( (string) $n ) . '</option>';
		}
		echo '</select></label><label for="dk-limit-minutes">' . esc_html__( 'Then blocked for', 'doorkeeper' ) . '<select id="dk-limit-minutes" name="limit_minutes" class="dk-select">';
		foreach ( Doorkeeper_Limit::MINUTES as $n ) {
			echo '<option value="' . esc_attr( (string) $n ) . '"' . selected( Doorkeeper_Limit::minutes( $s['limit_minutes'] ), $n, false ) . '>' . esc_html( Doorkeeper_Limit::duration( $n ) ) . '</option>';
		}
		echo '</select></label></div>';
		echo '<p class="dk-note">' . esc_html__( 'The address is kept only as an unreadable code that expires by itself.', 'doorkeeper' ) . '</p>';
		if ( Doorkeeper_Limit::behind_proxy() ) {
			echo '<p class="dk-status is-todo">✗ ' . esc_html__( 'This site is behind a proxy (such as Cloudflare) and WordPress sees the proxy\'s address: many visitors would share one count, and a bot could block them all. Ask the hosting to pass on the visitors\' real address before turning this on.', 'doorkeeper' ) . '</p>';
		}
		$limiters = Doorkeeper_Limit::others();
		if ( $limiters ) {
			/* translators: %s: names of other plugins */
			echo '<p class="dk-status is-tip">' . esc_html( sprintf( __( 'Another plugin that can limit logins is active (%s): one is enough.', 'doorkeeper' ), implode( ', ', $limiters ) ) ) . '</p>';
		}
		echo '</div>';
		// A row of its own, with the separator: it is about the accounts, not about the links above.
		echo '<div class="dk-row">' . wp_kses( self::two_factor_status(), self::HTML ) . '</div>';
		$close();

		// ── Usernames ──
		$open( __( 'Usernames', 'doorkeeper' ) );
		$checks = self::checks();
		$status = '';
		if ( $checks ) {
			$status = '<div class="dk-status is-todo"><p>✗ ' . esc_html__( 'Still showing a way in:', 'doorkeeper' ) . '</p><ul class="dk-checks">';
			foreach ( $checks as [ $u, $issues ] ) {
				$status .= '<li><a href="' . esc_url( get_edit_user_link( $u->ID ) . '#doorkeeper-account' ) . '">' . esc_html( $u->display_name ) . '</a>: ' . esc_html( implode( '; ', $issues ) ) . '</li>';
			}
			$status .= '</ul></div>';
		} else {
			$status = $ok( __( 'No login name is easy to guess and no author address shows one.', 'doorkeeper' ) );
		}
		$box( 'users', (bool) $s['users'], __( 'Usernames that cannot be listed or guessed', 'doorkeeper' ),
			esc_html__( 'For visitors: no user list from the REST API, ?author=1 is a 404, no author in oEmbed or in the sitemap. Yoast and Rank Math have their own author sitemap: turn it off there.', 'doorkeeper' )
			. '</p><p class="dk-desc">' . wp_kses( sprintf(
				/* translators: %s: name of the profile section */
				__( 'In every profile, %s lets you rename the login name (same password, posts and roles) and give the author page an address that is not the login name. Only administrators see it, in their own profile and in everyone else\'s.', 'doorkeeper' ),
				'<a href="' . esc_url( admin_url( 'profile.php#doorkeeper-account' ) ) . '">' . esc_html__( 'Login and author address', 'doorkeeper' ) . '</a>'
			), [ 'a' => [ 'href' => [] ] ] ),
			$status
		);
		$box( 'users_uniform', (bool) $s['users_uniform'], __( 'Same message for a name that exists and one that does not', 'doorkeeper' ),
			esc_html__( 'In the login and lost password forms the answer is the same whether the name exists or not, so nobody can tell which accounts exist. The messages are DoorKeeper’s own, translated only in some languages. Untick to use WordPress’s: translated in every language, but they reveal whether an account exists.', 'doorkeeper' ),
			'', (bool) $s['users']
		);
		$close();

		// ── Anti-bot check (ALTCHA) ──
		$open( __( 'Anti-bot check (ALTCHA)', 'doorkeeper' ) );
		echo '<p class="dk-intro">' . esc_html__( 'Anti-spam check that runs in the visitor’s browser and is verified by this site. Nothing is sent to third parties and nothing is stored on the visitor’s device.', 'doorkeeper' ) . '</p>';
		$others = Doorkeeper_Altcha::others();
		if ( $others ) {
			// Another CAPTCHA: the whole section folds, the choices stay saved for the day it is deactivated.
			/* translators: %s: names of the other CAPTCHA plugins */
			echo wp_kses( $todo( sprintf( __( 'Another CAPTCHA is active (%s): this section cannot be used until it is deactivated, so the forms are not checked twice. The choices made here stay saved.', 'doorkeeper' ), implode( ', ', $others ) ) ), self::HTML );
			$close();
		} else {
			// The forms: a checkbox each, with the reason when one does not apply right now (it stays as chosen).
			$na     = Doorkeeper_Altcha::unavailable();
			$absent = Doorkeeper_Altcha::absent();
			echo '<div class="dk-row"><div class="dk-card-head"><span class="dk-card-title">' . esc_html__( 'Protect', 'doorkeeper' ) . '</span></div><div class="dk-opts">';
			foreach ( [
				'altcha_comments'     => __( 'Comments', 'doorkeeper' ),
				'altcha_login'        => __( 'Login', 'doorkeeper' ),
				'altcha_register'     => __( 'Registration', 'doorkeeper' ),
				'altcha_lostpassword' => __( 'Lost password', 'doorkeeper' ),
				'altcha_bbpress'      => __( 'Forum (bbPress): new topics and replies', 'doorkeeper' ),
				'altcha_cf7'          => __( 'Contact forms (Contact Form 7)', 'doorkeeper' ),
			] as $key => $label ) {
				// A plugin that is not active has no place here; what was chosen stays saved.
				if ( in_array( $key, $absent, true ) ) {
					continue;
				}
				echo '<label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . ( $s[ $key ] ? ' checked' : '' ) . '> <span>' . esc_html( $label )
					. ( isset( $na[ $key ] ) ? '<small>' . esc_html( $na[ $key ] ) . '</small>' : '' ) . '</span></label>';
			}
			echo '</div></div>';
			$box( 'altcha_skip_logged_in', (bool) $s['altcha_skip_logged_in'], __( 'Do not ask logged-in users', 'doorkeeper' ), '' );
			echo '<div class="dk-row"><div class="dk-card-head"><label class="dk-card-title" for="dk-altcha-difficulty">' . esc_html__( 'Difficulty', 'doorkeeper' ) . '</label></div>'
				. '<select id="dk-altcha-difficulty" name="altcha_difficulty" class="dk-select">';
			foreach ( [
				// Short labels: a select is as wide as its longest option, and on a phone a long one pushes the page sideways.
				'low'    => __( 'Low', 'doorkeeper' ),
				'medium' => __( 'Medium (recommended)', 'doorkeeper' ),
				'high'   => __( 'High', 'doorkeeper' ),
			] as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $s['altcha_difficulty'], $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select><p class="dk-desc">' . esc_html__( 'Low is about 5 times faster than medium, the level altcha.org recommends; high is about 4 times slower, for sites under attack. The work is done by the visitor’s device, so old phones feel it more: a higher difficulty costs more to bots, never to the server.', 'doorkeeper' ) . '</p></div>';
			echo '<div class="dk-row"><div class="dk-card-head"><span class="dk-card-title">' . esc_html__( 'On comments and other forms, load the check', 'doorkeeper' ) . '</span></div><div class="dk-opts">';
			foreach ( [
				'focus' => __( 'When the visitor starts writing (lighter pages, recommended)', 'doorkeeper' ),
				'page'  => __( 'As soon as the page opens', 'doorkeeper' ),
			] as $value => $label ) {
				echo '<label><input type="radio" name="altcha_load" value="' . esc_attr( $value ) . '"' . checked( $s['altcha_load'], $value, false ) . '> <span>' . esc_html( $label ) . '</span></label>';
			}
			echo '</div><p class="dk-desc">' . esc_html__( 'Login, registration and lost password always load it as soon as the page opens.', 'doorkeeper' ) . '</p></div>';
			$box( 'altcha_honeypot', (bool) $s['altcha_honeypot'], __( 'Add a hidden field that only bots fill in', 'doorkeeper' ),
				esc_html__( 'A free extra check: bots that fill in every field are stopped before the proof-of-work is even verified.', 'doorkeeper' )
			);
			$box( 'altcha_hide_logo', (bool) $s['altcha_hide_logo'], __( 'Hide the ALTCHA logo and footer', 'doorkeeper' ), '' );
			$box( 'altcha_lock', (bool) $s['altcha_lock'], __( 'Disable the submit button until the check is verified', 'doorkeeper' ), '' );
			// The bundled libraries, and a real load of the widget: admin.js shows the box if the browser refuses it.
			echo '<div class="dk-row"><div class="dk-card-head"><span class="dk-card-title">' . esc_html__( 'Libraries', 'doorkeeper' ) . '</span></div><p class="dk-desc">';
			foreach ( [
				[ 'ALTCHA widget', DOORKEEPER_ALTCHA_WIDGET_VER, 'https://github.com/altcha-org/altcha/releases' ],
				[ 'altcha-lib-php', DOORKEEPER_ALTCHA_LIB_VER, 'https://github.com/altcha-org/altcha-lib-php/releases' ],
			] as [ $name, $ver, $url ] ) {
				echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $name ) . '</a> <code>' . esc_html( $ver ) . '</code><br>';
			}
			echo '</p><p class="dk-note">' . esc_html__( 'Bundled with the plugin (MIT license): loaded from this site, never from altcha.org.', 'doorkeeper' ) . '</p>';
			/* translators: %s: the Content-Type sent by the server */
			echo '<div id="dk-altcha-mime" class="dk-status is-todo" hidden><p>✗ ' . esc_html( sprintf( __( 'The browser refused to run the ALTCHA widget: the server sent it as “%s” instead of JavaScript. Until this is fixed, protected forms cannot be sent.', 'doorkeeper' ), '%TYPE%' ) ) . '</p></div></div>';
			$close();
		}

		// ── More, with the pre-analysis of the site without these options ──
		$err = isset( $found['error'] );
		// With an anchor: Check again brings back here, not to the top of the page.
		$open( __( 'More', 'doorkeeper' ), 'dk-more' );
		/* translators: %s: how long ago */
		echo '<p class="dk-intro">' . esc_html( sprintf( __( 'Under each option: what the site does without it (checked %s ago).', 'doorkeeper' ), human_time_diff( (int) $found['time'] ) ) ) . ' <a href="' . esc_url( self::url( [ 'dk_recheck' => wp_create_nonce( 'dk_recheck' ) ] ) . '#more' ) . '">' . esc_html__( 'Check again', 'doorkeeper' ) . '</a></p>';
		if ( $err && Doorkeeper_Check::playground() ) {
			echo '<p class="dk-status is-tip">' . esc_html__( 'WordPress Playground cannot ask itself for its pages. On a real site, under each option you see what is already done without it.', 'doorkeeper' ) . '</p>';
		} elseif ( $err ) {
			/* translators: %s: error */
			echo wp_kses( $todo( sprintf( __( 'The site could not ask itself for its pages (%s): use the checks at the bottom.', 'doorkeeper' ), $found['error'] ) ), self::HTML );
		}

		$st = '';
		if ( ! $err ) {
			$shown = array_keys( array_filter( (array) $found['version'] ) );
			$st    = $shown
				/* translators: %s: where the version shows (home page, feed) */
				? $todo( sprintf( __( 'Visible now in: %s.', 'doorkeeper' ), implode( ', ', array_map( fn( $w ) => 'home' === $w ? __( 'home page', 'doorkeeper' ) : __( 'feed', 'doorkeeper' ), $shown ) ) ) )
				: $ok( __( 'Already hidden by another plugin or the cache: not needed, leave it off.', 'doorkeeper' ) );
		}
		$box( 'version', (bool) $s['version'], __( 'Hide the WordPress version', 'doorkeeper' ), esc_html__( 'Out of the page head, the feeds and the ?ver= of core files. Less help to whoever looks for outdated sites; what matters is updating.', 'doorkeeper' ), $st );

		$jetpack = Doorkeeper_Fixes::jetpack();
		$rpc     = Doorkeeper_Check::xmlrpc( $found );
		if ( null === $rpc ) {
			// When the whole pre-analysis failed, the line at the top of the card already says why.
			/* translators: %s: error */
			$st = $err ? '' : $todo( sprintf( __( 'Could not be checked (%s).', 'doorkeeper' ), (string) ( $found['xmlrpc_error'] ?? '' ) ) );
		} else {
			$st = $rpc ? $todo( __( 'xmlrpc.php answers now.', 'doorkeeper' ) ) : $ok( __( 'Already blocked by the server or the hosting: not needed, leave it off.', 'doorkeeper' ) );
		}
		$box( 'xmlrpc', (bool) $s['xmlrpc'], __( 'Turn XML-RPC off', 'doorkeeper' ), esc_html__( 'xmlrpc.php answers 403. Today it is used mostly by bots trying passwords; only Jetpack and a few apps need it.', 'doorkeeper' ) . ( $jetpack ? ' <strong>' . esc_html__( 'Jetpack is active: the block is skipped.', 'doorkeeper' ) . '</strong>' : '' ), $st );

		$st = '';
		if ( ! $err ) {
			$missing = array_keys( array_filter( (array) $found['headers'], fn( $v ) => ! $v ) );
			$st      = $missing
				/* translators: %s: header names */
				? $todo( sprintf( __( 'Missing now: %s. Better on the server, where they cover images, CSS and JS too.', 'doorkeeper' ), implode( ', ', $missing ) ) )
				: $ok( __( 'Already sent by the server or the hosting: not needed, leave it off.', 'doorkeeper' ) );
			$rows = '';
			foreach ( (array) $found['headers'] as $name => $good ) {
				if ( 'X-Powered-By' === $name ) {
					$label = $good ? __( 'hidden', 'doorkeeper' ) : __( 'shown', 'doorkeeper' );
				} else {
					$label = $good ? __( 'present', 'doorkeeper' ) : __( 'missing', 'doorkeeper' );
				}
				$rows .= '<li><code>' . esc_html( $name ) . '</code>: ' . ( $good ? '✓ ' : '✗ ' ) . esc_html( $label ) . '</li>';
			}
			$st .= '<details class="dk-desc"><summary>' . esc_html__( 'Headers on the home page now', 'doorkeeper' ) . '</summary><ul>' . $rows . '</ul></details>';
		}
		$box( 'headers', (bool) $s['headers'], __( 'Security headers on pages', 'doorkeeper' ), esc_html__( 'nosniff, Referrer-Policy, Permissions-Policy, frames only from this site, HSTS on HTTPS; X-Powered-By removed. Headers already sent by PHP are kept; the policy is added next to an existing Content-Security-Policy, not over it, and only with the directives that one does not already set.', 'doorkeeper' ), $st );
		$close();

		// ── External checks ──
		$lang = str_starts_with( get_user_locale(), 'it' ) ? 'it' : 'en';
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$open( __( 'Check from outside', 'doorkeeper' ) );
		if ( Doorkeeper_Check::playground() ) {
			echo '<p class="dk-desc">' . esc_html__( 'This is WordPress Playground: the site lives in your browser, so nothing can check it from outside. On a real site, here you find an online headers check and a command for a complete one.', 'doorkeeper' ) . '</p>';
		} else {
			// With the folder, when WordPress is in one: example.com/blog is not example.com.
			$site = $host . untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
			// WebTools fetches from its own server: a local site (ddev, Local, localhost, .test…) cannot be reached.
			$local = 'local' === wp_get_environment_type()
				|| 'localhost' === $host
				|| preg_match( '/\.(test|local|localhost|lan|internal|ddev\.site|lndo\.site)$/i', $host )
				|| ( filter_var( $host, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
			if ( $local ) {
				echo '<p class="dk-desc">' . esc_html__( 'Headers only: the online check cannot reach a local site; use wp-check.sh below.', 'doorkeeper' ) . '</p>';
			} else {
				// The site's own address, as it is: here only its headers matter (the protocol is wp-check.sh's job).
				// No language in it: WebTools picks the visitor's own.
				$tool = add_query_arg( 'url', rawurlencode( home_url( '/' ) ), 'https://tools.salvatorenoschese.it/headers' );
				/* translators: %s: link to the headers check */
				echo '<p class="dk-desc">' . wp_kses( sprintf( __( 'Headers only: %s.', 'doorkeeper' ), '<a href="' . esc_url( $tool ) . '" target="_blank" rel="noopener">tools.salvatorenoschese.it/headers</a>' ), [ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ] ) . '</p>';
			}
			$repo = 'https://github.com/SalvatoreNoschese/wp-check.sh';
			/* translators: %s: link to wp-check.sh */
			echo '<p class="dk-desc">' . wp_kses( sprintf( __( 'Everything (login, usernames, headers, version, XML-RPC, exposed files), from a terminal with %s:', 'doorkeeper' ), '<a href="' . esc_url( $repo ) . '" target="_blank" rel="noopener">wp-check.sh</a>' ), [ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ] ) . '</p>';
			// Text to copy into a terminal, nothing the page loads. The address of the file is the project page plus
			// its path, in two pieces: shown and copied as one (Copy takes the text of the whole line).
			echo '<div class="dk-cmd-wrap"><pre class="dk-cmd"><code id="dk-cmd">curl -fsSLO <span>' . esc_html( $repo ) . '</span><span>' . esc_html( '/raw/main/wp-check.sh' ) . '</span> &amp;&amp; bash wp-check.sh --' . esc_html( $lang ) . ' ' . esc_html( $site ) . '</code></pre>';
			echo '<button type="button" class="button button-small dk-copy" data-done="' . esc_attr__( 'Copied', 'doorkeeper' ) . '">' . esc_html__( 'Copy', 'doorkeeper' ) . '</button></div>';
		}
		$close();

		submit_button();
		echo '</form>';
		echo '</div>';

	}
}
