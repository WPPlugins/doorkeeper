<?php
/**
 * Site Health tests: the same checks as the settings page, in Tools → Site Health.
 *
 * WordPress runs them on its own about once a week and shows the count in the Dashboard's
 * "Site Health Status" box. Nothing goes red: what is missing is a recommendation. The checks
 * of the site itself reuse the pre-analysis, which is redone at most once a day.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * Site Health.
 */
final class Doorkeeper_Health {

	public static function init(): void {
		add_filter( 'site_status_tests', [ __CLASS__, 'tests' ] );
	}

	public static function tests( array $tests ): array {
		foreach ( [ 'login', 'users', 'version', 'xmlrpc', 'headers' ] as $t ) {
			$tests['direct'][ 'doorkeeper_' . $t ] = [
				'label' => 'DoorKeeper',
				'test'  => [ __CLASS__, 'test_' . $t ],
			];
		}
		return $tests;
	}

	/** One Site Health result. */
	private static function result( string $test, bool $good, string $label, string $desc ): array {
		return [
			'label'       => $label,
			'status'      => $good ? 'good' : 'recommended',
			'badge'       => [ 'label' => __( 'Security', 'doorkeeper' ), 'color' => 'blue' ],
			'description' => '<p>' . $desc . '</p>',
			'actions'     => '<p><a href="' . esc_url( Doorkeeper_Settings::url() ) . '">' . esc_html__( 'DoorKeeper settings', 'doorkeeper' ) . '</a></p>',
			'test'        => 'doorkeeper_' . $test,
		];
	}

	/** The pre-analysis could not read the home page: say so instead of guessing. */
	private static function unknown( string $test, string $label, string $error ): array {
		/* translators: %s: error */
		return self::result( $test, false, $label, esc_html( sprintf( __( 'The site could not ask itself for its pages (%s), so this was not checked. Try again later or check from outside with wp-check.sh.', 'doorkeeper' ), $error ) ) );
	}

	public static function test_login(): array {
		return '' !== Doorkeeper_Settings::slug()
			? self::result( 'login', true, __( 'The login is at a hidden address', 'doorkeeper' ), esc_html__( 'wp-login.php is refused; the login opens only at the address chosen in the settings.', 'doorkeeper' ) )
			: self::result( 'login', false, __( 'The login is still at wp-login.php', 'doorkeeper' ), esc_html__( 'Bots try passwords on wp-login.php all day. A login address of your choice keeps them out before they start.', 'doorkeeper' ) );
	}

	public static function test_users(): array {
		if ( ! Doorkeeper_Settings::get( 'users' ) ) {
			return self::result( 'users', false, __( 'Usernames can be listed', 'doorkeeper' ), esc_html__( 'The REST API, ?author=1, oEmbed and the sitemap give out the usernames: half of what a bot needs to try a password.', 'doorkeeper' ) );
		}
		$n = count( Doorkeeper_Settings::checks() );
		return $n
			? self::result( 'users', false, __( 'Some login names are easy to find', 'doorkeeper' ), esc_html( sprintf(
				/* translators: %d: number of users */
				_n( '%d user has a login name every bot tries first, or an author address that shows it.', '%d users have a login name every bot tries first, or an author address that shows it.', $n, 'doorkeeper' ),
				$n
			) ) )
			: self::result( 'users', true, __( 'Usernames cannot be listed or guessed', 'doorkeeper' ), esc_html__( 'No user list for visitors, and no login name is easy to guess or shown in an author address.', 'doorkeeper' ) );
	}

	public static function test_version(): array {
		$label = __( 'WordPress version hidden', 'doorkeeper' );
		if ( Doorkeeper_Settings::get( 'version' ) ) {
			return self::result( 'version', true, $label, esc_html__( 'Hidden by DoorKeeper.', 'doorkeeper' ) );
		}
		$found = Doorkeeper_Check::results();
		if ( isset( $found['error'] ) ) {
			return self::unknown( 'version', __( 'WordPress version not checked', 'doorkeeper' ), $found['error'] );
		}
		return array_filter( (array) $found['version'] )
			? self::result( 'version', false, __( 'The WordPress version is visible', 'doorkeeper' ), esc_html__( 'The page head or the feed shows it. It helps whoever looks for outdated sites; hide it from the settings, or with the plugin or cache that used to.', 'doorkeeper' ) )
			: self::result( 'version', true, $label, esc_html__( 'Already hidden by another plugin or the cache.', 'doorkeeper' ) );
	}

	public static function test_xmlrpc(): array {
		$label = __( 'XML-RPC is off', 'doorkeeper' );
		if ( Doorkeeper_Settings::get( 'xmlrpc' ) && ! Doorkeeper_Fixes::jetpack() ) {
			return self::result( 'xmlrpc', true, $label, esc_html__( 'Blocked by DoorKeeper.', 'doorkeeper' ) );
		}
		$found = Doorkeeper_Check::results();
		$open  = Doorkeeper_Check::xmlrpc( $found );
		if ( null === $open ) {
			return self::unknown( 'xmlrpc', __( 'XML-RPC not checked', 'doorkeeper' ), (string) ( $found['error'] ?? $found['xmlrpc_error'] ?? '' ) );
		}
		return $open
			? self::result( 'xmlrpc', false, __( 'XML-RPC answers', 'doorkeeper' ), esc_html__( 'xmlrpc.php is used mostly by bots trying passwords. If no app needs it, turn it off in the settings or on the server.', 'doorkeeper' ) )
			: self::result( 'xmlrpc', true, $label, esc_html__( 'Already blocked by the server or the hosting.', 'doorkeeper' ) );
	}

	public static function test_headers(): array {
		$label = __( 'Security headers are sent', 'doorkeeper' );
		if ( Doorkeeper_Settings::get( 'headers' ) ) {
			return self::result( 'headers', true, $label, esc_html__( 'Added by DoorKeeper.', 'doorkeeper' ) );
		}
		$found = Doorkeeper_Check::results();
		if ( isset( $found['error'] ) ) {
			return self::unknown( 'headers', __( 'Security headers not checked', 'doorkeeper' ), $found['error'] );
		}
		$missing = array_keys( array_filter( (array) $found['headers'], fn( $v ) => ! $v ) );
		return $missing
			/* translators: %s: header names */
			? self::result( 'headers', false, __( 'Some security headers are missing', 'doorkeeper' ), esc_html( sprintf( __( 'Missing: %s. Better on the server, where they cover images, CSS and JS too; or turn them on in the settings.', 'doorkeeper' ), implode( ', ', $missing ) ) ) )
			: self::result( 'headers', true, $label, esc_html__( 'Already sent by the server or the hosting.', 'doorkeeper' ) );
	}
}
