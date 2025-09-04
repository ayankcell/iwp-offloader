jQuery(document).ready(function ($) {
    // Logika untuk tombol test koneksi
    $('#iwp-offloader-test-connection').on('click', function (e) {
        e.preventDefault();

        var $button = $(this);
        var $resultDiv = $('#iwp-offloader-test-result');
        $resultDiv.removeClass('notice notice-success notice-error').html('<p>Mencoba koneksi ke Cloudflare R2... <span class="spinner is-active"></span></p>');
        $button.prop('disabled', true);

        var formData = $('form[action="options.php"]').serializeArray();
        var settings = {};
        formData.forEach(function (item) {
            if (item.name.startsWith('iwp_offloader_settings[')) {
                var name = item.name.substring(item.name.indexOf('[') + 1, item.name.indexOf(']'));
                settings[name] = item.value;
            }
        });

        $.ajax({
            url: iwpOffloaderAdmin.ajax_url,
            type: 'POST',
            data: {
                action: 'iwp_offloader_test_connection',
                nonce: iwpOffloaderAdmin.test_connection_nonce, // <-- Perbaikan di sini
                settings: settings
            },
            success: function (response) {
                if (response.status === 'success') {
                    $resultDiv.addClass('notice notice-success').html('<p><strong>Sukses:</strong> ' + response.message + '</p>');
                } else {
                    $resultDiv.addClass('notice notice-error').html('<p><strong>Gagal:</strong> ' + response.message + '</p>');
                }
            },
            error: function (jqXHR, textStatus, errorThrown) {
                $resultDiv.addClass('notice notice-error').html('<p><strong>Error AJAX:</strong> ' + textStatus + ' - ' + errorThrown + '</p>');
            },
            complete: function () {
                $button.prop('disabled', false);
            }
        });
    });

    // Logika untuk tombol migrasi ke R2
    $('#iwp-offloader-migrate-to-r2').on('click', function (e) {
        e.preventDefault();

        var $button = $(this);
        var $resultDiv = $('#iwp-offloader-migration-to-r2-result');
        var actionType = $('input[name="iwp-offloader-migration-to-r2-action"]:checked').val();
        var offset = 0;
        var limit = 10;

        $button.prop('disabled', true).text('Memproses...');
        $resultDiv.removeClass('notice notice-success notice-error').html('<p class="spinner is-active">Memulai migrasi ke R2...</p>');

        function migrate_to_r2_batch() {
            $.ajax({
                url: iwpOffloaderAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'iwp_offloader_migrate_to_r2',
                    nonce: iwpOffloaderAdmin.migration_nonce, // <-- Perbaikan di sini
                    offset: offset,
                    limit: limit,
                    action_type: actionType
                },
                success: function (response) {
                    if (response.success) {
                        $resultDiv.html('<p class="spinner is-active">Memproses ' + response.data.processed + ' dari ' + response.data.total + ' file. ' + response.data.message + '</p>');

                        if (response.data.has_more) {
                            offset += limit;
                            migrate_to_r2_batch();
                        } else {
                            $resultDiv.html('<p class="notice notice-success"><strong>Selesai:</strong> Semua file media telah diproses!</p>');
                            $button.prop('disabled', false).text('Mulai Migrasi ke R2');
                        }
                    } else {
                        $resultDiv.html('<p class="notice notice-error"><strong>Gagal:</strong> ' + response.data + '</p>');
                        $button.prop('disabled', false).text('Mulai Migrasi ke R2');
                    }
                },
                error: function () {
                    $resultDiv.html('<p class="notice notice-error"><strong>Error AJAX:</strong> Terjadi kesalahan. Silakan coba lagi.</p>');
                    $button.prop('disabled', false).text('Mulai Migrasi ke R2');
                }
            });
        }

        migrate_to_r2_batch();
    });

    // Logika untuk tombol migrasi dari R2 ke Lokal
    $('#iwp-offloader-migrate-from-r2').on('click', function (e) {
        e.preventDefault();

        var $button = $(this);
        var $resultDiv = $('#iwp-offloader-migration-from-r2-result');
        var actionType = $('input[name="iwp-offloader-migration-from-r2-action"]:checked').val();
        var offset = 0;
        var limit = 10;

        $button.prop('disabled', true).text('Memproses...');
        $resultDiv.removeClass('notice notice-success notice-error').html('<p class="spinner is-active">Memulai migrasi dari R2 ke lokal...</p>');

        function migrate_from_r2_batch() {
            $.ajax({
                url: iwpOffloaderAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'iwp_offloader_migrate_from_r2',
                    nonce: iwpOffloaderAdmin.migration_nonce, // <-- Perbaikan di sini
                    offset: offset,
                    limit: limit,
                    action_type: actionType
                },
                success: function (response) {
                    if (response.success) {
                        $resultDiv.html('<p class="spinner is-active">Memproses ' + response.data.processed + ' dari ' + response.data.total + ' file. ' + response.data.message + '</p>');

                        if (response.data.has_more) {
                            offset += limit;
                            migrate_from_r2_batch();
                        } else {
                            $resultDiv.html('<p class="notice notice-success"><strong>Selesai:</strong> Semua file media telah diproses!</p>');
                            $button.prop('disabled', false).text('Mulai Salin dari R2');
                        }
                    } else {
                        $resultDiv.html('<p class="notice notice-error"><strong>Gagal:</strong> ' + response.data + '</p>');
                        $button.prop('disabled', false).text('Mulai Salin dari R2');
                    }
                },
                error: function () {
                    $resultDiv.html('<p class="notice notice-error"><strong>Error AJAX:</strong> Terjadi kesalahan. Silakan coba lagi.</p>');
                    $button.prop('disabled', false).text('Mulai Salin dari R2');
                }
            });
        }

        migrate_from_r2_batch();
    });
});