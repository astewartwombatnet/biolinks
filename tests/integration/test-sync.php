<?php
require __DIR__ . '/bootstrap.php';

const BL_IG = 'https://graph.instagram.com/';
const BL_FB = 'https://graph.facebook.com/v27.0/';
const BL_ACCOUNT = '17841400000000001';
const BL_CDN = 'https://scontent-syd2-1.cdninstagram.com/';
const BL_AUTH_MESSAGE = 'Instagram rejected the access token';

function bl_json(array $body, int $code = 200): array
{
    return ['code' => $code, 'body' => (string) wp_json_encode($body)];
}

function bl_feed_item(string $id, string $timestamp, bool $with_image = true): array
{
    $item = [
        'id' => $id,
        'caption' => "Post $id",
        'media_type' => 'IMAGE',
        'permalink' => "https://www.instagram.com/p/$id/",
        'timestamp' => $timestamp,
    ];
    if ($with_image) {
        $item['media_url'] = BL_CDN . "$id.jpg";
    }
    return $item;
}

function bl_feed(int $count, array $without_image = []): array
{
    $items = [];
    for ($n = 1; $n <= $count; $n++) {
        $timestamp = gmdate('Y-m-d\TH:i:s+0000', strtotime('2026-12-01 00:00:00 UTC') - $n * DAY_IN_SECONDS);
        $items[] = bl_feed_item("m$n", $timestamp, !in_array($n, $without_image, true));
    }
    return $items;
}

function bl_auth_error(): array
{
    return bl_json(['error' => [
        'message' => 'Error validating access token',
        'type' => 'OAuthException',
        'code' => 190,
    ]], 400);
}

function bl_not_refreshable(): array
{
    return bl_json(['error' => [
        'message' => 'The access token is not eligible to be refreshed',
        'type' => 'OAuthException',
        'code' => 10,
    ]], 400);
}

function bl_routes(array $feed, array $extra = []): array
{
    return $extra + [
        BL_IG . 'me?' => static fn(): array => bl_json(['id' => '178', 'username' => 'wombatnet']),
        BL_IG . 'refresh_access_token?' => static fn(): array => bl_not_refreshable(),
        BL_IG . 'me/media?' => static fn(): array => bl_json(['data' => $feed]),
        BL_CDN => bl_jpeg_response(),
        // A token without the IG prefix is tried on graph.facebook.com first, which rejects an Instagram login token.
        BL_FB => static fn(): array => bl_auth_error(),
    ];
}

function bl_fb_routes(array $feed, array $extra = []): array
{
    return $extra + [
        BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => [['id' => BL_ACCOUNT, 'username' => 'wombatnet']]]),
        BL_FB . 'debug_token?' => static fn(): array => bl_json(['data' => ['is_valid' => true, 'expires_at' => 0]]),
        BL_FB . BL_ACCOUNT . '/media?' => static fn(): array => bl_json(['data' => $feed]),
        BL_CDN => bl_jpeg_response(),
    ];
}

function bl_graph_error(string $message, int $code, int $status = 400): array
{
    return bl_json(['error' => ['message' => $message, 'type' => 'OAuthException', 'code' => $code]], $status);
}

function bl_urls_on(string $base): array
{
    return array_values(array_filter(
        array_column($GLOBALS['bl_requests'], 'url'),
        static fn(string $url): bool => str_starts_with($url, $base)
    ));
}

function bl_connection(): array
{
    $keys = ['ig_token', 'ig_username', 'ig_token_expires', 'ig_token_kind', 'ig_account_id'];
    return array_combine($keys, array_map([BioLinks_DB::class, 'get_config'], $keys));
}

function bl_unified_config(string $token = 'EAAtok', string $expires = 'never'): void
{
    BioLinks_DB::set_config('ig_token', $token);
    BioLinks_DB::set_config('ig_token_kind', 'unified');
    BioLinks_DB::set_config('ig_account_id', BL_ACCOUNT);
    BioLinks_DB::set_config('ig_username', 'wombatnet');
    BioLinks_DB::set_config('ig_token_expires', $expires);
    BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
}

function bl_catch_throwable(callable $call): ?Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }
    return null;
}

function bl_row(string $ig_id): ?object
{
    foreach (BioLinks_DB::get_ig_media_list() as $row) {
        if ($row->ig_id === $ig_id) {
            return $row;
        }
    }
    return null;
}

function bl_imported_count(): int
{
    $rows = array_filter(BioLinks_DB::get_ig_media_list(), static fn(object $row): bool => (int) $row->attachment_id > 0);
    return count($rows);
}

function bl_snapshot(): array
{
    return [
        'rows' => array_map(
            static fn(object $row): array => [$row->ig_id, (string) $row->on_instagram, (string) $row->attachment_id, $row->synced_at, (string) $row->link_id],
            BioLinks_DB::get_ig_media_list()
        ),
        'public' => array_map(static fn(object $post): array => (array) $post, BioLinks_DB::get_public_posts()),
        'last_sync' => BioLinks_DB::get_config('ig_last_sync'),
    ];
}

function bl_attachment_count(): int
{
    return count(get_posts(['post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1]));
}

function bl_public_link_ids(): array
{
    return array_map(static fn(object $post): int => (int) $post->link_id, BioLinks_DB::get_public_posts());
}

function bl_media_requests(): array
{
    return array_values(array_filter(
        array_column($GLOBALS['bl_requests'], 'url'),
        static fn(string $url): bool => str_starts_with($url, BL_IG)
    ));
}

$ig_keys = ['ig_token', 'ig_username', 'ig_token_expires', 'ig_token_saved_at', 'ig_last_sync', 'ig_last_error', 'ig_token_kind', 'ig_account_id'];

bl_assert_same('biolinks_ig_sync', BioLinks_Sync::CRON_HOOK, 'cron hook name');
bl_assert_same(50, BioLinks_Sync::MEDIA_LIMIT, 'media limit');
bl_assert_same(20, BioLinks_Sync::IMPORT_BATCH, 'import batch');
bl_assert_same(30 * DAY_IN_SECONDS, BioLinks_Sync::REFRESH_WINDOW, 'refresh window');
bl_assert_same(DAY_IN_SECONDS, BioLinks_Sync::REFRESH_MIN_AGE, 'refresh minimum age');
bl_assert_same(7 * DAY_IN_SECONDS, BioLinks_Sync::WARN_WINDOW, 'warning window');
bl_assert(
    has_action(BioLinks_Sync::CRON_HOOK, [BioLinks_Sync::class, 'cron_tick']) !== false,
    'the cron hook runs cron_tick'
);

$feed = bl_feed(25, [4, 9]);
$with_image = 23;

bl_reset();
bl_stub_http(bl_routes($feed));
$sync = new BioLinks_Sync();
$profile = $sync->connect("  tok \n");
bl_assert_same(['id' => '178', 'username' => 'wombatnet'], $profile, 'connect returns the profile');
bl_assert_same('tok', BioLinks_DB::get_config('ig_token'), 'connect trims the token');
bl_assert(
    str_ends_with(bl_media_requests()[0] ?? '', 'access_token=tok'),
    'connect sends the trimmed token: ' . (bl_media_requests()[0] ?? '')
);
bl_assert_same('wombatnet', BioLinks_DB::get_config('ig_username'), 'connect stores the username');
bl_assert(abs((int) BioLinks_DB::get_config('ig_token_saved_at') - time()) <= 5, 'connect stamps ig_token_saved_at');
bl_assert(
    abs((int) BioLinks_DB::get_config('ig_token_expires') - (time() + 60 * DAY_IN_SECONDS)) <= 5,
    'connect sets the expiry 60 days out'
);
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'connect clears ig_last_error');
bl_assert(abs((int) BioLinks_DB::get_config('ig_last_sync') - time()) <= 30, 'the first sync stamps ig_last_sync');
$next = wp_next_scheduled(BioLinks_Sync::CRON_HOOK);
bl_assert($next !== false, 'connect schedules the sync');
bl_assert(abs((int) $next - (time() + HOUR_IN_SECONDS)) <= 30, 'the first scheduled sync is an hour out');
bl_assert_same('twicedaily', wp_get_schedule(BioLinks_Sync::CRON_HOOK), 'the sync runs twice daily');
bl_assert_same(25, count(BioLinks_DB::get_ig_media_list()), 'the first sync adds the stubbed posts');
bl_assert_same(min(20, $with_image), bl_imported_count(), 'the first sync imports at most 20 images');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a fresh connection needs no attention');

$result = $sync->run();
bl_assert_same(
    ['fetched' => 25, 'added' => 0, 'missing' => 0, 'imported' => $with_image - 20],
    $result,
    'a second run adds nothing and imports the rest'
);
bl_assert_same(25, count(BioLinks_DB::get_ig_media_list()), 'a second run keeps one row per post');
foreach (BioLinks_DB::get_ig_media_list() as $row) {
    if ($row->image_url === '') {
        bl_assert_same('0', (string) $row->attachment_id, "$row->ig_id without an image url has no attachment");
        continue;
    }
    $attachment = get_post((int) $row->attachment_id);
    bl_assert(
        $attachment !== null && $attachment->post_type === 'attachment',
        "$row->ig_id has an attachment"
    );
    bl_assert_same(
        $row->ig_id,
        get_post_meta((int) $row->attachment_id, '_biolinks_ig_id', true),
        "$row->ig_id attachment carries _biolinks_ig_id"
    );
    bl_assert(
        file_exists((string) get_attached_file((int) $row->attachment_id)),
        "$row->ig_id image file is in the uploads folder"
    );
}

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
bl_stub_http(bl_routes($feed));
$result = (new BioLinks_Sync())->run();
bl_assert_same(['fetched' => 25, 'added' => 25, 'missing' => 0, 'imported' => 20], $result, 'run counts a first sync');

bl_reset();
BioLinks_DB::set_config('ig_last_error', 'old error');
bl_stub_http(bl_routes($feed, [BL_IG . 'me?' => static fn(): array => bl_auth_error()]));
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('bad'));
bl_assert($e instanceof BioLinks_Instagram_Exception, 'connect with a bad token throws');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'a bad token is not stored');
bl_assert_same('', BioLinks_DB::get_config('ig_username'), 'a bad token stores no username');
bl_assert_same('', BioLinks_DB::get_config('ig_token_expires'), 'a bad token stores no expiry');
bl_assert_same(190, $e?->getCode(), 'connect rethrows the Instagram error for the admin to show');
bl_assert_same('old error', BioLinks_DB::get_config('ig_last_error'), 'a rejected paste leaves the sync health alone');
bl_assert_same(false, wp_next_scheduled(BioLinks_Sync::CRON_HOOK), 'a bad token schedules nothing');
bl_assert_same([BL_IG . 'me?fields=id,username&access_token=bad'], bl_media_requests(), 'a bad token stops after the profile request');
bl_assert_same(0, count(BioLinks_DB::get_ig_media_list()), 'a bad token syncs nothing');

