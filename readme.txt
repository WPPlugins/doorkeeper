=== DoorKeeper ===
Contributors: salvatorenoschese
Donate link: https://donate.salvatorenoschese.it/
Tags: security, login, user enumeration, altcha, captcha
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protects user accounts with no third-party service: usernames that cannot be listed, a login only you know, self-hosted ALTCHA, file integrity.

== Description ==

In one plugin, with no third-party service, what usually takes several: a login at an address of your choice, usernames that cannot be listed or guessed, login and author address editing, a limit on failed logins, switches for XML-RPC and the WordPress version, security headers, an anti-bot check for forms and a file integrity check. It is not a firewall, a malware scanner, a backup or a two-factor plugin.

Everything is set from Settings → DoorKeeper and stays off until chosen.

= Login and usernames =

* **Login address**: the login lives at an address of your choice and runs the real wp-login.php, so registration, lost password, CAPTCHA and 2FA plugins keep working. wp-login.php, wp-signup.php and wp-activate.php are refused, and so is wp-admin for visitors who are not logged in: a 403, or a redirect to a page of your choice; /login, /admin and /dashboard no longer lead to the login. Links in emails, forms and redirects get the new address. Logged-in users skip the form; after logging out you stay on the page you were on.
* **Login links** (optional): the "Log in" and "Register" links WordPress prints in the pages can stay as they are, be hidden or be removed for visitors. Hidden, they leave the server as #hidden-login and #hidden-register, with no address in the page at all (not even encoded), and a small script asks this site for the real address when the visitor first touches the page, through an AJAX action whose name differs from site to site. Removed, no link and no address is given out: for sites where visitors never log in.
* **Usernames**: for visitors, the users of the REST API are not listed, ?author=1 is a 404, oEmbed leaves out the author and the sitemap has no author list. The settings page lists the users still showing a way in: a login name bots try first, or an author address that is the login name.
* **Same answer for every name**: the login and lost password forms answer the same for a name or email that exists and for one that does not, also when the anti-bot check is on, so what they say does not tell which accounts exist; on the login form the answer takes the same time too. The messages are DoorKeeper's own; an option turns this off and keeps WordPress's.
* **Failed logins** (optional): after a number of wrong passwords from the same IP address within 15 minutes (3, 5, 10 or 20), that address is blocked for the time you choose, from 5 minutes to 24 hours. It covers the login form and XML-RPC. No account is ever locked, so nobody can lock you out by trying your name. Application passwords are not counted: they are too long to guess.
* **Login and author address**, in each profile (administrators only): rename a login in place (same password, posts and roles), and give the author page an address that is not the login name.

= Hardening =

* **More** (optional): WordPress version hidden, XML-RPC off (skipped with Jetpack), security headers on pages. Headers already sent are kept; the Content-Security-Policy is added next to an existing one, never over it, and only with the directives that one does not already set, such as frame-ancestors.
* **Pre-analysis**: for each of those options, it shows whether the server, the hosting or another plugin already does it, so only what is missing gets turned on. Links to an external headers check and to wp-check.sh complete it. The pre-analysis is kept a day.
* **File integrity** (button on the right of the title): the files of WordPress and of the plugins from WordPress.org compared with the official checksums of their version; files changed, missing or out of place are listed, nothing is changed. Themes, mu-plugins and plugins from elsewhere have no official checksums. It also lists, read only, the error logs in the WordPress folder (telling which ones the browser can read) and the files in wp-admin and wp-includes that are not part of WordPress. It runs only when you tick the consent box and press the button, never by itself (see External services); Site Health shows the last result. Between checks the page follows the site as it is: plugins installed or updated since are marked as not checked yet, and deleted files leave the list.
* **Site Health**: the same checks appear in Tools → Site Health, which WordPress runs about once a week: what is missing shows as a recommendation in the Dashboard's Site Health box.

= Anti-bot check (ALTCHA) =

* **What it protects** (optional): comments, login, registration, lost password, bbPress topics and replies and Contact Form 7 forms (the last two only while their plugin is active) ask the visitor's browser for a small proof-of-work, verified by this site: no third-party service, no cookies, each solution accepted once.
* **Settings**: difficulty, a honeypot field and the submit button locked until verified are set on the same page. On comments, forum posts and contact forms the check loads, by default, only when the visitor starts writing; on login, registration and lost password it always loads at once.
* **Other CAPTCHA plugins**: if Contact Form 7 has its own reCAPTCHA or Turnstile on, its forms are left to it. While another CAPTCHA plugin is active (reCAPTCHA, hCaptcha, Turnstile, Friendly Captcha…) the section stays off, so a form never asks twice.

If a 403.html file exists in the WordPress folder, the 403 shows it instead of the plain refusal text.

