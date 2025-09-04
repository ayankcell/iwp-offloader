<?php
// Pastikan file tidak diakses secara langsung
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Filter untuk memastikan URL di srcset juga mengarah ke CDN yang dipilih.
 */
function iwp_offloader_cdn_replace_attachment_url_srcset($sources, $size_array, $image_src, $image_meta, $attachment_id)
{
    $options = get_option('iwp_offloader_settings');

    // Jika offload R2 tidak aktif, langsung kembalikan sources.
    if (!isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $sources;
    }

    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);

    foreach ($sources as $key => $source) {
        if (strpos($source['url'], $base_upload_url) === 0) {
            $relative_path = str_replace($base_upload_url, '', $source['url']);
            $r2_url = $r2_prefixed_base_url . '/' . $relative_path;

            if (isset($options['enable_wsrv_nl_cdn']) && $options['enable_wsrv_nl_cdn'] === 'yes') {
                if (isset($image_meta['sizes'][$size_array[0]]['width'])) {
                    $width = $image_meta['sizes'][$size_array[0]]['width'];
                    $height = $image_meta['sizes'][$size_array[0]]['height'];
                    $source['url'] = iwp_offloader_wsrv_nl_handler($r2_url, $width, $height);
                } else {
                    $source['url'] = iwp_offloader_wsrv_nl_handler_content($r2_url);
                }
            } else if (isset($options['enable_wpcom_cdn']) && $options['enable_wpcom_cdn'] === 'yes') {
                $source['url'] = apply_filters('iwp_offloader_wpcom_cdn_url', $r2_url);
            } else {
                $source['url'] = $r2_url;
            }
        }
    }
    return $sources;
}
add_filter('wp_calculate_image_srcset', 'iwp_offloader_cdn_replace_attachment_url_srcset', 10, 5);

/**
 * Fungsi untuk menangani transformasi gambar dengan wsrv.nl
 * @param string $url URL gambar asli.
 * @param int $width Lebar gambar.
 * @param int $height Tinggi gambar.
 * @return string URL wsrv.nl yang sudah dioptimalkan.
 */
function iwp_offloader_wsrv_nl_handler($url, $width, $height)
{
    $options = get_option('iwp_offloader_settings');
    if (!isset($options['enable_wsrv_nl_cdn']) || $options['enable_wsrv_nl_cdn'] !== 'yes' || !iwp_offloader_is_image_url($url)) {
        return $url;
    }

    $wsrv_url = "https://wsrv.nl/?url=" . urlencode($url);

    // Tambahkan parameter untuk transformasi dan optimasi
    $wsrv_url .= "&w=" . intval($width);
    $wsrv_url .= "&h=" . intval($height);

    // Ambil posisi crop dari pengaturan
    $crop_position = isset($options['wsrv_nl_crop_position']) ? $options['wsrv_nl_crop_position'] : 'center';

    // Gunakan parameter fit dan crop berdasarkan pilihan
    $wsrv_url .= "&fit=cover";

    // Tambahkan posisi crop jika bukan 'center'
    if ($crop_position !== 'center') {
        $wsrv_url .= "&crop=" . $crop_position;
    }

    // Tambahkan parameter kualitas
    $wsrv_url .= "&q=75";

    // Cek dukungan WebP di browser
    if (iwp_offloader_accepts_webp()) {
        $wsrv_url .= "&output=webp";
    }

    return $wsrv_url;
}

/**
 * Filter untuk memastikan URL gambar di konten post juga mengarah ke CDN yang dipilih
 */
function iwp_offloader_cdn_replace_content_urls($content)
{
    $options = get_option('iwp_offloader_settings');

    if (!isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $content;
    }

    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);

    $pattern = '/(?<=[="\'(])' . preg_quote($base_upload_url, '/') . '([^\'"\)]+)(?=["\'\)])/';
    $content = preg_replace_callback($pattern, function ($matches) use ($r2_prefixed_base_url, $options) {
        $r2_url = $r2_prefixed_base_url . '/' . $matches[1];
        if (isset($options['enable_wsrv_nl_cdn']) && $options['enable_wsrv_nl_cdn'] === 'yes') {
            // Menggunakan wsrv.nl
            return iwp_offloader_wsrv_nl_handler_content($r2_url);
        } else if (isset($options['enable_wpcom_cdn']) && $options['enable_wpcom_cdn'] === 'yes') {
            // Menggunakan WP.com CDN
            return apply_filters('iwp_offloader_wpcom_cdn_url', $r2_url);
        }
        return $r2_url;
    }, $content);

    return $content;
}
add_filter('the_content', 'iwp_offloader_cdn_replace_content_urls', 10);
add_filter('widget_text', 'iwp_offloader_cdn_replace_content_urls', 10);
add_filter('post_thumbnail_html', 'iwp_offloader_cdn_replace_content_urls', 10);

/**
 * Fungsi pembantu untuk wsrv.nl yang tidak memerlukan dimensi (untuk konten)
 */
function iwp_offloader_wsrv_nl_handler_content($url)
{
    if (iwp_offloader_accepts_webp()) {
        return "https://wsrv.nl/?url=" . urlencode($url) . "&q=75&output=webp";
    }
    return "https://wsrv.nl/?url=" . urlencode($url) . "&q=75";
}

/**
 * Filter tambahan untuk mengganti URL gambar di atribut HTML gambar
 */
function iwp_offloader_cdn_replace_image_attributes($attr)
{
    $options = get_option('iwp_offloader_settings');
    if (!isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $attr;
    }
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    if (isset($attr['src']) && strpos($attr['src'], $base_upload_url) === 0) {
        $relative_path = str_replace($base_upload_url, '', $attr['src']);
        $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);
        $r2_url = $r2_prefixed_base_url . '/' . $relative_path;

        if (isset($options['enable_wsrv_nl_cdn']) && $options['enable_wsrv_nl_cdn'] === 'yes') {
            $attr['src'] = iwp_offloader_wsrv_nl_handler_content($r2_url);
        } else if (isset($options['enable_wpcom_cdn']) && $options['enable_wpcom_cdn'] === 'yes') {
            $attr['src'] = apply_filters('iwp_offloader_wpcom_cdn_url', $r2_url);
        } else {
            $attr['src'] = $r2_url;
        }
    }
    return $attr;
}
add_filter('wp_get_attachment_image_attributes', 'iwp_offloader_cdn_replace_image_attributes', 10);

/**
 * Fungsi untuk mendeteksi dukungan WebP dari browser.
 */
function iwp_offloader_accepts_webp()
{
    return (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'image/webp') !== false);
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
