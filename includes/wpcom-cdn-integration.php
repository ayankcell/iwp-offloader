<?php
// Pastikan file tidak diakses secara langsung
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Membangun URL i.wp.com dari URL gambar asli.
 *
 * @param string $src URL gambar asli.
 * @param int|string $width Lebar gambar.
 * @param int|string $height Tinggi gambar.
 * @param string $lb Parameter lightboxing.
 * @return string URL gambar yang sudah diubah ke i.wp.com.
 */
function iwp_offloader_build_wpcom_cdn_url($src, $width = '', $height = '', $lb = '')
{
    // Jika URL sudah dari wp.com, kembalikan saja
    if (strpos($src, '.wp.com') !== false) {
        return $src;
    }

    $parsed = parse_url($src);
    // Pastikan host dan path ada, jika tidak, kembalikan URL asli
    if (!isset($parsed['host'], $parsed['path'])) {
        return $src;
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

    $params = [];
    if ($width) $params[] = 'w=' . $width;
    if ($height) $params[] = 'h=' . $height;
    if ($lb) $params[] = 'lb=' . $lb; // lightboxing parameter

    if (!empty($params)) {
        $cdn_url .= '?' . implode('&', $params);
    }

    return $cdn_url;
}


/**
 * Fungsi helper untuk memudahkan pemanggilan i.wp.com CDN.
 *
 * @param string $image_url, URL gambar asli.
 * @param array $options Opsi tambahan (width, height, lb).
 * @return string URL gambar yang sudah diubah ke i.wp.com.
 */
function iwp_offloader_img($image_url, $options = [])
{
    $default_options = ['width' => '', 'height' => '', 'lb' => ''];
    $options = array_merge($default_options, $options);

    return iwp_offloader_build_wpcom_cdn_url($image_url, $options['width'], $options['height'], $options['lb']);
}

/**
 * Proses semua <img> dalam HTML dan aplikasikan i.wp.com CDN URL.
 *
 * @param string $html Konten HTML.
 * @return string Konten HTML dengan URL gambar yang sudah diubah.
 */
function iwp_offloader_process_img_html($html)
{
    // Dapatkan pengaturan plugin
    $options = get_option('iwp_offloader_settings');

    // Hanya proses jika opsi 'enable_wpcom_cdn' diaktifkan
    if (! isset($options['enable_wpcom_cdn']) || $options['enable_wpcom_cdn'] !== 'yes') {
        return $html;
    }

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();

    if (! $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD)) {
        return $html;
    }

    $images = $dom->getElementsByTagName('img');
    foreach ($images as $img) {
        $src = $img->getAttribute('src');
        if (!$src) continue;

        // Jangan proses jika src sudah mengarah ke wp.com CDN
        if (strpos($src, '.wp.com') !== false) {
            continue;
        }

        $width = $img->getAttribute('width');
        $height = $img->getAttribute('height');
        $lb = $img->getAttribute('data-lb');

        $cdn_url = iwp_offloader_img($src, [
            'width' => $width,
            'height' => $height,
            'lb' => $lb,
        ]);

        $img->setAttribute('src', $cdn_url);
    }

    $modified_html = $dom->saveHTML();
    $modified_html = preg_replace('/^<!DOCTYPE.+?>/', '', str_replace(array('<html>', '</html>', '<body>', '</body>'), array('', '', '', ''), $modified_html));
    return $modified_html;
}


/**
 * Filter untuk semua block content (bukan hanya the_content) di Gutenberg.
 *
 * @param string $block_content Konten blok.
 * @param array $block Array data blok.
 * @return string Konten blok yang sudah dimodifikasi.
 */
function iwp_offloader_render_block_filter($block_content, $block)
{
    // Dapatkan pengaturan plugin
    $options = get_option('iwp_offloader_settings');

    // Hanya proses jika opsi 'enable_wpcom_cdn' diaktifkan
    if (! isset($options['enable_wpcom_cdn']) || $options['enable_wpcom_cdn'] !== 'yes') {
        return $block_content;
    }

    if (strpos($block_content, '<img') !== false) {
        return iwp_offloader_process_img_html($block_content);
    }

    return $block_content;
}


