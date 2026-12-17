<?php
require __DIR__ . '/bootstrap.php';

const BL_IG = 'https://graph.instagram.com/';
const BL_FB = 'https://graph.facebook.com/v27.0/';
const BL_ACCOUNT = '17841400000000001';
const BL_CDN = 'https://scontent-syd2-1.cdninstagram.com/';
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
        BL_IG . 'refresh_access_token?' => static fn(): array => bl_json(['error' => [
            'message' => 'The access token is not eligible to be refreshed',
            'type' => 'OAuthException',
            'code' => 10,
        ]], 400),
        BL_IG . 'me/media?' => static fn(): array => bl_json(['data' => $feed]),
        BL_CDN => bl_jpeg_response(),
        // A token without the IG prefix is tried on graph.facebook.com first, which rejects an Instagram login token.
        'https://graph.facebook.com/' => static fn(): array => bl_auth_error(),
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

function bl_details(string $html): array
{
    preg_match_all('#<details([^>]*)>\s*<summary[^>]*>(.*?)</summary>#s', $html, $matches, PREG_SET_ORDER);
    $out = [];
    foreach ($matches as [, $attrs, $summary]) {
        $out[] = [trim(wp_strip_all_tags($summary)), $attrs];
    }
    return $out;
}

function bl_details_attrs(array $details, string $summary): ?string
{
    foreach ($details as [$text, $attrs]) {
        if (str_contains($text, $summary)) {
            return $attrs;
        }
    }
    return null;
}

