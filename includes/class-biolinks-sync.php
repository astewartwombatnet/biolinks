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

    private const TOKEN_LIFETIME = 60 * DAY_IN_SECONDS;
    private const CONFIG_KEYS = ['ig_token', 'ig_username', 'ig_token_expires', 'ig_token_saved_at', 'ig_last_sync', 'ig_last_error'];

    private BioLinks_Instagram $api;
    private string $refresh_error = '';

    public function __construct(?BioLinks_Instagram $api = null)
    {
        $this->api = $api ?? new BioLinks_Instagram();
    }

    public function connect(string $token): array
    {
        $token = trim($token);

        try {
            $profile = $this->api->fetch_profile($token);
        } catch (BioLinks_Instagram_Exception $e) {
            BioLinks_DB::set_config('ig_last_error', $e->getMessage());
            throw $e;
        }

        $now = time();
        BioLinks_DB::set_config('ig_token', $token);
        BioLinks_DB::set_config('ig_username', $profile['username']);
        BioLinks_DB::set_config('ig_token_saved_at', (string) $now);
        BioLinks_DB::set_config('ig_token_expires', (string) ($now + self::TOKEN_LIFETIME));
        BioLinks_DB::set_config('ig_last_error', '');
        $this->refresh_error = '';
        self::schedule();

        try {
            $this->run();
        } catch (BioLinks_Instagram_Exception $e) {
            // run() has already recorded the error in ig_last_error; the connection itself is valid.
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

    public function run(): array
    {
        $token = BioLinks_DB::get_config('ig_token');
        if ($token === '') {
            $message = __('Instagram is not connected. Paste an access token in the Instagram tab.', 'biolinks');
            throw new BioLinks_Instagram_Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        try {
            $items = $this->api->fetch_media($token, self::MEDIA_LIMIT);
        } catch (BioLinks_Instagram_Exception $e) {
            BioLinks_DB::set_config('ig_last_error', self::error_message($e));
            throw $e;
        }

        $known = array_flip(array_column(BioLinks_DB::get_ig_media_list(), 'ig_id'));
        $added = 0;
        foreach ($items as $item) {
            if (!isset($known[$item['ig_id']])) {
                $added++;
                $known[$item['ig_id']] = true;
            }
            BioLinks_DB::upsert_ig_media($item);
        }

        $missing = 0;
        if ($items !== []) {
            $missing = BioLinks_DB::mark_ig_media_presence(
                array_column($items, 'ig_id'),
                min(array_column($items, 'posted_at'))
            );
        }

        $imported = 0;
        foreach (BioLinks_DB::get_ig_media_needing_images(self::IMPORT_BATCH) as $media) {
            if ($this->import_image($media) > 0) {
                $imported++;
            }
        }

        BioLinks_DB::set_config('ig_last_sync', (string) time());
        // A refresh that failed earlier in this tick must stay visible even though reading the feed worked.
        BioLinks_DB::set_config('ig_last_error', $this->refresh_error);

        return ['fetched' => count($items), 'added' => $added, 'missing' => $missing, 'imported' => $imported];
    }

    public function import_image(object $media): int
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = download_url((string) $media->image_url, 30);
        if (is_wp_error($tmp)) {
            return 0;
        }

        $attachment_id = media_handle_sideload(['name' => 'instagram-' . $media->ig_id . '.jpg', 'tmp_name' => $tmp], 0);
        if (is_wp_error($attachment_id)) {
            wp_delete_file($tmp);
            return 0;
        }

        add_post_meta($attachment_id, '_biolinks_ig_id', (string) $media->ig_id, true);
        BioLinks_DB::set_ig_media_attachment((int) $media->id, $attachment_id);

        return $attachment_id;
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
        } catch (BioLinks_Instagram_Exception $e) {
            $this->refresh_error = self::error_message($e);
            BioLinks_DB::set_config('ig_last_error', $this->refresh_error);
            return false;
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
            || (int) BioLinks_DB::get_config('ig_token_expires') - time() < self::WARN_WINDOW;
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
            $sync = new self();
            $sync->maybe_refresh_token();
            $sync->run();
        } catch (Throwable $e) {
            // Errors are recorded in ig_last_error and surfaced in the admin; a cron run must never fatal.
        }
    }

    private static function error_message(BioLinks_Instagram_Exception $e): string
    {
        if ($e->is_auth_error()) {
            return __('Instagram rejected the access token. Generate a new token in the Meta App Dashboard and paste it in the Instagram tab.', 'biolinks');
        }
        return $e->getMessage();
    }
}
