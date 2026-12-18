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
        'existing' => $dupe ? [
            'title' => $dupe->post_title,
            'date' => ynl_date_label($d),
            'url' => admin_url('admin.php?page=ynl-add&post=' . $dupe->ID),
        ] : null,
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

/** Match older newsletters by parish name, including weeks with missing files. */
function ynl_admin_slots($post): array
{
    $files = $post ? ynl_files($post) : [];
    $slots = [];
    foreach (ynl_settings()['slots'] as $label) {
        $i = array_search($label, array_column($files, 'label'), true);
        $slots[] = ['label' => $label, 'id' => $i === false ? 0 : $files[$i]['id']];
        if ($i !== false) {
            array_splice($files, $i, 1);
        }
    }

    return array_merge($slots, $files);
}

function ynl_file_input(string $name, string $accept, int $id = 0, bool $required = false): void
{
    ?>
    <label class="ynl-drop">
        <input type="file" name="<?php echo esc_attr($name); ?>" accept="<?php echo esc_attr($accept); ?>" <?php echo $required ? 'required' : ''; ?>>
        <span class="ynl-ic">PDF</span>
        <span><b class="ynl-fname"><?php echo $id ? esc_html(wp_basename((string) get_attached_file($id))) : esc_html__('Choose the file, or drop it here', 'yinga-newsletters'); ?></b>
        <span class="ynl-hint"><?php echo ynl_can_convert()
            ? esc_html__('PDF or Word. Word files are turned into a PDF automatically.', 'yinga-newsletters')
            : esc_html__('PDF only on this server.', 'yinga-newsletters'); ?></span></span>
    </label>
    <?php
}

function ynl_extra_field(string $index, string $accept, array $file = []): void
{
    $base = "ynl_extra[$index]";
    $id = $file['id'] ?? 0;
    ?>
    <div class="ynl-f ynl-extra">
        <label for="ynl-extra-<?php echo esc_attr($index); ?>"><?php esc_html_e('Tab name', 'yinga-newsletters'); ?></label>
        <input id="ynl-extra-<?php echo esc_attr($index); ?>" type="text" name="<?php echo esc_attr($base . '[label]'); ?>" value="<?php echo esc_attr($file['label'] ?? ''); ?>" required>
        <input type="hidden" class="ynl-extra-id" name="<?php echo esc_attr($base . '[id]'); ?>" value="<?php echo esc_attr((string) $id); ?>">
        <?php ynl_file_input("ynl_extra_file[$index]", $accept, $id); ?>
        <?php if (current_user_can('upload_files')) : ?>
            <button class="button ynl-extra-media" type="button"><?php esc_html_e('Choose PDF from Media Library', 'yinga-newsletters'); ?></button>
        <?php endif; ?>
        <button class="button-link-delete ynl-extra-remove" type="button"><?php esc_html_e('Remove extra file', 'yinga-newsletters'); ?></button>
    </div>
    <?php
}

function ynl_add_screen(): void
{
    $s = ynl_settings();
    $post = isset($_GET['post']) ? get_post(absint($_GET['post'])) : null;
    $editing = $post && ynl_is_newsletter($post) && current_user_can('edit_post', $post->ID);
    $date = $editing ? ynl_date($post) : ynl_next_sunday();
    $sug = ynl_suggest($date, $editing ? $post->ID : 0);
    $slots = ynl_admin_slots($editing ? $post : null);
    $allow_missing = count($s['slots']) > 1;
    $extras = $editing ? ynl_files($post, YNL_META_EXTRAS) : [];
    $last = ynl_last_photo($editing ? $post->ID : 0);
    $current = $editing ? (int) get_post_thumbnail_id($post) : 0;

    wp_enqueue_media();
    [$js, $ver] = ynl_asset('assets/admin.js');
    wp_enqueue_script('ynl-admin', $js, ['jquery'], $ver, true);
    wp_localize_script('ynl-admin', 'ynlAdmin', [
        'ajax' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('ynl_add'),
        'noPhoto' => __('None set yet, so last week\'s is used. Add some in Settings.', 'yinga-newsletters'),
        'choosePdf' => __('Choose a PDF', 'yinga-newsletters'),
        'usePdf' => __('Use this PDF', 'yinga-newsletters'),
        'needFile' => __('Upload a file or choose a PDF from the Media Library.', 'yinga-newsletters'),
    ]);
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
                <?php printf(esc_html__('A newsletter already exists for %s.', 'yinga-newsletters'), '<strong class="ynl-dupe-date">' . esc_html($sug['existing']['date'] ?? '') . '</strong>'); ?>
                <a class="ynl-dupe-link" href="<?php echo esc_url($sug['existing']['url'] ?? '#'); ?>"><?php esc_html_e('Edit that newsletter', 'yinga-newsletters'); ?></a>
            </p></div>

            <?php if ($allow_missing) : ?>
            <p><?php esc_html_e('You can publish with the files you have and add the rest later.', 'yinga-newsletters'); ?></p>
            <?php endif; ?>
            <?php foreach ($slots as $i => $slot) : ?>
            <div class="ynl-f"><label><?php echo esc_html(count($slots) > 1 ? $slot['label'] : __('Newsletter', 'yinga-newsletters')); ?></label>
                <?php ynl_file_input("ynl_file[$i]", $accept, $slot['id'], ! $allow_missing && ! $editing); ?>
            </div>
            <?php endforeach; ?>

            <fieldset class="ynl-f ynl-extras">
                <legend><?php esc_html_e('Also this week', 'yinga-newsletters'); ?></legend>
                <div class="ynl-extra-list">
                    <?php foreach ($extras as $i => $file) { ynl_extra_field((string) $i, $accept, $file); } ?>
                </div>
                <?php if (current_user_can('upload_files')) : ?>
                    <button class="button ynl-extra-add" type="button"><?php esc_html_e('Add extra file', 'yinga-newsletters'); ?></button>
                    <template id="ynl-extra-template"><?php ynl_extra_field('__INDEX__', $accept); ?></template>
                <?php endif; ?>
            </fieldset>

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
            <input type="hidden" name="ynl_extras_present" value="1">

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

/** Returns the new attachment ID, or zero when the file field was empty. */
function ynl_admin_upload(string $field, int $index, string $label, DateTimeImmutable $date, string $title): int|WP_Error
{
    $error = $_FILES[$field]['error'][$index] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return 0;
    }
    $name = $_FILES[$field]['name'][$index] ?? '';
    $tmp = $_FILES[$field]['tmp_name'][$index] ?? '';
    if (! current_user_can('upload_files') || $error !== UPLOAD_ERR_OK || ! is_string($tmp) || ! is_uploaded_file($tmp)) {
        return new WP_Error('ynl_upload', sprintf(__('Could not upload the file for %s.', 'yinga-newsletters'), $label));
    }

    return ynl_import_file(['name' => $name, 'tmp_name' => $tmp], $label, $date, $title);
}

