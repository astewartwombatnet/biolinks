<?php
require __DIR__ . '/bootstrap.php';

const BL_IG = 'https://graph.instagram.com/';
const BL_CDN = 'https://scontent-syd2-1.cdninstagram.com/';
const BL_UNLINKED_CAPTION = 'Unlinked winter promo';

function bl_json(array $body, int $code = 200): array
{
    return ['code' => $code, 'body' => (string) wp_json_encode($body)];
}

function bl_feed_item(string $id, string $caption, string $timestamp): array
{
    return [
        'id' => $id,
        'caption' => $caption,
        'media_type' => 'IMAGE',
        'media_url' => BL_CDN . "$id.jpg",
        'permalink' => "https://www.instagram.com/p/$id/",
        'timestamp' => $timestamp,
    ];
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

function bl_page_path(): string
{
    BioLinks_DB::ensure_page();
    $url = (string) get_permalink((int) BioLinks_DB::get_config('page_id'));
    return substr($url, strlen(untrailingslashit(home_url())));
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

function bl_css_declarations(string $css, string $selector): array
{
    $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
    $declarations = [];
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    foreach ($rules as $rule) {
        $selectors = array_map(static fn($s) => (string) preg_replace('/\s+/', ' ', trim($s)), explode(',', $rule[1]));
        if (!in_array($selector, $selectors, true)) {
            continue;
        }
        foreach (explode(';', $rule[2]) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) === 2) {
                $declarations[strtolower(trim($parts[0]))] = strtolower(trim($parts[1]));
            }
        }
    }
    return $declarations;
}

function bl_post_anchors(string $html): array
{
    $anchors = [];
    foreach (bl_xpath($html)->query('//a[@class="biolinks-post"]') as $anchor) {
        $anchors[] = $anchor;
    }
    return $anchors;
}

function bl_click_count(int $link_id): int
{
    return (int) BioLinks_DB::get_link($link_id)->click_count;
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
$feed = [
    bl_feed_item('new', "Coverage map is live\nSecond line", '2026-12-03T00:00:00+0000'),
    bl_feed_item('mid', BL_UNLINKED_CAPTION, '2026-12-02T00:00:00+0000'),
    bl_feed_item('old', "Fibre plans from \$59\nMore details", '2026-12-01T00:00:00+0000'),
];
bl_stub_http([
    BL_IG . 'me/media?' => static fn(): array => bl_json(['data' => $feed]),
    BL_CDN => bl_jpeg_response(),
]);
BioLinks_DB::set_config('ig_token', 'tok');
(new BioLinks_Sync())->run();

$new_link = BioLinks_DB::attach_link_to_ig_media(bl_media_id('new'), 'https://wombatnet.example.test/coverage', 'Check coverage');
$old_link = BioLinks_DB::attach_link_to_ig_media(bl_media_id('old'), 'https://wombatnet.example.test/plans', '');
$button_link = BioLinks_DB::insert_link([
    'link_name' => 'Support centre',
    'link_url' => 'https://wombatnet.example.test/support',
    'position' => 0,
]);
bl_assert($new_link > 0 && $old_link > 0 && $button_link > 0, 'seed links exist');

$path = bl_page_path();
$page = bl_http('GET', $path);
bl_assert_same(200, $page['code'], 'the BioLinks page loads');
$html = $page['body'];

$anchors = bl_post_anchors($html);
bl_assert_same(2, count($anchors), 'the page shows one tile per linked post');
bl_assert_same(
    [(string) $new_link, (string) $old_link],
    array_map(static fn(DOMElement $a): string => $a->getAttribute('data-id'), $anchors),
    'tiles are newest first and carry their link id'
);
bl_assert_same(
    ['https://wombatnet.example.test/coverage', 'https://wombatnet.example.test/plans'],
    array_map(static fn(DOMElement $a): string => $a->getAttribute('href'), $anchors),
    'tiles link to their destination'
);
foreach ($anchors as $anchor) {
    bl_assert_same('_blank', $anchor->getAttribute('target'), 'tiles open in a new tab');
    bl_assert_same('noopener noreferrer', $anchor->getAttribute('rel'), 'tiles carry rel noopener noreferrer');
}
bl_assert_same(1, substr_count($html, 'class="biolinks-posts"'), 'one grid container');
bl_assert_same(1, substr_count($html, 'class="biolinks-post-label"'), 'only the labelled post has a label');
bl_assert(
    str_contains($html, '<span class="biolinks-post-label">Check coverage</span>'),
    'the label text is shown'
);
bl_assert(!str_contains($html, BL_UNLINKED_CAPTION), "the unlinked post's caption appears nowhere");

$xpath = bl_xpath($html);
$images = $xpath->query('//a[@class="biolinks-post"]/img');
bl_assert_same(2, $images->length, 'each tile has an image');
$alts = [];
foreach ($images as $image) {
    $alts[] = $image->getAttribute('alt');
    bl_assert(str_contains($image->getAttribute('class'), 'biolinks-post-image'), 'tile image class');
    bl_assert_same('lazy', $image->getAttribute('loading'), 'tile images load lazily');
    bl_assert(
        str_starts_with($image->getAttribute('src'), content_url('/uploads/')),
        'tile images come from the uploads folder: ' . $image->getAttribute('src')
    );
}
bl_assert_same(['Coverage map is live', 'Fibre plans from $59'], $alts, 'alt text is the first caption line');

foreach (['graph.instagram.com', 'cdninstagram', 'scontent'] as $host) {
    bl_assert(!str_contains($html, $host), "the page makes no request to $host");
}

$long_caption = str_repeat('a', 130) . "\nsecond";
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['caption' => $long_caption], ['id' => bl_media_id('new')]);
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['caption' => " \n  "], ['id' => bl_media_id('old')]);
$alts = array_map(
    static fn(DOMElement $image): string => $image->getAttribute('alt'),
    iterator_to_array(bl_xpath(bl_http('GET', $path)['body'])->query('//a[@class="biolinks-post"]/img'))
);
bl_assert_same([str_repeat('a', 120), 'Instagram post'], $alts, 'alt text is cut to 120 characters and falls back without a caption');
$GLOBALS['wpdb']->update(BioLinks_DB::table_ig_media(), ['caption' => ''], ['id' => bl_media_id('new')]);
$first_image = bl_xpath(bl_http('GET', $path)['body'])->query('//a[@class="biolinks-post"]/img')->item(0);
bl_assert_same('Check coverage', $first_image?->getAttribute('alt'), 'alt text falls back to the label');

