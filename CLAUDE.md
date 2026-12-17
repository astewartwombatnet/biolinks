# CLAUDE.md: BioLinks, WombatNET fork

## What this repository is

WombatNET is a rural connectivity provider in the Wellington region. This repository is its private fork of BioLinks (upstream: `github.com/JeremieSamson/biolinks`, GPLv2 or later, by Jérémie Samson), a self-hosted "link in bio" page for WordPress with click and view stats, five templates and scheduled links. The fork's own remote is `origin` (`astewartwombatnet/biolinks`).

The fork adds an **Instagram post grid**: staff link Instagram posts to their own destination in the admin, and the public page shows the linked posts as tappable tiles. The Instagram feature is the point of the fork. Never remove it, and never "restore" upstream behaviour that contradicts it (for example the upstream rule of zero external HTTP).

Keep the upstream credit: the plugin header names Jérémie Samson as author and links the upstream repository, README.md credits him, readme.txt links the upstream repository, and `LICENSE` stays GPLv2.

Design and history: `docs/superpowers/specs/2026-12-16-instagram-post-grid-design.md` (spec, approved by Alex Stewart) and `docs/superpowers/plans/2026-12-16-instagram-post-grid.md` (plan). The spec says schema 3; the code is on schema 4 (see below). Unified login support (1.4.0): `docs/superpowers/specs/2026-12-16-unified-login-design.md` (spec, approved by Alex Stewart) and `docs/superpowers/plans/2026-12-17-unified-login.md` (plan).

## Never published to WordPress.org

The fork is installed by hand on WombatNET's site and is never pushed to WordPress.org, its SVN, or the upstream GitHub repository. The header `Update URI: false` in `biolinks.php` stops WordPress offering the WordPress.org BioLinks update over the fork, which would wipe the Instagram code. Keep it. Plugin Check flags it (`plugin_updater`), so `.github/workflows/ci.yml` excludes that one check. `tests/integration/test-fork-identity.php` pins the header, the version and the "(WombatNET)" plugin name.

## Network rule

The public page makes **no third-party request**: everything it loads, Instagram images included, comes from the site itself. Visitors get no cookies and no `sessionStorage`.

Server side, exactly two places may reach the network, both for the Instagram sync:

1. `includes/class-biolinks-instagram.php` (`BioLinks_Instagram`), which calls `graph.instagram.com` and `graph.facebook.com` only;
2. one `download_url()` inside `BioLinks_Sync::import_image()`, which copies post images from Instagram's CDN. It only accepts https URLs whose host is or ends in `cdninstagram.com` or `fbcdn.net` (`BioLinks_Sync::IMAGE_HOSTS`), with no explicit port.

`.github/scripts/check-no-network.sh` enforces this (it fails if the client file names any other host or scheme, and it also catches `wp_safe_remote_*`, `WP_Http`, `Requests`, sockets, curl, and external `url(`, `src=` or `fetch(` in PHP, JS and CSS). Do not add a third exception, a CDN, analytics or any other outside call. The access token is never printed, logged or put in an exception message; token and URL parameters carry `#[\SensitiveParameter]`.

## Instagram feature in brief

