<?php
require __DIR__ . '/bootstrap.php';

const BL_IG = 'https://graph.instagram.com/';
const BL_FB = 'https://graph.facebook.com/v27.0/';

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

bl_assert_same('instagram', BioLinks_Instagram::KIND_INSTAGRAM, 'Instagram login kind');
bl_assert_same('unified', BioLinks_Instagram::KIND_UNIFIED, 'Unified login kind');
bl_assert_same('https://graph.facebook.com/v27.0', BioLinks_Instagram::FACEBOOK_BASE, 'Facebook Graph base is pinned to v27.0');

$account = ['id' => '17841400000000001', 'username' => 'wombatnet'];
$second_account = ['id' => '17841400000000002', 'username' => 'wombatnet_shop'];
foreach ([
    'no account' => [],
    'one account' => [$account],
    'two accounts' => [$account, $second_account],
] as $label => $accounts) {
    bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => $accounts])]);
    bl_assert_same($accounts, $api->fetch_unified_accounts('EAAtok'), "fetch_unified_accounts returns $label");
    $urls = bl_request_urls();
    bl_assert_same(1, count($urls), "fetch_unified_accounts with $label makes one request");
    bl_assert(
        str_starts_with($urls[0] ?? '', BL_FB . 'me/assigned_instagram_accounts?fields=id,username')
            && str_contains($urls[0] ?? '', 'access_token=EAAtok'),
        'fetch_unified_accounts requests /me/assigned_instagram_accounts with the token: ' . ($urls[0] ?? '')
    );
}

bl_stub_http([
    BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json([
        'data' => [$account, ['id' => '17841400000000003'], ['username' => 'no_id'], ['id' => ['x'], 'username' => 'bad'], 'junk'],
        'paging' => ['next' => BL_FB . 'accounts-page-2?after=x'],
    ]),
    BL_FB . 'accounts-page-2?' => static fn(): array => bl_json(['data' => [$second_account]]),
]);
bl_assert_same(
    [$account, $second_account],
    $api->fetch_unified_accounts('EAAtok'),
    'fetch_unified_accounts follows paging.next and skips entries without an id and a username'
);
bl_assert_same(2, count(bl_request_urls()), 'fetch_unified_accounts reads both pages');

bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json([
    'data' => [$account],
    'paging' => ['next' => BL_FB . 'me/assigned_instagram_accounts?after=x'],
])]);
bl_assert_same([$account], $api->fetch_unified_accounts('EAAtok'), 'fetch_unified_accounts lists an account repeated across pages once');
bl_assert_same(10, count(bl_request_urls()), 'fetch_unified_accounts makes at most 10 requests');

bl_stub_http([BL_FB . '17841400000000001?' => static fn(): array => bl_json($account)]);
bl_assert_same($account, $api->fetch_unified_account('EAAtok', '17841400000000001'), 'fetch_unified_account returns id and username');
$urls = bl_request_urls();
bl_assert(
    str_starts_with($urls[0] ?? '', BL_FB . '17841400000000001?fields=id,username')
        && str_contains($urls[0] ?? '', 'access_token=EAAtok'),
    'fetch_unified_account requests /{id}?fields=id,username: ' . ($urls[0] ?? '')
);
bl_stub_http([BL_FB => static fn(): array => bl_json(['id' => '17841400000000001'])]);
$e = bl_catch(static fn() => $api->fetch_unified_account('EAAtok', '17841400000000001'));
bl_assert_same('Unexpected response from Instagram (HTTP 200)', $e?->getMessage(), 'fetch_unified_account rejects an account without a username');

$unified_media = BL_FB . '17841400000000001/media?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&limit=25';
bl_stub_http([
    $unified_media => static fn(): array => bl_json(bl_media_page(1, 25, BL_FB . '17841400000000001/media?after=x')),
    BL_FB . '17841400000000001/media?after=x' => static fn(): array => bl_json(bl_media_page(26, 10, null)),
]);
$media = $api->fetch_media('EAAtok', 50, 'unified', '17841400000000001');
bl_assert_same(35, count($media), 'unified fetch_media follows paging.next on graph.facebook.com');
$urls = bl_request_urls();
bl_assert(
    str_starts_with($urls[0] ?? '', $unified_media . '&') && str_contains($urls[0] ?? '', 'access_token=EAAtok'),
    'unified fetch_media requests /{account}/media with the media fields and limit=25: ' . ($urls[0] ?? '')
);
bl_assert_same(BL_FB . '17841400000000001/media?after=x', $urls[1] ?? null, 'unified second request is paging.next');
bl_assert_same('m1', $media[0]['ig_id'] ?? null, 'unified items are normalised');

