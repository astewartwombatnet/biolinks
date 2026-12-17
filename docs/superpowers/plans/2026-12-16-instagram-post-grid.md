# Instagram Post Grid Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let staff attach links to WombatNET's Instagram posts in WordPress, and show those posts as a tappable grid on the BioLinks public page.

**Architecture:** A small Instagram API client (`BioLinks_Instagram`) feeds a sync service (`BioLinks_Sync`) that stores posts in a new `biolinks_ig_media` table and copies their images into the media library. A linked post owns a row in the existing links table with `link_type = 'post'`, so the existing click beacon and Stats tab count it with no new tracking code. A new admin class (`BioLinks_Posts_Admin`) adds an "Instagram" tab; `templates/page.php` renders the grid.

**Tech Stack:** PHP 8.0+, WordPress 5.9+, MariaDB, vanilla JS. Tests run against a real WordPress on a local bench (MariaDB from apt, WordPress core and wp-cli from Composer, `php -S`), driven by `wp eval-file`.

**Spec:** `docs/superpowers/specs/2026-12-16-instagram-post-grid-design.md`

## Global Constraints

- PHP 8.0 floor, WordPress 5.9 floor (no `%i` placeholders; use `%s` plus `esc_sql()` or interpolated table names as the codebase does).
- Every superglobal goes through `wp_unslash()` before any `sanitize_*()`, `absint()` or `esc_url_raw()`.
- Class names `BioLinks_*`; no PHPDoc or trivial comments.
- No em dashes or en dashes in any user-facing string (CI: `.github/scripts/check-no-emdash.sh`).
- The only outbound HTTP allowed is from `includes/class-biolinks-instagram.php` (to `graph.instagram.com`) and image downloads in `BioLinks_Sync::import_image()` via `download_url()`. The public page makes no third-party requests.
- Public click and view beacons stay nonce-free (cached page).
- The access token is never echoed to any page, notice, log or exception message.
- Plugin version becomes `1.3.0`, plugin header gains `Update URI: false` so WordPress never offers the WordPress.org BioLinks update over this fork.
- Sync constants: 50 posts per sync, 20 image imports per run, cron `twicedaily`, token refreshed when it expires within 30 days and is at least 24 hours old, admin warning when expiry is within 7 days.

## Review Focus

- Token expired or revoked (Graph error code 190) during a cron sync: public page unchanged, no post marked missing, `ig_last_error` set, admin notice shown. Test in Task 4.
- Sync only sees the latest 50 posts: an older linked post must not be flagged "no longer on Instagram". Test in Task 4.
- Instagram unreachable (`WP_Error` from HTTP): nothing in the table changes, error recorded, cron does not fatal. Test in Task 4.
- A linked post whose image failed to import, or whose attachment someone deleted from the media library: hidden from the public page (no broken image) and re-imported on the next sync. Tests in Task 2 and Task 4.
- Pasted token with stray whitespace or a wrong token: whitespace is trimmed, a wrong token is not stored and the admin sees Instagram's reason. Test in Task 4.

---

### Task 1: Test bench and fork identity

**Files:**
- Create: `tests/bench/composer.json`, `tests/bench/setup.sh`, `tests/run.sh`, `tests/integration/bootstrap.php`, `tests/integration/test-fork-identity.php`, `.gitignore`
- Modify: `biolinks.php`, `readme.txt`, `.github/scripts/check-no-network.sh`

**Interfaces:**
- Produces, in `tests/integration/bootstrap.php` (every later test starts with `require __DIR__ . '/bootstrap.php';` and ends with `bl_done();`):
  - `bl_assert(bool $condition, string $message): void`
  - `bl_assert_same(mixed $expected, mixed $actual, string $message): void`
  - `bl_done(): void` prints `ok <n> assertions` or the failures, and `exit(1)` on any failure
  - `bl_reset(): void` truncates every `biolinks_*` table, deletes attachments with meta `_biolinks_ig_id`, reruns `BioLinks_DB::maybe_upgrade()` after `delete_option('biolinks_schema_version')` so defaults return, clears `BioLinks_Sync::CRON_HOOK` (guard with `class_exists` until Task 4)
  - `bl_stub_http(array $routes): void` installs a `pre_http_request` filter. `$routes` maps a URL prefix to a callable `fn(string $url, array $args): array|WP_Error` returning `['code' => int, 'body' => string]`. Every request is appended to global `$bl_requests` as `['url' => ..., 'args' => ...]`. A request matching no route fails the test.
  - `bl_jpeg_response(): callable` returns a route callable that writes a 640x640 JPEG (GD `imagejpeg`) to `$args['filename']` when set, else into the body, with code 200
  - `bl_http(string $method, string $path, array $form = [], array $headers = []): array` real HTTP via curl against the bench URL, returns `['code' => int, 'body' => string]`
