<?php
// Pastikan file tidak diakses secara langsung
if (!defined('ABSPATH')) {
    exit;
}

// Memuat AWS SDK secara manual jika diperlukan
if (!class_exists('Aws\S3\S3Client') && file_exists(IWP_OFFLOADER_PATH . 'vendor/autoload.php')) {
    require_once IWP_OFFLOADER_PATH . 'vendor/autoload.php';
}

use Aws\S3\S3Client;
use Aws\S3\Exception\S3Exception;

/**
 * Fungsi untuk menguji koneksi Cloudflare R2.
 *
 * @param array $options Pengaturan koneksi R2.
 * @return array Hasil tes.
 */
function iwp_offloader_test_r2_connection($options)
{
    $required_settings = ['r2_endpoint', 'r2_bucket', 'r2_access_key', 'r2_secret_key'];
    foreach ($required_settings as $setting) {
        if (empty($options[$setting])) {
            return ['success' => false, 'message' => 'Silakan lengkapi semua kredensial R2.'];
        }
    }

    $s3_client_args = [
        'version'     => 'latest',
        'region'      => sanitize_text_field($options['r2_region']),
        'endpoint'    => sanitize_url($options['r2_endpoint']),
        'credentials' => [
            'key'    => sanitize_text_field($options['r2_access_key']),
            'secret' => sanitize_text_field($options['r2_secret_key']),
        ],
    ];

    try {
        $s3Client = new S3Client($s3_client_args);
        $result = $s3Client->listObjectsV2(['Bucket' => sanitize_text_field($options['r2_bucket']), 'MaxKeys' => 1]);
        return ['success' => true, 'message' => 'Koneksi ke R2 berhasil! 🎉'];
    } catch (\Aws\Exception\AwsException $e) {
        return ['success' => false, 'message' => 'Koneksi ke R2 gagal: ' . $e->getAwsErrorMessage()];
    } catch (\Exception $e) {
        return ['success' => false, 'message' => 'Terjadi kesalahan: ' . $e->getMessage()];
    }
}

/**
 * Mengunggah file ke Cloudflare R2.
 *
 * @param string $file_path Path file lokal.
 * @param string $object_key Path di R2.
 * @param array $options Pengaturan R2.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_upload_file($file_path, $object_key, $options)
{
    $s3_client_args = [
        'version'     => 'latest',
        'region'      => sanitize_text_field($options['r2_region']),
        'endpoint'    => sanitize_url($options['r2_endpoint']),
        'credentials' => [
            'key'    => sanitize_text_field($options['r2_access_key']),
            'secret' => sanitize_text_field($options['r2_secret_key']),
        ],
    ];

    try {
        $s3Client = new S3Client($s3_client_args);
        $s3Client->putObject([
            'Bucket'     => sanitize_text_field($options['r2_bucket']),
            'Key'        => $object_key,
            'SourceFile' => $file_path,
            'ACL'        => sanitize_text_field($options['r2_object_acl']),
        ]);
        return true;
    } catch (S3Exception $e) {
        // Log error untuk debugging
        error_log('IWP R2 Upload Error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Menghitung key objek di R2, termasuk prefix folder.
 *
 * @param string $relative_path Path relatif file.
 * @param string $prefix Prefix folder opsional.
 * @return string Key objek yang diformat.
 */
function iwp_offloader_get_object_key($relative_path, $prefix = '')
{
    $prefix = trim($prefix, '/');
    $relative_path = trim($relative_path, '/');

    if (!empty($prefix)) {
        return $prefix . '/' . $relative_path;
    }

    return $relative_path;
}

/**
 * Mendapatkan URL dasar bucket R2 dengan prefix folder opsional.
 *
 * @param array $options Pengaturan plugin.
 * @return string URL dasar bucket R2.
 */
function iwp_offloader_get_r2_prefixed_base_url($options)
{
    $base_url = isset($options['r2_bucket_url']) ? esc_url_raw($options['r2_bucket_url']) : '';
    $prefix = isset($options['r2_upload_path_prefix']) ? trim(sanitize_text_field($options['r2_upload_path_prefix']), '/') : '';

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
 * Mengganti URL lokal dengan URL R2.
 *
 * @param string $url URL asli.
 * @return string URL R2 yang dimodifikasi.
 */
function iwp_offloader_get_r2_url($url)
{
    $options = get_option('iwp_offloader_settings');
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);

    if (strpos($url, $base_upload_url) === 0) {
        $relative_path = str_replace($base_upload_url, '', $url);
        return $r2_prefixed_base_url . '/' . $relative_path;
    }

    return $url;
}


