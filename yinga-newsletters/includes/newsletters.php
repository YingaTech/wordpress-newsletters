<?php
/**
 * Newsletters are ordinary posts in the Newsletters category, so the theme's feeds, search and any query loop
 * (the homepage's latest-newsletters grid) keep working. What makes one a newsletter is its date meta: the
 * Sunday it's for. Its files and the date tag are kept alongside.
 */

defined('ABSPATH') || exit;

function ynl_is_newsletter($post = null): bool
{
    $post = get_post($post);

    return $post && $post->post_type === 'post' && (string) get_post_meta($post->ID, YNL_META_DATE, true) !== '';
}

function ynl_date($post = null): ?DateTimeImmutable
{
    $post = get_post($post);
    $d = $post ? (string) get_post_meta($post->ID, YNL_META_DATE, true) : '';

    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? new DateTimeImmutable($d, wp_timezone()) : null;
}

/** "13th December 2026", the form the parishes already use. */
function ynl_date_label(DateTimeImmutable $d): string
{
    return $d->format('jS F Y');
}

/** The newsletter's PDFs that still exist, as [['label' => ..., 'id' => ..., 'url' => ...]]. */
function ynl_files($post = null, string $key = YNL_META_FILES): array
{
    $post = get_post($post);
    if (! $post) {
        return [];
    }
    $out = [];
    foreach ((array) get_post_meta($post->ID, $key, true) as $f) {
        $id = absint($f['id'] ?? 0);
        $url = $id ? wp_get_attachment_url($id) : '';
        if ($url) {
            $out[] = ['label' => (string) ($f['label'] ?? ''), 'id' => $id, 'url' => $url];
        }
    }

    return $out;
}

/** Today if it's a Sunday, otherwise the coming Sunday. */
function ynl_next_sunday(): DateTimeImmutable
{
    $today = new DateTimeImmutable('today', wp_timezone());

    return $today->format('w') === '0' ? $today : $today->modify('next sunday');
}

/** The season's photo for that Sunday. With several, they take turns week by week. */
function ynl_season_photo(DateTimeImmutable $d): int
{
    $settings = ynl_settings();
    $season = ynl_season($d);
    if ($season === 'advent') {
        $id = $settings['advent_photos'][ynl_advent_week($d)] ?? 0;
        if ($id && wp_attachment_is_image($id)) {
            return $id;
        }
    }
    $ids = $settings['season_photos'][$season] ?? [];
    $ids = array_values(array_filter($ids, fn ($id) => wp_attachment_is_image($id)));

    return $ids ? $ids[intdiv((int) $d->format('U'), WEEK_IN_SECONDS) % count($ids)] : 0;
}

/** The newest newsletters, newest Sunday first. */
function ynl_query(array $args = []): WP_Query
{
    return new WP_Query($args + [
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => 12,
        'meta_key' => YNL_META_DATE,
        'orderby' => ['meta_value' => 'DESC', 'date' => 'DESC'],
        'ignore_sticky_posts' => true,
        'no_found_rows' => empty($args['paged']),
    ]);
}

function ynl_last_photo(int $exclude = 0): int
{
    $q = ynl_query(['posts_per_page' => 1, 'post__not_in' => $exclude ? [$exclude] : [], 'fields' => 'ids']);

    return $q->posts ? (int) get_post_thumbnail_id($q->posts[0]) : 0;
}

/** The newsletter before (-1) or after (+1) this one by Sunday. */
function ynl_adjacent($post, int $dir): ?WP_Post
{
    $d = ynl_date($post);
    if (! $d) {
        return null;
    }
    $q = ynl_query([
        'posts_per_page' => 1,
        'post__not_in' => [get_post($post)->ID],
        'order' => $dir < 0 ? 'DESC' : 'ASC',
        'orderby' => ['meta_value' => $dir < 0 ? 'DESC' : 'ASC'],
        'meta_query' => [['key' => YNL_META_DATE, 'value' => $d->format('Y-m-d'), 'compare' => $dir < 0 ? '<' : '>', 'type' => 'DATE']],
    ]);

    return $q->posts[0] ?? null;
}

/**
 * Create or update a newsletter.
 *
 * @param array{post_id?:int, date:DateTimeImmutable, title:string, files:array, extras?:array, photo:int, when:string} $a
 *   files: [['label' => ..., 'id' => attachment ID]]; when: 'now', 'saturday' or 'draft'.
 */
function ynl_save_newsletter(array $a): int|WP_Error
{
    $date = $a['date'];
    $post = [
        'post_type' => 'post',
        'post_title' => $a['title'],
        'post_content' => '<!-- wp:yinga/newsletter /-->',
        'post_category' => [ynl_category_id()],
        'tags_input' => [ynl_date_label($date)],
    ];
    if (empty($a['post_id'])) {
        $post['post_name'] = sanitize_title($a['title'] . ' ' . $date->format('Y'));
    } else {
        $post['ID'] = (int) $a['post_id'];
    }

    if ($a['when'] === 'keep') {
        // Tidying up an existing post: leave its status and dates alone.
    } elseif ($a['when'] === 'draft') {
        $post['post_status'] = 'draft';
    } elseif ($a['when'] === 'saturday') {
        [$h, $m] = array_map('intval', explode(':', ynl_settings()['schedule_time']));
        $live = $date->modify('-1 day')->setTime($h, $m);
        if ($live > new DateTimeImmutable('now', wp_timezone())) {
            $post['post_status'] = 'future';
            $post['post_date'] = $live->format('Y-m-d H:i:s');
            $post['post_date_gmt'] = get_gmt_from_date($post['post_date']);
        } else {
            $post['post_status'] = 'publish';
        }
    } else {
        $post['post_status'] = 'publish';
    }

    $id = empty($a['post_id']) ? wp_insert_post($post, true) : wp_update_post($post, true);
    if (is_wp_error($id)) {
        return $id;
    }
    update_post_meta($id, YNL_META_DATE, $date->format('Y-m-d'));
    update_post_meta($id, YNL_META_FILES, array_map(fn ($f) => ['label' => (string) $f['label'], 'id' => (int) $f['id']], $a['files']));
    if (! empty($a['photo'])) {
        set_post_thumbnail($id, (int) $a['photo']);
    }
    if (isset($a['extras'])) {
        if ($a['extras']) {
            update_post_meta($id, YNL_META_EXTRAS, wp_slash($a['extras']));
        } else {
            delete_post_meta($id, YNL_META_EXTRAS);
        }
    }
    foreach (array_merge($a['files'], $a['extras'] ?? []) as $f) {
        // Attach the PDFs to the post, so the media library shows where they're used.
        if ((int) wp_get_post_parent_id($f['id']) === 0) {
            wp_update_post(['ID' => (int) $f['id'], 'post_parent' => $id]);
        }
    }
    // Uncategorised goes once a post has a real category.
    wp_remove_object_terms($id, (int) get_option('default_category'), 'category');
    if (wp_is_block_theme()) {
        update_post_meta($id, '_wp_page_template', 'ynl-newsletter');
    }

    return $id;
}
