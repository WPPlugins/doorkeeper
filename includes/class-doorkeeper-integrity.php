<?php
/**
 * File integrity: the files of WordPress and of the plugins from WordPress.org, compared with the
 * official checksums of their version. Reports files changed, missing, or that should not be there;
 * changes nothing. Themes, mu-plugins and plugins from elsewhere have no official checksums.
 *
 * @package DoorKeeper
 */

defined( 'ABSPATH' ) || exit;

/**
 * File integrity.
 */
final class Doorkeeper_Integrity {

	/** Last result, kept until the next check: the page and Site Health read it without redoing the work. */
	const RESULT = 'doorkeeper_integrity';

	/** Names PHP and WordPress give their error logs. */
	const LOGS = [ 'error_log', 'php_errorlog', 'php_error.log', 'php_errors.log', 'error.log', 'debug.log' ];

	/** Files listed per group: past this, a count. */
	const SHOWN = 50;

	public static function init(): void {
		add_action( 'admin_post_doorkeeper_integrity', [ __CLASS__, 'run_now' ] );
		add_filter( 'site_status_tests', [ __CLASS__, 'tests' ] );
		add_action( 'wp_ajax_health-check-doorkeeper-integrity', [ __CLASS__, 'ajax_health' ] );
		add_action( 'wp_ajax_doorkeeper_log_view', [ __CLASS__, 'ajax_log_view' ] );
	}

	public static function url(): string {
		return add_query_arg( 'view', 'integrity', Doorkeeper_Settings::url() );
	}

	/* ------------------------------------------------------------------
	 * Checks
	 * ---------------------------------------------------------------- */