function bl_input_tag(string $html, string $name): string
{
    return preg_match('#<input[^>]*\bname="' . preg_quote($name, '#') . '"[^>]*>#', $html, $match) === 1 ? $match[0] : '';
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
bl_assert(str_contains($html, 'Instagram rejected the access token. Generate a new token'), 'a failed connection says the token was rejected and what to do');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a failed connection is not recorded as a sync failure');
bl_assert(str_contains($html, 'type="password"'), 'the token field is a password field');
bl_assert(str_contains($html, 'Instagram API with Instagram Login'), 'the setup steps name the Meta product');
bl_assert(!str_contains($html, 'Sync now'), 'no Sync now button before connecting');

// The setup screen explains both Meta routes, Unified login first and open.
foreach (['API setup with Unified login', 'API setup with Instagram login', 'Instagram Tester', 'Generate access tokens', 'never expires', 'Require App Secret', 'instagram_basic'] as $phrase) {
    bl_assert(str_contains($html, $phrase), "the setup steps mention $phrase");
}
$routes = bl_details($html);
$unified_route = bl_details_attrs($routes, 'API setup with Unified login');
$instagram_route = bl_details_attrs($routes, 'API setup with Instagram login');
bl_assert($unified_route !== null && preg_match('/\bopen\b/', $unified_route) === 1, 'the Unified login route is a details block that starts open');
bl_assert($instagram_route !== null && preg_match('/\bopen\b/', $instagram_route) === 0, 'the Instagram login route is a details block that starts closed');
bl_assert(
    strpos($html, 'API setup with Unified login') < strpos($html, 'API setup with Instagram login'),
    'the Unified login route comes first'
);
bl_assert(str_contains(bl_input_tag($html, 'ig_token'), 'type="password"'), 'the token field stays a password field');
$account_field = bl_input_tag($html, 'ig_account_id');
bl_assert($account_field !== '', 'the setup form has an Instagram account ID field');
bl_assert(!str_contains($account_field, 'required'), 'the Instagram account ID field is optional');
bl_assert(str_contains($html, 'only if BioLinks asks for it'), 'the account ID field says when it is needed');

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

$nopic_404 = [
    BL_CDN . 'nopic.jpg' => static fn(): array => ['code' => 404, 'body' => 'Not found'],
    BL_IG . 'nopic?' => static fn(): array => bl_json(bl_feed_item('nopic', '2026-11-30T00:00:00+0000')),
];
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
bl_assert(str_contains($html, 'Access token expires on '), 'an Instagram login connection keeps its expiry wording');
bl_assert_same(count(BioLinks_DB::get_ig_media_list()), substr_count($html, 'class="bl-ig-tile'), 'one tile per stored post');
bl_assert_same(2, substr_count($html, 'bl-badge-linked'), 'linked posts carry a badge');
bl_assert(str_contains($html, 'Linked, 7 clicks'), 'the linked badge shows the click count');
bl_assert_same(1, substr_count($html, 'Not on Instagram any more'), 'a post gone from Instagram is flagged');
bl_assert(str_contains($html, 'ig_edit=' . $b), 'tiles open the edit panel');
bl_assert(str_contains($html, wp_get_attachment_image_url((int) BioLinks_DB::get_ig_media($b)->attachment_id, 'medium')), 'tiles show the imported image');
bl_assert(!str_contains($html, BL_CDN), 'the admin never loads images from the Instagram CDN');
bl_assert(str_contains($html, 'bl-ig-placeholder'), 'a tile without an import shows a placeholder');
bl_assert_same(1, substr_count($html, 'Not on your page: image missing'), 'a linked post without a local image is flagged on its tile');
bl_assert(str_contains($html, '1 linked post is not on your page because its image is missing'), 'the tab says a linked post is hidden');
bl_assert(str_contains($html, 'Replace access token') && substr_count($html, 'value="ig_connect"') === 1, 'a connected tab offers to replace the token');
bl_assert(str_contains(bl_input_tag($html, 'ig_token'), 'type="password"'), 'the replacement token field is a password field');
bl_assert(bl_input_tag($html, 'ig_account_id') !== '' && !str_contains(bl_input_tag($html, 'ig_account_id'), 'required'), 'the replace form has the optional account ID field');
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
    str_contains($html, 'The Instagram access token expires on ' . wp_date(get_option('date_format'), (int) BioLinks_DB::get_config('ig_token_expires')) . '. Press Sync now'),
    'the health notice warns about a token close to expiry and says how to renew it'
);
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 30 * DAY_IN_SECONDS));
$html = bl_with_get([], [$admin, 'render_health_notice']);
bl_assert(str_contains($html, '1 linked post is not on your page'), 'the health notice reports a hidden linked post');
BioLinks_DB::set_config('ig_last_sync', (string) (time() - 3 * DAY_IN_SECONDS));
bl_assert(str_contains(bl_with_get([], [$admin, 'render_health_notice']), 'Instagram posts have not synced for 3 days.'), 'the health notice reports a sync that stopped');
BioLinks_DB::set_config('ig_last_sync', (string) time());
$admin->process_action('ig_remove_link', ['media_id' => (string) $nopic]);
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
    str_contains($response['headers']['location'] ?? '', 'admin.php?page=biolinks&tab=instagram&ig_notice=invalid_url&ig_edit=' . $c . '&ig_url=javascript%3Aalert%281%29'),
    'an invalid URL redirects back to the edit panel with what was typed: ' . ($response['headers']['location'] ?? '')
);
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_edit' => (string) $c, 'ig_notice' => 'invalid_url', 'ig_url' => 'wombatnet.co.nz/plans "x"', 'ig_label' => 'Plans <b>now</b>'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'value="wombatnet.co.nz/plans &quot;x&quot;"'), 'the panel shows the rejected URL, escaped');
bl_assert(str_contains($html, 'value="Plans now"'), 'the panel keeps the typed label');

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

