<?php
// Pastikan file tidak diakses secara langsung
if (! defined('ABSPATH')) {
    exit;
}

// Periksa apakah AWS SDK sudah dimuat oleh Composer.
// Jika tidak, kemungkinan besar plugin tidak akan berfungsi.
if (! class_exists('Aws\S3\S3Client')) {
    // Plugin utama (iwakpeyeko_offloader.php) sudah menampilkan notice,
    // jadi di sini kita hanya memastikan tidak ada eksekusi lebih lanjut.
    return;
}

use Aws\S3\S3Client;
use Aws\Exception\AwsException;

/**
 * Mengunggah file ke Cloudflare R2
 *
 * @param array $file Informasi file yang diunggah.
 * @return array Modifikasi informasi file jika berhasil diunggah.
 */
function iwp_offloader_upload_to_r2($file)
{
    // Dapatkan pengaturan R2 dari database
    $options = get_option('iwp_offloader_settings');

    // Periksa apakah fitur upload ke R2 diaktifkan
    if (! isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes') {
        return $file; // Kembali ke proses upload WordPress normal jika tidak diaktifkan
    }

    // Validasi pengaturan R2
    $required_settings = array('r2_endpoint', 'r2_bucket', 'r2_access_key', 'r2_secret_key', 'r2_bucket_url');
    foreach ($required_settings as $setting) {
        if (empty($options[$setting])) {
            add_filter('wp_handle_upload_error', function ($error) use ($setting) {
                return $error . "<br><strong>IWP - IWakPeyek Offloader Error:</strong> Pengaturan '$setting' tidak lengkap. Unggahan ke R2 dinonaktifkan.";
            });
            return $file; // Kembali ke proses normal atau tampilkan error jika pengaturan tidak lengkap
        }
    }

    // Persiapkan kredensial dan konfigurasi S3Client
    $s3_client_args = array(
        'version'     => 'latest',
        'region'      => sanitize_text_field($options['r2_region']),
        'endpoint'    => sanitize_url($options['r2_endpoint']),
        'credentials' => array(
            'key'    => sanitize_text_field($options['r2_access_key']),
            'secret' => sanitize_text_field($options['r2_secret_key']),
        ),
        'http'        => [
            'verify' => false // Set ke true di produksi jika ada masalah SSL. Untuk R2, false mungkin diperlukan untuk beberapa konfigurasi.
        ]
    );

    // Inisialisasi S3Client
    try {
        $s3Client = new S3Client($s3_client_args);
    } catch (AwsException $e) {
        error_log('IWP Offloader S3Client Error: ' . $e->getMessage());
        add_filter('wp_handle_upload_error', function ($error) use ($e) {
            return $error . "<br><strong>IWP - IWakPeyek Offloader Error:</strong> Gagal menginisialisasi S3 Client: " . $e->getMessage();
        });
        return $file;
    }

    // Dapatkan jalur relatif dari base upload directory WordPress
    $uploads_dir = wp_get_upload_dir();
    $relative_path = str_replace($uploads_dir['basedir'], '', $file['file']);
    // Hapus slash di awal jika ada
    $relative_path = ltrim($relative_path, '/');

    // Tentukan path objek di R2
    $object_path = $relative_path;

    // TAMBAHAN: Tambahkan prefix folder R2 jika diatur
    if (!empty($options['r2_upload_path_prefix'])) {
        $prefix = trim(sanitize_text_field($options['r2_upload_path_prefix']), '/');
        if (!empty($prefix)) {
            $object_path = $prefix . '/' . $object_path;
        }
    }

    // Tentukan ACL
    $object_acl = sanitize_text_field($options['r2_object_acl']);

    // Parameter untuk upload
    $upload_params = array(
        'Bucket'     => sanitize_text_field($options['r2_bucket']),
        'Key'        => $object_path, // Gunakan $object_path yang sudah ditambahkan prefix
        'SourceFile' => $file['file'], // Lokasi file sementara di server
        'ACL'        => $object_acl,
        'ContentType' => $file['type'],
    );

    try {
        // Unggah file
        $result = $s3Client->putObject($upload_params);

        // Jika berhasil diunggah, hapus file lokal dan ubah URL
        if (isset($result['ObjectURL'])) {
            // Tambahkan meta data untuk menandai bahwa file sudah di-offload
            $attachment_id = iwp_offloader_get_attachment_id_from_url($file['url']);
            if ($attachment_id) {
                update_post_meta($attachment_id, '_iwp_offloaded', 'yes');
            }

            // Hapus file lokal setelah diunggah ke R2
            unlink($file['file']);

            // Ganti URL file di data WordPress dengan URL R2
            // Pastikan URL bucket berakhir dengan slash, agar penggabungan path benar
            $r2_base_url = trailingslashit(sanitize_url($options['r2_bucket_url']));
            $file['url'] = $r2_base_url . $object_path; // Gunakan $object_path yang sudah ada prefix-nya

            error_log('File uploaded to R2: ' . $file['url']);
        }
    } catch (AwsException $e) {
        // Log error untuk debugging
        error_log('IWP Offloader Upload Error: ' . $e->getMessage());
        add_filter('wp_handle_upload_error', function ($error) use ($e) {
            return $error . "<br><strong>IWP - IWakPeyek Offloader Error:</strong> Gagal mengunggah file ke R2: " . $e->getMessage();
        });
        // Jika gagal, biarkan WordPress menyimpan file secara lokal
    }

    return $file;
}