foreach ([BL_IG . 'me/media?after=x', 'https://evil.example/media?after=x', 'https://graph.facebook.com:8443/v27.0/x?after=x', 'http://graph.facebook.com/v27.0/x?after=x'] as $next) {
    bl_stub_http([
        $unified_media => static fn(): array => bl_json(bl_media_page(1, 25, $next)),
        BL_IG => static fn(): array => bl_json(bl_media_page(100, 25, null)),
        'https://evil.example/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
        'https://graph.facebook.com:8443/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
        'http://graph.facebook.com/' => static fn(): array => bl_json(bl_media_page(100, 25, null)),
    ]);
    bl_assert_same(25, count($api->fetch_media('EAAtok', 50, 'unified', '17841400000000001')), "unified paging.next $next is not followed");
    bl_assert_same(1, count(bl_request_urls()), "unified paging.next $next is not requested");
}

bl_stub_http([
    BL_IG . 'me/media?' => static fn(): array => bl_json(bl_media_page(1, 25, BL_FB . '17841400000000001/media?after=x')),
    BL_FB => static fn(): array => bl_json(bl_media_page(100, 25, null)),
]);
bl_assert_same(25, count($api->fetch_media('IGtok', 50)), 'Instagram paging.next on graph.facebook.com is not followed');
$urls = bl_request_urls();
bl_assert_same(1, count($urls), 'Instagram paging.next on graph.facebook.com is not requested');
bl_assert_same(
    BL_IG . 'me/media?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&limit=25&access_token=IGtok',
    $urls[0] ?? null,
    'the Instagram kind still requests graph.instagram.com/me/media exactly as before'
);

bl_stub_http([
    $unified_media => static fn(): array => bl_json(bl_media_page(1, 0, BL_FB . '17841400000000001/media?after=1')),
    BL_FB . '17841400000000001/media?after=1' => static fn(): array => bl_json(bl_media_page(1, 3, null)),
]);
$media = $api->fetch_media('EAAtok', 50, 'unified', '17841400000000001');
bl_assert_same(3, count($media), 'unified fetch_media keeps following after an empty page with a next');
bl_assert_same(2, count(bl_request_urls()), 'an empty unified page with a next makes a second request');

bl_stub_http([BL_FB . '17841400000000001/media?' => static fn(): array => bl_json(bl_media_page(1, 0, BL_FB . '17841400000000001/media?after=x'))]);
$media = null;
$e = bl_catch(static function () use ($api, &$media): void {
    $media = $api->fetch_media('EAAtok', 50, 'unified', '17841400000000001');
});
bl_assert_same(null, $e?->getMessage(), 'endless unified paging does not throw');
bl_assert_same([], $media, 'endless empty unified pages return nothing');
bl_assert_same(10, count(bl_request_urls()), 'unified paging stops after 10 requests');

bl_stub_http([BL_FB . '1790?' => static fn(): array => bl_json(bl_media_item(9, ['id' => '1790']))]);
$item = $api->fetch_media_item('EAAtok', '1790', 'unified');
bl_assert_same('1790', $item['ig_id'] ?? null, 'unified fetch_media_item returns the post');
bl_assert_same(
    BL_FB . '1790?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&access_token=EAAtok',
    bl_request_urls()[0] ?? null,
    'unified fetch_media_item asks graph.facebook.com for the one post'
);

$bare = bl_media_item(11, ['id' => '1791', 'media_type' => 'VIDEO']);
unset($bare['caption'], $bare['media_url']);
bl_stub_http([BL_FB . '1791?' => static fn(): array => bl_json($bare)]);
$item = $api->fetch_media_item('EAAtok', '1791', 'unified');
bl_assert_same('', $item['caption'] ?? null, 'a caption-less unified item has an empty caption');
bl_assert_same('', $item['image_url'] ?? null, 'a unified video without thumbnail_url has an empty image_url');