// Replacing the token while connected.
bl_reset();
bl_stub_http(bl_routes());
$admin->process_action('ig_connect', ['ig_token' => 'first']);
bl_stub_http(bl_routes([BL_IG . 'me?' => static fn(): array => bl_auth_error()]));
bl_assert_same('connect_failed', $admin->process_action('ig_connect', ['ig_token' => 'rejected']), 'a rejected replacement fails');
bl_assert_same('first', BioLinks_DB::get_config('ig_token'), 'a rejected replacement keeps the working token');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'a rejected replacement does not flag the working connection');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'connect_failed'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'Instagram rejected the access token.'), 'a rejected replacement says why');
bl_assert(str_contains($html, 'Connected as @wombatnet'), 'the tab still shows the working connection');
bl_stub_http(bl_routes([BL_IG . 'me?' => static fn(): array => bl_json(['id' => '178', 'username' => 'wombatnet_nz'])]));
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => 'second']), 'a good replacement connects');
bl_assert_same('second', BioLinks_DB::get_config('ig_token'), 'a good replacement stores the new token');
bl_assert_same('wombatnet_nz', BioLinks_DB::get_config('ig_username'), 'a good replacement updates the account');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'a replacement keeps the stored posts');

// An unexpected error while connecting is shown without its message and never fatals.
bl_reset();
bl_stub_http([BL_IG . 'me?' => static function (string $url): array {
    throw new RuntimeException("transport broke on $url");
}]);
bl_assert_same('connect_failed', $admin->process_action('ig_connect', ['ig_token' => BL_SECRET_TOKEN]), 'an unexpected error fails the connection');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'connect_failed'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'Something went wrong on this site while talking to Instagram.'), 'an unexpected error shows a plain message');
bl_assert(!str_contains($html, BL_SECRET_TOKEN) && !str_contains($html, 'transport broke'), 'an unexpected error never shows its message or the token');

// Sync now renews a token that is due, and keeps a failed renewal visible.
bl_reset();
bl_stub_http(bl_routes());
$admin->process_action('ig_connect', ['ig_token' => 'tok']);
BioLinks_DB::set_config('ig_token_saved_at', (string) (time() - 55 * DAY_IN_SECONDS));
BioLinks_DB::set_config('ig_token_expires', (string) (time() + 5 * DAY_IN_SECONDS));
bl_stub_http(bl_routes([BL_IG . 'refresh_access_token?' => static fn(): array => ['code' => 500, 'body' => '<html>down</html>']]));
BioLinks_Sync::cron_tick();
bl_assert(str_contains(BioLinks_DB::get_config('ig_last_error'), 'could not be renewed'), 'cron records a failed renewal');
bl_assert_same('synced', $admin->process_action('ig_sync', []), 'Sync now still syncs when the renewal fails');
bl_assert(str_contains(BioLinks_DB::get_config('ig_last_error'), 'could not be renewed'), 'Sync now keeps a failed renewal visible');
bl_assert_same(true, BioLinks_Sync::token_needs_attention(), 'a failed renewal still needs attention after Sync now');
bl_stub_http(bl_routes([BL_IG . 'refresh_access_token?' => static fn(): array => bl_json(['access_token' => 'renewed', 'expires_in' => 5184000])]));
bl_assert_same('synced', $admin->process_action('ig_sync', []), 'Sync now with a renewal due');
bl_assert_same('renewed', BioLinks_DB::get_config('ig_token'), 'Sync now renews a token close to expiry');
bl_assert_same('', BioLinks_DB::get_config('ig_last_error'), 'a renewal by Sync now clears the warning');
bl_assert_same(false, BioLinks_Sync::token_needs_attention(), 'no attention needed after Sync now renewed the token');

// Saving a post link: limits and honest notices.
$b = bl_media_id('b');
$saved = $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => 'https://wombatnet.co.nz/plans', 'label' => '']);
bl_assert_same('link_saved', $saved, 'a link on an imported post is saved');
$too_long = 'https://wombatnet.co.nz/?q=' . str_repeat('a', 500);
bl_assert_same('url_too_long', $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => $too_long, 'label' => '']), 'a URL longer than the column is refused');
bl_assert_same('https://wombatnet.co.nz/plans', BioLinks_DB::get_ig_media($b)->link_url, 'a refused URL leaves the saved one in place');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'url_too_long'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'That web address is too long.'), 'a refused long URL says so');

