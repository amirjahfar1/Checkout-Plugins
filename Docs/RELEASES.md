# Releases and auto-update

Each plugin is released on its own. Sites read the GitHub releases of `amirjahfar1/Checkout-Plugins`.

| Plugin | Tag | Zip |
|---|---|---|
| Main Domain Checkout | `main-v2.11.0` | `main-domain-checkout.zip` |
| Sub Domain Checkout | `sub-v2.13.0` | `sub-domain-checkout.zip` |

## Steps for a new version

1. Change the code, bump the version (header and constant), add the CHANGELOG entry.
2. Test on your own sites: `./deploy.sh <main|sub|all>`.
3. Commit and push to GitHub.
4. Release: `./release.sh <main|sub|all>`.

After step 4, sites with "Update automatically" on install it within about a day. "Check for updates" (plugin settings, Updates tab) installs it at once.

## Rules

* Version numbers only go up. A released version is never changed; fix it with a new patch release.
* Both plugins talk to each other, and sites update at different times. A new version must still work with the previous version of the other plugin (add fields, do not rename or remove them). If that is impossible, raise the major version and update all sites by hand.
* To undo a bad release, release the old code under a higher version number. Deleting a release does not downgrade sites.

## Once per site

1. Install the plugin once by hand (or `deploy.sh`) at version 2.11.0 / 2.13.0 or later.
2. Private repository: run `./set-token.sh` once (it asks for the token and saves it on both sites). For another site, create a fine-grained token at GitHub, Settings, Developer settings. Repository access: only `Checkout-Plugins`. Permissions: Contents, Read-only. Paste it in the plugin's Updates tab, or add `define( 'WCDC_GITHUB_TOKEN', '...' );` (Sub: `WCPDC_GITHUB_TOKEN`) to `wp-config.php`.
3. Anyone who can read that token can read the whole repository. Do not give it to sites you do not control.
