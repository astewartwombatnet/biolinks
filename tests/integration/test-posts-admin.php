<?php
require __DIR__ . '/bootstrap.php';

const BL_IG = 'https://graph.instagram.com/';
const BL_CDN = 'https://scontent.example.test/';
const BL_SECRET_TOKEN = 'IGQWRsecretT0KEN42';

function bl_json(array $body, int $code = 200): array
{
    return ['code' => $code, 'body' => (string) wp_json_encode($body)];
}

function bl_feed_item(string $id, string $timestamp): array
{
    return [
        'id' => $id,
        'caption' => "Post $id\nSecond line",
        'media_type' => 'IMAGE',
        'media_url' => BL_CDN . "$id.jpg",
        'permalink' => "https://www.instagram.com/p/$id/",
        'timestamp' => $timestamp,
    ];
}

function bl_routes(array $extra = []): array
{
    $feed = [
        bl_feed_item('a', '2026-12-03T00:00:00+0000'),
        bl_feed_item('b', '2026-12-02T00:00:00+0000'),
        bl_feed_item('c', '2026-12-01T00:00:00+0000'),
    ];
    return $extra + [
        BL_IG . 'me?' => static fn(): array => bl_json(['id' => '178', 'username' => 'wombatnet']),
        BL_IG . 'me/media?' => static fn(): array => bl_json(['data' => $feed]),
        BL_CDN => bl_jpeg_response(),
    ];
}

function bl_auth_error(): array
{
    return bl_json(['error' => [
        'message' => 'Error validating access token',
        'type' => 'OAuthException',
        'code' => 190,
    ]], 400);
}

function bl_media_id(string $ig_id): int
{
    foreach (BioLinks_DB::get_ig_media_list() as $row) {
        if ($row->ig_id === $ig_id) {
            return (int) $row->id;
        }
    }
    return 0;
}

function bl_post_link_count(): int
{
    global $wpdb;
    return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . BioLinks_DB::table_links() . " WHERE link_type = 'post'");
}

function bl_public_by_link(int $link_id): ?object
{
    foreach (BioLinks_DB::get_public_posts() as $post) {
        if ((int) $post->link_id === $link_id) {
            return $post;
        }
    }
    return null;
}

function bl_capture(callable $render): string
{
    ob_start();
    $render();
    return (string) ob_get_clean();
}

function bl_with_get(array $get, callable $render): string
{
    $saved = $_GET;
    $_GET = $get;
    try {
        return bl_capture($render);
    } finally {
        $_GET = $saved;
    }
}

function bl_admin_cookie_header(): string
{
    $expiration = time() + HOUR_IN_SECONDS;
    $session = WP_Session_Tokens::get_instance(1)->create($expiration);
    $logged_in = wp_generate_auth_cookie(1, $expiration, 'logged_in', $session);
    $_COOKIE[LOGGED_IN_COOKIE] = $logged_in;
    return AUTH_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie(1, $expiration, 'auth', $session))
        . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode($logged_in);
}

wp_set_current_user(1);

bl_reset();
bl_stub_http(bl_routes());
$admin = new BioLinks_Posts_Admin();
bl_assert(
    has_action('load-toplevel_page_biolinks', [$admin, 'handle_request']) !== false,
    'the BioLinks admin page load runs handle_request'
);
bl_assert(
    has_action('admin_notices', [$admin, 'render_health_notice']) !== false,
    'admin_notices runs render_health_notice'
);

bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => 'tok']), 'a good token connects');
bl_assert_same('tok', BioLinks_DB::get_config('ig_token'), 'the connected token is stored');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'connecting runs the first sync');

bl_reset();
bl_stub_http(bl_routes([BL_IG . 'me?' => static fn(): array => bl_auth_error()]));
bl_assert_same('connect_failed', $admin->process_action('ig_connect', ['ig_token' => 'bad']), 'a rejected token fails to connect');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'a rejected token is not stored');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'connect_failed'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'Error validating access token'), "a failed connection shows Instagram's reason");
bl_assert(str_contains($html, 'type="password"'), 'the token field is a password field');
bl_assert(str_contains($html, 'Instagram API with Instagram Login'), 'the setup steps name the Meta product');
bl_assert(!str_contains($html, 'Sync now'), 'no Sync now button before connecting');