BioLinks_DB::set_config('show_post_grid', '0');
bl_assert_same('link_saved_grid_off', $admin->process_action('ig_save_link', ['media_id' => (string) $b, 'link_url' => 'https://wombatnet.co.nz/plans', 'label' => '']), 'saving with the grid off says so');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'link_saved_grid_off'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'post grid is turned off'), 'the grid-off notice explains why the post is not shown');
BioLinks_DB::set_config('show_post_grid', '1');

BioLinks_DB::upsert_ig_media([
    'ig_id' => 'flagged', 'caption' => 'Flagged', 'media_type' => 'IMAGE', 'image_url' => '',
    'permalink' => 'https://www.instagram.com/p/flagged/', 'posted_at' => '2026-11-29 00:00:00',
]);
$GLOBALS['bl_requests'] = [];
bl_assert_same('no_image', $admin->process_action('ig_save_link', ['media_id' => (string) bl_media_id('flagged'), 'link_url' => 'https://wombatnet.co.nz/', 'label' => '']), 'a post Instagram sent without an image is saved as no_image');
bl_assert_same([], $GLOBALS['bl_requests'], 'no download is tried without an image url');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'no_image'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'Link saved, but Instagram did not provide an image for this post, so it cannot appear on your page.'), 'the no_image notice says Instagram sent no image');
bl_assert(str_contains($html, 'change the post&#039;s cover on Instagram'), 'the no_image notice says the cover can be changed on Instagram');
bl_assert(str_contains($html, 'remove this link and link a different post'), 'the no_image notice offers linking a different post');
bl_assert(!str_contains($html, 'Sync now tries'), 'the no_image notice does not promise Sync now will fix it');

// Posts Instagram sent without an image are named for what they are, not as a missing download.
$flagged = bl_media_id('flagged');
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'bare', 'caption' => 'Bare reel', 'media_type' => 'VIDEO', 'image_url' => '',
    'permalink' => 'https://www.instagram.com/p/bare/', 'posted_at' => '2026-11-28 00:00:00',
]);
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
bl_assert_same(1, substr_count($html, 'Not on your page: no image from Instagram'), 'a linked post without an image from Instagram says so on its tile');
bl_assert_same(1, substr_count($html, '>No image from Instagram<'), 'an unlinked post without an image from Instagram is flagged before anyone links it');
bl_assert_same(0, substr_count($html, 'Not on your page: image missing'), 'a post without an image from Instagram is not called a missing download');
bl_assert(str_contains($html, '1 linked post is not on your page because Instagram did not provide an image for it.'), 'the tab counts linked posts Instagram sent without an image');
bl_assert(!str_contains($html, 'because its image is missing'), 'a post without an image from Instagram is not counted as a failed copy');
$notice = bl_with_get(['page' => 'biolinks', 'tab' => 'page'], [$admin, 'render_health_notice']);
bl_assert(str_contains($notice, '1 linked post is not on your page because Instagram did not provide an image for it.'), 'the health notice names the cause');
foreach ([$flagged => 'a linked', bl_media_id('bare') => 'an unlinked'] as $media_id => $kind) {
    $panel = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_edit' => (string) $media_id], [$admin, 'render_tab']);
    bl_assert(str_contains($panel, 'Instagram did not provide an image for this post, so it cannot appear on your page.'), "the edit panel of $kind post without an image explains why");
    bl_assert(str_contains($panel, 'Otherwise link a different post.'), "the edit panel of $kind post without an image says what to do");
}
$panel = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_edit' => (string) $b], [$admin, 'render_tab']);
bl_assert(!str_contains($panel, 'Instagram did not provide an image for this post'), 'the edit panel of a post with an image says nothing about it');
$GLOBALS['wpdb']->delete(BioLinks_DB::table_ig_media(), ['ig_id' => 'bare']);

