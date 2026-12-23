#!/usr/bin/env bash
#
# Runner for its namesake .test.php — see that file for the contract.
#
# The partner's cron creates again a service whose order the Hub did not answer (the connector's
# hooks.php, AfterCronJob), on the dev WHMCS, in two parts:
#   fake   every rule, against lib/fake-hub.php: no real Hub is called and nothing is spent.
#   cron   one order through WHMCS's own cron and the dev WHMCS's own Hub.
#          ⚠ Spends reseller (test) credit and provisions a real token, terminated at the end.
# Needs the fixtures (tests/bootstrap/init-skeleton.sh) and the connector's working tree deployed
# (scripts/deploy-dev.sh partner). Removes the orders it places here.
#
# Usage: ./connector-wait.test.sh [fake|cron]   (default: both)
#
# Env overrides: WHMCS_DEV_SSH_KEY, WHMCS_DEV_SSH_HOST

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
VH_ROOT="$(cd "$REPO_ROOT/.." && pwd)"

. "$REPO_ROOT/scripts/dev-server.sh"  # the dev WHMCS's names, from <Vh root>/.user/whmcs/dev.env
SSH_KEY="$WHMCS_DEV_SSH_KEY"
SSH_HOST="$WHMCS_DEV_SSH_HOST"
# tests run ONLY against the dev box — never production (account.vpnhood.com)
case "${SSH_HOST:-}${WHMCS_DEV_URL:-}" in *account.vpnhood.com*) echo "!! REFUSED: production host detected" >&2; exit 1;; esac
case "${SSH_HOST:-}" in *"$WHMCS_DEV_SSH_USER@"*) ;; *) echo "!! REFUSED: only $WHMCS_DEV_SSH_USER@… (the dev box) is allowed, got: $SSH_HOST" >&2; exit 1;; esac

[ -f "$SSH_KEY" ] || { echo "SSH key not found: $SSH_KEY" >&2; exit 1; }
PART="${1:-both}"
case "$PART" in fake|cron|both) ;; *) echo "Usage: $0 [fake|cron]" >&2; exit 2 ;; esac
SSH=(ssh -i "$SSH_KEY" -o BatchMode=yes -o ConnectTimeout=15 "$SSH_HOST")

"${SSH[@]}" 'rm -rf ~/tmp/vhwait && mkdir -p ~/tmp/vhwait/lib'
trap '"${SSH[@]}" "rm -rf ~/tmp/vhwait" || true' EXIT
scp -i "$SSH_KEY" -q "$SCRIPT_DIR/lib/common.php" "$SCRIPT_DIR/lib/fake-hub.php" "$SSH_HOST":tmp/vhwait/lib/
scp -i "$SSH_KEY" -q "$SCRIPT_DIR/connector-wait.test.php" "$SSH_HOST":tmp/vhwait/

FAILED=0
[ "$PART" = cron ] || "${SSH[@]}" 'bash -s' <<'REMOTE' || FAILED=1
set -u
cd ~/tmp/vhwait
# The dev WHMCS's own cron runs every five minutes, with the real Hub: a service waiting at that
# moment would be ordered there. The test takes about a minute, so it starts clear of the next run.
left=$((300 - $(date +%s) % 300))
if [ "$left" -lt 120 ] || [ "$left" -gt 285 ]; then
  wait=$(((left + 15) % 300)); echo "== waiting $wait s, past the dev cron's next run"; sleep "$wait"
fi
port=$((20000 + RANDOM % 10000))
while ss -ltn | grep -q ":$port "; do port=$((20000 + RANDOM % 10000)); done
echo '[]' > plan.json
php lib/fake-hub.php "$port" "$PWD" & hub=$!
sleep 0.5
php connector-wait.test.php fake "$PWD" "http://127.0.0.1:$port"; result=$?
kill "$hub" 2>/dev/null; wait "$hub" 2>/dev/null
exit $result
REMOTE

[ "$PART" = fake ] || "${SSH[@]}" "WEBROOT='$WHMCS_DEV_WEBROOT' bash -s" <<'REMOTE' || FAILED=1
set -u
cd ~/tmp/vhwait
php connector-wait.test.php cron-order "$PWD" || exit 1
(cd "$WEBROOT/crons" && php -q cron.php skip --ProcessCreditCardPayments >/dev/null) # as the dev box's crontab runs it
php connector-wait.test.php cron-check "$PWD"
REMOTE
exit "$FAILED"
