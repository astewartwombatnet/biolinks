<?php
declare(strict_types=1);

/**
 * Plugin Name: BioLinks (WombatNET)
 * Plugin URI: https://github.com/JeremieSamson/biolinks
 * Description: Self-hosted link in bio page with 5 templates, click tracking, and analytics.
 * Version: 1.4.0
 * Author: Jérémie Samson
 * Author URI: https://nomadesurrails.fr
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: biolinks
 * Domain Path: /languages
 * Requires at least: 5.9
 * Requires PHP: 8.0
 * Update URI: false
 */

if (!defined('ABSPATH')) {
    exit;
}

define('BIOLINKS_VERSION', '1.4.0');
define('BIOLINKS_PATH', plugin_dir_path(__FILE__));
define('BIOLINKS_URL', plugin_dir_url(__FILE__));

require_once BIOLINKS_PATH . 'includes/icons.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-db.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-instagram.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-sync.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-posts-admin.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-admin.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-dashboard.php';
require_once BIOLINKS_PATH . 'includes/class-biolinks-front.php';

function biolinks_activate(): void
{
    BioLinks_DB::activate();
    if (BioLinks_DB::get_config('ig_token') !== '') {
        BioLinks_Sync::schedule();
    }
}

register_activation_hook(__FILE__, 'biolinks_activate');
register_deactivation_hook(__FILE__, [BioLinks_Sync::class, 'unschedule']);
add_action('init', [BioLinks_DB::class, 'maybe_upgrade'], 1);
add_action(BioLinks_Sync::CRON_HOOK, [BioLinks_Sync::class, 'cron_tick']);

if (is_admin()) {
    new BioLinks_Admin(new BioLinks_Posts_Admin());
    new BioLinks_Dashboard();
}

new BioLinks_Front();
