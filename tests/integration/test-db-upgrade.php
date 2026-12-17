<?php
require __DIR__ . '/bootstrap.php';

function bl_columns(string $table): array
{
    global $wpdb;
    return $wpdb->get_col("SHOW COLUMNS FROM $table");
}

function bl_config_exists(string $key): bool
{
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM ' . BioLinks_DB::table_config() . ' WHERE option_name = %s',
        $key
    )) === 1;
}

global $wpdb;
$ig = BioLinks_DB::table_ig_media();
$links = BioLinks_DB::table_links();
$logs = BioLinks_DB::table_logs();
$new_keys = ['ig_token', 'ig_username', 'ig_token_expires', 'ig_token_saved_at', 'ig_last_sync', 'ig_last_error', 'show_buttons', 'show_post_grid'];

// A v2 site (BioLinks 1.2.0) with a link, its clicks and a customised config.
bl_reset();
$wpdb->query("DROP TABLE $ig");
foreach ($new_keys as $key) {
    $wpdb->delete(BioLinks_DB::table_config(), ['option_name' => $key]);
}
BioLinks_DB::set_config('title', 'WombatNET');
$link_id = BioLinks_DB::insert_link([
    'link_name' => 'Plans', 'link_url' => 'https://wombatnet.co.nz/plans', 'position' => 3,
    'featured' => true, 'starts_at' => '2026-12-01 00:00:00', 'ends_at' => null,
]);
BioLinks_DB::log_click($link_id, 'Mozilla/5.0 Instagram 300.0', 'instagram');
BioLinks_DB::log_click($link_id, null, 'direct');
update_option('biolinks_schema_version', '2');
$links_before = $wpdb->get_results("SELECT * FROM $links", ARRAY_A);
$logs_before = $wpdb->get_results("SELECT * FROM $logs", ARRAY_A);

BioLinks_DB::maybe_upgrade();

bl_assert_same('4', get_option('biolinks_schema_version'), 'a v2 site upgrades to schema 4');
bl_assert_same(
    ['id', 'ig_id', 'permalink', 'caption', 'media_type', 'image_url', 'posted_at', 'attachment_id', 'link_id', 'label', 'on_instagram', 'synced_at', 'image_failed_at'],
    bl_columns($ig),
    'the upgrade creates the Instagram media table'
);
bl_assert_same($links_before, $wpdb->get_results("SELECT * FROM $links", ARRAY_A), 'the upgrade keeps every link as it was');
bl_assert_same($logs_before, $wpdb->get_results("SELECT * FROM $logs", ARRAY_A), 'the upgrade keeps every click as it was');
bl_assert_same('WombatNET', BioLinks_DB::get_config('title'), 'the upgrade keeps the existing config');
foreach ($new_keys as $key) {
    bl_assert(bl_config_exists($key), "the upgrade adds the $key default");
}
bl_assert_same('1', BioLinks_DB::get_config('show_buttons'), 'an upgraded page keeps its buttons');
bl_assert_same([$link_id], array_map(static fn(object $l): int => (int) $l->id, BioLinks_DB::get_public_links()), 'the upgraded link is still public');

// A v3 site (this branch before the image failure mark) keeps its posts and links.
bl_reset();
BioLinks_DB::upsert_ig_media([
    'ig_id' => 'p1', 'caption' => 'Post', 'media_type' => 'IMAGE', 'image_url' => 'https://scontent.cdninstagram.com/p1.jpg',
    'permalink' => 'https://www.instagram.com/p/p1/', 'posted_at' => '2026-12-01 00:00:00',
]);
$media_id = (int) $wpdb->get_var("SELECT id FROM $ig WHERE ig_id = 'p1'");
$post_link = BioLinks_DB::attach_link_to_ig_media($media_id, 'https://wombatnet.co.nz/', 'Go');
$wpdb->query("ALTER TABLE $ig DROP COLUMN image_failed_at");
update_option('biolinks_schema_version', '3');
BioLinks_DB::maybe_upgrade();
bl_assert_same('4', get_option('biolinks_schema_version'), 'a v3 site upgrades to schema 4');
bl_assert(in_array('image_failed_at', bl_columns($ig), true), 'the upgrade adds the image failure column');
$row = BioLinks_DB::get_ig_media($media_id);
bl_assert_same([$post_link, 'Go', null], [(int) $row->link_id, $row->label, $row->image_failed_at], 'the upgrade keeps the post and its link');

bl_reset();
bl_done();
