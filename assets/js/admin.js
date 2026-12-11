/* global jQuery, djsWatermark, wp */
(function ($) {
    'use strict';

    var i18n = (djsWatermark && djsWatermark.i18n) ? djsWatermark.i18n : {};

    // =====================================================================
    // Tabs
    // =====================================================================
    $(document).on('click', '.djs-wm-tab', function (e) {
        e.preventDefault();
        var target = $(this).data('tab');
        $('.djs-wm-tab').removeClass('active');
        $(this).addClass('active');
        $('.djs-wm-tab-panel').removeClass('active');
        $('#' + target).addClass('active');

        // Hide save bar on tools tab (nothing to save there).
        $('.djs-wm-save-bar').toggle(target !== 'tab-tools');
    });

    // =====================================================================
    // Type switcher (image / text radio cards)
    // =====================================================================
    function syncTypePanels() {
        var type = $('input[name="djs_watermark_options[watermark_type]"]:checked').val() || 'image';
        $('.djs-wm-type-option').removeClass('active');
        $('input[name="djs_watermark_options[watermark_type]"]:checked').closest('.djs-wm-type-option').addClass('active');
        $('.djs-wm-panel-image').toggle(type === 'image');
        $('.djs-wm-panel-text').toggle(type === 'text');
    }
    $(document).on('change', 'input[name="djs_watermark_options[watermark_type]"]', syncTypePanels);

    // =====================================================================
    // Size mode select
    // =====================================================================
    function syncSizePanels() {
        var mode = $('.djs-wm-size-mode-select').val() || 'scaled';
        $('.djs-wm-size-panel').hide();
        $('.djs-wm-size-' + mode).show();
    }
    $(document).on('change', '.djs-wm-size-mode-select', syncSizePanels);

    // =====================================================================
    // Range slider output sync
    // =====================================================================
    $(document).on('input', '.djs-wm-range', function () {
        var id = $(this).data('output');
        if (id) {
            $('#' + id).text(this.value + '%');
        }
    });

    // =====================================================================
    // Position grid
    // =====================================================================
    $(document).on('change', '.djs-wm-pos-cell input[type="radio"]', function () {
        $('.djs-wm-pos-cell').removeClass('active');
        $(this).closest('.djs-wm-pos-cell').addClass('active');
    });

    // =====================================================================
    // Chip (checkbox) active class toggle
    // =====================================================================
    $(document).on('change', '.djs-wm-chip input[type="checkbox"]', function () {
        $(this).closest('.djs-wm-chip').toggleClass('active', this.checked);
    });

    // =====================================================================
    // Image picker (Media Library frame – reused)
    // =====================================================================
    var mediaFrame = null;

    $(document).on('click', '.djs-wm-select-image, .djs-wm-image-preview:not(.has-image)', function (e) {
        e.preventDefault();
        var $picker = $(this).closest('.djs-wm-image-picker');
        if (!$picker.length) {
            $picker = $(this).closest('.djs-wm-card').find('.djs-wm-image-picker');
        }

        if (typeof wp === 'undefined' || !wp.media) {
            return;
        }

        if (!mediaFrame) {
            mediaFrame = wp.media({
                title: i18n.selectImage || 'Select image',
                button: { text: i18n.useImage || 'Use' },
                multiple: false,
                library: { type: 'image' }
            });
        }

        // Update handler for the current picker context.
        mediaFrame.off('select').on('select', function () {
            var attachment = mediaFrame.state().get('selection').first().toJSON();
            $picker.find('.djs-wm-image-id').val(attachment.id);
            var url = (attachment.sizes && attachment.sizes.medium)
                ? attachment.sizes.medium.url
                : attachment.url;
            $picker.find('.djs-wm-image-preview')
                .addClass('has-image')
                .html('<img src="' + url + '" alt="">');
            $picker.find('.djs-wm-remove-image').show();
        });

        mediaFrame.open();
    });

    $(document).on('click', '.djs-wm-remove-image', function (e) {
        e.preventDefault();
        var $picker = $(this).closest('.djs-wm-image-picker');
        $picker.find('.djs-wm-image-id').val(0);
        $picker.find('.djs-wm-image-preview')
            .removeClass('has-image')
            .html(
                '<div class="djs-wm-image-placeholder">' +
                    '<span class="dashicons dashicons-plus-alt2"></span>' +
                    '<span>Bild wählen</span>' +
                '</div>'
            );
        $(this).hide();
    });

    // =====================================================================
    // Bulk operations
    // =====================================================================
    function bulkAction(action) {
        var $progress = $('#djs-wm-bulk-progress');
        var $bar      = $('#djs-wm-progress-bar');
        var $text     = $('#djs-wm-progress-text');

        $progress.show();
        $bar.val(0);
        $text.text(action === 'apply' ? (i18n.bulkApply || 'Applying…') : (i18n.bulkRemove || 'Removing…'));

        $('#djs-wm-bulk-apply, #djs-wm-bulk-remove').prop('disabled', true);

        $.ajax({
            url: djsWatermark.ajaxUrl,
            type: 'POST',
            data: {
                action: 'djs_watermark_bulk',
                bulk_action: action,
                _nonce: djsWatermark.nonce
            },
            success: function (response) {
                if (response.success) {
                    $bar.val(100);
                    var count = response.data.processed || 0;
                    $text.text((i18n.done || 'Done!') + ' (' + count + ' ' + (count === 1 ? 'Bild' : 'Bilder') + ')');
                } else {
                    $text.text(response.data || (i18n.error || 'Error'));
                }
            },
            error: function () {
                $text.text(i18n.error || 'Error');
            },
            complete: function () {
                $('#djs-wm-bulk-apply, #djs-wm-bulk-remove').prop('disabled', false);
            }
        });
    }

    $(document).on('click', '#djs-wm-bulk-apply', function () {
        if (confirm(i18n.confirmApply || 'Apply watermark to all images?')) {
            bulkAction('apply');
        }
    });

    $(document).on('click', '#djs-wm-bulk-remove', function () {
        if (confirm(i18n.confirmRemove || 'Remove all watermarks?')) {
            bulkAction('remove');
        }
    });

    // =====================================================================
    // Media Library – single image apply / remove (attachment modal + list)
    // =====================================================================
    function singleWatermarkAction($el, action) {
        var $wrap    = $el.closest('.djs-wm-media-actions');
        var id       = $wrap.data('id');
        var nonce    = $wrap.data('nonce');
        var $spinner = $wrap.find('.djs-wm-media-status');

        $wrap.find('button').prop('disabled', true);
        $spinner.addClass('is-active');

        $.ajax({
            url: djsWatermark.ajaxUrl,
            type: 'POST',
            data: {
                action: 'djs_watermark_single',
                attachment_id: id,
                wm_action: action,
                _nonce: nonce
            },
            success: function (response) {
                if (response.success) {
                    // Rebuild buttons to reflect new state.
                    var html = '';
                    if (action === 'apply') {
                        html += '<span class="djs-wm-media-badge djs-wm-media-badge--active">';
                        html += '<span class="dashicons dashicons-yes"></span> ' + (i18n.success || 'Success');
                        html += '</span> ';
                        html += '<button type="button" class="button button-small djs-wm-media-remove">';
                        html += 'Wasserzeichen entfernen</button>';
                    } else {
                        html += '<button type="button" class="button button-small button-primary djs-wm-media-apply">';
                        html += '<span class="dashicons dashicons-art" style="font-size:16px;line-height:1.6;vertical-align:text-bottom;"></span> ';
                        html += 'Wasserzeichen anwenden</button>';
                    }
                    html += ' <span class="djs-wm-media-status spinner"></span>';
                    $wrap.html(html);
                } else {
                    $spinner.removeClass('is-active');
                    $wrap.find('button').prop('disabled', false);
                }
            },
            error: function () {
                $spinner.removeClass('is-active');
                $wrap.find('button').prop('disabled', false);
            }
        });
    }

    $(document).on('click', '.djs-wm-media-apply', function (e) {
        e.preventDefault();
        singleWatermarkAction($(this), 'apply');
    });

    $(document).on('click', '.djs-wm-media-remove', function (e) {
        e.preventDefault();
        singleWatermarkAction($(this), 'remove');
    });

    // Row actions in media list view.
    $(document).on('click', '.djs-wm-row-action', function (e) {
        e.preventDefault();
        var $link  = $(this);
        var id     = $link.data('id');
        var nonce  = $link.data('nonce');
        var action = $link.data('action');
        var originalText = $link.text();

        $link.text(action === 'apply' ? (i18n.applying || 'Applying…') : (i18n.removing || 'Removing…'));

        $.ajax({
            url: djsWatermark.ajaxUrl,
            type: 'POST',
            data: {
                action: 'djs_watermark_single',
                attachment_id: id,
                wm_action: action,
                _nonce: nonce
            },
            success: function (response) {
                if (response.success) {
                    $link.text(i18n.success || 'Done!');
                    setTimeout(function () { location.reload(); }, 800);
                } else {
                    $link.text(i18n.error || 'Error');
                    setTimeout(function () { $link.text(originalText); }, 2000);
                }
            },
            error: function () {
                $link.text(i18n.error || 'Error');
                setTimeout(function () { $link.text(originalText); }, 2000);
            }
        });
    });

    // =====================================================================
    // Init
    // =====================================================================
    $(function () {
        syncTypePanels();
        syncSizePanels();
    });

})(jQuery);