// Hook ke 'wp_handle_upload' untuk mencegat proses upload media
// Prioritas tinggi (9) agar dijalankan sebelum filter lain mengubah path.
add_filter('wp_handle_upload', 'iwp_offloader_upload_to_r2', 9);

/**
 * Fungsi pembantu untuk mendapatkan URL dasar R2 dengan prefix
 * @param array $options Pengaturan plugin.
 * @return string URL dasar R2 yang sudah memperhitungkan prefix.
 */
function iwp_offloader_get_r2_prefixed_base_url($options)
{
    $r2_bucket_url = trailingslashit(sanitize_url($options['r2_bucket_url']));
    $prefix_path = '';
    if (!empty($options['r2_upload_path_prefix'])) {
        $prefix_path = trim(sanitize_text_field($options['r2_upload_path_prefix']), '/') . '/';
    }
    return $r2_bucket_url . $prefix_path;
}

/**
 * Filter untuk mengubah URL file yang sudah ada di database atau post content.
 * Ini penting agar gambar yang sudah diupload ke R2 bisa diakses dengan URL R2.
 */
function iwp_offloader_replace_attachment_url($url, $post_id)
{
    $options = get_option('iwp_offloader_settings');

    // Hanya lakukan penggantian jika offload diaktifkan dan bucket URL ada
    if (! isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $url;
    }

    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']); // URL dasar unggahan WordPress

    // Periksa apakah URL saat ini dimulai dengan URL unggahan lokal
    if (strpos($url, $base_upload_url) === 0) {
        $relative_path = str_replace($base_upload_url, '', $url);
        // MENGUBAH: Gunakan fungsi pembantu untuk mendapatkan URL R2 dengan prefix
        $new_url = iwp_offloader_get_r2_prefixed_base_url($options) . $relative_path;
        return $new_url;
    }

    return $url;
}
add_filter('wp_get_attachment_url', 'iwp_offloader_replace_attachment_url', 10, 2);
add_filter('wp_calculate_image_srcset', 'iwp_offloader_replace_attachment_url_srcset', 10, 5); // Untuk srcset

/**
 * Filter untuk memastikan URL di srcset juga mengarah ke R2
 */
function iwp_offloader_replace_attachment_url_srcset($sources, $size_array, $image_src, $image_meta, $attachment_id)
{
    $options = get_option('iwp_offloader_settings');

    if (! isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $sources;
    }

    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    // MENGUBAH: Gunakan fungsi pembantu untuk mendapatkan URL R2 dengan prefix
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);

    foreach ($sources as $key => $source) {
        if (strpos($source['url'], $base_upload_url) === 0) {
            $relative_path = str_replace($base_upload_url, '', $source['url']);
            $sources[$key]['url'] = $r2_prefixed_base_url . $relative_path;
        }
    }

    return $sources;
}


/**
 * Filter untuk memastikan URL gambar di konten post juga mengarah ke R2
 */
function iwp_offloader_replace_content_urls($content)
{
    $options = get_option('iwp_offloader_settings');

    // Hanya lakukan penggantian jika offload diaktifkan dan bucket URL ada
    if (! isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $content;
    }

    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    // MENGUBAH: Gunakan fungsi pembantu untuk mendapatkan URL R2 dengan prefix
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);

    // Gunakan regex untuk mengganti URL gambar dalam konten
    // Ini mencakup berbagai tag HTML seperti <img>, <source>, dll.
    // Regex ini mencari URL yang diawali dengan $base_upload_url
    $pattern = '/(?<=[="\'(])' . preg_quote($base_upload_url, '/') . '([^\'"\)]+)(?=["\'\)])/';
    $content = preg_replace($pattern, $r2_prefixed_base_url . '$1', $content);

    return $content;
}
add_filter('the_content', 'iwp_offloader_replace_content_urls', 10); // Menentukan prioritas secara eksplisit
add_filter('widget_text', 'iwp_offloader_replace_content_urls', 10); // Menentukan prioritas secara eksplisit
add_filter('post_thumbnail_html', 'iwp_offloader_replace_content_urls', 10); // Menentukan prioritas secara eksplisit

