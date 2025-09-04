<?php

/**
 * Integrasi untuk WP.com CDN (Photon)
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Filter URL gambar agar diakses melalui CDN WordPress.com.
 *
 * @param string $image_url URL gambar asli.
 * @return string URL gambar yang dimodifikasi.
 */
function iwp_offloader_wpcom_cdn_url($image_url)
{
    // Periksa apakah ini URL gambar yang valid
    $image_extensions = array('jpg', 'jpeg', 'png', 'gif', 'svg', 'webp');
    $path_info = pathinfo($image_url);

    if (!isset($path_info['extension']) || !in_array(strtolower($path_info['extension']), $image_extensions)) {
        return $image_url;
    }

    $image_url = set_url_scheme($image_url);

    // Dapatkan parameter dan optimalkan URL dengan Jetpack Photon
    $args = array(
        'ssl' => is_ssl()
    );

    // Ini akan mengubah URL menjadi format WP.com CDN
    $new_url = apply_filters('jetpack_photon_url', $image_url, $args);

    if (empty($new_url) || $new_url === $image_url) {
        // Jika filter Jetpack tidak aktif, gunakan metode fallback
        $parsed_url = wp_parse_url($image_url);

        // Hanya memproses URL yang valid
        if ($parsed_url && isset($parsed_url['host']) && isset($parsed_url['path'])) {
            $cdn_host = 'i' . crc32($parsed_url['host']) . '.wp.com';
            $new_url = $parsed_url['scheme'] . '://' . $cdn_host . $parsed_url['path'];

            // Salin query string jika ada
            if (isset($parsed_url['query'])) {
                $new_url .= '?' . $parsed_url['query'];
            }
        }
    }

    return $new_url;
}

add_filter('iwp_offloader_wpcom_cdn_url', 'iwp_offloader_wpcom_cdn_url');
