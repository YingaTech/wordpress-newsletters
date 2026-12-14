<?php
/**
 * The Newsletters menu and its "Add newsletter" screen: one form that does what used to be several steps in
 * the post editor (upload the file, label its buttons, add the date tag, pick a photo).
 */

defined('ABSPATH') || exit;

add_action('admin_menu', function () {
    add_menu_page(__('Newsletters', 'yinga-newsletters'), __('Newsletters', 'yinga-newsletters'), 'publish_posts', 'ynl-add', 'ynl_add_screen', 'dashicons-media-document', 5);
    add_submenu_page('ynl-add', __('Add newsletter', 'yinga-newsletters'), __('Add newsletter', 'yinga-newsletters'), 'publish_posts', 'ynl-add', 'ynl_add_screen');
    add_submenu_page('ynl-add', __('All newsletters', 'yinga-newsletters'), __('All newsletters', 'yinga-newsletters'), 'edit_posts', 'edit.php?category_name=newsletters');
    add_submenu_page('ynl-add', __('Newsletter settings', 'yinga-newsletters'), __('Settings', 'yinga-newsletters'), 'manage_options', 'ynl-settings', 'ynl_settings_screen');
    add_submenu_page('ynl-add', __('Tidy up old newsletters', 'yinga-newsletters'), __('Tidy up old ones', 'yinga-newsletters'), 'manage_options', 'ynl-migrate', 'ynl_migrate_screen');
});

// "Edit newsletter" on the posts list opens the form rather than the block editor.
add_filter('post_row_actions', function (array $actions, WP_Post $post) {
    if (ynl_is_newsletter($post) && current_user_can('edit_post', $post->ID)) {
        $actions = ['ynl_edit' => sprintf('<a href="%s">%s</a>', esc_url(admin_url('admin.php?page=ynl-add&post=' . $post->ID)), esc_html__('Edit newsletter', 'yinga-newsletters'))] + $actions;
    }

    return $actions;
}, 10, 2);

/** What the form starts with: the suggested title, season and photos for a date. */
function ynl_suggest(DateTimeImmutable $d, int $editing = 0): array
{
    $name = ynl_sunday_name($d);
    $photo = ynl_season_photo($d);
    $dupe = ynl_existing($d, $editing);

    return [
        // Already a newsletter for this Sunday (e.g. just published): offer to edit it rather than add it twice.
        'existing' => $dupe ? ['title' => $dupe->post_title, 'url' => admin_url('admin.php?page=ynl-add&post=' . $dupe->ID)] : null,
        'name' => $name,
        'title' => ynl_title($name),
        'season' => YNL_SEASONS[ynl_season($d)] ?? '',
        'photo' => $photo,
        'photo_url' => $photo ? (string) wp_get_attachment_image_url($photo, 'medium') : '',
    ];
}

/** A newsletter (published, scheduled or draft) already made for this Sunday, other than the one being edited. */
function ynl_existing(DateTimeImmutable $d, int $exclude = 0): ?WP_Post
{
    $q = new WP_Query([
        'post_type' => 'post',
        'post_status' => ['publish', 'future', 'draft', 'pending', 'private'],
        'posts_per_page' => 1,
        'post__not_in' => $exclude ? [$exclude] : [],
        'meta_query' => [['key' => YNL_META_DATE, 'value' => $d->format('Y-m-d')]],
        'no_found_rows' => true,
    ]);

    return $q->posts[0] ?? null;
}

add_action('wp_ajax_ynl_suggest', function () {
    check_ajax_referer('ynl_add');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_GET['date'] ?? ''), wp_timezone());
    $d ? wp_send_json_success(ynl_suggest($d, absint($_GET['post'] ?? 0))) : wp_send_json_error();
});

