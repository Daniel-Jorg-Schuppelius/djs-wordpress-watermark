<?php

/**
 * Plugin Name: DJS Watermark
 * Plugin URI: https://daniel-schuppelius.de/
 * Description: Hochwertige Wasserzeichen mit sauberem Alpha-Compositing. Imagick-first Engine mit GD-Fallback.
 * Version: 1.0.1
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

define('DJS_WATERMARK_VERSION', '1.0.1');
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

    /** The one upload handler (a second instance would register its hooks twice). */
    private ?DJS_Watermark\Upload_Handler $upload_handler = null;

    /** Option holding the per-site backup folder name (with a random part, not guessable from outside). */
    public const BACKUP_DIR_OPTION = 'djs_watermark_backup_dirname';

    /** Folder name used before 1.0.1 - moved to the random name on first use. */
    private const LEGACY_BACKUP_DIR = 'djs-watermark-backup';

    /** Contents of the .htaccess in the backup folder (Apache 2.4 and 2.2). */
    private const BACKUP_HTACCESS = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";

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
        // Move backups out of the old, guessable folder as soon as an admin page loads.
        add_action('admin_init', [$this, 'migrate_legacy_backup_dir']);

        // Admin settings.
        if (is_admin()) {
            new DJS_Watermark\Admin\Settings();
            new DJS_Watermark\Admin\Bulk_Actions();
        }

        // Upload handler – always active.
        $this->upload_handler = new DJS_Watermark\Upload_Handler();
    }

    /**
     * The shared upload handler (apply/remove watermarks).
     */
    public function upload_handler(): DJS_Watermark\Upload_Handler {
        if (null === $this->upload_handler) {
            $this->upload_handler = new DJS_Watermark\Upload_Handler();
        }
        return $this->upload_handler;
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
     *
     * The folder lies in the uploads directory, i.e. inside the web root. The .htaccess only
     * protects it on Apache with AllowOverride; on nginx it is ignored. That is why the folder
     * name carries a random part per site (option BACKUP_DIR_OPTION): the un-watermarked
     * originals cannot be fetched by guessing the path.
     *
     * @param bool $create Create the folder (and its protection files) if it is missing.
     */
    public function backup_dir(bool $create = true): string {
        $upload = wp_upload_dir();
        $dir    = apply_filters('djs_watermark_backup_dir', $upload['basedir'] . '/' . $this->backup_dir_name());

        if ($create) {
            $this->migrate_legacy_backup_dir();
            if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
                error_log('DJS Watermark: Cannot create backup directory: ' . $dir);
                return $dir;
            }
        }
        if (is_dir($dir)) {
            $this->protect_backup_dir($dir);
        }
        return $dir;
    }

    /**
     * Folder name of the backups on this site: "djs-watermark-backup-<random>", created once.
     */
    private function backup_dir_name(): string {
        $name = (string) get_option(self::BACKUP_DIR_OPTION, '');
        if (! preg_match('/^' . self::LEGACY_BACKUP_DIR . '-[a-z0-9]{24}$/', $name)) {
            $name = self::LEGACY_BACKUP_DIR . '-' . strtolower(wp_generate_password(24, false, false));
            update_option(self::BACKUP_DIR_OPTION, $name, true);
        }
        return $name;
    }

    /**
     * Moves the backups of versions before 1.0.1 (uploads/djs-watermark-backup) to the
     * random folder. Runs only while the old folder exists; if the new folder already
     * exists as well, nothing is merged automatically and an error is logged.
     */
    public function migrate_legacy_backup_dir(): void {
        $upload = wp_upload_dir();
        $legacy = $upload['basedir'] . '/' . self::LEGACY_BACKUP_DIR;
        if (! is_dir($legacy)) {
            return;
        }
        $target = apply_filters('djs_watermark_backup_dir', $upload['basedir'] . '/' . $this->backup_dir_name());
        if (rtrim($target, '/') === $legacy) {
            return; // A filter pins the old folder on purpose.
        }
        if (file_exists($target)) {
            error_log('DJS Watermark: Old backup folder ' . $legacy . ' not moved, ' . $target . ' already exists.');
            return;
        }
        if (! wp_mkdir_p(dirname($target)) || ! @rename($legacy, $target)) {
            error_log('DJS Watermark: Could not move backup folder ' . $legacy . ' to ' . $target);
        }
    }

    /**
     * Writes .htaccess (Apache 2.4/2.2) and index.php into the backup folder if they are missing
     * or still hold the old single-line rule.
     */
    private function protect_backup_dir(string $dir): void {
        $htaccess = $dir . '/.htaccess';
        if (! file_exists($htaccess) || trim((string) file_get_contents($htaccess)) === 'Deny from all') {
            file_put_contents($htaccess, self::BACKUP_HTACCESS);
        }
        $index = $dir . '/index.php';
        if (! file_exists($index)) {
            file_put_contents($index, "<?php\n// Silence is golden.");
        }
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
