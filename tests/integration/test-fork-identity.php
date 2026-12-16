<?php
require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$data = get_plugin_data(WP_PLUGIN_DIR . '/biolinks/biolinks.php', false, false);
bl_assert_same('1.3.0', BIOLINKS_VERSION, 'version constant');
bl_assert_same('1.3.0', $data['Version'], 'header version');
bl_assert_same('false', $data['UpdateURI'], 'Update URI blocks WordPress.org updates');
bl_assert(str_contains($data['Name'], 'WombatNET'), 'plugin name marks the fork');
bl_done();
