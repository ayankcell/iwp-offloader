jQuery(document).ready(function ($) {

    function getAjaxMessage(response) {
        if (response.data && response.data.message) {
            return response.data.message;
        }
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

    /**
     * Fungsi untuk memulai proses migrasi secara bertahap
     * @param {string} type Tipe migrasi: 'to_r2' atau 'from_r2'
     * @param {number} page Halaman yang sedang diproses
     */
    function startMigration(type, page) {
        var button = (type === 'to_r2') ? $('#iwp-offloader-migrate-to-r2') : $('#iwp-offloader-migrate-from-r2');
        var statusDiv = (type === 'to_r2') ? $('#iwp-offloader-migration-to-r2-result') : $('#iwp-offloader-migration-from-r2-result');
        var originalText = button.text();

        var migrationAction = (type === 'to_r2') ?
            $('input[name="iwp-offloader-migration-to-r2-action"]:checked').val() :
            $('input[name="iwp-offloader-migration-from-r2-action"]:checked').val();

        if (page === 1) {
            statusDiv.html('<div class="notice notice-info is-dismissible"><p><strong>Memulai migrasi...</strong></p></div>');
            button.text('Memproses...').prop('disabled', true);
        }

        var data = {
            'action': (type === 'to_r2') ? 'iwp_offloader_migrate_to_r2' : 'iwp_offloader_migrate_from_r2',
            'nonce': iwpOffloaderAdmin.migration_nonce,
            'migration_action': migrationAction,
            'page': page
        };

        console.log('Sending migration request:', data);

        $.ajax({
            url: iwpOffloaderAdmin.ajax_url,
            type: 'POST',
            data: data,
            timeout: 30000 // 30 second timeout
        })
            .done(function (response) {
                console.log('Migration response:', response);

                if (response.success) {
                    var message = response.data.message;
                    var total_files = response.data.total_files;
                    var processed_count = response.data.processed_count;
                    var failed_count = response.data.failed_count;
                    var next_page = response.data.next_page;
                    var total_pages = response.data.total_pages;

                    var progressMessage = `Memproses... (Halaman ${page}/${total_pages}) - Total: ${total_files}, Berhasil: ${processed_count}, Gagal: ${failed_count}`;
                    statusDiv.html('<div class="notice notice-info is-dismissible"><p><strong>' + progressMessage + '</strong></p></div>');

                    if (next_page > 0 && next_page <= total_pages) {
                        // Tunggu sebentar sebelum melanjutkan ke halaman berikutnya
                        setTimeout(function () {
                            startMigration(type, next_page);
                        }, 1000);
                    } else {
                        // Migrasi selesai
                        var completionMessage = `Migrasi selesai! Total diproses: ${total_files}, Berhasil: ${processed_count}, Gagal: ${failed_count}`;
                        statusDiv.html('<div class="notice notice-success is-dismissible"><p><strong>' + completionMessage + '</strong></p></div>');
                        button.text(originalText).prop('disabled', false);
                    }
                } else {
                    statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + getAjaxMessage(response) + '</p></div>');
                    button.text(originalText).prop('disabled', false);
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.error('Migration failed:', jqXHR, textStatus, errorThrown);

                var errorMessage = "Terjadi kesalahan yang tidak terduga. Silakan periksa log server.";
                if (jqXHR.responseText) {
                    try {
                        var jsonResponse = JSON.parse(jqXHR.responseText);
                        errorMessage = getAjaxMessage(jsonResponse);
                    } catch (e) {
                        errorMessage = "Terjadi kesalahan. Respons server: " + jqXHR.responseText;
                    }
                }

                if (textStatus === 'timeout') {
                    errorMessage = "Request timeout. Server membutuhkan waktu terlalu lama untuk merespons.";
                }

                statusDiv.html('<div class="notice notice-error is-dismissible"><p><strong>Gagal:</strong> ' + errorMessage + '</p></div>');
                button.text(originalText).prop('disabled', false);
            });
    }

    // Handler untuk tombol migrasi ke R2
    $('#iwp-offloader-migrate-to-r2').on('click', function (e) {
        e.preventDefault();
        startMigration('to_r2', 1);
    });

    // Handler untuk tombol migrasi dari R2
    $('#iwp-offloader-migrate-from-r2').on('click', function (e) {
        e.preventDefault();
        startMigration('from_r2', 1);
    });

  
});