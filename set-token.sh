#!/usr/bin/env bash
# Usage: ./set-token.sh
# Asks for the GitHub token once (hidden) and saves it on both sites, so they can download updates
# from the private repository. The token is never written to a file or shown on screen.
set -euo pipefail

REPO="amirjahfar1/Checkout-Plugins"

echo "Create a token: https://github.com/settings/personal-access-tokens/new"
echo "  Repository access: Only select repositories -> Checkout-Plugins"
echo "  Permissions: Contents -> Read-only"
echo
printf 'Paste the token and press Enter (it stays hidden): '
IFS= read -rs TOKEN
echo
[[ -n "$TOKEN" ]] || { echo "Nothing pasted. Nothing changed."; exit 1; }

code="$(printf 'Authorization: Bearer %s\n' "$TOKEN" | curl -s -o /dev/null -w '%{http_code}' -H @- "https://api.github.com/repos/$REPO/releases?per_page=1")"
[[ "$code" == "200" ]] || { echo "GitHub refused this token (HTTP $code). Nothing changed."; exit 1; }

save() {
  local site="$1" option="$2"
  printf '%s' "$TOKEN" | ssh -o BatchMode=yes siteground "cd ~/www/$site/public_html && wp option update $option --autoload=no >/dev/null"
  echo "Saved on $site"
}

save main.aamirali.com wcdc_github_token
save sub.aamirali.com wcpdc_github_token
echo "Done. Open the Updates tab on each site and press Check for updates."