foreach ([
    'expires_at 0' => [bl_json(['data' => ['is_valid' => true, 'expires_at' => 0]]), 0],
    'a timestamp' => [bl_json(['data' => ['is_valid' => true, 'expires_at' => 1900000000]]), 1900000000],
    'an error body' => [bl_json(['error' => ['message' => 'Unsupported request', 'code' => 100]], 400), null],
    'is_valid false' => [bl_json(['data' => ['is_valid' => false, 'expires_at' => 1900000000]]), null],
    'no expires_at' => [bl_json(['data' => ['is_valid' => true]]), null],
    'a WP_Error' => [new WP_Error('http_request_failed', 'timed out'), null],
] as $label => [$response, $expected]) {
    bl_stub_http([BL_FB . 'debug_token?' => static fn(): array|WP_Error => $response]);
    bl_assert_same($expected, $api->inspect_token_expiry('EAAtok'), "inspect_token_expiry with $label");
    bl_assert_same(
        BL_FB . 'debug_token?input_token=EAAtok&access_token=EAAtok',
        bl_request_urls()[0] ?? null,
        "inspect_token_expiry with $label asks debug_token about the token itself"
    );
}

foreach ([102 => [true, false], 190 => [true, false], 10 => [false, true], 200 => [false, true], 299 => [false, true], 4 => [false, false], 300 => [false, false], 0 => [false, false]] as $code => [$auth, $permission]) {
    $e = new BioLinks_Instagram_Exception('x', $code);
    bl_assert_same($auth, $e->is_auth_error(), "code $code is_auth_error");
    bl_assert_same($permission, $e->is_permission_error(), "code $code is_permission_error");
}

$echoed = 'EAAsecret123';
foreach ([
    'a Graph error' => static fn(): array => bl_json(['error' => ['message' => "Malformed access token $echoed", 'code' => 190]], 400),
    'a URL-encoded Graph error' => static fn(): array => bl_json(['error' => ['message' => 'Bad token ' . rawurlencode("$echoed+/="), 'code' => 190]], 400),
    'a WP_Error' => static fn(): WP_Error => new WP_Error('http_request_failed', "cURL error 28 for access_token=$echoed"),
] as $label => $handler) {
    bl_stub_http([BL_FB => $handler, BL_IG => $handler]);
    $token = str_contains($label, 'URL-encoded') ? "$echoed+/=" : $echoed;
    foreach ([
        'fetch_unified_accounts' => static fn() => $api->fetch_unified_accounts($token),
        'unified fetch_media' => static fn() => $api->fetch_media($token, 50, 'unified', '17841400000000001'),
        'fetch_profile' => static fn() => $api->fetch_profile($token),
    ] as $method => $call) {
        $e = bl_catch($call);
        bl_assert($e !== null, "$method with $label throws");
        bl_assert(!str_contains((string) $e?->getMessage(), $echoed), "$method with $label: the message does not contain the token: " . $e?->getMessage());
        bl_assert(str_contains((string) $e?->getMessage(), '[token]'), "$method with $label: the token is replaced with [token]");
    }
}

bl_stub_http([BL_IG => static fn(): array => bl_json(['error' => ['message' => 'The access token is not valid', 'code' => 190]], 400)]);
$e = bl_catch(static fn() => $api->fetch_profile('tok'));
bl_assert_same('The access token is not valid', $e?->getMessage(), 'redaction of a short test token leaves a word that merely contains it alone');

$long = 'EAAGm0PX4ZCpsBAsecretSECRET123';
$long_symbols = 'EAAGm0PX4ZCpsBAsecret+/=';
foreach ([
    'a token after a percent-encoded =' => [
        $long,
        static fn(string $url): WP_Error => new WP_Error('blocked', 'Request blocked: ' . rawurlencode($url)),
    ],
    'a lowercase percent-encoded token' => [
        $long_symbols,
        static fn(): array => bl_json(['error' => ['message' => 'Bad token ' . strtr(rawurlencode($long_symbols), ['%2B' => '%2b', '%2F' => '%2f', '%3D' => '%3d']), 'code' => 190]], 400),
    ],
    'a token run together with letters and digits' => [
        $long,
        static fn(): array => bl_json(['error' => ['message' => "token:{$long}abc or x{$long}9", 'code' => 190]], 400),
    ],
    'a doubly encoded token' => [
        $long_symbols,
        static fn(): WP_Error => new WP_Error('blocked', 'Blocked ' . rawurlencode(rawurlencode($long_symbols))),
    ],
] as $label => [$token, $handler]) {
    bl_stub_http([BL_FB => $handler, BL_IG => $handler]);
    foreach ([
        'fetch_unified_accounts' => static fn() => $api->fetch_unified_accounts($token),
        'fetch_profile' => static fn() => $api->fetch_profile($token),
    ] as $method => $call) {
        $e = bl_catch($call);
        $message = (string) $e?->getMessage();
        bl_assert($e !== null, "$method with $label throws");
        bl_assert(
            stripos($message, 'EAAGm0PX4ZCpsBAsecret') === false,
            "$method with $label: the message does not contain the token: $message"
        );
        bl_assert(str_contains($message, '[token]'), "$method with $label: the token is replaced with [token]");
    }
}