Moving the login is not protection by itself: it cuts the noise of bots. What protects the accounts is a strong password used nowhere else and a second factor at login, for example the Two Factor plugin (https://wordpress.org/plugins/two-factor/), which Two Factor Provider WebAuthn (https://wordpress.org/plugins/two-factor-provider-webauthn/) extends with passkeys and security keys: the settings page says when one is missing.

Bundled, MIT license: the ALTCHA widget and altcha-lib-php (https://altcha.org), loaded from this site. Their source code: https://github.com/altcha-org/altcha (the widget, shipped as its minified UMD build) and https://github.com/altcha-org/altcha-lib-php.

== Installation ==

1. Upload the doorkeeper folder to wp-content/plugins/ and activate it.
2. Settings → DoorKeeper: choose the login address and save.
3. Bookmark the new address and try it in a private window before you log out.

Locked out? See the first answer in the FAQ.

Single site with pretty permalinks. Remove any other hide-login plugin first: two of them fight each other.

== External services ==

DoorKeeper contacts an external service in one case only: the **File integrity** check, and only when an administrator ticks the consent box and presses "Check now" or "Check again" on that page. Activating the plugin, or opening any DoorKeeper screen or its Site Health tests, sends nothing. WordPress's own Site Health tests are separate and may contact wordpress.org by themselves.

* **wordpress.org (api.wordpress.org and downloads.wordpress.org)**, to get the official checksums of WordPress and of the plugins. Sent: the WordPress version and language, the folder name and version of each installed plugin (plugins that declare another update address are skipped), and, as in every WordPress request, the site address in the User-Agent. Nothing else, and no personal data.
* Privacy policy: https://wordpress.org/about/privacy/

The other requests DoorKeeper makes go to this same site (the pre-analysis of the Settings page and the check of whether error logs can be read from the browser). The anti-bot check is verified by this site, with no third-party service.

== Frequently Asked Questions ==

= Locked out? =

Rename or delete the plugin folder by FTP or with the hosting file manager: wp-login.php works again.

= “Too many failed logins”: what now? =

Wait for the time shown, or log in from another connection (a phone on mobile data, for example). If you cannot wait, rename the plugin folder as above.

= The site is behind Cloudflare or another proxy: can I limit failed logins? =

Yes, if the server passes the visitors' real address on to WordPress, as many hosts do. If it does not, all visitors look like one address: the settings page says so. Developers can give the right address with the doorkeeper_client_ip filter.

= Does DoorKeeper store visitors' IP addresses? =

Not in readable form. With the limit on failed logins on, whoever tries to log in is counted under a keyed code made from the address, which expires after the 15 minutes or the block. There is no log and nothing leaves the site.

= What if a plugin, DoorKeeper included, causes a fatal error? =

WordPress's recovery mode works as usual. Its email link always uses wp-login.php, whichever plugin broke, so the hidden login address is never sent by email; DoorKeeper lets that link through, and only with a token WordPress really issued. Everything else on wp-login.php still gets 403.

= Can I use the anti-bot check next to another CAPTCHA plugin? =

Not at the same time: while another CAPTCHA plugin is active the ALTCHA section stays off, so a form never asks twice. Deactivate the other plugin to use ALTCHA.

= Does DoorKeeper send data to other sites? =

Only for the File integrity check, and only after you tick the consent box and press the button. See External services.

== Screenshots ==

1. Settings: the login address, refused requests, the login links and the limit on failed logins.
2. Usernames: the users still showing a way in, with what to change.
3. More: WordPress version, XML-RPC and security headers, with what the site already does without them.
4. A profile: login rename and author address.
5. File integrity: WordPress and plugin files compared with the official checksums.
6. Anti-bot check (ALTCHA): the forms to protect, difficulty, honeypot and the bundled libraries.

== Changelog ==

= 1.0.1 =
* XML-RPC was shown as already blocked when the site could not ask itself for its pages: now it says it was not checked, on the settings page and in Site Health.
* The wp-check.sh command includes the folder when WordPress is installed in one.
* Limit failed logins: clearer text, the 15 minutes are for counting the wrong passwords, not the length of the block.
* WordPress Playground: clear messages in place of checks that cannot work there.

= 1.0.0 =
* Settings page: login address and login links, usernames, WordPress version, XML-RPC, security headers, with a pre-analysis of what the site already does without them and ready-made external checks.
* Limit on failed logins, by IP address, with the number of tries and the length of the block to choose.
* In each profile: login rename and author address.
* File integrity of WordPress and of the plugins from WordPress.org.
* Anti-bot check (ALTCHA) on comments, login, registration, lost password, bbPress and Contact Form 7.
* Site Health tests: login, usernames, WordPress version, XML-RPC, security headers.