/**
 * Filter tambahan untuk mengganti URL gambar di atribut HTML gambar
 * Ini melengkapi wp_get_attachment_url untuk memastikan semua atribut URL gambar diubah.
 * Prioritas lebih rendah dari WP.com CDN
 * @param array $attr Array atribut gambar.
 * @return array Atribut gambar yang dimodifikasi.
 */
function iwp_offloader_replace_image_attributes($attr)
{
    $options = get_option('iwp_offloader_settings');

    if (! isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes' || empty($options['r2_bucket_url'])) {
        return $attr;
    }

    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);

    if (isset($attr['src']) && strpos($attr['src'], $base_upload_url) === 0) {
        $relative_path = str_replace($base_upload_url, '', $attr['src']);
        $attr['src'] = $r2_prefixed_base_url . $relative_path;
    }

    return $attr;
}
add_filter('wp_get_attachment_image_attributes', 'iwp_offloader_replace_image_attributes', 10); // Tambahkan filter ini

/**
 * Fungsi untuk menguji koneksi ke Cloudflare R2.
 * Ini akan mencoba membuat S3Client dan mengambil daftar bucket.
 *
 * @param array $options Pengaturan plugin.
 * @return array Hasil tes (status dan pesan).
 */
function iwp_offloader_test_r2_connection($options)
{
    // Validasi pengaturan R2 minimum
    $required_settings = array('r2_endpoint', 'r2_bucket', 'r2_access_key', 'r2_secret_key');
    foreach ($required_settings as $setting) {
        if (empty($options[$setting])) {
            return array(
                'status'  => 'error',
                'message' => "Pengaturan '$setting' tidak lengkap. Silakan isi semua bidang yang diperlukan."
            );
        }
    }

    $s3_client_args = array(
        'version'     => 'latest',
        'region'      => sanitize_text_field($options['r2_region']),
        'endpoint'    => sanitize_url($options['r2_endpoint']),
        'credentials' => array(
            'key'    => sanitize_text_field($options['r2_access_key']),
            'secret' => sanitize_text_field($options['r2_secret_key']),
        ),
        'http'        => [
            'verify' => false // Set ke true di produksi jika ada masalah SSL
        ]
    );

    try {
        $s3Client = new S3Client($s3_client_args);

        // Coba untuk mendapatkan daftar objek di bucket yang ditentukan
        // Ini akan memverifikasi kredensial dan akses bucket.
        $bucket_name = sanitize_text_field($options['r2_bucket']);
        $s3Client->listObjectsV2([
            'Bucket'  => $bucket_name,
            'MaxKeys' => 1, // Kita hanya perlu tahu apakah kita bisa mengaksesnya
        ]);

        return array(
            'status'  => 'success',
            'message' => 'Koneksi ke Cloudflare R2 berhasil dan bucket dapat diakses!'
        );
    } catch (AwsException $e) {
        // Tangkap pengecualian AWS SDK
        $error_message = $e->getMessage();
        if (strpos($error_message, 'Forbidden') !== false || strpos($error_message, 'Access Denied') !== false) {
            $error_message = 'Akses Ditolak. Pastikan Access Key, Secret Key, dan nama Bucket sudah benar dan memiliki izin yang memadai.';
        } elseif (strpos($error_message, 'Endpoint') !== false) {
            $error_message = 'Endpoint tidak valid atau tidak dapat dijangkau. Pastikan URL Endpoint R2 sudah benar.';
        } elseif (strpos($error_message, 'NoSuchBucket') !== false) {
            $error_message = 'Bucket tidak ditemukan. Pastikan nama Bucket R2 sudah benar.';
        }
        error_log('IWP Offloader Test Connection Error: ' . $e->getMessage());
        return array(
            'status'  => 'error',
            'message' => 'Gagal terhubung ke Cloudflare R2: ' . $error_message
        );
    } catch (Exception $e) {
        // Tangkap pengecualian umum lainnya
        error_log('IWP Offloader Test Connection General Error: ' . $e->getMessage());
        return array(
            'status'  => 'error',
            'message' => 'Terjadi kesalahan tidak terduga: ' . $e->getMessage()
        );
    }
}

