<?php
require __DIR__ . '/bootstrap.php';

const BL_BANNER_TEXT = [
    'bl-support-banner',
    'Enjoying BioLinks?',
    'Here are two ways to support this free plugin',
    'Leave a review',
    'Enable footer credit',
    'I already left a review',
    'Maybe later',
    'wordpress.org/support/plugin/biolinks',
    'bl_support_nonce',
    'enable_credit',
    'dismiss_support',
    'snooze_support',
];

function bl_admin_cookie_header(): string
{
    $expiration = time() + HOUR_IN_SECONDS;
    $session = WP_Session_Tokens::get_instance(1)->create($expiration);
    $logged_in = wp_generate_auth_cookie(1, $expiration, 'logged_in', $session);
    $_COOKIE[LOGGED_IN_COOKIE] = $logged_in;
    return AUTH_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie(1, $expiration, 'auth', $session))
        . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode($logged_in);
}

function bl_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

function bl_credit_box(string $html): ?DOMElement
{
    $box = bl_xpath($html)->query('//input[@type="checkbox"][@name="show_credit"]')->item(0);
    return $box instanceof DOMElement ? $box : null;
}

function bl_assert_no_banner(string $html, string $where): void
{
    foreach (BL_BANNER_TEXT as $needle) {
        bl_assert(!str_contains($html, $needle), "$where shows no support banner ($needle)");
    }
}

wp_set_current_user(1);

// A site that met every condition of the old banner: page, a link, 30 clicks, activated 30 days ago.
bl_reset();
BioLinks_DB::ensure_page();
bl_assert((int) BioLinks_DB::get_config('page_id') > 0, 'the BioLinks page exists');
$link_id = BioLinks_DB::insert_link([
    'link_name' => 'Plans',
    'link_url' => 'https://wombatnet.example.test/plans',
    'position' => 0,
]);
bl_assert($link_id > 0, 'a link exists');
for ($i = 0; $i < 30; $i++) {
    BioLinks_DB::log_click($link_id, null, 'direct');
}
bl_assert_same(30, BioLinks_DB::get_total_clicks(), 'the site has 30 logged clicks');
BioLinks_DB::set_config('activated_at', (string) (time() - 30 * DAY_IN_SECONDS));
BioLinks_DB::set_config('support_dismissed', '0');
BioLinks_DB::set_config('support_snooze_until', '0');
BioLinks_DB::set_config('show_credit', '0');

$cookie = bl_admin_cookie_header();
foreach (['page', 'appearance', 'stats', 'instagram'] as $tab) {
    $response = bl_http('GET', '/wp-admin/admin.php?page=biolinks&tab=' . $tab, [], ['Cookie' => $cookie]);
    bl_assert_same(200, $response['code'], "the $tab tab loads");
    bl_assert(str_contains($response['body'], 'nav-tab-wrapper'), "the $tab tab renders the BioLinks admin page");
    bl_assert_no_banner($response['body'], "the $tab tab");
}

$admin = new ReflectionClass('BioLinks_Admin');
bl_assert(!$admin->hasConstant('SUPPORT_MIN_CLICKS'), 'BioLinks_Admin has no SUPPORT_MIN_CLICKS');
bl_assert(!$admin->hasMethod('should_show_support_banner'), 'BioLinks_Admin has no should_show_support_banner()');
bl_assert(!$admin->hasMethod('render_support_banner'), 'BioLinks_Admin has no render_support_banner()');

foreach (['assets/admin.css', 'assets/admin.js'] as $asset) {
    $source = (string) file_get_contents(BIOLINKS_PATH . $asset);
    bl_assert(!str_contains($source, 'bl-support'), "$asset has no support banner rules");
}

// The old banner actions are gone: posting them changes nothing.
$config_before = BioLinks_DB::get_all_config();
foreach (['enable_credit', 'dismiss_support', 'snooze_support'] as $action) {
    $response = bl_http('POST', '/wp-admin/admin.php?page=biolinks', [
        'bl_action' => $action,
        'bl_support_nonce' => wp_create_nonce('biolinks_support'),
    ], ['Cookie' => $cookie]);
    bl_assert(!isset($response['headers']['location']), "posting $action does not redirect");
    bl_assert_same($config_before, BioLinks_DB::get_all_config(), "posting $action changes no config");
}
bl_assert_same('0', BioLinks_DB::get_config('show_credit'), 'the old banner actions leave the footer credit off');

// The opt-in footer credit stays on the Appearance tab and still saves.
$appearance = bl_http('GET', '/wp-admin/admin.php?page=biolinks&tab=appearance', [], ['Cookie' => $cookie])['body'];
$box = bl_credit_box($appearance);
bl_assert($box !== null, 'the Appearance tab renders the footer credit checkbox');
bl_assert($box !== null && !$box->hasAttribute('checked'), 'the footer credit is off by default');
bl_assert(str_contains($appearance, 'Display a &quot;Powered by BioLinks&quot; link at the bottom of the page.'), 'the footer credit keeps its label');

$response = bl_http('POST', '/wp-admin/admin.php?page=biolinks&tab=appearance', [
    'bl_action' => 'save_appearance',
    'bl_appearance_nonce' => wp_create_nonce('biolinks_save_appearance'),
    'template' => 'dark',
    'show_buttons' => '1',
    'show_post_grid' => '1',
    'show_credit' => '1',
], ['Cookie' => $cookie]);
bl_assert_same(302, $response['code'], 'saving the appearance redirects');
bl_assert_same('1', BioLinks_DB::get_config('show_credit'), 'ticking the footer credit saves 1');
$box = bl_credit_box(bl_http('GET', '/wp-admin/admin.php?page=biolinks&tab=appearance', [], ['Cookie' => $cookie])['body']);
bl_assert($box !== null && $box->hasAttribute('checked'), 'the saved footer credit renders ticked');

bl_http('POST', '/wp-admin/admin.php?page=biolinks&tab=appearance', [
    'bl_action' => 'save_appearance',
    'bl_appearance_nonce' => wp_create_nonce('biolinks_save_appearance'),
    'template' => 'dark',
    'show_buttons' => '1',
    'show_post_grid' => '1',
], ['Cookie' => $cookie]);
bl_assert_same('0', BioLinks_DB::get_config('show_credit'), 'unticking the footer credit saves 0');

bl_done();
