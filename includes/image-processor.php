<?php
// file: includes/image-processor.php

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
 * @param array $data_modifier Nilai atribut data-modifier dalam bentuk array.
 * @param array $settings Pengaturan plugin.
 * @return string URL gambar yang sudah dimodifikasi atau URL asli.
 */
function iwp_offloader_process_image_url($original_url, $width = null, $height = null, $data_modifier = [], $settings = null)
{
    if ($settings === null) {
        $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    }

    if (!is_string($original_url) || empty($original_url)) {
        return $original_url;
    }

    $upload_to_r2_active = isset($settings['upload_to_r2']) && $settings['upload_to_r2'] === 'yes';
    $cdn_option = isset($settings['cdn_option']) ? $settings['cdn_option'] : 'none';

    // 1. Tentukan URL sumber yang akan diproses.
    // Jika offload ke R2 aktif dan URL adalah lokal, gunakan URL R2.
    // Jika tidak, gunakan URL asli.
    $source_url = $original_url;
    if ($upload_to_r2_active && iwp_offloader_is_local_url($original_url)) {
        $source_url = iwp_offloader_get_r2_url($original_url, $settings);
    }

    // Jika CDN tidak aktif, kembalikan URL yang sudah diproses (R2 atau asli)
    if ($cdn_option === 'none') {
        return $source_url;
    }

    // 2. Jika CDN aktif, arahkan ke handler yang sesuai.
    if ($cdn_option === 'wsrv_nl') {
        return iwp_offloader_wsrv_nl_handler($source_url, $width, $height, $data_modifier, $settings);
    } elseif ($cdn_option === 'wpcom') {
        return iwp_offloader_wpcom_cdn_handler($source_url, $width, $height, $data_modifier, $settings);
    }

    // Jika terjadi kegagalan, kembalikan URL sumber.
    return $source_url;
}

/**
 * Handler untuk wsrv.nl.
 * @param string $url URL gambar asli.
 * @param int|null $width Lebar gambar.
 * @param int|null $height Tinggi gambar.
 * @param array $data_modifier Nilai atribut data-modifier dalam bentuk array.
 * @param array $settings Seluruh pengaturan plugin.
 * @return string URL wsrv.nl yang sudah dioptimalkan.
 */
function iwp_offloader_wsrv_nl_handler($url, $width = null, $height = null, $data_modifier = [], $settings = [])
{
    if (empty($url) || !is_string($url)) {
        return $url;
    }

    $params = [
        'url' => $url,
        'q'   => 75,
	'fit' => 'cover'
    ];

    if (iwp_offloader_accepts_webp()) {
        $params['output'] = 'webp';
    }

    if (!empty($width) && is_numeric($width) && $width > 0) {
        $params['w'] = (int) $width;
    }
    if (!empty($height) && is_numeric($height) && $height > 0) {
        $params['h'] = (int) $height;
    }

    $crop_position = isset($settings['wsrv_nl_crop_position']) ? sanitize_text_field($settings['wsrv_nl_crop_position']) : 'center';
    $params['a'] = $crop_position;

    // Gabungkan parameter dari data-modifier
    if (!empty($data_modifier) && is_array($data_modifier)) {
        $params = array_merge($params, $data_modifier);
    }

    return "https://wsrv.nl/?" . http_build_query($params);
}

/**
 * Handler untuk WP.com CDN (Photon)
 * @param string $url URL gambar asli.
 * @param int|null $width Lebar gambar.
 * @param int|null $height Tinggi gambar.
 * @param array $data_modifier Nilai atribut data-modifier dalam bentuk array.
 * @param array $settings Seluruh pengaturan plugin.
 * @return string URL wp.com yang diformat.
 */
