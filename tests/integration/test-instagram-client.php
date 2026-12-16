<?php
require __DIR__ . '/bootstrap.php';

const BL_IG = 'https://graph.instagram.com/';

function bl_json(array $body, int $code = 200): array
{
    return ['code' => $code, 'body' => (string) wp_json_encode($body)];
}

function bl_media_item(int $n, array $overrides = []): array
{
    return array_merge([
        'id' => "m$n",
        'caption' => "Post $n",
        'media_type' => 'IMAGE',
        'media_url' => "https://scontent.cdninstagram.com/m$n.jpg",
        'permalink' => "https://www.instagram.com/p/m$n/",
        'timestamp' => '2026-12-01T00:00:00+0000',
    ], $overrides);
}

function bl_media_page(int $from, int $count, ?string $next): array
{
    $items = [];
    for ($n = $from; $n < $from + $count; $n++) {
        $items[] = bl_media_item($n);
    }
    $page = ['data' => $items];
    if ($next !== null) {
        $page['paging'] = ['cursors' => ['after' => 'x'], 'next' => $next];
    }
    return $page;
}

function bl_request_urls(): array
{
    return array_map(static fn(array $request): string => $request['url'], $GLOBALS['bl_requests']);
}

function bl_catch(callable $call): ?BioLinks_Instagram_Exception
{
    try {
        $call();
    } catch (BioLinks_Instagram_Exception $e) {
        return $e;
    }
    return null;
}

$api = new BioLinks_Instagram();

bl_assert_same('https://graph.instagram.com', BioLinks_Instagram::API_BASE, 'API base');
bl_assert_same(
    'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp',
    BioLinks_Instagram::MEDIA_FIELDS,
    'media fields'
);

bl_stub_http([
    BL_IG . 'me?' => static fn(): array => bl_json(['id' => '178', 'username' => 'wombatnet']),
]);
bl_assert_same(['id' => '178', 'username' => 'wombatnet'], $api->fetch_profile('tok'), 'fetch_profile returns id and username');
$urls = bl_request_urls();
bl_assert_same(1, count($urls), 'fetch_profile makes one request');
bl_assert(
    str_starts_with($urls[0] ?? '', BL_IG . 'me?fields=id,username&') && str_contains($urls[0] ?? '', 'access_token=tok'),
    'fetch_profile requests /me?fields=id,username with the token: ' . ($urls[0] ?? '')
);
bl_assert_same(15, $GLOBALS['bl_requests'][0]['args']['timeout'] ?? null, 'requests time out after 15 seconds');
bl_assert_same('GET', $GLOBALS['bl_requests'][0]['args']['method'] ?? null, 'requests are GET');

$first = bl_media_page(1, 25, BL_IG . 'v21.0/me/media?after=x&access_token=tok');
$first['data'][1] = bl_media_item(2, [
    'media_type' => 'VIDEO',
    'media_url' => 'https://scontent.cdninstagram.com/m2.mp4',
    'thumbnail_url' => 'https://scontent.cdninstagram.com/m2-thumb.jpg',
]);
$first['data'][2] = bl_media_item(3, ['timestamp' => '2026-12-10T03:15:00+0000']);
unset($first['data'][3]['caption']);
$first['data'][4] = bl_media_item(5, ['media_type' => 'CAROUSEL_ALBUM']);
unset($first['data'][5]['media_url']);
$second = bl_media_page(26, 10, null);
$media_routes = [
    BL_IG . 'me/media?' => static fn(): array => bl_json($first),
    BL_IG . 'v21.0/me/media?' => static fn(): array => bl_json($second),
];

bl_stub_http($media_routes);
$media = $api->fetch_media('tok', 50);
bl_assert_same(35, count($media), 'fetch_media follows paging.next across two pages');
$urls = bl_request_urls();
bl_assert_same(2, count($urls), 'two pages make two requests');
bl_assert(
    str_starts_with($urls[0] ?? '', BL_IG . 'me/media?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&limit=25&')
        && str_contains($urls[0] ?? '', 'access_token=tok'),
    'first page requests /me/media with the media fields and limit=25: ' . ($urls[0] ?? '')
);
bl_assert_same(BL_IG . 'v21.0/me/media?after=x&access_token=tok', $urls[1] ?? null, 'second request is paging.next');
bl_assert_same(
    ['ig_id', 'caption', 'media_type', 'image_url', 'permalink', 'posted_at'],
    array_keys($media[0]),
    'items have the documented shape'
);
bl_assert_same([
    'ig_id' => 'm1',
    'caption' => 'Post 1',
    'media_type' => 'IMAGE',
    'image_url' => 'https://scontent.cdninstagram.com/m1.jpg',
    'permalink' => 'https://www.instagram.com/p/m1/',
    'posted_at' => '2026-12-01 00:00:00',
], $media[0], 'an image item is normalised');
bl_assert_same('https://scontent.cdninstagram.com/m2-thumb.jpg', $media[1]['image_url'], 'a video uses its thumbnail_url');
bl_assert_same('2026-12-10 03:15:00', $media[2]['posted_at'], 'timestamp converts to UTC Y-m-d H:i:s');
bl_assert_same('', $media[3]['caption'], 'a missing caption is an empty string');
bl_assert_same('https://scontent.cdninstagram.com/m5.jpg', $media[4]['image_url'], 'a carousel uses its media_url');
bl_assert_same('', $media[5]['image_url'], 'no media_url gives an empty image_url');
bl_assert_same('m35', $media[34]['ig_id'], 'second page items follow the first');

