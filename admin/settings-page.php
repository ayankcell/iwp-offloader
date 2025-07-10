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
            'placeholder' => 'Contoh: wp-media (kosongkan jika tidak perlu)',
            'description' => 'Opsional. Jalur folder di dalam bucket R2 tempat file akan disimpan. Jangan gunakan slash di awal atau akhir.'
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
            'options'     => array(
                'private'       => 'Private',
                'public-read'   => 'Public Read',
            ),
            'description' => 'Kontrol akses untuk objek yang diunggah. Pilih "Public Read" jika Anda ingin file dapat diakses publik.'
        )
    );

    // --- BAGIAN BARU UNTUK OPSI WPCOM CDN ---
    add_settings_section(
        'iwp_offloader_section_wpcom_cdn', // ID section baru
        'Pengaturan WordPress.com Image CDN (i.wp.com)', // Judul section baru
        'iwp_offloader_section_wpcom_cdn_callback', // Callback deskripsi section baru
        'iwp-offloader'                  // Halaman tempat section ditampilkan
    );

    add_settings_field(
        'enable_wpcom_cdn',
        'Aktifkan WordPress.com Image CDN',
        'iwp_offloader_toggle_wpcom_cdn_callback',
        'iwp-offloader',
        'iwp_offloader_section_wpcom_cdn'
    );
    // --- AKHIR BAGIAN BARU ---
}
add_action('admin_init', 'iwp_offloader_settings_init');

/**
 * Callback untuk deskripsi section WordPress.com CDN
 */
function iwp_offloader_section_wpcom_cdn_callback()
{
    echo '<p>Aktifkan opsi ini untuk secara otomatis mengarahkan semua URL gambar ke WordPress.com Image CDN (i.wp.com) untuk optimasi dan caching tambahan.</p>';
}

/**
 * Callback untuk toggle WordPress.com CDN
 */
function iwp_offloader_toggle_wpcom_cdn_callback()
{
    $options = get_option('iwp_offloader_settings');
    $checked = isset($options['enable_wpcom_cdn']) && $options['enable_wpcom_cdn'] === 'yes' ? 'checked' : '';
    echo '<input type="checkbox" id="enable_wpcom_cdn" name="iwp_offloader_settings[enable_wpcom_cdn]" value="yes" ' . $checked . '>';
    echo '<label for="enable_wpcom_cdn">Centang untuk mengaktifkan penggunaan WordPress.com Image CDN.</label>';
    echo '<p class="description">Ini akan memproses semua URL gambar agar dilayani melalui i.wp.com. Fitur ini bekerja baik bersama offloader R2.</p>';
}

/**
 * Callback untuk deskripsi section R2
 */
function iwp_offloader_section_general_callback()
{
    echo '<p>Masukkan detail koneksi Cloudflare R2 Anda di bawah ini. Pastikan Anda telah mengatur Access Key dan Secret Key yang benar.</p>';
}

/**
 * Callback untuk input teks
 */
function iwp_offloader_text_input_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $value   = isset($options[$args['name']]) ? sanitize_text_field($options[$args['name']]) : '';
    echo '<input type="text" id="' . esc_attr($args['name']) . '" name="iwp_offloader_settings[' . esc_attr($args['name']) . ']" value="' . esc_attr($value) . '" class="regular-text" placeholder="' . esc_attr($args['placeholder']) . '">';
    if (isset($args['description'])) {
        echo '<p class="description">' . esc_html($args['description']) . '</p>';
    }
}

/**
 * Callback untuk select box
 */
function iwp_offloader_select_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $value   = isset($options[$args['name']]) ? sanitize_text_field($options[$args['name']]) : '';
    echo '<select id="' . esc_attr($args['name']) . '" name="iwp_offloader_settings[' . esc_attr($args['name']) . ']">';
    foreach ($args['options'] as $key => $label) {
        echo '<option value="' . esc_attr($key) . '"' . selected($value, $key, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
    if (isset($args['description'])) {
        echo '<p class="description">' . esc_html($args['description']) . '</p>';
    }
}

/**
 * Callback untuk toggle upload
 */
function iwp_offloader_toggle_upload_callback()
{
    $options = get_option('iwp_offloader_settings');
    $checked = isset($options['upload_to_r2']) && $options['upload_to_r2'] === 'yes' ? 'checked' : '';
    echo '<input type="checkbox" id="upload_to_r2" name="iwp_offloader_settings[upload_to_r2]" value="yes" ' . $checked . '>';
    echo '<label for="upload_to_r2">Centang untuk mengaktifkan upload media ke Cloudflare R2.</label>';
    echo '<p class="description">Jika diaktifkan, semua unggahan media baru akan disimpan ke Cloudflare R2.</p>';
}

/**
 * Fungsi untuk menampilkan halaman pengaturan
 */
function iwp_offloader_settings_page_callback()
{
?>
    <div class="wrap">
        <h1>IWP - IWakPeyek Offloader Settings</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('iwp_offloader_group');
            do_settings_sections('iwp-offloader');
            ?>
            <p class="submit">
                <?php submit_button('Save Changes', 'primary', 'submit', false); ?>
                <button type="button" class="button button-secondary" id="iwp-offloader-test-connection">Test Connection</button>
            </p>
            <div id="iwp-offloader-test-result"></div>
        </form>
    </div>
<?php
}
