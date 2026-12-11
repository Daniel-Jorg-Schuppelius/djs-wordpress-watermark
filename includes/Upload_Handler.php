<?php

namespace DJS_Watermark;

defined('ABSPATH') || exit;

/**
 * Handles automatic watermarking on upload and manual apply/remove.
 */
class Upload_Handler {

    /**
     * Pseudo size for metadata['original_image']: WordPress keeps the untouched upload of big
     * images next to the "-scaled" copy that "full" points to. It is marked together with "full",
     * otherwise the original stays downloadable without watermark under its old address.
     */
    public const ORIGINAL = 'original';

    /**
     * Tolerance (seconds) between the clock of PHP and the file system when deciding whether
     * a backup is older than its attachment.
     */
    private const BACKUP_CLOCK_TOLERANCE = 60;

    public function __construct() {
        // Hook into upload process.
        add_filter('wp_generate_attachment_metadata', [$this, 'on_upload'], 10, 2);

        // Cleanup backup on attachment deletion.
        add_action('delete_attachment', [$this, 'on_delete']);
    }

    /**
     * Automatically apply watermark after upload (if enabled).
     */
    public function on_upload(array $metadata, int $attachment_id): array {
        $plugin = djs_watermark();
        $opts   = $plugin->options;

        // "Wasserzeichen-System aktivieren" switched off stops the automatic run as well.
        if (empty($opts['watermark_enabled']) || empty($opts['auto_watermark'])) {
            return $metadata;
        }

        // Check if this is an image.
        $mime = get_post_mime_type($attachment_id);
        if (! $this->is_supported_mime($mime)) {
            return $metadata;
        }

        // Post type filter – skip images without matching parent.
        if (! empty($opts['post_types'])) {
            $parent_id = wp_get_post_parent_id($attachment_id);
            if (! $parent_id) {
                return $metadata;
            }
            $parent_type = get_post_type($parent_id);
            if (! in_array($parent_type, $opts['post_types'], true)) {
                return $metadata;
            }
        }

        // Allow skipping via filter.
        if (! apply_filters('djs_watermark_should_apply', true, $attachment_id)) {
            return $metadata;
        }

        $this->apply_watermark($attachment_id, $metadata);

        return $metadata;
    }

    /**
     * Apply watermark to an attachment.
     */
    public function apply_watermark(int $attachment_id, ?array $metadata = null): bool {
        $plugin = djs_watermark();
        $opts   = $plugin->options;

        if (null === $metadata) {
            $metadata = wp_get_attachment_metadata($attachment_id);
        }

        if (! $metadata || empty($metadata['file'])) {
            return false;
        }

        $upload_dir = wp_upload_dir();
        $base_dir   = $upload_dir['basedir'];

        // Build watermark config.
        $watermark = $this->build_watermark_config($opts);
        if (! $watermark) {
            return false;
        }

        $engine = $plugin->engine();
        $sizes  = $this->sizes_to_mark((array) ($opts['image_sizes'] ?? ['full']), $metadata);
        $success = false;

        do_action('djs_watermark_before_apply', $attachment_id);

        foreach ($sizes as $size) {
            $file_path = $this->get_size_file_path($size, $metadata, $base_dir);

            if (! $file_path || ! file_exists($file_path)) {
                continue;
            }

            // Skip if already watermarked.
            $marked = get_post_meta($attachment_id, '_djs_watermarked_sizes', true);
            $marked = is_array($marked) ? $marked : [];
            if (in_array($size, $marked, true)) {
                continue;
            }

            // Create backup – skip watermarking if backup fails.
            if (! empty($opts['backup_enabled'])) {
                if (! $this->backup_file($file_path, $base_dir, $plugin->backup_dir(), $this->attachment_time($attachment_id))) {
                    continue;
                }
            }

            do_action('djs_watermark_before_apply_size', $attachment_id, $size);

            if ($engine->apply($file_path, $watermark, $opts)) {
                $marked[] = $size;
                update_post_meta($attachment_id, '_djs_watermarked_sizes', $marked);
                $success = true;
            }

            do_action('djs_watermark_after_apply_size', $attachment_id, $size);
        }

        if ($success) {
            update_post_meta($attachment_id, '_djs_watermarked', 1);
            update_post_meta($attachment_id, '_djs_watermark_id', (int) ($opts['watermark_image_id'] ?? 0));
        }

        do_action('djs_watermark_after_apply', $attachment_id, $success);

        return $success;
    }