bl_stub_http([
    BL_IG . 'me/media?' => static fn(): array => bl_json(['data' => [bl_media_item(1, ['timestamp' => '2026-12-10T16:15:00+1300'])]]),
]);
bl_assert_same('2026-12-10 03:15:00', $api->fetch_media('tok', 5)[0]['posted_at'] ?? null, 'a non-UTC offset converts to UTC');

bl_stub_http($media_routes);
$media = $api->fetch_media('tok', 30);
bl_assert_same(30, count($media), 'fetch_media stops at the limit');
bl_assert_same(2, count($GLOBALS['bl_requests']), 'a limit of 30 makes exactly 2 requests');

bl_stub_http($media_routes);
bl_assert_same(20, count($api->fetch_media('tok', 20)), 'a limit below one page returns that many');
bl_assert_same(1, count($GLOBALS['bl_requests']), 'a limit below one page makes 1 request');

foreach (['https://evil.example/me/media?after=x', 'https://graph.instagram.com.evil.example/me/media', 'http://graph.instagram.com/me/media?after=x', 'https://graph.instagram.com:8443/me/media?after=x'] as $next) {
    bl_stub_http([
        'https://graph.instagram.com:8443/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
        BL_IG . 'me/media?' => static fn(): array => bl_json(bl_media_page(1, 25, $next)),
        'https://evil.example/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
        'https://graph.instagram.com.evil.example/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
        'http://graph.instagram.com/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
    ]);
    $media = $api->fetch_media('tok', 50);
    bl_assert_same(25, count($media), "paging.next $next is not followed");
    bl_assert_same(1, count($GLOBALS['bl_requests']), "paging.next $next is not requested");
}

bl_stub_http([
    BL_IG . 'me/media?' => static fn(): array|WP_Error => count($GLOBALS['bl_requests']) > 1
        ? new WP_Error('bl_loop', 'paging went on after an empty page')
        : bl_json(bl_media_page(1, 0, BL_IG . 'me/media?after=x')),
]);
$media = null;
$e = bl_catch(static function () use ($api, &$media): void {
    $media = $api->fetch_media('tok', 50);
});
bl_assert_same(null, $e?->getMessage(), 'an empty page stops paging');
bl_assert_same([], $media, 'an empty page returns nothing');

bl_stub_http([
    BL_IG . 'me/media?' => static fn(): array => bl_json(['data' => [
        bl_media_item(1, ['timestamp' => '']),
        bl_media_item(2, ['id' => '']),
        bl_media_item(3),
    ]]),
]);
bl_assert_same(
    ['m3'],
    array_column($api->fetch_media('tok', 50), 'ig_id'),
    'items without an id or a readable timestamp are skipped'
);

$secret = 'IGAAsecret-token-value';
$auth_error = static fn(): array => bl_json(['error' => [
    'message' => 'Error validating access token',
    'type' => 'OAuthException',
    'code' => 190,
]], 400);
bl_stub_http([BL_IG => $auth_error]);
foreach ([
    'fetch_profile' => static fn() => $api->fetch_profile($secret),
    'fetch_media' => static fn() => $api->fetch_media($secret, 50),
    'refresh_token' => static fn() => $api->refresh_token($secret),
] as $method => $call) {
    $e = bl_catch($call);
    bl_assert($e !== null, "$method throws BioLinks_Instagram_Exception on a Graph error");
    bl_assert_same(true, $e?->is_auth_error(), "$method: code 190 is an auth error");
    bl_assert_same(190, $e?->getCode(), "$method: the Graph code is the exception code");
    bl_assert_same('Error validating access token', $e?->getMessage(), "$method: the Graph message is kept");
    bl_assert(!str_contains((string) $e?->getMessage(), $secret), "$method: the message does not contain the token");
    bl_assert(!str_contains((string) $e?->getMessage(), 'graph.instagram.com'), "$method: the message does not contain the URL");
}

