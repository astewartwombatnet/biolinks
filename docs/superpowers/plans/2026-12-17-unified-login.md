# Unified Login Support Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** BioLinks accepts a pasted token from either Meta route (Unified login on `graph.facebook.com`, or Instagram login on `graph.instagram.com`) and syncs the same post grid from it.

**Architecture:** `BioLinks_Instagram` learns a second "kind" of token and talks to `graph.facebook.com/v27.0` for it. `BioLinks_Sync::connect()` works out the kind by probing, stores it with the account ID, and every later call passes the kind through. Unified tokens are never refreshed; their expiry is read once, best effort.

**Tech Stack:** PHP 8.0+, WordPress 5.9+, the existing integration bench (`tests/run.sh`, real WordPress and MariaDB, HTTP stubbed with `bl_stub_http`).

**Spec:** `docs/superpowers/specs/2026-12-16-unified-login-design.md` (approved by Alex Stewart, 2026-12-17). Read it with `CLAUDE.md`.

## Global Constraints

- Everything in `CLAUDE.md` holds: `wp_unslash` before sanitising, no `%i`, no PHPDoc, comments only for a why, `BioLinks_*` names, text domain `biolinks`, `/* translators: */` on every placeholder, no em or en dashes in user-facing text or docs, NZ English in user-facing text.
- Kind values are exactly `'instagram'` and `'unified'`. Constants: `BioLinks_Instagram::KIND_INSTAGRAM`, `BioLinks_Instagram::KIND_UNIFIED`.
- `BioLinks_Instagram::FACEBOOK_BASE = 'https://graph.facebook.com/v27.0'`. `API_BASE` stays `'https://graph.instagram.com'` and its calls stay byte-identical.
- Config keys added: `ig_token_kind` and `ig_account_id`. An empty `ig_token_kind` on a connected site means `'instagram'`. No schema version bump.
- `ig_token_expires` holds a Unix timestamp as digits, `'never'`, or `''` (unknown).
- Auth errors are codes 190 and 102. Permission errors are code 10 and codes 200 to 299.
- The access token never appears in an exception message, `ig_last_error`, the admin page source or a log. Every token or URL parameter keeps `#[\SensitiveParameter]`.
- Network: only `includes/class-biolinks-instagram.php` calls `graph.instagram.com` and `graph.facebook.com`; image import stays limited to `BioLinks_Sync::IMAGE_HOSTS`.
- Plugin version becomes `1.4.0`.
- Every task ends with `tests/run.sh` green for its files and a commit ending with the session trailer lines.

## Review Focus

1. A site connected before this change (no `ig_token_kind` row) keeps syncing through `graph.instagram.com`, renews as before, and shows no new wording. Test in Task 2.
2. A network error, HTTP 500 or throttling code (4, 17, 341) on the first probe stops with that error; it never falls back to the other host and never says "rejected". Test in Task 2.
3. When Meta echoes the token inside an error message, neither the exception nor `ig_last_error` contains it. Tests in Tasks 1 and 2.
4. A Unified token with expiry `'never'` or `''` never triggers "expires soon", never prints a 1970 date, and never offers "Sync now to renew". Tests in Tasks 2 and 3.
5. Replacing an Instagram login token with a Unified one keeps every link and its clicks, even if Meta's media IDs differ (permalink re-key). Tests in Tasks 2 and 3.

---

### Task 1: Instagram client learns the Unified kind

**Files:**
- Modify: `includes/class-biolinks-instagram.php`
- Test: `tests/integration/test-instagram-client.php`

**Interfaces:**
- Produces (on `BioLinks_Instagram`):
  - `public const KIND_INSTAGRAM = 'instagram'; public const KIND_UNIFIED = 'unified'; public const FACEBOOK_BASE = 'https://graph.facebook.com/v27.0';`
  - `fetch_profile(string $token): array{id:string,username:string}` unchanged.
  - `fetch_unified_accounts(string $token): list<array{id:string,username:string}>` via `FACEBOOK_BASE/me/assigned_instagram_accounts?fields=id,username&limit=25`, follows `paging.next` on the same host up to the page cap, skips entries without scalar `id` and `username`.
  - `fetch_unified_account(string $token, string $account_id): array{id:string,username:string}` via `FACEBOOK_BASE/{rawurlencoded id}?fields=id,username`.
  - `fetch_media(string $token, int $limit, string $kind = self::KIND_INSTAGRAM, string $account_id = ''): array` (unified path: `FACEBOOK_BASE/{account_id}/media?fields=MEDIA_FIELDS&limit=25`).
  - `fetch_media_item(string $token, string $ig_id, string $kind = self::KIND_INSTAGRAM): array` (unified: `FACEBOOK_BASE/{ig_id}?fields=MEDIA_FIELDS`).
  - `inspect_token_expiry(string $token): ?int` calls `FACEBOOK_BASE/debug_token?input_token=T&access_token=T`, returns `0` when `data.expires_at` is 0, the timestamp when positive, and `null` on any error, missing field, or `data.is_valid === false`. Never throws.
  - `refresh_token()` unchanged (Instagram kind only).
