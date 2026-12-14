# Checkout Plugins — project instructions

Two WordPress/WooCommerce checkout plugins, each deployed to its own SiteGround subdomain.

| Local folder | Site | Remote path |
|---|---|---|
| `Main Domain 3.0/` | main.aamirali.com | `www/main.aamirali.com/public_html/wp-content/plugins/Main Domain 3.0/` |
| `Sub Domin 3.0/` | sub.aamirali.com | `www/sub.aamirali.com/public_html/wp-content/plugins/Sub Domin 3.0/` |

Each plugin goes ONLY to its own site. Never cross-deploy.

## Connection
- SSH alias `siteground` in `~/.ssh/config` (key `~/.ssh/siteground_ed25519`, no password). WP-CLI is on the server.
- Never ask for, print or store passwords or keys.

## Versioning (every change)
- On EVERY change to a plugin, bump that plugin's version (patch for fixes, minor for features, major for breaking changes) — only the plugin that changed.
- Update all three places together so they never disagree:
  1. `Version:` in the main file header (`main-domain-checkout.php` / `sub-domain-checkout.php`)
  2. the version constant (`WCDC_VERSION` in Main, `WCPDC_VERSION` in Sub)
  3. `Stable tag:` in `readme.txt`, plus a changelog line in `readme.txt` if it has a changelog section
- Current versions: Main Domain 3.0 = 2.1.0, Sub Domin 3.0 = 2.1.0 (keep this line updated after each bump).
- After each change, tell the user the new version, e.g. "Main: 2.1.0 → 2.1.1" with a one-line summary of what changed.

## Deploy workflow
- Use `./deploy.sh <main|sub|all> [--dry-run]`. It uses rsync, so only changed files are transferred.
- After every code change, ask the user: "Plugin update kar doon?" (say which plugin/site). Do NOT upload without a yes.
- When the user says yes ("kar do"): deploy only the plugin(s) that were changed in this session, to their respective site. If both changed, deploy both (`all`).
- Do a `--dry-run` first only if the change includes deletions or renames; otherwise deploy directly.
- After deploying, report which site(s) and how many files were sent.
- `deploy.sh` excludes `docs/`, `*.zip`, `.git`, `.DS_Store` and uses `--delete` inside the plugin folder only.

## Style
- User writes in Roman Urdu; reply in Roman Urdu, short and clear.

## Testing and changes (important)
- Do NOT start WordPress Playground, WP test sites, or any local WordPress/PHP-WASM server to test. The user tests manually on the live subdomains and reports what to change.
- The only allowed check before a deploy is a PHP syntax check (lint) of the changed files. Never claim a feature "works" from reading code alone; say what was changed and that it still needs the user's manual test.
- Workflow for a reported change: (1) read the code involved, (2) make the smallest correct fix, (3) lint, (4) tell the user what changed in 2-4 lines, (5) ask "Plugin update kar doon?" per the deploy rules above.
- Admin UI uses its own scoped design system (`.wcpdc-*` / `.wcdc-*` in `assets/css/admin.css`). The CSS is printed inline on the plugin's own admin screens only (detected by the `page` query argument, not the hook suffix). Keep it free of external fonts/libraries so nothing is loaded on the storefront.
- Menus: each plugin has its own top-level admin menu (Sub Domain Checkout with a Transactions sub-item, Main Domain Checkout). Activating a plugin redirects once to its settings page.
- Keep plugin changes in sync across the protocol: if the token/payload format changes, update both plugins and `docs/PROTOCOL.md` in each.

## Versions and file hygiene
- Every deploy bumps the version of each plugin that changed: patch for fixes/UI tweaks (2.1.1 -> 2.1.2), minor for new features (2.1.x -> 2.2.0). Never redeploy under the same version.
- Bump in TWO places per plugin: the `Version:` line in the main plugin file header and the `WCDC_VERSION` / `WCPDC_VERSION` constant right below it (they are used as the asset cache-buster). Then add an entry to `Docs/CHANGELOG.md`. The version is shown in the header of each plugin's admin pages (`v2.x.y` badge next to the title), so the user can see which version is running.
- Current: Main Domain Checkout 2.12.0 (`main-domain-checkout.php`), Sub Domain Checkout 2.14.0 (`sub-domain-checkout.php`).
- Plugin folders contain runtime files only: main file, `includes/`, `assets/`, `templates/` (if used), `uninstall.php`. No readme.txt, .pot, docs, zips, notes or backups inside them. Documentation lives in `Docs/` at the project root (PROTOCOL.md, setup guides, CHANGELOG.md). Delete a file from the plugin folder when nothing loads it; `deploy.sh` uses `--delete`, so the live site follows.

## GitHub
- Repository: https://github.com/amirjahfar1/Checkout-Plugins (branch `main`). It holds both plugin folders, `Docs/`, `deploy.sh` and `CLAUDE.md`. Zips and `.DS_Store` are ignored.
- Push to GitHub ONLY when the user says so (for example "github py update kro"). Never push on your own, and never as part of a deploy.
- When asked: make sure versions and `Docs/CHANGELOG.md` are current, run the lint and the missing-file check, then `git add -A`, commit with a short message that names the plugin versions (for example "Main 2.8.0, Sub 2.9.2: <summary>"), and `git push origin main`. Tell the user the commit and what was pushed.
- Never commit passwords, keys, tokens or the `~/.ssh` folder. Do not force-push.

## Releases (auto-update)
- Installed sites update from GitHub releases. Steps and rules: `Docs/RELEASES.md`. Run `./release.sh <main|sub|all>` ONLY when the user asks for a release.
