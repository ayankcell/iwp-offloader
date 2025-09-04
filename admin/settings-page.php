<?php
// Pastikan file tidak diakses secara langsung
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Menambahkan menu pengaturan ke dashboard WordPress
 */
function iwp_offloader_add_admin_menu()
{
    add_options_page(
        'IWP Offloader Settings', // Judul halaman
        'IWP Offloader',          // Teks menu
        'manage_options',         // Kemampuan yang dibutuhkan untuk mengakses halaman
        'iwp-offloader',          // Slug menu
        'iwp_offloader_settings_page_callback' // Fungsi callback untuk menampilkan halaman
    );
}
add_action('admin_menu', 'iwp_offloader_add_admin_menu');

/**
 * Mendaftarkan pengaturan plugin
 */
function iwp_offloader_settings_init()
{
    register_setting(
        'iwp_offloader_group', // Nama grup pengaturan
        'iwp_offloader_settings' // Nama opsi yang akan disimpan di database
    );

    add_settings_section(
        'iwp_offloader_section_general', // ID section
        'Pengaturan Cloudflare R2',      // Judul section
        'iwp_offloader_section_general_callback', // Fungsi callback untuk deskripsi section
        'iwp-offloader'                  // Halaman tempat section ditampilkan
    );

    add_settings_field(
        'upload_to_r2',
        'Aktifkan Upload ke R2',
        'iwp_offloader_toggle_upload_callback',
        'iwp-offloader',
        'iwp_offloader_section_general'
    );

    add_settings_field(
        'r2_endpoint',
        'Endpoint R2',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_endpoint',
            'placeholder' => 'Contoh: https://<ACCOUNT_ID>.r2.cloudflarestorage.com',
            'description' => 'Endpoint untuk Cloudflare R2 Anda.'
        )
    );

    add_settings_field(
        'r2_bucket',
        'Nama Bucket R2',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_bucket',
            'placeholder' => 'Contoh: sadiskon',
            'description' => 'Nama bucket R2 Anda.'
        )
    );

    add_settings_field(
        'r2_access_key',
        'Access Key ID',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_access_key',
            'placeholder' => 'Contoh: 3065691d8165890632a7741614772c42',
            'description' => 'Access Key ID dari kredensial R2 Anda.'
        )
    );

    add_settings_field(
        'r2_secret_key',
        'Secret Access Key',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_secret_key',
            'placeholder' => 'Contoh: 998473633ba0540ba67963f524a7f0ee086765b0d0fc73b11fb1913df29bcab6',
            'description' => 'Secret Access Key dari kredensial R2 Anda.'
        )
    );

    add_settings_field(
        'r2_bucket_url',
        'URL Publik Bucket R2',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_bucket_url',
            'placeholder' => 'Contoh: https://seminung.sadiskon.com',
            'description' => 'URL publik untuk bucket R2 Anda (misalnya, custom domain atau R2.dev public URL).'
        )
    );

    add_settings_field(
        'r2_region',
        'Region R2',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_region',
            'placeholder' => 'Contoh: auto',
            'description' => 'Region untuk R2 Anda. Untuk Cloudflare R2, umumnya adalah "auto".'
        )
    );

    add_settings_field(
        'r2_upload_path_prefix',
        'Prefix Folder R2',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_upload_path_prefix',
            'placeholder' => 'Contoh: media',
            'description' => 'Opsional: Tentukan folder prefix di dalam bucket R2 untuk media.'
        )
    );

    add_settings_field(
        'r2_object_acl',
        'Object ACL',
        'iwp_offloader_select_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_object_acl',
            'options'     => array('private' => 'Private', 'public-read' => 'Public Read'),
            'description' => 'Izin akses untuk objek yang diunggah. Pastikan bucket Anda mendukung "public-read" jika ingin menggunakannya.'
        )
    );

    // Bagian untuk integrasi CDN
    add_settings_section(
        'iwp_offloader_section_cdn',
        'Pengaturan CDN',
        'iwp_offloader_section_cdn_callback',
        'iwp-offloader'
    );

    add_settings_field(
        'enable_wpcom_cdn',
        'Aktifkan WP.com CDN',
        'iwp_offloader_toggle_wpcom_cdn_callback',
        'iwp-offloader',
        'iwp_offloader_section_cdn'
    );

    add_settings_field(
        'enable_wsrv_nl_cdn',
        'Aktifkan wsrv.nl CDN',
        'iwp_offloader_toggle_wsrv_nl_cdn_callback',
        'iwp-offloader',
        'iwp_offloader_section_cdn'
    );

    add_settings_field(
        'wsrv_nl_crop_position',
        'Posisi Crop Default',
        'iwp_offloader_select_callback',
        'iwp-offloader',
        'iwp_offloader_section_cdn',
        array(
            'name'        => 'wsrv_nl_crop_position',
            'options'     => array(
                'center' => 'Tengah (Default)',
                'top'    => 'Atas',
                'bottom' => 'Bawah',
                'left'   => 'Kiri',
                'right'  => 'Kanan',
                'auto'   => 'Otomatis'
            ),
            'description' => 'Tentukan posisi crop default untuk semua gambar.'
        )
    );

    // --- Bagian baru untuk fitur migrasi media ---
    add_settings_section(
        'iwp_offloader_section_migration', // ID section
        'Migrasi Media',                // Judul section
        'iwp_offloader_section_migration_callback', // Callback
        'iwp-offloader'                  // Halaman
    );

    add_settings_field(
        'migrate_to_r2_button',
        'Migrasi ke R2',
        'iwp_offloader_migrate_to_r2_button_callback',
        'iwp-offloader',
        'iwp_offloader_section_migration'
    );

    add_settings_field(
        'migrate_from_r2_button',
        'Migrasi dari R2',
        'iwp_offloader_migrate_from_r2_button_callback',
        'iwp-offloader',
        'iwp_offloader_section_migration'
    );
}
add_action('admin_init', 'iwp_offloader_settings_init');


