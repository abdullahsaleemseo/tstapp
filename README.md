# TST MCP cloud platform (app.trickysofttech.com)

Cloud platform for agencies that manage clients' SEO with TST MCP. It started
as an exact copy of the live license server (`tst-mcp` → `license-server/`) and
runs on its **own** subdomain, database, signing keys and deploy. The live
product at `mcp.trickysofttech.com` is never touched.

**Deploy:** every push to `claude/cool-darwin-tjnry7` is live within a minute
(`deploy/deploy-cloud.sh`, cron). Server setup: [`deploy/SERVER-SETUP.md`](deploy/SERVER-SETUP.md).
Live commit: `https://app.trickysofttech.com/health.php`.

## What the cloud platform adds

| | |
|---|---|
| `/dashboard/` | Agency dashboard: clients, sites (verified through their license), Google connect, API/MCP tokens, 28-day GSC/GA4 view. |
| `/mcp` | MCP server (Streamable HTTP, bearer token): `list_sites`, `gsc_performance`, `url_inspect`, `ga4_report`, `ga4_realtime`. Read-only. |
| `/api/v1/…` | Same tools as REST: `sites`, `gsc/performance`, `gsc/url-inspect`, `ga4/report`, `ga4/realtime`. |
| `src/Google/` | One read-only service account (`webmasters.readonly`, `analytics.readonly`, no delegation); key file outside the repo. |
| `src/Cloud/` | Tenancy (agency → client → site), domain binding, scoped reads, cache, audit log, live license verification. |
| `bin/migrate.php` | Tracked migrations (`sql/migrations/003+`), run by every deploy. |
| `bin/cloud-admin.php` | Create agencies, tokens, manual site verification. |

**Isolation rules (enforced in `src/Cloud`, tested in `tests/cloud-test.php`):**
who is asking comes only from the session or token, never from the request;
a site of another tenant is "not found"; the Google property is always taken
from that site's bound allowlist (a property id from the AI is accepted only if
it is in that list); a property can only be bound when the service account sees
it, its domain equals the site's license-verified domain exactly, and no other
client owns it. Every read and binding change is audited.

## Tests (local, against a TEST database)

```bash
TST_LICENSE_CONFIG=/path/test-config.php php tests/cloud-test.php                 # isolation, binding, tokens (fake Google)
TST_LICENSE_CONFIG=/path/test-config.php php tests/smoke-test.php http://localhost:9090
TST_LICENSE_CONFIG=/path/test-config.php php tests/admin-test.php http://localhost:9090 USER PASS
```

The test config uses `google.transport => 'fake'` (pretend Google, see
`src/Google/FakeTransport.php`) and `require_https => false`. Never on the server.
`php bin/cloud-admin.php demo-seed` creates a demo agency against the fake Google.

## Roadmap

- Phase 0: clone + continuous deploy (done)
- **Phase 1: GSC/GA4 via one service account, tenants, domain binding, MCP read tools, minimal dashboard (done, needs server setup Part B)**
- Phase 2: impact attribution (`seo_snapshot`, follow-ups at +3/+7/+28 days, `seo_impact`)
- Phase 3: branded monthly PDF reports
- Phase 4: server-side SEO workflows / playbooks
- Phase 5: approvals, seats and roles UI, white-label reports, audit view

The license-server documentation below still applies to the license API and
admin panel (on this subdomain the API base is `https://app.trickysofttech.com/`
and the admin panel is `/admin/`).

---

# TST MCP license server

Standalone license server for **TST MCP by Tricky Soft Tech**. Plain PHP 8.1+ and MySQL/MariaDB, no framework and no Composer, so it runs on Hostinger shared hosting at `https://mcp.trickysofttech.com`.

Every API response is signed with the server's **Ed25519 private key**. The TST MCP plugin carries the matching public key and trusts only responses it can verify.

## Folder layout

```
license-server/
├── public/            the only folder that goes into public_html
│   ├── index.php      API front controller
│   ├── .htaccess      HTTPS redirect + routing to index.php
│   ├── app-root.sample.php
│   └── admin/         admin panel entry point + CSS/JS (code is in src/Admin)
├── src/               PHP classes (Api, LicenseService, Signer, Domain, LicenseKey, Db, RateLimiter)
│   └── Admin/         admin panel: App (pages), Auth, Csrf, LicenseAdmin, Uploads, View, views/
├── config/            config.sample.php (copy to config.php; git-ignored)
├── keys/              private.key / public.key (git-ignored)
├── sql/schema.sql     MySQL tables
├── sql/migrations/    upgrades for an existing database
├── bin/               generate-keypair.php, cron.php, license-admin.php, admin-user.php
├── tests/             smoke-test.php (API), admin-test.php (admin panel)
├── uploads/           payment screenshots (git-ignored)
├── sessions/          admin sessions (git-ignored)
└── logs/              server-side error log (git-ignored)
```