bl_reset();
bl_stub_http(bl_routes());
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => BL_SECRET_TOKEN]), 'connect with the long token');
$b = bl_media_id('b');

bl_assert_same(
    'invalid_url',
    $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => 'javascript:alert(1)', 'label' => '']),
    'a javascript: URL is rejected'
);
bl_assert_same(0, (int) BioLinks_DB::get_ig_media($b)->link_id, 'a rejected URL links nothing');
bl_assert_same(0, bl_post_link_count(), 'a rejected URL creates no link');
bl_assert_same(
    'invalid_url',
    $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => '   ', 'label' => '']),
    'an empty URL is rejected'
);
bl_assert_same(
    'invalid_url',
    $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => 'mailto:sales@wombatnet.co.nz', 'label' => '']),
    'only http and https URLs are accepted'
);

bl_assert_same(
    'link_saved',
    $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => 'https://wombatnet.co.nz/plans', 'label' => 'Check coverage']),
    'a good URL is saved'
);
$link_b = (int) BioLinks_DB::get_ig_media($b)->link_id;
$public = bl_public_by_link($link_b);
bl_assert($public !== null, 'the linked post is on the public page');
bl_assert_same('Check coverage', $public?->label, 'the public post carries the label');
bl_assert_same('https://wombatnet.co.nz/plans', $public?->link_url, 'the public post carries the URL');

$long_label = str_repeat('x', 100);
bl_assert_same(
    'link_saved',
    $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => 'https://wombatnet.co.nz/plans', 'label' => "<b>$long_label</b>"]),
    'saving again updates the link'
);
bl_assert_same(str_repeat('x', 80), BioLinks_DB::get_ig_media($b)->label, 'the label is stripped of tags and cut to 80 characters');
bl_assert_same($link_b, (int) BioLinks_DB::get_ig_media($b)->link_id, 'saving again keeps the same link row');
bl_assert_same(1, bl_post_link_count(), 'saving again adds no link row');

BioLinks_DB::upsert_ig_media([
    'ig_id' => 'nopic', 'caption' => 'No picture yet', 'media_type' => 'IMAGE', 'image_url' => BL_CDN . 'nopic.jpg',
    'permalink' => 'https://www.instagram.com/p/nopic/', 'posted_at' => '2026-11-30 00:00:00',
]);
$nopic = bl_media_id('nopic');
bl_stub_http(bl_routes([BL_CDN . 'nopic.jpg' => static fn(): array => ['code' => 404, 'body' => 'Not found']]));
bl_assert_same(
    'image_pending',
    $admin->process_action('ig_save_link', ['media_id' => (string) $nopic, 'link_url' => 'https://wombatnet.co.nz/outage', 'label' => '']),
    'a post whose image cannot be imported is saved as pending'
);
bl_assert_same([BL_CDN . 'nopic.jpg'], array_column($GLOBALS['bl_requests'], 'url'), 'saving tries the image import once');
$link_nopic = (int) BioLinks_DB::get_ig_media($nopic)->link_id;
bl_assert($link_nopic > 0, 'the pending post keeps its link');
bl_assert_same(null, bl_public_by_link($link_nopic), 'a post without an image stays off the public page');

$c = bl_media_id('c');
wp_delete_attachment((int) BioLinks_DB::get_ig_media($c)->attachment_id, true);
bl_stub_http(bl_routes());
bl_assert_same(
    'link_saved',
    $admin->process_action('ig_save_link', ['media_id' => (string) $c, 'link_url' => 'https://wombatnet.co.nz/signup', 'label' => '']),
    'a post whose deleted image re-imports is saved'
);
bl_assert_same([BL_CDN . 'c.jpg'], array_column($GLOBALS['bl_requests'], 'url'), 'saving re-imports a deleted image');
bl_assert(bl_public_by_link((int) BioLinks_DB::get_ig_media($c)->link_id) !== null, 'the re-imported post is public');