- **Files:** `includes/class-biolinks-instagram.php` (API client and `BioLinks_Instagram_Exception`: codes 190 and 102 mean the token was rejected, code 10 and 200 to 299 a missing permission), `includes/class-biolinks-sync.php` (sync, image import, token renewal, cron), `includes/class-biolinks-posts-admin.php` (Instagram tab and admin-wide health notice), the post grid in `templates/page.php` and `templates/common.css`, and the Appearance toggles in `includes/class-biolinks-admin.php`.
- **Data:** table `{prefix}biolinks_ig_media` (one row per Instagram post: `ig_id`, caption, `media_type`, `image_url`, `posted_at`, `attachment_id`, `link_id`, `label`, `on_instagram`, `synced_at`, `image_failed_at`). A linked post is a row in `{prefix}biolinks_links` with `link_type = 'post'`, so the click beacon, scheduling and Stats work unchanged. The Page tab never lists or edits post links.
- **Config keys** (in `{prefix}biolinks_config`): `ig_token`, `ig_token_kind`, `ig_account_id`, `ig_username`, `ig_token_expires`, `ig_token_saved_at`, `ig_last_sync`, `ig_last_error`, `show_buttons`, `show_post_grid`. Options: `biolinks_schema_version`, `biolinks_ig_import_lock`. A failed connect is shown once from the transient `biolinks_ig_connect_error_<user id>`.
- **Sync:** cron hook `biolinks_ig_sync` (twice daily) and the Sync now button both call `BioLinks_Sync::sync_now()`, which renews the token if due, then reads the latest 50 posts (`MEDIA_LIMIT`) and imports up to 20 images per run (`IMPORT_BATCH`) into the media library, attached to the BioLinks page. Posts outside the feed get a fresh image URL from a single-item fetch first, because Instagram's image links expire. Failed imports are marked in `image_failed_at` and queue behind the others. A post Instagram sends with no image at all (a video without a cover, a withheld `media_url`) is checked again at most once a day (`BioLinks_DB::NO_IMAGE_RECHECK`) and the admin says so plainly. The import lock times out after 10 minutes. Stored posts are never deleted by a sync; a post gone from Instagram is flagged, not removed.
- **Token kinds:** staff paste a token from the Meta App Dashboard; there is no OAuth redirect and the app secret is never stored. A new Meta app only offers "API setup with Unified login", whose token is read on `graph.facebook.com/v27.0` (`BioLinks_Instagram::FACEBOOK_BASE`, kind `unified`); an older app's "API setup with Instagram login" token is read on `graph.instagram.com` (kind `instagram`). `BioLinks_Sync::connect()` probes Instagram first when the token starts with `IG`, Unified first otherwise, and tries the other host only when the first answers 190 or 102; any other error stops. It stores `ig_token_kind` and, for Unified, `ig_account_id` (the one account in `/me/assigned_instagram_accounts`, or the optional Instagram account ID field). An empty `ig_token_kind` on a site connected before 1.4.0 means `instagram`. Use `BioLinks_Sync::token_kind()` and `token_expiry()`, never the raw config values.
- **Token lifecycle:** `ig_token_expires` holds a Unix timestamp, `'never'`, or `''` (unknown). An Instagram login token is refreshed once at connect to learn its real expiry, falling back to 60 days, and renewed when it expires within 30 days and is at least a day old. A Unified token is never refreshed: its expiry is read once at connect with `debug_token` when Meta allows it, and a 190 or 102 from a real call is the signal it died. The admin warns when the last sync or renewal failed, a dated token expires within 7 days (Unified: "generate a new token", never "Sync now to renew"), or no sync has succeeded for 2 days. "Replace access token" keeps posts and links, also across kinds (a post whose ID is new but whose permalink matches a stored row is re-keyed, not duplicated); Disconnect keeps them too and clears the kind and account ID.
- **Schema 4:** `BioLinks_DB::SCHEMA_VERSION` is `'4'`. `maybe_upgrade()` runs on `init` at priority 1 and only runs `install_schema()` (dbDelta, config defaults, the v2 log backfill). It must not call `ensure_page()`: before `init`, `wp_insert_post()` fatals for lack of `$wp_rewrite`. `ensure_page()` runs on activation. `uninstall.php` drops every table, deletes the schema option and the import lock, and clears the cron hook; copied images stay in the media library.

## Tests and guards

The integration suite runs against real WordPress and MariaDB. `tests/bench/setup.sh` installs MariaDB with apt if it is missing, installs WordPress core and wp-cli with composer under `tests/bench/vendor/`, and symlinks this repository in as the plugin. Run as root in the dev container:

```bash
tests/run.sh              # every tests/integration/test-*.php
tests/run.sh sync         # only files matching *sync*
```

`run.sh` serves the bench with `php -S 127.0.0.1:8089` and runs each file with `wp eval-file`. A test file uses the helpers in `tests/integration/bootstrap.php` (`bl_assert`, `bl_assert_same`, `bl_reset`, `bl_stub_http`, `bl_http`) and must end with `bl_done()`. `bl_stub_http()` answers outgoing requests from routes and fails the test on any unrouted request, so tests never touch Instagram. `test-public-grid.php` also checks the hidden tiles in headless Chromium through Node's `playwright` when it is installed, and prints a SKIP line when it is not. The upstream "no automated tests" rule does not apply to this fork: add or update a test with every behaviour change.

Guards (the CI runs the same scripts; the i18n ones need wp-cli and gettext):

```bash
PATH=$PWD/tests/bench/vendor/bin:$PATH .github/scripts/check-all.sh
```

That runs `check-versions`, `check-no-network`, `check-no-emdash`, `check-js-translations`, `check-dist`, `check-pot-fresh` and `check-mo-fresh`. CI also lints every shipped PHP file on PHP 8.0 to 8.4 and runs WordPress Plugin Check on the staged plugin (0 ERROR expected; the DirectDatabaseQuery and InterpolatedNotPrepared warnings are structural). CI does not run the integration suite, so run it yourself.

## Release procedure (version X.Y.Z)

1. Bump the version in `biolinks.php` (header `* Version: X.Y.Z` and `define('BIOLINKS_VERSION', 'X.Y.Z')`) and in `readme.txt` (`Stable tag: X.Y.Z`, plus a `= X.Y.Z =` entry under both `== Changelog ==` and `== Upgrade Notice ==`). Update the expected version in `tests/integration/test-fork-identity.php`. `Tested up to:` lives in `readme.txt` only; `check-versions.sh` fails if it appears in the plugin header.
2. Run the full suite and every guard, then commit.
3. Build the ZIP from a copy staged with `.distignore`, which leaves out the repo-only files (tests, docs, `.github`, README.md, CLAUDE.md, screenshots):
   ```bash
   rm -rf /tmp/biolinks-build && mkdir -p /tmp/biolinks-build/biolinks
   rsync -a --exclude-from=.distignore ./ /tmp/biolinks-build/biolinks/
   (cd /tmp/biolinks-build && zip -rq biolinks.zip biolinks)
   ```