- `tests/run.sh [pattern]`: runs `setup.sh`, starts `php -S 127.0.0.1:8089 -t <core dir>` in the background (killed on exit), runs every `tests/integration/test-*<pattern>*.php` with `wp eval-file`, exits non-zero if any file fails.

- [ ] **Step 1: Write `tests/bench/composer.json` and `tests/bench/setup.sh`**

composer.json requires `johnpbloch/wordpress-core` (latest 6.x or newer) and `wp-cli/wp-cli-bundle`, installed into `tests/bench/vendor`. setup.sh is idempotent and does exactly this: install `mariadb-server` with apt if `mariadbd` is missing; start it; create database `biolinks_test` and user `bl`/`bl`; `composer install` in `tests/bench`; create `wp-config.php` in the core dir (`vendor/johnpbloch/wordpress-core`) pointing at that DB with `WP_DEBUG` true; symlink the repo root to `<core>/wp-content/plugins/biolinks`; `wp core install --url=http://127.0.0.1:8089 --title=Bench --admin_user=admin --admin_password=admin --admin_email=bench@example.test --skip-email` if not installed; `wp plugin activate biolinks`. Add `tests/bench/vendor/` to `.gitignore`.

- [ ] **Step 2: Write `bootstrap.php`, `run.sh` and the failing test `test-fork-identity.php`**

```php
<?php
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$data = get_plugin_data(WP_PLUGIN_DIR . '/biolinks/biolinks.php', false, false);
bl_assert_same('1.3.0', BIOLINKS_VERSION, 'version constant');
bl_assert_same('1.3.0', $data['Version'], 'header version');
bl_assert_same('false', $data['UpdateURI'], 'Update URI blocks WordPress.org updates');
bl_assert(str_contains($data['Name'], 'WombatNET'), 'plugin name marks the fork');
bl_done();
```

- [ ] **Step 3: Run it and confirm it fails**

Run: `tests/run.sh fork-identity`
Expected: FAIL on `version constant` (bench itself builds and the plugin activates).

- [ ] **Step 4: Update `biolinks.php` header and constant, `readme.txt`, and the CI network check**

Header: `Plugin Name: BioLinks (WombatNET)`, `Version: 1.3.0`, add `Update URI: false`; keep author and licence lines. `BIOLINKS_VERSION` to `1.3.0`. readme.txt: `Stable tag: 1.3.0`, a `= 1.3.0 =` changelog entry ("Instagram post grid: link Instagram posts from WordPress and show them as a grid on the page.") and an Upgrade Notice entry. In `check-no-network.sh`, exclude exactly `includes/class-biolinks-instagram.php` from `php_hits` and change its header comment to say the fork allows one Instagram client.

- [ ] **Step 5: Run tests and CI guards**

Run: `tests/run.sh && .github/scripts/check-versions.sh && .github/scripts/check-no-network.sh`
Expected: `ok 4 assertions`, all three guards print `ok`.

- [ ] **Step 6: Commit** (`chore: add WordPress test bench and mark the WombatNET fork`)

---

### Task 2: Storage for Instagram posts (schema v3)

**Files:**
- Modify: `includes/class-biolinks-db.php`, `uninstall.php`
- Test: `tests/integration/test-db-ig-media.php`