bl_reset();
bl_stub_http(bl_routes($feed, [BL_IG . 'me/media?' => static fn(): array => bl_json(['error' => ['message' => 'Application request limit reached', 'code' => 4]], 403)]));
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('tok'));
bl_assert_same(null, $e, 'connect does not throw when only the first sync fails');
bl_assert_same('tok', BioLinks_DB::get_config('ig_token'), 'the connection stays stored when the first sync fails');
bl_assert_same('Application request limit reached', BioLinks_DB::get_config('ig_last_error'), 'the first sync error stays in ig_last_error');
bl_assert(wp_next_scheduled(BioLinks_Sync::CRON_HOOK) !== false, 'the sync is scheduled when the first sync fails');

bl_reset();
bl_stub_http([]);
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
bl_assert($e instanceof BioLinks_Instagram_Exception, 'run without a token throws');
bl_assert_same('Instagram is not connected. Paste an access token in the Instagram tab.', $e?->getMessage(), 'run without a token says so');
bl_assert_same([], bl_media_requests(), 'run without a token makes no request');

bl_reset();
$small_feed = [
    bl_feed_item('a', '2026-12-03T00:00:00+0000'),
    bl_feed_item('b', '2026-12-02T00:00:00+0000'),
    bl_feed_item('c', '2026-12-01T00:00:00+0000'),
];
bl_stub_http(bl_routes($small_feed));
$sync = new BioLinks_Sync();
$sync->connect('tok');
$linked_id = (int) bl_row('b')->id;
$link_id = BioLinks_DB::attach_link_to_ig_media($linked_id, 'https://wombatnet.co.nz/plans', 'Plans');
bl_assert_same([$link_id], bl_public_link_ids(), 'the linked, imported post is public');
$before = bl_snapshot();
bl_stub_http(bl_routes($small_feed, [BL_IG . 'me/media?' => static fn(): array => bl_auth_error()]));
$e = bl_catch_throwable(static fn() => $sync->run());
bl_assert($e instanceof BioLinks_Instagram_Exception, 'run throws when the token is revoked');
bl_assert_same(190, $e?->getCode(), 'the revoked token error keeps code 190');
bl_assert_same($before, bl_snapshot(), 'a revoked token changes no row, flag, public post or last sync');
bl_assert(
    str_starts_with(BioLinks_DB::get_config('ig_last_error'), BL_AUTH_MESSAGE),
    'ig_last_error says the token was rejected: ' . BioLinks_DB::get_config('ig_last_error')
);
bl_assert_same(
    'Instagram rejected the access token. Generate a new token in the Meta App Dashboard and paste it under "Replace access token" in the Instagram tab.',
    BioLinks_DB::get_config('ig_last_error'),
    'the rejected token message tells staff what to do'
);
bl_assert_same(true, BioLinks_Sync::token_needs_attention(), 'a rejected token needs attention');
$e = bl_catch_throwable(static fn() => BioLinks_Sync::cron_tick());
bl_assert_same(null, $e, 'cron_tick does not throw on a revoked token');
bl_assert_same($before, bl_snapshot(), 'cron_tick with a revoked token changes nothing');
bl_assert_same('tok', BioLinks_DB::get_config('ig_token'), 'a revoked token is kept so staff see the problem');

bl_stub_http(bl_routes($small_feed, [BL_IG . 'me/media?' => static fn(): WP_Error => new WP_Error('http_request_failed', 'timed out')]));
$e = bl_catch_throwable(static fn() => $sync->run());
bl_assert($e instanceof BioLinks_Instagram_Exception, 'run throws when Instagram is unreachable');
bl_assert_same($before, bl_snapshot(), 'an unreachable Instagram changes no row');
bl_assert_same('Could not reach Instagram: timed out', BioLinks_DB::get_config('ig_last_error'), 'ig_last_error says Instagram could not be reached');
bl_assert_same(null, bl_catch_throwable(static fn() => BioLinks_Sync::cron_tick()), 'cron_tick does not throw when Instagram is unreachable');

bl_stub_http(bl_routes($small_feed));
$sync->run();
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a successful run clears ig_last_error');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a recovered connection needs no attention');
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 6 * DAY_IN_SECONDS));
bl_assert_same(true, BioLinks_Sync::token_needs_attention(), 'a token expiring within 7 days needs attention');
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 8 * DAY_IN_SECONDS));
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a token expiring in 8 days needs no attention');
BioLinks_DB::set_config('ig_token', '');
BioLinks_DB::set_config('ig_last_error', 'stale');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'no token needs no attention');

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'old', 'caption' => 'Old', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'old.jpg',
    'permalink' => 'https://www.instagram.com/p/old/', 'posted_at' => '2025-01-01 00:00:00',
]);
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'gone', 'caption' => 'Gone', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'gone.jpg',
    'permalink' => 'https://www.instagram.com/p/gone/', 'posted_at' => '2026-07-01 00:00:00',
]);
$old_link = BioLinks_DB::attach_link_to_ig_media((int) bl_row('old')->id, 'https://wombatnet.co.nz/old', '');
$gone_link = BioLinks_DB::attach_link_to_ig_media((int) bl_row('gone')->id, 'https://wombatnet.co.nz/gone', '');
bl_stub_http(bl_routes([
    bl_feed_item('n1', '2026-12-01T00:00:00+0000'),
    bl_feed_item('n2', '2026-06-01T00:00:00+0000'),
], [
    BL_IG . 'old?' => static fn(): array => bl_json(bl_feed_item('old', '2025-01-01T00:00:00+0000')),
    BL_IG . 'gone?' => static fn(): array => bl_json(bl_feed_item('gone', '2026-07-01T00:00:00+0000')),
]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(['fetched' => 2, 'added' => 2, 'missing' => 1, 'imported' => 4], $result, 'run reports the missing post');
bl_assert_same('1', (string) bl_row('old')->on_instagram, 'a linked post older than the feed stays on Instagram');
bl_assert_same('0', (string) bl_row('gone')->on_instagram, 'a post absent from the feed range is flagged');
$public = bl_public_link_ids();
bl_assert(in_array($gone_link, $public, true), 'a linked post gone from Instagram stays public');
bl_assert(in_array($old_link, $public, true), 'an older linked post stays public');

bl_stub_http(bl_routes([]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(['fetched' => 0, 'added' => 0, 'missing' => 0, 'imported' => 0], $result, 'an empty feed changes nothing');
bl_assert_same('1', (string) bl_row('n1')->on_instagram, 'an empty feed flags no post as missing');

bl_reset();
bl_stub_http(bl_routes($small_feed));
$sync = new BioLinks_Sync();
$sync->connect('tok');
$row = bl_row('a');
$link_id = BioLinks_DB::attach_link_to_ig_media((int) $row->id, 'https://wombatnet.co.nz/plans', 'Plans');
wp_delete_attachment((int) $row->attachment_id, true);
bl_assert_same([], bl_public_link_ids(), 'a deleted image hides the post');
$result = $sync->run();
bl_assert_same(1, $result['imported'], 'run re-imports the deleted image');
$row = bl_row('a');
bl_assert_same([$link_id], bl_public_link_ids(), 'the re-imported post is public again');
bl_assert_same('a', get_post_meta((int) $row->attachment_id, '_biolinks_ig_id', true), 'the new attachment carries _biolinks_ig_id');

bl_reset();
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'missing', 'caption' => '', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'missing.jpg',
    'permalink' => 'https://www.instagram.com/p/missing/', 'posted_at' => '2026-12-01 00:00:00',
]);
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'notimage', 'caption' => '', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'notimage.jpg',
    'permalink' => 'https://www.instagram.com/p/notimage/', 'posted_at' => '2026-12-01 00:00:00',
]);
$GLOBALS['bl_tmp_files'] = [];
bl_stub_http([
    BL_CDN . 'missing.jpg' => static fn(): array => ['code' => 404, 'body' => 'Not found'],
    BL_CDN . 'notimage.jpg' => static function (string $url, array $args): array {
        $GLOBALS['bl_tmp_files'][] = $args['filename'];
        file_put_contents($args['filename'], 'this is not an image');
        return ['code' => 200, 'body' => ''];
    },
]);
$sync = new BioLinks_Sync();
$attachments_before = bl_attachment_count();
bl_assert_same(0, $sync->import_image(bl_row('missing')), 'a 404 image import returns 0');
bl_assert_same('0', (string) bl_row('missing')->attachment_id, 'a 404 image import leaves attachment_id at 0');
bl_assert_same(30, $GLOBALS['bl_requests'][0]['args']['timeout'] ?? null, 'image downloads time out after 30 seconds');
bl_assert_same(0, $sync->import_image(bl_row('notimage')), 'a file that is not an image returns 0');
bl_assert_same('0', (string) bl_row('notimage')->attachment_id, 'a rejected file leaves attachment_id at 0');
bl_assert(
    ($GLOBALS['bl_tmp_files'][0] ?? '') !== '' && !file_exists($GLOBALS['bl_tmp_files'][0]),
    'a rejected file does not leave its temp file behind'
);
bl_assert_same($attachments_before, bl_attachment_count(), 'failed imports create no attachment');