	/** The last result of a check the administrator ran, or null. Never contacts anything. */
	public static function cached(): ?array {
		$r = get_option( self::RESULT );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * Runs the check and saves the result. This is the only place that contacts wordpress.org, and it is
	 * reached only from run_now(), after the administrator has ticked the consent box.
	 */
	private static function run(): array {
		$r = [
			'time'    => time(),
			'core'    => self::core(),
			'plugins' => self::plugins(),
			'logs'    => self::logs(),
		];
		update_option( self::RESULT, $r, false );
		return $r;
	}

	/** What the administrator agrees to by ticking the box: shown next to every button that runs the check. */
	private static function consent_text(): string {
		return __( 'I agree to send to wordpress.org the version and language of WordPress, the folder name and version of each installed plugin, and this site\'s address, to compare the files with the official checksums.', 'doorkeeper' );
	}

	private static function md5( string $path ): string {
		return is_readable( $path ) ? (string) md5_file( $path ) : '';
	}

	/** The WordPress checksums of the check running now: plugins() uses them for the plugins shipped as one file. */
	private static array $core_sums = [];

	/** WordPress itself: wp-admin, wp-includes and the files at the top of the WordPress folder. */
	private static function core(): array {
		if ( ! function_exists( 'get_core_checksums' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		global $wp_local_package;
		$version = get_bloginfo( 'version' );
		// The package WordPress was installed from, not the language chosen later: an Italian package has its
		// own readme.html, licenza.html, wp-config-sample.php and version.php. As WordPress's own updates do.
		$package = isset( $wp_local_package ) && is_string( $wp_local_package ) ? $wp_local_package : 'en_US';
		$sums    = get_core_checksums( $version, $package );
		if ( ! is_array( $sums ) && 'en_US' !== $package ) {
			$package = 'en_US';
			$sums    = get_core_checksums( $version, $package );
		}
		if ( ! is_array( $sums ) || ! $sums ) {
			return [ 'error' => __( 'wordpress.org did not answer, or has no checksums for this version.', 'doorkeeper' ), 'version' => $version ];
		}
		self::$core_sums = $sums;
		$changed         = [];
		$missing         = [];
		foreach ( $sums as $file => $md5 ) {
			if ( str_starts_with( $file, 'wp-content/' ) ) {
				continue; // Themes and plugins shipped with WordPress get updated on their own.
			}
			$path = ABSPATH . $file;
			if ( ! file_exists( $path ) ) {
				// Sample and readme files are often removed on purpose: not a problem.
				if ( ! in_array( $file, [ 'wp-config-sample.php', 'readme.html', 'license.txt', 'licenza.html' ], true ) ) {
					$missing[] = $file;
				}
			} elseif ( self::md5( $path ) !== $md5 ) {
				$changed[] = $file;
			}
		}
		// Files WordPress does not have: code inside wp-admin and wp-includes or at the top counts; anything
		// else there (error_log, .htaccess put by the hosting or a hardening guide) is listed apart, as a note.
		$extra = [];
		$other = [];
		foreach ( [ 'wp-admin', 'wp-includes' ] as $dir ) {
			if ( ! is_dir( ABSPATH . $dir ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ABSPATH . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$rel = $dir . '/' . str_replace( '\\', '/', substr( $f->getPathname(), strlen( ABSPATH . $dir ) + 1 ) );
				if ( $f->isFile() && ! isset( $sums[ $rel ] ) && ! in_array( strtolower( $f->getFilename() ), self::LOGS, true ) ) {
					if ( self::runs( $rel ) ) {
						$extra[] = $rel;
					} else {
						$other[] = $rel;
					}
				}
			}
		}
		foreach ( glob( ABSPATH . '*.php' ) ?: [] as $f ) {
			$rel = wp_basename( $f );
			if ( ! isset( $sums[ $rel ] ) && 'wp-config.php' !== $rel ) {
				$extra[] = $rel;
			}
		}
		sort( $extra );
		sort( $other );
		return [ 'version' => $version, 'package' => $package, 'files' => count( $sums ), 'changed' => $changed, 'missing' => $missing, 'extra' => $extra, 'other' => $other ];
	}

	/**
	 * Error logs in the WordPress folder: written by PHP next to the script that failed, or by WP_DEBUG_LOG.
	 * Uploads and caches are skipped (big, and logs there are rare). Each one is asked for from outside:
	 * readable from the browser, it can show paths, queries and other details to anyone.
	 *
	 * @return array<int,array{file:string,public:bool}>
	 */
	private static function logs(): array {
		$skip  = [ 'uploads', 'cache', 'upgrade', 'upgrade-temp-backup', 'backups', 'node_modules', '.git' ];
		$found = [];
		$dir   = new RecursiveDirectoryIterator( ABSPATH, FilesystemIterator::SKIP_DOTS );
		$walk  = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				$dir,
				fn( $f ) => ! $f->isDir() || ( ! in_array( $f->getFilename(), $skip, true ) && ! $f->isLink() )
			)
		);
		foreach ( $walk as $f ) {
			if ( $f->isFile() && in_array( strtolower( $f->getFilename() ), self::LOGS, true ) ) {
				$found[] = str_replace( '\\', '/', substr( $f->getPathname(), strlen( ABSPATH ) ) );
			}
			if ( count( $found ) >= 100 ) {
				break;
			}
		}
		sort( $found );
		$out = [];
		foreach ( $found as $i => $rel ) {
			// Only the first twenty are asked for: enough to see whether the server lets logs out.
			$public = false;
			if ( $i < 20 ) {
				$res    = wp_remote_head( home_url( '/' . $rel ), [ 'timeout' => 5, 'redirection' => 0 ] );
				$public = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
			}
			$out[] = [ 'file' => $rel, 'public' => $public ];
		}
		return $out;
	}

	/**
	 * The file a request points to, by list and place in the last result: never a path sent by the browser.
	 * An error log, or one of the other files found in wp-admin and wp-includes that is not code; still inside the
	 * WordPress folder, still there. Read only: nothing here writes or deletes. Returns it relative to ABSPATH.
	 */
	private static function view_path(): string {
		check_ajax_referer( 'doorkeeper_log' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'doorkeeper' ) ], 403 );
		}
		$i    = isset( $_POST['i'] ) ? absint( $_POST['i'] ) : -1;
		$list = isset( $_POST['k'] ) && 'other' === sanitize_key( wp_unslash( $_POST['k'] ) ) ? 'other' : 'logs';
		$r    = self::cached();
		$rel  = '';
		if ( null !== $r ) {
			$rel = 'other' === $list ? (string) ( $r['core']['other'][ $i ] ?? '' ) : (string) ( $r['logs'][ $i ]['file'] ?? '' );
		}
		$allowed = 'other' === $list
			? ( str_starts_with( $rel, 'wp-admin/' ) || str_starts_with( $rel, 'wp-includes/' ) ) && ! self::runs( $rel )
			: in_array( strtolower( wp_basename( $rel ) ), self::LOGS, true );
		$real = '' !== $rel ? realpath( ABSPATH . $rel ) : false;
		$root = realpath( ABSPATH );
		if ( ! $allowed || ! $real || ! $root || ! str_starts_with( $real, $root . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) {
			wp_send_json_error( [ 'message' => __( 'That file is no longer there: check again.', 'doorkeeper' ) ] );
		}
		return $rel;
	}