$huge = 'EAA' . str_repeat('x', 40000);
bl_stub_http([BL_IG => static fn(): array => bl_json(['error' => ['message' => 'Something failed for you', 'code' => 1]], 400)]);
$e = bl_catch(static fn() => $api->fetch_profile($huge));
bl_assert_same('Something failed for you', $e?->getMessage(), 'a very long token still leaves the error message intact');
bl_stub_http([BL_IG => static fn(): array => bl_json(['error' => ['message' => "Bad token $huge.", 'code' => 190]], 400)]);
$e = bl_catch(static fn() => $api->fetch_profile($huge));
bl_assert_same('Bad token [token].', $e?->getMessage(), 'a very long token is redacted');

bl_stub_http([]);
$e = bl_catch(static fn() => $api->fetch_media('EAAtok', 50, 'unified', ''));
bl_assert($e !== null, 'unified fetch_media without an account ID throws a BioLinks_Instagram_Exception');
bl_assert(str_contains((string) $e?->getMessage(), 'Replace access token'), 'unified fetch_media without an account ID tells staff to paste the token again: ' . $e?->getMessage());
bl_assert_same([], bl_request_urls(), 'unified fetch_media without an account ID makes no request');

// Redirects are never followed: a 30x could send the client to a host outside graph.instagram.com and graph.facebook.com.
foreach ([
    'fetch_profile' => [BL_IG, static fn() => $api->fetch_profile('IGtok')],
    'fetch_unified_accounts' => [BL_FB, static fn() => $api->fetch_unified_accounts('EAAtok')],
    'unified fetch_media' => [BL_FB, static fn() => $api->fetch_media('EAAtok', 50, 'unified', '17841400000000001')],
    'fetch_media' => [BL_IG, static fn() => $api->fetch_media('IGtok', 50)],
] as $method => [$base, $call]) {
    bl_stub_http([$base => static fn(): array => ['code' => 302, 'body' => '']]);
    $e = bl_catch($call);
    bl_assert_same('Unexpected response from Instagram (HTTP 302)', $e?->getMessage(), "$method fails on a redirect");
    bl_assert_same(1, count($GLOBALS['bl_requests']), "$method makes a single request on a redirect");
    bl_assert_same(0, $GLOBALS['bl_requests'][0]['args']['redirection'] ?? null, "$method tells WordPress not to follow redirects");
}

// Meta's text meant for people, error_user_msg, is kept after its message, without the token.
$long_token = 'EAAGm0PX4ZCpsBAsecretSecretSecret';
bl_stub_http([BL_FB => static fn(): array => bl_json(['error' => [
    'message' => 'An unknown error has occurred.',
    'code' => 1,
    'error_subcode' => 99,
    'error_user_title' => 'Title X',
    'error_user_msg' => "Check the account linked to $long_token.",
]], 400)]);
$e = bl_catch(static fn() => $api->fetch_unified_accounts($long_token));
bl_assert_same('An unknown error has occurred. Check the account linked to [token].', $e?->getMessage(), 'error_user_msg follows the message, redacted');
bl_stub_http([BL_FB => static fn(): array => bl_json(['error' => ['message' => 'Same text', 'error_user_msg' => 'Same text', 'code' => 1]], 400)]);
bl_assert_same('Same text', bl_catch(static fn() => $api->fetch_unified_accounts('EAAtok'))?->getMessage(), 'an error_user_msg equal to the message is not repeated');
bl_stub_http([BL_FB => static fn(): array => bl_json(['error' => ['error_user_msg' => 'Only for people', 'code' => 1]], 400)]);
bl_assert_same('Only for people', bl_catch(static fn() => $api->fetch_unified_accounts('EAAtok'))?->getMessage(), 'an error with only error_user_msg is still an error');