add_action('admin_post_ynl_save', function () {
    check_admin_referer('ynl_add');
    $post_id = absint($_POST['post_id'] ?? 0);
    if ($post_id ? (! ynl_is_newsletter($post_id) || ! current_user_can('edit_post', $post_id)) : ! current_user_can('publish_posts')) {
        wp_die(esc_html__('Sorry, you are not allowed to do that.', 'yinga-newsletters'), 403);
    }
    $back = admin_url('admin.php?page=ynl-add' . ($post_id ? '&post=' . $post_id : ''));
    $imported = [];
    $fail = function (string $msg) use ($back, &$imported) {
        foreach ($imported as $id) {
            wp_delete_attachment($id, true);
        }
        ynl_notice('error', esc_html($msg));
        wp_safe_redirect($back);
        exit;
    };

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_POST['date'] ?? ''), wp_timezone());
    $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
    if (! $date || $title === '') {
        $fail(__('Please give the newsletter a date and a title.', 'yinga-newsletters'));
    }

    $upload = function (string $field, int $i, string $label) use ($date, $title, $fail, &$imported): int {
        $id = ynl_admin_upload($field, $i, $label, $date, $title);
        if (is_wp_error($id)) {
            $fail($id->get_error_message());
        }
        if ($id) {
            $imported[] = $id;
        }

        return $id;
    };

    $allow_missing = count(ynl_settings()['slots']) > 1;
    $files = [];
    foreach (ynl_admin_slots($post_id ?: null) as $i => $slot) {
        $id = $upload('ynl_file', $i, $slot['label']) ?: $slot['id'];
        if ($id) {
            $files[] = ['label' => $slot['label'], 'id' => $id];
        }
    }
    if (! $allow_missing && ! $files) {
        $fail(__('Please keep or upload at least one parish newsletter.', 'yinga-newsletters'));
    }

    $extras = [];
    $saved_ids = $post_id ? array_column(ynl_files($post_id, YNL_META_EXTRAS), 'id') : [];
    foreach ((array) ($_POST['ynl_extra'] ?? []) as $i => $row) {
        $label = sanitize_text_field(wp_unslash($row['label'] ?? ''));
        if (! is_int($i) || $i < 0 || $label === '') {
            $fail(__('Give each extra file a tab name.', 'yinga-newsletters'));
        }
        $id = $upload('ynl_extra_file', $i, $label);
        if (! $id) {
            $id = absint($row['id'] ?? 0);
            $can_select = $id && current_user_can('upload_files') && current_user_can('read_post', $id);
            if ((! $can_select && ! in_array($id, $saved_ids, true)) || get_post_mime_type($id) !== 'application/pdf' || ! wp_get_attachment_url($id)) {
                $fail(sprintf(__('Upload a file for %s or choose a PDF from the Media Library.', 'yinga-newsletters'), $label));
            }
        }
        $extras[] = ['label' => $label, 'id' => $id];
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
    $id = ynl_save_newsletter([
        'post_id' => $post_id, 'date' => $date, 'title' => $title, 'files' => $files, 'photo' => $photo, 'when' => $when,
        'extras' => isset($_POST['ynl_extras_present']) ? $extras : null,
    ]);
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
    if ($allow_missing && ! $post_id) {
        $msg .= sprintf(' <a href="%s">%s</a>', esc_url(admin_url('admin.php?page=ynl-add&post=' . $id)), esc_html__('Edit newsletter', 'yinga-newsletters'));
    }
    ynl_notice('success', $msg);
    wp_safe_redirect(admin_url('admin.php?page=ynl-add' . ($post_id ? '&post=' . $post_id : '')));
    exit;
});