	/** The end of a file (for a log, the newest lines), at most 64 KB. */
	public static function ajax_log_view(): void {
		$rel  = self::view_path();
		$size = (int) filesize( ABSPATH . $rel );
		$max  = 64 * KB_IN_BYTES;
		// Only the last part, read straight from the offset: a log can be hundreds of MB.
		$text = file_get_contents( ABSPATH . $rel, false, null, max( 0, $size - $max ) );
		if ( false === $text ) {
			wp_send_json_error( [ 'message' => __( 'The file cannot be read (permissions?).', 'doorkeeper' ) ] );
		}
		if ( $size > $max ) {
			$text = substr( $text, (int) strpos( $text, "\n" ) + 1 ); // From a whole line.
		}
		wp_send_json_success(
			[
				'text' => wp_check_invalid_utf8( $text, true ),
				/* translators: %s: size of the whole file */
				'note' => $size > $max ? sprintf( __( 'Only the end: the whole file is %s.', 'doorkeeper' ), size_format( $size ) ) : '',
			]
		);
	}

	/** A file the server can run as code: what an intrusion leaves behind. */
	private static function runs( string $rel ): bool {
		return (bool) preg_match( '/\.(php\d?|phtml|phar|pht|phps|inc|cgi|pl|py|sh)$/i', $rel );
	}

