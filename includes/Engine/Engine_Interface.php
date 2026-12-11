<?php

namespace DJS_Watermark\Engine;

defined('ABSPATH') || exit;

/**
 * Interface for watermark engines.
 */
interface Engine_Interface {

    /**
     * Apply a watermark to an image file.
     *
     * @param string $image_path   Absolute path to the target image.
     * @param array  $watermark    Watermark config (type, image_path/text, opacity, etc.).
     * @param array  $options      Plugin options.
     * @return bool True on success.
     */
    public function apply(string $image_path, array $watermark, array $options): bool;

    /**
     * Get the engine name.
     */
    public function name(): string;

    /**
     * Check if the engine is available.
     */
    public function is_available(): bool;
}
