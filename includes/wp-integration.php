<?php
// Prevent direct access.
if (!defined('ABSPATH')) {
    exit;
}

class IWP_WP_Integration
{
    private $settings;
    private $processing = false;

    public function __construct()
    {
        $this->settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, []);
        $this->init();
    }

    public function init()
    {
        // Run attachment URL filters before the content CDN filters.
        add_filter('wp_get_attachment_url', [$this, 'filter_attachment_url'], 10, 2);
        add_filter('wp_get_attachment_image_src', [$this, 'filter_attachment_image_src'], 10, 4);

        // Process image tags in rendered content at priority 20.
        add_filter('the_content', [$this, 'process_content_images'], 20);
        add_filter('widget_text', [$this, 'process_content_images'], 20);
        add_filter('wp_calculate_image_srcset', [$this, 'process_srcset'], 20, 5);
        add_filter('post_thumbnail_html', [$this, 'process_content_images'], 20);
        add_filter('render_block', [$this, 'process_render_block'], 20, 2);
        add_filter('get_custom_logo', [$this, 'process_content_images'], 20);

        // Add DNS prefetch and preconnect hints for the active image host.
        add_action('wp_head', [$this, 'add_dns_prefetch']);
    }

    /**
     * Process an attachment URL.
     */
    public function filter_attachment_url($url, $attachment_id)
    {
        // Process only when offloading is enabled and no recursive filter is running.
        if ($this->processing || '1' !== get_post_meta($attachment_id, 'iwp_offloaded_to_r2', true)) {
            return $url;
        }

        $this->processing = true;

        $r2_url = iwp_offloader_get_r2_url($url, $this->settings);

        $this->processing = false;
        return $r2_url;
    }

    /**
     * Process an attachment image source array.
     */
    public function filter_attachment_image_src($image, $attachment_id, $size, $icon)
    {
        if ($this->processing || !$image) {
            return $image;
        }

        // Apply the same storage and CDN rules to template-generated images.
        if ($this->should_process() || '1' === get_post_meta($attachment_id, 'iwp_offloaded_to_r2', true)) {
            $image[0] = iwp_offloader_process_image_url(
                $image[0],
                isset($image[1]) ? $image[1] : null,
                isset($image[2]) ? $image[2] : null,
                array(),
                $this->settings
            );
        }

        return $image;
    }

    /**
     * Process the image srcset sources.
     */
    public function process_srcset($sources, $size_array, $image_src, $image_meta, $attachment_id)
    {
        if (!$this->should_process_cdn()) {
            return $sources;
        }

        $new_sources = [];
        foreach ($sources as $source) {
            $url = $source['url'];
            $descriptor = $source['descriptor'];
            $width = isset($source['value']) ? $source['value'] : null;

            // Rewrite this source through the configured image service.
            $processed_url = iwp_offloader_process_image_url(
                $url,
                $width,
                null, // Srcset width descriptors do not require a height.
                [],
                $this->settings
            );

            $new_sources[$source['value']] = [
                'url'        => $processed_url,
                'descriptor' => $descriptor,
            ];
        }

        return $new_sources;
    }

    /**
     * Process <img> tags in content, widgets, and thumbnails.
     */
    public function process_content_images($content)
    {
        if (!$this->should_process() || empty($content)) {
            return $content;
        }

        $content = preg_replace_callback(
            '/<img\s+[^>]*(?<![\w:-])src=(["\'])(?P<url>.+?)\1[^>]*>/i',
            [$this, 'process_image_match'],
            $content
        );

        return $content;
    }
	
	/**
     * Process rendered Gutenberg blocks, including nested block content.
     */
    public function process_render_block($block_content, $block)
    {
        if (!$this->should_process()) {
            return $block_content;
        }
       
        // Process every image tag in the rendered block content.
        $block_content = $this->process_content_images($block_content);

        return $block_content;
    }

    /**
     * Process a matching image tag.
     */
    private function process_image_match($matches)
    {
        $img_tag = $matches[0];
        $image_url = $matches['url'];

        if ($this->is_already_processed($image_url)) {
            return $img_tag;
        }

        // Extract width, height, and data-modifier attributes.
        $attributes = $this->extract_image_attributes($img_tag);
        $data_modifier = iwp_offloader_parse_data_modifier($attributes['data-modifier']);

        // Process the image URL.
        $processed_url = iwp_offloader_process_image_url(
            $image_url,
            $attributes['width'],
            $attributes['height'],
            $data_modifier,
            $this->settings
        );

        // Replace the URL and srcset when the processed URL has changed.
        if ($processed_url && $processed_url !== $image_url) {
            $img_tag = str_replace($image_url, esc_url($processed_url), $img_tag);

            if (isset($attributes['srcset'])) {
                $new_srcset = $this->process_srcset_string($attributes['srcset']);
                if ($new_srcset) {
                    $img_tag = preg_replace('/(?<![\w:-])srcset=(["\']).*?\1/i', 'srcset="' . esc_attr($new_srcset) . '"', $img_tag);
                }
            }
        }
        return $img_tag;
    }

    /**
     * Extract supported attributes from an image tag.
     */
    private function extract_image_attributes($img_tag)
    {
        $attributes = [
            'width' => null,
            'height' => null,
            'data-modifier' => null,
            'srcset' => null
        ];

        preg_match('/(?<![\w:-])width=["\']?(\d+)["\']?/i', $img_tag, $width_match);
        preg_match('/(?<![\w:-])height=["\']?(\d+)["\']?/i', $img_tag, $height_match);
        // Match modifier values between a matching pair of quotes.
        preg_match('/(?<![\w:-])data-modifier=(["\'])(.*?)\1/i', $img_tag, $modifier_match);
        preg_match('/(?<![\\w:-])srcset=(["\'])(.*?)\\1/i', $img_tag, $srcset_match);

        $attributes['width'] = !empty($width_match[1]) ? (int)$width_match[1] : null;
        $attributes['height'] = !empty($height_match[1]) ? (int)$height_match[1] : null;
        // Capture group 2 contains the modifier value; group 1 contains its quote.
        $attributes['data-modifier'] = !empty($modifier_match[2]) ? $modifier_match[2] : null;
        $attributes['srcset'] = isset($srcset_match[2]) && '' !== $srcset_match[2] ? $srcset_match[2] : null;

        return $attributes;
    }

    /**
     * Process a srcset string from an HTML image tag.
     */
    private function process_srcset_string($srcset)
    {
        $sources = explode(',', $srcset);
        $new_sources = [];

        foreach ($sources as $source_str) {
            $parts = array_map('trim', explode(' ', $source_str));
            if (count($parts) < 2) {
                $new_sources[] = $source_str;
                continue;
            }
            $url = $parts[0];
            $descriptor = implode(' ', array_slice($parts, 1));
            $width = null;
            if (preg_match('/(\d+)w/', $descriptor, $width_match)) {
                $width = (int)$width_match[1];
            }

            if ($this->is_already_processed($url)) {
                $new_sources[] = $source_str;
                continue;
            }

            $processed_url = iwp_offloader_process_image_url(
                $url,
                $width,
                null,
                [],
                $this->settings
            );

            if ($processed_url) {
                $new_sources[] = $processed_url . ' ' . $descriptor;
            } else {
                $new_sources[] = $source_str;
            }
        }

        return implode(', ', $new_sources);
    }

    /**
     * Add preconnect hints for the active image host.
     */
    public function add_dns_prefetch()
    {
        $links_to_prefetch = [];
        $cdn_option = isset($this->settings['cdn_option']) ? $this->settings['cdn_option'] : 'none';
        $upload_to_r2_active = isset($this->settings['upload_to_r2']) && $this->settings['upload_to_r2'] === 'yes';

        // Prefetch the bucket domain when offloading is active without a CDN.
        if ($upload_to_r2_active && $cdn_option === 'none') {
            $r2_bucket_url = isset($this->settings['r2_bucket_url']) ? $this->settings['r2_bucket_url'] : '';
            if (!empty($r2_bucket_url)) {
                $parsed_url = parse_url($r2_bucket_url);
                if (isset($parsed_url['host'])) {
                    $links_to_prefetch[] = $parsed_url['host'];
                }
            }
        }
        // Add the WordPress.com CDN hosts when that CDN is active.
        elseif ($cdn_option === 'wpcom') {
            for ($i = 0; $i <= 3; $i++) {
                $links_to_prefetch[] = 'i' . $i . '.wp.com';
            }
        }
        // Add the wsrv.nl host when that CDN is active.
        elseif ($cdn_option === 'wsrv_nl') {
            $links_to_prefetch[] = 'wsrv.nl';
        }

        if (!empty($links_to_prefetch)) {
            $links_to_prefetch = array_unique($links_to_prefetch);
            foreach ($links_to_prefetch as $host) {
                printf(
                    '<link rel="preconnect" href="%s" />' . "\n",
                    esc_url_raw('//' . $host)
                );
            }
        }
    }

    /**
     * Check whether a URL has already been rewritten through a CDN.
     */
    private function is_already_processed($url)
    {
        return strpos($url, 'wsrv.nl') !== false || strpos($url, '.wp.com') !== false;
    }

    /**
     * Check whether the plugin should process offloading or CDN URLs.
     */
    private function should_process()
    {
        $upload_to_r2_active = isset($this->settings['upload_to_r2']) && $this->settings['upload_to_r2'] === 'yes';
        $cdn_option = isset($this->settings['cdn_option']) ? $this->settings['cdn_option'] : 'none';

        if ($upload_to_r2_active || $cdn_option !== 'none') {
            return true;
        }

        static $has_offloaded_media = null;
        if (null === $has_offloaded_media) {
            $offloaded_ids = get_posts(array(
                'post_type'              => 'attachment',
                'post_status'            => 'inherit',
                'posts_per_page'         => 1,
                'fields'                 => 'ids',
                'meta_key'               => 'iwp_offloaded_to_r2',
                'meta_value'             => '1',
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ));
            $has_offloaded_media = !empty($offloaded_ids);
        }

        return $has_offloaded_media;
    }

    /**
     * Check whether CDN URL rewriting is enabled.
     */
    private function should_process_cdn()
    {
        $cdn_option = isset($this->settings['cdn_option']) ? $this->settings['cdn_option'] : 'none';
        return $cdn_option !== 'none';
    }
}