    /**
     * Remove watermark by restoring from backup.
     */
    public function remove_watermark(int $attachment_id): bool {
        $plugin   = djs_watermark();
        $metadata = wp_get_attachment_metadata($attachment_id);

        if (! $metadata || empty($metadata['file'])) {
            return false;
        }

        $upload_dir = wp_upload_dir();
        $base_dir   = $upload_dir['basedir'];
        $backup_dir = $plugin->backup_dir(false);
        $sizes      = get_post_meta($attachment_id, '_djs_watermarked_sizes', true);
        $sizes      = is_array($sizes) ? $sizes : [];
        $restored   = false;

        foreach ($sizes as $size) {
            $file_path = $this->get_size_file_path($size, $metadata, $base_dir);
            if (! $file_path) {
                continue;
            }

            $relative    = str_replace($base_dir, '', $file_path);
            $backup_path = $backup_dir . $relative;

            if (file_exists($backup_path)) {
                // wp_delete_file is too aggressive here, use copy + unlink.
                if (copy($backup_path, $file_path)) {
                    wp_delete_file($backup_path);
                    $restored = true;
                }
            }
        }

        if ($restored) {
            delete_post_meta($attachment_id, '_djs_watermarked');
            delete_post_meta($attachment_id, '_djs_watermarked_sizes');
            delete_post_meta($attachment_id, '_djs_watermark_id');
        }

        return $restored;
    }

    /**
     * Get file path for a specific image size.
     */
    private function get_size_file_path(string $size, array $metadata, string $base_dir): ?string {
        if ($size === 'full') {
            return $base_dir . '/' . $metadata['file'];
        }

        // Untouched upload of a big image ("full" is then the -scaled copy), same folder.
        if ($size === self::ORIGINAL) {
            if (empty($metadata['original_image'])) {
                return null;
            }
            return $base_dir . '/' . dirname($metadata['file']) . '/' . wp_basename($metadata['original_image']);
        }

        if (isset($metadata['sizes'][$size]['file'])) {
            $dir = dirname($metadata['file']);
            return $base_dir . '/' . $dir . '/' . $metadata['sizes'][$size]['file'];
        }

        return null;
    }

    /**
     * Build watermark config from options.
     */
    private function build_watermark_config(array $opts): ?array {
        $type = $opts['watermark_type'] ?? 'image';

        if ($type === 'text') {
            if (empty($opts['text_content'])) {
                return null;
            }
            return [
                'type'              => 'text',
                'text'              => $opts['text_content'],
                'text_font'         => $opts['text_font'] ?? 'arial',
                'text_size'         => $opts['text_size'] ?? 24,
                'text_color'        => $opts['text_color'] ?? '#ffffff',
                'text_shadow'       => $opts['text_shadow'] ?? false,
                'text_shadow_color' => $opts['text_shadow_color'] ?? '#000000',
            ];
        }

        // Image watermark.
        $wm_id = (int) ($opts['watermark_image_id'] ?? 0);
        if (! $wm_id) {
            return null;
        }

        $path = get_attached_file($wm_id);
        if (! $path || ! file_exists($path)) {
            return null;
        }

        // Verify path is within uploads directory.
        $upload_dir    = wp_upload_dir();
        $realpath      = realpath($path);
        $uploads_real  = realpath($upload_dir['basedir']);
        if (! $realpath || ! $uploads_real || strpos($realpath, $uploads_real) !== 0) {
            error_log('DJS Watermark: Watermark path outside upload dir: ' . $path);
            return null;
        }

        return [
            'type'       => 'image',
            'image_path' => $realpath,
            'image_id'   => $wm_id,
        ];
    }

