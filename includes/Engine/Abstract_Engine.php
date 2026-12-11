<?php

namespace DJS_Watermark\Engine;

defined('ABSPATH') || exit;

/**
 * Shared logic for watermark positioning and sizing.
 */
abstract class Abstract_Engine implements Engine_Interface {

    /**
     * Calculate watermark dimensions based on options.
     *
     * @param int   $img_w Image width.
     * @param int   $img_h Image height.
     * @param int   $wm_w  Original watermark width.
     * @param int   $wm_h  Original watermark height.
     * @param array $opts  Plugin options.
     * @return array [ width, height ]
     */
    protected function calculate_size(int $img_w, int $img_h, int $wm_w, int $wm_h, array $opts): array {
        $mode = $opts['size_mode'] ?? 'scaled';

        switch ($mode) {
            case 'original':
                return [$wm_w, $wm_h];

            case 'custom':
                $cw = (int) ($opts['custom_width'] ?? 200);
                $ch = (int) ($opts['custom_height'] ?? 0);
                if ($cw > 0 && $ch <= 0) {
                    $ch = (int) round($wm_h * ($cw / max($wm_w, 1)));
                } elseif ($ch > 0 && $cw <= 0) {
                    $cw = (int) round($wm_w * ($ch / max($wm_h, 1)));
                }
                return [max(1, $cw), max(1, $ch)];

            case 'scaled':
            default:
                $percent   = max(1, min(100, (int) ($opts['scale_percent'] ?? 30)));
                $target_w  = (int) round($img_w * $percent / 100);
                $ratio     = $target_w / max($wm_w, 1);
                $target_h  = (int) round($wm_h * $ratio);
                return [max(1, $target_w), max(1, $target_h)];
        }
    }

    /**
     * Calculate watermark position on the image.
     *
     * @param int   $img_w Image width.
     * @param int   $img_h Image height.
     * @param int   $wm_w  Watermark width (after sizing).
     * @param int   $wm_h  Watermark height (after sizing).
     * @param array $opts  Plugin options.
     * @return array [ x, y ]
     */
    protected function calculate_position(int $img_w, int $img_h, int $wm_w, int $wm_h, array $opts): array {
        $position = $opts['position'] ?? 'bottom-right';
        $off_x    = (int) ($opts['offset_x'] ?? 20);
        $off_y    = (int) ($opts['offset_y'] ?? 20);

        if (($opts['offset_unit'] ?? 'px') === 'percent') {
            $off_x = (int) round($img_w * $off_x / 100);
            $off_y = (int) round($img_h * $off_y / 100);
        }

        switch ($position) {
            case 'top-left':
                return [$off_x, $off_y];
            case 'top-center':
                return [(int) round(($img_w - $wm_w) / 2), $off_y];
            case 'top-right':
                return [$img_w - $wm_w - $off_x, $off_y];
            case 'middle-left':
                return [$off_x, (int) round(($img_h - $wm_h) / 2)];
            case 'middle-center':
                return [
                    (int) round(($img_w - $wm_w) / 2),
                    (int) round(($img_h - $wm_h) / 2),
                ];
            case 'middle-right':
                return [$img_w - $wm_w - $off_x, (int) round(($img_h - $wm_h) / 2)];
            case 'bottom-left':
                return [$off_x, $img_h - $wm_h - $off_y];
            case 'bottom-center':
                return [(int) round(($img_w - $wm_w) / 2), $img_h - $wm_h - $off_y];
            case 'bottom-right':
            default:
                return [$img_w - $wm_w - $off_x, $img_h - $wm_h - $off_y];
        }
    }

    /**
     * Get MIME type of a file.
     */
    protected function get_mime(string $path): string {
        $info = wp_check_filetype($path);
        return $info['type'] ?? '';
    }

    /**
     * Map opacity 0-100 to a normalized float 0.0-1.0.
     */
    protected function normalize_opacity(int $opacity): float {
        return max(0.0, min(1.0, $opacity / 100.0));
    }

    /**
     * Parse hex color to RGBA array.
     */
    protected function hex_to_rgba(string $hex): array {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        return [
            'r' => hexdec(substr($hex, 0, 2)),
            'g' => hexdec(substr($hex, 2, 2)),
            'b' => hexdec(substr($hex, 4, 2)),
            'a' => 255,
        ];
    }
}
