<?php
// Image URL processing and CDN integration.

// Prevent direct access.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Process an image URL through storage and/or the selected CDN.
 *
 * @param string   $original_url Original image URL.
 * @param int|null $width        Requested image width.
 * @param int|null $height       Requested image height.
 * @param array    $data_modifier Values from the data-modifier attribute.
 * @param array    $settings     Plugin settings.
 * @return string Processed image URL or the original URL.
 */
function iwp_offloader_process_image_url($original_url, $width = null, $height = null, $data_modifier = [], $settings = null)
{
    if ($settings === null) {
        $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    }

    if (!is_string($original_url) || empty($original_url)) {
        return $original_url;
    }

    $cdn_option = isset($settings['cdn_option']) ? $settings['cdn_option'] : 'none';

    // Use the R2 URL for local media when offloading is enabled.
    $source_url = $original_url;
    if (iwp_offloader_is_offloaded_url($original_url)) {
        $source_url = iwp_offloader_get_r2_url($original_url, $settings);
    }

    // Return the storage or original URL when no CDN is selected.
    if ($cdn_option === 'none') {
        return $source_url;
    }

    // Route the URL through the selected CDN handler.
    if ($cdn_option === 'wsrv_nl') {
        return iwp_offloader_wsrv_nl_handler($source_url, $width, $height, $data_modifier, $settings);
    } elseif ($cdn_option === 'wpcom') {
        return iwp_offloader_wpcom_cdn_handler($source_url, $width, $height, $data_modifier, $settings);
    }

    // Fall back to the source URL when no handler matches.
    return $source_url;
}

/**
 * Build a wsrv.nl image URL.
 * @param string   $url           Original image URL.
 * @param int|null $width         Requested image width.
 * @param int|null $height        Requested image height.
 * @param array    $data_modifier Values from the data-modifier attribute.
 * @param array    $settings      Plugin settings.
 * @return string Optimized wsrv.nl URL.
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

    // Merge parameters from the data-modifier attribute.
    if (!empty($data_modifier) && is_array($data_modifier)) {
        $params = array_merge($params, $data_modifier);
    }

    return "https://wsrv.nl/?" . http_build_query($params);
}

/**
 * Build a WordPress.com Photon CDN URL.
 * @param string   $url           Original image URL.
 * @param int|null $width         Requested image width.
 * @param int|null $height        Requested image height.
 * @param array    $data_modifier Values from the data-modifier attribute.
 * @param array    $settings      Plugin settings.
 * @return string Formatted WordPress.com CDN URL.
 */
function iwp_offloader_wpcom_cdn_handler($url, $width = null, $height = null, $data_modifier = [], $settings = [])
{
    if (!is_string($url) || empty($url)) {
        return $url;
    }

    // Return URLs already served by Photon without further processing.
    if (strpos($url, '.wp.com') !== false) {
        return $url;
    }

    // Parse the host and path from the source URL.
    $parsed = parse_url($url);
    if (!isset($parsed['host'], $parsed['path'])) {
        return $url;
    }

    // Select one of the available WordPress.com CDN hosts.
    $cdn_host = 'i' . wp_rand(0, 3) . '.wp.com';

    // Combine the CDN host with the source host and image path.
    $cdn_url = sprintf(
        'https://%s/%s%s',
        $cdn_host,
        $parsed['host'],
        $parsed['path']
    );

    // Build the image transformation query parameters.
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
 * Parse a data-modifier value from a JSON string or array.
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
        $data_modifier = html_entity_decode($data_modifier, ENT_QUOTES, get_bloginfo('charset'));
        $decoded = json_decode($data_modifier, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }
    }

    return array();
}

/**
 * Check whether the browser accepts WebP images.
 */
function iwp_offloader_accepts_webp()
{
    if (!isset($_SERVER['HTTP_ACCEPT'])) {
        return false;
    }

    return (is_string($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'image/webp') !== false);
}

/**
 * Get the R2 URL for a local image.
 *
 * @param string $url      Local image URL.
 * @param array  $settings Plugin settings.
 * @return string Image URL on R2, or the original URL.
 */