bl_assert(str_contains($html, 'class="biolinks-links"'), 'buttons shown by default');
bl_assert(str_contains($html, 'https://wombatnet.example.test/support'), 'the ordinary button is shown by default');
bl_assert(
    strpos($html, 'class="biolinks-links"') < strpos($html, 'class="biolinks-posts"'),
    'the grid sits below the buttons'
);

BioLinks_DB::set_config('show_buttons', '0');
$html = bl_http('GET', $path)['body'];
bl_assert(!str_contains($html, 'class="biolinks-links"'), 'show_buttons off hides the buttons block');
bl_assert(!str_contains($html, 'https://wombatnet.example.test/support'), 'show_buttons off hides the ordinary button');
bl_assert_same(2, count(bl_post_anchors($html)), 'show_buttons off keeps the grid');

BioLinks_DB::set_config('show_buttons', '1');
BioLinks_DB::set_config('show_post_grid', '0');
$html = bl_http('GET', $path)['body'];
bl_assert(!str_contains($html, 'class="biolinks-posts"'), 'show_post_grid off hides the grid');
bl_assert_same(0, count(bl_post_anchors($html)), 'show_post_grid off shows no tiles');
bl_assert(str_contains($html, 'https://wombatnet.example.test/support'), 'show_post_grid off keeps the ordinary button');
BioLinks_DB::set_config('show_post_grid', '1');

BioLinks_DB::detach_link_from_ig_media(bl_media_id('new'));
BioLinks_DB::detach_link_from_ig_media(bl_media_id('old'));
$html = bl_http('GET', $path)['body'];
bl_assert(!str_contains($html, 'class="biolinks-posts"'), 'no grid container without public posts');