- Produces (on `BioLinks_Instagram_Exception`): `is_auth_error(): bool` (190 or 102), `is_permission_error(): bool` (10, or 200 to 299).

- [ ] **Step 1: Write the failing tests** in `tests/integration/test-instagram-client.php`, with `const BL_FB = 'https://graph.facebook.com/v27.0/';`:
  - `fetch_unified_accounts` requests a URL starting `BL_FB . 'me/assigned_instagram_accounts?fields=id,username'` and returns zero, one and two accounts as `[['id' => '17841400000000001', 'username' => 'wombatnet']]` shaped lists.
  - `fetch_unified_account($t, '17841400000000001')` requests `BL_FB . '17841400000000001?fields=id,username'`.
  - `fetch_media($t, 50, 'unified', '17841400000000001')` requests `BL_FB . '17841400000000001/media?fields=id,caption,media_type,media_url,thumbnail_url,permalink,timestamp&limit=25'`; follows a `paging.next` on `graph.facebook.com`; ignores a `paging.next` on `graph.instagram.com` or any other host; keeps following after an empty page that has a `next`; stops after 10 requests even when every page has a `next`.
  - The Instagram kind (default arguments) still requests exactly `https://graph.instagram.com/me/media?fields=...&limit=25` and ignores a `next` on `graph.facebook.com`.
  - `fetch_media_item($t, '1790', 'unified')` requests `BL_FB . '1790?fields=...'`.
  - `inspect_token_expiry` returns `0` for `{"data":{"is_valid":true,"expires_at":0}}`, `1900000000` for that value, and `null` for an error body, for `is_valid` false, and for a `WP_Error`.
  - Exceptions: code 102 and 190 are auth errors; 10 and 200 are permission errors; 4 is neither.
  - Redaction: a stubbed error `{"error":{"message":"Malformed access token EAAsecret123","code":190}}` for token `EAAsecret123` gives an exception whose message does not contain `EAAsecret123`. Same for a `WP_Error` whose message contains the token.
  - A caption-less unified item normalises with `caption === ''`; a `VIDEO` without `thumbnail_url` gives `image_url === ''`.

- [ ] **Step 2: Run** `tests/run.sh instagram-client`. Expected: FAIL (undefined constants and methods).

- [ ] **Step 3: Implement** the interfaces above in `includes/class-biolinks-instagram.php`. Paging cap is a private const `MAX_PAGES = 10`. `is_api_url()` takes the base of the call being made and compares hosts against it. `get()` takes the token as a second `#[\SensitiveParameter]` argument and replaces it with `[token]` in any message it throws; it must still never put the URL in a message.

- [ ] **Step 4: Run** `tests/run.sh instagram-client` and `tests/run.sh sync`. Expected: both PASS (Instagram kind behaviour unchanged).

- [ ] **Step 5: Commit** `feat(instagram): read media with Unified login tokens`.

---

### Task 2: Sync detects the kind, stores it and never refreshes Unified tokens

**Files:**
- Modify: `includes/class-biolinks-sync.php`, `includes/class-biolinks-db.php`
- Test: `tests/integration/test-sync.php`, `tests/integration/test-db-ig-media.php`

**Interfaces:**
- Consumes: everything Task 1 produces.
- Produces:
  - `BioLinks_Sync::connect(string $token, string $account_id = ''): array{id:string,username:string}`.
  - `public static function token_kind(): string` returns `'unified'` when `ig_token_kind === 'unified'`, else `'instagram'`.
  - `public static function token_expiry(): ?int` returns `null` for `'never'`, `0` for unknown (`''`), else the timestamp. Callers use it instead of casting `ig_token_expires`.
  - `BioLinks_DB::rekey_ig_media_by_permalink(string $new_ig_id, string $permalink): bool`.
  - New exception messages thrown from `connect()` (as `BioLinks_Instagram_Exception`, code 0): no accounts on the token; several accounts, asking for the Instagram account ID.