$refresh = [
    BL_IG . 'refresh_access_token?' => static fn(): array => bl_json([
        'access_token' => 'new',
        'token_type' => 'bearer',
        'expires_in' => 5184000,
    ]),
];

bl_reset();
bl_stub_http($refresh);
bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), 'no refresh without a token');
bl_assert_same([], bl_media_requests(), 'no refresh request without a token');

BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_saved_at', (string) time());
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 10 * DAY_IN_SECONDS));
bl_stub_http($refresh);
bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), 'a token saved just now is not refreshed');
bl_assert_same([], bl_media_requests(), 'a token saved just now makes no request');

BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 50 * DAY_IN_SECONDS));
bl_stub_http($refresh);
bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), 'a token expiring in 50 days is not refreshed');
bl_assert_same([], bl_media_requests(), 'a token expiring in 50 days makes no request');

BioLinks_DB::set_config('ig_token_expires', (string) (time() + 10 * DAY_IN_SECONDS));
bl_stub_http($refresh);
bl_assert_same(true, (new BioLinks_Sync())->maybe_refresh_token(), 'an old token expiring in 10 days is refreshed');
bl_assert_same(
    [BL_IG . 'refresh_access_token?grant_type=ig_refresh_token&access_token=tok'],
    bl_media_requests(),
    'the refresh calls /refresh_access_token with the stored token'
);
bl_assert_same('new', BioLinks_DB::get_config('ig_token'), 'the refreshed token is stored');
bl_assert(abs((int) BioLinks_DB::get_config('ig_token_expires') - (time() + 5184000)) <= 5, 'the refreshed expiry is stored');
bl_assert(abs((int) BioLinks_DB::get_config('ig_token_saved_at') - time()) <= 5, 'the refresh stamps ig_token_saved_at');

BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 10 * DAY_IN_SECONDS));
bl_stub_http([BL_IG => static fn(): array => bl_auth_error()]);
bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), 'a failed refresh returns false');
bl_assert_same('new', BioLinks_DB::get_config('ig_token'), 'a failed refresh keeps the token');
bl_assert(
    str_starts_with(BioLinks_DB::get_config('ig_last_error'), 'The Instagram access token could not be renewed automatically: ' . BL_AUTH_MESSAGE),
    'a failed refresh says the renewal failed and why: ' . BioLinks_DB::get_config('ig_last_error')
);

foreach (['an empty token' => ['access_token' => '', 'expires_in' => 5184000], 'a zero lifetime' => ['access_token' => 'other', 'expires_in' => 0]] as $label => $body) {
    BioLinks_DB::set_config('ig_last_error', '');
    bl_stub_http([BL_IG . 'refresh_access_token?' => static fn(): array => bl_json($body)]);
    bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), "a refresh answered with $label fails");
    bl_assert_same('new', BioLinks_DB::get_config('ig_token'), "a refresh answered with $label keeps the working token");
    bl_assert(BioLinks_DB::get_config('ig_last_error') !== '', "a refresh answered with $label is recorded");
    bl_assert_same(true, BioLinks_Sync::token_needs_attention(), "a refresh answered with $label needs attention");
}

BioLinks_DB::set_config('ig_last_error', '');
bl_stub_http([BL_IG . 'refresh_access_token?' => static function (): array {
    (new BioLinks_Sync())->disconnect();
    return bl_json(['access_token' => 'late', 'expires_in' => 5184000]);
}]);
bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), 'a refresh that lands after a disconnect is dropped');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'a refresh that lands after a disconnect does not reconnect');

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 10 * DAY_IN_SECONDS));
bl_stub_http(bl_routes($small_feed, $refresh));
BioLinks_Sync::cron_tick();
$urls = bl_media_requests();
bl_assert(str_starts_with($urls[0] ?? '', BL_IG . 'refresh_access_token?'), 'cron_tick refreshes first');
bl_assert(str_ends_with($urls[1] ?? '', 'access_token=new'), 'cron_tick syncs with the refreshed token: ' . ($urls[1] ?? ''));
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'cron_tick syncs the posts');

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 20 * DAY_IN_SECONDS));
$not_refreshable = [
    BL_IG . 'refresh_access_token?' => static fn(): array => bl_json(['error' => [
        'message' => 'The access token is not eligible to be refreshed',
        'type' => 'OAuthException',
        'code' => 10,
    ]], 400),
];
bl_stub_http(bl_routes($small_feed, $not_refreshable));
BioLinks_Sync::cron_tick();
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'a failed refresh does not stop the sync');
bl_assert(abs((int) BioLinks_DB::get_config('ig_last_sync') - time()) <= 5, 'the sync after a failed refresh stamps ig_last_sync');
bl_assert_same('tok', BioLinks_DB::get_config('ig_token'), 'a failed refresh in cron_tick keeps the token');
bl_assert(
    str_contains(BioLinks_DB::get_config('ig_last_error'), 'The access token is not eligible to be refreshed'),
    'cron_tick keeps the refresh error after a successful sync: ' . BioLinks_DB::get_config('ig_last_error')
);
bl_assert_same(true, BioLinks_Sync::token_needs_attention(), 'a failed refresh in cron_tick needs attention while expiry is 20 days away');

bl_stub_http(bl_routes($small_feed, $refresh));
BioLinks_Sync::cron_tick();
bl_assert_same('new', BioLinks_DB::get_config('ig_token'), 'the next tick refreshes the token');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a successful refresh and sync clear the refresh error');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'no attention needed once the refresh succeeds');

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_saved_at', (string) time());
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 50 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_last_error', 'an earlier failure');
bl_stub_http(bl_routes($small_feed));
BioLinks_Sync::cron_tick();
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'cron_tick with no refresh due clears an earlier error after a successful sync');

bl_reset();
bl_stub_http(bl_routes($small_feed));
$sync = new BioLinks_Sync();
$sync->connect('tok');
$attachment_id = (int) bl_row('a')->attachment_id;
$sync->disconnect();
foreach ($ig_keys as $key) {
    bl_assert_same('', BioLinks_DB::get_config($key), "disconnect clears $key");
}
bl_assert_same(false, wp_next_scheduled(BioLinks_Sync::CRON_HOOK), 'disconnect clears the schedule');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'disconnect keeps the posts');
bl_assert(get_post($attachment_id) !== null, 'disconnect keeps the images');

bl_reset();
$plugin = plugin_basename(BIOLINKS_PATH . 'biolinks.php');
bl_assert_same('biolinks/biolinks.php', $plugin, 'plugin basename');
do_action("activate_$plugin");
bl_assert_same(false, wp_next_scheduled(BioLinks_Sync::CRON_HOOK), 'activation without a token schedules nothing');
BioLinks_DB::set_config('ig_token', 'tok');
do_action("activate_$plugin");
bl_assert(wp_next_scheduled(BioLinks_Sync::CRON_HOOK) !== false, 'activation with a token schedules the sync');
do_action("deactivate_$plugin");
bl_assert_same(false, wp_next_scheduled(BioLinks_Sync::CRON_HOOK), 'deactivation clears the schedule');

