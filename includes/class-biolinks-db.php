<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class BioLinks_DB
{
    public const SCHEMA_VERSION = '4';
    public const NO_IMAGE_RECHECK = DAY_IN_SECONDS;

    public const SOURCES = [
        'instagram',
        'facebook',
        'tiktok',
        'linkedin',
        'twitter',
        'threads',
        'snapchat',
        'pinterest',
        'youtube',
        'whatsapp',
        'telegram',
        'search',
        'website',
        'direct',
    ];

    public static function table_config(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'biolinks_config';
    }

    public static function table_links(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'biolinks_links';
    }

    public static function table_logs(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'biolinks_logs';
    }

    public static function table_views(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'biolinks_views';
    }

    public static function table_ig_media(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'biolinks_ig_media';
    }

    public static function maybe_upgrade(): void
    {
        if (get_option('biolinks_schema_version') === self::SCHEMA_VERSION) {
            return;
        }
        self::install_schema();
    }

    public static function activate(): void
    {
        self::install_schema();
        self::ensure_page();
    }

    private static function install_schema(): void
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $config = self::table_config();
        $links = self::table_links();
        $logs = self::table_logs();
        $views = self::table_views();
        $ig = self::table_ig_media();
        $previous_schema = (string) get_option('biolinks_schema_version', '');

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta("CREATE TABLE $config (
            option_name varchar(100) NOT NULL,
            option_value longtext NOT NULL,
            PRIMARY KEY  (option_name)
        ) $charset;");

        dbDelta("CREATE TABLE $links (
            id int(11) NOT NULL AUTO_INCREMENT,
            link_name varchar(255) NOT NULL,
            link_url varchar(500) NOT NULL,
            icon varchar(50) DEFAULT NULL,
            position int(11) NOT NULL DEFAULT 0,
            click_count int(11) DEFAULT 0,
            link_type varchar(20) NOT NULL DEFAULT 'link',
            featured tinyint(1) NOT NULL DEFAULT 0,
            starts_at datetime DEFAULT NULL,
            ends_at datetime DEFAULT NULL,
            PRIMARY KEY  (id)
        ) $charset;");

        dbDelta("CREATE TABLE $logs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            link_id int(11) NOT NULL,
            clicked_at datetime NOT NULL,
            user_agent varchar(500) DEFAULT NULL,
            source varchar(20) DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_link_date (link_id, clicked_at)
        ) $charset;");

        dbDelta("CREATE TABLE $views (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            viewed_at datetime NOT NULL,
            source varchar(20) DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_date (viewed_at)
        ) $charset;");

        dbDelta("CREATE TABLE $ig (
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
            image_failed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ig_id (ig_id),
            KEY posted_at (posted_at)
        ) $charset;");

        $defaults = [
            'photo_url' => '',
            'title' => get_bloginfo('name'),
            'bio' => '',
            'slug' => 'links',
            'page_id' => '0',
            'template' => 'dark',
            'accent_color' => '#0a7286',
            'socials' => '{}',
            'show_credit' => '0',
            'utm_enabled' => '0',
            'utm_source' => 'biolinks',
            'utm_medium' => 'link_in_bio',
            'newsletter_enabled' => '0',
            'newsletter_action' => '',
            'newsletter_field' => 'EMAIL',
            'newsletter_hidden' => '',
            'newsletter_title' => '',
            'newsletter_placeholder' => '',
            'newsletter_button' => '',
            'ig_token' => '',
            'ig_username' => '',
            'ig_token_expires' => '',
            'ig_token_saved_at' => '',
            'ig_last_sync' => '',
            'ig_last_error' => '',
            'ig_token_kind' => '',
            'ig_account_id' => '',
            'show_buttons' => '1',
            'show_post_grid' => '1',
        ];

        foreach ($defaults as $key => $value) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $config WHERE option_name = %s",
                $key
            ));
            if ((int) $exists === 0) {
                $wpdb->insert($config, [
                    'option_name' => $key,
                    'option_value' => $value,
                ]);
            }
        }

        if ($previous_schema === '' || version_compare($previous_schema, '2', '<')) {
            self::backfill_log_sources();
        }

        update_option('biolinks_schema_version', self::SCHEMA_VERSION);
    }

    private static function backfill_log_sources(): void
    {
        global $wpdb;
        $logs = self::table_logs();
        $patterns = [
            'instagram' => ['Instagram'],
            'facebook' => ['FBAN', 'FBAV', 'FB_IAB', 'FBIOS', 'FB4A'],
            'tiktok' => ['musical_ly', 'BytedanceWebview', 'TikTok', 'trill_'],
            'linkedin' => ['LinkedInApp'],
            'snapchat' => ['Snapchat'],
            'pinterest' => ['Pinterest'],
            'twitter' => ['Twitter'],
            'telegram' => ['Telegram'],
            'whatsapp' => ['WhatsApp'],
        ];

        foreach ($patterns as $source => $needles) {
            foreach ($needles as $needle) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE $logs SET source = %s WHERE source IS NULL AND user_agent LIKE %s",
                    $source,
                    '%' . $wpdb->esc_like($needle) . '%'
                ));
            }
        }

        $wpdb->query("UPDATE $logs SET source = 'direct' WHERE source IS NULL");
    }

    public static function detect_source(string $user_agent, string $referrer): string
    {
        $ua_patterns = [
            'instagram' => '/Instagram/i',
            'facebook' => '/FBAN|FBAV|FB_IAB|FBIOS|FB4A/',
            'tiktok' => '/musical_ly|BytedanceWebview|TikTok|trill_/i',
            'linkedin' => '/LinkedInApp/i',
            'threads' => '/Barcelona/',
            'snapchat' => '/Snapchat/i',
            'pinterest' => '/Pinterest/i',
            'twitter' => '/Twitter/i',
            'telegram' => '/Telegram/i',
            'whatsapp' => '/WhatsApp/i',
        ];
        foreach ($ua_patterns as $source => $pattern) {
            if (preg_match($pattern, $user_agent)) {
                return $source;
            }
        }

        $host = strtolower((string) wp_parse_url($referrer, PHP_URL_HOST));
        if ($host === '') {
            return 'direct';
        }

        $host_patterns = [
            'instagram' => '/(^|\.)instagram\.com$/',
            'facebook' => '/(^|\.)(facebook\.com|fb\.me|messenger\.com)$/',
            'tiktok' => '/(^|\.)tiktok\.com$/',
            'linkedin' => '/(^|\.)(linkedin\.com|lnkd\.in)$/',
            'twitter' => '/(^|\.)(twitter\.com|x\.com|t\.co)$/',
            'threads' => '/(^|\.)threads\.(net|com)$/',
            'snapchat' => '/(^|\.)snapchat\.com$/',
            'pinterest' => '/(^|\.)(pinterest\.[a-z.]+|pin\.it)$/',
            'youtube' => '/(^|\.)(youtube\.com|youtu\.be)$/',
            'whatsapp' => '/(^|\.)whatsapp\.(com|net)$/',
            'telegram' => '/(^|\.)(t\.me|telegram\.org)$/',
            'search' => '/(^|\.)(google\.[a-z.]+|bing\.com|duckduckgo\.com|search\.yahoo\.com|yandex\.[a-z]+|ecosia\.org|qwant\.com|search\.brave\.com)$/',
        ];
        foreach ($host_patterns as $source => $pattern) {
            if (preg_match($pattern, $host)) {
                return $source;
            }
        }

        $own_host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ($host === $own_host) {
            return 'direct';
        }

        return 'website';
    }

    public static function ensure_page(): void
    {
        $page_id = (int) self::get_config('page_id');
        $slug = self::get_config('slug') ?: 'links';

        if ($page_id > 0 && get_post_status($page_id) !== false) {
            return;
        }

        $existing = get_page_by_path($slug);
        if ($existing) {
            self::set_config('page_id', (string) $existing->ID);
            return;
        }

        $new_id = wp_insert_post([
            'post_title' => 'BioLinks',
            'post_name' => $slug,
            'post_status' => 'publish',
            'post_type' => 'page',
            'post_content' => '',
            'comment_status' => 'closed',
            'ping_status' => 'closed',
        ]);

        if ($new_id && !is_wp_error($new_id)) {
            self::set_config('page_id', (string) $new_id);
        }
    }

    // --- Config CRUD ---

    public static function get_config(string $key): string
    {
        global $wpdb;
        $table = self::table_config();
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM $table WHERE option_name = %s",
            $key
        ));
        return $value ?? '';
    }

    public static function set_config(string $key, string $value): void
    {
        global $wpdb;
        $table = self::table_config();
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE option_name = %s",
            $key
        ));
        if ((int) $exists > 0) {
            $wpdb->update($table, ['option_value' => $value], ['option_name' => $key]);
        } else {
            $wpdb->insert($table, ['option_name' => $key, 'option_value' => $value]);
        }
    }

    public static function get_all_config(): array
    {
        global $wpdb;
        $table = self::table_config();
        $rows = $wpdb->get_results("SELECT option_name, option_value FROM $table");
        $config = [];
        foreach ($rows as $row) {
            $config[$row->option_name] = $row->option_value;
        }
        return $config;
    }

    // --- Links CRUD ---

    public static function get_all_links(): array
    {
        global $wpdb;
        $table = self::table_links();
        return $wpdb->get_results("SELECT * FROM $table WHERE link_type <> 'post' ORDER BY position ASC");
    }

    public static function get_link(int $id): ?object
    {
        global $wpdb;
        $table = self::table_links();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
    }

    public static function get_public_links(): array
    {
        global $wpdb;
        $table = self::table_links();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE link_type <> 'post' AND (ends_at IS NULL OR ends_at > %s) ORDER BY position ASC",
            current_time('mysql')
        ));
    }

    public static function insert_link(array $data): int
    {
        global $wpdb;
        $wpdb->insert(self::table_links(), self::link_columns($data));
        return (int) $wpdb->insert_id;
    }

    public static function update_link(int $id, array $data): bool
    {
        global $wpdb;
        return $wpdb->update(self::table_links(), self::link_columns($data), ['id' => $id]) !== false;
    }

    private static function link_columns(array $data): array
    {
        return [
            'link_name' => (string) ($data['link_name'] ?? ''),
            'link_url' => (string) ($data['link_url'] ?? ''),
            'position' => (int) ($data['position'] ?? 0),
            'icon' => $data['icon'] ?? null,
            'link_type' => in_array($data['link_type'] ?? 'link', ['header', 'post'], true) ? $data['link_type'] : 'link',
            'featured' => !empty($data['featured']) ? 1 : 0,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
        ];
    }

    public static function delete_link(int $id): void
    {
        global $wpdb;
        $wpdb->delete(self::table_links(), ['id' => $id]);
        $wpdb->delete(self::table_logs(), ['link_id' => $id]);
    }

    public static function update_positions(array $ordered_ids): void
    {
        global $wpdb;
        $table = self::table_links();
        foreach ($ordered_ids as $position => $id) {
            $wpdb->update($table, ['position' => $position], ['id' => (int) $id]);
        }
    }

    public static function get_next_position(): int
    {
        global $wpdb;
        $table = self::table_links();
        $max = $wpdb->get_var("SELECT MAX(position) FROM $table");
        return $max !== null ? (int) $max + 1 : 0;
    }

    // --- Instagram media ---

    public static function upsert_ig_media(array $item): void
    {
        global $wpdb;
        $table = self::table_ig_media();
        $ig_id = (string) $item['ig_id'];
        $columns = [
            'permalink' => (string) ($item['permalink'] ?? ''),
            'caption' => (string) ($item['caption'] ?? ''),
            'media_type' => (string) ($item['media_type'] ?? ''),
            'image_url' => (string) ($item['image_url'] ?? ''),
            'posted_at' => (string) $item['posted_at'],
            'on_instagram' => 1,
            'synced_at' => current_time('mysql', true),
        ];

        $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE ig_id = %s", $ig_id));
        if ($id > 0) {
            $wpdb->update($table, $columns, ['id' => $id]);
        } else {
            $wpdb->insert($table, ['ig_id' => $ig_id] + $columns);
        }
    }

    public static function rekey_ig_media_by_permalink(string $new_ig_id, string $permalink): bool
    {
        global $wpdb;
        if ($new_ig_id === '' || $permalink === '') {
            return false;
        }
        $table = self::table_ig_media();

        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE ig_id = %s", $new_ig_id)) !== null) {
            return false;
        }
        // Shortcodes are case sensitive but the column's collation is not, so SQL narrows the rows and PHP decides.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, permalink FROM $table WHERE permalink = %s", $permalink));
        $ids = array_column(array_filter($rows, static fn(object $row): bool => $row->permalink === $permalink), 'id');
        $shortcode = self::permalink_shortcode($permalink);
        if ($ids === [] && $shortcode !== '') {
            // The two APIs may give one post's permalink in different forms (/p/ or /reel/, a query string, a missing
            // slash); the shortcode is what names the post.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, permalink FROM $table WHERE permalink LIKE %s",
                '%/' . $wpdb->esc_like($shortcode) . '%'
            ));
            foreach ($rows as $row) {
                if (self::permalink_shortcode((string) $row->permalink) === $shortcode) {
                    $ids[] = $row->id;
                }
            }
        }
        if (count($ids) !== 1) {
            return false;
        }

        return (int) $wpdb->update($table, ['ig_id' => $new_ig_id], ['id' => (int) $ids[0]]) === 1;
    }

    private static function permalink_shortcode(string $permalink): string
    {
        $pattern = '#^https://(?:www\.)?instagram\.com/(?:[A-Za-z0-9_.]+/)?(?:p|reels?|tv)/([A-Za-z0-9_-]+)(?:[/?\#]|$)#i';
        return preg_match($pattern, $permalink, $match) === 1 ? $match[1] : '';
    }

    public static function get_ig_media_list(): array
    {
        global $wpdb;
        $table = self::table_ig_media();
        $links = self::table_links();
        return $wpdb->get_results(
            "SELECT m.*, l.link_url, l.click_count FROM $table m LEFT JOIN $links l ON l.id = m.link_id
             ORDER BY m.posted_at DESC, m.id DESC"
        );
    }

    public static function get_ig_media(int $id): ?object
    {
        global $wpdb;
        $table = self::table_ig_media();
        $links = self::table_links();
        return $wpdb->get_row($wpdb->prepare(
            "SELECT m.*, l.link_url, l.click_count FROM $table m LEFT JOIN $links l ON l.id = m.link_id WHERE m.id = %d",
            $id
        ));
    }

    public static function get_ig_media_needing_images(int $limit): array
    {
        global $wpdb;
        $table = self::table_ig_media();
        // A linked post Instagram sent without an image is checked again once a day, in case its cover was changed.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT m.* FROM $table m
             LEFT JOIN {$wpdb->posts} p ON p.ID = m.attachment_id AND p.post_type = 'attachment'
             WHERE (m.attachment_id = 0 OR p.ID IS NULL)
               AND (m.image_url <> '' OR (m.link_id > 0 AND (m.image_failed_at IS NULL OR m.image_failed_at < %s)))
             ORDER BY m.image_failed_at IS NOT NULL, m.image_failed_at ASC, (m.link_id > 0) DESC, m.posted_at DESC, m.id DESC
             LIMIT %d",
            gmdate('Y-m-d H:i:s', time() - self::NO_IMAGE_RECHECK),
            $limit
        ));
    }

    public static function set_ig_media_attachment(int $id, int $attachment_id): void
    {
        global $wpdb;
        $wpdb->update(self::table_ig_media(), ['attachment_id' => $attachment_id, 'image_failed_at' => null], ['id' => $id]);
    }

    public static function set_ig_media_image_url(int $id, string $image_url): void
    {
        global $wpdb;
        $wpdb->update(self::table_ig_media(), ['image_url' => $image_url], ['id' => $id]);
    }

    public static function mark_ig_media_image_failed(int $id): void
    {
        global $wpdb;
        $wpdb->update(self::table_ig_media(), ['image_failed_at' => current_time('mysql', true)], ['id' => $id]);
    }

    public static function count_hidden_linked_posts(): int
    {
        global $wpdb;
        $table = self::table_ig_media();
        $links = self::table_links();
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $table m
             INNER JOIN $links l ON l.id = m.link_id AND l.link_type = 'post'
             LEFT JOIN {$wpdb->posts} p ON p.ID = m.attachment_id AND p.post_type = 'attachment'
             WHERE p.ID IS NULL"
        );
    }

    public static function count_linked_posts_without_image(): int
    {
        global $wpdb;
        $table = self::table_ig_media();
        $links = self::table_links();
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $table m
             INNER JOIN $links l ON l.id = m.link_id AND l.link_type = 'post'
             LEFT JOIN {$wpdb->posts} p ON p.ID = m.attachment_id AND p.post_type = 'attachment'
             WHERE p.ID IS NULL AND COALESCE(m.image_url, '') = ''"
        );
    }

    public static function mark_ig_media_presence(array $seen_ig_ids, string $oldest_seen_posted_at): int
    {
        global $wpdb;
        if ($seen_ig_ids === []) {
            return 0;
        }
        $table = self::table_ig_media();
        $seen_ig_ids = array_values(array_map('strval', $seen_ig_ids));
        $placeholders = implode(', ', array_fill(0, count($seen_ig_ids), '%s'));

        $gone = (int) $wpdb->query($wpdb->prepare(
            "UPDATE $table SET on_instagram = 0 WHERE on_instagram = 1 AND posted_at >= %s AND ig_id NOT IN ($placeholders)",
            $oldest_seen_posted_at,
            ...$seen_ig_ids
        ));
        $wpdb->query($wpdb->prepare(
            "UPDATE $table SET on_instagram = 1 WHERE ig_id IN ($placeholders)",
            ...$seen_ig_ids
        ));

        return $gone;
    }

    public static function attach_link_to_ig_media(int $media_id, string $url, string $label): int
    {
        global $wpdb;
        $media = self::get_ig_media($media_id);
        if ($media === null) {
            return 0;
        }

        $label = mb_substr($label, 0, 80);
        $data = [
            'link_name' => $label !== '' ? $label : self::caption_excerpt((string) $media->caption),
            'link_url' => $url,
            'link_type' => 'post',
        ];

        $existing = (int) $media->link_id > 0 ? self::get_link((int) $media->link_id) : null;
        if ($existing !== null) {
            $link_id = (int) $existing->id;
            $updated = self::update_link($link_id, $data + [
                'position' => (int) $existing->position,
                'starts_at' => $existing->starts_at,
                'ends_at' => $existing->ends_at,
            ]);
            if (!$updated) {
                return 0;
            }
        } else {
            $link_id = self::insert_link($data);
            if ($link_id === 0) {
                return 0;
            }
        }

        $wpdb->update(self::table_ig_media(), ['link_id' => $link_id, 'label' => $label], ['id' => $media_id]);

        return $link_id;
    }

    private static function caption_excerpt(string $caption): string
    {
        $lines = preg_split('/\R/u', trim($caption)) ?: [''];
        $first_line = trim($lines[0]);
        $excerpt = $first_line !== '' ? wp_html_excerpt($first_line, 60, '...') : '';
        return $excerpt !== '' ? $excerpt : __('Instagram post', 'biolinks');
    }

    public static function detach_link_from_ig_media(int $media_id): void
    {
        global $wpdb;
        $media = self::get_ig_media($media_id);
        if ($media === null) {
            return;
        }
        if ((int) $media->link_id > 0) {
            self::delete_link((int) $media->link_id);
        }
        $wpdb->update(self::table_ig_media(), ['link_id' => 0, 'label' => ''], ['id' => $media_id]);
    }

    public static function get_public_posts(): array
    {
        global $wpdb;
        $table = self::table_ig_media();
        $links = self::table_links();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT l.id AS link_id, l.link_url, l.link_name, l.starts_at, l.ends_at, m.label, m.caption, m.attachment_id
             FROM $table m
             INNER JOIN $links l ON l.id = m.link_id AND l.link_type = 'post'
             INNER JOIN {$wpdb->posts} p ON p.ID = m.attachment_id AND p.post_type = 'attachment'
             WHERE m.attachment_id > 0 AND (l.ends_at IS NULL OR l.ends_at > %s)
             ORDER BY m.posted_at DESC, m.id DESC",
            current_time('mysql')
        ));
    }

    // --- Click tracking ---

    public static function log_click(int $link_id, ?string $user_agent, string $source): void
    {
        global $wpdb;
        $links = self::table_links();
        $logs = self::table_logs();

        $wpdb->query($wpdb->prepare(
            "UPDATE $links SET click_count = click_count + 1 WHERE id = %d",
            $link_id
        ));

        $wpdb->insert($logs, [
            'link_id' => $link_id,
            'clicked_at' => current_time('mysql'),
            'user_agent' => $user_agent ? mb_substr($user_agent, 0, 500) : null,
            'source' => $source,
        ]);
    }

    public static function log_view(string $source): void
    {
        global $wpdb;
        $wpdb->insert(self::table_views(), [
            'viewed_at' => current_time('mysql'),
            'source' => $source,
        ]);
    }

    public static function link_exists(int $link_id): bool
    {
        global $wpdb;
        $table = self::table_links();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE id = %d AND link_type IN ('link', 'post')",
            $link_id
        )) > 0;
    }

    // --- Stats ---

    private static function since(int $days): string
    {
        return wp_date('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    }

    private static function today_start(): string
    {
        return wp_date('Y-m-d 00:00:00');
    }

    public static function get_daily_series(int $days = 30): array
    {
        global $wpdb;
        $logs = self::table_logs();
        $views = self::table_views();
        $since = wp_date('Y-m-d 00:00:00', time() - ($days - 1) * DAY_IN_SECONDS);

        $clicks = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(clicked_at) AS day, COUNT(*) AS total FROM $logs WHERE clicked_at >= %s GROUP BY DATE(clicked_at)",
            $since
        ));
        $page_views = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(viewed_at) AS day, COUNT(*) AS total FROM $views WHERE viewed_at >= %s GROUP BY DATE(viewed_at)",
            $since
        ));

        $clicks_map = [];
        foreach ($clicks as $row) {
            $clicks_map[$row->day] = (int) $row->total;
        }
        $views_map = [];
        foreach ($page_views as $row) {
            $views_map[$row->day] = (int) $row->total;
        }

        $series = ['labels' => [], 'clicks' => [], 'views' => []];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = wp_date('Y-m-d', time() - $i * DAY_IN_SECONDS);
            $series['labels'][] = $day;
            $series['clicks'][] = $clicks_map[$day] ?? 0;
            $series['views'][] = $views_map[$day] ?? 0;
        }

        return $series;
    }

    public static function get_clicks_per_link(int $days = 30): array
    {
        global $wpdb;
        $links = self::table_links();
        $logs = self::table_logs();
        $table = self::table_ig_media();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.link_name, t.link_type, MAX(m.posted_at) AS posted_at, COUNT(l.id) as clicks
             FROM $links t
             LEFT JOIN $logs l ON l.link_id = t.id AND l.clicked_at >= %s
             LEFT JOIN $table m ON m.link_id = t.id
             WHERE t.link_type IN ('link', 'post')
             GROUP BY t.id, t.link_name, t.link_type
             ORDER BY clicks DESC",
            self::since($days)
        ));

        foreach ($rows as $row) {
            if ($row->link_type === 'post') {
                $row->link_name = sprintf(
                    /* translators: 1: date the Instagram post was published, 2: its label or caption */
                    __('Instagram post of %1$s: %2$s', 'biolinks'),
                    $row->posted_at ? wp_date(get_option('date_format'), (int) strtotime($row->posted_at . ' UTC')) : '?',
                    $row->link_name
                );
            }
        }

        return $rows;
    }

    public static function get_sources(int $days = 30): array
    {
        global $wpdb;
        $logs = self::table_logs();
        $views = self::table_views();
        $since = self::since($days);

        $view_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(source, 'direct') AS source, COUNT(*) AS total FROM $views WHERE viewed_at >= %s GROUP BY COALESCE(source, 'direct')",
            $since
        ));
        $click_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(source, 'direct') AS source, COUNT(*) AS total FROM $logs WHERE clicked_at >= %s GROUP BY COALESCE(source, 'direct')",
            $since
        ));

        $sources = [];
        foreach ($view_rows as $row) {
            $sources[$row->source] = ['views' => (int) $row->total, 'clicks' => 0];
        }
        foreach ($click_rows as $row) {
            $sources[$row->source] = [
                'views' => $sources[$row->source]['views'] ?? 0,
                'clicks' => (int) $row->total,
            ];
        }

        uasort($sources, static fn(array $a, array $b): int => ($b['views'] <=> $a['views']) ?: ($b['clicks'] <=> $a['clicks']));

        return $sources;
    }

    public static function get_total_clicks_today(): int
    {
        global $wpdb;
        $table = self::table_logs();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE clicked_at >= %s",
            self::today_start()
        ));
    }

    public static function get_total_clicks_week(): int
    {
        return self::count_since(self::table_logs(), 'clicked_at', self::since(7));
    }

    public static function get_total_clicks_month(): int
    {
        return self::count_since(self::table_logs(), 'clicked_at', self::since(30));
    }

    public static function get_views_since_days(int $days): int
    {
        return self::count_since(self::table_views(), 'viewed_at', self::since($days));
    }

    public static function get_total_views(): int
    {
        global $wpdb;
        $table = self::table_views();
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
    }

    private static function count_since(string $table, string $column, string $since): int
    {
        global $wpdb;
        $column = esc_sql($column);
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE $column >= %s",
            $since
        ));
    }

    public static function get_total_clicks(): int
    {
        global $wpdb;
        $table = self::table_links();
        return (int) $wpdb->get_var("SELECT COALESCE(SUM(click_count), 0) FROM $table");
    }

    // --- Import depuis Click Tracker v2 ---

    public static function can_import_from_click_tracker(): bool
    {
        global $wpdb;
        $old_table = $wpdb->prefix . 'click_tracker';
        return $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $old_table)) === $old_table;
    }

    public static function import_from_click_tracker(): int
    {
        global $wpdb;
        $old_table = $wpdb->prefix . 'click_tracker';
        $new_table = self::table_links();

        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $new_table");
        if ($count > 0) {
            return 0;
        }

        $old_links = $wpdb->get_results("SELECT link_name, link_url, icon, position, click_count FROM $old_table ORDER BY position ASC");

        $imported = 0;
        foreach ($old_links as $link) {
            $wpdb->insert($new_table, [
                'link_name' => $link->link_name,
                'link_url' => $link->link_url,
                'icon' => $link->icon,
                'position' => (int) $link->position,
                'click_count' => (int) $link->click_count,
            ]);
            $imported++;
        }

        return $imported;
    }
}
