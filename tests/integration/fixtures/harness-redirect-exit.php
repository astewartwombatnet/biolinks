<?php
require dirname(__DIR__) . '/bootstrap.php';
bl_assert(false, 'recorded before redirect');
wp_safe_redirect(admin_url());
exit;