**Interfaces:**
- Consumes: bench helpers from Task 1.
- Produces (all `public static` on `BioLinks_DB`):
  - `SCHEMA_VERSION = '3'`; `table_ig_media(): string` (`{prefix}biolinks_ig_media`)
  - `upsert_ig_media(array $item): void` where `$item` has `ig_id, permalink, caption, media_type, image_url, posted_at` (UTC `Y-m-d H:i:s`). Insert, or update those fields plus `on_instagram = 1`, `synced_at = now (UTC)`. Never touches `attachment_id`, `link_id`, `label`.
  - `get_ig_media_list(): array` all rows, newest `posted_at` first, each with `link_url`, `click_count` from a LEFT JOIN on links (`link_url` is `null` when unlinked)
  - `get_ig_media(int $id): ?object` same shape, one row
  - `get_ig_media_needing_images(int $limit): array` rows with `image_url <> ''` and either `attachment_id = 0` or an attachment id with no matching `wp_posts` row; linked rows first, then newest first
  - `set_ig_media_attachment(int $id, int $attachment_id): void`
  - `mark_ig_media_presence(array $seen_ig_ids, string $oldest_seen_posted_at): int` sets `on_instagram = 1` for seen ids, `on_instagram = 0` for unseen rows with `posted_at >= $oldest_seen_posted_at`, returns how many went from 1 to 0
  - `attach_link_to_ig_media(int $media_id, string $url, string $label): int` creates (or updates) a links row with `link_type = 'post'`, `link_url = $url`, `link_name = $label !== '' ? $label : caption excerpt`, stores `link_id` and `label` on the media row, returns the link id. Caption excerpt: first line of caption, `wp_html_excerpt(..., 60, '...')`, falling back to `__('Instagram post', 'biolinks')`.
  - `detach_link_from_ig_media(int $media_id): void` calls `delete_link()` and resets `link_id = 0`, `label = ''`
  - `get_public_posts(): array` linked rows whose links row has `ends_at` null or in the future, newest first, with fields `link_id, link_url, link_name, label, caption, attachment_id`, excluding rows whose attachment does not exist (`attachment_id = 0` or no `wp_posts` row of type `attachment`)
- Changes to existing methods: `link_columns()` accepts `link_type` `'post'`; `get_all_links()` and `get_public_links()` add `WHERE link_type <> 'post'` (Page tab and button list never see posts); `link_exists()` accepts `'link'` or `'post'`; `get_clicks_per_link()` includes `'post'`.
- New config defaults in `install_schema()`: `ig_token, ig_username, ig_token_expires, ig_token_saved_at, ig_last_sync, ig_last_error` = `''`; `show_buttons, show_post_grid` = `'1'`.

Table (via `dbDelta`, same style as the others):

```sql
CREATE TABLE $ig (
    id int(11) NOT NULL AUTO_INCREMENT,
    ig_id varchar(64) NOT NULL,
    permalink varchar(500) NOT NULL DEFAULT '',
    caption text,
    media_type varchar(20) NOT NULL DEFAULT '',
    image_url text,
    posted_at datetime NOT NULL,
    attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
    link_id int(11) NOT NULL DEFAULT 0,
    label varchar(80) NOT NULL DEFAULT '',
    on_instagram tinyint(1) NOT NULL DEFAULT 1,
    synced_at datetime DEFAULT NULL,
    PRIMARY KEY  (id),
    UNIQUE KEY ig_id (ig_id),
    KEY posted_at (posted_at)
) $charset;
```

- [ ] **Step 1: Write the failing test `test-db-ig-media.php`**

Cases, each after `bl_reset()`:
- upsert twice with the same `ig_id` and a changed caption gives one row with the new caption; a set `attachment_id` survives the second upsert.
- `get_ig_media_list()` returns three upserted posts in `posted_at` descending order.
- `attach_link_to_ig_media($id, 'https://wombatnet.co.nz/plans', '')` creates a links row with `link_type === 'post'` and `link_name` equal to the caption's first line; `get_all_links()` and `get_public_links()` do not contain it; `link_exists($link_id)` is true; calling it again with label `'Check coverage'` updates the same link id and `link_name`.
- `get_public_posts()` is empty while `attachment_id` is 0; after `set_ig_media_attachment()` with a real attachment (create one with `wp_insert_attachment`) it returns the post; after `wp_delete_attachment($att, true)` it is empty again and `get_ig_media_needing_images(20)` returns that row first.
- `mark_ig_media_presence(['b'], '2026-12-01 00:00:00')` with rows `a` (2026-12-05), `b` (2026-12-03), `c` (2026-11-01): returns 1, `a` is `on_instagram = 0`, `c` stays 1.
- `detach_link_from_ig_media()` removes the links row and its logs, `link_id` back to 0, post gone from `get_public_posts()`.
- `BioLinks_DB::get_config('show_post_grid') === '1'` after reset.

