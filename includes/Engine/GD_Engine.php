<?php

namespace DJS_Watermark\Engine;

defined('ABSPATH') || exit;

/**
 * GD-based watermark engine – improved alpha compositing.
 *
 * Uses batch alpha operations instead of pixel-by-pixel when possible.
 */
class GD_Engine extends Abstract_Engine {

    public function name(): string {
        return 'gd';
    }

    public function is_available(): bool {
        return extension_loaded('gd');
    }

    public function apply(string $image_path, array $watermark, array $options): bool {
        if (! $this->is_available()) {
            return false;
        }

        $mime  = $this->get_mime($image_path);
        $image = $this->load_image($image_path, $mime);

        if (! $image) {
            return false;
        }

        $type = $watermark['type'] ?? 'image';

        if ($type === 'text') {
            $wm = $this->create_text_watermark($watermark, $options, $image);
        } else {
            $wm = $this->create_image_watermark($watermark, $options, $image);
        }

        if (! $wm) {
            imagedestroy($image);
            return false;
        }

        $img_w = imagesx($image);
        $img_h = imagesy($image);
        $wm_w  = imagesx($wm);
        $wm_h  = imagesy($wm);

        [$x, $y] = $this->calculate_position($img_w, $img_h, $wm_w, $wm_h, $options);
        $x = max(0, $x);
        $y = max(0, $y);

        // Composite watermark onto image with proper alpha blending.
        $opacity = (int) ($options['opacity'] ?? 100);
        $this->composite_alpha($image, $wm, $x, $y, $opacity);

        imagedestroy($wm);

        $result = $this->save_image($image, $image_path, $mime, (int) ($options['image_quality'] ?? 90));
        imagedestroy($image);

        return $result;
    }

    /**
     * Load GD image from file.
     *
     * @return \GdImage|resource|false
     */
    private function load_image(string $path, string $mime) {
        switch ($mime) {
            case 'image/jpeg':
            case 'image/pjpeg':
                return imagecreatefromjpeg($path);
            case 'image/png':
                $img = imagecreatefrompng($path);
                if ($img) {
                    imagealphablending($img, true);
                    imagesavealpha($img, true);
                }
                return $img;
            case 'image/webp':
                $img = imagecreatefromwebp($path);
                if ($img) {
                    imagealphablending($img, true);
                    imagesavealpha($img, true);
                }
                return $img;
            case 'image/gif':
                $img = imagecreatefromgif($path);
                if ($img) {
                    imagealphablending($img, true);
                    imagesavealpha($img, true);
                }
                return $img;
            default:
                return false;
        }
    }

    /**
     * Save GD image to file.
     */
    private function save_image($image, string $path, string $mime, int $quality): bool {
        switch ($mime) {
            case 'image/jpeg':
            case 'image/pjpeg':
                return imagejpeg($image, $path, $quality);
            case 'image/png':
                imagesavealpha($image, true);
                $png_quality = (int) round(9 - ($quality * 9 / 100));
                return imagepng($image, $path, $png_quality);
            case 'image/webp':
                return imagewebp($image, $path, $quality);
            case 'image/gif':
                return imagegif($image, $path);
            default:
                return false;
        }
    }

    /**
     * Create watermark from an image file.
     *
     * @return \GdImage|resource|false
     */
    private function create_image_watermark(array $watermark, array $options, $target) {
        $wm_path = $watermark['image_path'] ?? '';
        if (! $wm_path || ! file_exists($wm_path)) {
            return false;
        }

        $wm_mime = $this->get_mime($wm_path);
        $wm      = $this->load_image($wm_path, $wm_mime);

        if (! $wm) {
            return false;
        }

        // Ensure alpha blending off for manipulation, save alpha on.
        imagealphablending($wm, false);
        imagesavealpha($wm, true);

        $orig_w = imagesx($wm);
        $orig_h = imagesy($wm);

        [$new_w, $new_h] = $this->calculate_size(
            imagesx($target),
            imagesy($target),
            $orig_w,
            $orig_h,
            $options
        );

        // Resize if needed.
        if ($new_w !== $orig_w || $new_h !== $orig_h) {
            $resized = $this->create_true_color($new_w, $new_h);
            imagecopyresampled($resized, $wm, 0, 0, 0, 0, $new_w, $new_h, $orig_w, $orig_h);
            imagedestroy($wm);
            $wm = $resized;
        }

        return $wm;
    }

