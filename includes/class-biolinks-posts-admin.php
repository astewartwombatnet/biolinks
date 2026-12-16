<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class BioLinks_Posts_Admin
{
    private const FAILURE_NOTICES = ['connect_failed', 'sync_failed'];

    private BioLinks_Sync $sync;

    public function __construct(?BioLinks_Sync $sync = null)
    {
        $this->sync = $sync ?? new BioLinks_Sync();
        add_action('load-toplevel_page_biolinks', [$this, 'handle_request']);
        add_action('admin_notices', [$this, 'render_health_notice']);
    }

    public function process_action(string $action, array $post): string
    {
        switch ($action) {
            case 'ig_connect':
                try {
                    $this->sync->connect(sanitize_text_field((string) ($post['ig_token'] ?? '')));
                } catch (BioLinks_Instagram_Exception) {
                    return 'connect_failed';
                }
                return 'connected';

            case 'ig_disconnect':
                $this->sync->disconnect();
                return 'disconnected';

            case 'ig_sync':
                try {
                    $this->sync->run();
                } catch (BioLinks_Instagram_Exception) {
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
        $label = mb_substr(sanitize_text_field((string) ($post['label'] ?? '')), 0, 80);

        if (BioLinks_DB::attach_link_to_ig_media($media_id, $url, $label) === 0) {
            return '';
        }

        $media = BioLinks_DB::get_ig_media($media_id);
        if ($this->has_image($media)) {
            return 'link_saved';
        }
        if ((string) $media->image_url !== '' && $this->sync->import_image($media) > 0) {
            return 'link_saved';
        }
        return 'image_pending';
    }

    private function has_image(object $media): bool
    {
        return (int) $media->attachment_id > 0 && get_post_type((int) $media->attachment_id) === 'attachment';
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
        if ($code === 'invalid_url') {
            $url .= '&ig_edit=' . absint($post['media_id'] ?? 0);
        }
        wp_safe_redirect(admin_url($url));
        exit;
    }

    public function render_health_notice(): void
    {
        if (!current_user_can('manage_options') || !BioLinks_Sync::token_needs_attention()) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if ($page === 'biolinks' && $tab === 'instagram') {
            return;
        }
        ?>
        <div class="notice notice-warning">
            <p>
                <strong><?php esc_html_e('BioLinks Instagram:', 'biolinks'); ?></strong>
                <?php echo esc_html($this->attention_message()); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=biolinks&tab=instagram')); ?>"><?php esc_html_e('Open the Instagram tab', 'biolinks'); ?></a>
            </p>
        </div>
        <?php
    }

    private function attention_message(): string
    {
        $error = BioLinks_DB::get_config('ig_last_error');
        if ($error !== '') {
            return $error;
        }
        return sprintf(
            /* translators: %s: date the Instagram access token expires */
            __('The Instagram connection expires on %s.', 'biolinks'),
            $this->format_date((int) BioLinks_DB::get_config('ig_token_expires'))
        );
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

        $this->render_notice($notice);

        if (BioLinks_DB::get_config('ig_token') === '') {
            $this->render_setup();
        } else {
            $this->render_status(!in_array($notice, self::FAILURE_NOTICES, true));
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
            'image_pending' => ['warning', __('Link saved. The post image is not in the media library yet, so the post stays off your page until a sync imports it.', 'biolinks')],
            'invalid_url' => ['error', __('Enter a full web address starting with http:// or https://.', 'biolinks')],
            'link_removed' => ['success', __('Link removed. The post no longer shows on your page.', 'biolinks')],
        ];

        if (in_array($code, self::FAILURE_NOTICES, true)) {
            $error = BioLinks_DB::get_config('ig_last_error');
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
            <ol class="bl-ig-steps">
                <li><?php esc_html_e('Make sure the Instagram account is a Business or Creator account.', 'biolinks'); ?></li>
                <li><?php esc_html_e('In the Meta App Dashboard, create an app and add the "Instagram API with Instagram Login" product.', 'biolinks'); ?></li>
                <li><?php esc_html_e('Under "Generate access tokens", add the Instagram account and generate a token.', 'biolinks'); ?></li>
                <li><?php esc_html_e('Paste the token below and connect.', 'biolinks'); ?></li>
            </ol>
            <form method="post">
                <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                <input type="hidden" name="bl_action" value="ig_connect">
                <p>
                    <label for="bl-ig-token"><?php esc_html_e('Access token', 'biolinks'); ?></label><br>
                    <input type="password" id="bl-ig-token" name="ig_token" class="regular-text" autocomplete="off" spellcheck="false" required>
                </p>
                <?php submit_button(__('Connect', 'biolinks'), 'primary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    private function render_status(bool $show_attention): void
    {
        $username = BioLinks_DB::get_config('ig_username');
        $expires = (int) BioLinks_DB::get_config('ig_token_expires');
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
                /* translators: %s: date the Instagram access token expires */
                echo esc_html(sprintf(__('Access token expires on %s.', 'biolinks'), $this->format_date($expires)));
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
                        <input type="text" id="bl-ig-label" name="label" class="regular-text" maxlength="80" value="<?php echo esc_attr((string) $media->label); ?>" placeholder="<?php esc_attr_e('Check coverage', 'biolinks'); ?>">
                    </p>
                    <button type="submit" class="button button-primary"><?php esc_html_e('Save link', 'biolinks'); ?></button>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=biolinks&tab=instagram')); ?>" class="button"><?php esc_html_e('Cancel', 'biolinks'); ?></a>
                </form>
                <?php if ($linked): ?>
                    <form method="post" class="bl-ig-remove">
                        <?php wp_nonce_field('biolinks_ig', 'bl_ig_nonce'); ?>
                        <input type="hidden" name="bl_action" value="ig_remove_link">
                        <input type="hidden" name="media_id" value="<?php echo (int) $media->id; ?>">
                        <button type="submit" class="button button-link-delete" onclick="return confirm('<?php echo esc_js(__('Remove this link? The post leaves your page.', 'biolinks')); ?>');"><?php esc_html_e('Remove link', 'biolinks'); ?></button>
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
        if (!$src && (string) $media->image_url !== '') {
            $src = (string) $media->image_url;
        }
        if (!$src) {
            echo '<span class="bl-ig-placeholder"></span>';
            return;
        }
        $alt = wp_html_excerpt(trim((string) strtok((string) $media->caption, "\n")), 100, '...');
        printf('<img src="%s" alt="%s" loading="lazy">', esc_url($src), esc_attr($alt));
    }
}
