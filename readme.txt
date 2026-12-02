=== NoPanic ===
Contributors: pixelsnl
Tags: error tracking, monitoring, debugging, php errors, exceptions
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends the fatal errors, exceptions and PHP warnings of your WordPress site to NoPanic, with the context you need to fix them.

== Description ==

NoPanic tells you when your WordPress site breaks. The plugin reports uncaught exceptions, fatal errors and PHP warnings to your project on [NoPanic](https://nopanic.app), so you hear about a broken plugin or theme before your visitors do.

Every report comes with:

* the exception, its message and a stack trace, with the code around the line of the error for files in your plugins, themes and mu-plugins;
* the request: the URL, the query, the headers and what kind of request it was (a page, the admin, REST, AJAX, cron or WP-CLI);
* the WordPress context: the WordPress, PHP and plugin versions, the active theme and the active plugins;
* the id and the roles of the logged in user.

The plugin does nothing until you add a project key. It reports only from the environments you choose, by default `production` and `staging`.

Features:

* A settings screen under Settings > NoPanic, with a button that sends a test report.
* An optional early loader, so that the plugin starts before all other plugins and also sees errors in plugins that load first.
* Works with the fatal error screen and recovery mode of WordPress: they behave as always.
* Constants in `wp-config.php` (or environment variables) for every setting, for sites that configure their servers in code.
* WP-CLI commands `wp nopanic test` and `wp nopanic deploy`.
* Hooks to change a report or to report an exception you caught yourself.
* Passwords, tokens and similar fields are censored, and the request body is not sent unless you turn that on.

You need a NoPanic account and a project. [Create an account](https://nopanic.app/register), add a project and copy its project key.

== Installation ==

= From the WordPress admin =

1. Go to Plugins > Add New, search for NoPanic, and click Install Now and then Activate.
2. Go to Settings > NoPanic and paste your project key.
3. Click Save Changes, and then Send test report. The result of the request is shown on the screen.
4. Optional: click "Load NoPanic before other plugins" to place the early loader in `wp-content/mu-plugins`. The plugin then starts before all other plugins. When WordPress cannot write to that folder, or the site disallows file changes with `DISALLOW_FILE_MODS`, the screen shows the file to create yourself. The early loader needs the plugin folder to be named `nopanic`.

The plugin reports from the stages `production` and `staging`. The stage is the environment type of WordPress, which is `production` unless `WP_ENVIRONMENT_TYPE` or your host says otherwise, so a local or development site reports nothing by default.

= With Composer (Bedrock) =

Install the plugin from WP Packagist:

`composer require wpackagist-plugin/nopanic`

Set your project key in the `.env` file of the site or in `wp-config.php`, and the plugin needs no settings:

`NOPANIC_KEY=your-project-key`

Activate the plugin. To start it before the other plugins, create `web/app/mu-plugins/nopanic-loader.php`. The settings screen shows the contents of that file.

= Constants =

Define these in `wp-config.php`, or set them as environment variables. A constant or variable wins over the saved setting, and the field on the settings screen then becomes read-only.

* `NOPANIC_KEY`: your project key.
* `NOPANIC_STAGE`: the name of the environment. Default: the environment type of WordPress (`production`, `staging`, `development` or `local`).
* `NOPANIC_ENABLED_ENVIRONMENTS`: the stages that report, separated by commas. Default: `production,staging`.
* `NOPANIC_SEND_USER_EMAIL`: send the e-mail address of the logged in user. Default: off.
* `NOPANIC_SEND_REQUEST_BODY`: send the body of the request. Default: off.
* `NOPANIC_REPORT_WARNINGS`: report PHP warnings. Default: on.
* `NOPANIC_APP_VERSION`: the version of your site, which NoPanic shows with each error and which `wp nopanic deploy` uses. Optional.

== Frequently Asked Questions ==

= Does it send anything without a key? =

No. Without a key the plugin does not register any error handler and sends nothing. The settings screen and a notice on the dashboard and the plugins page ask for a key. You can dismiss the notice.

= Which errors are reported? =

Uncaught exceptions, fatal errors, and PHP warnings. Notices and deprecation messages are not reported. The same error is reported at most three times per minute.

= PHP warnings of other plugins count towards my quota. Can I turn them off? =

Yes. Switch off "Report PHP warnings" on the settings screen, or set `NOPANIC_REPORT_WARNINGS` to `false`. NoPanic then only receives fatal errors and uncaught exceptions. Warnings from any plugin or theme count towards the monthly quota of your NoPanic plan, so a site with a noisy plugin can use it up quickly.

= Does it break the critical error screen or recovery mode of WordPress? =

No. The plugin reports the fatal error and gives everything back to WordPress unchanged. Your visitors and the recovery mode e-mail see what they always saw.

= What does the early loader do, and how do I remove it? =

The loader is one small file, `nopanic-loader.php`, in `wp-content/mu-plugins`. WordPress loads it before the regular plugins, so errors in plugins that load before NoPanic are reported too. It loads NoPanic only when the plugin still exists and is active, so deleting the plugin never breaks the site. The button "Remove early loader" on the settings screen removes it, and so do deactivating and deleting the plugin.

= Does it work on multisite? =

Yes. The settings are saved per site. To configure a whole network at once, use the constants in `wp-config.php`.

= How do I report an exception I caught myself? =

Call `nopanic_report()` with the exception:

`try { $gateway->charge( $order ); } catch ( Throwable $e ) { nopanic_report( $e ); }`

The function does nothing when NoPanic is not active, so you can call it without checking.

= How do I change or drop a report before it is sent? =

Use the filter `nopanic_before_send`. It receives the payload as an array. Return the changed array, or `null` to drop the report.

`add_filter( 'nopanic_before_send', function ( array $payload ): ?array { return $payload; } );`

= How do I add my own context to a report? =

Use the filter `nopanic_context`. It receives the groups of context, such as `wordpress`, keyed by name. Add a group of your own and return all groups.

`add_filter( 'nopanic_context', function ( array $groups ): array { $groups['shop'] = array( 'currency' => 'EUR' ); return $groups; } );`

= How do I tell NoPanic about a deploy? =

Run `wp nopanic deploy` after each deploy. It takes `--version=` and `--commit=`. Without them it uses `NOPANIC_APP_VERSION` and the current git commit. `wp nopanic test` sends a test report from the command line.

= Which WordPress and PHP versions does it need? =

WordPress 6.4 or higher and PHP 7.4 or higher.

== External services ==

This plugin sends error reports to NoPanic, a hosted error monitoring service by Pixels. The plugin has no purpose without it, so the service is part of what the plugin does.

**What is sent, and where to.** Reports go to `https://ingest.nopanic.app`, together with your project key, which identifies your project. A report holds:

* the error: the exception class, the message and the stack trace, and for files in your plugins, themes and mu-plugins the lines of code around each frame;
* the request: the URL, the query string, the request headers and the IP address of the visitor. Headers and fields that hold secrets, such as cookies, authorization headers, passwords and tokens, are censored before they are sent. The body of the request is not sent unless you switch on "Send the request body";
* the WordPress context: the versions of WordPress, PHP and the plugin, the locale, whether the site is multisite, whether WP_DEBUG is on, the active theme and parent theme with their versions, and up to 100 active plugins with their versions;
* the type of request (page, admin, REST, AJAX, cron or WP-CLI) and what it was for, such as the path or the hook;
* the id and roles of the logged in user. The e-mail address of the user is sent only when you switch on "Send the e-mail address of the user";
* the stage, the version you set in `NOPANIC_APP_VERSION`, and the operating system and the memory limit of the server.

The environment variable `NOPANIC_ENDPOINT` overrides the ingest URL, for example for self-hosting or testing.

Reports are sent with the HTTP API of WordPress, so the proxy settings of your site apply. If your site blocks external requests with `WP_HTTP_BLOCK_EXTERNAL`, add `ingest.nopanic.app` to `WP_ACCESSIBLE_HOSTS`, or NoPanic cannot send anything.

Code in a theme or plugin can add more with the `nopanic_context` and `nopanic_before_send` filters, and the site owner decides what that is.

**When.** Only when a project key is set and the current stage is one of the stages that report. A report is then sent when an error occurs on the site: an uncaught exception, a fatal error, a PHP warning (unless you switch that off) or an exception passed to `nopanic_report()`. A report is also sent when you click "Send test report" or run `wp nopanic test`, which sends a test exception, and `wp nopanic deploy` sends the version and commit of a deploy. Nothing is sent in any other case, and nothing is sent without a key.

**Service provider.** NoPanic, by Pixels: [Terms of service](https://nopanic.app/terms) and [Privacy policy](https://nopanic.app/privacy).

The visitors of your site can appear in reports, as an IP address, a user id and request details. Mention that in your privacy policy if the law where you live requires it.

== Changelog ==

= 0.1.0 =
* First release: reports uncaught exceptions, fatal errors and PHP warnings with the WordPress context, a settings screen with a test report, an early loader, WP-CLI commands and hooks for developers.

== Upgrade Notice ==

= 0.1.0 =
First release.