- [ ] **Step 1: Write the failing tests.** In `test-sync.php` add `BL_FB` routes. Cases:
  - `connect('EAAtok')` tries `graph.facebook.com` first, stores `ig_token_kind = 'unified'`, `ig_account_id`, `ig_username`, and `ig_token_expires = 'never'` when debug_token returns `expires_at` 0; never requests `refresh_access_token`.
  - debug_token returning `1900000000` stores that; debug_token failing stores `''`.
  - `connect('IGAAtok')` tries `graph.instagram.com` first and stores `ig_token_kind = 'instagram'` and `ig_account_id = ''`.
  - `connect('EAAtok')` where `graph.facebook.com` answers 190 and `graph.instagram.com` accepts: connects as instagram.
  - Both hosts answer 190: throws an auth error, stores nothing, and the message comes from the first host tried.
  - First probe returns a `WP_Error`, HTTP 500, or code 4: throws that error, makes no request to the other host.
  - Zero accounts and two accounts give their messages; `connect('EAAtok', '17841400000000002')` uses `fetch_unified_account` and stores that ID.
  - A unified sync requests `BL_FB . '{account}/media?'` and `BL_FB . '{ig_id}?'` for out-of-feed refetches.
  - `maybe_refresh_token()` on a unified connection with a timestamp expiry inside 30 days makes no request and returns false.
  - `expires_soon()` is false for `''`, `'never'` and `'0'`, and true for a timestamp within 7 days.
  - Legacy: a connected site with no `ig_token_kind` row syncs through `graph.instagram.com` and renews as before.
  - Redaction: a sync where Meta's error message contains the token stores an `ig_last_error` without it.
  - A permission error (code 10) gives a message naming `instagram_basic`, followed by Meta's text. (Review follow-up: only for Unified tokens, judged by the kind of the API that answered; "not business or creator" gets the account type advice instead.)
  - Switching kinds: rows linked under Instagram login with IDs `A1`, `A2`, then a unified sync returning the same permalinks with IDs `B1`, `B2`: the rows are re-keyed, links and their click rows are intact, nothing is flagged missing, `added` is 0.
  - `disconnect()` clears `ig_token_kind` and `ig_account_id`.
  In `test-db-ig-media.php`: `rekey_ig_media_by_permalink` updates only when the new ID is unknown and exactly one row has that non-empty permalink; returns false otherwise (empty permalink, new ID already present).

- [ ] **Step 2: Run** `tests/run.sh sync` and `tests/run.sh db-ig-media`. Expected: FAIL.

- [ ] **Step 3: Implement.**
  - `connect()`: probe order is Instagram first when the trimmed token starts with `IG`, Unified first otherwise; on an auth error from the first, try the other; any other error stops. A non-empty `$account_id` forces the Unified probe to use `fetch_unified_account` (still falling back to Instagram only on an auth error). Instagram kind keeps today's refresh-at-connect. Unified kind stores the expiry from `inspect_token_expiry` (`0` → `'never'`, positive → digits, `null` → `''`). Write `ig_token_kind` and `ig_account_id` with the other keys.
  - `CONFIG_KEYS` gains both keys; `install_schema()` defaults gain both as `''`.
  - `run()`, `sync()`, `import_pending()`, `refresh_image_url()` pass kind and account ID to the client.
  - `sync()`: before upserting an item whose `ig_id` is not known, call `rekey_ig_media_by_permalink()`; when it returns true treat the item as known.
  - `maybe_refresh_token()` returns false immediately for the Unified kind.
  - `expires_soon()` uses `token_expiry()` and is true only for a positive timestamp within `WARN_WINDOW`.
  - `describe()`: permission errors from graph.facebook.com get "Meta refused access to the Instagram posts. Check that the token's configuration includes the instagram_basic permission, then generate a new token. Meta said: %s". Instagram login permission errors keep Meta's wording. Auth wording stays. (Review follow-up: the exception carries the kind of the API that answered, and `describe()` uses it before the stored kind.)

- [ ] **Step 4: Run** `tests/run.sh`. Expected: every file PASS.

- [ ] **Step 5: Commit** `feat(sync): connect and sync with Unified login tokens`.

---

### Task 3: Instagram tab explains both routes and shows Unified status

**Files:**
- Modify: `includes/class-biolinks-posts-admin.php`, `assets/admin.css` (only if a style is needed)
- Test: `tests/integration/test-posts-admin.php`

