<?php

namespace DJS_Watermark\Admin;

defined('ABSPATH') || exit;

/**
 * Admin settings page – tabbed card layout with Media Library integration.
 */
class Settings {

    private const OPTION_GROUP = 'djs_watermark';
    private const OPTION_NAME  = 'djs_watermark_options';
    private const PAGE_SLUG    = 'djs-watermark';

    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_filter('plugin_action_links_' . DJS_WATERMARK_BASENAME, [$this, 'action_links']);

        // Media Library integration.
        add_filter('attachment_fields_to_edit', [$this, 'media_fields'], 10, 2);
        add_filter('media_row_actions', [$this, 'media_row_actions'], 10, 2);
        add_action('wp_ajax_djs_watermark_single', [$this, 'ajax_single_watermark']);
    }

    public function add_menu(): void {
        add_options_page(
            __('DJS Watermark', 'djs-watermark'),
            __('DJS Watermark', 'djs-watermark'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'render_page']
        );
    }

    public function action_links(array $links): array {
        $url = admin_url('options-general.php?page=' . self::PAGE_SLUG);
        array_unshift($links, '<a href="' . esc_url($url) . '">' . __('Einstellungen', 'djs-watermark') . '</a>');
        return $links;
    }

    public function enqueue_assets(string $hook): void {
        $is_settings = ($hook === 'settings_page_' . self::PAGE_SLUG);
        $is_media    = in_array($hook, ['upload.php', 'post.php'], true);

        if (! $is_settings && ! $is_media) {
            return;
        }

        wp_enqueue_style(
            'djs-watermark-admin',
            DJS_WATERMARK_URL . 'assets/css/admin.css',
            [],
            DJS_WATERMARK_VERSION
        );
        wp_enqueue_script(
            'djs-watermark-admin',
            DJS_WATERMARK_URL . 'assets/js/admin.js',
            ['jquery'],
            DJS_WATERMARK_VERSION,
            true
        );
        wp_localize_script('djs-watermark-admin', 'djsWatermark', [
            'ajaxUrl'    => admin_url('admin-ajax.php'),
            'nonce'      => wp_create_nonce('djs_watermark_nonce'),
            'i18n'       => [
                'selectImage' => __('Wasserzeichen-Bild auswählen', 'djs-watermark'),
                'useImage'    => __('Verwenden', 'djs-watermark'),
                'bulkApply'   => __('Wasserzeichen werden angewendet…', 'djs-watermark'),
                'bulkRemove'  => __('Wasserzeichen werden entfernt…', 'djs-watermark'),
                'done'        => __('Fertig!', 'djs-watermark'),
                'applying'    => __('Wird angewendet…', 'djs-watermark'),
                'removing'    => __('Wird entfernt…', 'djs-watermark'),
                'success'     => __('Erfolgreich!', 'djs-watermark'),
                'error'       => __('Fehler!', 'djs-watermark'),
                'confirmApply'  => __('Wasserzeichen auf alle bestehenden Bilder anwenden?', 'djs-watermark'),
                'confirmRemove' => __('Alle Wasserzeichen entfernen und Originale wiederherstellen?', 'djs-watermark'),
            ],
        ]);

        if ($is_settings) {
            // Load media frame in footer to avoid blocking page render.
            add_action('admin_footer', function () {
                wp_enqueue_media();
            });
        }
    }

    public function register_settings(): void {
        register_setting(self::OPTION_GROUP, self::OPTION_NAME, [
            'sanitize_callback' => [$this, 'sanitize'],
        ]);
    }

    // =========================================================================
    // Render page
    // =========================================================================

    public function render_page(): void {
        if (! current_user_can('manage_options')) {
            return;
        }

        $plugin = djs_watermark();
        $opts   = $plugin->options;
        $engine = $plugin->get_engine();
        $o      = self::OPTION_NAME;
?>
        <div class="wrap djs-wm-wrap">

            <!-- Header -->
            <div class="djs-wm-header">
                <div class="djs-wm-header-left">
                    <h1>
                        <span class="dashicons dashicons-art"></span>
                        DJS Watermark
                    </h1>
                    <span class="djs-wm-version">v<?php echo esc_html(DJS_WATERMARK_VERSION); ?></span>
                </div>
                <div class="djs-wm-header-right">
                    <span class="djs-wm-badge djs-wm-badge--engine">
                        <span class="dashicons dashicons-admin-tools"></span>
                        <?php echo esc_html(ucfirst($engine)); ?>
                    </span>
                    <?php if (extension_loaded('imagick')) : ?>
                        <span class="djs-wm-badge djs-wm-badge--ok">Imagick ✓</span>
                    <?php else : ?>
                        <span class="djs-wm-badge djs-wm-badge--warn">Imagick ✗</span>
                    <?php endif; ?>
                    <?php if (extension_loaded('gd')) : ?>
                        <span class="djs-wm-badge djs-wm-badge--ok">GD ✓</span>
                    <?php else : ?>
                        <span class="djs-wm-badge djs-wm-badge--warn">GD ✗</span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Tabs -->
            <nav class="djs-wm-tabs">
                <a href="#tab-general" class="djs-wm-tab active" data-tab="tab-general">
                    <span class="dashicons dashicons-admin-generic"></span>
                    <?php esc_html_e('Allgemein', 'djs-watermark'); ?>
                </a>
                <a href="#tab-watermark" class="djs-wm-tab" data-tab="tab-watermark">
                    <span class="dashicons dashicons-format-image"></span>
                    <?php esc_html_e('Wasserzeichen', 'djs-watermark'); ?>
                </a>
                <a href="#tab-position" class="djs-wm-tab" data-tab="tab-position">
                    <span class="dashicons dashicons-move"></span>
                    <?php esc_html_e('Position & Größe', 'djs-watermark'); ?>
                </a>
                <a href="#tab-compositing" class="djs-wm-tab" data-tab="tab-compositing">
                    <span class="dashicons dashicons-art"></span>
                    <?php esc_html_e('Compositing', 'djs-watermark'); ?>
                </a>
                <a href="#tab-tools" class="djs-wm-tab" data-tab="tab-tools">
                    <span class="dashicons dashicons-hammer"></span>
                    <?php esc_html_e('Werkzeuge', 'djs-watermark'); ?>
                </a>
            </nav>

            <form method="post" action="options.php" class="djs-wm-form">
                <?php settings_fields(self::OPTION_GROUP); ?>

                <!-- ============ TAB: General ============ -->
                <div class="djs-wm-tab-panel active" id="tab-general">
                    <div class="djs-wm-card">
                        <h2 class="djs-wm-card-title">
                            <span class="dashicons dashicons-admin-settings"></span>
                            <?php esc_html_e('Grundeinstellungen', 'djs-watermark'); ?>
                        </h2>

                        <div class="djs-wm-field">
                            <label class="djs-wm-toggle">
                                <input type="checkbox" name="<?php echo esc_attr($o); ?>[watermark_enabled]" value="1" <?php checked(! empty($opts['watermark_enabled'])); ?>>
                                <span class="djs-wm-toggle-slider"></span>
                                <span class="djs-wm-toggle-label"><?php esc_html_e('Wasserzeichen-System aktivieren', 'djs-watermark'); ?></span>
                            </label>
                        </div>

                        <div class="djs-wm-field">
                            <label class="djs-wm-toggle">
                                <input type="checkbox" name="<?php echo esc_attr($o); ?>[auto_watermark]" value="1" <?php checked(! empty($opts['auto_watermark'])); ?>>
                                <span class="djs-wm-toggle-slider"></span>
                                <span class="djs-wm-toggle-label"><?php esc_html_e('Bei Upload automatisch anwenden', 'djs-watermark'); ?></span>
                            </label>
                        </div>

                        <div class="djs-wm-field">
                            <label class="djs-wm-toggle">
                                <input type="checkbox" name="<?php echo esc_attr($o); ?>[backup_enabled]" value="1" <?php checked(! empty($opts['backup_enabled'])); ?>>
                                <span class="djs-wm-toggle-slider"></span>
                                <span class="djs-wm-toggle-label"><?php esc_html_e('Originale sichern (erlaubt Entfernen)', 'djs-watermark'); ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="djs-wm-row">
                        <div class="djs-wm-card djs-wm-card--half">
                            <h2 class="djs-wm-card-title"><?php esc_html_e('Engine', 'djs-watermark'); ?></h2>
                            <div class="djs-wm-field">
                                <?php $this->render_select($o . '[engine]', $opts['engine'] ?? 'auto', [
                                    'auto'    => __('Automatisch (Imagick bevorzugt)', 'djs-watermark'),
                                    'imagick' => 'Imagick' . (extension_loaded('imagick') ? ' ✓' : ' ✗'),
                                    'gd'      => 'GD' . (extension_loaded('gd') ? ' ✓' : ' ✗'),
                                ]); ?>
                            </div>
                        </div>
                        <div class="djs-wm-card djs-wm-card--half">
                            <h2 class="djs-wm-card-title"><?php esc_html_e('Beitragstypen', 'djs-watermark'); ?></h2>
                            <p class="djs-wm-hint"><?php esc_html_e('Leer = alle Typen', 'djs-watermark'); ?></p>
                            <div class="djs-wm-field djs-wm-chip-group">
                                <?php
                                $current_types = (array) ($opts['post_types'] ?? []);
                                foreach ($this->get_post_type_choices() as $val => $label) :
                                ?>
                                    <label class="djs-wm-chip <?php echo in_array($val, $current_types, true) ? 'active' : ''; ?>">
                                        <input type="checkbox" name="<?php echo esc_attr($o); ?>[post_types][]" value="<?php echo esc_attr($val); ?>" <?php checked(in_array($val, $current_types, true)); ?>>
                                        <?php echo esc_html($label); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="djs-wm-card">
                        <h2 class="djs-wm-card-title"><?php esc_html_e('Bildgrößen', 'djs-watermark'); ?></h2>
                        <div class="djs-wm-field djs-wm-chip-group">
                            <?php
                            $current_sizes = (array) ($opts['image_sizes'] ?? []);
                            foreach (\DJS_Watermark::get_available_image_sizes() as $val => $label) :
                            ?>
                                <label class="djs-wm-chip <?php echo in_array($val, $current_sizes, true) ? 'active' : ''; ?>">
                                    <input type="checkbox" name="<?php echo esc_attr($o); ?>[image_sizes][]" value="<?php echo esc_attr($val); ?>" <?php checked(in_array($val, $current_sizes, true)); ?>>
                                    <?php echo esc_html($label); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- ============ TAB: Watermark ============ -->
                <div class="djs-wm-tab-panel" id="tab-watermark">
                    <div class="djs-wm-card">
                        <h2 class="djs-wm-card-title"><?php esc_html_e('Wasserzeichen-Typ', 'djs-watermark'); ?></h2>
                        <div class="djs-wm-type-switcher">
                            <label class="djs-wm-type-option <?php echo ($opts['watermark_type'] ?? 'image') === 'image' ? 'active' : ''; ?>">
                                <input type="radio" name="<?php echo esc_attr($o); ?>[watermark_type]" value="image" <?php checked($opts['watermark_type'] ?? 'image', 'image'); ?>>
                                <span class="dashicons dashicons-format-image"></span>
                                <strong><?php esc_html_e('Bild', 'djs-watermark'); ?></strong>
                                <small><?php esc_html_e('PNG, JPEG, WebP', 'djs-watermark'); ?></small>
                            </label>
                            <label class="djs-wm-type-option <?php echo ($opts['watermark_type'] ?? 'image') === 'text' ? 'active' : ''; ?>">
                                <input type="radio" name="<?php echo esc_attr($o); ?>[watermark_type]" value="text" <?php checked($opts['watermark_type'] ?? 'image', 'text'); ?>>
                                <span class="dashicons dashicons-editor-textcolor"></span>
                                <strong><?php esc_html_e('Text', 'djs-watermark'); ?></strong>
                                <small><?php esc_html_e('8 Google Fonts', 'djs-watermark'); ?></small>
                            </label>
                        </div>
                    </div>

                    <!-- Image watermark panel -->
                    <div class="djs-wm-card djs-wm-panel-image" <?php echo ($opts['watermark_type'] ?? 'image') !== 'image' ? 'style="display:none"' : ''; ?>>
                        <h2 class="djs-wm-card-title"><?php esc_html_e('Wasserzeichen-Bild', 'djs-watermark'); ?></h2>
                        <p class="djs-wm-hint"><?php esc_html_e('PNG mit Transparenz empfohlen für beste Ergebnisse.', 'djs-watermark'); ?></p>
                        <?php
                        $wm_id  = (int) ($opts['watermark_image_id'] ?? 0);
                        $wm_url = $wm_id ? wp_get_attachment_image_url($wm_id, 'medium') : '';
                        ?>
                        <div class="djs-wm-image-picker">
                            <input type="hidden" name="<?php echo esc_attr($o); ?>[watermark_image_id]" value="<?php echo esc_attr($wm_id); ?>" class="djs-wm-image-id">
                            <div class="djs-wm-image-preview <?php echo $wm_url ? 'has-image' : ''; ?>">
                                <?php if ($wm_url) : ?>
                                    <img src="<?php echo esc_url($wm_url); ?>" alt="">
                                <?php else : ?>
                                    <div class="djs-wm-image-placeholder">
                                        <span class="dashicons dashicons-plus-alt2"></span>
                                        <span><?php esc_html_e('Bild wählen', 'djs-watermark'); ?></span>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="djs-wm-image-actions">
                                <button type="button" class="button button-primary djs-wm-select-image">
                                    <span class="dashicons dashicons-upload" style="margin-top:4px;"></span>
                                    <?php esc_html_e('Bild auswählen', 'djs-watermark'); ?>
                                </button>
                                <button type="button" class="button djs-wm-remove-image" <?php echo $wm_id ? '' : 'style="display:none"'; ?>>
                                    <?php esc_html_e('Entfernen', 'djs-watermark'); ?>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Text watermark panel -->
                    <div class="djs-wm-card djs-wm-panel-text" <?php echo ($opts['watermark_type'] ?? 'image') !== 'text' ? 'style="display:none"' : ''; ?>>
                        <h2 class="djs-wm-card-title"><?php esc_html_e('Text-Wasserzeichen', 'djs-watermark'); ?></h2>

                        <div class="djs-wm-field">
                            <label class="djs-wm-label"><?php esc_html_e('Text', 'djs-watermark'); ?></label>
                            <input type="text" name="<?php echo esc_attr($o); ?>[text_content]" value="<?php echo esc_attr($opts['text_content'] ?? ''); ?>" class="regular-text" placeholder="<?php esc_attr_e('© Mein Name 2026', 'djs-watermark'); ?>">
                        </div>

                        <div class="djs-wm-row">
                            <div class="djs-wm-field djs-wm-field--half">
                                <label class="djs-wm-label"><?php esc_html_e('Schriftart', 'djs-watermark'); ?></label>
                                <?php $this->render_select($o . '[text_font]', $opts['text_font'] ?? 'roboto', [
                                    'roboto'            => 'Roboto',
                                    'open-sans'         => 'Open Sans',
                                    'lato'              => 'Lato',
                                    'merriweather'      => 'Merriweather',
                                    'ubuntu'            => 'Ubuntu',
                                    'dosis'             => 'Dosis',
                                    'libre-baskerville' => 'Libre Baskerville',
                                    'caveat'            => 'Caveat (Handschrift)',
                                ]); ?>
                            </div>
                            <div class="djs-wm-field djs-wm-field--half">
                                <label class="djs-wm-label"><?php esc_html_e('Textgröße', 'djs-watermark'); ?></label>
                                <input type="number" name="<?php echo esc_attr($o); ?>[text_size]" value="<?php echo esc_attr($opts['text_size'] ?? 24); ?>" min="8" max="200" class="small-text"> px
                            </div>
                        </div>

                        <div class="djs-wm-row">
                            <div class="djs-wm-field djs-wm-field--half">
                                <label class="djs-wm-label"><?php esc_html_e('Textfarbe', 'djs-watermark'); ?></label>
                                <input type="color" name="<?php echo esc_attr($o); ?>[text_color]" value="<?php echo esc_attr($opts['text_color'] ?? '#ffffff'); ?>" class="djs-wm-color-input">
                            </div>
                            <div class="djs-wm-field djs-wm-field--half">
                                <label class="djs-wm-label">
                                    <input type="checkbox" name="<?php echo esc_attr($o); ?>[text_shadow]" value="1" <?php checked(! empty($opts['text_shadow'])); ?>>
                                    <?php esc_html_e('Textschatten', 'djs-watermark'); ?>
                                </label>
                                <input type="color" name="<?php echo esc_attr($o); ?>[text_shadow_color]" value="<?php echo esc_attr($opts['text_shadow_color'] ?? '#000000'); ?>" class="djs-wm-color-input">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ============ TAB: Position & Size ============ -->
                <div class="djs-wm-tab-panel" id="tab-position">
                    <div class="djs-wm-row">
                        <div class="djs-wm-card djs-wm-card--half">
                            <h2 class="djs-wm-card-title">
                                <span class="dashicons dashicons-move"></span>
                                <?php esc_html_e('Position', 'djs-watermark'); ?>
                            </h2>

                            <div class="djs-wm-position-grid">
                                <?php
                                $current_pos = $opts['position'] ?? 'bottom-right';
                                $positions = [
                                    'top-left'      => '↖',
                                    'top-center'    => '↑',
                                    'top-right'     => '↗',
                                    'middle-left'   => '←',
                                    'middle-center' => '·',
                                    'middle-right'  => '→',
                                    'bottom-left'   => '↙',
                                    'bottom-center' => '↓',
                                    'bottom-right'  => '↘',
                                ];
                                foreach ($positions as $val => $icon) :
                                ?>
                                    <label class="djs-wm-pos-cell <?php echo $val === $current_pos ? 'active' : ''; ?>">
                                        <input type="radio" name="<?php echo esc_attr($o); ?>[position]" value="<?php echo esc_attr($val); ?>" <?php checked($current_pos, $val); ?>>
                                        <span><?php echo esc_html($icon); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <div class="djs-wm-field" style="margin-top:20px;">
                                <label class="djs-wm-label"><?php esc_html_e('Versatz', 'djs-watermark'); ?></label>
                                <div class="djs-wm-inline-group">
                                    <label>X <input type="number" name="<?php echo esc_attr($o); ?>[offset_x]" value="<?php echo esc_attr($opts['offset_x'] ?? 20); ?>" min="0" max="1000" class="small-text"></label>
                                    <label>Y <input type="number" name="<?php echo esc_attr($o); ?>[offset_y]" value="<?php echo esc_attr($opts['offset_y'] ?? 20); ?>" min="0" max="1000" class="small-text"></label>
                                    <?php $this->render_select($o . '[offset_unit]', $opts['offset_unit'] ?? 'px', ['px' => 'px', 'percent' => '%']); ?>
                                </div>
                            </div>
                        </div>

                        <div class="djs-wm-card djs-wm-card--half">
                            <h2 class="djs-wm-card-title">
                                <span class="dashicons dashicons-editor-expand"></span>
                                <?php esc_html_e('Größe', 'djs-watermark'); ?>
                            </h2>
                            <div class="djs-wm-field">
                                <label class="djs-wm-label"><?php esc_html_e('Größenmodus', 'djs-watermark'); ?></label>
                                <?php $this->render_select($o . '[size_mode]', $opts['size_mode'] ?? 'scaled', [
                                    'original' => __('Original', 'djs-watermark'),
                                    'custom'   => __('Benutzerdefiniert', 'djs-watermark'),
                                    'scaled'   => __('Skaliert (% der Bildbreite)', 'djs-watermark'),
                                ], 'djs-wm-size-mode-select'); ?>
                            </div>

                            <div class="djs-wm-size-panel djs-wm-size-scaled" <?php echo ($opts['size_mode'] ?? 'scaled') !== 'scaled' ? 'style="display:none"' : ''; ?>>
                                <div class="djs-wm-field">
                                    <label class="djs-wm-label"><?php esc_html_e('Skalierung', 'djs-watermark'); ?></label>
                                    <div class="djs-wm-range-row">
                                        <input type="range" name="<?php echo esc_attr($o); ?>[scale_percent]" value="<?php echo esc_attr($opts['scale_percent'] ?? 30); ?>" min="1" max="100" class="djs-wm-range djs-wm-range--wide" data-output="output-scale_percent">
                                        <output id="output-scale_percent" class="djs-wm-range-output"><?php echo esc_html($opts['scale_percent'] ?? 30); ?>%</output>
                                    </div>
                                </div>
                            </div>

                            <div class="djs-wm-size-panel djs-wm-size-custom" <?php echo ($opts['size_mode'] ?? 'scaled') !== 'custom' ? 'style="display:none"' : ''; ?>>
                                <div class="djs-wm-row">
                                    <div class="djs-wm-field djs-wm-field--half">
                                        <label class="djs-wm-label"><?php esc_html_e('Breite', 'djs-watermark'); ?></label>
                                        <input type="number" name="<?php echo esc_attr($o); ?>[custom_width]" value="<?php echo esc_attr($opts['custom_width'] ?? 200); ?>" min="0" max="5000" class="small-text"> px
                                    </div>
                                    <div class="djs-wm-field djs-wm-field--half">
                                        <label class="djs-wm-label"><?php esc_html_e('Höhe', 'djs-watermark'); ?></label>
                                        <input type="number" name="<?php echo esc_attr($o); ?>[custom_height]" value="<?php echo esc_attr($opts['custom_height'] ?? 0); ?>" min="0" max="5000" class="small-text"> px
                                        <p class="djs-wm-hint"><?php esc_html_e('0 = proportional', 'djs-watermark'); ?></p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ============ TAB: Compositing ============ -->
                <div class="djs-wm-tab-panel" id="tab-compositing">
                    <div class="djs-wm-card">
                        <h2 class="djs-wm-card-title">
                            <span class="dashicons dashicons-art"></span>
                            <?php esc_html_e('Compositing', 'djs-watermark'); ?>
                        </h2>

                        <div class="djs-wm-field">
                            <label class="djs-wm-label"><?php esc_html_e('Deckkraft', 'djs-watermark'); ?></label>
                            <div class="djs-wm-range-row">
                                <span class="djs-wm-range-label-min">0%</span>
                                <input type="range" name="<?php echo esc_attr($o); ?>[opacity]" value="<?php echo esc_attr($opts['opacity'] ?? 70); ?>" min="0" max="100" class="djs-wm-range djs-wm-range--wide" data-output="output-opacity">
                                <output id="output-opacity" class="djs-wm-range-output"><?php echo esc_html($opts['opacity'] ?? 70); ?>%</output>
                            </div>
                        </div>

                        <div class="djs-wm-field">
                            <label class="djs-wm-label"><?php esc_html_e('Bildqualität (JPEG/WebP)', 'djs-watermark'); ?></label>
                            <div class="djs-wm-range-row">
                                <span class="djs-wm-range-label-min">10%</span>
                                <input type="range" name="<?php echo esc_attr($o); ?>[image_quality]" value="<?php echo esc_attr($opts['image_quality'] ?? 90); ?>" min="10" max="100" class="djs-wm-range djs-wm-range--wide" data-output="output-image_quality">
                                <output id="output-image_quality" class="djs-wm-range-output"><?php echo esc_html($opts['image_quality'] ?? 90); ?>%</output>
                            </div>
                        </div>

                        <div class="djs-wm-field">
                            <label class="djs-wm-label"><?php esc_html_e('Mischmodus', 'djs-watermark'); ?></label>
                            <?php $this->render_select($o . '[composite_mode]', $opts['composite_mode'] ?? 'over', [
                                'over'       => __('Normal (Over)', 'djs-watermark'),
                                'multiply'   => __('Multiplizieren', 'djs-watermark'),
                                'screen'     => __('Negativ multiplizieren', 'djs-watermark'),
                                'overlay'    => __('Ineinanderkopieren', 'djs-watermark'),
                                'soft-light' => __('Weiches Licht', 'djs-watermark'),
                                'hard-light' => __('Hartes Licht', 'djs-watermark'),
                                'dissolve'   => __('Auflösen', 'djs-watermark'),
                            ]); ?>
                            <p class="djs-wm-hint"><?php esc_html_e('Mischmodi außer "Normal" benötigen die Imagick-Engine.', 'djs-watermark'); ?></p>
                        </div>
                    </div>
                </div>

                <!-- Save button -->
                <div class="djs-wm-save-bar">
                    <?php submit_button(__('Einstellungen speichern', 'djs-watermark'), 'primary large', 'submit', false); ?>
                </div>
            </form>

            <!-- ============ TAB: Tools (outside form) ============ -->
            <div class="djs-wm-tab-panel" id="tab-tools">
                <div class="djs-wm-row">
                    <div class="djs-wm-card djs-wm-card--half djs-wm-tool-card">
                        <div class="djs-wm-tool-icon djs-wm-tool-icon--apply">
                            <span class="dashicons dashicons-yes-alt"></span>
                        </div>
                        <h2 class="djs-wm-card-title"><?php esc_html_e('Wasserzeichen anwenden', 'djs-watermark'); ?></h2>
                        <p><?php esc_html_e('Wendet das konfigurierte Wasserzeichen auf alle bestehenden Bilder in der Mediathek an.', 'djs-watermark'); ?></p>
                        <button type="button" class="button button-primary button-hero" id="djs-wm-bulk-apply">
                            <?php esc_html_e('Auf alle Bilder anwenden', 'djs-watermark'); ?>
                        </button>
                    </div>

                    <div class="djs-wm-card djs-wm-card--half djs-wm-tool-card">
                        <div class="djs-wm-tool-icon djs-wm-tool-icon--remove">
                            <span class="dashicons dashicons-undo"></span>
                        </div>
                        <h2 class="djs-wm-card-title"><?php esc_html_e('Wasserzeichen entfernen', 'djs-watermark'); ?></h2>
                        <p><?php esc_html_e('Stellt alle gesicherten Originale wieder her und entfernt die Wasserzeichen.', 'djs-watermark'); ?></p>
                        <button type="button" class="button button-hero" id="djs-wm-bulk-remove">
                            <?php esc_html_e('Originale wiederherstellen', 'djs-watermark'); ?>
                        </button>
                    </div>
                </div>

                <div id="djs-wm-bulk-progress" class="djs-wm-card" style="display:none;">
                    <div class="djs-wm-progress-wrap">
                        <progress id="djs-wm-progress-bar" max="100" value="0"></progress>
                        <span id="djs-wm-progress-text"></span>
                    </div>
                </div>
            </div>
        </div>
<?php
    }

    // =========================================================================
    // Helper renderers
    // =========================================================================

    private function render_select(string $name, string $current, array $choices, string $class = ''): void {
        echo '<select name="' . esc_attr($name) . '"' . ($class ? ' class="' . esc_attr($class) . '"' : '') . '>';
        foreach ($choices as $val => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($val), selected($current, $val, false), esc_html($label));
        }
        echo '</select>';
    }

    // =========================================================================
    // Sanitize
    // =========================================================================

    public function sanitize($input): array {
        $clean = [];

        $clean['watermark_enabled']  = ! empty($input['watermark_enabled']);
        $clean['auto_watermark']     = ! empty($input['auto_watermark']);
        $clean['backup_enabled']     = ! empty($input['backup_enabled']);
        $clean['text_shadow']        = ! empty($input['text_shadow']);

        $clean['engine']         = in_array($input['engine'] ?? '', ['auto', 'imagick', 'gd'], true) ? $input['engine'] : 'auto';
        $clean['watermark_type'] = in_array($input['watermark_type'] ?? '', ['image', 'text'], true) ? $input['watermark_type'] : 'image';
        $clean['size_mode']      = in_array($input['size_mode'] ?? '', ['original', 'custom', 'scaled'], true) ? $input['size_mode'] : 'scaled';
        $clean['offset_unit']    = in_array($input['offset_unit'] ?? '', ['px', 'percent'], true) ? $input['offset_unit'] : 'px';

        $positions = ['top-left', 'top-center', 'top-right', 'middle-left', 'middle-center', 'middle-right', 'bottom-left', 'bottom-center', 'bottom-right'];
        $clean['position'] = in_array($input['position'] ?? '', $positions, true) ? $input['position'] : 'bottom-right';

        $composite_modes = ['over', 'multiply', 'screen', 'overlay', 'soft-light', 'hard-light', 'dissolve'];
        $clean['composite_mode'] = in_array($input['composite_mode'] ?? '', $composite_modes, true) ? $input['composite_mode'] : 'over';

        $clean['watermark_image_id'] = absint($input['watermark_image_id'] ?? 0);
        if ($clean['watermark_image_id'] > 0) {
            $att = get_post($clean['watermark_image_id']);
            if (! $att || 'attachment' !== $att->post_type || strpos($att->post_mime_type, 'image/') !== 0) {
                $clean['watermark_image_id'] = 0;
            }
        }
        $clean['text_content']       = sanitize_text_field($input['text_content'] ?? '');
        $clean['text_font']          = sanitize_text_field($input['text_font'] ?? 'roboto');
        $clean['text_size']          = max(8, min(200, absint($input['text_size'] ?? 24)));
        $clean['text_color']         = sanitize_hex_color($input['text_color'] ?? '#ffffff') ?: '#ffffff';
        $clean['text_shadow_color']  = sanitize_hex_color($input['text_shadow_color'] ?? '#000000') ?: '#000000';

        $clean['opacity']       = max(0, min(100, absint($input['opacity'] ?? 70)));
        $clean['offset_x']      = max(0, min(1000, absint($input['offset_x'] ?? 20)));
        $clean['offset_y']      = max(0, min(1000, absint($input['offset_y'] ?? 20)));
        $clean['scale_percent']  = max(1, min(100, absint($input['scale_percent'] ?? 30)));
        $clean['custom_width']   = max(0, min(5000, absint($input['custom_width'] ?? 200)));
        $clean['custom_height']  = max(0, min(5000, absint($input['custom_height'] ?? 0)));
        $clean['image_quality']  = max(10, min(100, absint($input['image_quality'] ?? 90)));

        $valid_sizes = array_keys(\DJS_Watermark::get_available_image_sizes());
        $clean['image_sizes'] = [];
        if (! empty($input['image_sizes']) && is_array($input['image_sizes'])) {
            foreach ($input['image_sizes'] as $s) {
                if (in_array($s, $valid_sizes, true)) {
                    $clean['image_sizes'][] = $s;
                }
            }
        }

        $clean['post_types'] = [];
        if (! empty($input['post_types']) && is_array($input['post_types'])) {
            foreach ($input['post_types'] as $pt) {
                if (post_type_exists($pt)) {
                    $clean['post_types'][] = sanitize_key($pt);
                }
            }
        }

        return $clean;
    }

    // =========================================================================
    // Media Library integration
    // =========================================================================

    /**
     * Add watermark field to attachment edit screen & modal.
     */
    public function media_fields(array $fields, \WP_Post $post): array {
        if (! in_array($post->post_mime_type, \DJS_Watermark::SUPPORTED_MIMES, true)) {
            return $fields;
        }

        $is_watermarked = (bool) get_post_meta($post->ID, '_djs_watermarked', true);
        $nonce          = wp_create_nonce('djs_watermark_nonce');

        $html = '<div class="djs-wm-media-actions" data-id="' . esc_attr($post->ID) . '" data-nonce="' . esc_attr($nonce) . '">';

        if ($is_watermarked) {
            $html .= '<span class="djs-wm-media-badge djs-wm-media-badge--active">';
            $html .= '<span class="dashicons dashicons-yes"></span> ' . esc_html__('Wasserzeichen aktiv', 'djs-watermark');
            $html .= '</span> ';
            $html .= '<button type="button" class="button button-small djs-wm-media-remove">';
            $html .= esc_html__('Wasserzeichen entfernen', 'djs-watermark');
            $html .= '</button>';
        } else {
            $html .= '<button type="button" class="button button-small button-primary djs-wm-media-apply">';
            $html .= '<span class="dashicons dashicons-art" style="font-size:16px;line-height:1.6;vertical-align:text-bottom;"></span> ';
            $html .= esc_html__('Wasserzeichen anwenden', 'djs-watermark');
            $html .= '</button>';
        }

        $html .= ' <span class="djs-wm-media-status spinner"></span>';
        $html .= '</div>';

        $fields['djs_watermark'] = [
            'label' => __('Wasserzeichen', 'djs-watermark'),
            'input' => 'html',
            'html'  => $html,
        ];

        return $fields;
    }

    /**
     * Add watermark links to media list row actions.
     */
    public function media_row_actions(array $actions, \WP_Post $post): array {
        if (! in_array($post->post_mime_type, \DJS_Watermark::SUPPORTED_MIMES, true)) {
            return $actions;
        }

        $is_watermarked = (bool) get_post_meta($post->ID, '_djs_watermarked', true);
        $nonce          = wp_create_nonce('djs_watermark_nonce');

        if ($is_watermarked) {
            $actions['djs_wm_remove'] = sprintf(
                '<a href="#" class="djs-wm-row-action" data-id="%d" data-nonce="%s" data-action="remove">%s</a>',
                $post->ID,
                esc_attr($nonce),
                esc_html__('Wasserzeichen entfernen', 'djs-watermark')
            );
        } else {
            $actions['djs_wm_apply'] = sprintf(
                '<a href="#" class="djs-wm-row-action" data-id="%d" data-nonce="%s" data-action="apply">%s</a>',
                $post->ID,
                esc_attr($nonce),
                esc_html__('Wasserzeichen anwenden', 'djs-watermark')
            );
        }

        return $actions;
    }

    /**
     * AJAX handler for single image watermark apply/remove.
     */
    public function ajax_single_watermark(): void {
        check_ajax_referer('djs_watermark_nonce', '_nonce');

        if (! current_user_can('upload_files')) {
            wp_send_json_error(__('Keine Berechtigung.', 'djs-watermark'));
        }

        $attachment_id = absint($_POST['attachment_id'] ?? 0);
        $action        = sanitize_key($_POST['wm_action'] ?? '');

        if (! $attachment_id || ! in_array($action, ['apply', 'remove'], true)) {
            wp_send_json_error(__('Ungültige Anfrage.', 'djs-watermark'));
        }

        // Verify attachment exists and user has permission.
        $attachment = get_post($attachment_id);
        if (! $attachment || 'attachment' !== $attachment->post_type) {
            wp_send_json_error(__('Ungültiges Bild.', 'djs-watermark'));
        }
        // The usual WordPress rule for media: whoever may edit the attachment.
        if (! current_user_can('edit_post', $attachment_id)) {
            wp_send_json_error(__('Keine Berechtigung.', 'djs-watermark'));
        }

        $handler = djs_watermark()->upload_handler();

        if ($action === 'apply') {
            $result = $handler->apply_watermark($attachment_id);
        } else {
            $result = $handler->remove_watermark($attachment_id);
        }

        if ($result) {
            wp_send_json_success([
                'message' => __('Erfolgreich!', 'djs-watermark'),
                'action'  => $action,
            ]);
        } else {
            wp_send_json_error(__('Vorgang fehlgeschlagen.', 'djs-watermark'));
        }
    }

    private function get_post_type_choices(): array {
        $types  = get_post_types(['public' => true], 'objects');
        $result = [];
        foreach ($types as $slug => $obj) {
            if ($slug === 'attachment') {
                continue;
            }
            $result[$slug] = $obj->label;
        }
        return $result;
    }
}
