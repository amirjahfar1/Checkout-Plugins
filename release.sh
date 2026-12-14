#!/usr/bin/env bash
# Usage: ./release.sh <main|sub|all>
# Publishes a GitHub release with the plugin zip. Sites that auto-update install it, so test first.
# The code must be committed and pushed. See Docs/RELEASES.md.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT"
REPO="amirjahfar1/Checkout-Plugins"

release() {
  local key="$1" dir="$2" main="$3" constant="$4" asset="$5" heading="$6" title="$7"
  local version tag tmp

  version="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$dir/$main" | tr -d '[:space:]')"
  tag="$key-v$version"
  [[ -n "$version" ]] || { echo "No version found in $main"; exit 1; }
  grep -q "'$constant', '$version'" "$dir/$main" || { echo "$constant does not match $version"; exit 1; }
  [[ -z "$(git status --porcelain -- "$dir" Docs/CHANGELOG.md)" ]] || { echo "Commit $dir and Docs/CHANGELOG.md first."; exit 1; }
  git fetch -q origin main
  git merge-base --is-ancestor HEAD origin/main || { echo "Push to GitHub first."; exit 1; }
  if gh release view "$tag" -R "$REPO" >/dev/null 2>&1; then
    echo "$tag is already released. Bump the version first."; exit 1
  fi

  while IFS= read -r -d '' file; do
    ssh -o BatchMode=yes siteground 'php -l' < "$file" >/dev/null || { echo "Syntax error: $file"; exit 1; }
  done < <(find "$dir" -name '*.php' -print0)

  # The zip and notes go to a new temporary folder, which the system cleans up.
  tmp="$(mktemp -d)"
  git archive --format=zip --prefix="$dir/" -o "$tmp/$asset" "HEAD:$dir"
  awk -v h="$heading" -v v="### $version" '
    index($0, h) == 1 { s = 1; next }
    s && /^## / { exit }
    s && $0 == v { p = 1; next }
    p && /^### / { exit }
    p' Docs/CHANGELOG.md > "$tmp/notes.md"

  gh release create "$tag" "$tmp/$asset" -R "$REPO" --target "$(git rev-parse HEAD)" --title "$title $version" --notes-file "$tmp/notes.md"
  echo "==> Released $tag"
}

main_release() { release main "Main Domain 3.0" main-domain-checkout.php WCDC_VERSION main-domain-checkout.zip "## Main Domain Checkout" "Main Domain Checkout"; }
sub_release()  { release sub  "Sub Domin 3.0"   sub-domain-checkout.php  WCPDC_VERSION sub-domain-checkout.zip  "## Sub Domain Checkout"  "Sub Domain Checkout"; }

case "${1:-}" in
  main) main_release ;;
  sub)  sub_release ;;
  all)  sub_release; main_release ;;
  *) echo "Usage: $0 <main|sub|all>"; exit 1 ;;
esac