// A linked post older than the feed whose image was deleted gets a fresh image link and comes back.
bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'old1', 'caption' => 'Old', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'old1-expired.jpg',
    'permalink' => 'https://www.instagram.com/p/old1/', 'posted_at' => '2025-01-01 00:00:00',
]);
$old1_link = BioLinks_DB::attach_link_to_ig_media((int) bl_row('old1')->id, 'https://wombatnet.co.nz/old', '');
$expired_cdn = [BL_CDN . 'old1-expired.jpg' => static fn(): array => ['code' => 403, 'body' => 'URL signature expired']];
bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], $expired_cdn + [
    BL_IG . 'old1?' => static fn(): array => bl_json(bl_feed_item('old1', '2025-01-01T00:00:00+0000')),
]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(2, $result['imported'], 'run imports the new post and the old linked post');
bl_assert(in_array(BL_IG . 'old1?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&access_token=tok', bl_media_requests(), true), 'run asks Instagram for a fresh image link for a post outside the feed');
bl_assert_same(BL_CDN . 'old1.jpg', bl_row('old1')->image_url, 'the fresh image link is stored');
bl_assert_same([$old1_link], bl_public_link_ids(), 'the old linked post is public');

wp_delete_attachment((int) bl_row('old1')->attachment_id, true);
bl_assert_same([], bl_public_link_ids(), 'deleting the image hides the post');
bl_assert_same(1, BioLinks_DB::count_hidden_linked_posts(), 'the hidden linked post is counted');
bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [
    BL_IG . 'old1?' => static fn(): array => bl_json(bl_feed_item('old1', '2025-01-01T00:00:00+0000')),
]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(1, $result['imported'], 'the next sync re-imports the deleted image of a post outside the feed');
bl_assert_same([$old1_link], bl_public_link_ids(), 'the re-imported old post is public again');
bl_assert_same(0, BioLinks_DB::count_hidden_linked_posts(), 'no hidden linked post is left');
bl_assert_same(null, bl_row('old1')->image_failed_at, 'a successful import clears the failure mark');

// When Instagram cannot give a fresh image, the failure is recorded and the row stops blocking newer posts.
wp_delete_attachment((int) bl_row('old1')->attachment_id, true);
bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [
    BL_IG . 'old1?' => static fn(): array => bl_json(['error' => ['message' => 'Object with ID old1 does not exist', 'code' => 100]], 400),
]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(0, $result['imported'], 'a post Instagram no longer serves cannot be re-imported');
bl_assert(bl_row('old1')->image_failed_at !== null, 'the failed import is marked on the row');
bl_assert_same(1, BioLinks_DB::count_hidden_linked_posts(), 'the post is counted as hidden from the page');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a failed image does not fail the sync');
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'fresh', 'caption' => 'Fresh', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'fresh.jpg',
    'permalink' => 'https://www.instagram.com/p/fresh/', 'posted_at' => '2026-12-02 00:00:00',
]);
bl_assert_same(
    ['fresh', 'old1'],
    array_column(BioLinks_DB::get_ig_media_needing_images(5), 'ig_id'),
    'a post that failed to import queues after posts that never failed'
);

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'blank', 'caption' => '', 'media_type' => 'VIDEO', 'image_url' => '',
    'permalink' => 'https://www.instagram.com/p/blank/', 'posted_at' => '2026-12-01 00:00:00',
]);
BioLinks_DB::attach_link_to_ig_media((int) bl_row('blank')->id, 'https://wombatnet.co.nz/', '');
bl_assert_same(1, BioLinks_DB::count_hidden_linked_posts(), 'a linked post without any image is counted as hidden');

// A post Instagram sends without an image (a video with no cover, or a withheld media_url) cannot be fixed by
// retrying. It never sits in the import queue run after run, and Instagram is asked again at most once a day.
bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
$video = bl_feed_item('vid', '2026-12-02T00:00:00+0000', false);
$video['media_type'] = 'VIDEO';
bl_stub_http(bl_routes([$video]));
(new BioLinks_Sync())->run();
$vid_link = BioLinks_DB::attach_link_to_ig_media((int) bl_row('vid')->id, 'https://wombatnet.co.nz/video', '');
bl_assert_same(1, BioLinks_DB::count_linked_posts_without_image(), 'a linked post Instagram sent without an image is counted as such');
bl_assert_same(1, BioLinks_DB::count_hidden_linked_posts(), 'it is also counted as hidden from the page');
bl_stub_http(bl_routes([$video]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(0, $result['imported'], 'a feed post without an image imports nothing');
bl_assert_same([BL_IG . 'me/media?'], array_map(static fn(string $url): string => substr($url, 0, strlen(BL_IG . 'me/media?')), bl_media_requests()), 'a feed post without an image is not fetched again on its own');
bl_assert(bl_row('vid')->image_failed_at !== null, 'a feed post without an image is marked as checked');
bl_assert_same([], array_column(BioLinks_DB::get_ig_media_needing_images(20), 'ig_id'), 'a checked post without an image leaves the import queue');
bl_stub_http(bl_routes([$video]));
(new BioLinks_Sync())->run();
bl_assert_same([BL_IG . 'me/media?'], array_map(static fn(string $url): string => substr($url, 0, strlen(BL_IG . 'me/media?')), bl_media_requests()), 'the next run makes no extra request for it');
$video['thumbnail_url'] = BL_CDN . 'vid-cover.jpg';
bl_stub_http(bl_routes([$video]));
$result = (new BioLinks_Sync())->run();
bl_assert_same(1, $result['imported'], 'a cover added on Instagram is imported by the next sync');
bl_assert_same([$vid_link], bl_public_link_ids(), 'the post with its new cover is on the page');
bl_assert_same(0, BioLinks_DB::count_linked_posts_without_image(), 'nothing is left without an image');

bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'oldvid', 'caption' => '', 'media_type' => 'VIDEO', 'image_url' => BL_CDN . 'oldvid-expired.jpg',
    'permalink' => 'https://www.instagram.com/p/oldvid/', 'posted_at' => '2025-01-01 00:00:00',
]);
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'oldplain', 'caption' => '', 'media_type' => 'VIDEO', 'image_url' => '',
    'permalink' => 'https://www.instagram.com/p/oldplain/', 'posted_at' => '2025-01-02 00:00:00',
]);
$oldvid_link = BioLinks_DB::attach_link_to_ig_media((int) bl_row('oldvid')->id, 'https://wombatnet.co.nz/old-video', '');
$oldvid_item = ['id' => 'oldvid', 'caption' => '', 'media_type' => 'VIDEO', 'permalink' => 'https://www.instagram.com/p/oldvid/', 'timestamp' => '2025-01-01T00:00:00+0000'];
$oldvid_route = static function () use (&$oldvid_item): array {
    return bl_json($oldvid_item);
};
$item_requests = static fn(): int => count(array_filter(bl_media_requests(), static fn(string $url): bool => str_starts_with($url, BL_IG . 'old')));
bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [BL_IG . 'oldvid?' => $oldvid_route]));
(new BioLinks_Sync())->run();
bl_assert_same(1, $item_requests(), 'an old linked post is asked for a fresh image once, and an unlinked one not at all');
bl_assert_same('', bl_row('oldvid')->image_url, 'a refetch without an image stores no image url');
bl_assert(bl_row('oldvid')->image_failed_at !== null, 'a refetch without an image is marked as checked');
bl_assert_same(1, BioLinks_DB::count_linked_posts_without_image(), 'the old post is counted as having no image from Instagram');
foreach ([1, 2] as $n) {
    bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [BL_IG . 'oldvid?' => $oldvid_route]));
    (new BioLinks_Sync())->run();
    bl_assert_same(0, $item_requests(), "run $n after the check does not ask Instagram again");
}
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['image_failed_at' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60)], ['id' => (int) bl_row('oldvid')->id]);
bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [BL_IG . 'oldvid?' => $oldvid_route]));
(new BioLinks_Sync())->run();
bl_assert_same(1, $item_requests(), 'a day after the check Instagram is asked again');
bl_assert_same([], bl_public_link_ids(), 'still no image, still off the page');
$oldvid_item['thumbnail_url'] = BL_CDN . 'oldvid-cover.jpg';
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['image_failed_at' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60)], ['id' => (int) bl_row('oldvid')->id]);
bl_stub_http(bl_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [BL_IG . 'oldvid?' => $oldvid_route]));
(new BioLinks_Sync())->run();
bl_assert_same([$oldvid_link], bl_public_link_ids(), 'a cover added later to an old post is picked up by the daily check');
bl_assert_same(0, BioLinks_DB::count_linked_posts_without_image(), 'the old post has its image now');

// Imported images are attached to the BioLinks page, so unattached-media clean-ups skip them.
bl_reset();
BioLinks_DB::ensure_page();
bl_assert((int) BioLinks_DB::get_config('page_id') > 0, 'the bench has a BioLinks page');
BioLinks_DB::set_config('ig_token', 'tok');
bl_stub_http(bl_routes($small_feed));
(new BioLinks_Sync())->run();
bl_assert_same(
    (int) BioLinks_DB::get_config('page_id'),
    (int) get_post((int) bl_row('a')->attachment_id)?->post_parent,
    'an imported image is attached to the BioLinks page'
);