// --- Bagian Penggantian URL (Filter) ---

/**
 * Filter utama untuk mengganti URL attachment di frontend.
 *
 * @param string $url URL asli attachment.
 * @return string URL yang dimodifikasi.
 */
function iwp_offloader_replace_url_filter($url)
{
    $options = get_option('iwp_offloader_settings');
    $upload_to_r2 = isset($options['upload_to_r2']) && $options['upload_to_r2'] === 'yes';

    if (!$upload_to_r2 || empty($options['r2_bucket_url'])) {
        return $url;
    }

    // Mengganti URL lokal dengan URL R2 terlebih dahulu
    $r2_url = iwp_offloader_get_r2_url($url);

    // Sekarang, terapkan CDN handler jika diaktifkan
    return iwp_offloader_cdn_handler($r2_url);
}
add_filter('wp_get_attachment_url', 'iwp_offloader_replace_url_filter', 99);
add_filter('wp_get_attachment_thumb_url', 'iwp_offloader_replace_url_filter', 99);


// --- Bagian Migrasi ---

/**
 * Mengunggah satu file attachment ke R2 dan memperbarui metadata.
 *
 * @param int $attachment_id ID dari attachment.
 * @param string $migration_action 'copy' atau 'move'.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_process_attachment($attachment_id, $migration_action = 'copy')
{
    $options = get_option('iwp_offloader_settings');
    $upload_to_r2 = isset($options['upload_to_r2']) && $options['upload_to_r2'] === 'yes';

    // Pastikan offloading diaktifkan
    if (!$upload_to_r2) {
        return false;
    }

    $file_path = get_attached_file($attachment_id);

    // Cek apakah file sudah di-offload sebelumnya atau tidak ada
    $is_offloaded = get_post_meta($attachment_id, 'r2_offloaded', true);
    if ($is_offloaded || !file_exists($file_path)) {
        return false;
    }

    // Mendapatkan direktori upload
    $upload_dir = wp_get_upload_dir();
    $relative_path = str_replace($upload_dir['basedir'] . '/', '', $file_path);
    $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

    // Mulai proses offload
    $uploaded = iwp_offloader_upload_file($file_path, $object_key, $options);

    if ($uploaded) {
        // Hapus file lokal jika opsi 'move' dipilih
        if ($migration_action === 'move') {
            unlink($file_path);
        }

        // Perbarui metadata attachment untuk menunjukkan bahwa file telah di-offload
        update_post_meta($attachment_id, 'r2_offloaded', 'yes');

        return true;
    }

    return false;
}

/**
 * Fungsi untuk melakukan migrasi massal dari lokal ke R2.
 * @param string $migration_action 'copy' atau 'move'.
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_to_r2_logic($migration_action = 'copy')
{
    $processed_count = 0;
    $failed_count = 0;

    $query_args = [
        'post_type'      => 'attachment',
        'posts_per_page' => -1,
        'post_status'    => 'any',
        'fields'         => 'ids',
        'meta_query' => [
            'relation' => 'OR',
            [
                'key'     => 'r2_offloaded',
                'compare' => 'NOT EXISTS',
            ],
            [
                'key'     => 'r2_offloaded',
                'value'   => 'no',
            ],
        ],
    ];

    $attachments = get_posts($query_args);

    if (empty($attachments)) {
        return ['success' => true, 'message' => 'Tidak ada file media baru untuk dimigrasi ke R2.'];
    }

    foreach ($attachments as $attachment_id) {
        if (iwp_offloader_process_attachment($attachment_id, $migration_action)) {
            $processed_count++;
        } else {
            $failed_count++;
        }
    }

    return [
        'success' => true,
        'message' => "Migrasi selesai. Total file diproses: $processed_count. Gagal: $failed_count."
    ];
}

/**
 * Fungsi untuk melakukan migrasi massal dari R2 kembali ke lokal.
 * Untuk saat ini, fungsi ini adalah placeholder.
 * @param string $migration_action 'copy' atau 'move'.
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_from_r2_logic($migration_action = 'copy')
{
    return ['success' => true, 'message' => 'Fungsi migrasi dari R2 belum diimplementasikan.'];
}
