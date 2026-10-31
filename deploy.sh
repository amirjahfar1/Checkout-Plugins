#!/usr/bin/env bash
# Usage: ./deploy.sh <main|sub|all> [--dry-run]
# Uploads each plugin to its own SiteGround subdomain over SSH (host alias: siteground).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
REMOTE_BASE="www"

deploy() {
  local local_dir="$1" site="$2" dry="$3"
  local dest="$REMOTE_BASE/$site/public_html/wp-content/plugins/$local_dir/"
  dest="${dest// /\\ }"   # remote shell splits on spaces, so escape them
  echo "==> $local_dir  ->  $site"
  rsync -avz --delete $dry \
    --exclude '.DS_Store' --exclude '.git' --exclude '*.zip' --exclude 'docs/' \
    -e ssh "$ROOT/$local_dir/" "siteground:$dest"
}

target="${1:-}"; dry=""
[[ "${2:-}" == "--dry-run" ]] && dry="--dry-run"

case "$target" in
  main) deploy "Main Domain 3.0" "main.aamirali.com" "$dry" ;;
  sub)  deploy "Sub Domin 3.0"   "sub.aamirali.com"  "$dry" ;;
  all)  deploy "Main Domain 3.0" "main.aamirali.com" "$dry"
        deploy "Sub Domin 3.0"   "sub.aamirali.com"  "$dry" ;;
  *) echo "Usage: $0 <main|sub|all> [--dry-run]"; exit 1 ;;
esac
