<?php
/**
 * Plugin Name:       Newsletters
 * Description:       Weekly parish newsletters: a one-form upload (Word files become PDFs), a newsletter page that
 *                    reads properly on phones, and a month-by-month list.
 * Version:           9999.dev
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            YingaTech
 * Text Domain:       yinga-newsletters
 * Update URI:        https://github.com/YingaTech/wordpress-newsletters
 */

defined('ABSPATH') || exit;

// Date versions, stamped by the Release workflow; 9999.dev in git so a copy deployed from a branch is never
// replaced by a release while it's being tried (same scheme as the TrackOps plugin).
define('YNL_VERSION', '9999.dev');
define('YNL_FILE', __FILE__);
define('YNL_DIR', plugin_dir_path(__FILE__));
define('YNL_URL', plugin_dir_url(__FILE__));

/** Post meta: the Sunday the newsletter is for (Y-m-d), and its files as [['label' => ..., 'id' => attachment ID]]. */
const YNL_META_DATE = '_ynl_date';
const YNL_META_FILES = '_ynl_files';
const YNL_META_EXTRAS = '_ynl_extras';

require_once YNL_DIR . 'includes/liturgy.php';
require_once YNL_DIR . 'includes/settings.php';
require_once YNL_DIR . 'includes/newsletters.php';
require_once YNL_DIR . 'includes/convert.php';
require_once YNL_DIR . 'includes/admin.php';
require_once YNL_DIR . 'includes/render.php';
require_once YNL_DIR . 'includes/migrate.php';
require_once YNL_DIR . 'includes/updates.php';

register_activation_hook(__FILE__, function () {
    ynl_category_id(); // creates the Newsletters category if it isn't there
});

/** Asset URL with its file's mtime as the version, so edits bust caches without a version bump. */
function ynl_asset(string $path): array
{
    $file = YNL_DIR . $path;

    return [YNL_URL . $path, file_exists($file) ? (string) filemtime($file) : YNL_VERSION];
}