/**
 * Callback untuk halaman pengaturan plugin.
 */
function iwp_offloader_settings_page_callback()
{
?>
    <div class="wrap">
        <h2><?php echo esc_html(get_admin_page_title()); ?></h2>
        <?php settings_errors(); ?>
        <form action="options.php" method="post">
            <?php
            settings_fields('iwp_offloader_group');
            do_settings_sections('iwp-offloader');
            submit_button('Simpan Pengaturan');
            ?>
        </form>
        <hr>
        <h3>Tes Koneksi</h3>
        <p>Gunakan tombol ini untuk menguji apakah kredensial R2 Anda valid.</p>
        <button id="iwp-offloader-test-connection" class="button button-secondary">Uji Koneksi</button>
        <div id="iwp-offloader-test-result"></div>
    </div>
<?php
}

/**
 * Callback untuk section pengaturan umum.
 */
function iwp_offloader_section_general_callback()
{
    echo '<p>Masukkan detail koneksi Cloudflare R2 Anda.</p>';
}

/**
 * Callback untuk section CDN.
 */
function iwp_offloader_section_cdn_callback()
{
    echo '<p>Pilih CDN untuk mengoptimalkan gambar Anda. Jangan aktifkan keduanya secara bersamaan. Jika keduanya diaktifkan, **wsrv.nl** akan diutamakan.</p>';
}

/**
 * Callback untuk input teks pengaturan.
 * @param array $args Argumen field.
 */
function iwp_offloader_text_input_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $name = isset($args['name']) ? $args['name'] : '';
    $placeholder = isset($args['placeholder']) ? $args['placeholder'] : '';
    $description = isset($args['description']) ? $args['description'] : '';
    $value = isset($options[$name]) ? esc_attr($options[$name]) : '';
?>
    <input type="text" name="iwp_offloader_settings[<?php echo esc_attr($name); ?>]" value="<?php echo $value; ?>" placeholder="<?php echo esc_attr($placeholder); ?>" style="width: 100%; max-width: 500px;">
    <?php
    if (!empty($description)) {
        echo '<p class="description">' . esc_html($description) . '</p>';
    }
}

/**
 * Callback untuk toggle switch pengaturan.
 * @param array $args Argumen field.
 */
