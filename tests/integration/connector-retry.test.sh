#!/usr/bin/env bash
#
# connector-retry.test.sh — the connector sends a Hub call once more when the Hub never answered
# it, and only when that is safe: against lib/fake-hub.php on the dev box, so no real Hub is
# called and nothing is ordered or spent. Each case gets its own fake Hub, its plan of answers,
# and a run of connector-retry.test.php.
#
# Usage: ./connector-retry.test.sh [case ...]   (default: all)
# Each run has its own folder on the dev box, so runs of different cases can go side by side.
#
# Env overrides: WHMCS_DEV_SSH_KEY, WHMCS_DEV_SSH_HOST, PARTNER_REPO (the connector to test,
# default <Vh root>/VpnHood.WHMCS.Partner).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
VH_ROOT="$(cd "$REPO_ROOT/.." && pwd)"

. "$REPO_ROOT/scripts/dev-server.sh"  # the dev WHMCS's names, from <Vh root>/.user/whmcs/dev.env
SSH_KEY="$WHMCS_DEV_SSH_KEY"
SSH_HOST="$WHMCS_DEV_SSH_HOST"
PARTNER_REPO="${PARTNER_REPO:-$VH_ROOT/VpnHood.WHMCS.Partner}"
# tests run ONLY against the dev box — never production (account.vpnhood.com)
case "${SSH_HOST:-}${WHMCS_DEV_URL:-}" in *account.vpnhood.com*) echo "!! REFUSED: production host detected" >&2; exit 1;; esac
case "${SSH_HOST:-}" in *"$WHMCS_DEV_SSH_USER@"*) ;; *) echo "!! REFUSED: only $WHMCS_DEV_SSH_USER@… (the dev box) is allowed, got: $SSH_HOST" >&2; exit 1;; esac

[ -f "$SSH_KEY" ] || { echo "SSH key not found: $SSH_KEY" >&2; exit 1; }
SSH=(ssh -i "$SSH_KEY" -o BatchMode=yes -o ConnectTimeout=15 "$SSH_HOST")
SCP=(scp -i "$SSH_KEY" -q)
LIB="$PARTNER_REPO/modules/servers/vpnhoodpartner/lib"
RUN="tmp/vhretry-$$-$RANDOM"

# name | the fake Hub's plan | its address: http (the fake Hub, started now), late (the fake Hub,
# started 1.5 s after the first attempt), none (nothing listens), https (the fake Hub, which answers
# no TLS handshake), cert (this box's own web server by IP: a certificate the client refuses)
# (tls-stall takes about 23 s, late-page about 52 s, budget about 60 s)
ALL_CASES=(
  'late-server|[]|late'
  'no-server|[]|none'
  'tls-stall|["stall","stall"]|https'
  'cert-refused|[]|cert'
  'page-then-ok|["page503","ok"]|http'
  'page-twice|["page503","page503"]|http'
  'late-page|["late503"]|http'
  'budget|["mid503","hang"]|http'
  'cut-200|["cut200","ok"]|http'
  'hub-error|["hub503"]|http'
  'order-unknown-hub|["page503"]|http'
  'order-plain-hub|["ok-plain","page503"]|http'
  'order-keyed-hub|["ok","page503","ok"]|http'
  'order-without-key|["ok","page503"]|http'
  'key-not-string|["ok","page503"]|http'
  'no-answer|["close","ok"]|http'
  'no-answer-order|["close"]|http'
  'waf-page|["page403"]|http'
  'suspend-page|["page503"]|http'
  'action-wins|["ok"]|http'
)

"${SSH[@]}" "mkdir -p ~/$RUN/lib ~/$RUN/connector"
trap '"${SSH[@]}" "rm -rf ~/$RUN" || true' EXIT
"${SCP[@]}" "$SCRIPT_DIR/lib/common.php" "$SCRIPT_DIR/lib/fake-hub.php" "$SSH_HOST":"$RUN"/lib/
"${SCP[@]}" "$SCRIPT_DIR/connector-retry.test.php" "$SSH_HOST":"$RUN"/
"${SCP[@]}" "$LIB/HubClient.php" "$LIB/HubApiException.php" "$SSH_HOST":"$RUN"/connector/

# a case asked for by a name that does not exist fails the run, rather than running nothing
for wanted in "$@"; do
  known=0
  for entry in "${ALL_CASES[@]}"; do [ "${entry%%|*}" = "$wanted" ] && known=1; done
  [ "$known" = 1 ] || { echo "!! unknown case '$wanted'" >&2; exit 1; }
done

FAILED=0
for entry in "${ALL_CASES[@]}"; do
  IFS='|' read -r name plan start <<< "$entry"
  if [ $# -gt 0 ] && [[ " $* " != *" $name "* ]]; then continue; fi
  echo "== $name"
  # shellcheck disable=SC2016
  "${SSH[@]}" "bash -s -- '$name' '$plan' '$start' '$RUN'" <<'REMOTE' || FAILED=1
set -u
name=$1 plan=$2 start=$3
cd ~/"$4"
dir=$PWD/run-$name
mkdir -p "$dir" && printf '%s' "$plan" > "$dir/plan.json"
port=$((20000 + RANDOM % 10000))
while ss -ltn | grep -q ":$port "; do port=$((20000 + RANDOM % 10000)); done
hub=""
base="http://127.0.0.1:$port"
case $start in
  http|https) php lib/fake-hub.php "$port" "$dir" & hub=$!; sleep 0.5; base="$start://127.0.0.1:$port" ;;
  # counted from the test's first attempt (it touches "started"), not from WHMCS's boot
  late) (while [ ! -f "$dir/started" ]; do sleep 0.1; done; sleep 1.5; exec php lib/fake-hub.php "$port" "$dir") & hub=$! ;;
  cert) base="https://$(hostname -I | awk '{print $1}')" ;;
esac
php connector-retry.test.php "$name" "$base" "$dir"; result=$?
[ -n "$hub" ] && { kill "$hub" 2>/dev/null; wait "$hub" 2>/dev/null; }
exit $result
REMOTE
done

[ "$FAILED" = "0" ] && echo "== all cases passed" || echo "== SOME CASES FAILED" >&2
exit "$FAILED"
