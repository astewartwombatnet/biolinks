<?php
require __DIR__ . '/bootstrap.php';

function bl_ig_item(string $ig_id, string $posted_at, array $overrides = []): array
{
    return array_merge([
        'ig_id' => $ig_id,
        'permalink' => "https://www.instagram.com/p/$ig_id/",
        'caption' => "Caption for $ig_id",
        'media_type' => 'IMAGE',
        'image_url' => "https://scontent.cdninstagram.com/$ig_id.jpg",
        'posted_at' => $posted_at,
    ], $overrides);
}

function bl_ig_id_of(string $ig_id): int
{
    foreach (BioLinks_DB::get_ig_media_list() as $row) {
        if ($row->ig_id === $ig_id) {
            return (int) $row->id;
        }
    }
    return 0;
}

function bl_test_attachment(string $ig_id): int
{
    $attachment_id = wp_insert_attachment([
        'post_title' => "Instagram $ig_id",
        'post_mime_type' => 'image/jpeg',
        'post_status' => 'inherit',
    ]);
    update_post_meta($attachment_id, '_biolinks_ig_id', $ig_id);
    return (int) $attachment_id;
}

function bl_link_ids(array $links): array
{
    return array_map(static fn(object $link): int => (int) $link->id, $links);
}

bl_reset();
bl_assert_same('4', BioLinks_DB::SCHEMA_VERSION, 'schema version is 4: v3 added Instagram posts, v4 the image failure mark');
bl_assert_same($GLOBALS['wpdb']->prefix . 'biolinks_ig_media', BioLinks_DB::table_ig_media(), 'ig media table name');
bl_assert_same('1', BioLinks_DB::get_config('show_post_grid'), 'post grid shown by default');
bl_assert_same('1', BioLinks_DB::get_config('show_buttons'), 'buttons shown by default');
foreach (['ig_token', 'ig_username', 'ig_token_expires', 'ig_token_saved_at', 'ig_last_sync', 'ig_last_error', 'ig_token_kind', 'ig_account_id'] as $key) {
    $exists = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
        'SELECT COUNT(*) FROM ' . BioLinks_DB::table_config() . ' WHERE option_name = %s',
        $key
    ));
    bl_assert_same(1, $exists, "config default $key exists");
    bl_assert_same('', BioLinks_DB::get_config($key), "config default $key is empty");
}

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('a', '2026-12-05 10:00:00', ['caption' => 'Old caption']));
$id = bl_ig_id_of('a');
BioLinks_DB::set_ig_media_attachment($id, 4242);
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['on_instagram' => 0], ['id' => $id]);
BioLinks_DB::upsert_ig_media(bl_ig_item('a', '2026-12-05 10:00:00', ['caption' => 'New caption']));
$list = BioLinks_DB::get_ig_media_list();
bl_assert_same(1, count($list), 'upsert with the same ig_id keeps one row');
bl_assert_same('New caption', $list[0]->caption, 'upsert updates the caption');
bl_assert_same('4242', (string) $list[0]->attachment_id, 'upsert keeps attachment_id');
bl_assert_same('1', (string) $list[0]->on_instagram, 'upsert marks the post as on Instagram');
bl_assert($list[0]->synced_at !== null, 'upsert stamps synced_at');
bl_assert_same(null, $list[0]->link_url, 'unlinked post has a null link_url');

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('mid', '2026-12-03 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('new', '2026-12-05 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('old', '2026-11-01 00:00:00'));
bl_assert_same(
    ['new', 'mid', 'old'],
    array_map(static fn(object $row): string => $row->ig_id, BioLinks_DB::get_ig_media_list()),
    'list is newest posted_at first'
);

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('p', '2026-12-05 00:00:00', ['caption' => "Faster fibre in Ōtaki\nSecond line #hashtags"]));
$id = bl_ig_id_of('p');
$link_id = BioLinks_DB::attach_link_to_ig_media($id, 'https://wombatnet.co.nz/plans', '');
$link = BioLinks_DB::get_link($link_id);
bl_assert($link_id > 0, 'attach returns a link id');
bl_assert_same('post', $link->link_type, 'post link has link_type post');
bl_assert_same('https://wombatnet.co.nz/plans', $link->link_url, 'post link has the url');
bl_assert_same('Faster fibre in Ōtaki', $link->link_name, 'link name defaults to the first caption line');
bl_assert(!in_array($link_id, bl_link_ids(BioLinks_DB::get_all_links()), true), 'get_all_links hides post links');
bl_assert(!in_array($link_id, bl_link_ids(BioLinks_DB::get_public_links()), true), 'get_public_links hides post links');
bl_assert(BioLinks_DB::link_exists($link_id), 'link_exists accepts post links');
bl_assert(
    in_array($link_id, array_map(static fn(object $row): int => (int) $row->id, BioLinks_DB::get_clicks_per_link(30)), true),
    'clicks per link includes post links'
);
$media = BioLinks_DB::get_ig_media($id);
bl_assert_same((string) $link_id, (string) $media->link_id, 'media row stores the link id');
bl_assert_same('https://wombatnet.co.nz/plans', $media->link_url, 'get_ig_media joins link_url');
bl_assert_same('0', (string) $media->click_count, 'get_ig_media joins click_count');
$ends_at = wp_date('Y-m-d H:i:s', time() + DAY_IN_SECONDS);
BioLinks_DB::update_link($link_id, [
    'link_name' => $link->link_name,
    'link_url' => $link->link_url,
    'link_type' => 'post',
    'ends_at' => $ends_at,
]);
$again = BioLinks_DB::attach_link_to_ig_media($id, 'https://wombatnet.co.nz/coverage', 'Check coverage');
bl_assert_same($link_id, $again, 'attaching again reuses the link id');
$link = BioLinks_DB::get_link($link_id);
bl_assert_same('Check coverage', $link->link_name, 'label becomes the link name');
bl_assert_same('https://wombatnet.co.nz/coverage', $link->link_url, 'attaching again updates the url');
bl_assert_same('Check coverage', BioLinks_DB::get_ig_media($id)->label, 'media row stores the label');
bl_assert_same($ends_at, $link->ends_at, 'attaching again keeps the link schedule');
bl_assert_same(1, (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . BioLinks_DB::table_links()), 'still one links row');

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('nocap', '2026-12-05 00:00:00', ['caption' => '']));
$link_id = BioLinks_DB::attach_link_to_ig_media(bl_ig_id_of('nocap'), 'https://wombatnet.co.nz/', '');
bl_assert_same('Instagram post', BioLinks_DB::get_link($link_id)->link_name, 'empty caption falls back to Instagram post');

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('linked', '2026-12-01 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('newer', '2026-12-05 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('nourl', '2026-12-06 00:00:00', ['image_url' => '']));
$id = bl_ig_id_of('linked');
$link_id = BioLinks_DB::attach_link_to_ig_media($id, 'https://wombatnet.co.nz/plans', 'Plans');
bl_assert_same([], BioLinks_DB::get_public_posts(), 'no public post while the image is missing');
$attachment = bl_test_attachment('linked');
BioLinks_DB::set_ig_media_attachment($id, $attachment);
$public = BioLinks_DB::get_public_posts();
bl_assert_same(1, count($public), 'post with an image is public');
bl_assert_same((string) $link_id, (string) $public[0]->link_id, 'public post has link_id');
bl_assert_same('https://wombatnet.co.nz/plans', $public[0]->link_url, 'public post has link_url');
bl_assert_same('Plans', $public[0]->link_name, 'public post has link_name');
bl_assert_same('Plans', $public[0]->label, 'public post has label');
bl_assert_same('Caption for linked', $public[0]->caption, 'public post has caption');
bl_assert_same((string) $attachment, (string) $public[0]->attachment_id, 'public post has attachment_id');
bl_assert_same(
    ['newer'],
    array_map(static fn(object $row): string => $row->ig_id, BioLinks_DB::get_ig_media_needing_images(20)),
    'only rows with an image url and no image need importing'
);
wp_delete_attachment($attachment, true);
bl_assert_same([], BioLinks_DB::get_public_posts(), 'deleted attachment hides the post');
bl_assert_same(
    ['linked', 'newer'],
    array_map(static fn(object $row): string => $row->ig_id, BioLinks_DB::get_ig_media_needing_images(20)),
    'linked row with a deleted attachment needs an image first'
);
bl_assert_same(1, count(BioLinks_DB::get_ig_media_needing_images(1)), 'needing images honours the limit');
BioLinks_DB::set_ig_media_attachment($id, bl_test_attachment('linked'));
BioLinks_DB::update_link($link_id, [
    'link_name' => 'Plans',
    'link_url' => 'https://wombatnet.co.nz/plans',
    'link_type' => 'post',
    'ends_at' => wp_date('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
]);
bl_assert_same([], BioLinks_DB::get_public_posts(), 'ended post link is not public');

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('a', '2026-12-05 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('b', '2026-12-03 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('c', '2026-11-01 00:00:00'));
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['on_instagram' => 0], ['ig_id' => 'b']);
bl_assert_same(1, BioLinks_DB::mark_ig_media_presence(['b'], '2026-12-01 00:00:00'), 'one post went missing');
bl_assert_same('0', (string) BioLinks_DB::get_ig_media(bl_ig_id_of('a'))->on_instagram, 'unseen post in range is flagged');
bl_assert_same('1', (string) BioLinks_DB::get_ig_media(bl_ig_id_of('b'))->on_instagram, 'seen post is on Instagram');
bl_assert_same('1', (string) BioLinks_DB::get_ig_media(bl_ig_id_of('c'))->on_instagram, 'post older than the sync window is untouched');
bl_assert_same(0, BioLinks_DB::mark_ig_media_presence(['b'], '2026-12-01 00:00:00'), 'already missing posts are not counted again');

bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('d', '2026-12-05 00:00:00'));
$id = bl_ig_id_of('d');
$link_id = BioLinks_DB::attach_link_to_ig_media($id, 'https://wombatnet.co.nz/plans', 'Plans');
BioLinks_DB::set_ig_media_attachment($id, bl_test_attachment('d'));
BioLinks_DB::log_click($link_id, 'test', 'direct');
bl_assert_same(1, count(BioLinks_DB::get_public_posts()), 'linked post is public before detach');
BioLinks_DB::detach_link_from_ig_media($id);
bl_assert_same(null, BioLinks_DB::get_link($link_id), 'detach removes the links row');
bl_assert_same(0, (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . BioLinks_DB::table_logs()), 'detach removes its click logs');
$media = BioLinks_DB::get_ig_media($id);
bl_assert_same('0', (string) $media->link_id, 'detach resets link_id');
bl_assert_same('', $media->label, 'detach resets label');
bl_assert_same(null, $media->link_url, 'detached post has no link_url');
bl_assert_same([], BioLinks_DB::get_public_posts(), 'detached post is not public');
bl_assert_same(null, BioLinks_DB::get_ig_media(999999), 'unknown media id gives null');

// Switching token kinds may hand the same post back under another ID: the stored row keeps its link.
bl_reset();
BioLinks_DB::upsert_ig_media(bl_ig_item('A1', '2026-12-05 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('A2', '2026-12-04 00:00:00'));
BioLinks_DB::upsert_ig_media(bl_ig_item('nolink', '2026-12-03 00:00:00', ['permalink' => '']));
BioLinks_DB::upsert_ig_media(bl_ig_item('dup1', '2026-12-02 00:00:00', ['permalink' => 'https://www.instagram.com/p/dup/']));
BioLinks_DB::upsert_ig_media(bl_ig_item('dup2', '2026-12-01 00:00:00', ['permalink' => 'https://www.instagram.com/p/dup/']));
$a1 = bl_ig_id_of('A1');
$link_id = BioLinks_DB::attach_link_to_ig_media($a1, 'https://wombatnet.co.nz/plans', 'Plans');
bl_assert_same(true, BioLinks_DB::rekey_ig_media_by_permalink('B1', 'https://www.instagram.com/p/A1/'), 'an unknown ID with a stored permalink re-keys that row');
bl_assert_same($a1, bl_ig_id_of('B1'), 'the re-keyed row keeps its row ID');
bl_assert_same(0, bl_ig_id_of('A1'), 'the old ID is gone');
bl_assert_same($link_id, (int) BioLinks_DB::get_ig_media($a1)->link_id, 'the re-keyed row keeps its link');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('B1', 'https://www.instagram.com/p/A2/'), 'an ID already stored is never re-keyed onto another row');
bl_assert(bl_ig_id_of('A2') > 0, 'the other row keeps its ID');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('A2', 'https://www.instagram.com/p/A2/'), 'a known ID with its own permalink changes nothing');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('B9', ''), 'an empty permalink re-keys nothing');
bl_assert(bl_ig_id_of('nolink') > 0, 'a row with an empty permalink keeps its ID');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('', 'https://www.instagram.com/p/A2/'), 'an empty new ID re-keys nothing');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('B3', 'https://www.instagram.com/p/unknown/'), 'an unknown permalink re-keys nothing');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('B4', 'https://www.instagram.com/p/dup/'), 'a permalink on two rows re-keys neither');
bl_assert(bl_ig_id_of('dup1') > 0 && bl_ig_id_of('dup2') > 0, 'both rows sharing a permalink keep their IDs');
bl_assert_same(0, bl_ig_id_of('B3') + bl_ig_id_of('B4') + bl_ig_id_of('B9'), 'no row was created');
bl_assert_same(5, count(BioLinks_DB::get_ig_media_list()), 'still one row per post');

// Another form of a stored permalink names the same post; the shortcode decides, with its case.
bl_assert_same(true, BioLinks_DB::rekey_ig_media_by_permalink('C2', 'https://www.Instagram.com/reel/A2?igsh=x'), 'a /reel/ permalink with a query re-keys the /p/ row');
bl_assert(bl_ig_id_of('C2') > 0 && bl_ig_id_of('A2') === 0, 'the row of A2 now has the new ID');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('C3', 'https://www.instagram.com/p/a2/'), 'a shortcode differing in case is another post');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('C4', 'https://www.instagram.com/tv/dup'), 'a shortcode on two rows re-keys neither');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('C5', 'https://www.instagram.com/p/A2x/'), 'a longer shortcode is another post');
bl_assert_same(false, BioLinks_DB::rekey_ig_media_by_permalink('C6', 'https://example.com/p/B1/'), 'a permalink off instagram.com only matches exactly');
bl_assert_same(5, count(BioLinks_DB::get_ig_media_list()), 'still one row per post after shortcode matching');

bl_done();
