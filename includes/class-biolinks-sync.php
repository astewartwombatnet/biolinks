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
    private const CONFIG_KEYS = [
        'ig_token',
        'ig_username',
        'ig_token_expires',
        'ig_token_saved_at',
        'ig_last_sync',
        'ig_last_error',
        'ig_token_kind',
        'ig_account_id',
    ];
    private const EXPIRES_NEVER = 'never';

    private BioLinks_Instagram $api;
    private string $refresh_error = '';

    public function __construct(?BioLinks_Instagram $api = null)
    {
        $this->api = $api ?? new BioLinks_Instagram();
    }

    public function connect(#[\SensitiveParameter] string $token, string $account_id = ''): array
    {
        $token = trim($token);
        $account_id = trim($account_id);

        // Meta does not document token prefixes, so the prefix only picks which API to ask first, never the verdict.
        $order = str_starts_with($token, 'IG')
            ? [BioLinks_Instagram::KIND_INSTAGRAM, BioLinks_Instagram::KIND_UNIFIED]
            : [BioLinks_Instagram::KIND_UNIFIED, BioLinks_Instagram::KIND_INSTAGRAM];

        try {
            $kind = $order[0];
            $profile = $this->probe($kind, $token, $account_id);
        } catch (BioLinks_Instagram_Exception $first) {
            if (!$first->is_auth_error()) {
                throw $first;
            }
            try {
                $kind = $order[1];
                $profile = $this->probe($kind, $token, $account_id);
            } catch (BioLinks_Instagram_Exception $second) {
                // The other API also rejecting the token, or failing for a passing reason, says nothing new about the
                // token; an answer about its accounts or permissions is more specific.
                throw $second->is_auth_error() || $second->is_transient() ? $first : $second;
            }
        }

        $now = time();
        if ($kind === BioLinks_Instagram::KIND_UNIFIED) {
            // A Unified login token cannot be renewed without the app secret, so its expiry is only read, best effort.
            $expiry = $this->api->inspect_token_expiry($token);
            $expires = match (true) {
                $expiry === null => '',
                $expiry === 0 => self::EXPIRES_NEVER,
                default => (string) $expiry,
            };
        } else {
            try {
                // Instagram only refreshes a token at least a day old. A pasted token may be weeks old, so refresh it now
                // to learn a real expiry; when that fails the token is almost always brand new and has the full lifetime.
                $refreshed = $this->api->refresh_token($token);
                $token = $refreshed['token'];
                $expires = (string) $refreshed['expires_at'];
            } catch (BioLinks_Instagram_Exception) {
                $expires = (string) ($now + self::TOKEN_LIFETIME);
            }
        }

        BioLinks_DB::set_config('ig_token', $token);
        BioLinks_DB::set_config('ig_token_kind', $kind);
        BioLinks_DB::set_config('ig_account_id', $kind === BioLinks_Instagram::KIND_UNIFIED ? $profile['id'] : '');
        BioLinks_DB::set_config('ig_username', $profile['username']);
        BioLinks_DB::set_config('ig_token_saved_at', (string) $now);
        BioLinks_DB::set_config('ig_token_expires', $expires);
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

    private function probe(string $kind, #[\SensitiveParameter] string $token, string $account_id): array
    {
        if ($kind === BioLinks_Instagram::KIND_INSTAGRAM) {
            return $this->api->fetch_profile($token);
        }

        if ($account_id !== '') {
            try {
                return $this->api->fetch_unified_account($token, $account_id);
            } catch (BioLinks_Instagram_Exception $e) {
                if ($e->getCode() !== 100) {
                    throw $e;
                }
                $message = sprintf(
                    /* translators: 1: Instagram account ID entered by staff, 2: error message from Meta */
                    __('Meta found no Instagram account with ID %1$s for this token. Check the ID, or leave the Instagram account ID empty and connect again to see the accounts this token covers. Meta said: %2$s', 'biolinks'),
                    $account_id,
                    $e->getMessage()
                );
                throw new BioLinks_Instagram_Exception($message, 100, $e->kind()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
            }
        }

        try {
            $accounts = $this->api->fetch_unified_accounts($token);
        } catch (BioLinks_Instagram_Exception $e) {
            if ($e->getCode() !== 100) {
                throw $e;
            }
            // A Facebook user token, from a configuration whose token type is not a system user token, has no such list.
            $message = sprintf(
                /* translators: %s: error message from Meta */
                __('Meta could not list the Instagram accounts of this token, which usually means it is not a system user token. In API setup with Unified login, pick a configuration whose preview shows a System-user access token, then generate a new token. If the token is right, enter its Instagram account ID with it. Meta said: %s', 'biolinks'),
                $e->getMessage()
            );
            throw new BioLinks_Instagram_Exception($message, 100, $e->kind()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        if (count($accounts) === 1) {
            return $accounts[0];
        }

        if ($accounts === []) {
            $message = __('This access token does not give access to any Instagram account. In the Meta App Dashboard, check that the Instagram account was added under Generate access tokens and accepted the Instagram Tester invite, then generate a new token. If the account is set up and this still happens, enter its Instagram account ID with the token.', 'biolinks');
            throw new BioLinks_Instagram_Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        $list = implode(', ', array_map(
            static fn(array $account): string => '@' . $account['username'] . ' (' . $account['id'] . ')',
            $accounts
        ));
        $message = sprintf(
            /* translators: %s: list of Instagram accounts, each as @username followed by its ID in brackets */
            __('This access token gives access to several Instagram accounts: %s. Enter the ID of the one to show as the Instagram account ID, then connect again.', 'biolinks'),
            $list
        );
        throw new BioLinks_Instagram_Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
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
            $result = $this->sync($token, self::token_kind(), BioLinks_DB::get_config('ig_account_id'));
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

    private function sync(#[\SensitiveParameter] string $token, string $kind, string $account_id): array
    {
        $items = $this->api->fetch_media($token, self::MEDIA_LIMIT, $kind, $account_id);

        $known = array_flip(array_column(BioLinks_DB::get_ig_media_list(), 'ig_id'));
        $in_feed = [];
        $added = 0;
        foreach ($items as $item) {
            if (!isset($known[$item['ig_id']])) {
                // Meta does not say whether a post keeps its ID across its two APIs; a stored post with the same
                // permalink takes the new ID, so a site that changes token kind keeps its links and clicks.
                if (!BioLinks_DB::rekey_ig_media_by_permalink($item['ig_id'], $item['permalink'])) {
                    $added++;
                }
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
            'imported' => $this->import_pending($token, $kind, $in_feed),
        ];
    }

    private function import_pending(#[\SensitiveParameter] string $token, string $kind, array $in_feed): int
    {
        if (!self::acquire_import_lock()) {
            return 0;
        }

        $imported = 0;
        try {
            foreach (BioLinks_DB::get_ig_media_needing_images(self::IMPORT_BATCH) as $media) {
                // Instagram's image links expire, so a post outside the latest feed needs a fresh one first.
                if (!isset($in_feed[$media->ig_id])) {
                    $media = $this->refresh_image_url($token, $kind, $media);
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

    private function refresh_image_url(#[\SensitiveParameter] string $token, string $kind, object $media): ?object
    {
        try {
            $item = $this->api->fetch_media_item($token, (string) $media->ig_id, $kind);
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
        if ($token === '' || self::token_kind() === BioLinks_Instagram::KIND_UNIFIED) {
            return false;
        }

        $now = time();
        $expires = self::token_expiry();
        if ($expires === null) {
            return false;
        }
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

    public static function token_kind(): string
    {
        // A site connected before Unified login support has no kind stored; it was connected with Instagram login.
        return BioLinks_DB::get_config('ig_token_kind') === BioLinks_Instagram::KIND_UNIFIED
            ? BioLinks_Instagram::KIND_UNIFIED
            : BioLinks_Instagram::KIND_INSTAGRAM;
    }

    public static function token_expiry(): ?int
    {
        $stored = BioLinks_DB::get_config('ig_token_expires');
        return $stored === self::EXPIRES_NEVER ? null : (int) $stored;
    }

    public static function expires_soon(): bool
    {
        $expires = self::token_expiry();
        return $expires !== null && $expires > 0 && $expires - time() < self::WARN_WINDOW;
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
        if (!$e->is_permission_error()) {
            return $e->getMessage();
        }
        // Meta uses the permission codes for several causes, so its own text always follows the advice.
        if (stripos($e->getMessage(), 'not business or creator') !== false) {
            return sprintf(
                /* translators: %s: error message from Meta */
                __('Meta refused access because the Instagram account is not a Business or Creator account. Switch it to a professional account in the Instagram app, then try again. Meta said: %s', 'biolinks'),
                $e->getMessage()
            );
        }
        // The kind of the API that refused, not the stored one: a replacement token may be of the other kind.
        // Instagram login names its permissions differently, so its errors keep Meta's own wording.
        $kind = $e->kind() !== '' ? $e->kind() : self::token_kind();
        if ($kind !== BioLinks_Instagram::KIND_UNIFIED) {
            return $e->getMessage();
        }
        return sprintf(
            /* translators: %s: error message from Meta */
            __('Meta refused access to the Instagram posts. Check that the token\'s configuration includes the instagram_basic permission, then generate a new token. Meta said: %s', 'biolinks'),
            $e->getMessage()
        );
    }
}
