<?php

/**
 * Uninstall DJS Watermark.
 *
 * Removes plugin options. Backup files are NOT deleted for safety.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('djs_watermark_options');

// Clean up post meta in a single query.
global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_djs_watermarked', '_djs_watermarked_sizes', '_djs_watermark_id')"
);