Every folder except `public/` has an `.htaccess` that denies web access, in case it ever ends up under `public_html`.

## API

Base URL after deployment: `https://mcp.trickysofttech.com/license`

All endpoints are `POST` and take JSON (`Content-Type: application/json`) or form fields.

| Endpoint | Fields | What it does |
|----------|--------|--------------|
| `/activate` | `license_key`, `domain`, `nonce` (optional) | Key must be `active` and not expired. A domain that is already on the license is fine. Otherwise it needs a free slot (`activations < site_limit`); without one the answer is `limit reached (used/limit)`. |
| `/validate` | `license_key`, `domain`, `nonce` (optional) | Updates `last_check_at` and returns the license status and expiry. |
| `/deactivate` | `license_key`, `domain`, `nonce` (optional) | Removes the domain and frees its slot. Works for licenses in any status. |

`domain` can be a host or a full URL. It is lower-cased and `www.`, the scheme, port and path are removed, so `https://www.Shop.com/wp-admin` is stored as `shop.com`.

**Development sites never use a slot:** `localhost`, `*.localhost`, `*.test`, `*.local`, `*.invalid`, `*.example`, hosts starting with `staging.` or `dev.`, and private or loopback IPs. They always activate, and are stored with `is_dev = 1`. The list is in `config.php` (`dev_domains`).

**The last slot is race-safe:** `/activate` locks the license row (`SELECT … FOR UPDATE`) inside a transaction for the whole check-and-insert, and `(license_id, domain)` is unique. In the smoke test, 20 parallel activations on a 3-site license store exactly 3; without the lock 6 or 7 got in.

### Response

```json
{
  "ok": false,
  "code": "limit_reached",
  "message": "limit reached (1/1)",
  "license": { "status": "active", "plan": "basic", "expiry_date": "2027-12-31", "site_limit": 1, "sites_used": 1 },
  "action": "activate",
  "license_key_hash": "sha256 of the key",
  "domain": "shop-two.com",
  "nonce": "the nonce you sent",
  "issued_at": 1796352000,
  "server": "mcp.trickysofttech.com",
  "signature": {
    "alg": "Ed25519",
    "kid": "first 16 hex of sha256(public key)",
    "payload": "<base64 of the exact signed JSON>",
    "sig": "<base64 Ed25519 signature>"
  }
}
```

The top-level fields are an unsigned copy for reading and logs. **The plugin must verify `sig` over the base64-decoded `payload` bytes and use only that decoded payload**, then check that its `action`, `license_key_hash`, `domain` and `nonce` match the request and that `issued_at` is recent. That stops forged answers, edited answers and replaying an old "active" answer.

| HTTP | `code` | Meaning |
|------|--------|---------|
| 200 | `activated`, `already_active`, `valid`, `deactivated`, `not_activated` (deactivate) | Success (`ok: true`) |
| 400 | `invalid_domain`, `invalid_json` | Bad input |
| 403 | `license_pending`, `license_suspended`, `license_expired`, `license_cancelled`, `not_activated` (validate), `https_required` | License cannot be used here |
| 404 | `invalid_key`, `not_found` | Unknown key or endpoint |
| 405 | `method_not_allowed` | Not POST |
| 409 | `limit_reached` | No free slot |
| 429 | `rate_limited` | More than `rate_limit_per_minute` calls from one IP |
| 500 | `server_error` | Logged in `logs/error.log`, no details sent |

All of these are signed. The single unsigned answer is `500 server_misconfigured`, sent when the config or the private key cannot be loaded; the plugin must treat any unsigned or unverifiable answer as a failure.

### Verifying in the plugin (PHP)

The TST MCP plugin does this in `rankorbit-mcp/includes/license/class-license.php` (`EMCP_Tools_License::verify()` and `payload_problem()`). The minimal version:

