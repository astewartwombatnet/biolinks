# BioLinks: WordPress Link in Bio Plugin

**Create a beautiful, self-hosted link in bio page on your own WordPress site.**

No third-party accounts. No subscriptions. No limits. Just a free, open-source plugin that gets the job done.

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
- **Zero external dependencies**: Everything hosted on your server. No CDN, no cookies, no third-party tracking. GDPR friendly by design.
- **Drag & drop link ordering**: Reorder your links with a simple drag and drop
- **Media Library integration**: Upload your profile photo directly from the WordPress media library

## Requirements

- WordPress 5.9+
- PHP 8.0+

## Installation

1. Download the latest release ZIP from the [Releases page](https://github.com/JeremieSamson/biolinks/releases)
2. In your WordPress admin, go to **Plugins > Add New > Upload Plugin**
3. Select the ZIP file and click **Install Now**
4. Activate the plugin. Your page is created automatically at `/links/`
5. Go to **BioLinks** in the admin menu to configure your links, photo, and template

## WombatNET fork

This repository is WombatNET's fork of BioLinks. It adds an Instagram post grid to the link in bio page.

### The Instagram tab

**BioLinks > Instagram** lists the latest Instagram posts. Click a post to give it a link URL and an optional label. Linked posts show on the public page as a grid of square tiles below the buttons, and each tile opens its own link. Posts without a link stay off the page. Clicks on a tile count in the Stats tab like any other link.

- The sync reads the latest 50 posts, twice a day and whenever you click **Sync now**.
- The sync runs on your server and is the only part of the plugin that contacts an outside service (`graph.instagram.com`, plus the post image downloads). Post images are copied into the media library, so the public page never loads anything from Instagram. A linked post whose image is not in the media library yet stays hidden until the next sync imports it.
- A post deleted on Instagram stays on the page until you remove its link. The tab marks it "Not on Instagram any more".
- The **Appearance** tab has a "Show buttons" and a "Show Instagram post grid" toggle.

### One-off Meta setup

1. Make sure the Instagram account is a Business or Creator account.
2. In the Meta App Dashboard, create an app and add the "Instagram API with Instagram Login" product.
3. Under "Generate access tokens", add the Instagram account and generate a token.
4. Paste the token in **BioLinks > Instagram** and click **Connect**. Stray spaces are trimmed. A token Instagram refuses is not stored, and the tab shows Instagram's reason.

### Token renewal and the warning

The token lasts 60 days and renews itself: the twice daily sync refreshes it once it is at least a day old and expires within 30 days. The Instagram tab shows when the token expires and when the last sync ran.

A "BioLinks Instagram" warning appears across the admin when the last sync failed or the token expires within 7 days. The page itself keeps showing the posts it already has, but new posts stop arriving.

- **A sync failed:** the warning gives the reason. If Instagram rejected the token (expired, revoked, or the Instagram password changed), click **Disconnect** in the Instagram tab, generate a new token in the Meta App Dashboard and connect again. Stored posts and their links are kept.
- **The token expires soon:** the automatic renewal has not run. It only runs in the scheduled sync, so check that the site's scheduled tasks run (WP-Cron needs site visits, or a real cron job calling `wp-cron.php`). To fix it straight away, disconnect and connect again with a new token.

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
