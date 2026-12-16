<?php
require dirname(__DIR__) . '/bootstrap.php';
define('DOING_AJAX', true);
bl_assert(false, 'recorded before wp_send_json_success');
wp_send_json_success();