function iwp_offloader_toggle_upload_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $checked = isset($options['upload_to_r2']) && $options['upload_to_r2'] === 'yes' ? 'checked' : '';
    ?>
    <label class="switch">
        <input type="checkbox" name="iwp_offloader_settings[upload_to_r2]" value="yes" <?php echo $checked; ?>>
        <span class="slider round"></span>
    </label>
    <p class="description">Aktifkan ini untuk mengunggah media baru ke Cloudflare R2.</p>
<?php
}

/**
 * Callback untuk toggle switch WP.com CDN.
 */
function iwp_offloader_toggle_wpcom_cdn_callback()
{
    $options = get_option('iwp_offloader_settings');
    $checked = isset($options['enable_wpcom_cdn']) && $options['enable_wpcom_cdn'] === 'yes' ? 'checked' : '';
?>
    <label class="switch">
        <input type="checkbox" name="iwp_offloader_settings[enable_wpcom_cdn]" value="yes" <?php echo $checked; ?>>
        <span class="slider round"></span>
    </label>
    <p class="description">Mengaktifkan CDN WordPress.com untuk media yang di-offload. <strong>CATATAN:</strong> Ini bisa menyebabkan masalah jika Anda menggunakan offloading untuk file non-gambar (video, dokumen, dll.).</p>
<?php
}

/**
 * Callback untuk toggle switch wsrv.nl CDN.
 */
function iwp_offloader_toggle_wsrv_nl_cdn_callback()
{
    $options = get_option('iwp_offloader_settings');
    $checked = isset($options['enable_wsrv_nl_cdn']) && $options['enable_wsrv_nl_cdn'] === 'yes' ? 'checked' : '';
?>
    <label class="switch">
        <input type="checkbox" name="iwp_offloader_settings[enable_wsrv_nl_cdn]" value="yes" <?php echo $checked; ?>>
        <span class="slider round"></span>
    </label>
    <p class="description">Mengaktifkan pengoptimalan gambar melalui wsrv.nl untuk media yang di-offload.</p>
<?php
}

/**
 * Callback untuk select input.
 * @param array $args Argumen field.
 */
function iwp_offloader_select_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $name = isset($args['name']) ? $args['name'] : '';
    $field_options = isset($args['options']) ? $args['options'] : array();
    $description = isset($args['description']) ? $args['description'] : '';
    $selected_value = isset($options[$name]) ? $options[$name] : '';
?>
    <select name="iwp_offloader_settings[<?php echo esc_attr($name); ?>]">
        <?php foreach ($field_options as $value => $label) : ?>
            <option value="<?php echo esc_attr($value); ?>" <?php selected($selected_value, $value); ?>>
                <?php echo esc_html($label); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <?php
    if (!empty($description)) {
        echo '<p class="description">' . esc_html($description) . '</p>';
    }
}


/**
 * Callback untuk section migrasi media.
 */
function iwp_offloader_section_migration_callback()
{
    echo '<p>Gunakan fitur di bawah ini untuk memindahkan semua media dari direktori lokal ke Cloudflare R2, atau sebaliknya.</p>';
}

/**
 * Callback untuk menampilkan tombol "Migrasi ke R2".
 */
function iwp_offloader_migrate_to_r2_button_callback()
{
    ?>
    <p class="description">Ini akan mencari semua file di `wp-content/uploads/` yang terdaftar di media library, dan mengunggahnya ke R2 jika belum ada.</p>

    <label for="iwp-offloader-migration-to-r2-action-copy">
        <input type="radio" id="iwp-offloader-migration-to-r2-action-copy" name="iwp-offloader-migration-to-r2-action" value="copy" checked>
        Salin dan biarkan file asal
    </label><br>

    <label for="iwp-offloader-migration-to-r2-action-move">
        <input type="radio" id="iwp-offloader-migration-to-r2-action-move" name="iwp-offloader-migration-to-r2-action" value="move">
        Salin dan hapus file asal
    </label>

    <button id="iwp-offloader-migrate-to-r2" class="button button-primary" style="margin-top: 10px;">
        Mulai Migrasi ke R2
    </button>
    <div id="iwp-offloader-migration-to-r2-result" class="iwp-offloader-migration-status"></div>
<?php
}

/**
 * Callback untuk menampilkan tombol "Migrasi dari R2".
 */
