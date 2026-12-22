<?php
/**
 * Usernames: nothing lists them to visitors, and each profile can change its login name and author address.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Usernames.
 */
final class Doorkeeper_Users {

	const SLUG  = 'doorkeeper_slug';
	const LOGIN = 'doorkeeper_login';

	/** A rename checked in the form, applied once WordPress has saved the profile: [ user ID, new login ]. */
	private static ?array $rename = null;

	public static function init(): void {
		if ( Doorkeeper_Settings::get( 'users' ) ) {
			add_filter( 'rest_endpoints', [ __CLASS__, 'rest' ] );
			add_filter( 'request', [ __CLASS__, 'author_query' ] );
			add_filter( 'oembed_response_data', [ __CLASS__, 'oembed' ] );
			add_filter( 'wp_sitemaps_add_provider', [ __CLASS__, 'sitemap' ], 10, 2 );
			// The login form and lost password form answer the same whether the username exists or not, unless
			// WordPress's own messages (translated everywhere) are preferred.
			if ( Doorkeeper_Settings::get( 'users_uniform' ) ) {
				add_filter( 'authenticate', [ __CLASS__, 'login_time' ], 25, 3 );
				add_filter( 'authenticate', [ __CLASS__, 'login_error' ], 99 );
				// After the anti-bot check (registered later, on plugins_loaded, at 10): its error must already be
				// there, or a name with no account would get "check your email" and a real one the anti-bot error.
				add_action( 'lostpassword_post', [ __CLASS__, 'lostpassword' ], 20, 2 );
				add_filter( 'wp_login_errors', [ __CLASS__, 'checkemail' ] );
			}
		}
		// The profile tools are there whatever the switches: an obvious login name is a problem anyway.
		add_action( 'show_user_profile', [ __CLASS__, 'fields' ] );
		add_action( 'edit_user_profile', [ __CLASS__, 'fields' ] );
		add_action( 'user_profile_update_errors', [ __CLASS__, 'check' ], 10, 3 );
		add_action( 'profile_update', [ __CLASS__, 'apply_rename' ], PHP_INT_MAX );
		add_filter( 'login_message', [ __CLASS__, 'login_message' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
	}

	/**
	 * On Profile and Edit user: the script that brings the two fields into WordPress's own "Name" section,
	 * as a "Change" link next to the username. Without it the fields stay in their section below.
	 */
	public static function assets( string $hook ): void {
		if ( ! in_array( $hook, [ 'profile.php', 'user-edit.php' ], true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$file = dirname( DOORKEEPER_FILE ) . '/assets/profile.js';
		wp_enqueue_script( 'doorkeeper-profile', plugin_dir_url( DOORKEEPER_FILE ) . 'assets/profile.js', [], DOORKEEPER_VERSION . '.' . filemtime( $file ), true );
		wp_localize_script(
			'doorkeeper-profile',
			'doorkeeperProfile',
			[
				'change' => __( 'Change', 'doorkeeper' ),
				'cancel' => __( 'Cancel', 'doorkeeper' ),
				// The same rules check() applies on save, said while typing; the server checks again anyway
				// (and alone knows whether another user already has the name).
				'weak'   => Doorkeeper_Settings::WEAK_LOGINS,
				'msg'    => [
					'chars'     => __( 'only letters, digits, spaces and _ . - @ are allowed.', 'doorkeeper' ),
					'long'      => __( '60 characters at most.', 'doorkeeper' ),
					'guess'     => __( 'too easy to guess: bots try it first.', 'doorkeeper' ),
					'empty'     => __( 'it cannot be empty.', 'doorkeeper' ),
					'slugLong'  => __( '50 characters at most.', 'doorkeeper' ),
					'slugLogin' => __( 'it is the login name, pick another one.', 'doorkeeper' ),
				],
			]
		);
	}

	/** REST API: the users routes do not exist for visitors who are not logged in. */
	public static function rest( $endpoints ) {
		if ( is_user_logged_in() || ! is_array( $endpoints ) ) {
			return $endpoints;
		}
		foreach ( array_keys( $endpoints ) as $route ) {
			if ( str_starts_with( $route, '/wp/v2/users' ) ) {
				unset( $endpoints[ $route ] );
			}
		}
		return $endpoints;
	}

	/**
	 * ?author=N: a 404 page instead of the redirect to /author/slug/. Only "author" counts: /author/slug/
	 * sets author_name alone, so author pages are never touched. A condition on author_name let
	 * ?author=1&author_name= through (WordPress ignored the empty name and redirected to the author page).
	 */
	public static function author_query( $vars ) {
		if ( ! is_admin() && ! empty( $vars['author'] ) && ! is_user_logged_in() ) {
			return [ 'error' => '404' ];
		}
		return $vars;
	}

	/** oEmbed (what other sites read to embed a post): no author name, no author address. */
	public static function oembed( $data ) {
		if ( is_array( $data ) ) {
			unset( $data['author_name'], $data['author_url'] );
		}
		return $data;
	}

	/** WordPress's own sitemap: no list of authors. */
	public static function sitemap( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	}

	/**
	 * Wrong username, wrong email and wrong password get one and the same error: WordPress's own messages tell
	 * "unknown username" from "wrong password for this username", which shows who has an account. Empty fields
	 * keep their own errors (they say nothing about accounts).
	 */
	public static function login_error( $user ) {
		if ( is_wp_error( $user ) && array_intersect( [ 'invalid_username', 'invalid_email', 'incorrect_password' ], $user->get_error_codes() ) ) {
			return new WP_Error(
				'doorkeeper_invalid_login',
				sprintf(
					/* translators: %s: link to the lost password page */
					__( '<strong>Error:</strong> The login details are not valid. %s', 'doorkeeper' ),
					'<a href="' . esc_url( wp_lostpassword_url() ) . '">' . esc_html__( 'Lost your password?', 'doorkeeper' ) . '</a>'
				)
			);
		}
		return $user;
	}

	/**
	 * The same time too: for a name that does not exist WordPress has no password to check and answers sooner, which
	 * gives the account away whatever the message says. Here the password typed is hashed once, the same work as a
	 * check. Right after WordPress's own checks (20), before the anti-bot one (30) replaces their errors.
	 */
	public static function login_time( $user, $username = '', $password = '' ) {
		if ( is_wp_error( $user ) && '' !== (string) $password && array_intersect( [ 'invalid_username', 'invalid_email' ], $user->get_error_codes() ) ) {
			wp_hash_password( (string) $password );
		}
		return $user;
	}

	/**
	 * Lost password for a name or email nobody has: the same "check your email" page as for a real account,
	 * instead of "there is no account with that username or email address". No email is sent.
	 * Runs before WordPress would add that error (for an email it has already added its own, which this replaces),
	 * and only when nothing else is wrong (empty field, errors of other plugins).
	 *
	 * @param WP_Error      $errors    Errors so far.
	 * @param WP_User|false $user_data The user found, or false.
	 */
	public static function lostpassword( $errors, $user_data ): void {
		if ( $user_data || ! $errors instanceof WP_Error ) {
			return;
		}
		// For an email WordPress has already said "no account" (invalid_email): that line goes in every case, or it
		// would show next to any other error (the anti-bot one) and give the account away.
		$errors->remove( 'invalid_email' );
		// Anything else wrong (an empty field, the anti-bot check, other plugins) is shown as it is, the same for
		// every name. Nothing wrong: the same "check your email" page as for an account that exists.
		if ( $errors->has_errors() ) {
			return;
		}
		// Same destination WordPress uses for an account that exists (wp-login.php?checkemail=confirm).
		// wp-login.php has no nonce (WordPress's own form neither); wp_safe_redirect() keeps the destination on this site.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$to = ! empty( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : add_query_arg( 'checkemail', 'confirm', wp_login_url() );
		// phpcs:enable
		wp_safe_redirect( $to );
		exit;
	}

	/**
	 * The page both cases land on after "lost password" (an account that exists or not) says what is true for both:
	 * the email is sent only if the account exists. WordPress's own text promises an email in every case.
	 *
	 * @param WP_Error $errors Messages and errors of the login page.
	 */
	public static function checkemail( $errors ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which message to show.
		$what = isset( $_GET['checkemail'] ) ? sanitize_key( wp_unslash( $_GET['checkemail'] ) ) : '';
		if ( 'confirm' === $what && $errors instanceof WP_Error && $errors->get_error_message( 'confirm' ) ) {
			$errors->remove( 'confirm' );
			$errors->add(
				'confirm',
				sprintf(
					/* translators: %s: link to the login page */
					__( 'If an account exists with that username or email address, you will receive an email with a link to reset your password. Then visit the <a href="%s">login page</a>.', 'doorkeeper' ),
					esc_url( wp_login_url() )
				),
				'message'
			);
		}
		return $errors;
	}

	/** "Login and author address" in Profile and Edit user, for whoever can manage options. */
	public static function fields( $user ): void {
		if ( ! current_user_can( 'manage_options' ) || ! $user instanceof WP_User ) {
			return;
		}
		$weak = in_array( strtolower( $user->user_login ), Doorkeeper_Settings::WEAK_LOGINS, true );
		$same = $user->user_nicename === sanitize_title( $user->user_login );
		echo '<h2 id="doorkeeper-account">' . esc_html__( 'Login and author address', 'doorkeeper' ) . '</h2><table class="form-table doorkeeper-account" role="presentation">';

		echo '<tr class="doorkeeper-login-row"><th><label for="' . esc_attr( self::LOGIN ) . '">' . esc_html__( 'New login name', 'doorkeeper' ) . '</label></th><td>';
		echo '<input type="text" name="' . esc_attr( self::LOGIN ) . '" id="' . esc_attr( self::LOGIN ) . '" value="" class="regular-text" autocomplete="off" spellcheck="false" maxlength="60" placeholder="' . esc_attr( $user->user_login ) . '">';
		/* translators: %s: DoorKeeper, linked to its settings */
		echo '<p class="description">' . wp_kses( sprintf( __( 'Empty = unchanged. %s renames it in place, with the same password, posts and roles. The user is logged out everywhere and logs in again with the new name; one-click logins (hosting panels, magic links) may stop working. Make sure the password is known first.', 'doorkeeper' ), '<a href="' . esc_url( Doorkeeper_Settings::url() ) . '">DoorKeeper</a>' ), [ 'a' => [ 'href' => true ] ] ) . '</p>';
		if ( $weak ) {
			echo '<p class="description doorkeeper-weak" style="color:#b32d2e"><strong>' . esc_html__( 'Bots try this login name first: use Change to pick one that is harder to guess.', 'doorkeeper' ) . '</strong></p>';
		}
		echo '</td></tr>';

		echo '<tr class="doorkeeper-slug-row"><th><label for="' . esc_attr( self::SLUG ) . '">' . esc_html__( 'Author address', 'doorkeeper' ) . '</label></th><td>';
		echo '<input type="text" name="' . esc_attr( self::SLUG ) . '" id="' . esc_attr( self::SLUG ) . '" value="' . esc_attr( $user->user_nicename ) . '" class="regular-text" autocomplete="off" spellcheck="false" maxlength="50">';
		/* translators: %s: author page address */
		echo '<p class="description">' . wp_kses( sprintf( __( 'Now %s. It also shows in the CSS class of the comments this user writes. Lowercase letters, digits and hyphens; the login name does not change, the old address becomes a 404.', 'doorkeeper' ), '<code>' . esc_html( get_author_posts_url( $user->ID ) ) . '</code>' ), [ 'code' => [] ] ) . ' (<a href="' . esc_url( Doorkeeper_Settings::url() ) . '">DoorKeeper</a>)</p>'; // Who adds this field, once.
		if ( $same ) {
			echo '<p class="description" style="color:#b32d2e"><strong>' . esc_html__( 'This is the login name: whoever opens the author page learns the name to log in with. Write a different one and update the profile.', 'doorkeeper' ) . '</strong></p>';
		}
		echo '</td></tr></table>';
	}

	/**
	 * Checked with the rest of the form, before WordPress saves: an error keeps everything as it was.
	 * The author address goes into the user WordPress is about to save; the login, which WordPress cannot
	 * change, is applied right after the save (apply_rename()).
	 */
	public static function check( $errors, $update, $user ): void {
		if ( ! $update || empty( $user->ID ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// WordPress has already checked this nonce for the profile form; checked again before reading our fields.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'update-user_' . (int) $user->ID ) ) {
			return;
		}
		$old = get_userdata( (int) $user->ID );
		if ( ! $old ) {
			return;
		}
		$login = $old->user_login;

		// Login name.
		$typed = isset( $_POST[ self::LOGIN ] ) && is_string( $_POST[ self::LOGIN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::LOGIN ] ) ) : '';
		if ( '' !== $typed && $typed !== $login ) {
			$new = sanitize_user( $typed, true );
			if ( $new !== $typed ) {
				$errors->add( self::LOGIN, '<strong>' . esc_html__( 'New login name', 'doorkeeper' ) . '</strong>: ' . esc_html__( 'only letters, digits, spaces and _ . - @ are allowed.', 'doorkeeper' ) );
			} elseif ( strlen( $new ) > 60 ) {
				$errors->add( self::LOGIN, '<strong>' . esc_html__( 'New login name', 'doorkeeper' ) . '</strong>: ' . esc_html__( '60 characters at most.', 'doorkeeper' ) );
			} elseif ( in_array( strtolower( $new ), Doorkeeper_Settings::WEAK_LOGINS, true ) ) {
				$errors->add( self::LOGIN, '<strong>' . esc_html__( 'New login name', 'doorkeeper' ) . '</strong>: ' . esc_html__( 'too easy to guess: bots try it first.', 'doorkeeper' ) );
			} elseif ( in_array( strtolower( $new ), array_map( 'strtolower', (array) apply_filters( 'illegal_user_logins', [] ) ), true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own filter.
				// The names this site does not allow, as WordPress itself refuses them on registration.
				$errors->add( self::LOGIN, '<strong>' . esc_html__( 'New login name', 'doorkeeper' ) . '</strong>: ' . esc_html__( 'this site does not allow it.', 'doorkeeper' ) );
			} elseif ( self::taken( $new, (int) $user->ID ) ) {
				$errors->add( self::LOGIN, '<strong>' . esc_html__( 'New login name', 'doorkeeper' ) . '</strong>: ' . esc_html__( 'another user already has it.', 'doorkeeper' ) );
			} else {
				self::$rename = [ (int) $user->ID, $new ];
				$login        = $new;
			}
		}

		// Author address.
		if ( isset( $_POST[ self::SLUG ] ) && is_string( $_POST[ self::SLUG ] ) ) {
			$slug = sanitize_title( wp_unslash( $_POST[ self::SLUG ] ) );
			if ( $slug !== $old->user_nicename ) {
				$other = get_user_by( 'slug', $slug );
				$label = '<strong>' . esc_html__( 'Author address', 'doorkeeper' ) . '</strong>: ';
				if ( '' === $slug ) {
					$errors->add( self::SLUG, $label . esc_html__( 'it cannot be empty.', 'doorkeeper' ) );
				} elseif ( mb_strlen( $slug ) > 50 ) {
					$errors->add( self::SLUG, $label . esc_html__( '50 characters at most.', 'doorkeeper' ) );
				} elseif ( $slug === sanitize_title( $login ) ) {
					$errors->add( self::SLUG, $label . esc_html__( 'it is the login name, pick another one.', 'doorkeeper' ) );
				} elseif ( $other && (int) $other->ID !== (int) $user->ID ) {
					$errors->add( self::SLUG, $label . esc_html__( 'another user already has it.', 'doorkeeper' ) );
				} else {
					$user->user_nicename = $slug;
				}
			}
		}
		if ( $errors->has_errors() ) {
			self::$rename = null; // Nothing is saved: the rename waits too.
		}
	}

	/**
	 * Whether a login name belongs to someone else: as a login (compared as the database does, so "Anna" and "anna"
	 * are the same name) or as another user's email address, which also logs in. The user being renamed does not count.
	 */
	private static function taken( string $name, int $id ): bool {
		$login = (int) username_exists( $name );
		$email = (int) email_exists( $name );
		return ( $login && $login !== $id ) || ( $email && $email !== $id );
	}

	/** The login rename, once the profile is saved. Its sessions end; renaming yourself leads to the login. */
	public static function apply_rename( $user_id ): void {
		if ( null === self::$rename || (int) $user_id !== self::$rename[0] ) {
			return;
		}
		global $wpdb;
		[ $id, $new ] = self::$rename;
		self::$rename = null;
		// Checked again right before the write: the database has no unique key on user_login, so two renames (or a
		// registration) a moment apart must not end with two users of the same name.
		if ( self::taken( $new, $id ) ) {
			return;
		}
		// WordPress has no function that changes user_login (wp_update_user() leaves it alone): the one direct
		// write, with the user's cache cleared right after.
		if ( false === $wpdb->update( $wpdb->users, [ 'user_login' => $new ], [ 'ID' => $id ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		clean_user_cache( $id );
		WP_Session_Tokens::get_instance( $id )->destroy_all();
		if ( get_current_user_id() === $id ) {
			wp_clear_auth_cookie();
			wp_safe_redirect( add_query_arg( 'dk_renamed', '1', wp_login_url() ) );
			exit;
		}
	}

	public static function login_message( $message ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a message.
		if ( isset( $_GET['dk_renamed'] ) ) {
			$message .= '<p class="message">' . esc_html__( 'Login name changed: log in with the new name and the same password.', 'doorkeeper' ) . '</p>';
		}
		return $message;
	}
}