/**
 * Update attachment metadata after an upload.
 *
 * @param array $metadata      Attachment metadata.
 * @param int   $attachment_id Attachment ID.
 * @return array Updated attachment metadata.
 */
function iwp_offloader_modify_attachment_metadata( $metadata, $attachment_id ) {
	$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

	// Process metadata only when R2 offloading is enabled.
	if ( ! isset( $options['upload_to_r2'] ) || $options['upload_to_r2'] !== 'yes' ) {
		return $metadata;
	}

	if ( isset( $metadata['file'] ) ) {
		$main_file_path = $metadata['file'];

		// Track uploads sent directly to R2 so the restore migration can find them.
		$uploads_dir     = wp_get_upload_dir();
		$local_file_path = trailingslashit( $uploads_dir['basedir'] ) . $main_file_path;
		$uploaded_in_this_request = isset( $GLOBALS['iwp_offloader_uploaded_files'][ $local_file_path ] );
		$is_offloaded = $uploaded_in_this_request
			|| '1' === get_post_meta( $attachment_id, 'iwp_offloaded_to_r2', true );
		if ( ! $is_offloaded ) {
			return $metadata;
		}

		if ( $uploaded_in_this_request ) {
			update_post_meta( $attachment_id, 'iwp_offloaded_to_r2', '1' );
		}

		// Remove image size variants from metadata because those files are not local.
		if ( isset( $metadata['sizes'] ) ) {
			unset( $metadata['sizes'] );
		}

		// Delete a newly offloaded source only after WordPress has read its metadata.
		if ( $uploaded_in_this_request && file_exists( $local_file_path ) ) {
			wp_delete_file( $local_file_path );
			unset( $GLOBALS['iwp_offloader_uploaded_files'][ $local_file_path ] );
		}

		// Return the metadata without unavailable local image sizes.
		return array(
			'file'       => $main_file_path,
			'width'      => isset( $metadata['width'] ) ? $metadata['width'] : null,
			'height'     => isset( $metadata['height'] ) ? $metadata['height'] : null,
			'image_meta' => isset( $metadata['image_meta'] ) ? $metadata['image_meta'] : array(),
		);
	}

	return $metadata;
}

