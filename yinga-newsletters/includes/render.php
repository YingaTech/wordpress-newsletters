<?php
/**
 * The front end: two dynamic blocks and the page templates around them.
 *
 *   yinga/newsletter       - a newsletter's whole page: title band, the viewer, previous/next and earlier weeks.
 *                            It's the only thing in a newsletter post's content.
 *   yinga/newsletter-list  - every newsletter, grouped by month, a page at a time.
 *
 * Classic themes (St Patrick's runs Hestia) get templates/classic.php: the theme's header and footer with the
 * block's output full width between them, so there's no sidebar or theme title on top. Block themes
 * (ManxCatholic) get block templates made of the theme's own header and footer parts.
 */

defined('ABSPATH') || exit;

add_action('init', function () {
    [$js, $ver] = ynl_asset('assets/editor.js');
    wp_register_script('ynl-editor', $js, ['wp-blocks', 'wp-element', 'wp-i18n'], $ver, true);
    register_block_type('yinga/newsletter', [
        'api_version' => 3,
        'title' => __('Newsletter', 'yinga-newsletters'),
        'category' => 'widgets',
        'editor_script' => 'ynl-editor',
        'supports' => ['html' => false, 'inserter' => false],
        'uses_context' => ['postId'],
        'render_callback' => 'ynl_render_newsletter',
    ]);
    register_block_type('yinga/newsletter-list', [
        'api_version' => 3,
        'title' => __('Newsletter list', 'yinga-newsletters'),
        'category' => 'widgets',
        'editor_script' => 'ynl-editor',
        'supports' => ['html' => false, 'multiple' => false],
        'render_callback' => 'ynl_render_list',
    ]);

    if (function_exists('register_block_template')) {
        $page = fn (string $block) => "<!-- wp:template-part {\"slug\":\"header\",\"tagName\":\"header\"} /-->\n"
            . "<!-- wp:group {\"tagName\":\"main\",\"layout\":{\"type\":\"default\"}} -->\n<main class=\"wp-block-group\">$block</main>\n<!-- /wp:group -->\n"
            . "<!-- wp:template-part {\"slug\":\"footer\",\"tagName\":\"footer\"} /-->";
        register_block_template('yinga-newsletters//ynl-newsletter', [
            'title' => __('Newsletter', 'yinga-newsletters'),
            'description' => __('A weekly newsletter, full width, without the post title or comments.', 'yinga-newsletters'),
            'post_types' => ['post'],
            'content' => $page('<!-- wp:post-content {"layout":{"type":"default"}} /-->'),
        ]);
        register_block_template('yinga-newsletters//ynl-newsletter-list', [
            'title' => __('Newsletter list', 'yinga-newsletters'),
            'description' => __('Every newsletter, month by month, full width.', 'yinga-newsletters'),
            'post_types' => ['page'],
            'content' => $page('<!-- wp:post-content {"layout":{"type":"default"}} /-->'),
        ]);
    }
});

/** Is this request a newsletter, or the list page? Decides the template, assets and body class. */
function ynl_context(): string
{
    if (is_singular('post') && ynl_is_newsletter(get_queried_object())) {
        return 'single';
    }
    if (is_page() && has_block('yinga/newsletter-list', get_queried_object())) {
        return 'list';
    }

    return '';
}

add_filter('template_include', function (string $template) {
    if (! wp_is_block_theme() && ynl_context()) {
        return YNL_DIR . 'templates/classic.php';
    }

    return $template;
});

add_filter('body_class', function (array $classes) {
    if ($c = ynl_context()) {
        $classes[] = 'ynl-' . $c;
        $classes[] = wp_is_block_theme() ? 'ynl-block-theme' : 'ynl-classic-theme';
        $classes[] = 'ynl-theme-' . sanitize_html_class(get_template());
    }

    return $classes;
});

add_action('wp_enqueue_scripts', function () {
    if (! ynl_context()) {
        return;
    }
    [$css, $ver] = ynl_asset('assets/front.css');
    wp_enqueue_style('ynl-front', $css, [], $ver);
});

