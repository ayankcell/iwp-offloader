jQuery(document).ready(function ($) {

    /**
     * Mengambil pesan dari objek respons AJAX yang tidak konsisten.
     * @param {object} response Objek respons dari AJAX.
     * @returns {string} Pesan yang relevan atau pesan fallback.
     */
    function getAjaxMessage(response) {
        // Coba baca dari format wp_send_json_success (mengandung 'data')
        if (response.data && response.data.message) {
            return response.data.message;
        }
        // Coba baca dari format wp_send_json (mengandung 'message')
        if (response.message) {
            return response.message;
        }
        return 'Respons tidak valid dari server.';
    }

    // Handler untuk tombol test koneksi
    $('#iwp-offloader-test-connection').on('click', function (e) {
        e.preventDefault();
        var button = $(this);
        var statusDiv = $('#iwp-offloader-test-result');
        var originalText = button.text();

        statusDiv.html('<div class="notice notice-info is-dismissible"><p><strong>Menguji koneksi...</strong></p></div>');
        button.text('Menguji...').prop('disabled', true);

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
                    statusDiv.html('<div class="notice notice-success is-dismissible"><p><strong>Berhasil:</strong> ' + message + '</p></div>');
                } else {
                    statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + message + '</p></div>');
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                var errorMessage = "Terjadi kesalahan yang tidak terduga. Silakan periksa log server.";
                if (jqXHR.responseText) {
                    try {
                        var jsonResponse = JSON.parse(jqXHR.responseText);
                        errorMessage = getAjaxMessage(jsonResponse);
                    } catch (e) {
                        errorMessage = "Terjadi kesalahan. Respons server: " + jqXHR.responseText;
                    }
                }
                statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + errorMessage + '</p></div>');
            })
            .always(function () {
                button.text(originalText).prop('disabled', false);
            });
    });

    // Handler untuk tombol migrasi ke R2
    $('#iwp-offloader-migrate-to-r2').on('click', function (e) {
        e.preventDefault();
        var button = $(this);
        var statusDiv = $('#iwp-offloader-migration-to-r2-result');
        var originalText = button.text();

        statusDiv.html('<div class="notice notice-info is-dismissible"><p><strong>Migrasi sedang diproses...</strong> Jangan tutup halaman ini.</p></div>');
        button.text('Memproses...').prop('disabled', true);

        var migrationAction = $('input[name="iwp-offloader-migration-to-r2-action"]:checked').val();

        var data = {
            'action': 'iwp_offloader_migrate_to_r2',
            'nonce': iwpOffloaderAdmin.migration_nonce,
            'migration_action': migrationAction
        };

        $.ajax({
            url: iwpOffloaderAdmin.ajax_url,
            type: 'POST',
            data: data
        })
            .done(function (response) {
                var message = getAjaxMessage(response);
                if (response.success) {
                    statusDiv.html('<div class="notice notice-success is-dismissible"><p><strong>Berhasil:</strong> ' + message + '</p></div>');
                } else {
                    statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + message + '</p></div>');
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                var errorMessage = "Terjadi kesalahan yang tidak terduga. Silakan periksa log server.";
                if (jqXHR.responseText) {
                    try {
                        var jsonResponse = JSON.parse(jqXHR.responseText);
                        errorMessage = getAjaxMessage(jsonResponse);
                    } catch (e) {
                        errorMessage = "Terjadi kesalahan. Respons server: " + jqXHR.responseText;
                    }
                }
                statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + errorMessage + '</p></div>');
            })
            .always(function () {
                button.text(originalText).prop('disabled', false);
            });
    });

    // Handler untuk tombol migrasi dari R2
    $('#iwp-offloader-migrate-from-r2').on('click', function (e) {
        e.preventDefault();
        var button = $(this);
        var statusDiv = $('#iwp-offloader-migration-from-r2-result');
        var originalText = button.text();

        statusDiv.html('<div class="notice notice-info is-dismissible"><p><strong>Migrasi sedang diproses...</strong> Jangan tutup halaman ini.</p></div>');
        button.text('Memproses...').prop('disabled', true);

        var migrationAction = $('input[name="iwp-offloader-migration-from-r2-action"]:checked').val();

        var data = {
            'action': 'iwp_offloader_migrate_from_r2',
            'nonce': iwpOffloaderAdmin.migration_nonce,
            'migration_action': migrationAction
        };

        $.ajax({
            url: iwpOffloaderAdmin.ajax_url,
            type: 'POST',
            data: data
        })
            .done(function (response) {
                var message = getAjaxMessage(response);
                if (response.success) {
                    statusDiv.html('<div class="notice notice-success is-dismissible"><p><strong>Berhasil:</strong> ' + message + '</p></div>');
                } else {
                    statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + message + '</p></div>');
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                var errorMessage = "Terjadi kesalahan yang tidak terduga. Silakan periksa log server.";
                if (jqXHR.responseText) {
                    try {
                        var jsonResponse = JSON.parse(jqXHR.responseText);
                        errorMessage = getAjaxMessage(jsonResponse);
                    } catch (e) {
                        errorMessage = "Terjadi kesalahan. Respons server: " + jqXHR.responseText;
                    }
                }
                statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + errorMessage + '</p></div>');
            })
            .always(function () {
                button.text(originalText).prop('disabled', false);
            });
    });
});