$old_link = BioLinks_DB::attach_link_to_ig_media(bl_media_id('old'), 'https://wombatnet.example.test/plans', '');
delete_transient('biolinks_rate_' . md5('127.0.0.1' . $old_link));
bl_assert_same(0, bl_click_count($old_link), 'the post link starts with no clicks');
$response = bl_http(
    'POST',
    '/wp-admin/admin-ajax.php',
    ['action' => 'biolinks_click', 'link_id' => (string) $old_link],
    ['User-Agent' => 'Mozilla/5.0 (iPhone)']
);
bl_assert_same(200, $response['code'], 'the click beacon accepts a post link');
bl_assert(str_contains($response['body'], '"success":true'), 'the click beacon succeeds: ' . $response['body']);
bl_assert_same(1, bl_click_count($old_link), 'the post click is counted');
$per_link = [];
foreach (BioLinks_DB::get_clicks_per_link(30) as $row) {
    $per_link[(int) $row->id] = (int) $row->clicks;
}
bl_assert_same(1, $per_link[$old_link] ?? null, 'the Stats tab counts the post click');
$names = [];
foreach (BioLinks_DB::get_clicks_per_link(30) as $row) {
    $names[(int) $row->id] = $row->link_name;
}
bl_assert_same(
    'Instagram post of ' . wp_date(get_option('date_format'), strtotime('2026-12-01 00:00:00 UTC')) . ': ' . BioLinks_DB::get_link($old_link)->link_name,
    $names[$old_link] ?? null,
    'the Stats tab marks a post link and names its date'
);

