# Unified login support: design

Date: 2026-12-16. Status: approved by Alex Stewart on 2026-12-17.
Builds on `2026-12-16-instagram-post-grid-design.md`.

## Why

From about late October 2026, Meta stopped new apps from using "Instagram API with Instagram Login" ("Newly created apps can't set up the Instagram API with Instagram Login", migration guide, updated 11 Nov 2026). A new app only gets "API setup with Unified login". That issues a Business Integration System User (BISU) token for `graph.facebook.com`, and BioLinks rejects it because it only talks to `graph.instagram.com`. WombatNET's app is new, so BioLinks cannot connect today.

## Goal

The Instagram tab accepts either token, the one from a new app's Unified login or the one from an older app's Instagram login, and everything else (grid, links, clicks, Stats, image import) works the same.

## Non-goals

No OAuth redirect or login button. No storing the app secret. No multi-account support beyond picking one account. No App Review or Live mode. The app stays in Development mode for the business's own account.

## Anti-goals

Breaking existing Instagram Login installs. Losing links or click history when a site moves from one token kind to the other. Putting the token anywhere it can be read back (logs, error text, page source).

## Approaches considered

1. **Auto-detect the token kind (chosen).** Staff paste whatever Meta gave them. BioLinks tries the likely API first (an `IG` prefix suggests Instagram Login, anything else Unified) and falls back to the other only when the first answers with an auth error (190 or 102). Network, throttling and permission errors are reported, not retried on the other host. Prefixes are undocumented, so they only pick the order, never the verdict.
2. A radio button for the route. Deterministic, but a non-developer can pick wrong, and the error would then be misleading.
3. Unified only. Breaks any site still on an older app, for no gain.

## Decisions

- **Network rule.** The plugin's first network exception widens to "`BioLinks_Instagram`, which calls `graph.instagram.com` and `graph.facebook.com` only". `check-no-network.sh` gains a host allowlist for that file. The image import exception is unchanged (`IMAGE_HOSTS` stays `cdninstagram.com`, `fbcdn.net`). Approved by Alex Stewart on 2026-12-16 ("Start Unified login").
- **API version.** `graph.facebook.com/v27.0`, pinned in one constant. `graph.instagram.com` calls stay as they are.
- **Account.** A Unified token reads `/me/assigned_instagram_accounts?fields=id,username`. Exactly one account is used automatically. Zero or several stops with a plain message. An optional, collapsed "Instagram account ID" field is the workaround for Meta's reported empty-list bug and for tokens that cover several accounts; it is checked with `GET /{id}?fields=id,username`.
- **Media.** `GET /{ig-user-id}/media` and `GET /{ig-media-id}` with the same fields as today. `caption` and `media_url` are treated as optional (Meta omits `media_url` for videos with licensed audio). Paging follows `paging.next` while present, even after an empty page, only on the host the call was made to, with a hard cap of 10 requests.
- **Expiry and renewal.** A BISU token cannot be refreshed without the app secret, so BioLinks never tries. At connect it makes one best-effort `debug_token` call with the token inspecting itself (undocumented; may be refused): `expires_at` 0 is stored as "never", a date is stored as the expiry, and a refusal is stored as unknown. The admin shows "never expires", the date, or "expiry unknown". A dated token gets the 7-day warning with "generate a new token" wording, never "press Sync now to renew". Otherwise a 190 or 102 from a real call and the existing 2-day stale sync warning are the signals. The setup steps tell staff to pick a configuration whose preview says the token never expires.
- **Config keys.** `ig_token_kind` (`instagram` or `unified`; empty on an existing install means `instagram`) and `ig_account_id`. No schema bump: missing config rows read as empty. Disconnect clears both. Uninstall already drops the config table.
- **Switching kinds keeps links.** If an incoming post's ID is unknown but its permalink matches a stored post, that row is re-keyed to the new ID rather than duplicated. Permalinks match exactly, or else by shortcode, so `/p/`, `/reel/`, `/tv/`, a username path, a query string or a missing slash name the same post. Meta does not say whether media IDs match across the two APIs, so this is a safety net that should never fire.
- **Errors.** 190 and 102 mean "token rejected". Codes 10 and 200 to 299 from graph.facebook.com (Unified tokens only) get a message naming the `instagram_basic` permission; Instagram login names its permissions differently, so its permission errors keep Meta's wording. The kind is that of the API that answered, not the one stored for the current connection, so a replacement token of the other kind gets the right advice. A permission error whose text says the account type is "not business or creator" gets the account type advice instead, for either kind. Every rewritten message ends with Meta's own text ("Meta said: ..."), because Meta uses these codes for several causes. Code 100 on the account list says the token is probably not a system user token; code 100 on a given account ID says Meta found no account with that ID. Meta's `error_user_msg` follows its `message`. When the first host rejects the token and the other fails for a passing reason (transport error, HTTP 429 or 5xx, codes 1, 2, 4, 17, 32, 341, 613), the rejection is reported. Anything else shows Meta's message with the token redacted (fixes an existing gap: Meta's error text was stored verbatim). Added after the whole-branch review of 2026-12-17.
- **Existing bug fixed on the way.** An empty or zero expiry currently counts as "expires soon", which would show a permanent false warning for a token that never expires.
- **Version.** 1.4.0, because 1.3.0 may already be installed from the ZIP.

## Setup steps shown in the Instagram tab

Two routes, Unified first and open by default, Instagram login collapsed:

**New Meta app (API setup with Unified login).** The Instagram account is Business or Creator and belongs to your business portfolio. The Meta app is owned by that portfolio (Meta Business Suite > Settings > Accounts > Apps > Add > Connect an app ID, with the App ID from App settings > Basic; the app's admin then accepts the request in the Meta App Dashboard, and until then the Unified login tab is missing) and has the "Manage messaging & content on Instagram" use case. In the app go to Use cases > Manage messaging & content on Instagram > Customize > API setup with Unified login. Create a configuration, check its preview says the token never expires, keep `instagram_basic` (remove the rest if Meta allows), and enter your website address as the redirect URL. Under Generate access tokens, add the Instagram account as an Instagram Tester, accept the invite on instagram.com (Settings > Website permissions > Apps and websites > Tester Invites), then Generate token and copy it. Leave "Require App Secret" off. Paste the token into BioLinks.

**Older Meta app (API setup with Instagram login).** The current steps, unchanged.

## Left to the builder

Method names and signatures, how the probe order is expressed, the exact admin wording (NZ English, no dashes, `/* translators: */` on placeholders), and test structure, within the existing conventions in `CLAUDE.md`.

## Cannot be confirmed until a real token is pasted

Whether dashboard Generate token returns a BISU token whose account list is filled in; whether `debug_token` self-inspection works; the default configuration's expiry; whether `instagram_basic` alone reads media; whether media IDs match across the two APIs; whether captions and carousel `media_url` come back; the token prefix; whether Meta's rule that the app's portfolio be separate from the client's is enforced for one business owning both. The first real connect is the test, and errors must be specific enough to tell these apart.
