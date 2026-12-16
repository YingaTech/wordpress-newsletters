<?php
/**
 * "Tidy up old newsletters": turns posts made the old way (a File block or two and a date tag) into newsletters
 * this plugin knows about. It shows what it found first and changes nothing until asked, then works through
 * them ten at a time, so Word conversions can't run past the server's time limit. Old content stays in the
 * post's revisions.
 */

defined('ABSPATH') || exit;

const YNL_MIGRATE_BATCH = 10;

/** Posts that look like old newsletters: not yet converted, with a PDF or Word file linked from the uploads. */
function ynl_migrate_candidates(): array
{
    $q = new WP_Query([
        'post_type' => 'post',
        'post_status' => ['publish', 'future', 'draft', 'private'],
        'posts_per_page' => -1,
        'meta_query' => [
            ['key' => YNL_META_DATE, 'compare' => 'NOT EXISTS'],
            // Posts that failed once stay out of the list until their problem is fixed and this mark is deleted.
            ['key' => '_ynl_migrate_error', 'compare' => 'NOT EXISTS'],
        ],
        'orderby' => 'date',
        'order' => 'DESC',
    ]);
    $out = [];
    foreach ($q->posts as $p) {
        $plan = ynl_migrate_plan($p);
        if ($plan['files']) {
            $out[] = $plan;
        }
    }

    // Two posts on one Sunday means one of their dates is wrong. Both stay out of the batch until one is fixed,
    // since tidying either would give the page two newsletters for that week.
    $by_day = [];
    foreach ($out as $plan) {
        $by_day[$plan['date']->format('Y-m-d')][] = $plan['post']->post_title;
    }
    foreach ($out as &$plan) {
        $others = array_diff($by_day[$plan['date']->format('Y-m-d')], [$plan['post']->post_title]);
        if (count($by_day[$plan['date']->format('Y-m-d')]) > 1 && ! $others) {
            $others = [$plan['post']->post_title]; // two posts with the same title
        }
        $done = ynl_existing($plan['date'], $plan['post']->ID);
        if ($done) {
            $others[] = $done->post_title;
        }
        if ($others) {
            $plan['clash'] = true;
            array_unshift($plan['notes'], sprintf(__('Same Sunday as "%s", so it\'s skipped until one of their dates is fixed', 'yinga-newsletters'), implode('", "', $others)));
        }
    }
    unset($plan);

    return $out;
}

/** What tidying this post would do: its date, which file goes in which slot, and anything worth a look. */
function ynl_migrate_plan(WP_Post $p): array
{
    $slots = ynl_settings()['slots'];
    $uploads = wp_get_upload_dir()['baseurl'];

    // Files, with the label shown on the page (e.g. "Douglas & Onchan"), in the order they appear.
    $found = [];
    preg_match_all('#<a\b[^>]*href="([^"]+\.(?:pdf|docx?|odt|rtf))"[^>]*>(.*?)</a>#i', $p->post_content, $m, PREG_SET_ORDER);
    foreach ($m as [, $url, $text]) {
        $url = html_entity_decode($url);
        if (! str_starts_with(set_url_scheme($url, 'https'), set_url_scheme($uploads, 'https')) || isset($found[$url])) {
            continue;
        }
        $found[$url] = trim(wp_strip_all_tags(html_entity_decode($text)));
    }

    // One newsletter a week: the first file. Several: match each slot by its label, then fill gaps in order.
    $files = [];
    $left = $found;
    foreach ($slots as $i => $label) {
        $match = null;
        foreach ($left as $url => $text) {
            if (count($slots) > 1 && $text !== '' && (stripos($text, $label) !== false || stripos($label, $text) !== false)) {
                $match = $url;
                break;
            }
        }
        $match ??= array_key_first($left);
        if ($match === null) {
            break;
        }
        $files[$i] = ['label' => $label, 'url' => $match, 'id' => attachment_url_to_postid($match), 'ext' => strtolower(pathinfo(parse_url($match, PHP_URL_PATH), PATHINFO_EXTENSION))];
        unset($left[$match]);
    }

    $date = ynl_migrate_date($p);
    $notes = [];
    if (count($files) < count($slots)) {
        $notes[] = sprintf(__('Only %1$d of %2$d files found', 'yinga-newsletters'), count($files), count($slots));
    }
    foreach ($files as $f) {
        if (! $f['id']) {
            $notes[] = sprintf(__('%s isn\'t in the media library', 'yinga-newsletters'), basename($f['url']));
        }
    }
    $posted = new DateTimeImmutable($p->post_date, wp_timezone());
    if (abs($date['date']->getTimestamp() - $posted->getTimestamp()) > 10 * DAY_IN_SECONDS) {
        $notes[] = sprintf(__('Posted on %s, so the date tag may be wrong', 'yinga-newsletters'), $posted->format('j M Y'));
    }
    $suggested = ynl_title(ynl_sunday_name($date['date']));
    if (strcasecmp(trim($p->post_title), $suggested) !== 0) {
        $notes[] = sprintf(__('The calendar says "%s"', 'yinga-newsletters'), $suggested);
    }

    return ['post' => $p, 'date' => $date['date'], 'date_from' => $date['from'], 'files' => $files, 'notes' => $notes, 'clash' => false];
}

