<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    fwrite(STDERR, "Run through tests/run.sh: this file needs a loaded WordPress.\n");
    exit(1);
}

$GLOBALS['bl_assertions'] = 0;
$GLOBALS['bl_failures'] = [];
$GLOBALS['bl_requests'] = [];
$GLOBALS['bl_routes'] = null;
$GLOBALS['bl_done_called'] = false;

register_shutdown_function(static function (): void {
    if ($GLOBALS['bl_done_called']) {
        return;
    }
    printf("\nFAIL test ended before bl_done() after %d assertions\n", $GLOBALS['bl_assertions']);
    bl_print_failures();
    exit(1);
});

function bl_assert(bool $condition, string $message): void
{
    $GLOBALS['bl_assertions']++;
    if (!$condition) {
        $GLOBALS['bl_failures'][] = $message;
    }
}

function bl_assert_same(mixed $expected, mixed $actual, string $message): void
{
    $GLOBALS['bl_assertions']++;
    if ($expected !== $actual) {
        $GLOBALS['bl_failures'][] = sprintf(
            "%s\n    expected: %s\n    actual:   %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        );
    }
}

function bl_print_failures(): void
{
    foreach ($GLOBALS['bl_failures'] as $failure) {
        printf("  - %s\n", $failure);
    }
}

function bl_done(): void
{
    $GLOBALS['bl_done_called'] = true;
    $failures = $GLOBALS['bl_failures'];
    if ($failures === []) {
        printf("ok %d assertions\n", $GLOBALS['bl_assertions']);
        return;
    }
    printf("FAIL %d of %d assertions\n", count($failures), $GLOBALS['bl_assertions']);
    bl_print_failures();
    exit(1);
}

function bl_reset(): void
{
    global $wpdb;

    $like = $wpdb->esc_like($wpdb->prefix . 'biolinks_') . '%';
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like)) as $table) {
        $wpdb->query("TRUNCATE TABLE `$table`");
    }

    $attachments = get_posts([
        'post_type' => 'attachment',
        'post_status' => 'any',
        'meta_key' => '_biolinks_ig_id',
        'fields' => 'ids',
        'numberposts' => -1,
    ]);
    foreach ($attachments as $attachment_id) {
        wp_delete_attachment((int) $attachment_id, true);
    }

    delete_option('biolinks_schema_version');
    BioLinks_DB::maybe_upgrade();

    if (class_exists('BioLinks_Sync')) {
        wp_clear_scheduled_hook(BioLinks_Sync::CRON_HOOK);
        delete_option(BioLinks_Sync::IMPORT_LOCK);
    }
}

function bl_stub_http(array $routes): void
{
    uksort($routes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
    $GLOBALS['bl_routes'] = $routes;
    $GLOBALS['bl_requests'] = [];

    static $installed = false;
    if ($installed) {
        return;
    }
    $installed = true;

    add_filter('pre_http_request', static function ($pre, array $args, string $url) {
        $GLOBALS['bl_requests'][] = ['url' => $url, 'args' => $args];

        foreach ($GLOBALS['bl_routes'] ?? [] as $prefix => $handler) {
            if (!str_starts_with($url, (string) $prefix)) {
                continue;
            }
            $result = $handler($url, $args);
            if (is_wp_error($result)) {
                return $result;
            }
            return [
                'headers' => [],
                'body' => $result['body'],
                'response' => [
                    'code' => $result['code'],
                    'message' => get_status_header_desc($result['code']),
                ],
                'cookies' => [],
                'filename' => $args['filename'] ?? null,
            ];
        }

        bl_assert(false, "unexpected HTTP request: $url");
        return new WP_Error('bl_unrouted', "No stub route for $url");
    }, 10, 3);
}

function bl_jpeg_response(): callable
{
    return static function (string $url, array $args): array {
        $image = imagecreatetruecolor(640, 640);
        imagefill($image, 0, 0, imagecolorallocate($image, 10, 114, 134));

        if (!empty($args['filename'])) {
            imagejpeg($image, $args['filename']);
            return ['code' => 200, 'body' => ''];
        }

        ob_start();
        imagejpeg($image);
        return ['code' => 200, 'body' => (string) ob_get_clean()];
    };
}

function bl_http(string $method, string $path, array $form = [], array $headers = []): array
{
    $curl = curl_init(untrailingslashit(home_url()) . $path);
    $response_headers = [];
    curl_setopt_array($curl, [
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$response_headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $response_headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => array_map(
            static fn($name, $value): string => "$name: $value",
            array_keys($headers),
            array_values($headers)
        ),
    ]);
    if ($form !== []) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
    }

    $body = curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($body === false) {
        bl_assert(false, "bench HTTP $method $path failed: $error");
        return ['code' => 0, 'body' => '', 'headers' => []];
    }
    return ['code' => $code, 'body' => (string) $body, 'headers' => $response_headers];
}
