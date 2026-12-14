# Releases and auto-update

Each plugin is released on its own. Every site reads the releases of the public repository `amirjahfar1/Checkout-Plugins` itself.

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

## No GitHub token

The repository is public, so sites need no token. Keep secrets out of the code and the history.

GitHub allows 60 unauthenticated requests an hour from one server address; sites remember the answer for six hours.

Stores on versions older than 2.13.0 still ask the payment site (`POST /wp-json/wcpdc/v1/update`, signed with the store's secret, action `update`). Keep that route until none are left.
