jQuery(document).ready(function ($) {
    $('#iwp-offloader-test-connection').on('click', function (e) {
        e.preventDefault();

        var $button = $(this);
        var $resultDiv = $('#iwp-offloader-test-result');

        // Sembunyikan hasil sebelumnya dan tampilkan loading
        $resultDiv.removeClass('notice notice-success notice-error').html('<p>Mencoba koneksi ke Cloudflare R2... <span class="spinner is-active"></span></p>');
        $button.prop('disabled', true); // Nonaktifkan tombol saat proses

        // Ambil semua data form pengaturan
        var formData = $('form[action="options.php"]').serializeArray();
        var settings = {};
        formData.forEach(function (item) {
            // Kita hanya butuh nilai dari input pengaturan, bukan hidden fields WP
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
                nonce: iwpOffloaderAdmin.nonce,
                settings: settings // Kirim pengaturan yang saat ini ada di form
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
                $button.prop('disabled', false); // Aktifkan kembali tombol
            }
        });
    });
});