4. Install it on the site with Plugins > Add New > Upload Plugin, then "Replace current with uploaded".

No SVN, no WordPress.org, and no releases or tags on the upstream GitHub repository.

## Conventions that still hold

- **Superglobals:** always `wp_unslash()` before any `sanitize_*()`, `absint()` or `esc_url_raw()`.
- **Database:** tables are created with `dbDelta()` (require `ABSPATH . 'wp-admin/includes/upgrade.php'`): no `IF NOT EXISTS`, two spaces after `PRIMARY KEY`, `;` at the end of the statement. Write queries inline in the method that runs them so Plugin Check can follow them, and interpolate table names only from `$wpdb->prefix` variables.
- **No `%i` placeholders:** they need WordPress 6.2, and the floor is 5.9 (`Requires at least` in `biolinks.php`). Use `%s` with `esc_sql()` or a prefix-built table name.
- **Escaping:** numbers go through `esc_html()` with an explicit string cast; allowed HTML goes through `wp_kses()` with a strict attribute whitelist.
- **i18n:** text domain `biolinks`. Do not call `load_plugin_textdomain()`. Every placeholder in a translated string gets a `/* translators: */` comment.
- **JS strings:** never a user-facing literal in `assets/*.js`. Use `__('...', 'biolinks')` (the `__` shim at the top of `assets/admin.js` falls back to the identity if `wp.i18n` is missing), declare `wp-i18n` as a dependency and call `wp_set_script_translations()`. For inline JS built in PHP (the dashboard widget), put already translated strings in the `wp_json_encode()` payload.
- **Public beacons never use a nonce.** The BioLinks page sits behind page caches, and a nonce printed in it expires after a day, which silently dropped every click until upstream 1.2.0. `biolinks_click` and `biolinks_view` check the `Origin` header instead, ignore bots, and rate limit clicks to one per IP and link per 60 seconds. Views are page views, not unique visitors, because visitors get no cookie.
- **Link scheduling** is applied in the browser by `assets/front.js` from `data-start` and `data-end` (UTC timestamps), so a cached page stays right; the server only drops links that have already ended. Upcoming buttons, section titles and post tiles are rendered with `hidden`, and `templates/common.css` must keep hiding `[hidden]` on each of them, because their own `display` rule would otherwise win.
- **Template CSS is inlined:** `BioLinks_Front` reads `templates/<template>.css` plus `templates/common.css` into an inline style, so optimisation plugins cannot strip it.
- **Footer credit is opt-in:** `show_credit` defaults to `'0'`; when on, the page links "BioLinks" to `https://symfolidity.com/biolinks` (upstream's site) with `target="_blank" rel="noopener"`.
- **No support banner:** the upstream banner asking for a WordPress.org review (and its `enable_credit`, `dismiss_support` and `snooze_support` actions) was removed in the fork. Existing sites may still hold its config keys `support_dismissed`, `support_snooze_until` and `activated_at`; nothing reads them, and they are left in place. `tests/integration/test-admin-banner.php` checks the banner stays gone.
- **Code style:** no PHPDoc and no comments that restate the code; a comment explains a why. Classes are `BioLinks_*`, global functions `biolinks_*`, and globals in `uninstall.php` are prefixed `biolinks_`.
- **No em dashes or en dashes** in user-facing text (readme.txt, README.md, admin UI, `.po`/`.pot`) or in this file. `check-no-emdash.sh` enforces it.

## Translations

`languages/` holds `biolinks.pot` and the fr_FR and de_DE catalogues (`.po`, `.mo`, and one JS `.json` each). After adding or changing strings, use the bench wp-cli from the repository root:

```bash
export PATH=$PWD/tests/bench/vendor/bin:$PATH
wp i18n make-pot . languages/biolinks.pot --slug=biolinks --domain=biolinks \
  --exclude=assets/vendor --package-name="BioLinks" --allow-root
wp i18n update-po languages/biolinks.pot languages/ --allow-root
# translate any new msgstr you can, then compile every catalogue:
for po in languages/biolinks-*.po; do msgfmt -o "${po%.po}.mo" "$po"; done
# only when strings in assets/admin.js changed:
wp i18n make-json languages/ --allow-root
```

WordPress looks for the JS translations under `biolinks-<locale>-<md5 of "assets/admin.js">.json`, that is `biolinks-<locale>-558e5e2053e34e0b46c2256cfe60b60b.json`. Some wp-cli versions hash a truncated path instead (`assets/a.js`), and WordPress then silently serves English. Check the file names after `make-json` and rename if needed; `check-js-translations.sh` fails on a wrong name. WordPress inlines these translations with `setLocaleData`, so there is no HTTP request for the `.json` to look for.

`check-pot-fresh.sh` and `check-mo-fresh.sh` must pass after any string change.