- [ ] **Step 2: Run it and confirm it fails**

Run: `tests/run.sh db-ig-media`
Expected: FAIL, `Call to undefined method BioLinks_DB::upsert_ig_media()`.

- [ ] **Step 3: Implement the schema, the methods above, and the existing-method changes in `class-biolinks-db.php`**

- [ ] **Step 4: Drop the new table in `uninstall.php`**

Add `$biolinks_ig_table = $wpdb->prefix . 'biolinks_ig_media';` and its `DROP TABLE IF EXISTS` with the same phpcs ignores as the others. Copied images stay in the media library.

- [ ] **Step 5: Run tests**

Run: `tests/run.sh`
Expected: every file `ok`.

- [ ] **Step 6: Commit** (`feat(db): store Instagram posts and post links (schema v3)`)

---

### Task 3: Instagram API client

**Files:**
- Create: `includes/class-biolinks-instagram.php`
- Modify: `biolinks.php` (require it)
- Test: `tests/integration/test-instagram-client.php`

**Interfaces:**
- Produces:
  - `final class BioLinks_Instagram_Exception extends RuntimeException` with `is_auth_error(): bool` (true when the exception code is 190)
  - `class BioLinks_Instagram` with `API_BASE = 'https://graph.instagram.com'`, `MEDIA_FIELDS = 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp'`
  - `fetch_profile(string $token): array` returns `['id' => string, 'username' => string]` from `GET /me?fields=id,username`
  - `fetch_media(string $token, int $limit): array` returns up to `$limit` items shaped `['ig_id', 'caption', 'media_type', 'image_url', 'permalink', 'posted_at']`, starting at `GET /me/media?fields=MEDIA_FIELDS&limit=25` and following `paging.next` only while its host is `graph.instagram.com` and fewer than `$limit` items are collected. `image_url` is `thumbnail_url` for `VIDEO`, else `media_url`, else `''`. `posted_at` converts Instagram's `2026-12-10T03:15:00+0000` to UTC `Y-m-d H:i:s`. `caption` defaults to `''`.
  - `refresh_token(string $token): array` returns `['token' => string, 'expires_at' => int]` (now plus `expires_in`) from `GET /refresh_access_token?grant_type=ig_refresh_token&access_token=...`
- All requests use `wp_remote_get($url, ['timeout' => 15])`. Failures throw `BioLinks_Instagram_Exception`: `WP_Error` gives "Could not reach Instagram: <message>"; a JSON `error` object gives its `message` with its `code` as the exception code; anything else non-200 or non-JSON gives "Unexpected response from Instagram (HTTP <code>)". Messages never contain the URL or token.

- [ ] **Step 1: Write the failing test `test-instagram-client.php`**

Using `bl_stub_http()` with routes on `https://graph.instagram.com/`:
- `fetch_profile('tok')` returns `['id' => '178', 'username' => 'wombatnet']`.
- `fetch_media('tok', 50)` across two pages (first page 25 items with `paging.next`, second 10 items, no `next`) returns 35 items; a `VIDEO` item's `image_url` is its `thumbnail_url`; `posted_at` of `2026-12-10T03:15:00+0000` is `'2026-12-10 03:15:00'`; an item with no caption has `caption === ''`.
- `fetch_media('tok', 30)` stops at 30 and makes exactly 2 requests.
- a `paging.next` pointing at `https://evil.example/` is not requested.
- a 400 response `{"error":{"message":"Error validating access token","code":190}}` throws with `is_auth_error() === true` and that message; the message does not contain `'tok'`.
- a `WP_Error('http_request_failed', 'timed out')` throws "Could not reach Instagram: timed out" with `is_auth_error() === false`.
- `refresh_token('tok')` with body `{"access_token":"new","token_type":"bearer","expires_in":5184000}` returns `token === 'new'` and `expires_at` within 5 seconds of `time() + 5184000`.

- [ ] **Step 2: Run it and confirm it fails**

Run: `tests/run.sh instagram-client`
Expected: FAIL, `Class "BioLinks_Instagram" not found`.

