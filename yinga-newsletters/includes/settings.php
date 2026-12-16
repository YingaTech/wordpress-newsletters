<?php
/**
 * Per-site settings, so the same plugin serves a parish with one newsletter (St Patrick's) and one with three
 * (ManxCatholic). Stored as one option; ynl_settings() fills in anything missing with the defaults.
 */

defined('ABSPATH') || exit;

const YNL_OPTION = 'ynl_settings';

/** Seasons that get their own default photos, in the order the settings screen shows them. */
const YNL_SEASONS = [
    'advent' => 'Advent',
    'christmas' => 'Christmas',
    'ordinary' => 'Ordinary Time',
    'lent' => 'Lent',
    'holy-week' => 'Holy Week',
    'easter' => 'Easter',
];

function ynl_settings(): array
{
    $s = get_option(YNL_OPTION, []);
    $s = is_array($s) ? $s : [];

    return [
        // One file per slot. A parish with three newsletters has three labelled slots.
        'slots' => array_values(array_filter(array_map('trim', (array) ($s['slots'] ?? ['Newsletter'])))) ?: ['Newsletter'],
        // {name} is the Sunday's name, e.g. "3rd Sunday of Advent".
        'title_format' => (string) ($s['title_format'] ?? '{name}'),
        // Landscape pages on phones: 'off' shows them whole, as a PDF reader does, 'order' splits each into its
        // left and right halves, 'booklet' splits them and puts the halves in reading order for a folded A4 leaflet.
        'split' => in_array($s['split'] ?? '', ['off', 'order', 'booklet'], true) ? $s['split'] : 'off',
        'season_photos' => array_map(fn ($ids) => array_values(array_filter(array_map('absint', (array) $ids))), (array) ($s['season_photos'] ?? [])),
        'advent_photos' => array_map('absint', array_intersect_key((array) ($s['advent_photos'] ?? []), array_fill_keys(range(1, 4), 0))),
        'list_page' => absint($s['list_page'] ?? 0),
        'per_page' => max(4, min(48, absint($s['per_page'] ?? 12))),
        // Publishing "Schedule for Saturday" puts a newsletter live at this time on the day before its Sunday.
        'schedule_time' => preg_match('/^\d{2}:\d{2}$/', $s['schedule_time'] ?? '') ? $s['schedule_time'] : '08:00',
    ];
}

function ynl_save_settings(array $s): void
{
    update_option(YNL_OPTION, $s, false);
}

/** The Newsletters category's ID, creating it the first time. */
function ynl_category_id(): int
{
    $term = get_term_by('slug', 'newsletters', 'category');
    if ($term) {
        return (int) $term->term_id;
    }
    $r = wp_insert_term('Newsletters', 'category', ['slug' => 'newsletters']);

    return is_wp_error($r) ? 0 : (int) $r['term_id'];
}

/** A title from the format: "Newsletters for the {name}" gives "Newsletters for the 3rd Sunday of Advent", but
 *  "Newsletters for Pentecost Sunday", as the "the" goes for names that don't take one. */
function ynl_title(string $name): string
{
    $format = ynl_settings()['title_format'];
    if (! ynl_takes_the($name)) {
        $format = preg_replace('/\bthe\s+\{name\}/i', '{name}', $format);
    }

    return trim(str_replace('{name}', $name, $format));
}

