<?php
/**
 * Newsletter and newsletter-list pages on a classic theme: the theme's header and footer, and the block's own
 * layout full width between them (no sidebar, no theme title band, no related posts or comments).
 */

defined('ABSPATH') || exit;

get_header();
?>
<div class="main ynl-main">
<?php
while (have_posts()) {
    the_post();
    the_content();
}
?>
</div>
<?php
get_footer();