// An exception says which API answered and whether it is worth trying again later.
bl_stub_http([
    BL_FB => static fn(): array => bl_json(['error' => ['message' => 'No permission', 'code' => 10]], 403),
    BL_IG => static fn(): array => bl_json(['error' => ['message' => 'No permission', 'code' => 10]], 403),
]);
bl_assert_same('unified', bl_catch(static fn() => $api->fetch_unified_accounts('EAAtok'))?->kind(), 'an error from graph.facebook.com is of the unified kind');
bl_assert_same('instagram', bl_catch(static fn() => $api->fetch_profile('IGtok'))?->kind(), 'an error from graph.instagram.com is of the instagram kind');
foreach ([
    'a transport error' => [static fn(): WP_Error => new WP_Error('http_request_failed', 'timed out'), true],
    'HTTP 500' => [static fn(): array => ['code' => 500, 'body' => 'oops'], true],
    'HTTP 503' => [static fn(): array => ['code' => 503, 'body' => ''], true],
    'HTTP 429' => [static fn(): array => ['code' => 429, 'body' => ''], true],
    'code 1' => [static fn(): array => bl_json(['error' => ['message' => 'Unknown', 'code' => 1]], 500), true],
    'code 2' => [static fn(): array => bl_json(['error' => ['message' => 'Unavailable', 'code' => 2]], 503), true],
    'code 4' => [static fn(): array => bl_json(['error' => ['message' => 'Limit', 'code' => 4]], 403), true],
    'code 17' => [static fn(): array => bl_json(['error' => ['message' => 'Limit', 'code' => 17]], 403), true],
    'code 32' => [static fn(): array => bl_json(['error' => ['message' => 'Limit', 'code' => 32]], 403), true],
    'code 341' => [static fn(): array => bl_json(['error' => ['message' => 'Limit', 'code' => 341]], 403), true],
    'code 613' => [static fn(): array => bl_json(['error' => ['message' => 'Limit', 'code' => 613]], 403), true],
    'code 190' => [static fn(): array => bl_json(['error' => ['message' => 'Bad token', 'code' => 190]], 400), false],
    'code 10' => [static fn(): array => bl_json(['error' => ['message' => 'No permission', 'code' => 10]], 403), false],
    'code 100' => [static fn(): array => bl_json(['error' => ['message' => 'Unsupported get request', 'code' => 100]], 400), false],
    'HTTP 302' => [static fn(): array => ['code' => 302, 'body' => ''], false],
    'HTTP 404' => [static fn(): array => ['code' => 404, 'body' => ''], false],
] as $label => [$handler, $transient]) {
    bl_stub_http([BL_FB => $handler]);
    $e = bl_catch(static fn() => $api->fetch_unified_accounts('EAAtok'));
    bl_assert_same($transient, $e?->is_transient(), "$label is transient: " . var_export($transient, true));
}

// IDs from Meta go into request paths, so only IDs made of safe characters are accepted.
bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => [
    ['id' => '..', 'username' => 'dots'],
    ['id' => '1784/media', 'username' => 'slash'],
    ['id' => '17841400000000001', 'username' => 'wombatnet'],
]])]);
bl_assert_same([$account], $api->fetch_unified_accounts('EAAtok'), 'fetch_unified_accounts skips accounts whose ID is not digits');
bl_stub_http([BL_FB => static fn(): array => bl_json(['id' => '..', 'username' => 'dots'])]);
bl_assert_same('Unexpected response from Instagram (HTTP 200)', bl_catch(static fn() => $api->fetch_unified_account('EAAtok', '17841400000000001'))?->getMessage(), 'fetch_unified_account rejects an account ID that is not digits');
bl_stub_http([BL_IG . 'me?' => static fn(): array => bl_json(['id' => '../me', 'username' => 'dots'])]);
bl_assert_same('Unexpected response from Instagram (HTTP 200)', bl_catch(static fn() => $api->fetch_profile('IGtok'))?->getMessage(), 'fetch_profile rejects an account ID that is not digits');
bl_stub_http([BL_FB . '17841400000000001/media?' => static fn(): array => bl_json(['data' => [
    bl_media_item(1, ['id' => '..']),
    bl_media_item(2, ['id' => '../x']),
    bl_media_item(3, ['id' => 'm3?fields=x']),
    bl_media_item(4, ['id' => '17890000000000004']),
    bl_media_item(5, ['id' => 'uni-a_5']),
]])]);
bl_assert_same(
    ['17890000000000004', 'uni-a_5'],
    array_column($api->fetch_media('EAAtok', 50, 'unified', '17841400000000001'), 'ig_id'),
    'fetch_media skips posts whose ID has characters other than letters, digits, - and _'
);

bl_done();
