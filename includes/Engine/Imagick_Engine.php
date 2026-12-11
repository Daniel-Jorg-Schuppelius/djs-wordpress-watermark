<?php

namespace DJS_Watermark\Engine;

use Imagick;
use ImagickDraw;
use ImagickPixel;

defined('ABSPATH') || exit;

/**
 * Imagick-based watermark engine with proper alpha compositing.
 */
class Imagick_Engine extends Abstract_Engine {

    public function name(): string {
        return 'imagick';
    }

    public function is_available(): bool {
        return extension_loaded('imagick') && class_exists('Imagick');
    }

    public function apply(string $image_path, array $watermark, array $options): bool {
        if (! $this->is_available()) {
            return false;
        }

        try {
            $image = new Imagick($image_path);

            // Ensure the target has a fully opaque alpha channel.
            // ALPHACHANNEL_ACTIVATE on JPEGs creates alpha=0 (transparent) → black output.
            // ALPHACHANNEL_OPAQUE sets every pixel to full opacity, which is safe for all formats.
            if (! $image->getImageAlphaChannel()) {
                $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_OPAQUE);
            }

            $type = $watermark['type'] ?? 'image';

            if ($type === 'text') {
                $wm_img = $this->create_text_watermark($watermark, $options, $image);
            } else {
                $wm_img = $this->create_image_watermark($watermark, $options, $image);
            }

            if (! $wm_img) {
                $image->destroy();
                return false;
            }

            // Calculate position.
            $img_w = $image->getImageWidth();
            $img_h = $image->getImageHeight();
            $wm_w  = $wm_img->getImageWidth();
            $wm_h  = $wm_img->getImageHeight();

            [$x, $y] = $this->calculate_position($img_w, $img_h, $wm_w, $wm_h, $options);

            // Clamp position.
            $x = max(0, $x);
            $y = max(0, $y);

            // Choose composite operator.
            $composite_op = $this->get_composite_op($options['composite_mode'] ?? 'over');

            // Composite watermark onto image.
            // Use default channel handling – CHANNEL_ALL can corrupt the
            // target's alpha on formats without native alpha (JPEG).
            $image->compositeImage($wm_img, $composite_op, $x, $y);

            $wm_img->destroy();

            // Set output quality.
            $quality = (int) ($options['image_quality'] ?? 90);
            $mime    = $this->get_mime($image_path);

            if ($mime === 'image/jpeg' || $mime === 'image/pjpeg') {
                $image->setImageCompressionQuality($quality);
                $image->setInterlaceScheme(Imagick::INTERLACE_JPEG);
            } elseif ($mime === 'image/png') {
                // PNG compression: map quality 0-100 → 9-0.
                $png_quality = (int) round(9 - ($quality * 9 / 100));
                $image->setImageCompressionQuality($png_quality);
            } elseif ($mime === 'image/webp') {
                $image->setImageCompressionQuality($quality);
            } elseif ($mime === 'image/gif') {
                // GIF: no quality setting, just write.
            }

            // Preserve color profiles before write.
            $profiles = $image->getImageProfiles('icc', true);

            $image->stripImage();

            // Restore ICC profile if present.
            if (! empty($profiles)) {
                foreach ($profiles as $name => $data) {
                    $image->profileImage($name, $data);
                }
            }

            $image->writeImage($image_path);
            $image->destroy();

            return true;
        } catch (\ImagickException $e) {
            error_log('DJS Watermark Imagick Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Create watermark from an image file with proper alpha handling.
     */
    private function create_image_watermark(array $watermark, array $options, Imagick $target): ?Imagick {
        $wm_path = $watermark['image_path'] ?? '';
        if (! $wm_path || ! file_exists($wm_path)) {
            return null;
        }

        $wm = new Imagick($wm_path);

        // Ensure alpha channel is active.
        $wm->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

        // Resize watermark.
        $orig_w = $wm->getImageWidth();
        $orig_h = $wm->getImageHeight();
        [$new_w, $new_h] = $this->calculate_size(
            $target->getImageWidth(),
            $target->getImageHeight(),
            $orig_w,
            $orig_h,
            $options
        );

        if ($new_w !== $orig_w || $new_h !== $orig_h) {
            // Use lighter filter for small watermarks.
            $filter = ($new_w > 100 || $new_h > 100)
                ? Imagick::FILTER_LANCZOS
                : Imagick::FILTER_TRIANGLE;
            $wm->resizeImage($new_w, $new_h, $filter, 1);
        }

        // Apply opacity.
        $opacity = $this->normalize_opacity((int) ($options['opacity'] ?? 100));
        if ($opacity < 1.0) {
            $this->apply_opacity($wm, $opacity);
        }

        return $wm;
    }

    /**
     * Apply opacity to a watermark image preserving existing alpha.
     *
     * Uses evaluateImage on the alpha channel to multiply existing alpha
     * values by the opacity factor. This correctly handles semi-transparent
     * watermark pixels – their alpha is scaled proportionally.
     */
    private function apply_opacity(Imagick $wm, float $opacity): void {
        // evaluateImage MULTIPLY on alpha channel:
        // Each pixel's alpha = current_alpha * opacity
        // This preserves relative transparency differences.
        $wm->evaluateImage(
            Imagick::EVALUATE_MULTIPLY,
            $opacity,
            Imagick::CHANNEL_ALPHA
        );
    }

    /**
     * Create text watermark.
     */
    private function create_text_watermark(array $watermark, array $options, Imagick $target): ?Imagick {
        $text = $watermark['text'] ?? '';
        if (empty($text)) {
            return null;
        }

        $font_size = (int) ($watermark['text_size'] ?? 24);
        $color     = $watermark['text_color'] ?? '#ffffff';
        $font      = $this->resolve_font($watermark['text_font'] ?? 'arial');

        $draw = new ImagickDraw();
        $draw->setFont($font);
        $draw->setFontSize($font_size);
        $draw->setFillColor(new ImagickPixel($color));
        $draw->setTextAntiAlias(true);

        // Measure text.
        $metrics = $target->queryFontMetrics($draw, $text);
        $text_w  = (int) ceil($metrics['textWidth']);
        $text_h  = (int) ceil($metrics['textHeight']);

        // Add padding.
        $pad = (int) ceil($font_size * 0.3);
        $canvas_w = $text_w + $pad * 2;
        $canvas_h = $text_h + $pad * 2;

        // Create transparent canvas.
        $wm = new Imagick();
        $wm->newImage($canvas_w, $canvas_h, new ImagickPixel('transparent'));
        $wm->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);
        $wm->setImageFormat('png');

        // Draw shadow if enabled.
        if (! empty($watermark['text_shadow'])) {
            $shadow_color = $watermark['text_shadow_color'] ?? '#000000';
            $shadow_draw  = clone $draw;
            $shadow_draw->setFillColor(new ImagickPixel($shadow_color));
            $wm->annotateImage($shadow_draw, $pad + 2, $pad + (int) $metrics['ascender'] + 2, 0, $text);
            $shadow_draw->destroy();
        }

        // Draw text.
        $wm->annotateImage($draw, $pad, $pad + (int) $metrics['ascender'], 0, $text);
        $draw->destroy();

        // Scale watermark to target image if in scaled mode.
        $orig_w = $canvas_w;
        $orig_h = $canvas_h;
        [$new_w, $new_h] = $this->calculate_size(
            $target->getImageWidth(),
            $target->getImageHeight(),
            $orig_w,
            $orig_h,
            $options
        );

        if ($new_w !== $orig_w || $new_h !== $orig_h) {
            $wm->resizeImage($new_w, $new_h, Imagick::FILTER_LANCZOS, 1);
        }

        // Apply opacity.
        $opacity = $this->normalize_opacity((int) ($options['opacity'] ?? 100));
        if ($opacity < 1.0) {
            $this->apply_opacity($wm, $opacity);
        }

        return $wm;
    }

    /**
     * Get the Imagick composite operator for a mode name.
     */
    private function get_composite_op(string $mode): int {
        switch ($mode) {
            case 'multiply':
                return Imagick::COMPOSITE_MULTIPLY;
            case 'screen':
                return Imagick::COMPOSITE_SCREEN;
            case 'dissolve':
                return Imagick::COMPOSITE_DISSOLVE;
            case 'overlay':
                return Imagick::COMPOSITE_OVERLAY;
            case 'soft-light':
                return Imagick::COMPOSITE_SOFTLIGHT;
            case 'hard-light':
                return Imagick::COMPOSITE_HARDLIGHT;
            case 'over':
            default:
                return Imagick::COMPOSITE_OVER;
        }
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

        // Allow custom TTF path.
        if (file_exists($file)) {
            return $file;
        }

        $full = $fonts_dir . $file;
        if (file_exists($full)) {
            return $full;
        }

        // Fallback to system font.
        return 'Arial';
    }
}
