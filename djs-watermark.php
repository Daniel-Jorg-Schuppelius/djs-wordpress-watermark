<?php

/**
 * Plugin Name: DJS Watermark
 * Plugin URI: https://daniel-schuppelius.de/
 * Description: Hochwertige Wasserzeichen mit sauberem Alpha-Compositing. Imagick-first Engine mit GD-Fallback.
 * Version: 1.0.0
 * Author: Daniel Jossef Schupplius
 * Author URI: https://daniel-schuppelius.de/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: djs-watermark
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

defined('ABSPATH') || exit;

define('DJS_WATERMARK_VERSION', '1.0.0');
define('DJS_WATERMARK_FILE', __FILE__);
define('DJS_WATERMARK_DIR', plugin_dir_path(__FILE__));
define('DJS_WATERMARK_URL', plugin_dir_url(__FILE__));
define('DJS_WATERMARK_BASENAME', plugin_basename(__FILE__));

/**
 * Autoloader for DJS_Watermark classes.
 */
spl_autoload_register(function ($class) {
    $prefix = 'DJS_Watermark\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file     = DJS_WATERMARK_DIR . 'includes/' . str_replace('\\', '/', $relative) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Main plugin class – singleton.
 */
final class DJS_Watermark {

    private static ?self $instance = null;

    /** @var array Plugin options. */
    public array $options = [];

    /** Cached engine instance. */
    private ?DJS_Watermark\Engine\Engine_Interface $cached_engine = null;

    /** Supported MIME types for watermarking. */
    public const SUPPORTED_MIMES = [
        'image/jpeg',
        'image/pjpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /** Default option values. */
    private const DEFAULTS = [
        'watermark_enabled'     => true,
        'watermark_image_id'    => 0,
        'watermark_type'        => 'image',     // image | text
        'text_content'          => '',
        'text_font'             => 'roboto',
        'text_size'             => 24,
        'text_color'            => '#ffffff',
        'text_shadow'           => false,
        'text_shadow_color'     => '#000000',
        'opacity'               => 70,          // 0-100
        'position'              => 'bottom-right',
        'offset_x'              => 20,
        'offset_y'              => 20,
        'offset_unit'           => 'px',        // px | percent
        'size_mode'             => 'scaled',    // original | custom | scaled
        'scale_percent'         => 30,
        'custom_width'          => 200,
        'custom_height'         => 0,           // 0 = proportional
        'composite_mode'        => 'over',      // over | multiply | screen | dissolve
        'image_sizes'           => ['full', 'large'],
        'auto_watermark'        => true,
        'post_types'            => [],          // empty = all
        'image_quality'         => 90,
        'backup_enabled'        => true,
        'engine'                => 'auto',      // auto | imagick | gd
    ];

    public static function instance(): self {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_options();
        $this->init_hooks();
    }

    private function load_options(): void {
        $saved         = get_option('djs_watermark_options', []);
        $this->options = wp_parse_args($saved, self::DEFAULTS);
    }

    public function get_defaults(): array {
        return self::DEFAULTS;
    }

    private function init_hooks(): void {
        add_action('plugins_loaded', [$this, 'load_textdomain']);
        add_action('admin_init', [$this, 'check_requirements']);

        // Admin settings.
        if (is_admin()) {
            new DJS_Watermark\Admin\Settings();
            new DJS_Watermark\Admin\Bulk_Actions();
        }

        // Upload handler – always active.
        new DJS_Watermark\Upload_Handler();
    }

    public function load_textdomain(): void {
        load_plugin_textdomain('djs-watermark', false, dirname(DJS_WATERMARK_BASENAME) . '/languages');
    }

    /**
     * Check that at least one image engine is available.
     */
    public function check_requirements(): void {
        if (! extension_loaded('imagick') && ! extension_loaded('gd')) {
            add_action('admin_notices', function () {
                echo '<div class="notice notice-error"><p>';
                echo esc_html__('DJS Watermark benötigt die PHP-Erweiterung Imagick oder GD.', 'djs-watermark');
                echo '</p></div>';
            });
        }
    }

    /**
     * Determine which engine to use.
     */
    public function get_engine(): string {
        $pref = $this->options['engine'];

        if ($pref === 'imagick' && extension_loaded('imagick')) {
            return 'imagick';
        }
        if ($pref === 'gd' && extension_loaded('gd')) {
            return 'gd';
        }

        // Auto: prefer Imagick.
        if (extension_loaded('imagick')) {
            return 'imagick';
        }
        return 'gd';
    }

    /**
     * Get the engine instance.
     */
    public function engine(): DJS_Watermark\Engine\Engine_Interface {
        if (null === $this->cached_engine) {
            $name = $this->get_engine();
            $this->cached_engine = ($name === 'imagick')
                ? new DJS_Watermark\Engine\Imagick_Engine()
                : new DJS_Watermark\Engine\GD_Engine();
        }
        return $this->cached_engine;
    }

    /**
     * Return available image sizes for settings.
     */
    public static function get_available_image_sizes(): array {
        $sizes  = wp_get_registered_image_subsizes();
        $result = ['full' => __('Vollbild (Original)', 'djs-watermark')];

        foreach ($sizes as $name => $data) {
            $result[$name] = sprintf('%s (%d×%d)', $name, $data['width'], $data['height']);
        }
        return $result;
    }

    /**
     * Helper: get backup directory.
     */
    public function backup_dir(): string {
        $upload = wp_upload_dir();
        $dir    = apply_filters('djs_watermark_backup_dir', $upload['basedir'] . '/djs-watermark-backup');

        if (! is_dir($dir)) {
            if (! wp_mkdir_p($dir)) {
                error_log('DJS Watermark: Cannot create backup directory: ' . $dir);
                return $dir;
            }
            $htaccess = $dir . '/.htaccess';
            if (! file_exists($htaccess)) {
                file_put_contents($htaccess, "Deny from all\n");
            }
            $index = $dir . '/index.php';
            if (! file_exists($index)) {
                file_put_contents($index, "<?php\n// Silence is golden.");
            }
        }
        return $dir;
    }

    /**
     * Activation hook.
     */
    public static function activate(): void {
        if (! get_option('djs_watermark_options')) {
            add_option('djs_watermark_options', self::DEFAULTS);
        }
    }

    /**
     * Deactivation hook.
     */
    public static function deactivate(): void {
        // Nothing to clean up on deactivation, options persist.
    }
}

register_activation_hook(__FILE__, ['DJS_Watermark', 'activate']);
register_deactivation_hook(__FILE__, ['DJS_Watermark', 'deactivate']);

/**
 * Global accessor.
 */
function djs_watermark(): DJS_Watermark {
    return DJS_Watermark::instance();
}

// Boot.
djs_watermark();