$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_edit' => (string) $b], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'its click history is deleted'), 'removing a link warns that its clicks go too');
bl_assert(str_contains($html, 'about 15 characters fit'), 'the label field says how much fits on a tile');

// The Page tab cannot turn a post link into a button.
$post_link = (int) BioLinks_DB::get_ig_media($b)->link_id;
$cookie = bl_admin_cookie_header();
$response = bl_http('POST', '/wp-admin/admin.php?page=biolinks', [
    'bl_action' => 'save_link',
    'bl_link_nonce' => wp_create_nonce('biolinks_save_link'),
    'link_id' => (string) $post_link,
    'link_name' => 'Hijacked',
    'link_url' => 'https://wombatnet.co.nz/other',
    'link_type' => 'link',
], ['Cookie' => $cookie]);
bl_assert_same('post', BioLinks_DB::get_link($post_link)->link_type, 'the Page tab form does not rewrite a post link');
bl_assert_same('https://wombatnet.co.nz/plans', BioLinks_DB::get_link($post_link)->link_url, 'the Page tab form leaves the post link URL alone');
bl_assert(bl_public_by_link($post_link) !== null, 'the post stays in the public grid');
$response = bl_http('GET', '/wp-admin/admin.php?page=biolinks&tab=page&edit=' . $post_link, [], ['Cookie' => $cookie]);
bl_assert_same(200, $response['code'], 'the Page tab loads with a post link id');
bl_assert(!str_contains($response['body'], 'id="bl-link-id" value="' . $post_link . '"') && str_contains($response['body'], 'id="bl-link-id" value="0"'), 'the Page tab does not load a post link into its form');

// The optional account ID reaches connect() as digits only.
bl_reset();
bl_stub_http(bl_routes([
    BL_FB . '17841400?' => static fn(): array => bl_json(['id' => '17841400', 'username' => 'wombatnet_events']),
    BL_FB . 'debug_token?' => static fn(): array => bl_json(['data' => ['is_valid' => true, 'expires_at' => 0]]),
    BL_FB . '17841400/media?' => static fn(): array => bl_json(['data' => [bl_feed_item('a', '2026-12-03T00:00:00+0000')]]),
]));
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => 'EAAtok', 'ig_account_id' => '1784-1400 abc']), 'a Unified token with an account ID connects');
bl_assert_same(BL_FB . '17841400?fields=id,username&access_token=EAAtok', $GLOBALS['bl_requests'][0]['url'] ?? null, 'the account ID is passed to connect as digits only');
bl_assert_same('17841400', BioLinks_DB::get_config('ig_account_id'), 'the given account is stored');
bl_assert_same('unified', BioLinks_DB::get_config('ig_token_kind'), 'the connection is stored as Unified login');