- [ ] **Step 3: Implement `class-biolinks-instagram.php` and require it from `biolinks.php`**

- [ ] **Step 4: Run tests and the network guard**

Run: `tests/run.sh && .github/scripts/check-no-network.sh`
Expected: all `ok`.

- [ ] **Step 5: Commit** (`feat: Instagram API client`)

---

### Task 4: Sync, image import, token refresh and cron

**Files:**
- Create: `includes/class-biolinks-sync.php`
- Modify: `biolinks.php` (require, cron action, deactivation hook, schedule on activation when a token exists), `uninstall.php` (`wp_clear_scheduled_hook('biolinks_ig_sync')`)
- Test: `tests/integration/test-sync.php`

**Interfaces:**
- Consumes: `BioLinks_Instagram` (Task 3), `BioLinks_DB` ig methods (Task 2).
- Produces on `BioLinks_Sync`:
  - constants `CRON_HOOK = 'biolinks_ig_sync'`, `MEDIA_LIMIT = 50`, `IMPORT_BATCH = 20`, `REFRESH_WINDOW = 30 * DAY_IN_SECONDS`, `REFRESH_MIN_AGE = DAY_IN_SECONDS`, `WARN_WINDOW = 7 * DAY_IN_SECONDS`
  - `__construct(?BioLinks_Instagram $api = null)`
  - `connect(string $token): array` trims the token, calls `fetch_profile`, then stores `ig_token`, `ig_username`, `ig_token_saved_at = time()`, `ig_token_expires = time() + 60 * DAY_IN_SECONDS`, clears `ig_last_error`, calls `schedule()` and `run()`, returns the profile. If `fetch_profile` throws, it stores nothing except `ig_last_error` and rethrows. If the first `run()` throws, the connection stays stored, the error stays in `ig_last_error`, and `connect()` still returns the profile.
  - `disconnect(): void` clears the six `ig_*` config keys and calls `unschedule()`; posts, links and images stay.
  - `run(): array` returns `['fetched' => int, 'added' => int, 'missing' => int, 'imported' => int]`. Fetch `MEDIA_LIMIT` items, upsert each, `mark_ig_media_presence()` with the oldest fetched `posted_at` (skip when nothing fetched), then `import_image()` for `get_ig_media_needing_images(IMPORT_BATCH)`. Sets `ig_last_sync = time()` and clears `ig_last_error` on success. On `BioLinks_Instagram_Exception` it changes no rows, sets `ig_last_error` (for auth errors: "Instagram rejected the access token. Generate a new token in the Meta App Dashboard and paste it in the Instagram tab."), and rethrows. Throws immediately with a clear message when no token is stored.
  - `import_image(object $media): int` loads `wp-admin/includes/file.php`, `media.php`, `image.php`; `download_url($media->image_url, 30)`; `media_handle_sideload(['name' => 'instagram-' . $media->ig_id . '.jpg', 'tmp_name' => $tmp], 0)`; adds meta `_biolinks_ig_id`; sets the attachment on the row; returns the attachment id, or 0 after unlinking the temp file on any failure.
  - `maybe_refresh_token(): bool` refreshes only when a token exists, `ig_token_expires - time() < REFRESH_WINDOW` and `time() - ig_token_saved_at >= REFRESH_MIN_AGE`; stores the new token, `ig_token_expires` and `ig_token_saved_at`. Errors go to `ig_last_error` and return false.
  - `public static function token_needs_attention(): bool` true when a token exists and (`ig_last_error !== ''` or `ig_token_expires - time() < WARN_WINDOW`)
  - `public static function schedule(): void` (`wp_schedule_event(time() + HOUR_IN_SECONDS, 'twicedaily', CRON_HOOK)` when not scheduled), `unschedule(): void`, `cron_tick(): void` (refresh then run, catching every `Throwable`)

- [ ] **Step 1: Write the failing test `test-sync.php`**

