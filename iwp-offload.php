<?php

/**
 * Plugin Name: IWP - IWakPeyek Offloader
 * Plugin URI: https://sadiskon.com
 * Description: Mengunggah media WordPress ke Cloudflare R2 atau object storage yang kompatibel dengan S3.
 * Version: 1.0.4
 * Author: Ahyar
 * Author URI: https://ahyar.id
 * License: GPL2
 */

// Pastikan file tidak diakses secara langsung
if (! defined('ABSPATH')) {
    exit;
}

// Definisikan konstanta untuk jalur plugin
define('IWP_OFFLOADER_PATH', plugin_dir_path(__FILE__));
define('IWP_OFFLOADER_URL', plugin_dir_url(__FILE__));
define('IWP_OFFLOADER_SETTINGS_KEY', 'iwp_offloader_settings');

// Memuat file autoload Composer jika ada
if (file_exists(IWP_OFFLOADER_PATH . 'vendor/autoload.php')) {
    require_once IWP_OFFLOADER_PATH . 'vendor/autoload.php';
} else {
    // Tampilkan peringatan jika Composer tidak ditemukan.
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>IWP - IWakPeyek Offloader:</strong> AWS SDK for PHP tidak ditemukan. Pastikan Anda telah menginstalnya via Composer (<code>composer require aws/aws-sdk-php</code>) di direktori plugin atau tambahkan secara manual.</p></div>';
    });
}

// Memuat file-file yang diperlukan
require_once IWP_OFFLOADER_PATH . 'includes/r2-uploader.php';
require_once IWP_OFFLOADER_PATH . 'admin/settings-page.php';
// require_once IWP_OFFLOADER_PATH . 'includes/wsrv-nl-integration.php';

// Memuat file inti untuk manipulasi URL gambar
require_once IWP_OFFLOADER_PATH . 'includes/image-processor.php';

/**
 * Fungsi yang dijalankan saat plugin diaktivasi
 */
function iwp_offloader_activate()
{
    $default_settings = array(
        'r2_endpoint'           => '',
        'r2_bucket'             => '',
        'r2_access_key'         => '',
        'r2_secret_key'         => '',
        'r2_bucket_url'         => '',
        'r2_region'             => 'auto',
        'r2_object_acl'         => 'private',
        'upload_to_r2'          => 'no',
        'r2_upload_path_prefix' => '',
        'cdn_option'            => 'none',
        'wsrv_nl_crop_position' => 'center'
    );
    // Gunakan update_option untuk menghindari error jika opsi sudah ada
    update_option(IWP_OFFLOADER_SETTINGS_KEY, $default_settings, 'no');
}
register_activation_hook(__FILE__, 'iwp_offloader_activate');

/**
 * Fungsi yang dijalankan saat plugin dinonaktifkan
 */
function iwp_offloader_deactivate()
{
    // Tidak ada yang perlu dilakukan saat de-aktivasi untuk saat ini
}
register_deactivation_hook(__FILE__, 'iwp_offloader_deactivate');

/**
 * Enqueue script admin untuk AJAX test koneksi dan migrasi
 */
function iwp_offloader_admin_scripts()
{
    // Hanya enqueue di halaman pengaturan kita
    if (isset($_GET['page']) && $_GET['page'] == 'iwp-offloader') {
        wp_enqueue_script(
            'iwp-offloader-admin',
            IWP_OFFLOADER_URL . 'admin/admin.js',
            array('jquery'),
            '1.0.0',
            true
        );
        wp_localize_script(
            'iwp-offloader-admin',
            'iwpOffloaderAdmin',
            array(
                'ajax_url'              => admin_url('admin-ajax.php'),
                'test_connection_nonce' => wp_create_nonce('iwp_offloader_test_connection_nonce'),
                'migration_nonce'       => wp_create_nonce('iwp_offloader_migration_nonce')
            )
        );
    }
}
add_action('admin_enqueue_scripts', 'iwp_offloader_admin_scripts');

/**
 * Menambahkan filter untuk mengganti URL gambar di konten
 *
 * Filter ini akan memproses semua tag <img> di dalam konten.
 * Ini adalah bagian inti yang hilang dari plugin Anda.
 */
