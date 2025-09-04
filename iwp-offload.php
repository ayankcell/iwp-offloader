<?php

/**
 * Plugin Name: IWP - IWakPeyek Offloader
 * Plugin URI: https://sadiskon.com
 * Description: Mengunggah media WordPress ke Cloudflare R2 atau object storage yang kompatibel dengan S3.
 * Version: 1.0.2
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
require_once IWP_OFFLOADER_PATH . 'includes/wpcom-cdn-integration.php';
require_once IWP_OFFLOADER_PATH . 'includes/wsrv-nl-integration.php';

/**
 * Fungsi yang dijalankan saat plugin diaktivasi
 */
function iwp_offloader_activate()
{
    // Tambahkan opsi default jika belum ada
    $options = get_option('iwp_offloader_settings');
    if (empty($options)) {
        $default_settings = array(
            'r2_endpoint'       => '',
            'r2_bucket'         => '',
            'r2_access_key'     => '',
            'r2_secret_key'     => '',
            'r2_bucket_url'     => '',
            'r2_region'         => 'auto', // Default Cloudflare R2
            'r2_object_acl'     => 'private',
            'upload_to_r2'      => 'no', // Default tidak aktif
            'r2_upload_path_prefix' => '',
            'enable_wpcom_cdn'  => 'no',
            'enable_wsrv_nl_cdn' => 'no',
            'wsrv_nl_crop_position' => 'center'
        );
        add_option('iwp_offloader_settings', $default_settings);
    }
    // Jika plugin sudah aktif dan belum ada opsi ini, tambahkan secara manual
    $current_settings = get_option('iwp_offloader_settings', array());
    if (! isset($current_settings['r2_upload_path_prefix'])) {
        $current_settings['r2_upload_path_prefix'] = '';
        update_option('iwp_offloader_settings', $current_settings);
    }
    if (! isset($current_settings['enable_wpcom_cdn'])) {
        $current_settings['enable_wpcom_cdn'] = 'no';
        update_option('iwp_offloader_settings', $current_settings);
    }
    if (! isset($current_settings['enable_wsrv_nl_cdn'])) {
        $current_settings['enable_wsrv_nl_cdn'] = 'no';
        update_option('iwp_offloader_settings', $current_settings);
    }
    if (! isset($current_settings['wsrv_nl_crop_position'])) {
        $current_settings['wsrv_nl_crop_position'] = 'center';
        update_option('iwp_offloader_settings', $current_settings);
    }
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
                'ajax_url'            => admin_url('admin-ajax.php'),
                'test_connection_nonce' => wp_create_nonce('iwp_offloader_test_connection_nonce'),
                'migration_nonce'       => wp_create_nonce('iwp_offloader_migration_nonce')
            )
        );
    }
}
add_action('admin_enqueue_scripts', 'iwp_offloader_admin_scripts');