Stub `graph.instagram.com` and an image host `https://scontent.example.test/` (`bl_jpeg_response()`). Cases, each after `bl_reset()`:
- `connect("  tok \n")` stores `ig_token === 'tok'`, `ig_username === 'wombatnet'`, schedules `CRON_HOOK`, and the first sync adds the stubbed posts and imports at most 20 images (`imported === min(20, count with image_url)`).
- a second `run()` with the same feed: `added === 0`, `imported` covers the rest; every row has an attachment whose meta `_biolinks_ig_id` matches.
- `connect('bad')` with a 190 error: throws, `ig_token === ''`, `ig_last_error` contains Instagram's message, nothing scheduled.
- Review Focus, token revoked: with a linked, imported post stored, a 190 on `/me/media` makes `run()` throw; the row count, `on_instagram` flags and `get_public_posts()` are unchanged; `ig_last_error` starts with "Instagram rejected the access token"; `token_needs_attention()` is true; `cron_tick()` with the same stub returns without throwing.
- Review Focus, unreachable: a `WP_Error` on `/me/media` leaves rows unchanged and sets `ig_last_error` to "Could not reach Instagram: ...".
- Review Focus, older posts: a linked post dated 2025-01-01 that is absent from a feed whose oldest item is 2026-06-01 keeps `on_instagram = 1`; a post dated 2026-07-01 absent from that feed gets `on_instagram = 0` and stays in `get_public_posts()` when linked.
- Review Focus, deleted image: after `wp_delete_attachment()` on a linked post's image, `run()` re-imports it and `get_public_posts()` returns it again.
- image download returning HTTP 404: `import_image()` returns 0 and leaves `attachment_id = 0`.
- `maybe_refresh_token()`: false (no request made) when `ig_token_saved_at` is now; with `ig_token_saved_at = time() - 2 * DAY_IN_SECONDS` and `ig_token_expires = time() + 10 * DAY_IN_SECONDS` it calls `/refresh_access_token` and stores the new token and expiry; false when expiry is 50 days away.
- `disconnect()` clears `ig_token` and the schedule but `get_ig_media_list()` still returns the rows.

- [ ] **Step 2: Run it and confirm it fails**

Run: `tests/run.sh sync`
Expected: FAIL, `Class "BioLinks_Sync" not found`.

- [ ] **Step 3: Implement `class-biolinks-sync.php`; wire `biolinks.php` and `uninstall.php`**

In `biolinks.php`: require the file, `add_action(BioLinks_Sync::CRON_HOOK, [BioLinks_Sync::class, 'cron_tick'])`, `register_deactivation_hook(__FILE__, [BioLinks_Sync::class, 'unschedule'])`, and in the activation path call `BioLinks_Sync::schedule()` when `ig_token` is set.

- [ ] **Step 4: Run tests**

Run: `tests/run.sh`
Expected: every file `ok`.

- [ ] **Step 5: Commit** (`feat: sync Instagram posts and copy their images locally`)

---

### Task 5: Admin "Instagram" tab

**Files:**
- Create: `includes/class-biolinks-posts-admin.php`
- Modify: `includes/class-biolinks-admin.php` (tab link and delegation), `biolinks.php` (require and instantiate inside `is_admin()`), `assets/admin.css`
- Test: `tests/integration/test-posts-admin.php`

**Interfaces:**
- Consumes: `BioLinks_Sync` (Task 4), `BioLinks_DB` ig methods (Task 2).
- Produces on `BioLinks_Posts_Admin`:
  - `__construct(?BioLinks_Sync $sync = null)` hooks `load-toplevel_page_biolinks` to `handle_request()` and `admin_notices` to `render_health_notice()`
  - `process_action(string $action, array $post): string` does the work for one `bl_action` and returns a notice code. Actions and codes: `ig_connect` (field `ig_token`) gives `connected` or `connect_failed`; `ig_disconnect` gives `disconnected`; `ig_sync` gives `synced` or `sync_failed`; `ig_save_link` (fields `media_id`, `link_url`, `label`) gives `link_saved`, `image_pending` (saved but the post has no image yet; it tries `import_image()` once first) or `invalid_url`; `ig_remove_link` (field `media_id`) gives `link_removed`. URLs pass `esc_url_raw($url, ['http', 'https'])`; empty after that means `invalid_url`. Labels pass `sanitize_text_field` and are cut to 80 characters.
  - `handle_request(): void` returns unless `$_POST['bl_action']` starts with `ig_`; checks `manage_options` and nonce `bl_ig_nonce` for action `biolinks_ig`; calls `process_action()` with the unslashed POST; redirects to `admin.php?page=biolinks&tab=instagram&ig_notice=<code>` (plus `&ig_edit=<id>` for `invalid_url`).
  - `render_tab(): void` renders, in order: the notice for `ig_notice` (failures show `ig_last_error`); when not connected, short setup steps (Business or Creator account, Meta app with "Instagram API with Instagram Login", "Generate access tokens", paste below) and a password-type token field; when connected, "Connected as @username", token expiry date, last sync time (`human_time_diff`), Sync now and Disconnect buttons; the edit panel when `ig_edit` is set (thumbnail, caption excerpt, "View on Instagram" link to `permalink`, URL and label fields, Save link, Remove link when linked); then the grid of `get_ig_media_list()`, each tile a link to `&ig_edit=<id>` showing the attachment thumbnail (else `image_url`, else a grey placeholder), a "Linked" badge with click count when linked, and a "Not on Instagram any more" badge when `on_instagram = 0`.
  - `render_health_notice(): void` prints a warning on any admin screen for `manage_options` users when `BioLinks_Sync::token_needs_attention()` is true, with `ig_last_error` (or "The Instagram connection expires on <date>.") and a link to the tab. Not shown on the Instagram tab itself.
