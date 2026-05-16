<?php
// Pastikan file tidak diakses secara langsung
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
        // Prioritas filter diatur lebih rendah (default 10) agar filter CDN di `the_content` (prioritas 20) berjalan setelahnya
        add_filter('wp_get_attachment_url', [$this, 'filter_attachment_url'], 10, 2);
        add_filter('wp_get_attachment_image_src', [$this, 'filter_attachment_image_src'], 10, 4);

        // Filter `the_content` dengan prioritas 20 untuk memanipulasi tag `<img>`
        add_filter('the_content', [$this, 'process_content_images'], 20);
        add_filter('widget_text', [$this, 'process_content_images'], 20);
        add_filter('wp_calculate_image_srcset', [$this, 'process_srcset'], 20, 5);
        add_filter('post_thumbnail_html', [$this, 'process_content_images'], 20);
        add_filter('render_block', [$this, 'process_render_block'], 20, 2);
        add_filter('get_custom_logo', [$this, 'process_content_images'], 20);

        // Tambahkan action untuk DNS prefetch
        add_action('wp_head', [$this, 'add_dns_prefetch']);
    }

    /**
     * Memproses URL lampiran.
     */
    public function filter_attachment_url($url, $attachment_id)
    {
        // Hanya proses jika offload ke R2 aktif dan ini bukan dari filter lain yang sudah berjalan
        if ($this->processing || !$this->should_process_offload()) {
            return $url;
        }

        $this->processing = true;

        $r2_url = iwp_offloader_get_r2_url($url, $this->settings);

        $this->processing = false;
        return $r2_url;
    }

    /**
     * Memproses array src gambar lampiran.
     */
    public function filter_attachment_image_src($image, $attachment_id, $size, $icon)
    {
        if ($this->processing || !$image) {
            return $image;
        }

        $processed_url = $image[0];

        // Perbaikan: Selalu gunakan URL R2 jika offload aktif.
        if ($this->should_process_offload()) {
            $processed_url = iwp_offloader_get_r2_url($image[0], $this->settings);
        }

        $image[0] = $processed_url;
        return $image;
    }

    /**
     * Memproses atribut srcset.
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

            // Proses URL dengan CDN
            $processed_url = iwp_offloader_process_image_url(
                $url,
                $width,
                null, // Tinggi tidak diperlukan untuk srcset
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
     * Memproses tag <img> di dalam konten, widget, dan thumbnail.
     */
    public function process_content_images($content)
    {
        if (!$this->should_process() || empty($content)) {
            return $content;
        }

        $content = preg_replace_callback(
            '/<img\s+[^>]*src=(["\'])(?P<url>.+?)\1[^>]*>/i',
            [$this, 'process_image_match'],
            $content
        );

        return $content;
    }
	
	/**
     * Memproses blok Gutenberg.
     * Dijalankan pada setiap render blok. Kita pastikan semua konten (termasuk yang bersarang) difilter.
     */
    public function process_render_block($block_content, $block)
    {
        if (!$this->should_process()) {
            return $block_content;
        }
       
        // 1. Terapkan pemrosesan gambar utama Anda.
        // Ini akan menangani semua tag <img> yang ada di dalam block_content,
        // baik itu blok 'core/image', atau gambar di dalam blok 'core/group', dsb.
        $block_content = $this->process_content_images($block_content);

        return $block_content;
    }

    /**
     * Callback untuk pemrosesan tag <img> dari regex.
     */
    private function process_image_match($matches)
    {
        $img_tag = $matches[0];
        $image_url = $matches['url'];

        if ($this->is_already_processed($image_url)) {
            return $img_tag;
        }

        // Ekstrak atribut width, height, dan data-modifier
        $attributes = $this->extract_image_attributes($img_tag);
        $data_modifier = iwp_offloader_parse_data_modifier($attributes['data-modifier']);

        // Proses URL
        $processed_url = iwp_offloader_process_image_url(
            $image_url,
            $attributes['width'],
            $attributes['height'],
            $data_modifier,
            $this->settings
        );

        // Ganti URL dan srcset di tag HTML jika diperlukan
        if ($processed_url && $processed_url !== $image_url) {
            $img_tag = str_replace($image_url, $processed_url, $img_tag);

            if (isset($attributes['srcset'])) {
                $new_srcset = $this->process_srcset_string($attributes['srcset']);
                if ($new_srcset) {
                    $img_tag = preg_replace('/srcset=(["\']).*?\1/', 'srcset="' . esc_attr($new_srcset) . '"', $img_tag);
                }
            }
        }
        return $img_tag;
    }

    /**
     * Ekstrak atribut dari tag gambar
     */
    private function extract_image_attributes($img_tag)
    {
        $attributes = [
            'width' => null,
            'height' => null,
            'data-modifier' => null,
            'srcset' => null
        ];

        preg_match('/width=["\']?(\d+)["\']?/', $img_tag, $width_match);
        preg_match('/height=["\']?(\d+)["\']?/', $img_tag, $height_match);
        // --- PERUBAHAN DIMULAI DI SINI ---
        // Regex diperbaiki untuk menangkap semua konten di antara tanda kutip pembuka dan penutup yang cocok.
        preg_match('/data-modifier=(["\'])(.*?)\1/', $img_tag, $modifier_match);
        // --- AKHIR DARI PERUBAHAN REGEX ---
        preg_match('/srcset=["\']?([^\s"\']+)["\']?/', $img_tag, $srcset_match);

        $attributes['width'] = !empty($width_match[1]) ? (int)$width_match[1] : null;
        $attributes['height'] = !empty($height_match[1]) ? (int)$height_match[1] : null;
        // --- PERUBAHAN DIMULAI DI SINI ---
        // Indeks diubah dari [1] menjadi [2] karena regex baru memiliki dua grup penangkapan.
        // Grup pertama (1) menangkap tanda kutip itu sendiri, grup kedua (2) menangkap kontennya.
        $attributes['data-modifier'] = !empty($modifier_match[2]) ? $modifier_match[2] : null;
        // --- AKHIR DARI PERUBAHAN INDEKS ---
        $attributes['srcset'] = !empty($srcset_match[1]) ? $srcset_match[1] : null;

        return $attributes;
    }

    // /**
    //  * Ekstrak atribut dari tag gambar
    //  */
    // private function extract_image_attributes($img_tag)
    // {
    //     $attributes = [
    //         'width' => null,
    //         'height' => null,
    //         'data-modifier' => null,
    //         'srcset' => null
    //     ];

    //     preg_match('/width=["\']?(\d+)["\']?/', $img_tag, $width_match);
    //     preg_match('/height=["\']?(\d+)["\']?/', $img_tag, $height_match);
    //     preg_match('/data-modifier=["\']?([^\s"\']+)["\']?/', $img_tag, $modifier_match);
    //     preg_match('/srcset=["\']?([^\s"\']+)["\']?/', $img_tag, $srcset_match);

    //     $attributes['width'] = !empty($width_match[1]) ? (int)$width_match[1] : null;
    //     $attributes['height'] = !empty($height_match[1]) ? (int)$height_match[1] : null;
    //     $attributes['data-modifier'] = !empty($modifier_match[1]) ? $modifier_match[1] : null;
    //     $attributes['srcset'] = !empty($srcset_match[1]) ? $srcset_match[1] : null;

    //     return $attributes;
    // }


    /**
     * Memproses string srcset dari tag HTML.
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
     * Menambahkan link DNS prefetch.
     */
    public function add_dns_prefetch()
    {
        $links_to_prefetch = [];
        $cdn_option = isset($this->settings['cdn_option']) ? $this->settings['cdn_option'] : 'none';
        $upload_to_r2_active = isset($this->settings['upload_to_r2']) && $this->settings['upload_to_r2'] === 'yes';

        // Logika 1: Jika offload R2 aktif dan CDN nonaktif, prefetch domain R2.
        if ($upload_to_r2_active && $cdn_option === 'none') {
            $r2_bucket_url = isset($this->settings['r2_bucket_url']) ? $this->settings['r2_bucket_url'] : '';
            if (!empty($r2_bucket_url)) {
                $parsed_url = parse_url($r2_bucket_url);
                if (isset($parsed_url['host'])) {
                    $links_to_prefetch[] = $parsed_url['host'];
                }
            }
        }
        // Logika 2: Jika CDN WP.com aktif
        elseif ($cdn_option === 'wpcom') {
            for ($i = 0; $i <= 3; $i++) {
                $links_to_prefetch[] = 'i' . $i . '.wp.com';
            }
        }
        // Logika 3: Jika CDN wsrv.nl aktif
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
     * Cek apakah URL sudah diproses oleh CDN
     */
    private function is_already_processed($url)
    {
        return strpos($url, 'wsrv.nl') !== false || strpos($url, '.wp.com') !== false;
    }

    /**
     * Cek apakah plugin harus melakukan proses offload atau CDN.
     */
    private function should_process()
    {
        $upload_to_r2_active = isset($this->settings['upload_to_r2']) && $this->settings['upload_to_r2'] === 'yes';
        $cdn_option = isset($this->settings['cdn_option']) ? $this->settings['cdn_option'] : 'none';

        return $upload_to_r2_active || $cdn_option !== 'none';
    }

    /**
     * Cek apakah proses offload harus berjalan.
     */
    private function should_process_offload()
    {
        return isset($this->settings['upload_to_r2']) && $this->settings['upload_to_r2'] === 'yes';
    }

    /**
     * Cek apakah proses CDN harus berjalan.
     */
    private function should_process_cdn()
    {
        $cdn_option = isset($this->settings['cdn_option']) ? $this->settings['cdn_option'] : 'none';
        return $cdn_option !== 'none';
    }
}