```php
const TST_LICENSE_PUBLIC_KEY = 'paste keys/public.key here';

function tst_verify_license_response( array $body, string $action, string $key, string $domain, string $nonce ): ?array {
	$s    = $body['signature'] ?? array();
	$json = base64_decode( (string) ( $s['payload'] ?? '' ), true );
	$sig  = base64_decode( (string) ( $s['sig'] ?? '' ), true );
	$pub  = base64_decode( TST_LICENSE_PUBLIC_KEY, true );
	if ( false === $json || false === $sig || 'Ed25519' !== ( $s['alg'] ?? '' )
		|| SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig )
		|| ! sodium_crypto_sign_verify_detached( $sig, $json, $pub ) ) {
		return null; // Forged, edited or unsigned.
	}
	$p = json_decode( $json, true );
	if ( ! is_array( $p ) || $p['action'] !== $action || $p['nonce'] !== $nonce
		|| ! hash_equals( hash( 'sha256', strtoupper( trim( $key ) ) ), (string) $p['license_key_hash'] )
		|| abs( time() - (int) $p['issued_at'] ) > 600 ) {
		return null; // Answer for another request, or replayed.
	}
	return $p; // Use $p['ok'], $p['code'], $p['license'] ...
}
```

The plugin should send its own normalised domain and compare it with `$p['domain']` too. WordPress has had sodium (or its polyfill) since 5.2, so `sodium_crypto_sign_verify_detached()` is available.

## Deploying on Hostinger (mcp.trickysofttech.com)

The paths below use Hostinger's usual layout, `/home/u000000000/domains/mcp.trickysofttech.com/`. Replace `u000000000` with your account's user (hPanel > Files > File Manager shows it in the path, or `pwd` over SSH).

1. **PHP version.** hPanel > Advanced > PHP Configuration: choose PHP 8.1 or newer. Leave `sodium`, `pdo_mysql` and `mbstring` on (they are by default).
2. **SSL.** hPanel > Security > SSL: make sure `mcp.trickysofttech.com` has an active certificate. The API refuses plain HTTP.
3. **Database.** hPanel > Databases > MySQL Databases: create a database and a user with a strong password. Then open phpMyAdmin for it, choose **Import**, and upload `sql/schema.sql`.
4. **Upload the app outside the web root.** Upload the `license-server` folder (everything except `public/` is enough, but the whole folder is fine) to
   `/home/u000000000/domains/mcp.trickysofttech.com/license-server/`
   (next to `public_html`, not inside it).
5. **Upload the public folder.** Create `public_html/license/` and upload the contents of `public/` into it (`index.php`, `.htaccess`, `app-root.sample.php`). The API is then `https://mcp.trickysofttech.com/license/…`, and the rest of the website keeps working.
6. **Tell index.php where the app is.** In `public_html/license/`, copy `app-root.sample.php` to `app-root.php` and set the path:
   ```php
   <?php return '/home/u000000000/domains/mcp.trickysofttech.com/license-server';
   ```
