<?php

namespace DJS_Watermark\Admin;

defined('ABSPATH') || exit;

/**
 * Handles bulk watermark apply/remove via AJAX.
 */
class Bulk_Actions {

    public function __construct() {
        add_action('wp_ajax_djs_watermark_bulk', [$this, 'handle_bulk']);

        // Media Library list-table bulk actions.
        add_filter('bulk_actions-upload', [$this, 'register_bulk_actions']);
        add_filter('handle_bulk_actions-upload', [$this, 'handle_media_bulk'], 10, 3);
        add_action('admin_notices', [$this, 'bulk_admin_notice']);
    }

    /**
     * Add watermark options to Media Library bulk-actions dropdown.
     */
    public function register_bulk_actions(array $actions): array {
        $actions['djs_wm_apply']  = __('Wasserzeichen anwenden', 'djs-watermark');
        $actions['djs_wm_remove'] = __('Wasserzeichen entfernen', 'djs-watermark');
        return $actions;
    }

    /**
     * Handle Media Library bulk action.
     */
    public function handle_media_bulk(string $redirect_url, string $action, array $post_ids): string {
        if (! in_array($action, ['djs_wm_apply', 'djs_wm_remove'], true)) {
            return $redirect_url;
        }

        if (! current_user_can('upload_files')) {
            return $redirect_url;
        }

        $handler   = djs_watermark()->upload_handler();
        $processed = 0;

        foreach ($post_ids as $id) {
            $id   = (int) $id;

            // WordPress passes the IDs of the request unchecked - only images the user may edit.
            if ($id <= 0 || ! current_user_can('edit_post', $id)) {
                continue;
            }

            $mime = get_post_mime_type($id);

            if (! in_array($mime, \DJS_Watermark::SUPPORTED_MIMES, true)) {
                continue;
            }

            if ($action === 'djs_wm_apply') {
                if ($handler->apply_watermark($id)) {
                    $processed++;
                }
            } else {
                if ($handler->remove_watermark($id)) {
                    $processed++;
                }
            }
        }

        return add_query_arg([
            'djs_wm_bulk'      => $action === 'djs_wm_apply' ? 'applied' : 'removed',
            'djs_wm_processed' => $processed,
        ], $redirect_url);
    }

    /**
     * Show admin notice after Media Library bulk action.
     */
    public function bulk_admin_notice(): void {
        if (empty($_GET['djs_wm_bulk'])) {
            return;
        }

        $type      = sanitize_key($_GET['djs_wm_bulk']);
        $processed = (int) ($_GET['djs_wm_processed'] ?? 0);

        if ($type === 'applied') {
            $message = sprintf(
                _n(
                    'Wasserzeichen auf %d Bild angewendet.',
                    'Wasserzeichen auf %d Bilder angewendet.',
                    $processed,
                    'djs-watermark'
                ),
                $processed
            );
        } else {
            $message = sprintf(
                _n(
                    'Wasserzeichen von %d Bild entfernt.',
                    'Wasserzeichen von %d Bildern entfernt.',
                    $processed,
                    'djs-watermark'
                ),
                $processed
            );
        }

        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($message));
    }

    /**
     * AJAX handler for bulk watermark operations.
     */
    public function handle_bulk(): void {
        check_ajax_referer('djs_watermark_nonce', '_nonce');

        if (! current_user_can('manage_options')) {
            wp_send_json_error(__('Keine Berechtigung.', 'djs-watermark'));
        }

        $action = sanitize_key($_POST['bulk_action'] ?? '');

        if (! in_array($action, ['apply', 'remove'], true)) {
            wp_send_json_error(__('Ungültige Aktion.', 'djs-watermark'));
        }

        // Collect all IDs first, then work through them in batches. Paging with an offset
        // over the live query skips images: "remove" takes processed images out of the
        // result (meta _djs_watermarked), so every page would start too far.
        $args = [
            'post_type'              => 'attachment',
            'post_mime_type'         => \DJS_Watermark::SUPPORTED_MIMES,
            'post_status'            => 'inherit',
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        if ($action === 'remove') {
            // Only get watermarked images.
            $args['meta_query'] = [
                [
                    'key'   => '_djs_watermarked',
                    'value' => '1',
                ],
            ];
        }

        $handler   = djs_watermark()->upload_handler();
        $processed = 0;

        foreach (array_chunk(array_map('intval', (array) get_posts($args)), 200) as $ids) {
            // Reset time limit per batch.
            if (function_exists('set_time_limit')) {
                set_time_limit(60);
            }

            foreach ($ids as $id) {
                if (! current_user_can('edit_post', $id)) {
                    continue;
                }
                if ($action === 'apply') {
                    if ($handler->apply_watermark($id)) {
                        $processed++;
                    }
                } else {
                    if ($handler->remove_watermark($id)) {
                        $processed++;
                    }
                }
            }

            // Free memory.
            wp_cache_flush_runtime();
        }

        wp_send_json_success([
            'processed' => $processed,
        ]);
    }
}