bl_stub_http([BL_IG => static fn(): array => bl_json(['error' => ['message' => 'Application request limit reached', 'code' => 4]], 403)]);
$e = bl_catch(static fn() => $api->fetch_profile('tok'));
bl_assert_same('Application request limit reached', $e?->getMessage(), 'another Graph error keeps its message');
bl_assert_same(false, $e?->is_auth_error(), 'another Graph error is not an auth error');

bl_stub_http([BL_IG => static fn(): WP_Error => new WP_Error('http_request_failed', 'timed out')]);
$e = bl_catch(static fn() => $api->fetch_profile('tok'));
bl_assert_same('Could not reach Instagram: timed out', $e?->getMessage(), 'a WP_Error says Instagram could not be reached');
bl_assert_same(false, $e?->is_auth_error(), 'a WP_Error is not an auth error');

foreach ([
    'a 500 with an HTML body' => [500, '<html>Server Error</html>', 'Unexpected response from Instagram (HTTP 500)'],
    'a 200 with a non-JSON body' => [200, 'not json', 'Unexpected response from Instagram (HTTP 200)'],
    'a 502 with JSON and no error object' => [502, '{"ok":false}', 'Unexpected response from Instagram (HTTP 502)'],
    'a 200 profile without a username' => [200, '{"id":"178"}', 'Unexpected response from Instagram (HTTP 200)'],
] as $label => [$code, $body, $message]) {
    bl_stub_http([BL_IG => static fn(): array => ['code' => $code, 'body' => $body]]);
    $e = bl_catch(static fn() => $api->fetch_profile('tok'));
    bl_assert_same($message, $e?->getMessage(), "$label gives an unexpected response");
    bl_assert_same(false, $e?->is_auth_error(), "$label is not an auth error");
}

bl_stub_http([
    BL_IG . 'refresh_access_token?' => static fn(): array => bl_json([
        'access_token' => 'new',
        'token_type' => 'bearer',
        'expires_in' => 5184000,
    ]),
]);
$refreshed = $api->refresh_token('tok');
bl_assert_same('new', $refreshed['token'] ?? null, 'refresh_token returns the new token');
bl_assert(
    abs(($refreshed['expires_at'] ?? 0) - (time() + 5184000)) <= 5,
    'refresh_token expires_at is now plus expires_in'
);
bl_assert_same(
    BL_IG . 'refresh_access_token?grant_type=ig_refresh_token&access_token=tok',
    bl_request_urls()[0] ?? null,
    'refresh_token requests /refresh_access_token with ig_refresh_token'
);

foreach ([
    'an empty access_token' => ['access_token' => '', 'expires_in' => 5184000],
    'a blank access_token' => ['access_token' => '   ', 'expires_in' => 5184000],
    'a zero expires_in' => ['access_token' => 'new', 'expires_in' => 0],
    'a negative expires_in' => ['access_token' => 'new', 'expires_in' => -5],
    'a missing access_token' => ['expires_in' => 5184000],
] as $label => $body) {
    bl_stub_http([BL_IG . 'refresh_access_token?' => static fn(): array => bl_json($body)]);
    $e = bl_catch(static fn() => $api->refresh_token('tok'));
    bl_assert_same('Unexpected response from Instagram (HTTP 200)', $e?->getMessage(), "a refresh with $label is rejected");
}

bl_stub_http([BL_IG . '17890?' => static fn(): array => bl_json(bl_media_item(7, ['id' => '17890', 'media_url' => 'https://scontent.cdninstagram.com/fresh.jpg']))]);
$item = $api->fetch_media_item('tok', '17890');
bl_assert_same('https://scontent.cdninstagram.com/fresh.jpg', $item['image_url'] ?? null, 'fetch_media_item returns a fresh image url');
bl_assert_same(
    BL_IG . '17890?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&access_token=tok',
    bl_request_urls()[0] ?? null,
    'fetch_media_item asks for the one post'
);
bl_stub_http([BL_IG => static fn(): array => bl_json(['error' => ['message' => 'Object with ID 17890 does not exist', 'code' => 100]], 400)]);
$e = bl_catch(static fn() => $api->fetch_media_item('tok', '17890'));
bl_assert_same(100, $e?->getCode(), 'fetch_media_item throws when the post is gone');
bl_stub_http([BL_IG => static fn(): array => bl_json(['id' => '17890'])]);
$e = bl_catch(static fn() => $api->fetch_media_item('tok', '17890'));
bl_assert_same('Unexpected response from Instagram (HTTP 200)', $e?->getMessage(), 'fetch_media_item rejects an item without a timestamp');

bl_done();
