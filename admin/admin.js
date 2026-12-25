jQuery(document).ready(function ($) {

    // Keep provider-specific controls visible without removing saved values.
    function updateStorageProviderFields() {
        var provider = $('select[name="iwp_offloader_settings[storage_provider]"]').val() || 'cloudflare_r2';
        var isR2 = provider === 'cloudflare_r2';
        $('#r2_object_acl').closest('tr').toggle(!isR2);
        $('#r2_endpoint').closest('tr').find('.description').text(isR2
            ? iwpOffloaderAdmin.strings.r2Endpoint
            : iwpOffloaderAdmin.strings.s3Endpoint);
        $('#r2_region').closest('tr').find('.description').text(isR2
            ? iwpOffloaderAdmin.strings.r2Region
            : iwpOffloaderAdmin.strings.s3Region);
    }

    $('select[name="iwp_offloader_settings[storage_provider]"]').on('change', updateStorageProviderFields);
    updateStorageProviderFields();

    function getAjaxMessage(response) {
        if (response.data && response.data.message) {
            return String(response.data.message);
        }
        if (response.message) {
            return String(response.message);
        }
        return iwpOffloaderAdmin.strings.invalidResponse;
    }

    function showNotice(target, type, heading, message) {
        var notice = $('<div>').addClass('notice notice-' + type);
        var paragraph = $('<p>');
        if (heading) {
            paragraph.append($('<strong>').text(heading + ': '));
        }
        paragraph.append(document.createTextNode(String(message)));
        target.empty().append(notice.append(paragraph));
    }

    // Handle the connection test button.
    $('#iwp-offloader-test-connection').on('click', function (e) {
        e.preventDefault();
        var button = $(this);
        var statusDiv = $('#iwp-offloader-test-result');
        var originalText = button.text();

        showNotice(statusDiv, 'info', '', iwpOffloaderAdmin.strings.testing);
        button.text(iwpOffloaderAdmin.strings.testing).prop('disabled', true);

        var settingsForm = $('form[action="options.php"]');
        var formData = settingsForm.serializeArray();
        var settings = {};
        $(formData).each(function (i, field) {
            if (field.name.startsWith('iwp_offloader_settings[')) {
                var name = field.name.replace('iwp_offloader_settings[', '').replace(']', '');
                settings[name] = field.value;
            }
        });

        var data = {
            'action': 'iwp_offloader_test_connection',
            'nonce': iwpOffloaderAdmin.test_connection_nonce,
            'settings': settings
        };

        $.ajax({
            url: iwpOffloaderAdmin.ajax_url,
            type: 'POST',
            data: data
        })
            .done(function (response) {
                var message = getAjaxMessage(response);
                if (response.success) {
                    showNotice(statusDiv, 'success', iwpOffloaderAdmin.strings.success, message);
                } else {
                    showNotice(statusDiv, 'error', iwpOffloaderAdmin.strings.failed, message);
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                var errorMessage = iwpOffloaderAdmin.strings.unexpectedError;
                if (jqXHR.responseText) {
                    try {
                        var jsonResponse = JSON.parse(jqXHR.responseText);
                        errorMessage = getAjaxMessage(jsonResponse);
                    } catch (e) {
                        errorMessage = iwpOffloaderAdmin.strings.serverResponse + jqXHR.responseText;
                    }
                }
                showNotice(statusDiv, 'error', iwpOffloaderAdmin.strings.failed, errorMessage);
            })
            .always(function () {
                button.text(originalText).prop('disabled', false);
            });
    });

    /**
     * Start a migration in batches.
     * @param {string} type Migration direction: 'to_r2' or 'from_r2'.
     * @param {number} page Current batch page.
     */
    function startMigration(type, page, state) {
        var button = (type === 'to_r2') ? $('#iwp-offloader-migrate-to-r2') : $('#iwp-offloader-migrate-from-r2');
        var statusDiv = (type === 'to_r2') ? $('#iwp-offloader-migration-to-r2-result') : $('#iwp-offloader-migration-from-r2-result');
        state = state || { migrated: 0, skipped: 0, failed: 0, originalText: button.text() };

        var migrationAction = (type === 'to_r2') ?
            $('input[name="iwp-offloader-migration-to-r2-action"]:checked').val() :
            $('input[name="iwp-offloader-migration-from-r2-action"]:checked').val();

        if (page === 1) {
            showNotice(statusDiv, 'info', '', iwpOffloaderAdmin.strings.startingMigration);
            button.text(iwpOffloaderAdmin.strings.processing).prop('disabled', true);
        }

        var data = {
            'action': (type === 'to_r2') ? 'iwp_offloader_migrate_to_r2' : 'iwp_offloader_migrate_from_r2',
            'nonce': iwpOffloaderAdmin.migration_nonce,
            'migration_action': migrationAction,
            'page': page
        };

        $.ajax({
            url: iwpOffloaderAdmin.ajax_url,
            type: 'POST',
            data: data,
            timeout: 30000 // 30 second timeout
        })
            .done(function (response) {
                if (response.success) {
                    var message = response.data.message;
                    var total_files = response.data.total_files;
                    var processed_count = response.data.processed_count;
                    var skipped_count = response.data.skipped_count;
                    var failed_count = response.data.failed_count;
                    var next_page = response.data.next_page;
                    var total_pages = response.data.total_pages;

                    state.migrated += processed_count;
                    state.skipped += skipped_count;
                    state.failed += failed_count;
                    var progressMessage = iwpOffloaderAdmin.strings.progress.replace('%1$s', page).replace('%2$s', total_pages).replace('%3$s', total_files).replace('%4$s', state.migrated).replace('%5$s', state.skipped).replace('%6$s', state.failed);
                    showNotice(statusDiv, 'info', '', progressMessage);

                    if (next_page > 0 && next_page <= total_pages) {
                        // Pause briefly before requesting the next batch.
                        setTimeout(function () {
                            startMigration(type, next_page, state);
                        }, 1000);
                    } else {
                        // The migration is complete.
                        var completionMessage = iwpOffloaderAdmin.strings.complete.replace('%1$s', total_files).replace('%2$s', state.migrated).replace('%3$s', state.skipped).replace('%4$s', state.failed);
                        showNotice(statusDiv, 'success', '', completionMessage);
                        button.text(state.originalText).prop('disabled', false);
                    }
                } else {
                    showNotice(statusDiv, 'error', iwpOffloaderAdmin.strings.failed, getAjaxMessage(response));
                    button.text(state.originalText).prop('disabled', false);
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                var errorMessage = iwpOffloaderAdmin.strings.unexpectedError;
                if (jqXHR.responseText) {
                    try {
                        var jsonResponse = JSON.parse(jqXHR.responseText);
                        errorMessage = getAjaxMessage(jsonResponse);
                    } catch (e) {
                        errorMessage = iwpOffloaderAdmin.strings.serverResponse + jqXHR.responseText;
                    }
                }

                if (textStatus === 'timeout') {
                    errorMessage = iwpOffloaderAdmin.strings.timeout;
                }

                showNotice(statusDiv, 'error', iwpOffloaderAdmin.strings.failed, errorMessage);
                button.text(state.originalText).prop('disabled', false);
            });
    }

    // Handle the migrate-to-storage button.
    $('#iwp-offloader-migrate-to-r2').on('click', function (e) {
        e.preventDefault();
        startMigration('to_r2', 1);
    });

    // Handle the restore-from-storage button.
    $('#iwp-offloader-migrate-from-r2').on('click', function (e) {
        e.preventDefault();
        startMigration('from_r2', 1);
    });

  
});