7. **Config.** In `license-server/config/`, copy `config.sample.php` to `config.php` and fill in the database name, user and password from step 3. Keep `require_https => true`. If the site is behind Cloudflare, set `trusted_ip_header` to `'HTTP_CF_CONNECTING_IP'`; otherwise leave it `null`.
8. **Signing keys.** Generate them once, either over SSH on the server:
   ```bash
   cd ~/domains/mcp.trickysofttech.com/license-server && php bin/generate-keypair.php
   ```
   or on your own computer with PHP 8.1+ (`php bin/generate-keypair.php`), then upload `keys/private.key` and `keys/public.key` into `license-server/keys/`. In File Manager, set `private.key` permissions to `600`. Copy the printed public key into the plugin: it is the constant `EMCP_Tools_License::PUBLIC_KEY` in `rankorbit-mcp/includes/license/class-license.php` (see the plugin's README, section License). **Back up `private.key` somewhere safe and offline**: if it is lost, every installed plugin needs a new public key; if it leaks, anyone can forge "active" answers.
9. **Daily cron.** hPanel > Advanced > Cron Jobs: add a custom job, once a day:
   ```
   /usr/bin/php /home/u000000000/domains/mcp.trickysofttech.com/license-server/bin/cron.php
   ```
   It frees slots of sites that have not validated for 30 days (`stale_days`), marks overdue licenses as expired, and clears old rate-limit rows.
10. **Create a license and test.** Over SSH:
    ```bash
    php bin/license-admin.php create --plan=basic --email=you@example.com --status=active
    ```
    Then, from any computer:
    ```bash
    curl -s -X POST https://mcp.trickysofttech.com/license/activate -H 'Content-Type: application/json' -d '{"license_key":"TST-XXXX-XXXX-XXXX","domain":"example.com","nonce":"test12345"}'
    ```
    A JSON answer with `"code":"activated"` and a `signature` block means it works. The app folder sits outside `public_html`, so `config.php` and the keys cannot be opened from the web.

Without SSH, run the admin commands on your computer against the same database only if Hostinger's Remote MySQL allows it (hPanel > Databases > Remote MySQL); otherwise use phpMyAdmin to insert licenses until the admin panel exists.

## Admin panel

`https://mcp.trickysofttech.com/license/admin/`: sign in, check the payment screenshot a customer sent, and turn the subscription on.

**What it does**

- **Dashboard:** pending payments, active licenses, licenses expiring in the next 14 days (`expiring_days`), pending licenses, sites in use, newest licenses.
- **New license:** customer name and email, plan (basic 1, standard 5, premium 25, or custom with your own site limit), expiry (1 month, 1 year, a custom date, or none). The `TST-XXXX-XXXX-XXXX` key is generated on save. You can attach the payment (method, screenshot, reference) in the same form and tick *Activate now*.
- **Payments:** every screenshot is shown on its review page. *Approve & activate* marks the payment approved and the license active, optionally adding +1 month or +1 year in the same click. *Reject* leaves the license unchanged. A payment can only be reviewed once.
- **License page, one click:** *Activate*, *+1 month*, *+1 year*. An extension counts from the current expiry, or from today if that has passed, and also re-activates an expired license. *Activate* refuses a license whose expiry date has passed, so it cannot flip back to expired at the next check; extend it instead.
- **Activated sites:** every domain with its activation time and last check; *Free slot* removes one domain so another site can use the slot.
- **Kill switch:** *Suspend* is reversible: sites stay listed and every check answers `license_suspended` until you activate again. *Cancel license* is final: status `cancelled`, every activated site removed, every check answers `license_cancelled`.
- **Edit:** customer, plan, site limit, expiry date or lifetime. **History:** every admin change with who made it and when.

**Security**

| | |
|---|---|
| Passwords | `password_hash()` with Argon2id (bcrypt cost 12 where PHP lacks Argon2), rehashed on sign-in when that changes. At least 12 characters mixing three character types, or 20+. Created only through `bin/admin-user.php`; no password or hash is in the repository. |
| Brute force | 5 failed sign-ins from one IP, or 20 for one username, within 15 minutes lock the sign-in (even with the right password) until the window passes. Unknown usernames take the same time and get the same message. Failures are logged in `logs/error.log`; `php bin/admin-user.php unlock` clears them. |
| Session | Own cookie name, HttpOnly, Secure, SameSite=Strict, limited to the admin folder; strict mode; new session id at sign-in; ends after 30 minutes idle or 12 hours; stored in `sessions/` outside public_html. |
| CSRF | A per-session token on every form, checked on every POST, plus an Origin/Referer same-host check. Every change is a POST followed by a redirect. |
| Validation | Every field is checked on the server (plan, site limit 1–100000, email, dates, expiry not in the past, payment method from the list, lengths). All output is HTML-escaped. |
| Screenshots | PNG, JPG, WebP or PDF up to 5 MB, recognised by their content (a PHP file named `.png` is refused), saved under a random name in `uploads/` outside public_html, and shown only to a signed-in admin with a sandboxing Content-Security-Policy. |
| Headers | Strict CSP (no inline script or style), `X-Frame-Options: DENY`, `nosniff`, `noindex`, `no-store`. |

**Set it up on Hostinger** (after the API deployment above)

1. **Database.** A fresh install already has the admin tables in `sql/schema.sql`. If you imported the Phase 1 schema before, import `sql/migrations/002_admin_panel.sql` once in phpMyAdmin.
2. **Files.** Upload the new `src/Admin/`, `bin/admin-user.php` and the updated files to `license-server/`, and upload `public/admin/` to `public_html/license/admin/` (with its `.htaccess` and `assets/`). Re-upload `public/.htaccess` too: it now leaves `admin/` alone.
3. **Folders.** Create `license-server/uploads/` and `license-server/sessions/` (permissions 700). Add the `admin` block from `config.sample.php` to your `config.php` if you want to change any default; without it the defaults apply.
4. **Your admin account.** Over SSH:
   ```bash
   cd ~/domains/mcp.trickysofttech.com/license-server && php bin/admin-user.php create yourname
   ```
   It asks for the password twice without showing it. Without SSH: run `php bin/admin-user.php hash` on your own computer (it needs only PHP, not the database), then in phpMyAdmin run the `INSERT` it prints.
5. **Upload size.** hPanel > Advanced > PHP Configuration: make sure `upload_max_filesize` and `post_max_size` are at least 6M.
6. **Sign in** at `https://mcp.trickysofttech.com/license/admin/`.
7. **Optional, recommended:** if your IP is fixed, uncomment the `Require ip` lines in `public_html/license/admin/.htaccess` so nobody else even sees the sign-in page.

Admin accounts: `php bin/admin-user.php create|password|delete|list|unlock|hash`.

## Managing licenses (command line)

```bash
php bin/license-admin.php create --plan=standard --email=a@b.com --name="Ali" --expiry=2027-12-31
php bin/license-admin.php create --plan=custom --limit=50 --email=agency@b.com --status=active
php bin/license-admin.php show TST-XXXX-XXXX-XXXX
php bin/license-admin.php list --status=pending
php bin/license-admin.php payment-add TST-XXXX-XXXX-XXXX --method=jazzcash --note="TRX 998877"
php bin/license-admin.php payment-approve 1        # also activates a pending license
php bin/license-admin.php status TST-XXXX-XXXX-XXXX suspended
php bin/license-admin.php expiry TST-XXXX-XXXX-XXXX 2028-12-31   # renew (re-activates an expired license)
php bin/license-admin.php plan   TST-XXXX-XXXX-XXXX premium
php bin/license-admin.php remove-site TST-XXXX-XXXX-XXXX old-site.com
```

Plans: `basic` = 1 site, `standard` = 5, `premium` = 25, `custom` = the `--limit` you give. New licenses start as `pending` unless `--status=active`. `expiry_date` is inclusive (a license expiring 2027-12-31 works all of that day, UTC); no expiry means lifetime.

## Plugin auto-update

Active, licensed sites can update from the dashboard — no manual zip upload.

How it works:

- The plugin calls `POST /update-check` (signed, like the other routes) with its
  current version. Only an **active, activated** license is told about an update.
- If a newer version exists, the response carries a **short-lived (2 h) signed
  download link** bound to that license. WordPress downloads the zip from
  `GET /?download=plugin&…`, which re-checks the license is active and streams the
  zip. Suspending or cancelling a license stops downloads at once.

Publish a new version:

```bash
php bin/publish-release.php /path/to/tst-mcp-3.30.0.zip 3.30.0 \
    --requires=6.9 --tested=7.1 --requires-php=8.1 --changelog="What changed."
```

This copies the zip into `releases/` (kept **outside** `public_html`) and writes
`releases/manifest.json`. The zip's top folder must be `rankorbit-mcp/`, like a
normal plugin zip. Set `public_base_url` in `config.php` to this server's public
URL so the download links are correct.

## Testing locally

```bash
php bin/generate-keypair.php --dir=/tmp/tst-keys
# test config: copy config.sample.php, point it at a TEST database and /tmp/tst-keys, set require_https => false
TST_LICENSE_CONFIG=/path/test-config.php PHP_CLI_SERVER_WORKERS=8 php -S localhost:9090 -t public public/index.php
TST_LICENSE_CONFIG=/path/test-config.php php tests/smoke-test.php http://localhost:9090
```

Admin panel test (needs an admin user in the test database):

```bash
TST_LICENSE_CONFIG=/path/test-config.php php bin/admin-user.php create testadmin
TST_LICENSE_CONFIG=/path/test-config.php php tests/admin-test.php http://localhost:9090 testadmin 'the-password'
```

`php -S` does not read `.htaccess`, so for a local test use a small router that sends `/admin/…` to `public/admin/index.php` and everything else to `public/index.php`.

The smoke test covers activation, the slot limit message, dev hosts, validate, deactivate, pending/suspended/expired licenses, signature tampering, the parallel last-slot race and the 30-day cleanup. It deletes its own rows, but never point it at the production database.

## Security notes

- Never commit `config/config.php`, `keys/private.key`, `public/app-root.php`, `uploads/` or `sessions/` (all git-ignored).
- The private key is read only by the server; the plugin gets only `public.key`.
- Keys are random from a 32-character alphabet (no 0/O/1/I), about 60 bits, and the API is rate-limited per IP.
- The `staging.` / `dev.` exemption is a business choice: anyone can name a production site `dev.something.com` to skip the limit. Remove those prefixes from `dev_domains` if that becomes a problem.
- Database errors and stack traces go only to `logs/error.log`.
