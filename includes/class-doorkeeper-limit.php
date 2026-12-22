<?php
/**
 * Failed logins: after a number of wrong passwords from the same address, that address has to wait.
 *
 * Counted by address, never by account: a limit on the account would let anyone lock its owner out. It covers what
 * goes through wp_authenticate(): the login form (forms of other plugins too) and XML-RPC. Application passwords
 * on the REST API are left alone: 24 random characters cannot be guessed.
 *
 * Every try is counted before the password is checked and given back when it was not a wrong password, so many
 * requests sent at the same moment cannot all slip in before the first one is counted. A right password gives back
 * its own try only, not the ones before: otherwise whoever has an account could log in now and then to start over.
 *
 * Nothing readable is stored: the address becomes a keyed hash, in transients that expire by themselves.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Limit on failed logins.
 */
final class Doorkeeper_Limit {

	/** The choices of the settings page: wrong passwords, and minutes of block. */
	const TRIES   = [ 3, 5, 10, 20 ];
	const MINUTES = [ 5, 15, 30, 60, 1440 ];

	/** Wrong passwords are added up over this time. */
	const WINDOW = 15 * MINUTE_IN_SECONDS;

	/** What WordPress answers to a wrong name or password, and DoorKeeper's own version of it. */
	const WRONG = [ 'invalid_username', 'invalid_email', 'incorrect_password', 'authentication_failed', 'doorkeeper_invalid_login' ];

	/** WordPress's own password checks, skipped for a blocked address: no work for the server. */
	const CHECKS = [ 'wp_authenticate_username_password', 'wp_authenticate_email_password', 'wp_authenticate_application_password' ];

	/** Other plugins that limit the logins, by folder. Both can work together: the settings page only says so. */
	const OTHERS = [
		'limit-login-attempts-reloaded' => 'Limit Login Attempts Reloaded',
		'limit-login-attempts'          => 'Limit Login Attempts',
		'wps-limit-login'               => 'WPS Limit Login',
		'login-lockdown'                => 'Login Lockdown',
		'loginizer'                     => 'Loginizer',
		'wordfence'                     => 'Wordfence Security',
	];

	/** This login: '' not counted, 'open' counted and allowed, 'blocked'. */
	private static string $state = '';

	/** WordPress's checks taken out for a blocked try, put back right after it. */
	private static array $skipped = [];

	public static function init(): void {
		if ( ! Doorkeeper_Settings::get( 'limit' ) ) {
			return;
		}
		add_filter( 'authenticate', [ __CLASS__, 'before' ], 1, 3 );
		add_filter( 'authenticate', [ __CLASS__, 'after' ], PHP_INT_MAX );
	}

	/** One of the choices, or the default when unknown. */
	public static function tries( $value ): int {
		return in_array( (int) $value, self::TRIES, true ) ? (int) $value : (int) Doorkeeper_Settings::DEFAULTS['limit_tries'];
	}

	/** One of the choices, or the default when unknown. */
	public static function minutes( $value ): int {
		return in_array( (int) $value, self::MINUTES, true ) ? (int) $value : (int) Doorkeeper_Settings::DEFAULTS['limit_minutes'];
	}