    /**
     * Sizes to mark: the configured ones, plus the untouched original whenever "full" is
     * marked and WordPress keeps such an original (big images, metadata['original_image']).
     */
    private function sizes_to_mark(array $sizes, array $metadata): array {
        $sizes = array_values(array_unique(array_map('strval', $sizes)));
        if (in_array('full', $sizes, true) && ! empty($metadata['original_image']) && ! in_array(self::ORIGINAL, $sizes, true)) {
            $sizes[] = self::ORIGINAL;
        }
        return $sizes;
    }

    /**
     * Upload time of the attachment as a Unix timestamp (0 if unknown).
     */
    private function attachment_time(int $attachment_id): int {
        $time = get_post_time('U', true, $attachment_id);
        return is_numeric($time) ? (int) $time : 0;
    }

    /**
     * Backup a file preserving directory structure.
     *
     * Only called for a size that is not watermarked yet. An existing backup is kept: after an
     * uninstall (post meta removed, backups kept on purpose) the image may already carry a
     * watermark, and the backup is then the only clean copy. A backup that is older than the
     * attachment itself cannot belong to it, though - it is left over from an earlier file with
     * the same name - and is replaced by the current image.
     *
     * @param int $attachment_time Upload time of the attachment (0 = unknown, never replace).
     */
    private function backup_file(string $file_path, string $base_dir, string $backup_dir, int $attachment_time = 0): bool {
        $relative = substr($file_path, strlen($base_dir));
        if (! $relative || $relative === $file_path) {
            error_log('DJS Watermark: File not in upload dir: ' . $file_path);
            return false;
        }

        $backup_path     = $backup_dir . $relative;
        $backup_file_dir = dirname($backup_path);

        if (! is_dir($backup_file_dir)) {
            wp_mkdir_p($backup_file_dir);
        }

        if (file_exists($backup_path) && ! $this->is_stale_backup($backup_path, $attachment_time)) {
            return true;
        }

        if (! copy($file_path, $backup_path)) {
            error_log('DJS Watermark: Backup failed for ' . $file_path);
            return false;
        }

        return true;
    }

    /**
     * True if the backup was written before the attachment existed (with clock tolerance).
     */
    private function is_stale_backup(string $backup_path, int $attachment_time): bool {
        if ($attachment_time <= 0) {
            return false;
        }
        clearstatcache(true, $backup_path);
        $mtime = filemtime($backup_path);
        return $mtime !== false && $mtime < $attachment_time - self::BACKUP_CLOCK_TOLERANCE;
    }

    /**
     * Remove backup files when attachment is deleted.
     */
    public function on_delete(int $attachment_id): void {
        $metadata = wp_get_attachment_metadata($attachment_id);
        if (! $metadata || empty($metadata['file'])) {
            return;
        }

        $backup_dir = djs_watermark()->backup_dir(false);
        if (! is_dir($backup_dir)) {
            return;
        }

        // Delete full and the untouched original.
        $relative = $metadata['file'];
        $dir      = dirname($relative);
        $files    = [$relative];
        if (! empty($metadata['original_image'])) {
            $files[] = $dir . '/' . wp_basename($metadata['original_image']);
        }

        // Delete sizes.
        if (! empty($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $size_data) {
                if (! empty($size_data['file'])) {
                    $files[] = $dir . '/' . $size_data['file'];
                }
            }
        }

        foreach ($files as $file) {
            $backup_path = $backup_dir . '/' . $file;
            if (file_exists($backup_path)) {
                wp_delete_file($backup_path);
            }
        }
    }

    /**
     * Check supported MIME types.
     */
    private function is_supported_mime(string $mime): bool {
        return in_array($mime, \DJS_Watermark::SUPPORTED_MIMES, true);
    }
}