// Replacing an Instagram login token with a Unified one keeps every link and its clicks.
const BL_UNIFIED_TOKEN = 'EAAunifiedS3CRET99';
bl_reset();
bl_stub_http(bl_routes());
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => 'IGtok']), 'connect with an Instagram login token');
bl_assert_same('instagram', BioLinks_DB::get_config('ig_token_kind'), 'the first connection is Instagram login');
$links_before = [];
foreach (['a' => 3, 'b' => 5] as $ig_id => $clicks) {
    $admin->process_action('ig_save_link', ['media_id' => (string) bl_media_id($ig_id), 'link_url' => "https://wombatnet.co.nz/$ig_id", 'label' => '']);
    $link_id = (int) BioLinks_DB::get_ig_media(bl_media_id($ig_id))->link_id;
    $GLOBALS['wpdb']->update(BioLinks_DB::table_links(), ['click_count' => $clicks], ['id' => $link_id]);
    $links_before[$ig_id] = $link_id;
}
$rekeyed_feed = array_map(static function (string $id): array {
    $item = bl_feed_item($id, '2026-12-0' . ['a' => 3, 'b' => 2, 'c' => 1][$id] . 'T00:00:00+0000');
    $item['id'] = "uni-$id";
    return $item;
}, ['a', 'b', 'c']);
bl_stub_http(bl_routes([
    BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => [['id' => BL_ACCOUNT, 'username' => 'wombatnet']]]),
    BL_FB . 'debug_token?' => static fn(): array => bl_json(['data' => ['is_valid' => true, 'expires_at' => 0]]),
    BL_FB . BL_ACCOUNT . '/media?' => static fn(): array => bl_json(['data' => $rekeyed_feed]),
]));
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => BL_UNIFIED_TOKEN]), 'a Unified token replaces the Instagram login token');
bl_assert_same('unified', BioLinks_DB::get_config('ig_token_kind'), 'the replacement is stored as Unified login');
bl_assert_same(2, bl_post_link_count(), 'switching kinds keeps every post link and adds none');
bl_assert_same(3, count(BioLinks_DB::get_ig_media_list()), 'switching kinds adds no duplicate posts');
foreach ($links_before as $ig_id => $link_id) {
    $row = BioLinks_DB::get_ig_media(bl_media_id("uni-$ig_id"));
    bl_assert_same($link_id, (int) ($row->link_id ?? 0), "post $ig_id keeps its link under its new ID");
    bl_assert_same(1, (int) ($row->on_instagram ?? 0), "post $ig_id is not flagged as gone from Instagram");
}
bl_assert_same(3, (int) BioLinks_DB::get_link($links_before['a'])->click_count, 'switching kinds keeps the clicks of post a');
bl_assert_same(5, (int) BioLinks_DB::get_link($links_before['b'])->click_count, 'switching kinds keeps the clicks of post b');
bl_assert(bl_public_by_link($links_before['b']) !== null, 'a linked post stays on the public page after switching kinds');

// Status of a Unified login connection: never, unknown or a date, and never "renew".
BioLinks_DB::set_config('ig_last_sync', (string) time());
BioLinks_DB::set_config('ig_last_error', '');
$date_format = get_option('date_format');
$soon = time() + 3 * DAY_IN_SECONDS;
$later = time() + 40 * DAY_IN_SECONDS;
$states = [
    'never' => ['never expires', 'a Unified token that never expires says so'],
    '' => ['expiry unknown', 'a Unified token with an unknown expiry says so'],
    (string) $later => ['Access token expires on ' . wp_date($date_format, $later), 'a Unified token with a date shows it'],
    (string) $soon => ['Access token expires on ' . wp_date($date_format, $soon), 'a Unified token close to expiry shows the date'],
];
foreach ($states as $expires => [$phrase, $message]) {
    BioLinks_DB::set_config('ig_token_expires', (string) $expires);
    $html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
    $notice = bl_with_get(['page' => 'biolinks', 'tab' => 'page'], [$admin, 'render_health_notice']);
    bl_assert(str_contains($html, $phrase), $message);
    bl_assert(!str_contains($html . $notice, '1970'), "a Unified token never shows a 1970 date (expires '$expires')");
    bl_assert(!str_contains($html . $notice, 'Sync now in the Instagram tab to renew'), "a Unified token is never offered a renewal by Sync now (expires '$expires')");
    bl_assert(!str_contains($html . $notice, BL_UNIFIED_TOKEN), "the page source never contains the Unified token (expires '$expires')");
    bl_assert(str_contains($html, 'Connected as @wombatnet'), "the Unified status names the account (expires '$expires')");
}
foreach (['never', ''] as $expires) {
    BioLinks_DB::set_config('ig_token_expires', $expires);
    bl_assert_same('', bl_with_get(['page' => 'biolinks', 'tab' => 'page'], [$admin, 'render_health_notice']), "no expiry warning for a Unified token whose expiry is '$expires'");
}
BioLinks_DB::set_config('ig_token_expires', (string) $soon);
$notice = bl_with_get(['page' => 'biolinks', 'tab' => 'page'], [$admin, 'render_health_notice']);
bl_assert(str_contains($notice, 'The Instagram access token expires on ' . wp_date($date_format, $soon)), 'the health notice warns about a Unified token close to expiry');
bl_assert(str_contains($notice, 'Generate a new token'), 'the warning tells staff to generate a new token');
bl_assert(!str_contains(strtolower($notice), 'renew'), 'the warning for a Unified token never says renew');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
bl_assert(str_contains($html, 'Generate a new token'), 'the Instagram tab warns about a Unified token close to expiry');
bl_assert(!str_contains(strtolower($html), 'renew'), 'the Instagram tab never says renew for a Unified token');

