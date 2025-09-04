<?php
// Pastikan file tidak diakses secara langsung
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fungsi "router" utama untuk menangani CDN.
 * Ini harus didefinisikan satu kali saja.
 *
 * @param string $url URL asli (dari R2).
 * @return string URL yang dimodifikasi.
 */
function iwp_offloader_cdn_handler($url)
{
    $options = get_option('iwp_offloader_settings');
    $cdn_option = isset($options['cdn_option']) ? $options['cdn_option'] : 'none';

    // Jika tidak ada CDN yang dipilih atau URL bukan gambar, kembalikan URL asli
    if ($cdn_option === 'none' || !iwp_offloader_is_image_url($url)) {
        return $url;
    }

    // Panggil handler CDN yang sesuai
    if ($cdn_option === 'wsrv_nl') {
        return iwp_offloader_wsrv_nl_handler_main($url);
    } elseif ($cdn_option === 'wpcom') {
        // Panggil handler WP.com jika fungsinya ada (untuk menghindari error)
        if (function_exists('iwp_offloader_wpcom_cdn_handler_main')) {
            return iwp_offloader_wpcom_cdn_handler_main($url);
        }
    }

    return $url;
}

/**
 * Handler utama untuk wsrv.nl.
 * @param string $url URL gambar asli.
 * @return string URL wsrv.nl yang sudah dioptimalkan.
 */
function iwp_offloader_wsrv_nl_handler_main($url)
{
    $wsrv_url = "https://wsrv.nl/?url=" . urlencode($url);
    $wsrv_url .= "&q=75";
    if (iwp_offloader_accepts_webp()) {
        $wsrv_url .= "&output=webp";
    }
    return $wsrv_url;
}

/**
 * Fungsi pembantu untuk memeriksa apakah URL adalah gambar.
 */
function iwp_offloader_is_image_url($url)
{
    $image_extensions = array('jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg');
    $path_info = pathinfo($url);
    if (isset($path_info['extension']) && in_array(strtolower($path_info['extension']), $image_extensions)) {
        return true;
    }
    return false;
}

/**
 * Fungsi untuk mendeteksi dukungan WebP dari browser.
 */
function iwp_offloader_accepts_webp()
{
    return (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'image/webp') !== false);
}
