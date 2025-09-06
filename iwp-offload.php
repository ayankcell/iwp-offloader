<?php

/**
 * Plugin Name: IWP - IWakPeyek Offloader
 * Plugin URI: https://sadiskon.com
 * Description: Mengunggah media WordPress ke Cloudflare R2 atau object storage yang kompatibel dengan S3.
 * Version: 1.1.0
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
require_once IWP_OFFLOADER_PATH . 'includes/image-processor.php';
require_once IWP_OFFLOADER_PATH . 'includes/wp-integration.php';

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

    $current_settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    $merged_settings = array_merge($default_settings, $current_settings);

    update_option(IWP_OFFLOADER_SETTINGS_KEY, $merged_settings, 'no');

    // Schedule cron untuk migrasi background jika diperlukan
    if (!wp_next_scheduled('iwp_offloader_daily_maintenance')) {
        wp_schedule_event(time(), 'daily', 'iwp_offloader_daily_maintenance');
    }
}
register_activation_hook(__FILE__, 'iwp_offloader_activate');

/**
 * Fungsi yang dijalankan saat plugin dinonaktifkan
 */
function iwp_offloader_deactivate()
{
    // Hapus scheduled cron
    wp_clear_scheduled_hook('iwp_offloader_daily_maintenance');
}
register_deactivation_hook(__FILE__, 'iwp_offloader_deactivate');

/**
 * Enqueue script admin untuk AJAX test koneksi dan migrasi
 */
function iwp_offloader_admin_scripts($hook)
{
    // Hanya enqueue di halaman pengaturan kita
    if ($hook === 'settings_page_iwp-offloader') {
        wp_enqueue_script(
            'iwp-offloader-admin',
            IWP_OFFLOADER_URL . 'admin/admin.js',
            array('jquery'),
            '1.0.3',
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

        // Add some basic CSS
        wp_add_inline_style('wp-admin', '
            .iwp-migration-status {
                margin-top: 10px;
                padding: 10px;
                border-radius: 4px;
            }
            .iwp-migration-status .notice {
                margin: 5px 0;
            }
        ');
    }
}
add_action('admin_enqueue_scripts', 'iwp_offloader_admin_scripts');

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

    $posted_settings = isset($_POST['settings']) ? $_POST['settings'] : array();
    $options = array_merge(get_option(IWP_OFFLOADER_SETTINGS_KEY, array()), $posted_settings);

    // Panggil fungsi tes koneksi
    $result = iwp_offloader_test_r2_connection($options);

    if ($result['success']) {
        wp_send_json_success(array('message' => $result['message']));
    } else {
        wp_send_json_error(array('message' => $result['message']));
    }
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

// Initialize the WP Integration
new IWP_WP_Integration();