// The replace form of a Unified connection keeps the account ID that was used, so a token for an account Meta
// does not list can be replaced without typing the ID again.
$account_field = bl_input_tag($html, 'ig_account_id');
bl_assert(str_contains($account_field, 'value="' . BL_ACCOUNT . '"'), "the replace form of a Unified connection is prefilled with its account ID: $account_field");
bl_assert(preg_match('/\bopen\b/', (string) bl_details_attrs(bl_details($html), 'Instagram account ID')) === 1, 'a prefilled account ID field is shown open');
bl_reset();
bl_stub_http(bl_routes([
    BL_FB . '17841400?' => static fn(): array => bl_json(['id' => '17841400', 'username' => 'wombatnet']),
    BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['data' => []]),
    BL_FB . 'debug_token?' => static fn(): array => bl_json(['data' => ['is_valid' => true, 'expires_at' => 0]]),
    BL_FB . '17841400/media?' => static fn(): array => bl_json(['data' => [bl_feed_item('a', '2026-12-03T00:00:00+0000')]]),
]));
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => 'EAAfirst', 'ig_account_id' => '17841400']), 'connect with an account ID Meta does not list');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
preg_match('/value="([^"]*)"/', bl_input_tag($html, 'ig_account_id'), $match);
bl_assert_same('17841400', $match[1] ?? null, 'the replace form carries the account ID that was used');
bl_assert_same('connected', $admin->process_action('ig_connect', ['ig_token' => 'EAAsecond', 'ig_account_id' => $match[1] ?? '']), 'the prefilled replace form connects the new token');
bl_assert_same('EAAsecond', BioLinks_DB::get_config('ig_token'), 'the new token replaced the old one');

bl_reset();
bl_stub_http(bl_routes());
$admin->process_action('ig_connect', ['ig_token' => 'IGtok']);
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
bl_assert(!str_contains(bl_input_tag($html, 'ig_account_id'), 'value='), 'the replace form of an Instagram login connection has no account ID');

// The connect flash keeps Meta's reason for a refusal.
$meta_reason = '(#10) Access is denied because the instagram account type is not business or creator.';
bl_reset();
bl_stub_http([BL_FB . 'me/assigned_instagram_accounts?' => static fn(): array => bl_json(['error' => ['message' => $meta_reason, 'code' => 10]], 403)]);
bl_assert_same('connect_failed', $admin->process_action('ig_connect', ['ig_token' => 'EAAtok']), 'a refused Unified token fails to connect');
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram', 'ig_notice' => 'connect_failed'], [$admin, 'render_tab']);
bl_assert(str_contains($html, esc_html($meta_reason)), "the connect flash keeps Meta's reason");
bl_assert(str_contains($html, 'Business or Creator account'), 'the connect flash gives the account type advice');

// The setup steps say where the App ID comes from and that the ownership request must be accepted.
bl_reset();
$html = bl_with_get(['page' => 'biolinks', 'tab' => 'instagram'], [$admin, 'render_tab']);
foreach (['App settings > Basic', 'accept the request', 'the portfolio does not own the app yet'] as $phrase) {
    bl_assert(str_contains($html, esc_html($phrase)), "the app ownership step mentions $phrase");
}
bl_assert(str_contains($html, 'the ID the error lists'), 'the account ID hint prefers the ID the error lists');

bl_done();
