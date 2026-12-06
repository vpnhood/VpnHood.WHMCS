#!/usr/bin/env bash
#
# Runner for its namesake .test.php — see that file for the contract.
#
# Needs the project default and two other brands. The test creates disposable partner records
# and terminates the two orders it places.
#
# Env overrides: WHMCS_DEV_SSH_KEY, WHMCS_DEV_SSH_HOST

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
VH_ROOT="$(cd "$REPO_ROOT/.." && pwd)"

. "$REPO_ROOT/scripts/dev-server.sh"  # the dev WHMCS's names, from <Vh root>/.user/whmcs/dev.env
SSH_KEY="$WHMCS_DEV_SSH_KEY"
SSH_HOST="$WHMCS_DEV_SSH_HOST"
# tests and dev deploys run ONLY against the dev box — never production (account.vpnhood.com)
case "${SSH_HOST:-}${SITE_URL:-}${WHMCS_DEV_URL:-}" in *account.vpnhood.com*) echo "!! REFUSED: production host detected" >&2; exit 1;; esac
case "${SSH_HOST:-}" in *"$WHMCS_DEV_SSH_USER@"*) ;; "") ;; *) echo "!! REFUSED: only $WHMCS_DEV_SSH_USER@… (the dev box) is allowed, got: $SSH_HOST" >&2; exit 1;; esac

[ -f "$SSH_KEY" ] || { echo "SSH key not found: $SSH_KEY" >&2; exit 1; }
SSH=(ssh -i "$SSH_KEY" -o BatchMode=yes -o ConnectTimeout=15 "$SSH_HOST")

echo "== Running brands test on the dev box"
remote_dir=$("${SSH[@]}" 'mkdir -p ~/tmp && mktemp -d tmp/vh-brands.XXXXXXXX')
[[ "$remote_dir" =~ ^tmp/vh-brands\.[[:alnum:]]{8}$ ]]
trap '"${SSH[@]}" "rm -rf -- \"$remote_dir\""' EXIT
"${SSH[@]}" "mkdir -- \"$remote_dir/lib\""
scp -i "$SSH_KEY" -q "$SCRIPT_DIR/lib/common.php" "$SSH_HOST:$remote_dir/lib/"
scp -i "$SSH_KEY" -q "$SCRIPT_DIR/brands.test.php" "$SSH_HOST:$remote_dir/"
"${SSH[@]}" "php \"$remote_dir/brands.test.php\""