	/** "15 minutes", "1 hour", "24 hours". */
	public static function duration( int $minutes ): string {
		if ( $minutes >= 60 ) {
			$h = (int) ceil( $minutes / 60 );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $h, 'doorkeeper' ), $h );
		}
		/* translators: %d: number of minutes */
		return sprintf( _n( '%d minute', '%d minutes', $minutes, 'doorkeeper' ), $minutes );
	}

	/** Other plugins active on this site that limit the logins, by name. */
	public static function others(): array {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		return array_intersect_key( self::OTHERS, array_flip( array_map( static fn( $f ) => dirname( (string) $f ), $active ) ) );
	}

	/** The address the server sees. Headers sent by the visitor (X-Forwarded-For) are not used: anyone can write them. */
	private static function server_ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? (string) filter_var( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), FILTER_VALIDATE_IP ) : '';
	}

	/**
	 * True when this request came through a proxy and WordPress sees the proxy's address, not the visitor's: all
	 * visitors would then share one count. Only for the notice of the settings page.
	 */
	public static function behind_proxy(): bool {
		$seen = self::server_ip();
		$real = [];
		foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ] as $h ) {
			if ( ! empty( $_SERVER[ $h ] ) ) {
				$real = array_merge( $real, array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $h ] ) ) ) ) );
			}
		}
		return '' !== $seen && $real && ! in_array( $seen, $real, true ) && ! has_filter( 'doorkeeper_client_ip' );
	}

	/** Name of this visitor's counter, '' when there is no address (WP-CLI). */
	private static function key(): string {
		/**
		 * The visitor's address. For sites behind a proxy that does not pass it on: return it from the proxy's own
		 * header, only if visitors cannot reach the server without going through the proxy.
		 *
		 * @param string $ip The address the server sees.
		 */
		$ip  = (string) apply_filters( 'doorkeeper_client_ip', self::server_ip() );
		$bin = filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
		if ( false === $bin ) {
			return '';
		}
		if ( 16 === strlen( $bin ) ) {
			// IPv4 written as IPv6 counts as IPv4; for IPv6 the /64 network counts, one connection has all of it.
			$bin = str_starts_with( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ? substr( $bin, 12 ) : substr( $bin, 0, 8 );
		}
		return 'doorkeeper_limit_' . substr( hash_hmac( 'sha256', $bin, wp_salt( 'auth' ) ), 0, 40 );
	}

	/** Before the password is checked: the try is counted, or refused. */
	public static function before( $user, $username = '', $password = '' ) {
		self::$state = '';
		$key         = '' !== (string) $username && '' !== (string) $password ? self::key() : '';
		if ( '' === $key ) {
			return $user;
		}
		if ( self::left( $key ) > 0 || self::add( $key, 1 ) > self::tries( Doorkeeper_Settings::get( 'limit_tries' ) ) ) {
			self::$state = 'blocked';
			foreach ( self::CHECKS as $check ) {
				if ( remove_filter( 'authenticate', $check, 20 ) ) {
					self::$skipped[] = $check;
				}
			}
			return $user;
		}
		self::$state = 'open';
		return $user;
	}

	/** After every other check: the block, or the outcome of the try. */
	public static function after( $user ) {
		$state       = self::$state;
		self::$state = '';
		if ( '' === $state ) {
			return $user;
		}
		$key = self::key();
		if ( 'blocked' === $state ) {
			foreach ( self::$skipped as $check ) {
				add_filter( 'authenticate', $check, 20, 3 );
			}
			self::$skipped = [];
			$left = max( 1, (int) ceil( self::left( $key ) / MINUTE_IN_SECONDS ) );
			return new WP_Error(
				'doorkeeper_limit',
				'<strong>' . esc_html__( 'Error', 'doorkeeper' ) . '</strong>: ' . esc_html(
					sprintf(
						/* translators: %s: how long to wait, for example "15 minutes" */
						__( 'Too many failed logins. Try again in %s.', 'doorkeeper' ),
						self::duration( $left )
					)
				)
			);
		}
		// null: nobody recognised the name, which WordPress then turns into "authentication_failed".
		if ( null !== $user && ! ( is_wp_error( $user ) && array_intersect( self::WRONG, $user->get_error_codes() ) ) ) {
			self::add( $key, -1 ); // Logged in, or stopped by something else (e.g. the anti-bot check): not a wrong password.
			return $user;
		}
		if ( self::count( $key ) >= self::tries( Doorkeeper_Settings::get( 'limit_tries' ) ) ) {
			self::block( $key );
		}
		return $user;
	}

	/* ------------------------------------------------------------------
	 * Counter and block
	 * ---------------------------------------------------------------- */

	/** Seconds left of the block, 0 when there is none. */
	private static function left( string $key ): int {
		return max( 0, (int) get_transient( $key . '_b' ) - time() );
	}

	/** Starts the block. The count goes with it: once the block ends, it starts from zero. */
	private static function block( string $key ): void {
		$ttl = self::minutes( Doorkeeper_Settings::get( 'limit_minutes' ) ) * MINUTE_IN_SECONDS;
		set_transient( $key . '_b', time() + $ttl, $ttl );
		self::clear( $key );
	}

	private static function clear( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, 'doorkeeper_limit' );
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", '_transient_' . $key, '_transient_timeout_' . $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** The count now, read from where add() writes it. */
	private static function count( string $key ): int {
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, 'doorkeeper_limit', true );
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Adds to the count and returns it. Atomic: tries sent at the same moment are all counted, which reading and
	 * writing a transient would not do. Written as a transient, so WordPress's daily cleanup removes the old ones.
	 */
	private static function add( string $key, int $n ): int {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'doorkeeper_limit', self::WINDOW );
			return (int) ( $n > 0 ? wp_cache_incr( $key, $n, 'doorkeeper_limit' ) : wp_cache_decr( $key, -$n, 'doorkeeper_limit' ) );
		}
		global $wpdb;
		if ( $n < 0 && self::count( $key ) < 1 ) {
			return 0; // Expired or cleared meanwhile: nothing to give back.
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- an atomic counter, which the options API cannot do.
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_timeout_' . $key ) );
		if ( null !== $until && (int) $until < time() ) {
			self::clear( $key );
		}
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", '_transient_timeout_' . $key, (string) ( time() + self::WINDOW ) ) );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", '_transient_' . $key ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s", $n, '_transient_' . $key ) );
		// phpcs:enable
		return self::count( $key );
	}
}