/**
 * The Sunday the post is for: from a date tag like "13th December 2026" or "11th Jan 2026", else the Sunday on or
 * after the day it was posted. A post put up late lands a week out, but then it shares a Sunday with the next
 * week's post, which the preview flags so its date tag can be fixed by hand.
 */
function ynl_migrate_date(WP_Post $p): array
{
    foreach (wp_get_post_tags($p->ID) as $tag) {
        $d = ynl_migrate_tag_date($tag->name);
        if ($d) {
            // Some tags name the Saturday; the newsletter is for the Sunday.
            return ['date' => $d->format('w') === '0' ? $d : $d->modify('next sunday'), 'from' => 'tag'];
        }
    }
    $d = new DateTimeImmutable($p->post_date, wp_timezone());
    $d = $d->setTime(0, 0);

    return ['date' => $d->format('w') === '0' ? $d : $d->modify('next sunday'), 'from' => 'post date'];
}

/** A date tag: a day, a month (in full or short) and a year, like "13th December 2026" or "11th Jan 2026". */
function ynl_migrate_tag_date(string $tag): ?DateTimeImmutable
{
    if (! preg_match('/^\s*(\d{1,2})(?:st|nd|rd|th)?\s+(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+(\d{4})\s*$/i', $tag, $m)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!j M Y', "$m[1] " . ucfirst(strtolower($m[2])) . " $m[3]", wp_timezone());

    return $d && (int) $d->format('j') === (int) $m[1] ? $d : null; // not "31st June"
}

function ynl_migrate_one(array $plan, bool $delete_originals): bool|WP_Error
{
    $p = $plan['post'];
    $files = [];
    foreach ($plan['files'] as $f) {
        if (! $f['id']) {
            return new WP_Error('ynl_missing', sprintf(__('%s isn\'t in the media library.', 'yinga-newsletters'), basename($f['url'])));
        }
        if ($f['ext'] === 'pdf') {
            $files[] = ['label' => $f['label'], 'id' => $f['id']];
            continue;
        }
        $path = get_attached_file($f['id']);
        if (! $path || ! is_file($path)) {
            return new WP_Error('ynl_missing', sprintf(__('%s is missing from the server.', 'yinga-newsletters'), basename($f['url'])));
        }
        $id = ynl_import_file(['name' => basename($path), 'tmp_name' => $path], $f['label'], $plan['date'], $p->post_title);
        if (is_wp_error($id)) {
            return $id;
        }
        $files[] = ['label' => $f['label'], 'id' => $id];
        // A Word file another untidied post still links to stays until that post is tidied too.
        if ($delete_originals && ! ynl_migrate_linked_elsewhere($f['url'], $p->ID)) {
            wp_delete_attachment($f['id'], true);
        }
    }
    $r = ynl_save_newsletter(['post_id' => $p->ID, 'date' => $plan['date'], 'title' => $p->post_title, 'files' => $files, 'photo' => 0, 'when' => 'keep']);

    return is_wp_error($r) ? $r : true;
}

/** Whether a post or page other than $id links to the file at $url. Revisions don't count. */
function ynl_migrate_linked_elsewhere(string $url, int $id): bool
{
    global $wpdb;
    $path = (string) parse_url($url, PHP_URL_PATH);

    return (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE ID <> %d AND post_type NOT IN ('revision', 'attachment') AND post_status <> 'trash' AND post_content LIKE %s LIMIT 1",
        $id,
        '%' . $wpdb->esc_like($path) . '%'
    ));
}

add_action('admin_post_ynl_migrate', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('Sorry, you are not allowed to do that.', 'yinga-newsletters'), 403);
    }
    check_admin_referer('ynl_migrate');
    // One batch at a time. A slow batch can outlast the browser's wait and carry on, and a second batch started
    // then would tidy the same posts again. add_option() fails if the lock is there, so only one request gets it.
    $lock = 'ynl_migrate_lock';
    if (! add_option($lock, time(), '', false)) {
        if (time() - (int) get_option($lock) < 15 * MINUTE_IN_SECONDS) {
            ynl_notice('warning', esc_html__('A tidy-up is still running. Give it a minute, then reload this page.', 'yinga-newsletters'));
            wp_safe_redirect(admin_url('admin.php?page=ynl-migrate'));
            exit;
        }
        update_option($lock, time(), false); // left behind by a batch that died
    }
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }

    $delete = ! empty($_POST['delete_originals']);
    $done = 0;
    $errors = [];
    try {
        $ready = array_filter(ynl_migrate_candidates(), fn ($plan) => ! $plan['clash']);
        foreach (array_slice($ready, 0, YNL_MIGRATE_BATCH) as $plan) {
            $r = ynl_migrate_one($plan, $delete);
            if (is_wp_error($r)) {
                $errors[] = $plan['post']->post_title . ': ' . $r->get_error_message();
                // Mark it so it drops out of the list rather than blocking every batch after it.
                update_post_meta($plan['post']->ID, '_ynl_migrate_error', $r->get_error_message());
            } else {
                $done++;
            }
        }
    } finally {
        delete_option($lock);
    }
    ynl_notice($errors ? 'warning' : 'success', esc_html(sprintf(_n('Tidied %d newsletter.', 'Tidied %d newsletters.', $done, 'yinga-newsletters'), $done))
        . ($errors ? '<br>' . implode('<br>', array_map('esc_html', $errors)) : ''));
    wp_safe_redirect(admin_url('admin.php?page=ynl-migrate'));
    exit;
});