/** The viewer is an ES module (pdf.js is one), so it's printed as one rather than through wp_enqueue_script. */
function ynl_viewer_script(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    [$js, $ver] = ynl_asset('assets/viewer.js');

    return sprintf('<script type="module" src="%s"></script>', esc_url(add_query_arg('ver', $ver, $js)));
}

function ynl_card(WP_Post $p, bool $this_week = false): string
{
    $d = ynl_date($p);
    $img = get_the_post_thumbnail($p, 'medium_large', ['loading' => 'lazy', 'alt' => '']);

    return sprintf(
        '<a class="ynl-card%s" href="%s">%s<span class="ynl-card-tx"><b>%s</b><span>%s</span></span></a>',
        $this_week ? ' ynl-this-week' : '',
        esc_url(get_permalink($p)),
        $img ?: '<span class="ynl-noimg"></span>',
        esc_html(get_the_title($p)),
        $d ? esc_html(ynl_date_label($d)) : ''
    );
}

function ynl_render_newsletter($attrs, $content, $block): string
{
    $post = get_post($block->context['postId'] ?? get_the_ID());
    if (! $post || ! ynl_is_newsletter($post)) {
        return '';
    }
    $d = ynl_date($post);
    $parish_files = ynl_files($post);
    $files = array_merge($parish_files, ynl_files($post, YNL_META_EXTRAS));
    $s = ynl_settings();
    $list = $s['list_page'] ? get_permalink($s['list_page']) : '';
    $prev = ynl_adjacent($post, -1);
    $next = ynl_adjacent($post, 1);
    $photo = get_the_post_thumbnail($post, 'large', ['class' => 'ynl-band-photo', 'alt' => '']);
    $several = count($files) > 1;
    $label_downloads = $several || count($s['slots']) > 1 || ! $parish_files;
    $viewer_files = [];
    foreach ($files as $i => $file) {
        $viewer_files[] = ['label' => $file['label'], 'url' => $file['url'], 'split' => $i < count($parish_files) ? $s['split'] : 'off'];
    }

    ob_start();
    ?>
    <div class="ynl ynl-single-wrap">
        <section class="ynl-band"><div class="ynl-in">
            <div class="ynl-band-text">
                <?php if ($list) : ?><a class="ynl-crumb" href="<?php echo esc_url($list); ?>">← <?php esc_html_e('All newsletters', 'yinga-newsletters'); ?></a><?php endif; ?>
                <h1 class="ynl-title"><?php echo esc_html(get_the_title($post)); ?></h1>
                <p class="ynl-date"><?php printf(esc_html__('Weekend of Sunday %s', 'yinga-newsletters'), esc_html(ynl_date_label($d))); ?></p>
                <?php if ($files) : ?>
                <div class="ynl-btns">
                    <?php foreach ($files as $f) : ?>
                    <a class="ynl-btn ynl-btn-pri" href="<?php echo esc_url($f['url']); ?>" download><?php echo $label_downloads
                        ? sprintf(esc_html__('Download %s', 'yinga-newsletters'), esc_html($f['label']))
                        : esc_html__('Download PDF', 'yinga-newsletters'); ?></a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php echo $photo; ?>
        </div></section>

        <div class="ynl-in">
            <?php if (! $parish_files) : ?>
            <p class="ynl-empty"><?php esc_html_e('Parish newsletters will be added as they become available.', 'yinga-newsletters'); ?></p>
            <?php endif; ?>
            <?php if ($files) : ?>
            <div class="ynl-viewer" data-split="<?php echo esc_attr($s['split']); ?>"
                 data-pdfjs="<?php echo esc_url(YNL_URL . 'assets/pdfjs/'); ?>"
                 data-files="<?php echo esc_attr(wp_json_encode($viewer_files)); ?>">
                <?php if ($several) : ?>
                <div class="ynl-tabs" role="tablist"><?php foreach ($files as $i => $f) : ?>
                    <button type="button" role="tab" class="ynl-tab" aria-selected="<?php echo $i ? 'false' : 'true'; ?>" data-i="<?php echo esc_attr((string) $i); ?>"><?php echo esc_html($f['label']); ?></button>
                <?php endforeach; ?></div>
                <?php endif; ?>
                <div class="ynl-bar">
                    <span class="ynl-count" aria-live="polite"></span>
                    <span class="ynl-tools">
                        <button type="button" class="ynl-k ynl-zoom-out" aria-label="<?php esc_attr_e('Zoom out', 'yinga-newsletters'); ?>">−</button>
                        <span class="ynl-zoom-val">100%</span>
                        <button type="button" class="ynl-k ynl-zoom-in" aria-label="<?php esc_attr_e('Zoom in', 'yinga-newsletters'); ?>">+</button>
                        <button type="button" class="ynl-k ynl-full" aria-label="<?php esc_attr_e('Full screen', 'yinga-newsletters'); ?>"><svg class="ynl-i-enter" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg><svg class="ynl-i-exit" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg></button>
                    </span>
                </div>
                <div class="ynl-pages"><p class="ynl-loading"><?php esc_html_e('Loading the newsletter…', 'yinga-newsletters'); ?>
                    <a href="<?php echo esc_url($files[0]['url']); ?>"><?php esc_html_e('Open the PDF instead', 'yinga-newsletters'); ?></a></p></div>
            </div>
            <?php echo ynl_viewer_script(); ?>
            <?php endif; ?>

            <nav class="ynl-pn">
                <?php if ($prev) : ?><a href="<?php echo esc_url(get_permalink($prev)); ?>">← <?php echo esc_html(get_the_title($prev)); ?></a><?php else : ?><span></span><?php endif; ?>
                <?php if ($next) : ?><a href="<?php echo esc_url(get_permalink($next)); ?>"><?php echo esc_html(get_the_title($next)); ?> →</a><?php endif; ?>
            </nav>

            <?php
            $earlier = ynl_query(['posts_per_page' => 4, 'post__not_in' => [$post->ID], 'meta_query' => [['key' => YNL_META_DATE, 'value' => $d->format('Y-m-d'), 'compare' => '<', 'type' => 'DATE']]]);
            if ($earlier->posts) : ?>
            <section class="ynl-sect">
                <div class="ynl-sh"><h2><?php esc_html_e('Previous weeks', 'yinga-newsletters'); ?></h2>
                    <?php if ($list) : ?><a href="<?php echo esc_url($list); ?>"><?php esc_html_e('All newsletters', 'yinga-newsletters'); ?> →</a><?php endif; ?></div>
                <div class="ynl-cards"><?php foreach ($earlier->posts as $p) { echo ynl_card($p); } ?></div>
            </section>
            <?php endif; ?>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
}