    /**
     * Create text watermark.
     *
     * @return \GdImage|resource|false
     */
    private function create_text_watermark(array $watermark, array $options, $target) {
        $text      = $watermark['text'] ?? '';
        if (empty($text)) {
            return false;
        }

        $font_size = (int) ($watermark['text_size'] ?? 24);
        $color_hex = $watermark['text_color'] ?? '#ffffff';
        $font_file = $this->resolve_font($watermark['text_font'] ?? 'arial');

        // Measure text bounding box.
        $bbox = imagettfbbox($font_size, 0, $font_file, $text);
        if (! $bbox) {
            return false;
        }

        $text_w = abs($bbox[4] - $bbox[0]);
        $text_h = abs($bbox[5] - $bbox[1]);
        $pad    = (int) ceil($font_size * 0.3);

        $canvas_w = $text_w + $pad * 2;
        $canvas_h = $text_h + $pad * 2;

        $wm = $this->create_true_color($canvas_w, $canvas_h);

        $rgba  = $this->hex_to_rgba($color_hex);
        $color = imagecolorallocatealpha($wm, $rgba['r'], $rgba['g'], $rgba['b'], 0);

        // Draw shadow if enabled.
        if (! empty($watermark['text_shadow'])) {
            $shadow_hex  = $watermark['text_shadow_color'] ?? '#000000';
            $srgba       = $this->hex_to_rgba($shadow_hex);
            $shadow_color = imagecolorallocatealpha($wm, $srgba['r'], $srgba['g'], $srgba['b'], 32);
            imagealphablending($wm, true);
            imagettftext($wm, $font_size, 0, $pad + 2, $pad + $text_h + 2, $shadow_color, $font_file, $text);
            imagealphablending($wm, false);
        }

        imagealphablending($wm, true);
        imagettftext($wm, $font_size, 0, $pad, $pad + $text_h, $color, $font_file, $text);
        imagealphablending($wm, false);

        // Resize if needed.
        $orig_w = $canvas_w;
        $orig_h = $canvas_h;
        [$new_w, $new_h] = $this->calculate_size(
            imagesx($target),
            imagesy($target),
            $orig_w,
            $orig_h,
            $options
        );

        if ($new_w !== $orig_w || $new_h !== $orig_h) {
            $resized = $this->create_true_color($new_w, $new_h);
            imagecopyresampled($resized, $wm, 0, 0, 0, 0, $new_w, $new_h, $orig_w, $orig_h);
            imagedestroy($wm);
            $wm = $resized;
        }

        return $wm;
    }

    /**
     * Composite watermark onto image with alpha support.
     *
     * Instead of pixel-by-pixel opacity, we pre-multiply the watermark's
     * alpha channel first, then use imagecopy with alphablending enabled.
     *
     * For <100% opacity, we modify the watermark's alpha channel in bulk
     * using imagefilter or a scanline approach (much faster than per-pixel).
     */
    private function composite_alpha($image, $wm, int $x, int $y, int $opacity): void {
        $wm_w = imagesx($wm);
        $wm_h = imagesy($wm);

        // Pre-multiply watermark alpha if opacity < 100%.
        if ($opacity < 100) {
            $this->adjust_watermark_alpha($wm, $opacity);
        }

        // Enable alpha blending on target – this makes imagecopy
        // properly blend the watermark's alpha channel.
        imagealphablending($image, true);

        // Copy watermark over image. With alphablending ON, GD uses the
        // watermark pixel's alpha for proper compositing.
        imagecopy($image, $wm, $x, $y, 0, 0, $wm_w, $wm_h);
    }

    /**
     * Adjust watermark alpha channel by scaling each pixel's alpha.
     *
     * This is still per-pixel but operates only on the watermark
     * (typically much smaller than the target image).
     */
    private function adjust_watermark_alpha($wm, int $opacity): void {
        $w     = imagesx($wm);
        $h     = imagesy($wm);
        $scale = $opacity / 100.0;

        imagealphablending($wm, false);
        imagesavealpha($wm, true);

        // Cache for allocated colors (reduces repeated allocations).
        $cache = [];

        for ($py = 0; $py < $h; $py++) {
            for ($px = 0; $px < $w; $px++) {
                $rgba  = imagecolorat($wm, $px, $py);
                $alpha = ($rgba >> 24) & 0x7F;

                // Skip fully transparent pixels (alpha 127).
                if ($alpha === 127) {
                    continue;
                }

                // GD alpha: 0 = opaque, 127 = transparent.
                // Scale the opaque portion.
                $opaque_amount = 127 - $alpha;
                $new_opaque    = (int) round($opaque_amount * $scale);
                $new_alpha     = 127 - $new_opaque;

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $key = ($r << 24) | ($g << 16) | ($b << 8) | $new_alpha;

                if (! isset($cache[$key])) {
                    $cache[$key] = imagecolorallocatealpha($wm, $r, $g, $b, $new_alpha);
                }

                imagesetpixel($wm, $px, $py, $cache[$key]);
            }
        }
    }

    /**
     * Create a true-color image with transparency.
     *
     * @return \GdImage|resource
     */
    private function create_true_color(int $w, int $h) {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $transparent);
        return $img;
    }

    /**
     * Resolve a font name to a file path.
     */
    private function resolve_font(string $name): string {
        $fonts_dir = DJS_WATERMARK_DIR . 'assets/fonts/';
        $map       = [
            'roboto'          => 'Roboto-Regular.ttf',
            'open-sans'       => 'OpenSans-Regular.ttf',
            'lato'            => 'Lato-Regular.ttf',
            'merriweather'    => 'Merriweather-Regular.ttf',
            'ubuntu'          => 'Ubuntu-Regular.ttf',
            'dosis'           => 'Dosis-Regular.ttf',
            'libre-baskerville' => 'LibreBaskerville-Regular.ttf',
            'caveat'          => 'Caveat-Regular.ttf',
        ];

        $file = $map[$name] ?? $name;
        if (file_exists($file)) {
            return $file;
        }

        $full = $fonts_dir . $file;
        if (file_exists($full)) {
            return $full;
        }

        return $fonts_dir . 'Roboto-Regular.ttf';
    }
}