- In `BioLinks_Admin::render_page()`: add the "Instagram" nav tab (`tab=instagram`) after Appearance, and render `$this->posts_admin->render_tab()` for it. `BioLinks_Admin` receives the `BioLinks_Posts_Admin` instance through its constructor.

- [ ] **Step 1: Write the failing test `test-posts-admin.php`**

Log in as admin (`wp_set_current_user(1)`), stub Instagram and images as in Task 4. Cases:
- `process_action('ig_connect', ['ig_token' => 'tok'])` returns `connected`; with a 190 stub returns `connect_failed`.
- `process_action('ig_save_link', ['media_id' => $id, 'link_url' => 'javascript:alert(1)', 'label' => ''])` returns `invalid_url` and creates no link.
- saving `https://wombatnet.co.nz/plans` with label `'Check coverage'` returns `link_saved` and the post appears in `get_public_posts()` with label `'Check coverage'`.
- saving a link on a post whose image download 404s returns `image_pending` and the post is absent from `get_public_posts()`.
- `ig_remove_link` returns `link_removed` and the post leaves `get_public_posts()`.
- rendering `render_tab()` into an output buffer while connected contains `@wombatnet`, the Sync now button, one tile per stored post, and never contains the token string.
- with `ig_last_error` set, `render_health_notice()` output contains the error; with no token it outputs nothing.

- [ ] **Step 2: Run it and confirm it fails**

Run: `tests/run.sh posts-admin`
Expected: FAIL, `Class "BioLinks_Posts_Admin" not found`.

- [ ] **Step 3: Implement `class-biolinks-posts-admin.php`, the tab wiring and grid styles**

Grid styles in `assets/admin.css`: `.bl-ig-grid` with `grid-template-columns: repeat(auto-fill, minmax(140px, 1fr))`, square tiles (`aspect-ratio: 1; object-fit: cover`), badges absolutely positioned top left. All strings through `__()`/`esc_html_e()` with the `biolinks` domain, no dashes.

- [ ] **Step 4: Run tests, then check the tab by hand**

Run: `tests/run.sh`
Expected: every file `ok`.
Then with the bench server up, log in at `http://127.0.0.1:8089/wp-admin` (admin/admin), seed posts with a stubbed sync via `wp eval-file`, and take a Playwright screenshot of `admin.php?page=biolinks&tab=instagram` at deviceScaleFactor 1 to confirm the grid, badges and edit panel render.

- [ ] **Step 5: Commit** (`feat(admin): Instagram tab to link posts`)

---

### Task 6: Public post grid, layout toggles and click counting

**Files:**
- Modify: `templates/page.php`, `templates/common.css`, `assets/front.js`, `includes/class-biolinks-admin.php` (Appearance "Layout" section and its save)
- Test: `tests/integration/test-public-grid.php`