// Only https images on Instagram's CDN are downloaded.
bl_reset();
foreach (['http://scontent.cdninstagram.com/x.jpg', 'https://evil.example/x.jpg', 'https://cdninstagram.com.evil.example/x.jpg', 'https://scontent.cdninstagram.com:8080/x.jpg', 'ftp://scontent.cdninstagram.com/x.jpg'] as $n => $url) {
    BioLinks_DB::upsert_ig_media([
        'ig_id' => "bad$n", 'caption' => '', 'media_type' => 'IMAGE', 'image_url' => $url,
        'permalink' => '', 'posted_at' => '2026-12-01 00:00:00',
    ]);
    bl_stub_http([]);
    bl_assert_same(0, (new BioLinks_Sync())->import_image(bl_row("bad$n")), "$url is not downloaded");
    bl_assert_same([], $GLOBALS['bl_requests'], "$url makes no request");
    bl_assert(bl_row("bad$n")->image_failed_at !== null, "$url is marked as failed");
}
bl_assert_same(true, BioLinks_Sync::is_image_url('https://scontent-syd2-1.cdninstagram.com/v/t51/x.jpg?oh=1'), 'an Instagram CDN url is allowed');
bl_assert_same(true, BioLinks_Sync::is_image_url('https://scontent.xx.fbcdn.net/v/x.jpg'), 'a Facebook CDN url is allowed');

// Two overlapping runs do not import the same image twice.
bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
bl_stub_http(bl_routes($small_feed));
// A minute old: still well inside the lock timeout, and never equal to a time() taken during run(), so a run that
// overwrote or released and re-took the lock would change the stored value.
$held = (string) (time() - MINUTE_IN_SECONDS);
bl_assert_same(true, add_option(BioLinks_Sync::IMPORT_LOCK, $held, '', 'no'), 'the other run holds the lock');
$attachments_before = bl_attachment_count();
$result = (new BioLinks_Sync())->run();
bl_assert_same(0, $result['imported'], 'a run skips imports while another run holds the lock');
bl_assert_same($attachments_before, bl_attachment_count(), 'a run that skips imports downloads no image');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'a run that skips imports still stores the posts');
bl_assert_same($held, get_option(BioLinks_Sync::IMPORT_LOCK), 'the other run keeps its lock untouched');
update_option(BioLinks_Sync::IMPORT_LOCK, (string) (time() - HOUR_IN_SECONDS));
$result = (new BioLinks_Sync())->run();
bl_assert_same(3, $result['imported'], 'a stale lock is taken over');
bl_assert_same(false, get_option(BioLinks_Sync::IMPORT_LOCK), 'the lock is released after the imports');

// An unexpected error is recorded without its message, and never fatals cron.
bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_saved_at', (string) time());
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 50 * DAY_IN_SECONDS));
bl_stub_http([BL_IG . 'me/media?' => static function (string $url): array {
    throw new RuntimeException("third-party filter broke on $url");
}]);
bl_assert_same(null, bl_catch_throwable(static fn() => BioLinks_Sync::cron_tick()), 'cron_tick survives an unexpected error');
$error = BioLinks_DB::get_config('ig_last_error');
bl_assert(str_starts_with($error, 'Something went wrong on this site while talking to Instagram.'), "an unexpected error is recorded: $error");
bl_assert(!str_contains($error, 'tok') && !str_contains($error, 'graph.instagram.com'), 'the recorded error carries no url or token');
bl_assert_same(true, BioLinks_Sync::token_needs_attention(), 'an unexpected sync failure needs attention');

// The cron schedule comes back with the next sync, and a sync that stops is noticed.
bl_reset();
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 50 * DAY_IN_SECONDS));
bl_stub_http(bl_routes($small_feed));
(new BioLinks_Sync())->run();
bl_assert(wp_next_scheduled(BioLinks_Sync::CRON_HOOK) !== false, 'a sync puts back a lost cron event');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a fresh sync needs no attention');
BioLinks_DB::set_config('ig_last_sync', (string) (time() - 3 * DAY_IN_SECONDS));
bl_assert_same(true, BioLinks_Sync::token_needs_attention(), 'no successful sync for 3 days needs attention');
BioLinks_DB::set_config('ig_last_sync', (string) (time() - DAY_IN_SECONDS));
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a sync a day ago needs no attention');

// connect learns the real expiry of an older pasted token by refreshing it.
bl_reset();
bl_stub_http(bl_routes($small_feed, [
    BL_IG . 'refresh_access_token?' => static fn(): array => bl_json(['access_token' => 'renewed', 'expires_in' => 5184000]),
]));
(new BioLinks_Sync())->connect('pasted-weeks-ago');
bl_assert_same('renewed', BioLinks_DB::get_config('ig_token'), 'an older pasted token is swapped for its refreshed one');
bl_assert(abs((int) BioLinks_DB::get_config('ig_token_expires') - (time() + 5184000)) <= 5, 'the refreshed expiry is stored on connect');
bl_assert(str_ends_with(bl_media_requests()[2] ?? '', 'access_token=renewed'), 'the first sync uses the refreshed token');

// --- Unified login (graph.facebook.com) ---

$uni_feed = [
    bl_feed_item('u1', '2026-12-03T00:00:00+0000'),
    bl_feed_item('u2', '2026-12-02T00:00:00+0000'),
];

// A token without the IG prefix is tried as a Unified login token first, and never renewed.
bl_reset();
bl_stub_http(bl_fb_routes($uni_feed));
$profile = (new BioLinks_Sync())->connect(" EAAtok \n");
bl_assert_same(['id' => BL_ACCOUNT, 'username' => 'wombatnet'], $profile, 'a Unified connect returns the assigned account');
$urls = array_column($GLOBALS['bl_requests'], 'url');
bl_assert(
    str_starts_with($urls[0] ?? '', BL_FB . 'me/assigned_instagram_accounts?fields=id,username'),
    'a token without the IG prefix is tried on graph.facebook.com first: ' . ($urls[0] ?? '')
);
bl_assert_same([], bl_urls_on(BL_IG), 'a Unified connect makes no request to graph.instagram.com, refresh included');
bl_assert(
    in_array(BL_FB . 'debug_token?input_token=EAAtok&access_token=EAAtok', $urls, true),
    'a Unified connect reads the expiry once with debug_token'
);
bl_assert_same(
    ['ig_token' => 'EAAtok', 'ig_username' => 'wombatnet', 'ig_token_expires' => 'never', 'ig_token_kind' => 'unified', 'ig_account_id' => BL_ACCOUNT],
    bl_connection(),
    'a Unified connect stores the token, account, kind and a token that never expires'
);
bl_assert(abs((int) BioLinks_DB::get_config('ig_token_saved_at') - time()) <= 5, 'a Unified connect stamps ig_token_saved_at');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a Unified connect has no error');
bl_assert(
    str_starts_with(bl_urls_on(BL_FB . BL_ACCOUNT . '/media?')[0] ?? '', BL_FB . BL_ACCOUNT . '/media?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&limit=25&'),
    'a Unified sync reads the media of the stored account on graph.facebook.com'
);
bl_assert_same(2, count(BioLinks_DB::get_ig_media_list()), 'a Unified connect runs the first sync');
bl_assert_same(2, bl_imported_count(), 'a Unified sync imports the images');
bl_assert_same('unified', BioLinks_Sync::token_kind(), 'token_kind says unified');
bl_assert_same(null, BioLinks_Sync::token_expiry(), 'token_expiry is null for a token that never expires');
bl_assert_same(false, BioLinks_Sync::expires_soon(), 'a token that never expires never expires soon');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a fresh Unified connection needs no attention');

foreach ([
    'a date' => [static fn(): array => bl_json(['data' => ['is_valid' => true, 'expires_at' => 1900000000]]), '1900000000', 1900000000],
    'an error' => [static fn(): array => bl_graph_error('Unsupported get request', 100), '', 0],
    'is_valid false' => [static fn(): array => bl_json(['data' => ['is_valid' => false, 'expires_at' => 1900000000]]), '', 0],
    'a transport error' => [static fn(): WP_Error => new WP_Error('http_request_failed', 'timed out'), '', 0],
] as $label => [$handler, $stored, $expiry]) {
    bl_reset();
    bl_stub_http(bl_fb_routes($uni_feed, [BL_FB . 'debug_token?' => $handler]));
    $e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok'));
    bl_assert_same(null, $e, "debug_token answering $label does not stop the connection");
    bl_assert_same($stored, BioLinks_DB::get_config('ig_token_expires'), "debug_token answering $label stores the right expiry");
    bl_assert_same($expiry, BioLinks_Sync::token_expiry(), "token_expiry after debug_token answering $label");
    bl_assert_same('unified', BioLinks_DB::get_config('ig_token_kind'), "debug_token answering $label still connects as unified");
    bl_assert_same(false, BioLinks_Sync::token_needs_attention(), "debug_token answering $label needs no attention");
}

