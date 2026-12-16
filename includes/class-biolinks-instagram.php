<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class BioLinks_Instagram_Exception extends RuntimeException
{
    public function is_auth_error(): bool
    {
        return $this->getCode() === 190;
    }
}

class BioLinks_Instagram
{
    public const API_BASE = 'https://graph.instagram.com';
    public const MEDIA_FIELDS = 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp';

    private const PAGE_SIZE = 25;

    public function fetch_profile(#[\SensitiveParameter] string $token): array
    {
        $data = $this->get(self::API_BASE . '/me?fields=id,username&access_token=' . rawurlencode($token));

        if (!isset($data['id'], $data['username']) || !is_scalar($data['id']) || !is_scalar($data['username'])) {
            throw $this->unexpected(200);
        }

        return ['id' => (string) $data['id'], 'username' => (string) $data['username']];
    }

    public function fetch_media(#[\SensitiveParameter] string $token, int $limit): array
    {
        $items = [];
        $url = self::API_BASE . '/me/media?fields=' . self::MEDIA_FIELDS . '&limit=' . self::PAGE_SIZE
            . '&access_token=' . rawurlencode($token);

        while ($url !== '' && count($items) < $limit) {
            $data = $this->get($url);
            $page = is_array($data['data'] ?? null) ? $data['data'] : [];
            if ($page === []) {
                break;
            }

            foreach ($page as $raw) {
                $item = is_array($raw) ? $this->normalize_media($raw) : null;
                if ($item !== null) {
                    $items[] = $item;
                }
                if (count($items) >= $limit) {
                    break;
                }
            }

            $next = $data['paging']['next'] ?? '';
            $url = is_string($next) && $this->is_api_url($next) ? $next : '';
        }

        return $items;
    }

    public function fetch_media_item(#[\SensitiveParameter] string $token, string $ig_id): array
    {
        $data = $this->get(
            self::API_BASE . '/' . rawurlencode($ig_id) . '?fields=' . self::MEDIA_FIELDS . '&access_token=' . rawurlencode($token)
        );

        $item = $this->normalize_media($data);
        if ($item === null) {
            throw $this->unexpected(200);
        }

        return $item;
    }

    public function refresh_token(#[\SensitiveParameter] string $token): array
    {
        $data = $this->get(
            self::API_BASE . '/refresh_access_token?grant_type=ig_refresh_token&access_token=' . rawurlencode($token)
        );

        $new_token = is_string($data['access_token'] ?? null) ? trim($data['access_token']) : '';
        $expires_in = is_numeric($data['expires_in'] ?? null) ? (int) $data['expires_in'] : 0;
        if ($new_token === '' || $expires_in <= 0) {
            throw $this->unexpected(200);
        }

        return ['token' => $new_token, 'expires_at' => time() + $expires_in];
    }

    private function normalize_media(array $raw): ?array
    {
        $ig_id = isset($raw['id']) && is_scalar($raw['id']) ? (string) $raw['id'] : '';
        $timestamp = is_string($raw['timestamp'] ?? null) ? strtotime($raw['timestamp']) : false;
        if ($ig_id === '' || $timestamp === false) {
            return null;
        }

        $media_type = (string) ($raw['media_type'] ?? '');
        $image_url = $media_type === 'VIDEO' ? ($raw['thumbnail_url'] ?? '') : ($raw['media_url'] ?? '');

        return [
            'ig_id' => $ig_id,
            'caption' => (string) ($raw['caption'] ?? ''),
            'media_type' => $media_type,
            'image_url' => (string) $image_url,
            'permalink' => (string) ($raw['permalink'] ?? ''),
            'posted_at' => gmdate('Y-m-d H:i:s', $timestamp),
        ];
    }

    private function is_api_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['port'])
            && ($parts['host'] ?? '') === (string) wp_parse_url(self::API_BASE, PHP_URL_HOST);
    }

    private function get(#[\SensitiveParameter] string $url): array
    {
        $response = wp_remote_get($url, ['timeout' => 15]);

        if (is_wp_error($response)) {
            /* translators: %s: error message from the HTTP transport */
            $message = sprintf(__('Could not reach Instagram: %s', 'biolinks'), $response->get_error_message());
            throw new BioLinks_Instagram_Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        $error = is_array($data) ? ($data['error'] ?? null) : null;
        if (is_array($error) && is_string($error['message'] ?? null) && $error['message'] !== '') {
            throw new BioLinks_Instagram_Exception($error['message'], (int) ($error['code'] ?? 0)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        if ($code !== 200 || !is_array($data)) {
            throw $this->unexpected($code); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
        }

        return $data;
    }

    private function unexpected(int $code): BioLinks_Instagram_Exception
    {
        /* translators: %d: HTTP status code */
        $message = sprintf(__('Unexpected response from Instagram (HTTP %d)', 'biolinks'), $code);
        return new BioLinks_Instagram_Exception($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
    }
}
