# TST MCP — Cloud Platform

The cloud platform for **TST MCP by Tricky Soft Tech**, served at
`https://app.trickysofttech.com`. It starts as a copy of the live license server
(`abdullahsaleemseo/tst-mcp` → `license-server/`) and grows the server-side
features from the plan in [`docs/cloud-platform-handoff.md`](docs/cloud-platform-handoff.md):
accounts and dashboard, GSC/GA4 through one service account, impact
attribution and reporting.

The live product at `mcp.trickysofttech.com` is not touched by anything here.

| Folder | What |
|---|---|
| `cloud-platform/` | The PHP app (copy of `license-server/` + migrations + new modules). Its `public/` is the subdomain's docroot. |
| `deploy/` | `deploy-cloud.sh` (per-minute deploy) and [`SERVER-SETUP.md`](deploy/SERVER-SETUP.md) (one-time Hostinger setup). |
| `docs/` | The build plan / handoff. |

## How changes go live

```
push to claude/cool-darwin-tjnry7
  → ~/deploy-cloud.sh (cron, every minute) fetches + resets ~/tst-cloud-src
  → runs cloud-platform/bin/migrate.php
  → app.trickysofttech.com serves it  (check /health.php for the live commit)
```

## Roadmap

- **Phase 0 — Clone + wire deploy** ← current
- Phase 1 — GSC/GA4 read via service account, tenants, domain binding, MCP read tools
- Phase 2 — Impact attribution (`seo_snapshot`, follow-ups at +3/+7/+28 days)
- Phase 3 — Branded monthly PDF reports
- Phase 4 — Server-brain migration (playbooks/workflows server-side)
- Phase 5 — Agency depth (approvals, seats, audit log)

## Rules

- Never commit secrets: `cloud-platform/config/config.php`, `keys/`, service-account JSON (all git-ignored). **This repository is public.**
- Never change plugin internal identifiers (`EMCP_Tools_`, `emcp_tools`, `emcp-tools`, tool names); no emcp/rankorbit branding shown to users.
- The cloud platform may only *read* the live license API; it never writes to the live license system.