add_action('admin_post_ynl_settings', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('Sorry, you are not allowed to change these settings.', 'yinga-newsletters'), 403);
    }
    check_admin_referer('ynl_settings');
    $in = wp_unslash($_POST);
    $current = ynl_settings();
    $photos = [];
    foreach (array_keys(YNL_SEASONS) as $season) {
        $photos[$season] = isset($in['season_photos'][$season])
            ? array_filter(array_map('absint', explode(',', (string) $in['season_photos'][$season])))
            : ($current['season_photos'][$season] ?? []);
    }
    $advent = $current['advent_photos'];
    foreach (range(1, 4) as $week) {
        if (isset($in['advent_photos'][$week])) {
            $id = absint($in['advent_photos'][$week]);
            $advent[$week] = $id && wp_attachment_is_image($id) ? $id : 0;
        }
    }
    ynl_save_settings([
        'slots' => preg_split('/\R/', (string) ($in['slots'] ?? '')),
        'title_format' => sanitize_text_field($in['title_format'] ?? '{name}'),
        'split' => sanitize_key($in['split'] ?? 'off'),
        'season_photos' => $photos,
        'advent_photos' => $advent,
        'list_page' => absint($in['list_page'] ?? 0),
        'per_page' => absint($in['per_page'] ?? 12),
        'schedule_time' => sanitize_text_field($in['schedule_time'] ?? '08:00'),
    ]);
    // On a block theme the list page uses the plugin's full-width template, so the theme's own page title banner
    // doesn't sit above the list's heading. Only if the page is on the default template, not one picked by hand.
    $list = ynl_settings()['list_page'];
    if ($list && wp_is_block_theme() && in_array(get_page_template_slug($list), ['', 'default'], true)) {
        update_post_meta($list, '_wp_page_template', 'ynl-newsletter-list');
    }
    wp_safe_redirect(add_query_arg(['page' => 'ynl-settings', 'saved' => 1], admin_url('admin.php')));
    exit;
});

