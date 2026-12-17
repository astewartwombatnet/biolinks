# BioLinks: WordPress Link in Bio Plugin

**Create a beautiful, self-hosted link in bio page on your own WordPress site.**

No subscriptions. No limits. Just a free, open-source plugin that gets the job done.

> This is **WombatNET's private fork**. It adds an Instagram post grid (see [WombatNET fork](#wombatnet-fork) below) and is never published to WordPress.org or upstream. The grid needs an Instagram Business or Creator account and a Meta developer app; the rest of the plugin needs no third-party account.

![BioLinks Demo](screenshots/demo.png)

---

## Features

- **5 visual templates**: Dark, Light, Minimal, Colorful, Glassmorphism
- **Custom accent color**: Native WordPress color picker to match your brand
- **Social media icons**: Instagram, YouTube, TikTok, LinkedIn, Twitter/X, Facebook, GitHub, Pinterest, Twitch, Snapchat, WhatsApp, Bluesky, Mastodon, plus Blog and RSS links (SVG icons displayed automatically)
- **Click tracking**: Built-in analytics with daily charts and per-link stats, right inside your WordPress admin
- **Page views and click-through rate**: See how many visitors open your page and which share of them click each link
- **Traffic sources**: Instagram, TikTok, Facebook, LinkedIn, search engines or other sites, detected on your own server
- **Highlighted links and section titles**: Make your key link stand out and group the others under headings
- **Scheduled links**: Start and end dates, applied in the browser so they work on cached pages
- **UTM parameters**: Optional tagging of outgoing links for the analytics of the destination site
- **Newsletter form**: Optional email field posting straight to Mailchimp, Brevo, MailerLite, Kit...
- **Rich link previews**: Open Graph and Twitter Card tags out of the box
- **Standalone page**: No theme header/footer, works with any WordPress theme
- **Instagram post grid** (fork): Link Instagram posts to their own destination and show them as a grid under your buttons
- **No third-party requests from your page**: Everything the page loads is hosted on your server, Instagram images included. No CDN, no cookies, no third-party tracking. GDPR friendly by design. In this fork the server-side Instagram sync is the only outside connection.
- **Drag & drop link ordering**: Reorder your links with a simple drag and drop
- **Media Library integration**: Upload your profile photo directly from the WordPress media library

## Requirements

- WordPress 5.9+
- PHP 8.0+

## Installation

1. Build the plugin ZIP from this repository (do not use the upstream release ZIP, it would replace the fork):
   ```bash
   rm -rf /tmp/biolinks-build && mkdir -p /tmp/biolinks-build/biolinks
   rsync -a --exclude-from=.distignore ./ /tmp/biolinks-build/biolinks/
   (cd /tmp/biolinks-build && zip -rq biolinks.zip biolinks)
   ```
2. In your WordPress admin, go to **Plugins > Add New > Upload Plugin**
3. Select `/tmp/biolinks-build/biolinks.zip` and click **Install Now** (or **Replace current with uploaded** when updating)
4. Activate the plugin. Your page is created automatically at `/links/`
5. Go to **BioLinks** in the admin menu to configure your links, photo, and template

## WombatNET fork

This repository is WombatNET's fork of BioLinks. It adds an Instagram post grid to the link in bio page.

### The Instagram tab

**BioLinks > Instagram** lists the latest Instagram posts. Click a post to give it a link URL and an optional label. Linked posts show on the public page as a grid of square tiles below the buttons, and each tile opens its own link. Posts without a link stay off the page. Clicks on a tile count in the Stats tab like any other link.

