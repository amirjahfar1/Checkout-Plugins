# Releases and auto-update

Each plugin is released on its own. The payment site reads the GitHub releases of `amirjahfar1/Checkout-Plugins`; stores ask the payment site.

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

## Who needs a GitHub token

Only the payment site. Stores get their updates through it, using the connection they already have, so a new store needs nothing extra.

1. Run `./set-token.sh` once (or paste the token in the payment site's Updates tab, or define `WCPDC_GITHUB_TOKEN` in its `wp-config.php`). Token: fine-grained, only `Checkout-Plugins`, Contents: Read-only.
2. When the token expires, run `./set-token.sh` again. Until then no site can update.

The payment site answers `POST /wp-json/wcpdc/v1/update` (signed with the store's secret, action `update`) with the newest `main-v` version and, on install, GitHub's short-lived download address. A store only downloads addresses that belong to this repository.