function ynl_settings_screen(): void
{
    $s = ynl_settings();
    wp_enqueue_media();
    [$js, $ver] = ynl_asset('assets/admin.js');
    wp_enqueue_script('ynl-admin', $js, ['jquery'], $ver, true);
    wp_localize_script('ynl-admin', 'ynlSeasonPhotos', [
        'choose' => __('Choose a photo for this Sunday', 'yinga-newsletters'),
        'use' => __('Use this photo', 'yinga-newsletters'),
    ]);
    [$css, $cver] = ynl_asset('assets/admin.css');
    wp_enqueue_style('ynl-admin', $css, [], $cver);
    ?>
    <div class="wrap ynl-admin">
        <h1><?php esc_html_e('Newsletter settings', 'yinga-newsletters'); ?></h1>
        <?php if (! empty($_GET['saved'])) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'yinga-newsletters'); ?></p></div><?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="ynl_settings">
            <?php wp_nonce_field('ynl_settings'); ?>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><label for="ynl-slots"><?php esc_html_e('Newsletters each week', 'yinga-newsletters'); ?></label></th>
                    <td><textarea id="ynl-slots" name="slots" rows="3" class="regular-text"><?php echo esc_textarea(implode("\n", $s['slots'])); ?></textarea>
                    <p class="description"><?php esc_html_e('One per line, e.g. one per church. Each gets its own upload box and its own tab on the newsletter page.', 'yinga-newsletters'); ?></p></td></tr>
                <tr><th scope="row"><label for="ynl-title"><?php esc_html_e('Title format', 'yinga-newsletters'); ?></label></th>
                    <td><input id="ynl-title" name="title_format" type="text" class="regular-text" value="<?php echo esc_attr($s['title_format']); ?>">
                    <p class="description"><?php esc_html_e('{name} is the Sunday, e.g. "3rd Sunday of Advent". "Newsletters for the {name}" gives "Newsletters for the 3rd Sunday of Advent", and "Newsletters for Pentecost Sunday" for names that don\'t take "the".', 'yinga-newsletters'); ?></p></td></tr>
                <tr><th scope="row"><?php esc_html_e('Wide pages on phones', 'yinga-newsletters'); ?></th>
                    <td><?php foreach (['off' => __('Show pages whole, as a PDF reader does', 'yinga-newsletters'), 'booklet' => __('Folded leaflet: show each half page on its own, in reading order', 'yinga-newsletters'), 'order' => __('Show each half page on its own, left then right', 'yinga-newsletters')] as $v => $label) : ?>
                        <label style="display:block;margin-bottom:4px"><input type="radio" name="split" value="<?php echo esc_attr($v); ?>" <?php checked($s['split'], $v); ?>> <?php echo esc_html($label); ?></label>
                    <?php endforeach; ?><p class="description"><?php esc_html_e('Only applies to landscape pages, and only on small screens.', 'yinga-newsletters'); ?></p></td></tr>
                <tr><th scope="row"><label for="ynl-list"><?php esc_html_e('Newsletters page', 'yinga-newsletters'); ?></label></th>
                    <td><?php wp_dropdown_pages(['name' => 'list_page', 'id' => 'ynl-list', 'selected' => $s['list_page'], 'show_option_none' => __('— Choose —', 'yinga-newsletters'), 'option_none_value' => 0]); ?>
                    <p class="description"><?php esc_html_e('The page that lists every newsletter. It needs the Newsletter list block in it.', 'yinga-newsletters'); ?></p></td></tr>
                <tr><th scope="row"><label for="ynl-per"><?php esc_html_e('Newsletters per page', 'yinga-newsletters'); ?></label></th>
                    <td><input id="ynl-per" name="per_page" type="number" min="4" max="48" value="<?php echo esc_attr((string) $s['per_page']); ?>"></td></tr>
                <tr><th scope="row"><label for="ynl-time"><?php esc_html_e('Scheduled newsletters go live', 'yinga-newsletters'); ?></label></th>
                    <td><input id="ynl-time" name="schedule_time" type="time" value="<?php echo esc_attr($s['schedule_time']); ?>"> <?php esc_html_e('on the Saturday', 'yinga-newsletters'); ?></td></tr>
            </table>
            <h2><?php esc_html_e('Photos for each season', 'yinga-newsletters'); ?></h2>
            <p><?php esc_html_e('Choose one photo for each Sunday of Advent. In other seasons, photos take turns when you choose more than one. You can still choose a different photo on any newsletter.', 'yinga-newsletters'); ?></p>
            <table class="form-table ynl-seasons" role="presentation">
                <?php foreach (range(1, 4) as $week) : $id = $s['advent_photos'][$week] ?? 0; $field = 'ynl-advent-' . $week; ?>
                <tr><th scope="row"><?php printf(esc_html__('Advent week %d', 'yinga-newsletters'), $week); ?></th><td class="ynl-single-photo">
                    <div class="ynl-thumbs" data-for="<?php echo esc_attr($field); ?>"><?php echo $id ? wp_get_attachment_image($id, 'thumbnail') : ''; ?></div>
                    <input type="hidden" id="<?php echo esc_attr($field); ?>" name="advent_photos[<?php echo esc_attr((string) $week); ?>]" value="<?php echo esc_attr($id ? (string) $id : ''); ?>">
                    <button type="button" class="button ynl-pick-photos" data-single="1" data-target="<?php echo esc_attr($field); ?>"><?php esc_html_e('Choose photo', 'yinga-newsletters'); ?></button>
                    <button type="button" class="button ynl-clear-photo" <?php echo $id ? '' : 'hidden'; ?>><?php esc_html_e('Remove photo', 'yinga-newsletters'); ?></button>
                </td></tr>
                <?php endforeach; ?>
                <?php foreach (YNL_SEASONS as $key => $label) : $ids = $s['season_photos'][$key] ?? []; ?>
                <?php if ($key === 'advent' && ! $ids) { continue; } ?>
                <tr><th scope="row"><?php echo $key === 'advent' ? esc_html__('Advent fallback photos', 'yinga-newsletters') : esc_html($label); ?></th><td>
                    <div class="ynl-thumbs" data-for="ynl-sp-<?php echo esc_attr($key); ?>"><?php foreach ($ids as $id) { echo wp_get_attachment_image($id, 'thumbnail'); } ?></div>
                    <input type="hidden" id="ynl-sp-<?php echo esc_attr($key); ?>" name="season_photos[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr(implode(',', $ids)); ?>">
                    <button type="button" class="button ynl-pick-photos" data-target="ynl-sp-<?php echo esc_attr($key); ?>"><?php esc_html_e('Choose photos', 'yinga-newsletters'); ?></button>
                </td></tr>
                <?php endforeach; ?>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}