- The sync reads the latest 50 posts, twice a day and whenever you click **Sync now**.
- The sync runs on your server and is the only part of the plugin that contacts an outside service (Meta's Graph API at `graph.facebook.com` or `graph.instagram.com`, depending on the token, plus the post image downloads from Instagram's image servers). Post images are copied into the media library, so neither the public page nor the admin loads anything from Instagram.
- A linked post whose image is not in the media library stays off the page. Its tile says **Not on your page: image missing**, and the tab and an admin-wide notice count such posts. Each sync tries the import again, asking Instagram for a fresh image link first (Instagram's image links expire). If you delete an `instagram-*.jpg` file from the media library, the next sync copies it back, as long as the post is still on Instagram.
- Some posts come from Instagram without any image: a reel or video with no cover, or a post whose image Instagram withholds. Such a post cannot appear on the page. Its tile says **Not on your page: no image from Instagram** (or **No image from Instagram** before it is linked), and its edit panel says what to do: change the post's cover on Instagram, or link a different post. The sync checks such a post again at least once a day, so a new cover is picked up without anything else to do.
- Removing a post's link also deletes that link's click history.
- A post deleted on Instagram stays on the page until you remove its link. The tab marks it "Not on Instagram any more".
- The **Appearance** tab has a "Show buttons" and a "Show Instagram post grid" toggle.

### One-off Meta setup

Meta offers two routes. Apps created since late October 2026 only offer the first one, **API setup with Unified login**. Older apps may still use **API setup with Instagram login**. BioLinks accepts a token from either and works out which kind it is.

#### New Meta app: API setup with Unified login

1. Make sure the Instagram account is a Business or Creator account and belongs to your business portfolio.
2. Make sure the Meta app is owned by that portfolio and has the "Manage messaging & content on Instagram" use case. In Meta Business Suite go to **Settings > Accounts > Apps > Add > Connect an app ID** and enter the App ID from **App settings > Basic** in the Meta App Dashboard. Meta then sends the app's admins a request: accept it in the Meta App Dashboard before going on. If **API setup with Unified login** is missing in the next step, the portfolio does not own the app yet.
3. In the app, go to **Use cases > Manage messaging & content on Instagram > Customize > API setup with Unified login**.
4. Create a configuration and check that its preview says the token never expires. Keep the `instagram_basic` permission (remove the others if Meta allows it) and enter your website address as the redirect URL.
5. Under "Generate access tokens", add the Instagram account as an Instagram Tester, then accept the invite on instagram.com (**Settings > Website permissions > Apps and websites > Tester Invites**).
6. Leave "Require App Secret" turned off, then press **Generate token** and copy the token.
7. Paste the token in **BioLinks > Instagram** and click **Connect**.

If connecting says the token gives access to no Instagram account or to several, or that Meta could not list its accounts, open **Instagram account ID (only if BioLinks asks for it)** under the token field, enter the account ID (the one the error lists, or else the one shown next to the account under "Generate access tokens"), and connect again. BioLinks keeps that ID in the **Replace access token** form, so a later token for the same account connects without typing it again. If the ID is wrong, the error says Meta found no account with that ID.

If connecting says Meta could not list the Instagram accounts of the token, the token is most likely a Facebook user token rather than a system user token: pick a configuration whose preview shows a **System-user access token** and generate a new token.

#### Older Meta app: API setup with Instagram login

1. Make sure the Instagram account is a Business or Creator account.
2. In the Meta App Dashboard, create an app and add the "Instagram API with Instagram Login" product.
3. Under "Generate access tokens", add the Instagram account and generate a token.
4. Paste the token in **BioLinks > Instagram** and click **Connect**.

Stray spaces are trimmed. A token Meta refuses is not stored, and the tab says why.

### Token expiry and the warning

**Unified login tokens** cannot be renewed by BioLinks (that would need the app secret, which BioLinks never stores). When you connect, BioLinks asks Meta once when the token expires. The Instagram tab then says the token never expires, shows its expiry date, or says the expiry is unknown when Meta does not answer. A token that expires gets the 7 day warning below; generate a new one in the Meta App Dashboard before then.

**Instagram login tokens** last 60 days and renew themselves: the twice daily sync, and **Sync now**, refresh them once they are at least a day old and expire within 30 days. When you connect, the plugin also refreshes a pasted token that is more than a day old, so the expiry it shows is the real one.

The Instagram tab shows the token's expiry and when the last sync ran. A "BioLinks Instagram" warning appears across the admin when the last sync or token renewal failed, the token expires within 7 days, no sync has succeeded for 2 days, or a linked post is missing its image. The page itself keeps showing the posts it already has, but new posts stop arriving.

- **Instagram rejected the token** (expired, revoked, or the Instagram password changed): generate a new token in the Meta App Dashboard and paste it under **Replace access token** in the Instagram tab. Stored posts and their links are kept, also when the new token is of the other kind.
- **Meta refused access:** the message ends with what Meta said, which names the real cause. If Meta says the account type is not business or creator, switch the Instagram account to a professional (Business or Creator) account. For a Unified login token, the message also suggests checking that the token's configuration includes the `instagram_basic` permission; add it if it is missing, then generate a new token.
- **The token expires soon:** for a Unified login token, generate a new token and paste it under **Replace access token**.
- **The token could not be renewed, or expires soon** (Instagram login): click **Sync now** to try the renewal again. If it still fails, paste a new token under **Replace access token**. Also check that the site's scheduled tasks run (WP-Cron needs site visits, or a real cron job calling `wp-cron.php`).
- **No sync for 2 days:** the scheduled sync is not running. Click **Sync now** (it also puts the schedule back) and check WP-Cron as above.

### Updates

The plugin header sets `Update URI: false`, so WordPress never offers the WordPress.org BioLinks update over this fork and never overwrites it. Update the fork by installing a new build of this repository by hand.

---

## Screenshots

### Profile configuration

Set your profile photo (via WordPress Media Library), display name, bio (max 160 characters), and customize the page slug.

![Profile configuration](screenshots/admin-profile.png)

### Social networks

Enter the URL for each social network you use. Only filled networks are displayed as icons on your page. Instagram, YouTube, LinkedIn, TikTok, Twitter/X, Facebook, GitHub, Pinterest, Twitch, Snapchat, WhatsApp, Bluesky, Mastodon, plus Blog and RSS.

![Social networks](screenshots/admin-socials.png)

The icons then show up on the public page:

![Social icons on the public page](screenshots/socials-icons.png)

### Add a link

Add links with a name, URL, optional icon, and position. Icons include globe, blog, contact, podcast, newsletter, music, video, shop, and link.

![Add a link](screenshots/admin-add-link.png)

### Manage your links

View all your links with click stats (30-day and total). Reorder with drag & drop, edit or delete any link. The drag handle on the left lets you reorder instantly.

![Manage links](screenshots/admin-links.png)

### Appearance

Choose from 5 visual templates and pick a custom accent color to match your brand. The template preview shows you what each style looks like before you select it.

![Appearance settings](screenshots/admin-appearance.png)

### Statistics

Track your link performance with daily click charts and per-link breakdown. Filter by period (7, 30, or 90 days). Stats cards show clicks today, this week, this month, and total.

![Statistics dashboard](screenshots/admin-stats.png)

---

## Templates

| Template | Description |
|----------|-------------|
| **Dark** | Dark gradient background, semi-transparent buttons, white text |
| **Light** | White/light gray background, bordered buttons, dark text |
| **Minimal** | Solid accent color background, white outline buttons |
| **Colorful** | Vibrant accent background, white buttons with accent text |
| **Glass** | Blurred background, glassmorphism effect buttons |

## Frequently Asked Questions

### Is BioLinks really free?

Yes, 100%. No premium version, no locked features. The full plugin, forever.

### What's the difference with Linktree?

Linktree hosts your page on their domain (linktr.ee). With BioLinks, your page lives on your own WordPress site. You keep full control over design, data, and SEO.

### Is it compatible with my WordPress theme?

BioLinks generates a standalone page without your theme's header or footer. It works with any WordPress theme.

### Can I customize the design?

Choose from 5 templates and customize the accent color. For advanced customization, you can add custom CSS in the WordPress customizer.

## Contributing

Contributions are welcome! Feel free to open an issue or submit a pull request.

## Credits

Built by [Jeremie Samson](https://nomadesurrails.fr), digital nomad, train traveler, and WordPress developer.

## License

GPLv2 or later. See [LICENSE](LICENSE) for details.
