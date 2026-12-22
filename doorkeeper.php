<?php
/**
 * Plugin Name:       DoorKeeper
 * Description:       Protects user accounts with no third-party service: usernames can no longer be listed or guessed (each profile can change its login name and author address), and the login moves to an address of your choice (wp-login.php, wp-signup.php, wp-activate.php and, for visitors, wp-admin are refused). Optional: login links hidden or removed for visitors, a limit on failed logins, WordPress version hidden, XML-RPC off, security headers, an anti-bot check (ALTCHA) on comments, login, registration, lost password, bbPress and Contact Form 7, verified by this site. Everything from Settings → DoorKeeper, off until chosen.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Salvatore Noschese
 * Author URI:        https://salvatorenoschese.it/
 * Donate link:       https://donate.salvatorenoschese.it/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       doorkeeper
 *
 * Locked out? Rename or delete this plugin's folder by FTP or with the hosting file manager:
 * wp-login.php works again. Single site with pretty permalinks.
 */

defined( 'ABSPATH' ) || exit;

define( 'DOORKEEPER_FILE', __FILE__ );
define( 'DOORKEEPER_VERSION', '1.0.0' );
// Bundled libraries (vendor/): update these two when replacing them, bin/fetch-altcha.sh compares them with what it downloads.
define( 'DOORKEEPER_ALTCHA_WIDGET_VER', '3.9.1' ); // vendor/altcha: ALTCHA widget.
define( 'DOORKEEPER_ALTCHA_LIB_VER', '2.5.0' );    // vendor/altcha-lib-php.

require_once __DIR__ . '/includes/class-doorkeeper-settings.php';
require_once __DIR__ . '/includes/class-doorkeeper-login.php';
require_once __DIR__ . '/includes/class-doorkeeper-limit.php';
require_once __DIR__ . '/includes/class-doorkeeper-users.php';
require_once __DIR__ . '/includes/class-doorkeeper-fixes.php';
require_once __DIR__ . '/includes/class-doorkeeper-check.php';
require_once __DIR__ . '/includes/class-doorkeeper-health.php';
require_once __DIR__ . '/includes/class-doorkeeper-integrity.php';
require_once __DIR__ . '/includes/class-doorkeeper-altcha.php';

Doorkeeper_Settings::init();
Doorkeeper_Limit::init();
Doorkeeper_Users::init();
Doorkeeper_Fixes::init();
Doorkeeper_Health::init();
Doorkeeper_Integrity::init();
Doorkeeper_Altcha::init();
// Right away, not on a hook: wp-login.php must be refused before WordPress runs it.
if ( '' !== Doorkeeper_Settings::slug() ) {
	Doorkeeper_Login::init();
}
