# Server setup: app.trickysofttech.com

Do this once over SSH on Hostinger. Afterwards every push to the deploy branch
is live on `https://app.trickysofttech.com` within about a minute.

| | Live (do not touch) | Cloud platform (new) |
|---|---|---|
| Repository | `abdullahsaleemseo/tst-mcp` | `abdullahsaleemseo/tstapp` |
| Deploy branch | `claude/jolly-feynman-yawqw4` | **`claude/cool-darwin-tjnry7`** |
| Server checkout | the existing live working dir | `~/tst-cloud-src` |
| Deploy script / cron | `~/deploy.sh` | `~/deploy-cloud.sh` |
| Database | live license DB | a **new** DB, e.g. `u…_tstcloud` |
| Signing keys | live `private.key` | a **new** keypair |

`tstapp` is **public**: the server clones it without a deploy key, and no
secret may ever be committed to it. All secrets below live only on the server.

In every command, replace `u000000000` with your Hostinger user (run `whoami`).

---

## Part A: Phase 0 (subdomain, database, deploy)

### A1. Subdomain, SSL, database (hPanel)

1. **Domains → Subdomains**: create `app` on `trickysofttech.com`. Note the folder
   hPanel makes for it, e.g. `/home/u000000000/domains/trickysofttech.com/public_html/app`
   or `/home/u000000000/domains/app.trickysofttech.com/public_html`. Below it is `APP_DOCROOT`.
2. **Security → SSL**: make sure `app.trickysofttech.com` has a certificate.
3. **Databases → MySQL Databases**: create a NEW database + user, e.g.
   `u000000000_tstcloud`. Do not reuse the live license database. Import nothing.
4. **Advanced → PHP Configuration**: PHP 8.1 or newer (8.3 recommended).

### A2. Checkout and docroot (SSH)

```bash
git clone -b claude/cool-darwin-tjnry7 https://github.com/abdullahsaleemseo/tstapp.git ~/tst-cloud-src
```

Set `APP_DOCROOT` to the folder from A1, then swap it for a symlink to the app's `public/`:

```bash
APP_DOCROOT=/home/u000000000/domains/trickysofttech.com/public_html/app
```

```bash
mv "$APP_DOCROOT" "$APP_DOCROOT.orig" && ln -s ~/tst-cloud-src/public "$APP_DOCROOT"
```

### A3. Config and signing keys (SSH)

```bash
cd ~/tst-cloud-src && cp config/config.sample.php config/config.php && chmod 600 config/config.php
```

```bash
nano ~/tst-cloud-src/config/config.php
```

Fill in `db` → `name`, `user`, `pass` from A1. Leave the rest for now (Part B adds Google).

```bash
cd ~/tst-cloud-src && php bin/generate-keypair.php && chmod 600 keys/private.key
```

This is a NEW keypair for the cloud platform. Never copy the live `private.key` here.

### A4. Tables (SSH)

```bash
cd ~/tst-cloud-src && php bin/migrate.php
```

Expected: `applied 001_schema`, `applied 003_cloud_platform`, `applied 004_cloud_access`.

### A5. Deploy script and crons

```bash
cp ~/tst-cloud-src/deploy/deploy-cloud.sh ~/deploy-cloud.sh && chmod +x ~/deploy-cloud.sh
```

Check which PHP the shell uses (it must be 8.1+):

```bash
php -v
```

hPanel → **Advanced → Cron Jobs** → add two custom jobs. Keep the live `~/deploy.sh` cron exactly as it is.

Every minute (deploy):

```
* * * * * /home/u000000000/deploy-cloud.sh >/dev/null 2>&1
```

Once a day (cleanup), e.g. 03:17:

```
17 3 * * * php /home/u000000000/tst-cloud-src/bin/cron.php >/dev/null 2>&1
```

If `php -v` showed an old version, put the full path of PHP 8.x in both lines
(e.g. `PHP_BIN=/opt/alt/php83/usr/bin/php /home/u000000000/deploy-cloud.sh` and
`/opt/alt/php83/usr/bin/php /home/u000000000/tst-cloud-src/bin/cron.php`).
Each deploy writes a line to `~/deploy-cloud.log`.