function ynl_add_screen(): void
{
    $s = ynl_settings();
    $post = isset($_GET['post']) ? get_post(absint($_GET['post'])) : null;
    $editing = $post && ynl_is_newsletter($post) && current_user_can('edit_post', $post->ID);
    $date = $editing ? ynl_date($post) : ynl_next_sunday();
    $sug = ynl_suggest($date, $editing ? $post->ID : 0);
    $files = $editing ? ynl_files($post) : [];
    $last = ynl_last_photo($editing ? $post->ID : 0);
    $current = $editing ? (int) get_post_thumbnail_id($post) : 0;

    wp_enqueue_media();
    [$js, $ver] = ynl_asset('assets/admin.js');
    wp_enqueue_script('ynl-admin', $js, ['jquery'], $ver, true);
    wp_localize_script('ynl-admin', 'ynlAdmin', ['ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ynl_add'), 'noPhoto' => __('None set yet, so last week\'s is used. Add some in Settings.', 'yinga-newsletters')]);
    [$css, $cver] = ynl_asset('assets/admin.css');
    wp_enqueue_style('ynl-admin', $css, [], $cver);
    $accept = '.pdf' . (ynl_can_convert() ? ',.' . implode(',.', YNL_CONVERTIBLE) : '');
    ?>
    <div class="wrap ynl-admin">
        <h1><?php echo $editing ? esc_html__('Edit newsletter', 'yinga-newsletters') : esc_html__('Add newsletter', 'yinga-newsletters'); ?></h1>
        <?php ynl_admin_notices(); ?>
        <form class="ynl-box" method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="ynl_save">
            <input type="hidden" name="post_id" value="<?php echo esc_attr($editing ? (string) $post->ID : '0'); ?>">
            <?php wp_nonce_field('ynl_add'); ?>
            <div class="ynl-row">
                <div class="ynl-f"><label for="ynl-date"><?php esc_html_e('Weekend of', 'yinga-newsletters'); ?></label>
                    <input type="date" id="ynl-date" name="date" required value="<?php echo esc_attr($date->format('Y-m-d')); ?>">
                    <p class="ynl-hint"><?php esc_html_e('The Sunday. It starts on the coming one.', 'yinga-newsletters'); ?></p></div>
                <div class="ynl-f ynl-grow"><label for="ynl-title"><?php esc_html_e('Title', 'yinga-newsletters'); ?> <span class="ynl-sug" <?php echo $editing ? 'hidden' : ''; ?>><?php esc_html_e('Suggested from the date', 'yinga-newsletters'); ?></span></label>
                    <input type="text" id="ynl-title" name="title" required value="<?php echo esc_attr($editing ? $post->post_title : $sug['title']); ?>" data-edited="<?php echo $editing ? '1' : ''; ?>">
                    <p class="ynl-hint"><?php esc_html_e('Change it for a special feast.', 'yinga-newsletters'); ?></p></div>
            </div>
            <div class="notice notice-warning inline ynl-dupe" <?php echo $sug['existing'] ? '' : 'hidden'; ?>><p>
                <?php esc_html_e('There\'s already a newsletter for this Sunday:', 'yinga-newsletters'); ?>
                <a class="ynl-dupe-link" href="<?php echo esc_url($sug['existing']['url'] ?? '#'); ?>"><?php echo esc_html($sug['existing']['title'] ?? ''); ?></a>.
                <?php esc_html_e('Edit that one instead, or check the date.', 'yinga-newsletters'); ?></p></div>

            <?php foreach ($s['slots'] as $i => $label) : $have = $files[$i] ?? null; ?>
            <div class="ynl-f"><label><?php echo esc_html(count($s['slots']) > 1 ? $label : __('Newsletter', 'yinga-newsletters')); ?></label>
                <label class="ynl-drop">
                    <input type="file" name="ynl_file[<?php echo esc_attr((string) $i); ?>]" accept="<?php echo esc_attr($accept); ?>" <?php echo $have ? '' : 'required'; ?>>
                    <span class="ynl-ic">PDF</span>
                    <span><b class="ynl-fname"><?php echo $have ? esc_html(basename((string) get_attached_file($have['id']))) : esc_html__('Choose the file, or drop it here', 'yinga-newsletters'); ?></b>
                    <span class="ynl-hint"><?php echo ynl_can_convert()
                        ? esc_html__('PDF or Word. Word files are turned into a PDF automatically.', 'yinga-newsletters')
                        : esc_html__('PDF only on this server.', 'yinga-newsletters');
                    echo $have ? ' ' . esc_html__('Leave it to keep the current file.', 'yinga-newsletters') : ''; ?></span></span>
                </label>
                <input type="hidden" name="ynl_keep[<?php echo esc_attr((string) $i); ?>]" value="<?php echo esc_attr($have ? (string) $have['id'] : ''); ?>">
            </div>
            <?php endforeach; ?>

            <div class="ynl-f"><label><?php esc_html_e('Photo', 'yinga-newsletters'); ?></label>
                <div class="ynl-photos">
                    <label class="ynl-ph ynl-season"><input type="radio" name="photo_choice" value="season" <?php checked(! $editing); ?>>
                        <span class="ynl-img"><?php if ($sug['photo_url']) : ?><img src="<?php echo esc_url($sug['photo_url']); ?>" alt=""><?php else : ?><span class="ynl-none"><?php esc_html_e('None set yet, so last week\'s is used. Add some in Settings.', 'yinga-newsletters'); ?></span><?php endif; ?></span>
                        <span><b class="ynl-season-name"><?php echo esc_html($sug['season']); ?></b> <?php esc_html_e('(automatic)', 'yinga-newsletters'); ?></span>
                        <input type="hidden" name="season_photo" value="<?php echo esc_attr((string) $sug['photo']); ?>"></label>
                    <?php if ($editing && $current) : ?>
                    <label class="ynl-ph"><input type="radio" name="photo_choice" value="current" checked>
                        <span class="ynl-img"><?php echo wp_get_attachment_image($current, 'medium'); ?></span><span><?php esc_html_e('Keep this one', 'yinga-newsletters'); ?></span></label>
                    <?php elseif ($last) : ?>
                    <label class="ynl-ph"><input type="radio" name="photo_choice" value="last">
                        <span class="ynl-img"><?php echo wp_get_attachment_image($last, 'medium'); ?></span><span><?php esc_html_e('Same as last week', 'yinga-newsletters'); ?></span></label>
                    <?php endif; ?>
                    <label class="ynl-ph ynl-pick"><input type="radio" name="photo_choice" value="custom">
                        <span class="ynl-img"></span><span class="ynl-pick-text"><?php esc_html_e('Choose a different photo…', 'yinga-newsletters'); ?></span>
                        <input type="hidden" name="custom_photo" value=""></label>
                </div>
                <input type="hidden" name="current_photo" value="<?php echo esc_attr((string) $current); ?>">
                <input type="hidden" name="last_photo" value="<?php echo esc_attr((string) $last); ?>">
            </div>

            <div class="ynl-btns">
                <?php if ($editing) : ?>
                    <button class="button button-primary button-large" name="when" value="<?php echo $post->post_status === 'publish' ? 'now' : esc_attr($post->post_status === 'future' ? 'saturday' : 'draft'); ?>"><?php esc_html_e('Save changes', 'yinga-newsletters'); ?></button>
                    <a class="button button-large" href="<?php echo esc_url(get_permalink($post)); ?>" target="_blank"><?php esc_html_e('View', 'yinga-newsletters'); ?></a>
                <?php else : ?>
                    <button class="button button-primary button-large" name="when" value="now"><?php esc_html_e('Publish newsletter', 'yinga-newsletters'); ?></button>
                    <button class="button button-large" name="when" value="saturday"><?php printf(esc_html__('Schedule for Saturday %s', 'yinga-newsletters'), esc_html(date_i18n(get_option('time_format'), strtotime($s['schedule_time'])))); ?></button>
                    <button class="button button-large button-link" name="when" value="draft"><?php esc_html_e('Save as draft', 'yinga-newsletters'); ?></button>
                <?php endif; ?>
                <span class="ynl-working" hidden><span class="spinner is-active"></span> <?php esc_html_e('Uploading… Word files take a few seconds to convert.', 'yinga-newsletters'); ?></span>
            </div>
        </form>
    </div>
    <?php
}