// Scheduling works for post tiles as it does for buttons: front.js reads data-start and data-end.
$scheduled = BioLinks_DB::get_link($old_link);
$soon = wp_date('Y-m-d H:i:s', time() + DAY_IN_SECONDS);
$later = wp_date('Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS);
BioLinks_DB::update_link($old_link, ['link_name' => $scheduled->link_name, 'link_url' => $scheduled->link_url, 'link_type' => 'post', 'starts_at' => $soon, 'ends_at' => $later]);
$tile = bl_post_anchors(bl_http('GET', $path)['body'])[0] ?? null;
bl_assert_same((string) strtotime(get_gmt_from_date($soon) . ' UTC'), $tile?->getAttribute('data-start'), 'a scheduled tile carries data-start');
bl_assert_same((string) strtotime(get_gmt_from_date($later) . ' UTC'), $tile?->getAttribute('data-end'), 'a scheduled tile carries data-end');
bl_assert_same(true, $tile?->hasAttribute('hidden'), 'a tile that has not started is hidden');
BioLinks_DB::update_link($old_link, ['link_name' => $scheduled->link_name, 'link_url' => $scheduled->link_url, 'link_type' => 'post', 'ends_at' => wp_date('Y-m-d H:i:s', time() - 60)]);
bl_assert_same([], bl_post_anchors(bl_http('GET', $path)['body']), 'a tile whose schedule ended is not rendered');
BioLinks_DB::update_link($old_link, ['link_name' => $scheduled->link_name, 'link_url' => $scheduled->link_url, 'link_type' => 'post']);
$tile = bl_post_anchors(bl_http('GET', $path)['body'])[0] ?? null;
bl_assert_same(false, $tile?->hasAttribute('data-start') || $tile?->hasAttribute('hidden'), 'an unscheduled tile has no schedule attributes');

// Anything that has not started yet must stay hidden on every template. A display rule on the element beats the
// browser's own [hidden] style, so the template CSS has to hide [hidden] tiles, buttons and section titles itself.
$new_link = BioLinks_DB::attach_link_to_ig_media(bl_media_id('new'), 'https://wombatnet.example.test/coverage', 'Check coverage');
$upcoming = wp_date('Y-m-d H:i:s', time() + DAY_IN_SECONDS);
BioLinks_DB::update_link($old_link, ['link_name' => $scheduled->link_name, 'link_url' => $scheduled->link_url, 'link_type' => 'post', 'starts_at' => $upcoming]);
$upcoming_button = BioLinks_DB::insert_link(['link_name' => 'Winter sale', 'link_url' => 'https://wombatnet.example.test/sale', 'position' => 1, 'featured' => 1, 'starts_at' => $upcoming]);
$upcoming_title = BioLinks_DB::insert_link(['link_name' => 'Coming soon', 'link_type' => 'header', 'position' => 2, 'starts_at' => $upcoming]);
$hidden_selectors = ['.biolinks-post[hidden]', '.biolinks-link[hidden]', '.biolinks-section-title[hidden]'];
$template_pages = [];
foreach (['dark', 'light', 'minimal', 'colorful', 'glass'] as $template) {
    BioLinks_DB::set_config('template', $template);
    $html = bl_http('GET', $path)['body'];
    $xpath = bl_xpath($html);
    bl_assert_same(1, $xpath->query('//a[@class="biolinks-post"][@hidden]')->length, "the $template page renders the upcoming tile with hidden");
    bl_assert_same(1, $xpath->query('//a[@data-id="' . $upcoming_button . '"][@hidden]')->length, "the $template page renders the upcoming button with hidden");
    bl_assert_same(1, $xpath->query('//h2[@class="biolinks-section-title"][@hidden]')->length, "the $template page renders the upcoming section title with hidden");
    $inline_css = (string) $xpath->query('//style[@id="biolinks-template-inline-css"]')->item(0)?->textContent;
    $template_css = trim((string) preg_replace('/\s+/', ' ', (string) file_get_contents(BIOLINKS_PATH . "templates/$template.css")));
    bl_assert(str_contains($inline_css, $template_css), "the $template stylesheet is inlined");
    foreach ($hidden_selectors as $selector) {
        bl_assert(
            str_starts_with(bl_css_declarations($inline_css, $selector)['display'] ?? '', 'none'),
            "the inlined CSS of the $template template hides $selector"
        );
    }
    $template_pages[$template] = $html;
}
BioLinks_DB::set_config('template', 'dark');

// The same check in a real browser, with JavaScript off so only the server markup and the CSS decide.
$node = trim((string) shell_exec('command -v node 2>/dev/null'));
$has_playwright = $node !== '' && trim((string) shell_exec('node -e "require(\'playwright\')" 2>&1')) === '';
if (!$has_playwright) {
    fwrite(STDERR, "SKIP  browser check of hidden tiles: node with playwright is not installed\n");
} else {
    $dir = trailingslashit(get_temp_dir()) . 'biolinks-hidden-' . wp_generate_password(8, false);
    wp_mkdir_p($dir);
    $files = [];
    foreach ($template_pages as $template => $html) {
        $files[$template] = "$dir/$template.html";
        file_put_contents($files[$template], $html);
    }
    $script = "$dir/check.js";
    file_put_contents($script, <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    const out = {};
    for (const file of process.argv.slice(2)) {
        await page.setContent(fs.readFileSync(file, 'utf8'), { waitUntil: 'domcontentloaded' });
        out[file] = await page.evaluate(() => {
            const display = (selector) => {
                const el = document.querySelector(selector);
                return el ? getComputedStyle(el).display : 'missing';
            };
            return {
                hiddenPost: display('a.biolinks-post[hidden]'),
                hiddenLink: display('a.biolinks-link[hidden]'),
                hiddenTitle: display('h2.biolinks-section-title[hidden]'),
                shownPost: display('a.biolinks-post:not([hidden])'),
                shownLink: display('a.biolinks-link:not([hidden])'),
            };
        });
    }
    await browser.close();
    process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stderr.write(String(e)); process.exit(1); });
JS);
    $output = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $files)) . ' 2>&1');
    $displays = json_decode($output, true);
    bl_assert(is_array($displays), 'the browser check ran: ' . $output);
    foreach ($files as $template => $file) {
        $seen = $displays[$file] ?? [];
        bl_assert_same('none', $seen['hiddenPost'] ?? null, "an upcoming tile is not displayed on the $template template");
        bl_assert_same('none', $seen['hiddenLink'] ?? null, "an upcoming button is not displayed on the $template template");
        bl_assert_same('none', $seen['hiddenTitle'] ?? null, "an upcoming section title is not displayed on the $template template");
        bl_assert_same('block', $seen['shownPost'] ?? null, "a live tile is displayed on the $template template");
        bl_assert_same('flex', $seen['shownLink'] ?? null, "a live button is displayed on the $template template");
    }
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
}
BioLinks_DB::delete_link($upcoming_button);
BioLinks_DB::delete_link($upcoming_title);
BioLinks_DB::update_link($old_link, ['link_name' => $scheduled->link_name, 'link_url' => $scheduled->link_url, 'link_type' => 'post']);

$front_js = (string) file_get_contents(BIOLINKS_PATH . 'assets/front.js');
bl_assert(
    str_contains($front_js, "'.biolinks-link, .biolinks-social, .biolinks-post'"),
    'front.js sends the click beacon for post tiles'
);