/**
 * Filter untuk mengubah URL di atribut srcset gambar.
 *
 * @param array $sources Array sumber gambar di srcset.
 * @param array $size_array Array ukuran gambar.
 * @return array Sumber gambar yang sudah dimodifikasi.
 */
function iwp_offloader_filter_srcset_urls($sources, $size_array)
{
    // Dapatkan pengaturan plugin
    $options = get_option('iwp_offloader_settings');

    // Hanya proses jika opsi 'enable_wpcom_cdn' diaktifkan
    if (! isset($options['enable_wpcom_cdn']) || $options['enable_wpcom_cdn'] !== 'yes') {
        return $sources;
    }

    foreach ($sources as $key => $source) {
        // Hanya ubah jika URL belum dari wp.com CDN
        if (strpos($source['url'], '.wp.com') === false) {
            $sources[$key]['url'] = iwp_offloader_img($source['url']);
        }
    }
    return $sources;
}

/**
 * Filter untuk mengubah URL di atribut gambar attachment.
 *
 * @param array $attr Array atribut gambar.
 * @return array Atribut gambar yang sudah dimodifikasi.
 */
function iwp_offloader_filter_attachment_image_attributes($attr)
{
    // Dapatkan pengaturan plugin
    $options = get_option('iwp_offloader_settings');

    // Hanya proses jika opsi 'enable_wpcom_cdn' diaktifkan
    if (! isset($options['enable_wpcom_cdn']) || $options['enable_wpcom_cdn'] !== 'yes') {
        return $attr;
    }

    // Proses atribut 'src'
    if (isset($attr['src'])) {
        if (strpos($attr['src'], '.wp.com') === false) {
            $attr['src'] = iwp_offloader_img($attr['src']);
        }
    }

    // Proses atribut 'srcset'
    if (isset($attr['srcset'])) {
        // WordPress secara internal memparse srcset menjadi array of sources
        // Kemudian kita akan memfilter array ini menggunakan fungsi yang sudah ada.
        // wp_calculate_image_srcset membutuhkan parameter lain, tapi kita hanya perlu memanfaatkannya untuk memparse.
        // Perlu diingat bahwa memanggil wp_calculate_image_srcset di sini bisa jadi tidak ideal untuk performa
        // jika srcset sangat kompleks. Solusi yang lebih efisien mungkin diperlukan untuk kasus tersebut.
        $srcset_sources = wp_calculate_image_srcset([], $attr['src'], $attr['width'] ?? 0, $attr['height'] ?? 0, $attr['sizes'] ?? '');
        $modified_srcset_sources = iwp_offloader_filter_srcset_urls($srcset_sources, []); // Gunakan fungsi yang sudah ada

        $modified_srcset = [];
        foreach ($modified_srcset_sources as $source) {
            // Pastikan 'descriptor' ada sebelum digunakan
            $descriptor = isset($source['descriptor']) ? ' ' . $source['descriptor'] : '';
            $modified_srcset[] = $source['url'] . $descriptor;
        }
        $attr['srcset'] = implode(', ', $modified_srcset);
    }

    return $attr;
}


// Hook konten dan thumbnail, hanya jika opsi diaktifkan
// Kita tidak bisa meletakkan get_option di luar fungsi karena ini dieksekusi terlalu awal.
// Filter akan dicek di dalam setiap fungsi callback.
// PRIORITAS 20 agar berjalan SETELAH filter R2 (yang prioritasnya 10)
add_filter('post_thumbnail_html', 'iwp_offloader_process_img_html', 20);
add_filter('the_content', 'iwp_offloader_process_img_html', 20);
add_filter('widget_text', 'iwp_offloader_process_img_html', 20);
// add_filter('wp_get_attachment_image_attributes', 'iwp_offloader_process_img_html', 20); // Prioritas 20, R2 sekarang punya prioritas 10
add_filter('wp_get_attachment_image_attributes', 'iwp_offloader_filter_attachment_image_attributes', 20); // Gunakan fungsi yang benar untuk filter ini

add_filter('render_block', 'iwp_offloader_render_block_filter', 20, 2);
add_filter('wp_calculate_image_srcset', 'iwp_offloader_filter_srcset_urls', 20, 2); // Prioritas 20, R2 sudah prioritas 10