function ynl_render_list($attrs, $content, $block): string
{
    $s = ynl_settings();
    $paged = max(1, absint($_GET['nl-page'] ?? 1));
    $q = ynl_query(['posts_per_page' => $s['per_page'], 'paged' => $paged]);
    $newest = $paged === 1 ? ($q->posts[0]->ID ?? 0) : 0;

    $months = [];
    foreach ($q->posts as $p) {
        $d = ynl_date($p);
        $months[$d ? wp_date('F Y', $d->getTimestamp()) : ''][] = $p;
    }

    ob_start();
    ?>
    <div class="ynl ynl-list-wrap">
        <section class="ynl-band ynl-band-slim"><div class="ynl-in"><h1 class="ynl-title"><?php echo esc_html(get_the_title()); ?></h1></div></section>
        <div class="ynl-in">
            <?php if (! $q->posts) : ?><p class="ynl-empty"><?php esc_html_e('No newsletters yet.', 'yinga-newsletters'); ?></p><?php endif; ?>
            <?php foreach ($months as $month => $posts) : ?>
                <h2 class="ynl-month"><?php echo esc_html($month); ?></h2>
                <div class="ynl-cards"><?php foreach ($posts as $p) { echo ynl_card($p, $p->ID === $newest); } ?></div>
            <?php endforeach; ?>
            <?php
            $links = paginate_links([
                'base' => esc_url_raw(add_query_arg('nl-page', '%#%', get_permalink())),
                'format' => '',
                'current' => $paged,
                'total' => $q->max_num_pages,
                'prev_text' => '←',
                'next_text' => '→',
                'type' => 'array',
            ]);
            if ($links) : ?>
            <nav class="ynl-pager"><?php echo implode('', $links); ?></nav>
            <?php endif; ?>
        </div>
    </div>
    <?php
    return (string) ob_get_clean();
}