/**
 * Handler AJAX untuk migrasi media dari lokal ke R2 secara bertahap.
 */
function iwp_offloader_migrate_to_r2_callback()
{
    check_ajax_referer('iwp_offloader_migration_nonce', 'nonce');

    // Pastikan user memiliki hak akses
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Anda tidak memiliki izin yang memadai.');
    }

    // Ambil offset dan limit dari request
    $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;
    $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 10;
    $action_type = isset($_POST['action_type']) ? sanitize_text_field($_POST['action_type']) : 'copy';

    $options = get_option('iwp_offloader_settings');
    $uploads_dir = wp_get_upload_dir();
    $processed_count = 0;

    // Dapatkan semua ID attachment yang belum diupload ke R2 (berdasarkan URL lokal)
    $args = array(
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'posts_per_page' => $limit,
        'offset'         => $offset,
        'meta_query' => array(
            'relation' => 'OR',
            array(
                'key'     => '_iwp_offloaded', // Meta key untuk menandai file yang sudah di-offload
                'compare' => 'NOT EXISTS'
            ),
            array(
                'key'     => '_iwp_offloaded',
                'value'   => 'no',
                'compare' => '='
            ),
        ),
        'fields'         => 'ids',
    );

    $query = new WP_Query($args);
    $attachment_ids = $query->posts;
    $total_attachments = $query->found_posts;

    if (empty($attachment_ids)) {
        wp_send_json_success(array(
            'processed'  => $offset,
            'total'      => $total_attachments,
            'has_more'   => false,
            'message'    => 'Tidak ada lagi file untuk diproses.'
        ));
    }

    // Inisialisasi S3Client
    $s3_client_args = array(
        'version'     => 'latest',
        'region'      => sanitize_text_field($options['r2_region']),
        'endpoint'    => sanitize_url($options['r2_endpoint']),
        'credentials' => array(
            'key'    => sanitize_text_field($options['r2_access_key']),
            'secret' => sanitize_text_field($options['r2_secret_key']),
        ),
        'http'        => ['verify' => false]
    );
    $s3Client = new S3Client($s3_client_args);

    foreach ($attachment_ids as $attachment_id) {
        $file_path = get_attached_file($attachment_id);

        if ($file_path && file_exists($file_path)) {
            $relative_path = str_replace($uploads_dir['basedir'], '', $file_path);
            $relative_path = ltrim($relative_path, '/');

            $object_path = $relative_path;
            if (!empty($options['r2_upload_path_prefix'])) {
                $prefix = trim(sanitize_text_field($options['r2_upload_path_prefix']), '/');
                $object_path = $prefix . '/' . $object_path;
            }

            $mime_type = get_post_mime_type($attachment_id);
            $object_acl = sanitize_text_field($options['r2_object_acl']);

            $upload_params = array(
                'Bucket'      => sanitize_text_field($options['r2_bucket']),
                'Key'         => $object_path,
                'SourceFile'  => $file_path,
                'ACL'         => $object_acl,
                'ContentType' => $mime_type,
            );

            try {
                $result = $s3Client->putObject($upload_params);
                if (isset($result['ObjectURL'])) {
                    // Berhasil diunggah
                    update_post_meta($attachment_id, '_iwp_offloaded', 'yes');

                    // Hapus file lokal jika opsi "move" dipilih
                    if ($action_type === 'move') {
                        unlink($file_path);
                    }

                    $processed_count++;
                }
            } catch (AwsException $e) {
                // Log error tapi lanjutkan ke file berikutnya
                error_log("IWP Offloader Migration Error (Upload): " . $e->getMessage());
                // Tandai gagal
                update_post_meta($attachment_id, '_iwp_offloaded', 'no');
            }
        }
    }

    wp_send_json_success(array(
        'processed'  => $offset + $processed_count,
        'total'      => $total_attachments,
        'has_more'   => ($offset + $limit) < $total_attachments,
        'message'    => "Mengunggah {$processed_count} file ke R2."
    ));
}

/**
 * Handler AJAX untuk migrasi media dari R2 ke lokal secara bertahap.
 */