**Interfaces:**
- Consumes: `BioLinks_DB::get_public_posts()` (Task 2), `BioLinks_Front::link_href()` (existing; works on a public post row because it has `link_url` and `link_name`).
- Produces: markup the click beacon relies on:
  `<div class="biolinks-posts">` containing per post `<a class="biolinks-post" href="<link_href>" target="_blank" rel="noopener noreferrer" data-id="<link_id>">` + `wp_get_attachment_image($attachment_id, 'medium', false, ['class' => 'biolinks-post-image', 'alt' => <alt>, 'loading' => 'lazy'])` + `<span class="biolinks-post-label">` only when `label !== ''`. Alt is the caption's first line cut to 120 characters, else the label, else "Instagram post".
- Layout: the buttons block (`.biolinks-links`) renders only when `show_buttons === '1'`; the grid renders below it only when `show_post_grid === '1'` and there are public posts.
- Appearance tab: new "Layout" section with checkboxes `show_buttons` ("Show buttons") and `show_post_grid` ("Show Instagram post grid"), saved in the existing `save_appearance` branch as `'1'`/`'0'`.
- `front.js`: the click listener selector becomes `.biolinks-link, .biolinks-social, .biolinks-post`.

- [ ] **Step 1: Write the failing test `test-public-grid.php`**

Seed two linked, imported posts (one with label `'Check coverage'`, one without) and one unlinked post, plus one ordinary button link. Use `bl_http('GET', <page path>)` against the bench server. Cases:
- the page contains exactly two `class="biolinks-post"` anchors, newest first, each `data-id` equal to its link id and `href` equal to its URL; the label span appears once with `Check coverage`; the unlinked post's caption appears nowhere.
- the page contains no `graph.instagram.com`, `cdninstagram` or `scontent` URL (images come from `/wp-content/uploads/`).
- with `show_buttons = '0'` the ordinary button is absent and the grid present; with `show_post_grid = '0'` the grid is absent and the button present.
- `bl_http('POST', '/wp-admin/admin-ajax.php', ['action' => 'biolinks_click', 'link_id' => <post link id>], ['User-Agent' => 'Mozilla/5.0 (iPhone)'])` returns 200 with `"success":true`, and the post's links row `click_count` goes from 0 to 1; `get_clicks_per_link(30)` includes that link id.

- [ ] **Step 2: Run it and confirm it fails**

Run: `tests/run.sh public-grid`
Expected: FAIL on the `biolinks-post` anchor count.

- [ ] **Step 3: Implement the template, CSS, front.js selector and Appearance toggles**

CSS in `common.css`: `.biolinks-posts { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px; }`, tiles `position: relative; aspect-ratio: 1; overflow: hidden; border-radius` matching the template buttons, image `width: 100%; height: 100%; object-fit: cover`, label as a bottom overlay using `var(--accent)`, visible focus outline for keyboard users.

- [ ] **Step 4: Run tests and look at the page**

Run: `tests/run.sh`
Expected: every file `ok`.
Then screenshot the public page at iPhone size with Playwright on the `dark` and `light` templates and check tiles are square, three across, and labels readable.

- [ ] **Step 5: Commit** (`feat(front): Instagram post grid on the BioLinks page`)

---

### Task 7: Translations template, CI guards and README

**Files:**
- Modify: `languages/biolinks.pot`, `languages/*.po`, `languages/*.mo`, `README.md`

- [ ] **Step 1: Regenerate translation files with the bench wp-cli**

Run `make-pot` and `update-po` exactly as in `CLAUDE.md` ("Procédure i18n"), but with the bench binary `tests/bench/vendor/bin/wp` and the plugin path in the bench. Leave new French and German `msgstr` empty (English fallback is fine for WombatNET), then `make-mo`. No new JS strings, so no `make-json`.

- [ ] **Step 2: Add a short "WombatNET fork" section to `README.md`**

What the Instagram tab does, the one-off Meta setup (Business or Creator account, Meta app using "Instagram API with Instagram Login", generate a token, paste it), that the token renews itself and what the warning means, and that `Update URI: false` keeps WordPress.org updates from overwriting the fork.

- [ ] **Step 3: Run every guard and the full suite**

Run: `for s in .github/scripts/check-*.sh; do "$s" || exit 1; done && tests/run.sh && find biolinks.php uninstall.php includes templates -name '*.php' -exec php -l {} \;`
Expected: every guard `ok`, every test file `ok`, no lint errors.

- [ ] **Step 4: Commit** (`chore(i18n): refresh translation templates; document the fork`)
