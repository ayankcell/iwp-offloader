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

// --- Bagian Utama Offload ke R2 & Migrasi ---

/**
 * Fungsi untuk mengunggah file ke Cloudflare R2.
 * @param string $file_path Lokasi file lokal.
 * @param string $object_key Path objek di R2.
 * @param array $options Pengaturan plugin.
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
        error_log('IWP R2 Upload Error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Mengunduh file dari Cloudflare R2 ke lokasi lokal.
 * @param string $object_key Path objek di R2.
 * @param string $local_path Lokasi penyimpanan file lokal.
 * @param array $options Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_download_file($object_key, $local_path, $options)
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
        $result = $s3Client->getObject([
            'Bucket' => sanitize_text_field($options['r2_bucket']),
            'Key'    => $object_key,
        ]);
        file_put_contents($local_path, $result['Body']);
        return true;
    } catch (S3Exception $e) {
        error_log('IWP R2 Download Error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Menghitung key objek di R2, termasuk prefix folder.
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
 * @param array $options Pengaturan plugin.
 * @return string URL dasar R2.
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
 * @param string $url URL lokal yang akan diganti.
 * @return string URL R2 yang sudah diformat.
 */
function iwp_offloader_get_r2_url($url)
{
    $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);
    $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);
    $uploads_dir = wp_get_upload_dir();
    $base_upload_url = trailingslashit($uploads_dir['baseurl']);

    if (strpos($url, $base_upload_url) === 0) {
        $relative_path = str_replace($base_upload_url, '', $url);
        return $r2_prefixed_base_url . '/' . $relative_path;
    }

    return $url;
}

/**
 * Menguji koneksi Cloudflare R2.
 * @param array $options Pengaturan koneksi.
 * @return array Hasil tes koneksi.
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
 * Mengunggah satu file attachment ke R2 dan memperbarui metadata.
 * @param int $attachment_id ID attachment.
 * @param string $migration_action Aksi migrasi (copy/move).
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_process_attachment($attachment_id, $migration_action = 'copy')
{
    $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);
    $file_path = get_attached_file($attachment_id);

    // Cek apakah file sudah di-offload atau file lokal tidak ada
    if (get_post_meta($attachment_id, 'r2_offloaded', true) || !file_exists($file_path)) {
        return false;
    }

    $upload_dir = wp_get_upload_dir();
    $relative_path = str_replace($upload_dir['basedir'] . '/', '', $file_path);
    $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

    $uploaded = iwp_offloader_upload_file($file_path, $object_key, $options);

    if ($uploaded) {
        if ($migration_action === 'move') {
            unlink($file_path);
        }
        update_post_meta($attachment_id, 'r2_offloaded', 'yes');
        return true;
    }
    return false;
}

/**
 * Fungsi untuk melakukan migrasi massal dari lokal ke R2 secara bertahap.
 * @param int $page Halaman saat ini.
 * @param int $limit Jumlah item per halaman.
 * @param string $migration_action Aksi migrasi (copy/move).
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_to_r2_logic($page, $limit, $migration_action = 'copy')
{
    $offset = ($page - 1) * $limit;
    $processed_count = 0;
    $failed_count = 0;

    $query_args = [
        'post_type'      => 'attachment',
        'posts_per_page' => $limit,
        'offset'         => $offset,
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

    $attachments_query = new WP_Query($query_args);
    $total_attachments = $attachments_query->found_posts;
    $attachments = $attachments_query->posts;

    if (empty($attachments)) {
        return [
            'total_files'   => $total_attachments,
            'processed_count' => $processed_count,
            'failed_count'    => $failed_count,
            'next_page'     => $page + 1,
            'total_pages'   => ceil($total_attachments / $limit),
            'message'       => 'Tidak ada file media baru untuk dimigrasi ke R2.',
        ];
    }

    foreach ($attachments as $attachment_id) {
        if (iwp_offloader_process_attachment($attachment_id, $migration_action)) {
            $processed_count++;
        } else {
            $failed_count++;
        }
    }

    return [
        'total_files'   => $total_attachments,
        'processed_count' => $processed_count,
        'failed_count'    => $failed_count,
        'next_page'     => $page + 1,
        'total_pages'   => ceil($total_attachments / $limit),
        'message'       => "Migrasi batch selesai. Berhasil: $processed_count, Gagal: $failed_count.",
    ];
}

/**
 * Fungsi untuk melakukan migrasi massal dari R2 kembali ke lokal.
 * @param int $page Halaman saat ini.
 * @param int $limit Jumlah item per halaman.
 * @param string $migration_action Aksi migrasi (copy/move).
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_from_r2_logic($page, $limit, $migration_action = 'copy')
{
    $offset = ($page - 1) * $limit;
    $processed_count = 0;
    $failed_count = 0;

    $query_args = [
        'post_type'      => 'attachment',
        'posts_per_page' => $limit,
        'offset'         => $offset,
        'post_status'    => 'any',
        'fields'         => 'ids',
        'meta_query' => [
            [
                'key'     => 'r2_offloaded',
                'value'   => 'yes',
            ],
        ],
    ];

    $attachments_query = new WP_Query($query_args);
    $total_attachments = $attachments_query->found_posts;
    $attachments = $attachments_query->posts;

    if (empty($attachments)) {
        return [
            'total_files'   => $total_attachments,
            'processed_count' => $processed_count,
            'failed_count'    => $failed_count,
            'next_page'     => $page + 1,
            'total_pages'   => ceil($total_attachments / $limit),
            'message'       => 'Tidak ada file media yang perlu dimigrasi dari R2.',
        ];
    }

    foreach ($attachments as $attachment_id) {
        $file_path = get_attached_file($attachment_id);
        $metadata = wp_get_attachment_metadata($attachment_id);
        $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);

        // Dapatkan object key dari URL R2 atau metadata
        $uploads_dir = wp_get_upload_dir();
        $relative_path = str_replace($uploads_dir['basedir'] . '/', '', $file_path);
        $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

        // Pastikan direktori lokal ada
        $local_dir = dirname($file_path);
        if (!is_dir($local_dir)) {
            wp_mkdir_p($local_dir);
        }

        // Unduh file dari R2
        $downloaded = iwp_offloader_download_file($object_key, $file_path, $options);

        if ($downloaded) {
            // Hapus file dari R2 jika aksi migrasi adalah 'move'
            if ($migration_action === 'move') {
                try {
                    $s3Client = new S3Client([
                        'version'     => 'latest',
                        'region'      => sanitize_text_field($options['r2_region']),
                        'endpoint'    => sanitize_url($options['r2_endpoint']),
                        'credentials' => [
                            'key'    => sanitize_text_field($options['r2_access_key']),
                            'secret' => sanitize_text_field($options['r2_secret_key']),
                        ],
                    ]);
                    $s3Client->deleteObject([
                        'Bucket' => sanitize_text_field($options['r2_bucket']),
                        'Key'    => $object_key,
                    ]);
                } catch (\Exception $e) {
                    error_log('IWP R2 Deletion Error: ' . $e->getMessage());
                    // Lanjutkan meskipun gagal hapus
                }
            }
            update_post_meta($attachment_id, 'r2_offloaded', 'no');
            $processed_count++;
        } else {
            $failed_count++;
        }
    }

    return [
        'total_files'   => $total_attachments,
        'processed_count' => $processed_count,
        'failed_count'    => $failed_count,
        'next_page'     => $page + 1,
        'total_pages'   => ceil($total_attachments / $limit),
        'message'       => "Migrasi batch selesai. Berhasil: $processed_count, Gagal: $failed_count.",
    ];
}