function iwp_offloader_wpcom_cdn_handler($url, $width = null, $height = null, $data_modifier = [], $settings = [])
{
    if (!is_string($url) || empty($url)) {
        return $url;
    }

    // Cek apakah URL sudah di-serve oleh Photon, jika ya, jangan proses lagi
    if (strpos($url, '.wp.com') !== false) {
        return $url;
    }

    // Parse URL untuk mendapatkan host dan path
    $parsed = parse_url($url);
    if (!isset($parsed['host'], $parsed['path'])) {
        return $url;
    }

    // Pilih host CDN secara acak dari i0.wp.com hingga i3.wp.com
    $cdn_host = 'i' . rand(0, 3) . '.wp.com';

    // Gabungkan host CDN dengan host asli dan path gambar
    $cdn_url = sprintf(
        'https://%s/%s%s',
        $cdn_host,
        $parsed['host'],
        $parsed['path']
    );

    // Bangun parameter query
    $params = [];
    if (!empty($width) && is_numeric($width) && $width > 0) {
        $params['w'] = (int) $width;
    }
    if (!empty($height) && is_numeric($height) && $height > 0) {
        $params['h'] = (int) $height;
    }

    if (!empty($data_modifier) && is_array($data_modifier)) {
        $params = array_merge($params, $data_modifier);
    }

    if (iwp_offloader_accepts_webp() && !isset($params['format'])) {
        $params['format'] = 'webp';
    }

    if (!empty($params)) {
        $cdn_url .= '?' . http_build_query($params);
    }

    return $cdn_url;
}

/**
 * Parse data modifier dari JSON string atau object
 */
function iwp_offloader_parse_data_modifier($data_modifier)
{
    if (empty($data_modifier)) {
        return array();
    }

    if (is_array($data_modifier)) {
        return $data_modifier;
    }

    if (is_string($data_modifier)) {
        $decoded = json_decode($data_modifier, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
    }

    return array();
}

/**
 * Fungsi pembantu untuk mendeteksi dukungan WebP dari browser.
 */
function iwp_offloader_accepts_webp()
{
    if (!isset($_SERVER['HTTP_ACCEPT'])) {
        return false;
    }

    return (is_string($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'image/webp') !== false);
}

/**
 * Mendapatkan URL R2 untuk gambar lokal.
 *
 * @param string $url URL gambar lokal.
 * @param array $settings Pengaturan plugin.
 * @return string URL gambar di R2.
 */
function iwp_offloader_get_r2_url($url, $settings = null)
{
    if ($settings === null) {
        $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    }

    $upload_to_r2_active = isset($settings['upload_to_r2']) && $settings['upload_to_r2'] === 'yes';
    if (!$upload_to_r2_active) {
        return $url;
    }

    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($settings);
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);

    // Perbaikan: Pastikan URL sudah dibersihkan dari nama file dengan dimensi.
    $cleaned_url = iwp_offloader_remove_image_dimensions_from_url($url);

    $relative_path = str_replace($base_upload_url, '', $cleaned_url);

    // Jika URL adalah URL lokal, ubah ke URL R2
    if (!empty($relative_path) && $relative_path !== $cleaned_url) {
        return rtrim($r2_prefixed_base_url, '/') . '/' . ltrim($relative_path, '/');
    }

    // Jika URL sudah dari R2, bersihkan dari dimensi jika ada dan kembalikan.
    if (!empty($r2_prefixed_base_url) && strpos($url, $r2_prefixed_base_url) !== false) {
        return iwp_offloader_remove_image_dimensions_from_url($url);
    }

    return $url;
}

/**
 * Fungsi pembantu untuk membersihkan URL dari dimensi gambar WordPress.
 *
 * @param string $url URL gambar.
 * @return string URL yang sudah dibersihkan.
 */
function iwp_offloader_remove_image_dimensions_from_url($url)
{
    return preg_replace('/-\d+x\d+\.(jpg|jpeg|png|gif|webp)$/i', '.$1', $url);
}

/**
 * Mendapatkan URL dasar bucket R2 dengan prefix folder opsional.
 */
function iwp_offloader_get_r2_prefixed_base_url($settings)
{
    $base_url = isset($settings['r2_bucket_url']) ? esc_url_raw($settings['r2_bucket_url']) : '';
    $prefix = isset($settings['r2_upload_path_prefix']) ? trim(sanitize_text_field($settings['r2_upload_path_prefix']), '/') : '';

    if (empty($base_url)) {
        return '';
    }

    $base_url = rtrim($base_url, '/');

    if (!empty($prefix)) {
        $base_url .= '/' . $prefix;
    }

    return $base_url;
}

/**
 * Fungsi pembantu untuk memeriksa apakah URL adalah URL lokal WordPress.
 */
function iwp_offloader_is_local_url($url)
{
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    return strpos($url, $base_upload_url) !== false;
}
