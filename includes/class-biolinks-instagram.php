<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class BioLinks_Instagram_Exception extends RuntimeException
{
    // Meta's "try again later" codes: unknown error, service down, and the rate limits.
    private const TRANSIENT_CODES = [1, 2, 4, 17, 32, 341, 613];

    private string $kind;
    private bool $transient;

    public function __construct(string $message = '', int $code = 0, string $kind = '', bool $transient = false)
    {
        parent::__construct($message, $code);
        $this->kind = $kind;
        $this->transient = $transient;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function is_transient(): bool
    {
        return $this->transient || in_array($this->getCode(), self::TRANSIENT_CODES, true);
    }

    public function is_auth_error(): bool
    {
        return in_array($this->getCode(), [102, 190], true);
    }

    public function is_permission_error(): bool
    {
        $code = $this->getCode();
        return $code === 10 || ($code >= 200 && $code <= 299);
    }
}

class BioLinks_Instagram
{
    public const API_BASE = 'https://graph.instagram.com';
    public const FACEBOOK_BASE = 'https://graph.facebook.com/v27.0';
    public const MEDIA_FIELDS = 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp';
    public const KIND_INSTAGRAM = 'instagram';
    public const KIND_UNIFIED = 'unified';

    private const PAGE_SIZE = 25;
    private const MAX_PAGES = 10;
    // Every real Meta token is far longer; shorter ones only come from the test suite.
    private const REDACT_ANYWHERE_LENGTH = 20;

    public function fetch_profile(#[\SensitiveParameter] string $token): array
    {
        $data = $this->get(self::API_BASE . '/me?fields=id,username&access_token=' . rawurlencode($token), $token);

        $account = $this->normalize_account($data);
        if ($account === null) {
            throw $this->unexpected(200);
        }

        return $account;
    }

    public function fetch_unified_accounts(#[\SensitiveParameter] string $token): array
    {
        $accounts = [];
        $url = self::FACEBOOK_BASE . '/me/assigned_instagram_accounts?fields=id,username&limit=' . self::PAGE_SIZE
            . '&access_token=' . rawurlencode($token);

        foreach ($this->pages($url, self::FACEBOOK_BASE, $token, false) as $page) {
            foreach ($page as $raw) {
                $account = is_array($raw) ? $this->normalize_account($raw) : null;
                if ($account !== null) {
                    $accounts[$account['id']] = $account;
                }
            }
        }

        return array_values($accounts);
    }

    public function fetch_unified_account(#[\SensitiveParameter] string $token, string $account_id): array
    {
        $data = $this->get(
            self::FACEBOOK_BASE . '/' . rawurlencode($account_id) . '?fields=id,username&access_token=' . rawurlencode($token),
            $token
        );

        $account = $this->normalize_account($data);
        if ($account === null) {
            throw $this->unexpected(200);
        }

        return $account;
    }

    public function fetch_media(
        #[\SensitiveParameter] string $token,
        int $limit,
        string $kind = self::KIND_INSTAGRAM,
        string $account_id = ''
    ): array {
        if ($limit <= 0) {
            return [];
        }

        if ($kind === self::KIND_UNIFIED) {
            if ($account_id === '') {
                throw new BioLinks_Instagram_Exception(__('The Instagram account for this access token is not known. Paste the token again under "Replace access token" in the Instagram tab.', 'biolinks')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
            }
            $base = self::FACEBOOK_BASE;
            $path = '/' . rawurlencode($account_id) . '/media';
        } else {
            $base = self::API_BASE;
            $path = '/me/media';
        }

        $items = [];
        $url = $base . $path . '?fields=' . self::MEDIA_FIELDS . '&limit=' . self::PAGE_SIZE
            . '&access_token=' . rawurlencode($token);

        // graph.facebook.com may answer an empty page that still has a next cursor; the Instagram login route keeps its original stop.
        foreach ($this->pages($url, $base, $token, $kind !== self::KIND_UNIFIED) as $page) {
            foreach ($page as $raw) {
                $item = is_array($raw) ? $this->normalize_media($raw) : null;
                if ($item !== null) {
                    $items[] = $item;
                }
                if (count($items) >= $limit) {
                    return $items;
                }
            }
        }

        return $items;
    }

    public function fetch_media_item(
        #[\SensitiveParameter] string $token,
        string $ig_id,
        string $kind = self::KIND_INSTAGRAM
    ): array {
        $base = $kind === self::KIND_UNIFIED ? self::FACEBOOK_BASE : self::API_BASE;
        $data = $this->get(
            $base . '/' . rawurlencode($ig_id) . '?fields=' . self::MEDIA_FIELDS . '&access_token=' . rawurlencode($token),
            $token
        );

        $item = $this->normalize_media($data);
        if ($item === null) {
            throw $this->unexpected(200);
        }

        return $item;
    }

    public function inspect_token_expiry(#[\SensitiveParameter] string $token): ?int
    {
        $encoded = rawurlencode($token);
        try {
            $data = $this->get(self::FACEBOOK_BASE . '/debug_token?input_token=' . $encoded . '&access_token=' . $encoded, $token);
        } catch (BioLinks_Instagram_Exception) {
            // debug_token on the token itself is undocumented and Meta may refuse it; the expiry is then unknown.
            return null;
        }

        $info = is_array($data['data'] ?? null) ? $data['data'] : [];
        $expires_at = $info['expires_at'] ?? null;
        $readable = is_int($expires_at) || (is_string($expires_at) && ctype_digit($expires_at));
        if (($info['is_valid'] ?? null) === false || !$readable) {
            return null;
        }

        $expires_at = (int) $expires_at;
        return $expires_at >= 0 ? $expires_at : null;
    }

    public function refresh_token(#[\SensitiveParameter] string $token): array
    {
        $data = $this->get(
            self::API_BASE . '/refresh_access_token?grant_type=ig_refresh_token&access_token=' . rawurlencode($token),
            $token
        );

        $new_token = is_string($data['access_token'] ?? null) ? trim($data['access_token']) : '';
        $expires_in = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 0;
        if ($new_token === '' || $expires_in <= 0) {
            throw $this->unexpected(200);
        }

        return ['token' => $new_token, 'expires_at' => time() + $expires_in];
    }

    private function pages(
        #[\SensitiveParameter] string $url,
        string $base,
        #[\SensitiveParameter] string $token,
        bool $stop_when_empty
    ): Generator {
        for ($requests = 0; $url !== '' && $requests < self::MAX_PAGES; $requests++) {
            $data = $this->get($url, $token);
            $page = is_array($data['data'] ?? null) ? $data['data'] : [];
            if ($page === [] && $stop_when_empty) {
                return;
            }

            yield $page;

            $next = $data['paging']['next'] ?? '';
            $url = is_string($next) && $this->is_api_url($next, $base) ? $next : '';
        }
    }

    private function normalize_account(array $raw): ?array
    {
        if (!isset($raw['id'], $raw['username']) || !is_scalar($raw['id']) || !is_scalar($raw['username'])) {
            return null;
        }
        // The account ID goes into request paths; Instagram account IDs are digits.
        if (!ctype_digit((string) $raw['id'])) {
            return null;
        }

        return ['id' => (string) $raw['id'], 'username' => (string) $raw['username']];
    }

    private function normalize_media(array $raw): ?array
    {
        $ig_id = isset($raw['id']) && is_scalar($raw['id']) ? (string) $raw['id'] : '';
        $timestamp = is_string($raw['timestamp'] ?? null) ? strtotime($raw['timestamp']) : false;
        // The post ID goes into request paths, so "." and "/" must never get through.
        if (preg_match('/^[A-Za-z0-9_-]+$/', $ig_id) !== 1 || $timestamp === false) {
            return null;
        }

        $media_type = $this->scalar_string($raw, 'media_type');

        return [
            'ig_id' => $ig_id,
            'caption' => $this->scalar_string($raw, 'caption'),
            'media_type' => $media_type,
            'image_url' => $this->scalar_string($raw, $media_type === 'VIDEO' ? 'thumbnail_url' : 'media_url'),
            'permalink' => $this->scalar_string($raw, 'permalink'),
            'posted_at' => gmdate('Y-m-d H:i:s', $timestamp),
        ];
    }

    private function scalar_string(array $raw, string $key): string
    {
        return isset($raw[$key]) && is_scalar($raw[$key]) ? (string) $raw[$key] : '';
    }

    private function is_api_url(#[\SensitiveParameter] string $url, string $base): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['port'])
            && ($parts['host'] ?? '') === (string) wp_parse_url($base, PHP_URL_HOST);
    }

    private function get(#[\SensitiveParameter] string $url, #[\SensitiveParameter] string $token): array
    {
        // A redirect could lead to a host outside the two Graph API hosts this client may call.
        $response = wp_remote_get($url, ['timeout' => 15, 'redirection' => 0]);
        $kind = wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(self::FACEBOOK_BASE, PHP_URL_HOST)
            ? self::KIND_UNIFIED
            : self::KIND_INSTAGRAM;

        if (is_wp_error($response)) {
            /* translators: %s: error message from the HTTP transport */
            $message = sprintf(__('Could not reach Instagram: %s', 'biolinks'), $response->get_error_message());
            throw new BioLinks_Instagram_Exception($this->redact($message, $token), 0, $kind, true); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        $error = is_array($data) ? ($data['error'] ?? null) : null;
        if (is_array($error)) {
            // error_user_msg is the text Meta writes for people, often more specific than message.
            $parts = [];
            foreach (['message', 'error_user_msg'] as $key) {
                if (is_string($error[$key] ?? null) && trim($error[$key]) !== '') {
                    $parts[] = trim($error[$key]);
                }
            }
            if ($parts !== []) {
                $message = implode(' ', array_unique($parts));
                throw new BioLinks_Instagram_Exception($this->redact($message, $token), (int) ($error['code'] ?? 0), $kind); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
            }
        }

        if ($code !== 200 || !is_array($data)) {
            throw $this->unexpected($code, $kind); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        return $data;
    }

    private function redact(#[\SensitiveParameter] string $message, #[\SensitiveParameter] string $token): string
    {
        if ($token === '') {
            return $message;
        }

        // Meta and HTTP transports may echo the token raw, percent-encoded in either case, form-encoded or encoded twice.
        $forms = array_unique([
            $token,
            rawurlencode($token),
            urlencode($token), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- matches a form-encoded echo of the token.
            rawurlencode(rawurlencode($token)),
        ]);
        usort($forms, static fn(#[\SensitiveParameter] string $a, #[\SensitiveParameter] string $b): int => strlen($b) <=> strlen($a));

        if (strlen($token) >= self::REDACT_ANYWHERE_LENGTH) {
            return str_ireplace($forms, '[token]', $message);
        }

        // Only the short tokens of the test suite get here: whole runs only, so "tok" never rewrites the word "token".
        $quoted = array_map(static fn(#[\SensitiveParameter] string $form): string => preg_quote($form, '/'), $forms);
        $redacted = preg_replace('/(?<![A-Za-z0-9])(?:' . implode('|', $quoted) . ')(?![A-Za-z0-9])/i', '[token]', $message);

        return is_string($redacted) ? $redacted : str_ireplace($forms, '[token]', $message);
    }

    private function unexpected(int $code, string $kind = ''): BioLinks_Instagram_Exception
    {
        /* translators: %d: HTTP status code */
        $message = sprintf(__('Unexpected response from Instagram (HTTP %d)', 'biolinks'), $code);
        return new BioLinks_Instagram_Exception($message, 0, $kind, $code === 429 || $code >= 500); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
    }
}