**Interfaces:**
- Consumes: `BioLinks_Sync::connect(string, string)`, `BioLinks_Sync::token_kind()`, `BioLinks_Sync::token_expiry()`.
- Produces: form field `ig_account_id` on both the connect and replace forms.

- [ ] **Step 1: Write the failing tests** in `test-posts-admin.php`:
  - The setup screen contains "API setup with Unified login", "API setup with Instagram login", "Instagram Tester", "Generate access tokens", "never expires" and "Require App Secret"; the Unified route's `<details>` has `open`, the Instagram one does not.
  - The token field stays `type="password"`; an optional `name="ig_account_id"` field exists and is not `required`.
  - Posting `ig_connect` with `ig_account_id` of `"1784-1400 abc"` passes `"17841400"` to connect (digits only).
  - Status for a unified connection with `'never'` shows "does not expire"; with a timestamp shows the date; with `''` shows "expiry unknown"; none of them contains "1970" or "Sync now in the Instagram tab to renew".
  - Status for an instagram connection keeps "Access token expires on".
  - The admin-wide notice for a unified token within 7 days of expiry tells staff to generate a new token and does not say "renew".
  - Replace token: an instagram connection with linked posts, then `ig_connect` with a unified token whose media have new IDs and the same permalinks, keeps every link (counted with `BioLinks_DB`).
  - The page source never contains the stored token.

- [ ] **Step 2: Run** `tests/run.sh posts-admin`. Expected: FAIL.

- [ ] **Step 3: Implement.** `render_setup()` shows the two routes as `<details>` blocks (Unified first and open), using the steps in the spec's "Setup steps shown in the Instagram tab", then the token field and a collapsed optional "Instagram account ID (only if BioLinks asks for it)" field. `process_action('ig_connect')` passes `preg_replace('/\D/', '', ...)` of the unslashed, sanitised `ig_account_id`. `render_status()` and `attention_message()` branch on `token_kind()` and `token_expiry()` as the tests require; the "renew" wording is kept for the Instagram kind only. The replace form gains the same optional account ID field.

- [ ] **Step 4: Run** `tests/run.sh`. Expected: every file PASS.

- [ ] **Step 5: Commit** `feat(admin): set up and show Unified login connections`.

---

### Task 4: Network guard, docs, translations and version 1.4.0

**Files:**
- Modify: `.github/scripts/check-no-network.sh`, `biolinks.php`, `readme.txt`, `README.md`, `CLAUDE.md`, `tests/integration/test-fork-identity.php`, `languages/*`

**Interfaces:**
- Consumes: the final strings from Tasks 1 to 3.

- [ ] **Step 1: Write the failing checks.**
  - `test-fork-identity.php` expects version `1.4.0`.
  - `check-no-network.sh` gains a host allowlist for `includes/class-biolinks-instagram.php`: every `https://` host literal in that file is `graph.instagram.com` or `graph.facebook.com`, otherwise fail. Prove it fails by temporarily adding `https://example.com` to a scratch copy, not the real file.

- [ ] **Step 2: Run** `tests/run.sh fork-identity`. Expected: FAIL (still 1.3.0).

- [ ] **Step 3: Implement.**
  - Version `1.4.0` in the `biolinks.php` header and `BIOLINKS_VERSION`; `readme.txt` `Stable tag: 1.4.0` plus `= 1.4.0 =` under Changelog ("Added: connect with a token from a new Meta app's Unified login. Older Instagram login tokens keep working.") and Upgrade Notice.
  - `CLAUDE.md`: network rule exception 1 reads "`includes/class-biolinks-instagram.php` (`BioLinks_Instagram`), which calls `graph.instagram.com` and `graph.facebook.com` only"; config keys list gains `ig_token_kind` and `ig_account_id`; the token lifecycle section explains both kinds (Instagram login renews as today; Unified tokens are never refreshed, expiry read once with `debug_token` when Meta allows, otherwise unknown; 190 or 102 from a real call is the signal); link the new spec and plan.
  - `README.md` setup section: both routes, Unified first. `readme.txt` feature text names both hosts.
  - Regenerate `languages/biolinks.pot`, update both `.po` files, translate the new strings into French and German where you can, compile `.mo`. No JS strings change.

- [ ] **Step 4: Run** `tests/run.sh` and `PATH=$PWD/tests/bench/vendor/bin:$PATH .github/scripts/check-all.sh`. Expected: every test file PASS and every check `ok`.

- [ ] **Step 5: Commit** `chore: release 1.4.0 with Unified login support`.