// A token with the IG prefix is tried on graph.instagram.com first and keeps today's behaviour.
bl_unified_config();
bl_stub_http(bl_routes($small_feed));
(new BioLinks_Sync())->connect('IGAAtok');
bl_assert(str_starts_with($GLOBALS['bl_requests'][0]['url'] ?? '', BL_IG . 'me?fields=id,username'), 'an IG token is tried on graph.instagram.com first');
bl_assert_same([], bl_urls_on('https://graph.facebook.com/'), 'an accepted IG token makes no request to graph.facebook.com');
bl_assert_same('instagram', BioLinks_DB::get_config('ig_token_kind'), 'an IG token connects as instagram');
bl_assert_same('', BioLinks_DB::get_config('ig_account_id'), 'an Instagram login connection clears the account ID');
bl_assert(abs((int) BioLinks_DB::get_config('ig_token_expires') - (time() + 60 * DAY_IN_SECONDS)) <= 5, 'an Instagram login connection still falls back to 60 days');
bl_assert(in_array(BL_IG . 'refresh_access_token?grant_type=ig_refresh_token&access_token=IGAAtok', bl_urls_on(BL_IG), true), 'an Instagram login connection still refreshes once at connect');
bl_assert_same('instagram', BioLinks_Sync::token_kind(), 'token_kind says instagram');

// The second route is tried only when the first rejects the token.
bl_reset();
bl_stub_http(bl_routes($small_feed));
(new BioLinks_Sync())->connect('EAAtok');
bl_assert(str_starts_with($GLOBALS['bl_requests'][0]['url'] ?? '', BL_FB . 'me/assigned_instagram_accounts?'), 'the Unified route is tried first');
bl_assert(str_starts_with(bl_urls_on(BL_IG)[0] ?? '', BL_IG . 'me?fields=id,username'), 'a token graph.facebook.com rejects is tried on graph.instagram.com');
bl_assert_same('instagram', BioLinks_DB::get_config('ig_token_kind'), 'the fallback connects as instagram');
bl_assert_same('EAAtok', BioLinks_DB::get_config('ig_token'), 'the fallback stores the token');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'the fallback syncs through graph.instagram.com');

foreach (['EAAtok' => ['Facebook says no', 190], 'IGtok' => ['Instagram says no', 102]] as $token => [$first_message, $first_code]) {
    bl_reset();
    BioLinks_DB::set_config('ig_last_error', 'old error');
    bl_stub_http([
        BL_FB => static fn(): array => bl_graph_error('Facebook says no', 190),
        BL_IG => static fn(): array => bl_graph_error('Instagram says no', 102),
    ]);
    $e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect($token));
    bl_assert($e instanceof BioLinks_Instagram_Exception && $e->is_auth_error(), "$token rejected by both hosts throws an auth error");
    bl_assert_same($first_message, $e?->getMessage(), "$token rejected by both hosts reports the first host tried");
    bl_assert_same($first_code, $e?->getCode(), "$token rejected by both hosts keeps the first code");
    bl_assert(str_starts_with(BioLinks_Sync::describe($e), BL_AUTH_MESSAGE), "$token rejected by both hosts is described as rejected");
    bl_assert_same(['ig_token' => '', 'ig_username' => '', 'ig_token_expires' => '', 'ig_token_kind' => '', 'ig_account_id' => ''], bl_connection(), "$token rejected by both hosts stores nothing");
    bl_assert_same('old error', BioLinks_DB::get_config('ig_last_error'), "$token rejected by both hosts leaves the sync health alone");
    bl_assert_same(false, wp_next_scheduled(BioLinks_Sync::CRON_HOOK), "$token rejected by both hosts schedules nothing");
    bl_assert_same(1, count(bl_urls_on(BL_FB)), "$token rejected by both hosts asks graph.facebook.com once");
    bl_assert_same(1, count(bl_urls_on(BL_IG)), "$token rejected by both hosts asks graph.instagram.com once");
}

// Anything but a rejected token stops on the first host: no fallback, and never "rejected".
foreach ([
    'a transport error' => static fn(): WP_Error => new WP_Error('http_request_failed', 'timed out'),
    'HTTP 500' => static fn(): array => ['code' => 500, 'body' => 'Internal Server Error'],
    'throttling code 4' => static fn(): array => bl_graph_error('Application request limit reached', 4, 403),
    'throttling code 17' => static fn(): array => bl_graph_error('User request limit reached', 17, 403),
    'throttling code 341' => static fn(): array => bl_graph_error('Application limit reached', 341, 403),
] as $label => $handler) {
    foreach (['EAAtok' => [BL_FB, BL_IG], 'IGtok' => [BL_IG, BL_FB]] as $token => [$first, $other]) {
        bl_reset();
        bl_stub_http([$first => $handler]);
        $e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect($token));
        bl_assert($e instanceof BioLinks_Instagram_Exception && !$e->is_auth_error(), "$token with $label on the first host throws that error");
        bl_assert(!str_starts_with(BioLinks_Sync::describe($e), BL_AUTH_MESSAGE), "$token with $label is never described as rejected");
        bl_assert_same([], bl_urls_on($other), "$token with $label makes no request to the other host");
        bl_assert_same('', BioLinks_DB::get_config('ig_token'), "$token with $label stores nothing");
    }
}

// The assigned account list decides the account.
bl_reset();
bl_stub_http(bl_fb_routes($uni_feed, [BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => []])]));
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok'));
bl_assert($e instanceof BioLinks_Instagram_Exception && $e->getCode() === 0, 'a token with no Instagram account throws');
bl_assert(str_contains((string) $e?->getMessage(), 'does not give access to any Instagram account'), 'no account says so: ' . $e?->getMessage());
bl_assert(str_contains((string) $e?->getMessage(), 'Instagram account ID'), 'no account points to the account ID field');
bl_assert_same((string) $e?->getMessage(), BioLinks_Sync::describe($e), 'no account is shown as is');
bl_assert_same([], bl_urls_on(BL_IG), 'a token with no account does not fall back to graph.instagram.com');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'a token with no account stores nothing');

bl_reset();
bl_stub_http(bl_fb_routes($uni_feed, [BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => [
    ['id' => BL_ACCOUNT, 'username' => 'wombatnet'],
    ['id' => '17841400000000002', 'username' => 'wombatnet_events'],
]])]));
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok'));
$message = (string) $e?->getMessage();
bl_assert($e instanceof BioLinks_Instagram_Exception && $e->getCode() === 0, 'a token with two Instagram accounts throws');
bl_assert(str_contains($message, 'Instagram account ID'), "two accounts ask for the account ID: $message");
bl_assert(
    str_contains($message, '@wombatnet (' . BL_ACCOUNT . ')') && str_contains($message, '@wombatnet_events (17841400000000002)'),
    "two accounts are listed with their IDs: $message"
);
bl_assert_same([], bl_urls_on(BL_IG), 'a token with two accounts does not fall back to graph.instagram.com');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'a token with two accounts stores nothing');

bl_reset();
bl_stub_http(bl_fb_routes([], [
    BL_FB . '17841400000000002?' => static fn(): array => bl_json(['id' => '17841400000000002', 'username' => 'wombatnet_events']),
    BL_FB . '17841400000000002/media?' => static fn(): array => bl_json(['data' => $uni_feed]),
]));
$profile = (new BioLinks_Sync())->connect('EAAtok', ' 17841400000000002 ');
bl_assert_same(['id' => '17841400000000002', 'username' => 'wombatnet_events'], $profile, 'a given account ID is used');
bl_assert_same(BL_FB . '17841400000000002?fields=id,username&access_token=EAAtok', $GLOBALS['bl_requests'][0]['url'] ?? null, 'a given account ID is checked on graph.facebook.com');
bl_assert_same([], bl_urls_on(BL_FB . 'me/assigned_instagram_accounts'), 'a given account ID skips the account list');
bl_assert_same('17841400000000002', BioLinks_DB::get_config('ig_account_id'), 'a given account ID is stored');
bl_assert_same('wombatnet_events', BioLinks_DB::get_config('ig_username'), 'the username of the given account is stored');
bl_assert_same(1, count(bl_urls_on(BL_FB . '17841400000000002/media?')), 'the sync reads the given account');
bl_assert_same(2, count(BioLinks_DB::get_ig_media_list()), 'the given account syncs its posts');

bl_reset();
bl_stub_http(bl_routes($small_feed, [BL_FB . '17841400000000009?' => static fn(): array => bl_graph_error('Bad token', 190)]));
(new BioLinks_Sync())->connect('EAAtok', '17841400000000009');
bl_assert_same('instagram', BioLinks_DB::get_config('ig_token_kind'), 'a given account ID still falls back to Instagram login when graph.facebook.com rejects the token');
bl_assert_same('', BioLinks_DB::get_config('ig_account_id'), 'the fallback stores no account ID');

// Out-of-feed posts get their fresh image link on graph.facebook.com.
bl_reset();
bl_unified_config();
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'old1', 'caption' => 'Old', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'old1-expired.jpg',
    'permalink' => 'https://www.instagram.com/p/old1/', 'posted_at' => '2025-01-01 00:00:00',
]);
$old1_link = BioLinks_DB::attach_link_to_ig_media((int) bl_row('old1')->id, 'https://wombatnet.co.nz/old', '');
bl_stub_http(bl_fb_routes([bl_feed_item('new1', '2026-12-01T00:00:00+0000')], [
    BL_FB . 'old1?' => static fn(): array => bl_json(bl_feed_item('old1', '2025-01-01T00:00:00+0000')),
]));
$result = (new BioLinks_Sync())->sync_now();
bl_assert_same(['fetched' => 1, 'added' => 1, 'missing' => 0, 'imported' => 2], $result, 'a Unified sync imports the new post and the old linked one');
bl_assert(
    in_array(BL_FB . 'old1?fields=' . BioLinks_Instagram::MEDIA_FIELDS . '&access_token=EAAtok', array_column($GLOBALS['bl_requests'], 'url'), true),
    'a Unified sync asks graph.facebook.com for a fresh image link'
);
bl_assert_same([], bl_urls_on(BL_IG), 'a Unified sync makes no request to graph.instagram.com');
bl_assert_same([$old1_link], bl_public_link_ids(), 'the old linked post is public');

