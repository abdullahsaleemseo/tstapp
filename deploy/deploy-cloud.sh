#!/bin/bash
# Per-minute deploy for app.trickysofttech.com (TST MCP cloud platform).
#
# Install on the Hostinger server as ~/deploy-cloud.sh (chmod +x) and add the
# cron job:   * * * * * ~/deploy-cloud.sh >/dev/null 2>&1
#
# Completely separate from the live ~/deploy.sh: different repository
# (abdullahsaleemseo/tstapp), different branch, different folder, different DB.
# Secrets (cloud-platform/config/config.php, keys/, logs/, sessions/, uploads/)
# are git-ignored, so `git reset --hard` never touches them.

REPO_DIR="${REPO_DIR:-$HOME/tst-cloud-src}"
BRANCH="${BRANCH:-claude/cool-darwin-tjnry7}"
PHP_BIN="${PHP_BIN:-php}"
LOG="${LOG:-$HOME/deploy-cloud.log}"
LOCK="$HOME/.deploy-cloud.lock"

cd "$REPO_DIR" 2>/dev/null || exit 0

# Never run two deploys at once (a slow fetch can outlast a minute).
exec 9>"$LOCK"
flock -n 9 || exit 0

git fetch origin "$BRANCH" --quiet 2>>"$LOG" || exit 0
OLD=$(git rev-parse HEAD 2>/dev/null)
NEW=$(git rev-parse "origin/$BRANCH" 2>/dev/null) || exit 0
[ "$OLD" = "$NEW" ] && exit 0

git reset --hard "origin/$BRANCH" --quiet 2>>"$LOG" || exit 1
echo "$(date -u '+%F %T') deployed ${NEW:0:12} (was ${OLD:0:12})" >>"$LOG"

# Apply new database migrations (needs cloud-platform/config/config.php).
if [ -f cloud-platform/config/config.php ]; then
	"$PHP_BIN" cloud-platform/bin/migrate.php >>"$LOG" 2>&1
fi