function iwp_offloader_get_r2_url($url, $settings = null)
{
    if ($settings === null) {
        $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    }

    if (!iwp_offloader_is_offloaded_url($url)) {
        return $url;
    }

    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($settings);
    if (empty($r2_prefixed_base_url)) {
        return $url;
    }
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);

    // Remove WordPress size suffixes before mapping the URL to storage.
    $cleaned_url = preg_replace('/[?#].*$/', '', iwp_offloader_remove_image_dimensions_from_url($url));

    // Map only URLs that start with this site's uploads base URL.
    if (iwp_offloader_is_local_url($cleaned_url)) {
        $relative_path = rawurldecode(substr($cleaned_url, strlen($base_upload_url)));
        return iwp_offloader_get_public_object_url($relative_path, $settings);
    }

    // Remove size suffixes from URLs that already use the configured R2 base URL.
    if (!empty($r2_prefixed_base_url) && strpos($url, $r2_prefixed_base_url) !== false) {
        return iwp_offloader_remove_image_dimensions_from_url($url);
    }

    return $url;
}

/**
 * Remove WordPress image dimensions from a filename in a URL.
 *
 * @param string $url Image URL.
 * @return string URL without the size suffix.
 */
function iwp_offloader_remove_image_dimensions_from_url($url)
{
    return preg_replace('/-\d+x\d+(?=\.(?:jpe?g|png|gif|webp)(?:[?#]|$))/i', '', $url);
}

/**
 * Get the public bucket base URL with the optional object prefix.
 */
function iwp_offloader_get_r2_prefixed_base_url($settings)
{
    $base_url = isset($settings['r2_bucket_url']) ? esc_url_raw($settings['r2_bucket_url']) : '';
    $prefix = iwp_offloader_normalize_object_prefix(isset($settings['r2_upload_path_prefix']) ? $settings['r2_upload_path_prefix'] : '');

    if (empty($base_url) || false === $prefix) {
        return '';
    }

    $base_url = rtrim($base_url, '/');

    if ('' !== $prefix) {
        $base_url .= '/' . iwp_offloader_encode_object_path($prefix);
    }

    return $base_url;
}

/**
 * Build a public URL for an object path relative to the uploads directory.
 *
 * @param string $file_path Relative or absolute uploads file path.
 * @param array  $settings  Plugin settings.
 * @return string Public object URL, or an empty string for an invalid path.
 */
function iwp_offloader_get_public_object_url($file_path, $settings)
{
    $prefix = iwp_offloader_normalize_object_prefix(isset($settings['r2_upload_path_prefix']) ? $settings['r2_upload_path_prefix'] : '');
    if (false === $prefix) {
        return '';
    }

    $object_key = iwp_offloader_get_object_key($file_path, $prefix);
    if ('' === $object_key) {
        return '';
    }

    $relative_path = '' !== $prefix ? substr($object_key, strlen($prefix) + 1) : $object_key;
    $base_url = iwp_offloader_get_r2_prefixed_base_url($settings);
    if ('' === $base_url) {
        return '';
    }

    return trailingslashit($base_url) . iwp_offloader_encode_object_path($relative_path);
}

/**
 * URL-encode each object path segment while preserving path separators.
 *
 * @param string $path Object path.
 * @return string Encoded object path.
 */
function iwp_offloader_encode_object_path($path)
{
    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

/**
 * Check whether a URL belongs to the local WordPress uploads directory.
 */
function iwp_offloader_is_local_url($url)
{
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    return is_string($url) && 0 === strpos($url, $base_upload_url);
}

/**
 * Check whether a local media URL belongs to an attachment marked as offloaded.
 *
 * @param string $url Media URL.
 * @return bool Whether the attachment is marked as offloaded.
 */
function iwp_offloader_is_offloaded_url($url)
{
    if (!iwp_offloader_is_local_url($url)) {
        return false;
    }

    $cleaned_url = preg_replace('/[?#].*$/', '', iwp_offloader_remove_image_dimensions_from_url($url));
    $attachment_id = attachment_url_to_postid($cleaned_url);
    return $attachment_id > 0 && '1' === get_post_meta($attachment_id, 'iwp_offloaded_to_r2', true);
}