function iwp_offloader_migrate_from_r2_callback()
{
    check_ajax_referer('iwp_offloader_migration_nonce', 'nonce');

    // Pastikan user memiliki hak akses
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Anda tidak memiliki izin yang memadai.');
    }

    $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;
    $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 10;
    $action_type = isset($_POST['action_type']) ? sanitize_text_field($_POST['action_type']) : 'copy';

    $options = get_option('iwp_offloader_settings');
    $uploads_dir = wp_get_upload_dir();
    $processed_count = 0;

    // Dapatkan semua ID attachment yang sudah diupload ke R2
    $args = array(
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'posts_per_page' => $limit,
        'offset'         => $offset,
        'meta_key'       => '_iwp_offloaded',
        'meta_value'     => 'yes',
        'fields'         => 'ids',
    );

    $query = new WP_Query($args);
    $attachment_ids = $query->posts;
    $total_attachments = $query->found_posts;

    if (empty($attachment_ids)) {
        wp_send_json_success(array(
            'processed'  => $offset,
            'total'      => $total_attachments,
            'has_more'   => false,
            'message'    => 'Tidak ada lagi file untuk diproses.'
        ));
    }

    // Inisialisasi S3Client
    $s3_client_args = array(
        'version'     => 'latest',
        'region'      => sanitize_text_field($options['r2_region']),
        'endpoint'    => sanitize_url($options['r2_endpoint']),
        'credentials' => array(
            'key'    => sanitize_text_field($options['r2_access_key']),
            'secret' => sanitize_text_field($options['r2_secret_key']),
        ),
        'http'        => ['verify' => false]
    );
    $s3Client = new S3Client($s3_client_args);

    foreach ($attachment_ids as $attachment_id) {
        $file_path = get_attached_file($attachment_id);

        if ($file_path) {
            $relative_path = str_replace($uploads_dir['basedir'], '', $file_path);
            $relative_path = ltrim($relative_path, '/');

            $object_path = $relative_path;
            if (!empty($options['r2_upload_path_prefix'])) {
                $prefix = trim(sanitize_text_field($options['r2_upload_path_prefix']), '/');
                $object_path = $prefix . '/' . $object_path;
            }

            $local_file_path = $uploads_dir['basedir'] . $relative_path;
            // Pastikan folder lokal ada
            wp_mkdir_p(dirname($local_file_path));

            try {
                // Unduh file dari R2 ke lokal
                $s3Client->getObject([
                    'Bucket' => sanitize_text_field($options['r2_bucket']),
                    'Key'    => $object_path,
                    'SaveAs' => $local_file_path,
                ]);

                // Hapus metadata R2 setelah berhasil diunduh
                if (file_exists($local_file_path)) {
                    delete_post_meta($attachment_id, '_iwp_offloaded');

                    // Hapus file di R2 jika opsi "move" dipilih
                    if ($action_type === 'move') {
                        $s3Client->deleteObject([
                            'Bucket' => sanitize_text_field($options['r2_bucket']),
                            'Key'    => $object_path,
                        ]);
                    }

                    $processed_count++;
                }
            } catch (AwsException $e) {
                error_log("IWP Offloader Migration Error (Download): " . $e->getMessage());
                // Biarkan meta data tetap ada jika gagal
            }
        }
    }

    wp_send_json_success(array(
        'processed'  => $offset + $processed_count,
        'total'      => $total_attachments,
        'has_more'   => ($offset + $limit) < $total_attachments,
        'message'    => "Menyalin {$processed_count} file dari R2 ke lokal."
    ));
}

/**
 * Fungsi pembantu untuk mendapatkan ID attachment dari URL file
 *
 * @param string $url URL file
 * @return int|false ID attachment atau false jika tidak ditemukan.
 */
function iwp_offloader_get_attachment_id_from_url($url)
{
    global $wpdb;
    $attachment_id = false;

    // Periksa apakah URL sudah di R2 atau masih lokal
    $options = get_option('iwp_offloader_settings');
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);
    $is_r2_url = strpos($url, $r2_prefixed_base_url) === 0;

    // Ambil base url lokal
    $uploads_dir = wp_get_upload_dir();
    $local_base_url = trailingslashit($uploads_dir['baseurl']);

    if ($is_r2_url) {
        // Jika URL dari R2, ubah kembali ke URL lokal untuk pencarian
        $local_url_path = str_replace($r2_prefixed_base_url, $local_base_url, $url);
    } else {
        $local_url_path = $url;
    }

    $query = $wpdb->prepare(
        "SELECT ID FROM $wpdb->posts WHERE guid = %s",
        $local_url_path
    );

    $attachment_id = $wpdb->get_var($query);

    return $attachment_id ? intval($attachment_id) : false;
}