### A6. Check Phase 0

Open `https://app.trickysofttech.com/health.php`:

```json
{ "ok": true, "app": "tst-cloud-platform", "git": { "branch": "claude/cool-darwin-tjnry7", "commit": "…" }, "db": "ok", "migrations": 4 }
```

- `commit` = the latest commit on the branch, and it changes within a minute of each push.
- `db: not_configured` → A3 missing. `db: error` → wrong DB name/user/password.

---

## Part B: Phase 1 (Google, accounts, dashboard, MCP)

### B1. Google Cloud: one read-only service account (browser, ~10 min)

1. https://console.cloud.google.com → create a project, e.g. `tst-mcp-cloud`.
2. **APIs & Services → Library**: enable **Google Search Console API**,
   **Google Analytics Data API**, **Google Analytics Admin API**.
3. **IAM & Admin → Service Accounts → Create**: name `tst-reader`. Grant it **no**
   project roles. Do **not** enable domain-wide delegation.
4. Open it → **Keys → Add key → JSON**. A file downloads. This key can read every
   client that adds it, so treat it like a password.

### B2. Put the key on the server (never in the repo)

From your own computer (replace the file name):

```bash
ssh u000000000@YOUR_HOST "mkdir -p ~/secrets && chmod 700 ~/secrets"
```

```bash
scp ~/Downloads/tst-mcp-cloud-xxxx.json u000000000@YOUR_HOST:~/secrets/tst-reader.json
```

On the server:

```bash
chmod 600 ~/secrets/tst-reader.json
```

### B3. Config: Google + live license key

```bash
nano ~/tst-cloud-src/config/config.php
```

Copy the `live_license` and `google` blocks from `config/config.sample.php` if
your `config.php` is older than them, then set:

- `google.service_account_json` → `/home/u000000000/secrets/tst-reader.json`
- `google.transport` → `'curl'` (never `'fake'` on the server)
- `live_license.public_key` → the live server's PUBLIC key (one line of base64).
  It is the content of the live server's `license-server/keys/public.key`, the same
  value as `EMCP_Tools_License::PUBLIC_KEY` in the plugin. Print it with (adjust the path):

```bash
cat ~/path/to/live/license-server/keys/public.key
```

  Only the public key. Never copy the live `private.key`.

Check that the server can sign in to Google:

```bash
cd ~/tst-cloud-src && php bin/cloud-admin.php sa-email
```

It prints `tst-reader@….iam.gserviceaccount.com`. That is the email every client adds.

### B4. Create your first agency account

```bash
cd ~/tst-cloud-src && php bin/cloud-admin.php create-agency "Tricky Soft Tech" you@example.com
```

It asks for the owner's password (12+ characters, mixed). Then sign in at
`https://app.trickysofttech.com/dashboard/`.

### B5. Try it end to end

1. **Sites → Add client → Add a site** with the domain and its TST MCP license key.
   It is verified against the live license server (read-only).
2. In that site's Search Console and GA4, add the service account email
   (Search Console: Settings → Users and permissions → Restricted;
   GA4: Admin → Property access management → Viewer).
3. Open the site → **Find properties** → **Connect**. The dashboard shows 28-day totals.
4. **API & MCP → New token**, then in Claude Code:

```bash
claude mcp add --transport http tst-cloud https://app.trickysofttech.com/mcp --header "Authorization: Bearer tstc_YOUR_TOKEN"
```

   Cursor / other clients: MCP URL `https://app.trickysofttech.com/mcp`, header
   `Authorization: Bearer tstc_…`. (claude.ai web connectors need OAuth, which comes later.)

### Useful commands

```bash
cd ~/tst-cloud-src && php bin/cloud-admin.php list
```

```bash
tail -n 50 ~/deploy-cloud.log ~/tst-cloud-src/logs/error.log
```