	/** Plugins: the official checksums exist only for those from WordPress.org. */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = [];
		foreach ( get_plugins() as $file => $data ) {
			$slug = dirname( $file );
			$name = (string) $data['Name'];
			$ver  = (string) $data['Version'];
			// One file right in the plugins folder: Hello Dolly comes that way with WordPress, and WordPress's own
			// checksums (asked for by core(), just before) have it. Any other single file has no official checksum.
			$core = '.' === $slug ? (string) ( self::$core_sums[ 'wp-content/plugins/' . $file ] ?? '' ) : '';
			if ( '' !== $core ) {
				$same         = self::md5( trailingslashit( WP_PLUGIN_DIR ) . $file ) === $core;
				$out[ $file ] = [ 'name' => $name, 'version' => $ver, 'state' => $same ? 'ok' : 'issues', 'changed' => $same ? [] : [ $file ], 'missing' => [], 'extra' => [] ];
				continue;
			}
			if ( '.' === $slug || '' === $ver || ( ! empty( $data['UpdateURI'] ) && ! str_contains( (string) $data['UpdateURI'], 'wordpress.org' ) ) ) {
				$out[ $file ] = [ 'name' => $name, 'version' => $ver, 'state' => 'unverifiable' ];
				continue;
			}
			$res  = wp_remote_get( 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $slug ) . '/' . rawurlencode( $ver ) . '.json', [ 'timeout' => 15 ] );
			$code = (int) wp_remote_retrieve_response_code( $res );
			$json = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $res ), true ) : null;
			if ( ! is_array( $json ) || empty( $json['files'] ) ) {
				// 404: not on WordPress.org, or not that version there. Anything else: no answer.
				$out[ $file ] = [ 'name' => $name, 'version' => $ver, 'state' => is_wp_error( $res ) || ( $code && 404 !== $code ) ? 'error' : 'unverifiable' ];
				continue;
			}
			$base    = trailingslashit( WP_PLUGIN_DIR ) . $slug . '/';
			$changed = [];
			$missing = [];
			foreach ( $json['files'] as $rel => $sum ) {
				$want = (array) ( $sum['md5'] ?? [] );
				if ( ! file_exists( $base . $rel ) ) {
					$missing[] = $rel;
				} elseif ( $want && ! in_array( self::md5( $base . $rel ), $want, true ) ) {
					$changed[] = $rel;
				}
			}
			// Extra .php files: the kind that runs. Others (logs, caches) are too common to report.
			$extra = [];
			$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $base ) ) );
				if ( $f->isFile() && 'php' === strtolower( $f->getExtension() ) && ! isset( $json['files'][ $rel ] ) ) {
					$extra[] = $rel;
				}
			}
			$out[ $file ] = [ 'name' => $name, 'version' => $ver, 'state' => $changed || $missing || $extra ? 'issues' : 'ok', 'changed' => $changed, 'missing' => $missing, 'extra' => $extra ];
		}
		return $out;
	}

	/**
	 * The last result laid over the site as it is now, with no request: what WordPress knows by itself (the plugins
	 * installed and their versions, the WordPress version) is read live; what needs wordpress.org keeps the result
	 * of the check. A plugin added or updated since then is 'added' or 'updated' (not checked yet); one removed is
	 * left out. 'core_moved' is the version WordPress has now when it is no longer the one checked, '' otherwise.
	 */
	public static function now( array $r ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$saved   = (array) ( $r['plugins'] ?? [] );
		$plugins = [];
		foreach ( get_plugins() as $file => $data ) {
			$ver = (string) $data['Version'];
			if ( isset( $saved[ $file ] ) && (string) $saved[ $file ]['version'] === $ver ) {
				$plugins[ $file ] = $saved[ $file ];
			} else {
				$plugins[ $file ] = [ 'name' => (string) $data['Name'], 'version' => $ver, 'state' => isset( $saved[ $file ] ) ? 'updated' : 'added' ];
			}
		}
		$wp           = (string) get_bloginfo( 'version' );
		$checked      = (string) ( $r['core']['version'] ?? '' );
		$r['plugins'] = $plugins;
		$r['core_moved'] = '' !== $checked && $checked !== $wp ? $wp : '';
		return $r;
	}

	/** Counts for the summary and Site Health, on the result as it stands now (see now()). */
	public static function summary( array $r ): array {
		$r    = self::now( $r );
		$core = $r['core'];
		// Files of a WordPress version that is no longer installed say nothing about the one that is.
		$c    = isset( $core['error'] ) || '' !== $r['core_moved'] ? 0 : count( $core['changed'] ) + count( $core['missing'] ) + count( $core['extra'] );
		$p    = count( array_filter( $r['plugins'], fn( $x ) => 'issues' === $x['state'] ) );
		$u    = count( array_filter( $r['plugins'], fn( $x ) => 'unverifiable' === $x['state'] ) );
		$new  = count( array_filter( $r['plugins'], fn( $x ) => in_array( $x['state'], [ 'added', 'updated' ], true ) ) );
		// Only the logs still there: one deleted by FTP since the check no longer counts.
		$logs = array_filter( (array) ( $r['logs'] ?? [] ), fn( $l ) => is_file( ABSPATH . $l['file'] ) );
		return [ 'core_error' => isset( $core['error'] ) && '' === $r['core_moved'], 'core' => $c, 'plugins' => $p, 'unverifiable' => $u, 'stale' => '' !== $r['core_moved'] || $new > 0, 'logs' => count( $logs ), 'public_logs' => count( array_filter( $logs, fn( $l ) => $l['public'] ) ) ];
	}

	public static function run_now(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'doorkeeper' ), 403 );
		}
		check_admin_referer( 'doorkeeper_integrity' );
		// Nothing leaves the site without the box ticked: the browser asks for it (required), and so does the server.
		if ( empty( $_POST['dk_consent'] ) ) {
			wp_safe_redirect( add_query_arg( 'dk_notice', 'consent', self::url() ) );
			exit;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- one request per plugin to wordpress.org.
		}
		self::run();
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Site Health: reads the last result, never contacts wordpress.org by itself
	 * ---------------------------------------------------------------- */

	public static function tests( array $tests ): array {
		$tests['async']['doorkeeper_integrity'] = [
			'label'             => 'DoorKeeper',
			'test'              => 'doorkeeper-integrity',
			'has_rest'          => false,
			'async_direct_test' => [ __CLASS__, 'health' ],
		];
		return $tests;
	}

	public static function ajax_health(): void {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( self::health() );
	}

	public static function health(): array {
		$link = '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'File integrity in DoorKeeper', 'doorkeeper' ) . '</a></p>';
		$base = [
			'badge'   => [ 'label' => __( 'Security', 'doorkeeper' ), 'color' => 'blue' ],
			'actions' => $link,
			'test'    => 'doorkeeper_integrity',
		];
		$last = self::cached();
		if ( null === $last ) {
			return $base + [
				'label'       => __( 'File integrity has not been checked yet', 'doorkeeper' ),
				'status'      => 'recommended',
				'description' => '<p>' . esc_html__( 'DoorKeeper can compare the files of WordPress and of your plugins with the official ones. It contacts wordpress.org only when you run it from its own page, after you agree.', 'doorkeeper' ) . '</p>',
			];
		}
		$s = self::summary( $last );
		if ( $s['core_error'] ) {
			return $base + [ 'label' => __( 'WordPress files not checked', 'doorkeeper' ), 'status' => 'recommended', 'description' => '<p>' . esc_html__( 'wordpress.org did not answer, so the files could not be compared with the official ones. Run the check again from DoorKeeper when you want to retry.', 'doorkeeper' ) . '</p>' ];
		}
		if ( $s['public_logs'] && ! $s['core'] && ! $s['plugins'] ) {
			return $base + [
				'label'       => __( 'Error logs can be read from the browser', 'doorkeeper' ),
				'status'      => 'recommended',
				'description' => '<p>' . esc_html(
					sprintf(
						/* translators: %d: number of log files */
						_n( '%d error log answers to anyone who asks for it: it can show paths, queries and other details of the site. Delete it, or block .log and error_log files on the server.', '%d error logs answer to anyone who asks for them: they can show paths, queries and other details of the site. Delete them, or block .log and error_log files on the server.', $s['public_logs'], 'doorkeeper' ),
						$s['public_logs']
					)
				) . '</p>',
			];
		}
		if ( $s['core'] || $s['plugins'] ) {
			return $base + [
				'label'       => __( 'Some files differ from the official ones', 'doorkeeper' ),
				'status'      => $s['core'] ? 'critical' : 'recommended',
				'description' => '<p>' . esc_html(
					sprintf(
						/* translators: 1: number of WordPress files, 2: number of plugins */
						__( 'WordPress files changed, missing or out of place: %1$d. Plugins with differences: %2$d. It can be an update gone wrong, a manual edit, or an intrusion: open the list to see which.', 'doorkeeper' ),
						$s['core'],
						$s['plugins']
					)
				) . '</p>',
			];
		}
		if ( $s['stale'] ) {
			return $base + [
				'label'       => __( 'WordPress or plugins changed since the last file check', 'doorkeeper' ),
				'status'      => 'recommended',
				'description' => '<p>' . esc_html__( 'Something was installed or updated after the last check, so it has not been compared with the official files yet. Run the check again from DoorKeeper.', 'doorkeeper' ) . '</p>',
			];
		}
		return $base + [
			'label'       => __( 'WordPress and plugin files match the official ones', 'doorkeeper' ),
			'status'      => 'good',
			'description' => '<p>' . esc_html__( 'Compared with the checksums from wordpress.org. Themes, mu-plugins and plugins from elsewhere have none, so they are not checked.', 'doorkeeper' ) . '</p>',
		];
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ---------------------------------------------------------------- */

	/** A folded list of files, with a count past SHOWN; with $details, size and date of each. */
	private static function files( string $label, array $files, bool $details = false ): void {
		if ( ! $files ) {
			return;
		}
		echo '<details class="dk-files"><summary>' . esc_html( $label ) . ' (' . absint( count( $files ) ) . ')</summary><ul>';
		foreach ( array_slice( $files, 0, self::SHOWN ) as $f ) {
			$path = ABSPATH . $f;
			echo '<li><code>' . esc_html( $f ) . '</code>';
			if ( $details && is_file( $path ) ) {
				echo ' <span class="dk-note">' . esc_html( size_format( (int) filesize( $path ) ) . ' · ' . wp_date( get_option( 'date_format' ), (int) filemtime( $path ) ) ) . '</span>';
			}
			echo '</li>';
		}
		if ( count( $files ) > self::SHOWN ) {
			/* translators: %d: number of files not listed */
			echo '<li>' . esc_html( sprintf( __( 'And %d more.', 'doorkeeper' ), count( $files ) - self::SHOWN ) ) . '</li>';
		}
		echo '</ul></details>';
	}

	private static function status( bool $ok, string $text ): void {
		echo '<div class="dk-status ' . ( $ok ? 'is-ok' : 'is-todo' ) . '"><p>' . ( $ok ? '✓ ' : '' ) . esc_html( $text ) . '</p></div>';
	}

	/** The check, in a card of its own: consent, the button and, next to it, when it last ran. */
	private static function run_form( string $button, string $style, string $note, string $stale = '' ): void {
		echo '<div class="dk-card"><h2 class="dk-card-h">' . esc_html__( 'Check with wordpress.org', 'doorkeeper' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dk-integrity-run"><input type="hidden" name="action" value="doorkeeper_integrity">';
		wp_nonce_field( 'doorkeeper_integrity' );
		echo '<p class="dk-consent"><label><input type="checkbox" name="dk_consent" value="1" required autocomplete="off"> ' . esc_html( self::consent_text() ) . '</label></p><p class="dk-run">';
		// Off from the first paint (no flash); admin.js turns it on while the box is ticked. The server checks the box anyway.
		submit_button( $button, $style, 'submit', false, [ 'disabled' => 'disabled' ] );
		echo ' <span class="description">' . esc_html( $note ) . '</span></p></form>';
		if ( '' !== $stale ) {
			self::status( false, $stale );
		}
		echo '</div>';
	}

	public static function page(): void {
		$r = self::cached();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses a notice to show.
		if ( isset( $_GET['dk_notice'] ) && 'consent' === $_GET['dk_notice'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Tick the box to agree before the check can run: nothing was sent.', 'doorkeeper' ) . '</p></div>';
		}
		echo '<p class="dk-intro">' . esc_html__( 'The files of WordPress and of the plugins from WordPress.org, compared with the official checksums of their version. Nothing is changed: a file that differs can be an update gone wrong, a manual edit or an intrusion. To put WordPress\'s own files back, reinstall it from Dashboard → Updates.', 'doorkeeper' ) . '</p>';
		if ( null === $r ) {
			self::run_form( __( 'Check now', 'doorkeeper' ), 'primary', __( 'Some seconds. Nothing is sent to wordpress.org until you tick the box and press the button.', 'doorkeeper' ) );
			return;
		}
		$r = self::now( $r );
		// What changed since the check, read from the site now: the reason to run it again, said where the button is.
		$since = [];
		if ( '' !== $r['core_moved'] ) {
			/* translators: %s: WordPress version */
			$since[] = sprintf( __( 'WordPress updated to %s', 'doorkeeper' ), $r['core_moved'] );
		}
		$added   = count( array_filter( $r['plugins'], fn( $x ) => 'added' === $x['state'] ) );
		$updated = count( array_filter( $r['plugins'], fn( $x ) => 'updated' === $x['state'] ) );
		if ( $added ) {
			/* translators: %d: number of plugins */
			$since[] = sprintf( _n( '%d plugin added', '%d plugins added', $added, 'doorkeeper' ), $added );
		}
		if ( $updated ) {
			/* translators: %d: number of plugins */
			$since[] = sprintf( _n( '%d plugin updated', '%d plugins updated', $updated, 'doorkeeper' ), $updated );
		}
		/* translators: %s: what changed, as "1 plugin added, 2 plugins updated" */
		$stale = $since ? sprintf( __( 'Since the check: %s. Check again to compare what changed.', 'doorkeeper' ), implode( ', ', $since ) ) : '';
		/* translators: %s: time since the check, as "4 minutes" */
		self::run_form( __( 'Check again', 'doorkeeper' ), $since ? 'primary' : 'secondary', sprintf( __( 'Checked %s ago.', 'doorkeeper' ), human_time_diff( (int) $r['time'] ) ), $stale );

		// WordPress.
		$core = $r['core'];
		// With the package the files are compared with: an Italian install has its own readme, license and samples.
		$title = isset( $core['package'] )
			/* translators: 1: WordPress version, 2: language of the install package, as it_IT */
			? sprintf( __( 'WordPress %1$s, %2$s package', 'doorkeeper' ), $core['version'] ?? '', $core['package'] )
			/* translators: %s: WordPress version */
			: sprintf( __( 'WordPress %s', 'doorkeeper' ), $core['version'] ?? '' );
		echo '<div class="dk-card"><h2 class="dk-card-h">' . esc_html( $title ) . '</h2>';
		if ( '' !== $r['core_moved'] ) {
			/* translators: 1: WordPress version now, 2: version checked */
			self::status( false, sprintf( __( 'WordPress is now %1$s: this result was for %2$s. Check again to compare the new files.', 'doorkeeper' ), $r['core_moved'], $core['version'] ?? '' ) );
		} elseif ( isset( $core['error'] ) ) {
			self::status( false, $core['error'] );
		} elseif ( ! $core['changed'] && ! $core['missing'] && ! $core['extra'] ) {
			/* translators: %d: number of files */
			self::status( true, sprintf( __( 'All %d files match the official ones, and nothing is out of place.', 'doorkeeper' ), $core['files'] ) );
		} else {
			self::status( false, __( 'Some files differ from the official ones.', 'doorkeeper' ) );
			if ( Doorkeeper_Check::playground() ) {
				echo '<p class="dk-desc">' . esc_html__( 'WordPress Playground runs its own build of WordPress, so many files differ here: it is expected, not a sign of trouble.', 'doorkeeper' ) . '</p>';
			}
			self::files( __( 'Changed', 'doorkeeper' ), $core['changed'] );
			self::files( __( 'Missing', 'doorkeeper' ), $core['missing'] );
			self::files( __( 'Code that is not part of WordPress (in wp-admin, wp-includes or at the top)', 'doorkeeper' ), $core['extra'] );
		}
		echo '</div>';

		// Files to check: the error logs, and the files in wp-admin and wp-includes that are neither WordPress's nor
		// code (a .htaccess put by the hosting, a stray log). One list, each with size, date and View; read only.
		// The list as the files are now: what was deleted since the check (by FTP, say) is left out at once;
		// what is new shows after Check again. Keys stay: View asks for a file by its place in the saved result.
		$logs  = array_filter( (array) $r['logs'], fn( $l ) => is_file( ABSPATH . $l['file'] ) );
		$other = array_filter( (array) ( $core['other'] ?? [] ), fn( $f ) => is_file( ABSPATH . $f ) );
		echo '<div class="dk-card"><h2 class="dk-card-h">' . esc_html__( 'Files to check', 'doorkeeper' ) . '</h2>';
		echo '<p class="dk-intro">' . esc_html__( 'Error logs in the WordPress folder, and files in wp-admin and wp-includes that are not part of WordPress. Here they can only be viewed: to remove one, use FTP or the hosting file manager.', 'doorkeeper' ) . '</p>';
		$public = array_filter( $logs, fn( $l ) => $l['public'] );
		if ( ! $logs ) {
			self::status( true, __( 'No error log in the WordPress folder.', 'doorkeeper' ) );
		} else {
			self::status( ! $public, $public ? __( 'Some error logs can be read from the browser: delete them, or block .log and error_log files on the server.', 'doorkeeper' ) : __( 'No error log can be read from the browser. Worth a look now and then: logs tell what goes wrong without showing it.', 'doorkeeper' ) );
		}
		$rows = [];
		foreach ( $logs as $i => $l ) {
			$rows[] = [ 'logs', $i, $l['file'], (bool) $l['public'] ];
		}
		foreach ( array_slice( $other, 0, self::SHOWN, true ) as $i => $f ) {
			$rows[] = [ 'other', $i, $f, false ];
		}
		if ( $rows ) {
			// Folded when nothing is wrong; open when a log can be read from the browser.
			/* translators: %d: number of files */
			echo '<details class="dk-files"' . ( $public ? ' open' : '' ) . '><summary>' . esc_html( sprintf( _n( 'Show %d file', 'Show %d files', count( $rows ), 'doorkeeper' ), count( $rows ) ) ) . '</summary><ul class="dk-plugins">';
			foreach ( $rows as [ $list, $i, $file, $is_public ] ) {
				$path = ABSPATH . $file;
				$info = size_format( (int) filesize( $path ) ) . ' · ' . wp_date( get_option( 'date_format' ), (int) filemtime( $path ) );
				echo '<li class="dk-log' . ( $is_public ? ' is-issues' : '' ) . '"><code>' . esc_html( $file ) . '</code> <span class="dk-note">' . esc_html( $info ) . ( $is_public ? ' · <strong>' . esc_html__( 'readable from the browser', 'doorkeeper' ) . '</strong>' : '' ) . '</span>';
				if ( is_file( $path ) ) {
					// An eye, open or crossed out, so the button keeps the same size when it turns from View into Hide.
					echo ' <button type="button" class="button-link dk-log-view" data-k="' . esc_attr( $list ) . '" data-i="' . (int) $i . '" aria-pressed="false" title="' . esc_attr__( 'View', 'doorkeeper' ) . '"><svg class="dk-eye-open" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3" fill="currentColor"/></svg><svg class="dk-eye-shut" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12zM4 4l16 16"/></svg><span class="screen-reader-text">' . esc_html__( 'View', 'doorkeeper' ) . '</span></button>';
				}
				echo '</li>';
			}
			if ( count( $other ) > self::SHOWN ) {
				/* translators: %d: number of files not listed */
				echo '<li>' . esc_html( sprintf( __( 'And %d more.', 'doorkeeper' ), count( $other ) - self::SHOWN ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '<p class="dk-desc">' . esc_html__( 'Uploads and cache folders are not searched.', 'doorkeeper' ) . ' ' . esc_html__( 'A file deleted since the check leaves the list by itself; new ones show after Check again.', 'doorkeeper' ) . '</p></div>';

		// Plugins.
		echo '<div class="dk-card"><h2 class="dk-card-h">' . esc_html__( 'Plugins', 'doorkeeper' ) . '</h2>';
		$labels = [
			'ok'           => __( 'matches', 'doorkeeper' ),
			'issues'       => __( 'differs', 'doorkeeper' ),
			'unverifiable' => __( 'not verifiable (no official checksums)', 'doorkeeper' ),
			'error'        => __( 'not checked (no answer)', 'doorkeeper' ),
			'added'        => __( 'installed after the check', 'doorkeeper' ),
			'updated'      => __( 'updated after the check', 'doorkeeper' ),
		];
		echo '<ul class="dk-plugins">';
		foreach ( $r['plugins'] as $p ) {
			echo '<li class="is-' . esc_attr( $p['state'] ) . '"><strong>' . esc_html( $p['name'] ) . '</strong> <span class="dk-note">' . esc_html( $p['version'] ) . ' · <span class="dk-state">' . esc_html( $labels[ $p['state'] ] ) . '</span></span>';
			if ( 'issues' === $p['state'] ) {
				self::files( __( 'Changed', 'doorkeeper' ), $p['changed'] );
				self::files( __( 'Missing', 'doorkeeper' ), $p['missing'] );
				self::files( __( 'Extra .php files', 'doorkeeper' ), $p['extra'] );
			}
			echo '</li>';
		}
		echo '</ul><p class="dk-desc">' . esc_html__( 'Themes and mu-plugins have no official checksums: they are not checked.', 'doorkeeper' ) . '</p></div>';

	}
}