/**
 * Modifikasi metadata lampiran.
 *
 * @param array $metadata Metadata lampiran.
 * @param int $attachment_id ID dari lampiran.
 * @return array Metadata yang dimodifikasi.
 */
function iwp_offloader_modify_attachment_metadata( $metadata, $attachment_id ) {
	$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

	// Hanya proses jika offload ke R2 diaktifkan
	if ( ! isset( $options['upload_to_r2'] ) || $options['upload_to_r2'] !== 'yes' ) {
		return $metadata;
	}

	if ( isset( $metadata['file'] ) ) {
		$main_file_path = $metadata['file'];

		// Tandai attachment sebagai offloaded jika file lokal tidak ada.
		// Ini menangani file yang diupload via iwp_offloader_handle_upload()
		// yang langsung dikirim ke R2 dan dihapus dari lokal — sehingga
		// fungsi "Migrasi dari R2" bisa menemukannya nanti.
		$uploads_dir     = wp_get_upload_dir();
		$local_file_path = trailingslashit( $uploads_dir['basedir'] ) . $main_file_path;
		if ( ! file_exists( $local_file_path ) ) {
			update_post_meta( $attachment_id, 'iwp_offloaded_to_r2', '1' );
		}

		// Hapus semua varian ukuran dari metadata (file ada di R2, tidak lokal)
		if ( isset( $metadata['sizes'] ) ) {
			unset( $metadata['sizes'] );
		}

		// Kembalikan metadata yang sudah dibersihkan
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
// Fallback ukuran gambar dari definisi global (jika file tidak ada)
// ============================================================
add_filter('wp_get_attachment_image_src', function ($image, $attachment_id, $size) {
    // Jika width/height hasilnya 1x1 (tanda file ukuran ini tidak ada)
    if ($image && intval($image[1]) === 1 && intval($image[2]) === 1) {

        $target_width  = null;
        $target_height = null;

        // Jika $size adalah string (contoh: 'thumbnail', 'medium', 'large', dst)
        if (is_string($size)) {
            $target_width  = get_option("{$size}_size_w");
            $target_height = get_option("{$size}_size_h");

            // Cek juga kalau ada custom image size yang ditambahkan via add_image_size()
            global $_wp_additional_image_sizes;
            if (empty($target_width) && isset($_wp_additional_image_sizes[$size])) {
                $target_width  = $_wp_additional_image_sizes[$size]['width'];
                $target_height = $_wp_additional_image_sizes[$size]['height'];
            }
        }

        // Jika ditemukan dari definisi global/custom
        if ($target_width && $target_height) {
            $image[1] = $target_width;
            $image[2] = $target_height;
        } else {
            // fallback terakhir ke ukuran asli
            $meta = wp_get_attachment_metadata($attachment_id);
            if ($meta && isset($meta['width'], $meta['height'])) {
                $image[1] = $meta['width'];
                $image[2] = $meta['height'];
            }
        }
    }

    return $image;
}, 10, 3);