bl_assert_same('link_removed', $admin->process_action('ig_remove_link', ['media_id' => (string) $c]), 'removing a link');
bl_assert_same(0, (int) BioLinks_DB::get_ig_media($c)->link_id, 'the removed post has no link');
bl_assert_same(2, bl_post_link_count(), 'removing deletes the link row');

bl_assert_same('', $admin->process_action('ig_save_link', ['media_id' => '999999', 'link_url' => 'https://wombatnet.co.nz/', 'label' => '']), 'an unknown post does nothing');
bl_assert_same(2, bl_post_link_count(), 'an unknown post creates no link');

$nopic_404 = [BL_CDN . 'nopic.jpg' => static fn(): array => ['code' => 404, 'body' => 'Not found']];
bl_stub_http(bl_routes([BL_IG . 'me/media?' => static fn(): array => bl_auth_error()] + $nopic_404));
bl_assert_same('sync_failed', $admin->process_action('ig_sync', []), 'a rejected sync fails');
bl_stub_http(bl_routes($nopic_404));
bl_assert_same('synced', $admin->process_action('ig_sync', []), 'Sync now');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a good sync clears the error');

BioLinks_DB::set_config('ig_last_sync', (string) (time() - 2 * HOUR_IN_SECONDS));
$a = bl_media_id('a');
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['on_instagram' => 0], ['id' => $a]);
$GLOBALS['wpdb']->update(BioLinks_DB::table_links(), ['click_count' => 7], ['id' => $link_b]);
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
bl_assert(str_contains($html, '@wombatnet'), 'the tab names the connected account');
bl_assert(str_contains($html, 'value="ig_sync"') && str_contains($html, 'Sync now'), 'the tab has a Sync now button');
bl_assert(str_contains($html, 'value="ig_disconnect"'), 'the tab has a Disconnect button');
bl_assert(str_contains($html, '2 hours'), 'the tab shows the last sync time');
bl_assert(
    str_contains($html, wp_date(get_option('date_format'), (int) BioLinks_DB::get_config('ig_token_expires'))),
    'the tab shows the token expiry date'
);
bl_assert_same(count(BioLinks_DB::get_ig_media_list()), substr_count($html, 'class="bl-ig-tile'), 'one tile per stored post');
bl_assert_same(2, substr_count($html, 'bl-badge-linked'), 'linked posts carry a badge');
bl_assert(str_contains($html, 'Linked, 7 clicks'), 'the linked badge shows the click count');
bl_assert_same(1, substr_count($html, 'Not on Instagram any more'), 'a post gone from Instagram is flagged');
bl_assert(str_contains($html, 'ig_edit=' . $b), 'tiles open the edit panel');
bl_assert(str_contains($html, wp_get_attachment_image_url((int) BioLinks_DB::get_ig_media($b)->attachment_id, 'medium')), 'tiles show the imported image');
bl_assert(str_contains($html, BL_CDN . 'nopic.jpg'), 'a tile without an import falls back to the Instagram image');
bl_assert(!str_contains($html, 'bl-ig-edit'), 'no edit panel without ig_edit');
bl_assert(!str_contains($html, BL_SECRET_TOKEN), 'the tab never prints the token');

$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_edit' => (string) $b, 'ig_notice' => 'invalid_url'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'bl-ig-edit'), 'ig_edit opens the edit panel');
bl_assert(str_contains($html, 'notice-error'), 'invalid_url shows an error notice');
bl_assert(str_contains($html, 'href="https://www.instagram.com/p/b/"') && str_contains($html, 'View on Instagram'), 'the panel links to the post on Instagram');
bl_assert(str_contains($html, 'Post b'), 'the panel shows the caption');
bl_assert(str_contains($html, 'value="https://wombatnet.co.nz/plans"'), 'the panel shows the current URL');
bl_assert(str_contains($html, 'value="' . str_repeat('x', 80) . '"'), 'the panel shows the current label');
bl_assert(str_contains($html, 'value="ig_remove_link"'), 'a linked post can be unlinked');
bl_assert(!str_contains($html, BL_SECRET_TOKEN), 'the edit panel never prints the token');