function iwp_offloader_filter_content_images($content)
{
    $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY);
    $upload_to_r2_active = isset($settings['upload_to_r2']) && $settings['upload_to_r2'] === 'yes';
    $cdn_option = isset($settings['cdn_option']) ? $settings['cdn_option'] : 'none';

    // Jika offload dan CDN tidak aktif, kembalikan konten asli
    if (! $upload_to_r2_active && $cdn_option === 'none') {
        return $content;
    }

    // Gunakan DOMDocument atau sejenisnya untuk memproses tag <img> secara aman
    if (! class_exists('DOMDocument')) {
        return $content;
    }

    $dom = new DOMDocument();
    // Gunakan @ untuk menekan error parsing HTML yang tidak valid
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $images = $dom->getElementsByTagName('img');

    foreach ($images as $img) {
        $original_src = $img->getAttribute('src');

        // Lewati jika bukan URL lokal
        if (strpos($original_src, home_url()) === false) {
            continue;
        }

        // Dapatkan path relatif dari URL
        $relative_path = str_replace(home_url('/'), '', $original_src);

        // Ambil atribut width dan height jika ada
        $width = $img->getAttribute('width');
        $height = $img->getAttribute('height');

        // Ambil atribut data-modifier jika ada
        $data_modifier = $img->getAttribute('data-modifier');

        // Panggil fungsi pemroses URL yang akan kita buat di image-processor.php
        $new_src = iwp_offloader_process_image_url($original_src, $width, $height, $data_modifier, $settings);

        // Jika URL baru berhasil dibuat, ganti atribut src
        if ($new_src && $new_src !== $original_src) {
            $img->setAttribute('src', $new_src);
        }
    }

    return $dom->saveHTML();
}
add_filter('the_content', 'iwp_offloader_filter_content_images', 99);

/**
 * Filter untuk mengubah URL gambar thumbnail dan attachment lainnya
 *
 * Filter ini akan memastikan gambar yang diproses oleh WP (misal: thumbnail)
 * juga diarahkan dengan benar.
 */
function iwp_offloader_filter_attachment_url($url, $post_id)
{
    $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY);
    $upload_to_r2_active = isset($settings['upload_to_r2']) && $settings['upload_to_r2'] === 'yes';
    $cdn_option = isset($settings['cdn_option']) ? $settings['cdn_option'] : 'none';

    // Jika offload dan CDN tidak aktif, kembalikan URL asli
    if (! $upload_to_r2_active && $cdn_option === 'none') {
        return $url;
    }

    $new_url = iwp_offloader_process_image_url($url, null, null, null, $settings);

    return $new_url ? $new_url : $url;
}
add_filter('wp_get_attachment_url', 'iwp_offloader_filter_attachment_url', 99, 2);

/**
 * Filter untuk mengganti URL gambar thumbnail dan attachment lainnya
 *
 * Ini adalah filter tambahan yang sering dibutuhkan untuk kompatibilitas.
 */
function iwp_offloader_filter_image_src($image, $attachment_id, $size, $icon)
{
    $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY);
    $upload_to_r2_active = isset($settings['upload_to_r2']) && $settings['upload_to_r2'] === 'yes';
    $cdn_option = isset($settings['cdn_option']) ? $settings['cdn_option'] : 'none';

    // Jika offload dan CDN tidak aktif, kembalikan URL asli
    if (! $upload_to_r2_active && $cdn_option === 'none') {
        return $image;
    }

    // Ambil URL, lebar, dan tinggi dari array $image
    $original_url = $image[0];
    $width = isset($image[1]) ? $image[1] : null;
    $height = isset($image[2]) ? $image[2] : null;

    $new_url = iwp_offloader_process_image_url($original_url, $width, $height, null, $settings);

    if ($new_url) {
        $image[0] = $new_url;
    }

    return $image;
}
add_filter('wp_get_attachment_image_src', 'iwp_offloader_filter_image_src', 99, 4);

/**
 * Mendaftarkan semua hook AJAX.
 * Bagian ini sudah ada di kode Anda, hanya sebagai penegasan.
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
    $options = array_merge(get_option(IWP_OFFLOADER_SETTINGS_KEY, array()), $posted_settings);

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

    // Ambil halaman (page) yang diminta untuk migrasi, default 1
    $page = isset($_POST['page']) ? intval($_POST['page']) : 1;
    $limit = 10; // Jumlah item per batch
    $migration_action = isset($_POST['migration_action']) ? sanitize_text_field($_POST['migration_action']) : 'copy';

    $result = iwp_offloader_migrate_to_r2_logic($page, $limit, $migration_action);

    wp_send_json_success($result);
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

    // Ambil halaman (page) yang diminta untuk migrasi, default 1
    $page = isset($_POST['page']) ? intval($_POST['page']) : 1;
    $limit = 10; // Jumlah item per batch
    $migration_action = isset($_POST['migration_action']) ? sanitize_text_field($_POST['migration_action']) : 'copy';

    $result = iwp_offloader_migrate_from_r2_logic($page, $limit, $migration_action);

    wp_send_json_success($result);
}