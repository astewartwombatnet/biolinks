<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class BioLinks_Posts_Admin
{
    private const FAILURE_NOTICES = ['connect_failed', 'sync_failed'];
    private const MAX_URL_LENGTH = 500;
    private const FLASH_ERROR = 'biolinks_ig_connect_error_';

    private BioLinks_Sync $sync;

    public function __construct(?BioLinks_Sync $sync = null)
    {
        $this->sync = $sync ?? new BioLinks_Sync();
        add_action('load-toplevel_page_biolinks', [$this, 'handle_request']);
        add_action('admin_notices', [$this, 'render_health_notice']);
    }

    public function process_action(string $action, #[\SensitiveParameter] array $post): string
    {
        switch ($action) {
            case 'ig_connect':
                // Instagram account IDs are digits; staff may paste one with spaces or separators.
                $account_id = (string) preg_replace('/\D/', '', sanitize_text_field((string) ($post['ig_account_id'] ?? '')));
                try {
                    $this->sync->connect(sanitize_text_field((string) ($post['ig_token'] ?? '')), $account_id);
                } catch (Throwable $e) {
                    set_transient(self::FLASH_ERROR . get_current_user_id(), BioLinks_Sync::describe($e), 5 * MINUTE_IN_SECONDS);
                    return 'connect_failed';
                }
                return 'connected';

            case 'ig_disconnect':
                $this->sync->disconnect();
                return 'disconnected';

            case 'ig_sync':
                try {
                    $this->sync->sync_now();
                } catch (Throwable) {
                    return 'sync_failed';
                }
                return 'synced';

            case 'ig_save_link':
                return $this->save_link($post);

            case 'ig_remove_link':
                BioLinks_DB::detach_link_from_ig_media(absint($post['media_id'] ?? 0));
                return 'link_removed';
        }

        return '';
    }

    private function save_link(array $post): string
    {
        $media_id = absint($post['media_id'] ?? 0);
        $url = esc_url_raw(trim((string) ($post['link_url'] ?? '')), ['http', 'https']);
        if ($url === '') {
            return 'invalid_url';
        }
        if (mb_strlen($url) > self::MAX_URL_LENGTH) {
            return 'url_too_long';
        }
        $label = mb_substr(sanitize_text_field((string) ($post['label'] ?? '')), 0, 80);

        if (BioLinks_DB::get_ig_media($media_id) === null) {
            return '';
        }
        if (BioLinks_DB::attach_link_to_ig_media($media_id, $url, $label) === 0) {
            return 'save_failed';
        }

        $media = BioLinks_DB::get_ig_media($media_id);
        if (!$this->has_image($media)) {
            if ($this->instagram_sent_no_image($media)) {
                return 'no_image';
            }
            if ($this->sync->import_image($media) === 0) {
                return 'image_pending';
            }
        }
        return BioLinks_DB::get_config('show_post_grid') === '0' ? 'link_saved_grid_off' : 'link_saved';
    }

    private function has_image(object $media): bool
    {
        return (int) $media->attachment_id > 0 && get_post_type((int) $media->attachment_id) === 'attachment';
    }

    private function instagram_sent_no_image(object $media): bool
    {
        return !$this->has_image($media) && (string) $media->image_url === '';
    }

    public function handle_request(): void
    {
        if (!isset($_POST['bl_action'])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_POST['bl_action']));
        if (!str_starts_with($action, 'ig_')) {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied', 'biolinks'));
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bl_ig_nonce'] ?? '')), 'biolinks_ig')) {
            wp_die(esc_html__('Invalid nonce', 'biolinks'));
        }

        $post = wp_unslash($_POST);
        $code = $this->process_action($action, $post);

        $url = 'admin.php?page=biolinks&tab=instagram&ig_notice=' . rawurlencode($code);
        if (in_array($code, ['invalid_url', 'url_too_long', 'save_failed'], true)) {
            $url = add_query_arg([
                'ig_edit' => absint($post['media_id'] ?? 0),
                'ig_url' => rawurlencode(mb_substr(trim(wp_strip_all_tags((string) ($post['link_url'] ?? ''))), 0, 2000)),
                'ig_label' => rawurlencode(mb_substr(sanitize_text_field((string) ($post['label'] ?? '')), 0, 80)),
            ], $url);
        }
        wp_safe_redirect(admin_url($url));
        exit;
    }

    public function render_health_notice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if ($page === 'biolinks' && $tab === 'instagram') {
            return;
        }

        $messages = [];
        if (BioLinks_Sync::token_needs_attention()) {
            $messages[] = $this->attention_message();
        }
        $messages = array_merge($messages, $this->hidden_posts_messages());
        if ($messages === []) {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <?php foreach ($messages as $message): ?>
                <p>
                    <strong><?php esc_html_e('BioLinks Instagram:', 'biolinks'); ?></strong>
                    <?php echo esc_html($message); ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=biolinks&tab=instagram')); ?>"><?php esc_html_e('Open the Instagram tab', 'biolinks'); ?></a>
                </p>
            <?php endforeach; ?>
        </div>
        <?php
    }

    private function attention_message(): string
    {
        $error = BioLinks_DB::get_config('ig_last_error');
        if ($error !== '') {
            return $error;
        }
        if (BioLinks_Sync::expires_soon()) {
            $expires = $this->format_date((int) BioLinks_Sync::token_expiry());
            if (BioLinks_Sync::token_kind() === BioLinks_Instagram::KIND_UNIFIED) {
                // A Unified login token cannot be renewed by BioLinks, so only a new token helps.
                return sprintf(
                    /* translators: %s: date the Instagram access token expires */
                    __('The Instagram access token expires on %s. Generate a new token in the Meta App Dashboard and paste it under "Replace access token" in the Instagram tab.', 'biolinks'),
                    $expires
                );
            }
            return sprintf(
                /* translators: %s: date the Instagram access token expires */
                __('The Instagram access token expires on %s. Press Sync now in the Instagram tab to renew it, or paste a new token under "Replace access token".', 'biolinks'),
                $expires
            );
        }
        return sprintf(
            /* translators: %s: time since the last successful sync, for example "3 days" */
            __('Instagram posts have not synced for %s. Press Sync now in the Instagram tab.', 'biolinks'),
            human_time_diff((int) BioLinks_DB::get_config('ig_last_sync'))
        );
    }

    private function hidden_posts_messages(): array
    {
        $no_image = BioLinks_DB::count_linked_posts_without_image();
        $missing = BioLinks_DB::count_hidden_linked_posts() - $no_image;
        $messages = [];
        if ($missing > 0) {
            $messages[] = sprintf(
                /* translators: %s: number of linked Instagram posts missing from the public page */
                _n(
                    '%s linked post is not on your page because its image is missing from the media library. Sync now tries to copy it again.',
                    '%s linked posts are not on your page because their images are missing from the media library. Sync now tries to copy them again.',
                    $missing,
                    'biolinks'
                ),
                number_format_i18n($missing)
            );
        }
        if ($no_image > 0) {
            $messages[] = sprintf(
                /* translators: %s: number of linked Instagram posts that Instagram sent without an image */
                _n(
                    '%s linked post is not on your page because Instagram did not provide an image for it. Its tile in the Instagram tab says what you can do.',
                    '%s linked posts are not on your page because Instagram did not provide images for them. Their tiles in the Instagram tab say what you can do.',
                    $no_image,
                    'biolinks'
                ),
                number_format_i18n($no_image)
            );
        }
        return $messages;
    }

    private function no_image_advice(): string
    {
        return __('Instagram did not provide an image for this post, so it cannot appear on your page. If you can, change the post\'s cover on Instagram; BioLinks checks again at least once a day. Otherwise link a different post.', 'biolinks');
    }

    private function format_date(int $timestamp): string
    {
        return (string) wp_date(get_option('date_format'), $timestamp);
    }

    public function render_tab(): void
    {
        $notice = isset($_GET['ig_notice']) ? sanitize_key(wp_unslash($_GET['ig_notice'])) : '';
        $edit_id = isset($_GET['ig_edit']) ? absint(wp_unslash($_GET['ig_edit'])) : 0;
        $editing = $edit_id > 0 ? BioLinks_DB::get_ig_media($edit_id) : null;
        if ($editing !== null && isset($_GET['ig_url'])) {
            $editing->link_url = trim(wp_strip_all_tags(wp_unslash($_GET['ig_url'])));
            $editing->label = sanitize_text_field(wp_unslash($_GET['ig_label'] ?? ''));
        }

        $this->render_notice($notice);

        if (BioLinks_DB::get_config('ig_token') === '') {
            $this->render_setup();
        } else {
            $this->render_status(!in_array($notice, self::FAILURE_NOTICES, true));
        }

        foreach ($this->hidden_posts_messages() as $hidden) {
            ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html($hidden); ?></p></div>
            <?php
        }

        if ($editing !== null) {
            $this->render_edit_panel($editing);
        }

        $this->render_grid(BioLinks_DB::get_ig_media_list(), $edit_id);
    }

    private function render_notice(string $code): void
    {
        $messages = [
            'connected' => ['success', __('Instagram is connected.', 'biolinks')],
            'disconnected' => ['success', __('Instagram is disconnected. Stored posts and their links are kept.', 'biolinks')],
            'synced' => ['success', __('Sync finished.', 'biolinks')],
            'link_saved' => ['success', __('Link saved. The post now shows on your page.', 'biolinks')],
            'link_saved_grid_off' => ['warning', __('Link saved. The Instagram post grid is turned off under Layout in the Appearance tab, so the post does not show on your page yet.', 'biolinks')],
            'image_pending' => ['warning', __('Link saved. The post image is not in the media library yet, so the post stays off your page until a sync imports it.', 'biolinks')],
            'no_image' => ['warning', __('Link saved, but Instagram did not provide an image for this post, so it cannot appear on your page. If you can, change the post\'s cover on Instagram; BioLinks checks again at least once a day. Otherwise remove this link and link a different post.', 'biolinks')],
            'invalid_url' => ['error', __('Enter a full web address starting with http:// or https://.', 'biolinks')],
            'url_too_long' => ['error', __('That web address is too long. Use one under 500 characters.', 'biolinks')],
            'save_failed' => ['error', __('The link could not be saved. Try again.', 'biolinks')],
            'link_removed' => ['success', __('Link removed. The post no longer shows on your page.', 'biolinks')],
        ];

        if (in_array($code, self::FAILURE_NOTICES, true)) {
            $error = BioLinks_DB::get_config('ig_last_error');
            if ($code === 'connect_failed') {
                $key = self::FLASH_ERROR . get_current_user_id();
                $error = (string) get_transient($key);
                delete_transient($key);
            }
            $type = 'error';
            $message = $error !== '' ? $error : __('Instagram could not be reached. Try again in a few minutes.', 'biolinks');
        } elseif (isset($messages[$code])) {
            [$type, $message] = $messages[$code];
        } else {
            return;
        }
        ?>
        <div class="notice notice-<?php echo esc_attr($type); ?> is-dismissible"><p><?php echo esc_html($message); ?></p></div>
        <?php
    }

    private function render_setup(): void
    {
        ?>
        <div class="bl-section">
            <h2><?php esc_html_e('Connect Instagram', 'biolinks'); ?></h2>
            <p><?php esc_html_e('Follow the steps for your Meta app. Apps created since late October 2026 only offer API setup with Unified login.', 'biolinks'); ?></p>
            <details class="bl-ig-route" open>
                <summary><?php esc_html_e('New Meta app: API setup with Unified login', 'biolinks'); ?></summary>
                <ol class="bl-ig-steps">
                    <li><?php esc_html_e('Make sure the Instagram account is a Business or Creator account and belongs to your business portfolio.', 'biolinks'); ?></li>
                    <li><?php esc_html_e('Make sure the Meta app is owned by that portfolio and has the "Manage messaging & content on Instagram" use case. In Meta Business Suite go to Settings > Accounts > Apps > Add > Connect an app ID, and enter the App ID from App settings > Basic in the Meta App Dashboard. Meta then sends the app\'s admins a request: accept the request in the Meta App Dashboard before going on. If "API setup with Unified login" is missing in the next step, the portfolio does not own the app yet.', 'biolinks'); ?></li>
                    <li><?php esc_html_e('In the app, go to Use cases > Manage messaging & content on Instagram > Customize > API setup with Unified login.', 'biolinks'); ?></li>
                    <li><?php
                        echo esc_html(sprintf(
                            /* translators: %s: address of this website */
                            __('Create a configuration and check that its preview says the token never expires. Keep the instagram_basic permission (remove the others if Meta allows it) and enter your website address (%s) as the redirect URL.', 'biolinks'),
                            home_url('/')
                        ));
                    ?></li>
                    <li><?php esc_html_e('Under "Generate access tokens", add the Instagram account as an Instagram Tester, then accept the invite on instagram.com (Settings > Website permissions > Apps and websites > Tester Invites).', 'biolinks'); ?></li>
                    <li><?php esc_html_e('Leave "Require App Secret" turned off, then press Generate token and copy the token.', 'biolinks'); ?></li>
                    <li><?php esc_html_e('Paste the token below and connect.', 'biolinks'); ?></li>
                </ol>
            </details>
            <details class="bl-ig-route">
                <summary><?php esc_html_e('Older Meta app: API setup with Instagram login', 'biolinks'); ?></summary>
                <ol class="bl-ig-steps">
                    <li><?php esc_html_e('Make sure the Instagram account is a Business or Creator account.', 'biolinks'); ?></li>
                    <li><?php esc_html_e('In the Meta App Dashboard, create an app and add the "Instagram API with Instagram Login" product.', 'biolinks'); ?></li>
                    <li><?php esc_html_e('Under "Generate access tokens", add the Instagram account and generate a token.', 'biolinks'); ?></li>
                    <li><?php esc_html_e('Paste the token below and connect.', 'biolinks'); ?></li>
                </ol>
            </details>
            <form method="post">
                <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                <input type="hidden" name="bl_action" value="ig_connect">
                <p>
                    <label for="bl-ig-token"><?php esc_html_e('Access token', 'biolinks'); ?></label><br>
                    <input type="password" id="bl-ig-token" name="ig_token" class="regular-text" autocomplete="off" spellcheck="false" required>
                </p>
                <?php $this->render_account_id_field(''); ?>
                <?php submit_button(__('Connect', 'biolinks'), 'primary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    private function render_account_id_field(string $value): void
    {
        ?>
        <details class="bl-ig-account-id"<?php echo $value !== '' ? ' open' : ''; ?>>
            <summary><?php esc_html_e('Instagram account ID (only if BioLinks asks for it)', 'biolinks'); ?></summary>
            <p>
                <label for="bl-ig-account-id"><?php esc_html_e('Instagram account ID', 'biolinks'); ?></label><br>
                <input type="text" id="bl-ig-account-id" name="ig_account_id"<?php echo $value !== '' ? ' value="' . esc_attr($value) . '"' : ''; ?> class="regular-text" inputmode="numeric" autocomplete="off" spellcheck="false" aria-describedby="bl-ig-account-id-hint">
            </p>
            <p class="description" id="bl-ig-account-id-hint"><?php esc_html_e('Leave this empty unless connecting says the token gives access to no account or to several, or that it cannot list the accounts. Then enter the ID the error lists. If it lists none, try the account ID shown next to the Instagram account under "Generate access tokens" in the Meta App Dashboard.', 'biolinks'); ?></p>
        </details>
        <?php
    }

    private function render_status(bool $show_attention): void
    {
        $username = BioLinks_DB::get_config('ig_username');
        $expires = BioLinks_Sync::token_expiry();
        $last_sync = (int) BioLinks_DB::get_config('ig_last_sync');
        ?>
        <div class="bl-section bl-ig-status">
            <h2><?php
                /* translators: %s: Instagram username */
                echo esc_html(sprintf(__('Connected as @%s', 'biolinks'), $username));
            ?></h2>
            <?php if ($show_attention && BioLinks_Sync::token_needs_attention()): ?>
                <div class="notice notice-warning inline"><p><?php echo esc_html($this->attention_message()); ?></p></div>
            <?php endif; ?>
            <p>
                <?php
                if ($expires === null) {
                    esc_html_e('Access token never expires.', 'biolinks');
                } elseif ($expires > 0) {
                    /* translators: %s: date the Instagram access token expires */
                    echo esc_html(sprintf(__('Access token expires on %s.', 'biolinks'), $this->format_date($expires)));
                } else {
                    esc_html_e('Access token expiry unknown: Meta did not say when it expires. If Instagram rejects it, generate a new token.', 'biolinks');
                }
                ?>
                <?php if ($last_sync > 0): ?>
                    <?php
                    /* translators: %s: time since the last sync, for example "2 hours" */
                    echo esc_html(sprintf(__('Last sync: %s ago.', 'biolinks'), human_time_diff($last_sync)));
                    ?>
                <?php else: ?>
                    <?php esc_html_e('Not synced yet.', 'biolinks'); ?>
                <?php endif; ?>
            </p>
            <div class="bl-ig-actions">
                <form method="post">
                    <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                    <input type="hidden" name="bl_action" value="ig_sync">
                    <button type="submit" class="button button-primary"><?php esc_html_e('Sync now', 'biolinks'); ?></button>
                </form>
                <form method="post">
                    <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                    <input type="hidden" name="bl_action" value="ig_disconnect">
                    <button type="submit" class="button" onclick="return confirm('<?php echo esc_js(__('Disconnect Instagram? Stored posts and their links are kept.', 'biolinks')); ?>');"><?php esc_html_e('Disconnect', 'biolinks'); ?></button>
                </form>
            </div>
            <form method="post" class="bl-ig-replace">
                <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                <input type="hidden" name="bl_action" value="ig_connect">
                <p>
                    <label for="bl-ig-token"><?php esc_html_e('Replace access token', 'biolinks'); ?></label><br>
                    <input type="password" id="bl-ig-token" name="ig_token" class="regular-text" autocomplete="off" spellcheck="false" required>
                    <button type="submit" class="button"><?php esc_html_e('Replace token', 'biolinks'); ?></button>
                </p>
                <p class="description"><?php esc_html_e('If Instagram rejects the current token or it is about to expire, generate a new one in the Meta App Dashboard and paste it here. Posts and links are kept.', 'biolinks'); ?></p>
                <?php
                // Meta may leave an account out of the token's list; the ID used last time keeps a replacement working.
                $this->render_account_id_field(
                    BioLinks_Sync::token_kind() === BioLinks_Instagram::KIND_UNIFIED ? BioLinks_DB::get_config('ig_account_id') : ''
                );
                ?>
            </form>
        </div>
        <?php
    }

    private function render_edit_panel(object $media): void
    {
        $linked = (int) $media->link_id > 0;
        $caption = wp_html_excerpt((string) $media->caption, 200, '...');
        ?>
        <div class="bl-section bl-ig-edit">
            <div class="bl-ig-edit-preview">
                <?php $this->render_image($media); ?>
            </div>
            <div class="bl-ig-edit-body">
                <h2><?php echo $linked ? esc_html__('Edit post link', 'biolinks') : esc_html__('Link this post', 'biolinks'); ?></h2>
                <?php if ($this->instagram_sent_no_image($media)): ?>
                    <div class="notice notice-warning inline"><p><?php echo esc_html($this->no_image_advice()); ?></p></div>
                <?php endif; ?>
                <?php if ($caption !== ''): ?>
                    <p class="bl-ig-caption"><?php echo esc_html($caption); ?></p>
                <?php endif; ?>
                <?php if ((string) $media->permalink !== ''): ?>
                    <p><a href="<?php echo esc_url((string) $media->permalink); ?>" target="_blank" rel="noopener"><?php esc_html_e('View on Instagram', 'biolinks'); ?></a></p>
                <?php endif; ?>
                <form method="post">
                    <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                    <input type="hidden" name="bl_action" value="ig_save_link">
                    <input type="hidden" name="media_id" value="<?php echo (int) $media->id; ?>">
                    <p>
                        <label for="bl-ig-url"><?php esc_html_e('Link URL', 'biolinks'); ?></label><br>
                        <input type="url" id="bl-ig-url" name="link_url" class="regular-text" value="<?php echo esc_attr((string) ($media->link_url ?? '')); ?>" placeholder="https://" required>
                    </p>
                    <p>
                        <label for="bl-ig-label"><?php esc_html_e('Label (optional)', 'biolinks'); ?></label><br>
                        <input type="text" id="bl-ig-label" name="label" class="regular-text" maxlength="80" value="<?php echo esc_attr((string) $media->label); ?>" placeholder="<?php esc_attr_e('Check coverage', 'biolinks'); ?>" aria-describedby="bl-ig-label-hint">
                    </p>
                    <p class="description" id="bl-ig-label-hint"><?php esc_html_e('Keep it short: about 15 characters fit on a tile on a phone.', 'biolinks'); ?></p>
                    <button type="submit" class="button button-primary"><?php esc_html_e('Save link', 'biolinks'); ?></button>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=biolinks&tab=instagram')); ?>" class="button"><?php esc_html_e('Cancel', 'biolinks'); ?></a>
                </form>
                <?php if ($linked): ?>
                    <form method="post" class="bl-ig-remove">
                        <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                        <input type="hidden" name="bl_action" value="ig_remove_link">
                        <input type="hidden" name="media_id" value="<?php echo (int) $media->id; ?>">
                        <button type="submit" class="button button-link-delete" onclick="return confirm('<?php echo esc_js(__('Remove this link? The post leaves your page and its click history is deleted.', 'biolinks')); ?>');"><?php esc_html_e('Remove link', 'biolinks'); ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private function render_grid(array $media_list, int $edit_id): void
    {
        ?>
        <div class="bl-section">
            <h2><?php esc_html_e('Instagram posts', 'biolinks'); ?></h2>
            <?php if ($media_list === []): ?>
                <p><?php esc_html_e('No posts yet. Connect Instagram and sync to see your posts here.', 'biolinks'); ?></p>
            <?php else: ?>
                <p class="description"><?php esc_html_e('Click a post to attach a link. Only linked posts show on your page.', 'biolinks'); ?></p>
                <div class="bl-ig-grid">
                    <?php foreach ($media_list as $media): ?>
                        <a class="bl-ig-tile<?php echo (int) $media->id === $edit_id ? ' bl-ig-tile-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=biolinks&tab=instagram&ig_edit=' . (int) $media->id)); ?>">
                            <?php $this->render_image($media); ?>
                            <span class="bl-ig-badges">
                                <?php if ((int) $media->link_id > 0): ?>
                                    <span class="bl-badge bl-badge-linked"><?php
                                        $clicks = (int) $media->click_count;
                                        /* translators: %s: number of clicks on the post link */
                                        echo esc_html(sprintf(_n('Linked, %s click', 'Linked, %s clicks', $clicks, 'biolinks'), number_format_i18n($clicks)));
                                    ?></span>
                                    <?php if ($this->instagram_sent_no_image($media)): ?>
                                        <span class="bl-badge bl-badge-hidden"><?php esc_html_e('Not on your page: no image from Instagram', 'biolinks'); ?></span>
                                    <?php elseif (!$this->has_image($media)): ?>
                                        <span class="bl-badge bl-badge-hidden"><?php esc_html_e('Not on your page: image missing', 'biolinks'); ?></span>
                                    <?php endif; ?>
                                <?php elseif ($this->instagram_sent_no_image($media)): ?>
                                    <span class="bl-badge bl-badge-ended"><?php esc_html_e('No image from Instagram', 'biolinks'); ?></span>
                                <?php endif; ?>
                                <?php if ((int) $media->on_instagram === 0): ?>
                                    <span class="bl-badge bl-badge-ended"><?php esc_html_e('Not on Instagram any more', 'biolinks'); ?></span>
                                <?php endif; ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_image(object $media): void
    {
        $src = (int) $media->attachment_id > 0 ? wp_get_attachment_image_url((int) $media->attachment_id, 'medium') : false;
        if (!$src) {
            echo '<span class="bl-ig-placeholder"></span>';
            return;
        }
        $alt = wp_html_excerpt(trim((string) strtok((string) $media->caption, "\n")), 100, '...');
        printf('<img src="%s" alt="%s" loading="lazy">', esc_url($src), esc_attr($alt));
    }
}