// ============================================================
// Fall back to registered image dimensions when local image files are absent.
// ============================================================
add_filter('wp_get_attachment_image_src', function ($image, $attachment_id, $size) {
    // WordPress returns 1x1 dimensions when the requested image size is missing.
    if ($image && intval($image[1]) === 1 && intval($image[2]) === 1) {

        $target_width  = null;
        $target_height = null;

        // Resolve named sizes such as thumbnail, medium, or large.
        if (is_string($size)) {
            $target_width  = get_option("{$size}_size_w");
            $target_height = get_option("{$size}_size_h");

            // Also check custom image sizes registered with add_image_size().
            global $_wp_additional_image_sizes;
            if (empty($target_width) && isset($_wp_additional_image_sizes[$size])) {
                $target_width  = $_wp_additional_image_sizes[$size]['width'];
                $target_height = $_wp_additional_image_sizes[$size]['height'];
            }
        }

        // Use dimensions from the registered size definition when available.
        if ($target_width && $target_height) {
            $image[1] = $target_width;
            $image[2] = $target_height;
        } else {
            // Fall back to the original image dimensions.
            $meta = wp_get_attachment_metadata($attachment_id);
            if ($meta && isset($meta['width'], $meta['height'])) {
                $image[1] = $meta['width'];
                $image[2] = $meta['height'];
            }
        }
    }

    return $image;
}, 10, 3);
