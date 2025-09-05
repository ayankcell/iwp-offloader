<?php
// Pastikan file tidak diakses secara langsung
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fungsi utama untuk memproses URL gambar.
 * Fungsi ini mengarahkan URL ke R2 dan/atau ke CDN yang dipilih.
 *
 * @param string $original_url URL gambar asli.
 * @param int|null $width Lebar gambar yang diminta.
 * @param int|null $height Tinggi gambar yang diminta.
 * @param string|null $data_modifier Nilai atribut data-modifier.
 * @param array $settings Pengaturan plugin.
 * @return string URL gambar yang sudah dimodifikasi atau URL asli.
 */
function iwp_offloader_process_image_url($original_url, $width = null, $height = null, $data_modifier = null, $settings)
{
    // Jika URL bukan URL lokal, kembalikan URL asli
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    if (strpos($original_url, $base_upload_url) === false) {
        return $original_url;
    }

    $upload_to_r2_active = isset($settings['upload_to_r2']) && $settings['upload_to_r2'] === 'yes';
    $cdn_option = isset($settings['cdn_option']) ? $settings['cdn_option'] : 'none';

    // 1. Tentukan URL dasar yang akan diproses
    $base_url = $original_url;
    // Jika offload ke R2 aktif, gunakan URL R2
    if ($upload_to_r2_active) {
        $base_url = iwp_offloader_get_r2_url($original_url);
        // Jika URL R2 tidak valid, kembalikan URL asli
        if (empty($base_url)) {
            return $original_url;
        }
    }

    // 2. Jika tidak ada CDN, kembalikan URL R2 atau URL lokal asli
    if ($cdn_option === 'none') {
        return $base_url;
    }

    // Siapkan argumen dasar untuk CDN
    $args = [
        'width'  => $width,
        'height' => $height,
    ];

    // 3. Proses data-modifier jika ada
    if (!empty($data_modifier)) {
        $modifier_params = json_decode($data_modifier, true);
        if ($modifier_params) {
            $args['modifier'] = $modifier_params;
        }
    }

    // 4. Arahkan ke handler CDN yang sesuai
    if ($cdn_option === 'wsrv_nl') {
        return iwp_offloader_wsrv_nl_handler($base_url, $args, $settings);
    } elseif ($cdn_option === 'wpcom') {
        // Pastikan handler WP.com sudah dimuat
        if (function_exists('iwp_offloader_wpcom_cdn_handler')) {
            return iwp_offloader_wpcom_cdn_handler($base_url, $args);
        }
    }

    // Jika terjadi kegagalan, kembalikan URL R2 atau URL lokal
    return $base_url;
}

/**
 * Handler untuk wsrv.nl.
 * @param string $url URL gambar asli.
 * @param array $args Opsi tambahan.
 * @param array $settings Seluruh pengaturan plugin.
 * @return string URL wsrv.nl yang sudah dioptimalkan.
 */
function iwp_offloader_wsrv_nl_handler($url, $args = [], $settings = [])
{
    $wsrv_url = "https://wsrv.nl/?url=" . urlencode($url);
    $wsrv_url .= "&q=75";

    if (iwp_offloader_accepts_webp()) {
        $wsrv_url .= "&output=webp";
    }

    // Atur width & height
    if (isset($args['width']) && is_numeric($args['width'])) {
        $wsrv_url .= "&w=" . (int) $args['width'];
    }
    if (isset($args['height']) && is_numeric($args['height'])) {
        $wsrv_url .= "&h=" . (int) $args['height'];
    }

    // Tambahkan parameter posisi crop default
    $crop_position = isset($settings['wsrv_nl_crop_position']) ? $settings['wsrv_nl_crop_position'] : 'center';
    $wsrv_url .= "&a=" . urlencode($crop_position);

    // Proses data-modifier
    if (isset($args['modifier']) && is_array($args['modifier'])) {
        foreach ($args['modifier'] as $key => $value) {
            $wsrv_url .= "&{$key}=" . urlencode($value);
        }
    }

    return $wsrv_url;
}

/**
 * Handler untuk WP.com CDN (Photon).
 * @param string $url URL gambar asli.
 * @param array $args Opsi tambahan.
 * @return string URL wp.com yang diformat.
 */
function iwp_offloader_wpcom_cdn_handler($url, $args = [])
{
    // Cek apakah URL sudah di-serve oleh Photon, jika ya, jangan proses lagi
    if (strpos($url, 'i0.wp.com') !== false || strpos($url, 'i1.wp.com') !== false || strpos($url, 'i2.wp.com') !== false) {
        return $url;
    }

    // Tambahkan protokol jika tidak ada
    if (strpos($url, 'http') === false) {
        $url = 'https://' . $url;
    }

    // Hapus protokol untuk format Photon
    $clean_url = str_replace(['http://', 'https://'], '', $url);

    // Ambil nomor server acak (0, 1, atau 2) berdasarkan hash URL
    $server_index = abs(crc32($clean_url) % 3);

    $final_url = "https://i{$server_index}.wp.com/{$clean_url}";

    // Tambahkan parameter WP.com
    $query_args = [];
    if (isset($args['width']) && is_numeric($args['width'])) {
        $query_args['w'] = (int) $args['width'];
    }
    if (isset($args['height']) && is_numeric($args['height'])) {
        $query_args['h'] = (int) $args['height'];
    }

    // Proses data-modifier
    if (isset($args['modifier']) && is_array($args['modifier'])) {
        foreach ($args['modifier'] as $key => $value) {
            // Photon menggunakan format berbeda, pastikan ini sesuai
            $query_args[$key] = $value;
        }
    }

    // Tambahkan parameter ke URL
    if (!empty($query_args)) {
        $final_url = add_query_arg($query_args, $final_url);
    }

    return $final_url;
}

/**
 * Fungsi pembantu untuk mendeteksi dukungan WebP dari browser.
 */
function iwp_offloader_accepts_webp()
{
    if (!isset($_SERVER['HTTP_ACCEPT'])) {
        return false;
    }
    return (strpos($_SERVER['HTTP_ACCEPT'], 'image/webp') !== false);
}

/**
 * Fungsi pembantu untuk memeriksa apakah URL adalah gambar.
 */
function iwp_offloader_is_image_url($url)
{
    $image_extensions = array('jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg');
    $path_info = pathinfo(parse_url($url, PHP_URL_PATH));
    if (isset($path_info['extension']) && in_array(strtolower($path_info['extension']), $image_extensions)) {
        return true;
    }
    return false;
}