function iwp_offloader_migrate_from_r2_button_callback()
{
?>
    <p class="description">Ini akan menyalin semua file dari Cloudflare R2 ke `wp-content/uploads/` berdasarkan data di media library.</p>

    <label for="iwp-offloader-migration-from-r2-action-copy">
        <input type="radio" id="iwp-offloader-migration-from-r2-action-copy" name="iwp-offloader-migration-from-r2-action" value="copy" checked>
        Salin dan biarkan file asal
    </label><br>

    <label for="iwp-offloader-migration-from-r2-action-move">
        <input type="radio" id="iwp-offloader-migration-from-r2-action-move" name="iwp-offloader-migration-from-r2-action" value="move">
        Salin dan hapus file asal (dari R2)
    </label>

    <button id="iwp-offloader-migrate-from-r2" class="button button-secondary" style="margin-top: 10px; background-color: #e0e0e0;">
        Mulai Salin dari R2
    </button>
    <div id="iwp-offloader-migration-from-r2-result" class="iwp-offloader-migration-status"></div>
<?php
}

/**
 * Mendaftarkan semua hook AJAX.
 */
function iwp_offloader_register_ajax_hooks()
{
    add_action('wp_ajax_iwp_offloader_test_connection', 'iwp_offloader_ajax_test_connection');
    add_action('wp_ajax_iwp_offloader_migrate_to_r2', 'iwp_offloader_migrate_to_r2_callback');
    add_action('wp_ajax_iwp_offloader_migrate_from_r2', 'iwp_offloader_migrate_from_r2_callback');
}
add_action('init', 'iwp_offloader_register_ajax_hooks');


/**
 * Handler AJAX untuk tes koneksi R2
 */
function iwp_offloader_ajax_test_connection()
{
    // Pastikan nonce valid untuk keamanan
    check_ajax_referer('iwp_offloader_test_connection_nonce', 'nonce');

    // Pastikan AWS SDK dimuat
    if (! class_exists('Aws\S3\S3Client')) {
        wp_send_json_error(array('message' => 'AWS SDK tidak ditemukan. Pastikan sudah terinstal dengan Composer.'));
    }

    $posted_settings = isset($_POST['settings']) ? wp_parse_args($_POST['settings']) : array();
    $options = array_merge(get_option('iwp_offloader_settings', array()), $posted_settings);

    // Panggil fungsi tes koneksi
    $result = iwp_offloader_test_r2_connection($options);

    wp_send_json($result);
}

/**
 * Handler AJAX untuk migrasi ke R2
 */
function iwp_offloader_migrate_to_r2_callback()
{
    // Pastikan pengguna memiliki izin dan nonce valid
    if (! current_user_can('manage_options') || ! check_ajax_referer('iwp_offloader_migration_nonce', 'nonce', false)) {
        wp_send_json_error(array('message' => 'Anda tidak memiliki izin yang cukup atau sesi Anda telah kedaluwarsa.'));
    }

    $migration_action = isset($_POST['migration_action']) ? sanitize_text_field($_POST['migration_action']) : 'copy';

    // Panggil fungsi utama migrasi
    $result = iwp_offloader_migrate_to_r2_logic($migration_action);

    // Kirimkan hasil dalam format JSON
    if ($result['success']) {
        wp_send_json_success(array('message' => $result['message']));
    } else {
        wp_send_json_error(array('message' => $result['message']));
    }
}

/**
 * Handler AJAX untuk migrasi dari R2
 */
function iwp_offloader_migrate_from_r2_callback()
{
    // Pastikan pengguna memiliki izin dan nonce valid
    if (! current_user_can('manage_options') || ! check_ajax_referer('iwp_offloader_migration_nonce', 'nonce', false)) {
        wp_send_json_error(array('message' => 'Anda tidak memiliki izin yang cukup atau sesi Anda telah kedaluwarsa.'));
    }

    $migration_action = isset($_POST['migration_action']) ? sanitize_text_field($_POST['migration_action']) : 'copy';

    // Panggil fungsi utama migrasi (placeholder)
    $result = iwp_offloader_migrate_from_r2_logic($migration_action);

    // Kirimkan hasil dalam format JSON
    if ($result['success']) {
        wp_send_json_success(array('message' => $result['message']));
    } else {
        wp_send_json_error(array('message' => $result['message']));
    }
}