// Unified tokens are never renewed.
bl_reset();
bl_unified_config('EAAtok', (string) (time() + 10 * DAY_IN_SECONDS));
bl_stub_http([]);
bl_assert_same(false, (new BioLinks_Sync())->maybe_refresh_token(), 'a Unified token expiring in 10 days is not renewed');
bl_assert_same([], $GLOBALS['bl_requests'], 'a Unified token due for renewal makes no request');
bl_stub_http(bl_fb_routes($uni_feed));
BioLinks_Sync::cron_tick();
bl_assert_same([], bl_urls_on(BL_IG), 'cron_tick on a Unified connection never asks graph.instagram.com');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'cron_tick on a Unified connection records no renewal failure');
bl_assert_same('EAAtok', BioLinks_DB::get_config('ig_token'), 'cron_tick on a Unified connection keeps the token');
bl_assert_same(2, count(BioLinks_DB::get_ig_media_list()), 'cron_tick on a Unified connection syncs');

// Only a real date within 7 days counts as expiring soon.
bl_reset();
BioLinks_DB::set_config('ig_token', 'EAAtok');
BioLinks_DB::set_config('ig_last_sync', (string) time());
foreach (['' => false, 'never' => false, '0' => false, (string) (time() + 6 * DAY_IN_SECONDS) => true, (string) (time() + 8 * DAY_IN_SECONDS) => false, (string) (time() - DAY_IN_SECONDS) => true] as $stored => $soon) {
    foreach (['instagram', 'unified'] as $kind) {
        BioLinks_DB::set_config('ig_token_kind', $kind);
        BioLinks_DB::set_config('ig_token_expires', (string) $stored);
        bl_assert_same($soon, BioLinks_Sync::expires_soon(), "$kind expiry '$stored' expires soon: " . var_export($soon, true));
        bl_assert_same($soon, BioLinks_Sync::token_needs_attention(), "$kind expiry '$stored' needs attention: " . var_export($soon, true));
    }
}
bl_assert_same(0, (function (): ?int {
    BioLinks_DB::set_config('ig_token_expires', '');
    return BioLinks_Sync::token_expiry();
})(), 'token_expiry is 0 for an unknown expiry');
BioLinks_DB::set_config('ig_token_expires', '1900000000');
bl_assert_same(1900000000, BioLinks_Sync::token_expiry(), 'token_expiry gives the stored timestamp');

// A site connected before Unified login support has no kind row and keeps syncing and renewing as before.
bl_reset();
$GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare(
    'DELETE FROM ' . BioLinks_DB::table_config() . ' WHERE option_name IN (%s, %s)',
    'ig_token_kind',
    'ig_account_id'
));
BioLinks_DB::set_config('ig_token', 'tok');
BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 10 * DAY_IN_SECONDS));
bl_assert_same('instagram', BioLinks_Sync::token_kind(), 'a legacy connection without a kind row is instagram');
bl_stub_http(bl_routes($small_feed, $refresh));
BioLinks_Sync::cron_tick();
$urls = array_column($GLOBALS['bl_requests'], 'url');
bl_assert(str_starts_with($urls[0] ?? '', BL_IG . 'refresh_access_token?grant_type=ig_refresh_token&access_token=tok'), 'a legacy connection renews first');
bl_assert(str_starts_with($urls[1] ?? '', BL_IG . 'me/media?fields='), 'a legacy connection reads /me/media on graph.instagram.com');
bl_assert_same([], bl_urls_on('https://graph.facebook.com/'), 'a legacy connection never asks graph.facebook.com');
bl_assert_same('new', BioLinks_DB::get_config('ig_token'), 'a legacy connection stores its renewed token');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'a legacy connection syncs its posts');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a legacy connection has no error');

// Meta's error text never carries the token into ig_last_error.
$secret = 'EAAsecret123';
bl_reset();
bl_unified_config($secret);
bl_stub_http([BL_FB . BL_ACCOUNT . '/media?' => static fn(): array => bl_graph_error("Invalid OAuth access token $secret given", 1)]);
bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
$error = BioLinks_DB::get_config('ig_last_error');
bl_assert($error !== '' && !str_contains($error, $secret), "a Unified sync error does not store the token: $error");
bl_assert(str_contains($error, '[token]'), 'a Unified sync error shows where the token was');

bl_reset();
BioLinks_DB::set_config('ig_token', 'IGsecret123');
bl_stub_http([BL_IG . 'me/media?' => static fn(): array => bl_graph_error('Invalid OAuth access token IGsecret123 given', 1)]);
bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
bl_assert(!str_contains(BioLinks_DB::get_config('ig_last_error'), 'IGsecret123'), 'an Instagram login sync error does not store the token');

bl_reset();
BioLinks_DB::set_config('ig_token', 'IGsecret123');
BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 2 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 10 * DAY_IN_SECONDS));
bl_stub_http([BL_IG . 'refresh_access_token?' => static fn(): array => bl_graph_error('Cannot refresh IGsecret123 now', 1)]);
(new BioLinks_Sync())->maybe_refresh_token();
$error = BioLinks_DB::get_config('ig_last_error');
bl_assert($error !== '' && !str_contains($error, 'IGsecret123'), "a renewal error does not store the token: $error");

// A Unified permission error names the permission to add.
foreach ([10, 200] as $code) {
    bl_reset();
    bl_unified_config();
    bl_stub_http([BL_FB . BL_ACCOUNT . '/media?' => static fn(): array => bl_graph_error('Application does not have permission for this action', $code, 403)]);
    bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
    bl_assert(str_contains(BioLinks_DB::get_config('ig_last_error'), 'instagram_basic'), "a Unified sync refused with code $code names instagram_basic: " . BioLinks_DB::get_config('ig_last_error'));

    bl_reset();
    bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_graph_error('Application does not have permission for this action', $code, 403)]);
    $e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok'));
    bl_assert(str_contains(BioLinks_Sync::describe($e), 'instagram_basic'), "a Unified connect refused with code $code names instagram_basic: " . BioLinks_Sync::describe($e));
    bl_assert_same([], bl_urls_on(BL_IG), "a Unified connect refused with code $code does not fall back to graph.instagram.com");
}
bl_reset();
BioLinks_DB::set_config('ig_token', 'IGtok');
bl_stub_http([BL_IG . 'me/media?' => static fn(): array => bl_graph_error('Application does not have permission for this action', 10, 403)]);
bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
bl_assert_same('Application does not have permission for this action', BioLinks_DB::get_config('ig_last_error'), 'an Instagram login permission error keeps Meta\'s wording');

// Moving from an Instagram login token to a Unified one keeps every link and its clicks.
$a_feed = [
    bl_feed_item('A1', '2026-12-03T00:00:00+0000'),
    bl_feed_item('A2', '2026-12-02T00:00:00+0000'),
];
$b_feed = [
    ['id' => 'B1', 'permalink' => 'https://www.instagram.com/p/A1/'] + bl_feed_item('B1', '2026-12-03T00:00:00+0000'),
    ['id' => 'B2', 'permalink' => 'https://www.instagram.com/p/A2/'] + bl_feed_item('B2', '2026-12-02T00:00:00+0000'),
];
$link_clicks = static function (int $link_id): int {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . BioLinks_DB::table_logs() . ' WHERE link_id = %d', $link_id));
};
foreach (['run' => false, 'connect' => true] as $how => $through_connect) {
    bl_reset();
    bl_stub_http(bl_routes($a_feed));
    (new BioLinks_Sync())->connect('IGtok');
    $a1 = (int) bl_row('A1')->id;
    $a2 = (int) bl_row('A2')->id;
    $attachment = (int) bl_row('A1')->attachment_id;
    $link1 = BioLinks_DB::attach_link_to_ig_media($a1, 'https://wombatnet.co.nz/plans', 'Plans');
    $link2 = BioLinks_DB::attach_link_to_ig_media($a2, 'https://wombatnet.co.nz/coverage', 'Coverage');
    BioLinks_DB::log_click($link1, 'test', 'direct');
    BioLinks_DB::log_click($link1, 'test', 'instagram');
    BioLinks_DB::log_click($link2, 'test', 'direct');
    $attachments_before = bl_attachment_count();

    bl_stub_http(bl_fb_routes($b_feed));
    if ($through_connect) {
        (new BioLinks_Sync())->connect('EAAtok');
    } else {
        bl_unified_config();
        $result = (new BioLinks_Sync())->run();
        bl_assert_same(['fetched' => 2, 'added' => 0, 'missing' => 0, 'imported' => 0], $result, 'switching kinds adds, flags and imports nothing');
    }
    bl_assert_same(2, count(BioLinks_DB::get_ig_media_list()), "switching kinds by $how keeps one row per post");
    bl_assert_same($a1, (int) bl_row('B1')?->id, "switching kinds by $how re-keys A1 to B1");
    bl_assert_same($a2, (int) bl_row('B2')?->id, "switching kinds by $how re-keys A2 to B2");
    bl_assert_same([$link1, $link2], [(int) bl_row('B1')?->link_id, (int) bl_row('B2')?->link_id], "switching kinds by $how keeps both links");
    bl_assert(BioLinks_DB::get_link($link1) !== null && BioLinks_DB::get_link($link2) !== null, "switching kinds by $how keeps the link rows");
    bl_assert_same([2, 1], [$link_clicks($link1), $link_clicks($link2)], "switching kinds by $how keeps the clicks");
    bl_assert_same(['1', '1'], [(string) bl_row('B1')?->on_instagram, (string) bl_row('B2')?->on_instagram], "switching kinds by $how flags nothing as missing");
    bl_assert_same($attachment, (int) bl_row('B1')?->attachment_id, "switching kinds by $how keeps the imported image");
    bl_assert_same($attachments_before, bl_attachment_count(), "switching kinds by $how imports no duplicate image");
    bl_assert_same([$link1, $link2], bl_public_link_ids(), "switching kinds by $how keeps both posts on the page");
}

