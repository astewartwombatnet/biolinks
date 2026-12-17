# Instagram post grid for BioLinks (WombatNET fork)

Status: approved by Alex Stewart, 2026-12-16 (short design, approach 1 "pull from Instagram").

## Intent

Instagram doesn't allow clickable links in captions, so "link in bio" posts end up pointing at a generic page and people give up. WombatNET wants a link in bio page that mirrors the Instagram feed: a visitor taps the bio link, sees a grid of the posts they recognise, taps the one they came for, and lands on that post's own destination (plan page, outage notice, sign-up form).

Staff do the linking in WordPress: open a Posts view showing the Instagram feed, pick a post, attach a link.

## Goals

- Admin "Posts" tab in the existing BioLinks admin, showing recent Instagram posts as a grid, newest first, with a "Sync now" button.
- Click a post, paste a URL, optional short label (for example "Check coverage"), save. Linked posts get a visible badge.
- Public BioLinks page gains a grid of linked posts only, in Instagram order, under the existing header and buttons.
- Tapping a tile goes straight to its link. Clicks are counted per post and appear in the existing Stats tab.
- Existing buttons stay, and can be switched off to show the grid alone.

## Non-goals

- Publishing back to WordPress.org or upstream. This is a private WombatNET fork.
- Posting to Instagram, reading comments or insights.
- Multiple Instagram accounts.

## Anti-goals (would count as failure even if it technically works)

- Public page breaking or showing broken images when Instagram's API, token or image CDN is unavailable.
- Posts silently disappearing from the public page without staff choosing that.
- Token expiry going unnoticed until someone complains the grid is stale.

## Constraints

- Builds on the existing plugin (PHP 8, WordPress 5.9+, vanilla JS, existing tables and click beacon). Follow existing conventions: `BioLinks_*` classes, `wp_unslash()` before sanitising, `dbDelta()` schema, i18n through `__()`, no em dashes in user-facing strings.
- The upstream "zero network" rule is knowingly broken for this fork, only for the server-side sync to `graph.instagram.com`. The public page itself still makes no third-party requests (images are served from the WordPress media library).
- Click tracking must stay nonce-free and cache-safe, as it is today.
- Requires WombatNET's Instagram to be a Business or Creator account and a Meta developer app using "Instagram API with Instagram Login" (`instagram_business_basic`).

## Approaches considered

1. **Pull from Instagram automatically (chosen).** Admin sees the real feed; least double handling. Costs a one-off Meta app setup and a token that must be refreshed every 60 days.
2. **Upload by hand.** No Meta dependency, but every post is done twice and will be forgotten. Rejected by Alex.

## Decided design

- Sync fetches recent media (`id, caption, media_type, media_url, thumbnail_url, permalink, timestamp`), on demand and on a WP-Cron schedule.
- Images are copied into the WordPress media library on sync, because Instagram's `media_url` links expire. Videos use `thumbnail_url`; carousels use the cover image.
- The plugin refreshes the long-lived token itself before it expires.
- A post deleted on Instagram stays on the public page until staff remove its link; the admin flags it as "no longer on Instagram".
- Each linked post is stored as a row in the existing links table (new `link_type` of `post`, pointing at a stored image), so the existing click beacon, scheduling and Stats tab all work for posts.

## Calls left to the builder (marked as Claude's calls)

- **Connection method:** paste a long-lived token generated in the Meta App Dashboard ("Generate access tokens") into a settings field, rather than building a full OAuth redirect flow on the WordPress site. Simpler, no redirect URI or app secret on the site, and fine for one account. A full OAuth flow can come later if needed.
- **Token health:** show token expiry date and last successful sync in the Posts tab, and an admin notice when the token is within 7 days of expiry or the last sync failed.
- **Sync scope:** latest 50 posts per sync, twice daily cron, plus "Sync now". Stored posts are never deleted by sync.
- **Grid layout:** 3 columns, square tiles, styled per existing template via `common.css`, with an optional small label overlay. Alt text from the first line of the caption.
- **Settings:** a "Show buttons" toggle and a "Show post grid" toggle on the existing Appearance tab; grid shows below buttons.
- **Storage:** new table `biolinks_ig_media` (Instagram id, permalink, caption, media type, timestamp, attachment id, seen-in-last-sync flag); schema version bumped to 3 with migration in the existing `maybe_upgrade()`.
- **Uninstall:** drop the new table and delete token options; leave copied images in the media library.