$cookie = bl_admin_cookie_header();
$response = bl_http('GET', '/wp-admin/admin.php?page=biolinks&tab=appearance', [], ['Cookie' => $cookie]);
bl_assert(str_contains($response['body'], 'Show buttons'), 'the Appearance tab offers Show buttons');
bl_assert(str_contains($response['body'], 'Show Instagram post grid'), 'the Appearance tab offers Show Instagram post grid');
bl_assert(!str_contains($response['body'], 'are both off'), 'no layout warning while something is shown');
BioLinks_DB::set_config('show_buttons', '0');
BioLinks_DB::set_config('show_post_grid', '0');
$both_off = bl_http('GET', '/wp-admin/admin.php?page=biolinks&tab=appearance', [], ['Cookie' => $cookie]);
bl_assert(str_contains($both_off['body'], 'Buttons and the post grid are both off'), 'the Appearance tab warns when buttons and grid are both off');
BioLinks_DB::set_config('show_buttons', '1');
BioLinks_DB::set_config('show_post_grid', '1');
$checkboxes = bl_xpath($response['body']);
foreach (['show_buttons', 'show_post_grid'] as $name) {
    $box = $checkboxes->query('//input[@type="checkbox"][@name="' . $name . '"]')->item(0);
    bl_assert($box !== null && $box->hasAttribute('checked'), "the $name checkbox is ticked by default");
}

$response = bl_http('POST', '/wp-admin/admin.php?page=biolinks&tab=appearance', [
    'bl_action' => 'save_appearance',
    'bl_appearance_nonce' => wp_create_nonce('biolinks_save_appearance'),
    'template' => 'light',
], ['Cookie' => $cookie]);
bl_assert_same(302, $response['code'], 'saving the appearance redirects');
bl_assert_same('0', BioLinks_DB::get_config('show_buttons'), 'unticking Show buttons saves 0');
bl_assert_same('0', BioLinks_DB::get_config('show_post_grid'), 'unticking Show Instagram post grid saves 0');

bl_http('POST', '/wp-admin/admin.php?page=biolinks&tab=appearance', [
    'bl_action' => 'save_appearance',
    'bl_appearance_nonce' => wp_create_nonce('biolinks_save_appearance'),
    'template' => 'dark',
    'show_buttons' => '1',
    'show_post_grid' => '1',
], ['Cookie' => $cookie]);
bl_assert_same('1', BioLinks_DB::get_config('show_buttons'), 'ticking Show buttons saves 1');
bl_assert_same('1', BioLinks_DB::get_config('show_post_grid'), 'ticking Show Instagram post grid saves 1');

$common_css = (string) file_get_contents(BIOLINKS_PATH . 'templates/common.css');
$focus = bl_css_declarations($common_css, '.biolinks-post:focus-visible');
bl_assert(str_contains($focus['outline'] ?? '', 'var(--accent)'), 'a focused tile gets an accent outline');
bl_assert(str_contains($focus['box-shadow'] ?? '', '#fff'), 'a focused tile gets a white inner ring, visible where the accent matches the page');
bl_assert(($focus['z-index'] ?? '') === '1', 'a focused tile paints its ring above the neighbouring tiles');
$accent_backgrounds = [];
foreach (glob(BIOLINKS_PATH . 'templates/*.css') as $file) {
    $template = basename($file, '.css');
    if ($template === 'common') {
        continue;
    }
    $body = bl_css_declarations((string) file_get_contents($file), 'body');
    if (str_contains($body['background'] ?? '', 'var(--accent)')) {
        $accent_backgrounds[] = $template;
        $override = bl_css_declarations($common_css, ".biolinks-template-$template .biolinks-post:focus-visible");
        bl_assert_same('#fff', $override['outline-color'] ?? null, "the focus outline is white on the $template template, whose page background is the accent");
    }
}
sort($accent_backgrounds);
bl_assert_same(['colorful', 'minimal'], $accent_backgrounds, 'the templates with an accent page background are detected');

$minimal_label = bl_css_declarations($common_css, '.biolinks-template-minimal .biolinks-post-label');
$minimal_body = bl_css_declarations((string) file_get_contents(BIOLINKS_PATH . 'templates/minimal.css'), 'body');
bl_assert(
    ($minimal_label['background'] ?? '') !== '' && ($minimal_label['background'] ?? '') !== ($minimal_body['background'] ?? ''),
    'on the minimal template the label background differs from the page background'
);

bl_done();
