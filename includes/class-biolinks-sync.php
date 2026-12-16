<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class BioLinks_Sync
{
    public const CRON_HOOK = 'biolinks_ig_sync';
    public const MEDIA_LIMIT = 50;
    public const IMPORT_BATCH = 20;
    public const REFRESH_WINDOW = 30 * DAY_IN_SECONDS;
    public const REFRESH_MIN_AGE = DAY_IN_SECONDS;
    public const WARN_WINDOW = 7 * DAY_IN_SECONDS;
    public const STALE_AFTER = 2 * DAY_IN_SECONDS;
    public const IMAGE_HOSTS = ['cdninstagram.com', 'fbcdn.net'];
    public const IMPORT_LOCK = 'biolinks_ig_import_lock';

    private const TOKEN_LIFETIME = 60 * DAY_IN_SECONDS;
    private const LOCK_TIMEOUT = 10 * MINUTE_IN_SECONDS;
    private const CONFIG_KEYS = ['ig_token', 'ig_username', 'ig_token_expires', 'ig_token_saved_at', 'ig_last_sync', 'ig_last_error'];

    private BioLinks_Instagram $api;
    private string $refresh_error = '';

    public function __construct(?BioLinks_Instagram $api = null)
    {
        $this->api = $api ?? new BioLinks_Instagram();
    }

    public function connect(#[\SensitiveParameter] string $token): array
    {
        $token = trim($token);
        $profile = $this->api->fetch_profile($token);

        $now = time();
        try {
            // Instagram only refreshes a token at least a day old. A pasted token may be weeks old, so refresh it now to
            // learn a real expiry; when that fails the token is almost always brand new and has the full lifetime.
            $refreshed = $this->api->refresh_token($token);
            $token = $refreshed['token'];
            $expires = $refreshed['expires_at'];
        } catch (BioLinks_Instagram_Exception) {
            $expires = $now + self::TOKEN_LIFETIME;
        }

        BioLinks_DB::set_config('ig_token', $token);
        BioLinks_DB::set_config('ig_username', $profile['username']);
        BioLinks_DB::set_config('ig_token_saved_at', (string) $now);
        BioLinks_DB::set_config('ig_token_expires', (string) $expires);
        BioLinks_DB::set_config('ig_last_error', '');
        $this->refresh_error = '';
        self::schedule();

        try {
            $this->run();
        } catch (Throwable) {
            // run() has recorded the failure in ig_last_error; the connection itself is valid.
        }

        return $profile;
    }

    public function disconnect(): void
    {
        foreach (self::CONFIG_KEYS as $key) {
            BioLinks_DB::set_config($key, '');
        }
        self::unschedule();
    }

    public function sync_now(): array
    {
        $this->maybe_refresh_token();
        return $this->run();
    }

    public function run(): array
    {
        $token = BioLinks_DB::get_config('ig_token');
        if ($token === '') {
            $message = __('Instagram is not connected. Paste an access token in the Instagram tab.', 'biolinks');
            throw new BioLinks_Instagram_Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        try {
            $result = $this->sync($token);
        } catch (Throwable $e) {
            BioLinks_DB::set_config('ig_last_error', self::describe($e));
            throw $e;
        }

        BioLinks_DB::set_config('ig_last_sync', (string) time());
        // A refresh that failed earlier in this tick must stay visible even though reading the feed worked.
        BioLinks_DB::set_config('ig_last_error', $this->refresh_error);
        self::schedule();

        return $result;
    }

    private function sync(#[\SensitiveParameter] string $token): array
    {
        $items = $this->api->fetch_media($token, self::MEDIA_LIMIT);

        $known = array_flip(array_column(BioLinks_DB::get_ig_media_list(), 'ig_id'));
        $in_feed = [];
        $added = 0;
        foreach ($items as $item) {
            if (!isset($known[$item['ig_id']])) {
                $added++;
                $known[$item['ig_id']] = true;
            }
            $in_feed[$item['ig_id']] = true;
            BioLinks_DB::upsert_ig_media($item);
        }

        $missing = 0;
        if ($items !== []) {
            $missing = BioLinks_DB::mark_ig_media_presence(
                array_column($items, 'ig_id'),
                min(array_column($items, 'posted_at'))
            );
        }

        return [
            'fetched' => count($items),
            'added' => $added,
            'missing' => $missing,
            'imported' => $this->import_pending($token, $in_feed),
        ];
    }

    private function import_pending(#[\SensitiveParameter] string $token, array $in_feed): int
    {
        if (!self::acquire_import_lock()) {
            return 0;
        }

        $imported = 0;
        try {
            foreach (BioLinks_DB::get_ig_media_needing_images(self::IMPORT_BATCH) as $media) {
                // Instagram's image links expire, so a post outside the latest feed needs a fresh one first.
                if (!isset($in_feed[$media->ig_id])) {
                    $media = $this->refresh_image_url($token, $media);
                }
                if ($media !== null && $this->import_image($media) > 0) {
                    $imported++;
                }
            }
        } finally {
            delete_option(self::IMPORT_LOCK);
        }

        return $imported;
    }

    private function refresh_image_url(#[\SensitiveParameter] string $token, object $media): ?object
    {
        try {
            $item = $this->api->fetch_media_item($token, (string) $media->ig_id);
        } catch (BioLinks_Instagram_Exception) {
            BioLinks_DB::mark_ig_media_image_failed((int) $media->id);
            return null;
        }

        BioLinks_DB::set_ig_media_image_url((int) $media->id, $item['image_url']);
        if ($item['image_url'] === '') {
            BioLinks_DB::mark_ig_media_image_failed((int) $media->id);
            return null;
        }

        $media = clone $media;
        $media->image_url = $item['image_url'];
        return $media;
    }

    public function import_image(object $media): int
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $url = (string) $media->image_url;
        if (!self::is_image_url($url)) {
            BioLinks_DB::mark_ig_media_image_failed((int) $media->id);
            return 0;
        }

        $tmp = download_url($url, 30);
        if (is_wp_error($tmp)) {
            BioLinks_DB::mark_ig_media_image_failed((int) $media->id);
            return 0;
        }

        // Attached to the BioLinks page so "unattached media" clean-ups leave the grid images alone.
        $parent = (int) BioLinks_DB::get_config('page_id');
        $file = ['name' => 'instagram-' . $media->ig_id . '.jpg', 'tmp_name' => $tmp];
        $attachment_id = media_handle_sideload($file, $parent > 0 && get_post($parent) !== null ? $parent : 0);
        if (is_wp_error($attachment_id)) {
            wp_delete_file($tmp);
            BioLinks_DB::mark_ig_media_image_failed((int) $media->id);
            return 0;
        }

        add_post_meta($attachment_id, '_biolinks_ig_id', (string) $media->ig_id, true);
        BioLinks_DB::set_ig_media_attachment((int) $media->id, $attachment_id);

        return $attachment_id;
    }

    public static function is_image_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        foreach (self::IMAGE_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }
        return false;
    }

    private static function acquire_import_lock(): bool
    {
        if (add_option(self::IMPORT_LOCK, (string) time(), '', 'no')) {
            return true;
        }
        if (time() - (int) get_option(self::IMPORT_LOCK) < self::LOCK_TIMEOUT) {
            return false;
        }
        update_option(self::IMPORT_LOCK, (string) time(), false);
        return true;
    }

    public function maybe_refresh_token(): bool
    {
        $token = BioLinks_DB::get_config('ig_token');
        if ($token === '') {
            return false;
        }

        $now = time();
        $expires = (int) BioLinks_DB::get_config('ig_token_expires');
        $saved_at = (int) BioLinks_DB::get_config('ig_token_saved_at');
        if ($expires - $now >= self::REFRESH_WINDOW || $now - $saved_at < self::REFRESH_MIN_AGE) {
            return false;
        }

        try {
            $refreshed = $this->api->refresh_token($token);
        } catch (Throwable $e) {
            $this->refresh_error = sprintf(
                /* translators: %s: reason the renewal failed */
                __('The Instagram access token could not be renewed automatically: %s', 'biolinks'),
                self::describe($e)
            );
            BioLinks_DB::set_config('ig_last_error', $this->refresh_error);
            return false;
        }

        if (BioLinks_DB::get_config('ig_token') !== $token) {
            return false; // Disconnected or replaced while the refresh was in flight.
        }

        $this->refresh_error = '';
        BioLinks_DB::set_config('ig_token', $refreshed['token']);
        BioLinks_DB::set_config('ig_token_expires', (string) $refreshed['expires_at']);
        BioLinks_DB::set_config('ig_token_saved_at', (string) time());

        return true;
    }

    public static function token_needs_attention(): bool
    {
        if (BioLinks_DB::get_config('ig_token') === '') {
            return false;
        }

        return BioLinks_DB::get_config('ig_last_error') !== ''
            || self::expires_soon()
            || self::sync_is_stale();
    }

    public static function expires_soon(): bool
    {
        return (int) BioLinks_DB::get_config('ig_token_expires') - time() < self::WARN_WINDOW;
    }

    public static function sync_is_stale(): bool
    {
        $last_sync = (int) BioLinks_DB::get_config('ig_last_sync');
        return $last_sync > 0 && time() - $last_sync > self::STALE_AFTER;
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::CRON_HOOK) === false) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'twicedaily', self::CRON_HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public static function cron_tick(): void
    {
        try {
            (new self())->sync_now();
        } catch (Throwable) {
            // run() records every failure in ig_last_error, which the admin shows; a cron run must never fatal.
        }
    }

    public static function describe(Throwable $e): string
    {
        if (!$e instanceof BioLinks_Instagram_Exception) {
            // Never echo the message of an unexpected error: it is not ours and may carry a request URL.
            return __('Something went wrong on this site while talking to Instagram. Try Sync now again in a few minutes.', 'biolinks');
        }
        if ($e->is_auth_error()) {
            return __('Instagram rejected the access token. Generate a new token in the Meta App Dashboard and paste it under "Replace access token" in the Instagram tab.', 'biolinks');
        }
        return $e->getMessage();
    }
}
