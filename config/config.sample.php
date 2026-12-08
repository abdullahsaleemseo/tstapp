<?php
/**
 * TST MCP cloud platform configuration (app.trickysofttech.com).
 *
 * This is the cloud-platform copy of the license server. It has its OWN
 * database and its OWN signing keys: never point it at the live
 * mcp.trickysofttech.com license database or reuse the live private key.
 *
 * Copy this file to config/config.php on the server and fill in real values.
 * config/config.php is git-ignored: never commit real credentials.
 */
return array(
	'db'          => array(
		'host'    => 'localhost',
		'port'    => 3306,
		'name'    => 'u000000000_tstcloud',     // NEW database, not the live license DB. Hostinger: hPanel > Databases > MySQL Databases.
		'user'    => 'u000000000_tstcloud',
		'pass'    => 'CHANGE_ME',
		'charset' => 'utf8mb4',
	),

	// Ed25519 keypair made by bin/generate-keypair.php. Keep the private key
	// OUTSIDE public_html, readable only by your account (chmod 600).
	'signing'     => array(
		'private_key_path' => __DIR__ . '/../keys/private.key',
		'public_key_path'  => __DIR__ . '/../keys/public.key',
	),

	// Goes into every signed response so the plugin can check who signed it.
	'server_id'   => 'app.trickysofttech.com',

	// Public base URL of this license server's public/ folder, as the plugin
	// reaches it (no trailing slash). Used to build plugin download links.
	'public_base_url' => 'https://app.trickysofttech.com',

	// Plugin auto-update releases. Keep the dir OUTSIDE public_html. Publish a
	// new version with bin/publish-release.php (it writes manifest.json here).
	'releases'    => array(
		'dir'      => __DIR__ . '/../releases',
		'manifest' => __DIR__ . '/../releases/manifest.json',
	),

	// Refuse plain-HTTP API calls (keep true in production).
	'require_https' => true,

	// Activations that have not called /validate (or /activate) for this many
	// days are removed by bin/cron.php, freeing their slot.
	'stale_days'  => 30,

	// Max API requests per IP per minute (0 = off).
	'rate_limit_per_minute' => 60,

	// $_SERVER key holding the real client IP when the site sits behind a proxy
	// or CDN you trust, e.g. 'HTTP_CF_CONNECTING_IP' for Cloudflare. null = REMOTE_ADDR.
	'trusted_ip_header' => null,

	// Development / staging hosts: they can always activate and never use a slot.
	'dev_domains' => array(
		'exact'    => array( 'localhost' ),
		'suffixes' => array( '.localhost', '.test', '.local', '.invalid', '.example' ),
		'prefixes' => array( 'staging.', 'dev.' ),
		// Private and loopback IPs (127.0.0.1, 10.x, 192.168.x, ::1) are always dev.
	),

	// Admin panel (public/admin/). Every key is optional; these are the defaults.
	'admin'       => array(
		'session_name'      => 'tst_app_admin',
		'session_path'      => __DIR__ . '/../sessions',  // Outside public_html.
		'idle_timeout'      => 1800,     // Seconds without a click before logging out.
		'absolute_timeout'  => 43200,    // Max session length (12 h).
		'max_attempts_ip'   => 5,        // Failed logins per IP ...
		'max_attempts_user' => 20,       // ... or per username ...
		'lockout_minutes'   => 15,       // ... within this window lock the login.
		'upload_dir'        => __DIR__ . '/../uploads',   // Payment screenshots, outside public_html.
		'max_upload_mb'     => 5,
		'expiring_days'     => 14,       // Dashboard "expiring soon" window.
	),

	// The LIVE license server, used READ-ONLY to prove a site is licensed before
	// its Google data can be connected (POST /validate, signature checked with
	// the live PUBLIC key: the same value as EMCP_Tools_License::PUBLIC_KEY in the
	// plugin, or the live server's keys/public.key). Never the private key.
	'live_license' => array(
		'base_url'   => 'https://mcp.trickysofttech.com/license',
		'public_key' => '',
	),

	// Google (GSC + GA4) through ONE read-only service account for all clients.
	// The JSON key stays OUTSIDE this repository (e.g. ~/secrets/tst-reader.json,
	// chmod 600). Scopes are fixed in code: webmasters.readonly + analytics.readonly.
	'google'      => array(
		'service_account_json' => '/home/u000000000/secrets/tst-reader.json',
		'cache_dir'            => __DIR__ . '/../cache',   // access-token cache (git-ignored)
		'transport'            => 'curl',                  // 'fake' = pretend Google, LOCAL TESTS ONLY
	),

	// Server-side error log (no details are ever sent to clients).
	'log_file'    => __DIR__ . '/../logs/error.log',
);