$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_edit' => (string) $c], [$admin, 'render_tab']);
bl_assert(!str_contains($html, 'value="ig_remove_link"'), 'an unlinked post has no Remove link button');

BioLinks_DB::set_config('ig_last_error', 'Instagram rejected the access token.');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'sync_failed'], [$admin, 'render_tab']);
bl_assert_same(1, substr_count($html, 'Instagram rejected the access token.'), 'a failed sync shows the error once');

$html = bl_with_get(['page' => 'biolinks', 'tab' => 'page'], [$admin, 'render_health_notice']);
bl_assert(str_contains($html, 'Instagram rejected the access token.'), 'the health notice shows ig_last_error');
bl_assert(str_contains($html, 'tab=instagram'), 'the health notice links to the Instagram tab');
bl_assert_same('', bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_health_notice']), 'no health notice on the Instagram tab');
$subscriber = wp_insert_user(['user_login' => 'bl_sub_' . wp_generate_password(6, false), 'user_pass' => 'x', 'role' => 'subscriber']);
wp_set_current_user($subscriber);
bl_assert_same('', bl_with_get([], [$admin, 'render_health_notice']), 'no health notice for users without manage_options');
wp_set_current_user(1);
wp_delete_user($subscriber);

BioLinks_DB::set_config('ig_last_error', '');
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 3 * DAY_IN_SECONDS));
$html = bl_with_get([], [$admin, 'render_health_notice']);
bl_assert(
    str_contains($html, 'The Instagram connection expires on ' . wp_date(get_option('date_format'), (int) BioLinks_DB::get_config('ig_token_expires')) . '.'),
    'the health notice warns about a token close to expiry'
);
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 30 * DAY_IN_SECONDS));
bl_assert_same('', bl_with_get([], [$admin, 'render_health_notice']), 'no health notice for a healthy token');

$cookie = bl_admin_cookie_header();
$response = bl_http('POST', '/wp-admin/admin.php?page=biolinks', [
    'bl_action' => 'ig_save_link',
    'bl_ig_nonce' => wp_create_nonce('biolinks_ig'),
    'media_id' => (string) $c,
    'link_url' => 'javascript:alert(1)',
    'label' => '',
], ['Cookie' => $cookie]);
bl_assert_same(302, $response['code'], 'a posted action redirects');
bl_assert(
    str_ends_with($response['headers']['location'] ?? '', 'admin.php?page=biolinks&tab=instagram&ig_notice=invalid_url&ig_edit=' . $c),
    'an invalid URL redirects back to the edit panel: ' . ($response['headers']['location'] ?? '')
);

$response = bl_http('POST', '/wp-admin/admin.php?page=biolinks', [
    'bl_action' => 'ig_remove_link',
    'bl_ig_nonce' => wp_create_nonce('biolinks_ig'),
    'media_id' => (string) $b,
], ['Cookie' => $cookie]);
bl_assert(
    str_ends_with($response['headers']['location'] ?? '', 'admin.php?page=biolinks&tab=instagram&ig_notice=link_removed'),
    'removing over HTTP redirects with link_removed: ' . ($response['headers']['location'] ?? '')
);
bl_assert_same(0, (int) BioLinks_DB::get_ig_media($b)->link_id, 'the HTTP remove unlinks the post');

$response = bl_http('POST', '/wp-admin/admin.php?page=biolinks', [
    'bl_action' => 'ig_disconnect',
    'bl_ig_nonce' => 'not-a-nonce',
], ['Cookie' => $cookie]);
bl_assert(!isset($response['headers']['location']), 'a bad nonce does not redirect');
bl_assert_same(BL_SECRET_TOKEN, BioLinks_DB::get_config('ig_token'), 'a bad nonce disconnects nothing');

bl_assert_same('disconnected', $admin->process_action('ig_disconnect', []), 'disconnecting');
bl_assert_same('', BioLinks_DB::get_config('ig_token'), 'disconnecting forgets the token');
bl_assert_same('', bl_with_get([], [$admin, 'render_health_notice']), 'no health notice without a token');

bl_done();
