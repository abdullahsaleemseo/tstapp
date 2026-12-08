# One-time server setup: app.trickysofttech.com

Do this once over SSH on Hostinger. Afterwards every push to the cloud branch is
live on `https://app.trickysofttech.com` within about a minute.

| | Live (do not touch) | Cloud platform (new) |
|---|---|---|
| Repository | `abdullahsaleemseo/tst-mcp` | `abdullahsaleemseo/tstapp` |
| Branch | `claude/jolly-feynman-yawqw4` | `claude/cool-darwin-tjnry7` |
| Server checkout | the existing live working dir | `~/tst-cloud-src` |
| Deploy script / cron | `~/deploy.sh` | `~/deploy-cloud.sh` |
| Database | live license DB | a **new** DB (e.g. `u…_tstcloud`) |
| Signing keys | live `private.key` | a **new** keypair |

> **Why a different repository?** The cloud platform is developed in `tstapp`
> (the repository this build session can push to). That keeps it even more
> isolated: nothing about the live repo, branch or folder changes.
> `tstapp` is **public**, so the server can clone it without a deploy key —
> which is also why no secret may ever be committed to it.

Replace `u000000000` below with your Hostinger user (`whoami` over SSH).

## 1. Subdomain + SSL

1. hPanel → **Domains → Subdomains**: create `app` on `trickysofttech.com`.
   Note the folder hPanel creates for it (usually
   `~/domains/trickysofttech.com/public_html/app` or
   `~/domains/app.trickysofttech.com/public_html`). Call it `<APP_DOCROOT>`.
2. hPanel → **Security → SSL**: make sure `app.trickysofttech.com` has a certificate
   (the app refuses plain HTTP).

## 2. Database

hPanel → **Databases → MySQL Databases**: create a **new** database and user
(e.g. `u000000000_tstcloud`). Do **not** reuse the live license database.
You do not import anything: `bin/migrate.php` creates the tables.

## 3. Checkout

```bash
git clone https://github.com/abdullahsaleemseo/tstapp.git ~/tst-cloud-src
```

```bash
cd ~/tst-cloud-src && git checkout claude/cool-darwin-tjnry7
```

## 4. Point the subdomain at the checkout

The docroot becomes a symlink to `cloud-platform/public` (same symlink pattern
the live site uses). Move hPanel's empty folder aside first:

```bash
mv <APP_DOCROOT> <APP_DOCROOT>.orig && ln -s ~/tst-cloud-src/cloud-platform/public <APP_DOCROOT>
```

`public/index.php` finds the app one folder up through the symlink, so no
`app-root.php` is needed.

## 5. Config + keys (secrets — server only, git-ignored)

```bash
cd ~/tst-cloud-src/cloud-platform && cp config/config.sample.php config/config.php
```

Edit `config/config.php`: database name, user and password from step 2. The
sample already has `server_id => app.trickysofttech.com`,
`public_base_url => https://app.trickysofttech.com` and its own admin cookie.

```bash
php bin/generate-keypair.php && chmod 600 keys/private.key
```

This is a **new** keypair for the cloud platform. Do not copy the live
`private.key` here.

## 6. Create the tables and an admin

```bash
php bin/migrate.php
```

```bash
php bin/admin-user.php create yourname
```

## 7. Deploy script + cron

```bash
cp ~/tst-cloud-src/deploy/deploy-cloud.sh ~/deploy-cloud.sh && chmod +x ~/deploy-cloud.sh
```

hPanel → **Advanced → Cron Jobs** → add a custom job, every minute:

```
* * * * * ~/deploy-cloud.sh >/dev/null 2>&1
```

Leave the existing live `~/deploy.sh` cron exactly as it is.

If `php` over SSH is not PHP 8.1+, set the full path in the cron line, e.g.
`* * * * * PHP_BIN=/opt/alt/php83/usr/bin/php ~/deploy-cloud.sh >/dev/null 2>&1`.
Each deploy is logged to `~/deploy-cloud.log`.

## 8. Verify (Phase 0 done)

Open `https://app.trickysofttech.com/health.php`. Expected:

```json
{ "ok": true, "app": "tst-cloud-platform", "git": { "branch": "claude/cool-darwin-tjnry7", "commit": "…" }, "db": "ok", "migrations": 3 }
```

- `commit` should match the latest commit on the branch; after the next push it
  should change within ~1 minute.
- `db: not_configured` → step 5 is missing; `db: error` → wrong DB credentials.
- Admin panel: `https://app.trickysofttech.com/admin/`.
- API (same as live, separate data):
  `curl -s -X POST https://app.trickysofttech.com/validate -H 'Content-Type: application/json' -d '{"license_key":"TST-AAAA-AAAA-AAAA","domain":"example.com"}'`
  → a signed `invalid_key` answer means the API runs.