function ynl_admin_notices(): void
{
    $n = get_transient('ynl_notice_' . get_current_user_id());
    if (! $n) {
        return;
    }
    delete_transient('ynl_notice_' . get_current_user_id());
    printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($n['type']), wp_kses($n['html'], ['a' => ['href' => [], 'target' => []], 'b' => [], 'br' => []]));
}

function ynl_notice(string $type, string $html): void
{
    set_transient('ynl_notice_' . get_current_user_id(), ['type' => $type, 'html' => $html], 120);
}

add_action('admin_post_ynl_save', function () {
    check_admin_referer('ynl_add');
    $post_id = absint($_POST['post_id'] ?? 0);
    if (! current_user_can($post_id ? 'edit_post' : 'publish_posts', $post_id ?: null)) {
        wp_die(esc_html__('Sorry, you are not allowed to do that.', 'yinga-newsletters'), 403);
    }
    $back = admin_url('admin.php?page=ynl-add' . ($post_id ? '&post=' . $post_id : ''));
    $fail = function (string $msg) use ($back) {
        ynl_notice('error', esc_html($msg));
        wp_safe_redirect($back);
        exit;
    };

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_POST['date'] ?? ''), wp_timezone());
    $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
    if (! $date || $title === '') {
        $fail(__('Please give the newsletter a date and a title.', 'yinga-newsletters'));
    }

    $files = [];
    foreach (ynl_settings()['slots'] as $i => $label) {
        $up = [
            'name' => $_FILES['ynl_file']['name'][$i] ?? '',
            'tmp_name' => $_FILES['ynl_file']['tmp_name'][$i] ?? '',
            'error' => $_FILES['ynl_file']['error'][$i] ?? UPLOAD_ERR_NO_FILE,
        ];
        if ($up['error'] === UPLOAD_ERR_NO_FILE) {
            $keep = absint($_POST['ynl_keep'][$i] ?? 0);
            if (! $keep) {
                $fail(sprintf(__('Please choose the file for %s.', 'yinga-newsletters'), $label));
            }
            $files[] = ['label' => $label, 'id' => $keep];
            continue;
        }
        if ($up['error'] !== UPLOAD_ERR_OK || ! is_uploaded_file($up['tmp_name'])) {
            $fail(sprintf(__('%s didn\'t upload. It may be too big.', 'yinga-newsletters'), $up['name'] ?: $label));
        }
        $id = ynl_import_file($up, $label, $date, $title);
        if (is_wp_error($id)) {
            $fail($id->get_error_message());
        }
        $files[] = ['label' => $label, 'id' => $id];
    }

    $choice = sanitize_key($_POST['photo_choice'] ?? 'season');
    $photo = absint(match ($choice) {
        'custom' => $_POST['custom_photo'] ?? 0,
        'current' => $_POST['current_photo'] ?? 0,
        'last' => $_POST['last_photo'] ?? 0,
        // No photos set for the season yet: keep last week's rather than leave the newsletter without one.
        default => ynl_season_photo($date) ?: ynl_last_photo($post_id),
    });

    $when = in_array($_POST['when'] ?? '', ['now', 'saturday', 'draft'], true) ? $_POST['when'] : 'now';
    $id = ynl_save_newsletter(['post_id' => $post_id, 'date' => $date, 'title' => $title, 'files' => $files, 'photo' => $photo, 'when' => $when]);
    if (is_wp_error($id)) {
        $fail($id->get_error_message());
    }

    $status = get_post_status($id);
    $msg = match ($status) {
        'future' => sprintf(__('<b>%1$s</b> will go live on %2$s.', 'yinga-newsletters'), esc_html($title), esc_html(get_the_date('l j F, g:ia', $id))),
        'draft' => sprintf(__('<b>%s</b> is saved as a draft.', 'yinga-newsletters'), esc_html($title)),
        default => sprintf(__('<b>%s</b> is on the website.', 'yinga-newsletters'), esc_html($title)),
    };
    $msg .= sprintf(' <a href="%s" target="_blank">%s</a>', esc_url($status === 'publish' ? get_permalink($id) : get_preview_post_link($id)), esc_html__('View it', 'yinga-newsletters'));
    ynl_notice('success', $msg);
    wp_safe_redirect(admin_url('admin.php?page=ynl-add' . ($post_id ? '&post=' . $post_id : '')));
    exit;
});