// Permission errors keep Meta's own words, whatever the kind, so staff can tell its causes apart.
$account_type = '(#10) Access is denied because the instagram account type is not business or creator.';
$no_permission = '(#10) Application does not have permission for this action';
bl_reset();
bl_unified_config();
bl_stub_http([BL_FB . BL_ACCOUNT . '/media?' => static fn(): array => bl_graph_error($no_permission, 10, 403)]);
bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
$error = BioLinks_DB::get_config('ig_last_error');
bl_assert(str_contains($error, 'instagram_basic') && str_contains($error, $no_permission), "a Unified permission error names instagram_basic and keeps Meta's text: $error");

bl_reset();
bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_graph_error($no_permission, 200, 403)]);
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok'));
$message = BioLinks_Sync::describe($e);
bl_assert(str_contains($message, 'instagram_basic') && str_contains($message, $no_permission), "a Unified connect refused with code 200 names instagram_basic and keeps Meta's text: $message");

foreach ([
    'a Unified sync' => static function () use ($account_type): string {
        bl_reset();
        bl_unified_config();
        bl_stub_http([BL_FB . BL_ACCOUNT . '/media?' => static fn(): array => bl_graph_error($account_type, 10, 403)]);
        bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
        return BioLinks_DB::get_config('ig_last_error');
    },
    'a Unified connect' => static function () use ($account_type): string {
        bl_reset();
        bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_graph_error($account_type, 10, 403)]);
        return BioLinks_Sync::describe(bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok')));
    },
    'an Instagram login sync' => static function () use ($account_type): string {
        bl_reset();
        BioLinks_DB::set_config('ig_token', 'IGtok');
        bl_stub_http([BL_IG . 'me/media?' => static fn(): array => bl_graph_error($account_type, 10, 403)]);
        bl_catch_throwable(static fn() => (new BioLinks_Sync())->run());
        return BioLinks_DB::get_config('ig_last_error');
    },
] as $label => $run) {
    $message = $run();
    bl_assert(str_contains($message, 'Business or Creator'), "$label refused for the account type says to switch the account: $message");
    bl_assert(str_contains($message, $account_type), "$label refused for the account type keeps Meta's text: $message");
    bl_assert(!str_contains($message, 'instagram_basic'), "$label refused for the account type does not blame instagram_basic: $message");
}

// The kind of the API that refused decides the advice, not the kind of the connection being replaced.
bl_reset();
bl_unified_config();
bl_stub_http([BL_IG . 'me?' => static fn(): array => bl_graph_error('Application does not have permission for this action', 10, 403)]);
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('IGAAinstagramtok'));
bl_assert_same('Application does not have permission for this action', BioLinks_Sync::describe($e), 'an Instagram login token refused while a Unified one is stored keeps Meta\'s wording');
bl_assert_same('EAAtok', BioLinks_DB::get_config('ig_token'), 'a refused replacement keeps the stored token');

// A wrong Instagram account ID is named as the cause.
bl_reset();
bl_stub_http([BL_FB . '123?' => static fn(): array => bl_json(['error' => [
    'message' => "Unsupported get request. Object with ID '123' does not exist, cannot be loaded due to missing permissions, or does not support this operation",
    'code' => 100,
    'error_subcode' => 33,
]], 400)]);
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok', '123'));
$message = BioLinks_Sync::describe($e);
bl_assert(str_contains($message, 'no Instagram account with ID 123'), "a wrong account ID is named: $message");
bl_assert(str_contains($message, "Object with ID '123' does not exist"), "a wrong account ID keeps Meta's text: $message");
bl_assert_same([], bl_urls_on(BL_IG), 'a wrong account ID does not fall back to graph.instagram.com');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'a wrong account ID stores nothing');

// A token that cannot list Instagram accounts is most likely not a system user token.
bl_reset();
$nonexisting = '(#100) Tried accessing nonexisting field (assigned_instagram_accounts) on node type (User)';
bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_graph_error($nonexisting, 100)]);
$e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect('EAAtok'));
$message = BioLinks_Sync::describe($e);
bl_assert(str_contains($message, 'System-user access token'), "a token without the account list points to the configuration's token type: $message");
bl_assert(str_contains($message, 'Instagram account ID'), "a token without the account list points to the account ID field: $message");
bl_assert(str_contains($message, $nonexisting), "a token without the account list keeps Meta's text: $message");
bl_assert_same([], bl_urls_on(BL_IG), 'a token without the account list does not fall back to graph.instagram.com');

// When the first host rejects the token, a passing failure on the other host does not hide that verdict.
foreach ([
    'HTTP 500' => static fn(): array => ['code' => 500, 'body' => 'Internal Server Error'],
    'a transport error' => static fn(): WP_Error => new WP_Error('http_request_failed', 'timed out'),
    'throttling code 4' => static fn(): array => bl_graph_error('Application request limit reached', 4, 403),
    'throttling code 613' => static fn(): array => bl_graph_error('Calls to this api have exceeded the rate limit', 613, 403),
] as $label => $handler) {
    foreach (['EAAtok' => [BL_FB, BL_IG], 'IGtok' => [BL_IG, BL_FB]] as $token => [$first, $other]) {
        bl_reset();
        bl_stub_http([$first => static fn(): array => bl_graph_error('Session has expired', 190), $other => $handler]);
        $e = bl_catch_throwable(static fn() => (new BioLinks_Sync())->connect($token));
        bl_assert_same('Session has expired', $e?->getMessage(), "$token rejected, then $label on the other host, reports the rejection");
        bl_assert(str_starts_with(BioLinks_Sync::describe($e), BL_AUTH_MESSAGE), "$token rejected, then $label on the other host, is described as rejected");
        bl_assert_same(1, count(bl_urls_on($other)), "$token rejected is still tried once on the other host");
    }
}

// Two forms of a post's permalink are one post when switching kinds.
bl_reset();
bl_stub_http(bl_routes($a_feed));
(new BioLinks_Sync())->connect('IGtok');
$a1 = (int) bl_row('A1')->id;
$link1 = BioLinks_DB::attach_link_to_ig_media($a1, 'https://wombatnet.co.nz/plans', 'Plans');
bl_stub_http(bl_fb_routes([
    ['id' => 'B1', 'permalink' => 'https://www.Instagram.com/reel/A1?igsh=abc#top'] + bl_feed_item('B1', '2026-12-03T00:00:00+0000'),
    ['id' => 'B2', 'permalink' => 'https://www.instagram.com/wombatnet/p/A2'] + bl_feed_item('B2', '2026-12-02T00:00:00+0000'),
]));
bl_unified_config();
$result = (new BioLinks_Sync())->run();
bl_assert_same(['fetched' => 2, 'added' => 0, 'missing' => 0, 'imported' => 0], $result, 'a reel permalink and a permalink with a username re-key the stored posts');
bl_assert_same($a1, (int) bl_row('B1')?->id, 'a /reel/ permalink with a query re-keys the /p/ row');
bl_assert_same($link1, (int) bl_row('B1')?->link_id, 'the re-keyed post keeps its link');
bl_assert_same('1', (string) bl_row('B1')?->on_instagram, 'the re-keyed post is not flagged as gone');
bl_assert_same(2, count(BioLinks_DB::get_ig_media_list()), 'no duplicate rows after a permalink change of form');

// Disconnect forgets the kind and the account.
bl_reset();
bl_stub_http(bl_fb_routes($uni_feed));
$sync = new BioLinks_Sync();
$sync->connect('EAAtok');
$sync->disconnect();
bl_assert_same(['ig_token' => '', 'ig_username' => '', 'ig_token_expires' => '', 'ig_token_kind' => '', 'ig_account_id' => ''], bl_connection(), 'disconnecting a Unified connection clears it');
bl_assert_same(2, count(BioLinks_DB::get_ig_media_list()), 'disconnecting a Unified connection keeps the posts');

bl_reset();
bl_done();