function ynl_migrate_screen(): void
{
    [$css, $ver] = ynl_asset('assets/admin.css');
    wp_enqueue_style('ynl-admin', $css, [], $ver);
    $plans = ynl_migrate_candidates();
    $ready = count(array_filter($plans, fn ($plan) => ! $plan['clash']));
    $words = count(array_filter($plans, fn ($p) => array_filter($p['files'], fn ($f) => $f['ext'] !== 'pdf')));
    ?>
    <div class="wrap ynl-admin">
        <h1><?php esc_html_e('Tidy up old newsletters', 'yinga-newsletters'); ?></h1>
        <?php ynl_admin_notices(); ?>
        <p><?php esc_html_e('These posts look like newsletters added before this plugin. Tidying one puts it in the Newsletters category with its date, shows it with the new newsletter page, and turns any Word files into PDFs. Its title, photo, address and publish date stay the same, and the old content is kept in its revisions.', 'yinga-newsletters'); ?></p>
        <?php if (! $plans) : ?>
            <p><b><?php esc_html_e('Nothing left to tidy.', 'yinga-newsletters'); ?></b></p>
        <?php else : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:16px 0">
            <input type="hidden" name="action" value="ynl_migrate"><?php wp_nonce_field('ynl_migrate'); ?>
            <?php if ($words) : ?>
            <label style="display:block;margin-bottom:10px"><input type="checkbox" name="delete_originals" value="1">
                <?php echo esc_html(sprintf(_n('Delete the original Word files once they\'re converted (%d post has them).', 'Delete the original Word files once they\'re converted (%d posts have them).', $words, 'yinga-newsletters'), $words) . ' ' . __('Without this they stay in the media library and can still be downloaded by anyone with the link.', 'yinga-newsletters')); ?></label>
            <?php endif; ?>
            <?php submit_button(sprintf(__('Tidy up the next %d', 'yinga-newsletters'), min(YNL_MIGRATE_BATCH, $ready)), 'primary', 'submit', false, $ready ? [] : ['disabled' => 'disabled']); ?>
            <span class="ynl-hint" style="margin-left:10px"><?php
                printf(esc_html(_n('%d to go', '%d to go', $ready, 'yinga-newsletters')), $ready);
                if (count($plans) > $ready) {
                    echo esc_html(', ' . sprintf(_n('%d skipped until its date is fixed', '%d skipped until their dates are fixed', count($plans) - $ready, 'yinga-newsletters'), count($plans) - $ready));
                } ?></span>
        </form>
        <table class="widefat striped ynl-mig">
            <thead><tr><th><?php esc_html_e('Post', 'yinga-newsletters'); ?></th><th><?php esc_html_e('Sunday', 'yinga-newsletters'); ?></th><th><?php esc_html_e('Files', 'yinga-newsletters'); ?></th><th><?php esc_html_e('Worth a look', 'yinga-newsletters'); ?></th></tr></thead>
            <tbody>
            <?php foreach ($plans as $plan) : ?>
                <tr>
                    <td><a href="<?php echo esc_url(get_edit_post_link($plan['post'])); ?>"><?php echo esc_html($plan['post']->post_title); ?></a><br><span class="ynl-hint"><?php echo esc_html(get_the_date('j M Y', $plan['post'])); ?></span></td>
                    <td><?php echo esc_html(ynl_date_label($plan['date'])); ?><br><span class="ynl-hint"><?php echo esc_html(sprintf(__('from the %s', 'yinga-newsletters'), $plan['date_from'])); ?></span></td>
                    <td><?php foreach ($plan['files'] as $f) {
                        echo esc_html($f['label'] . ': ' . basename($f['url'])) . ($f['ext'] !== 'pdf' ? ' <em>(' . esc_html__('will convert', 'yinga-newsletters') . ')</em>' : '') . '<br>';
                    } ?></td>
                    <td class="ynl-warn"><?php echo implode('<br>', array_map('esc_html', $plan['notes'])); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php
}
