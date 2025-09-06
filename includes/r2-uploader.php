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
 * Fungsi untuk menentukan apakah file harus diupload ke R2.
 */
function iwp_offloader_should_upload_file($file_path)
{
    if (empty($file_path) || !is_string($file_path)) {
        return false;
    }

    $upload_dir = wp_get_upload_dir();
    $base_upload_dir = $upload_dir['basedir'];

    if (strpos($file_path, $base_upload_dir) === false) {
        return false;
    }

    $relative_path = str_replace($base_upload_dir . '/', '', $file_path);

    // Skip generated thumbnails dan scaled images
    if (preg_match('/-\d+x\d+\.(jpg|jpeg|png|gif|webp)$/i', $relative_path) || preg_match('/-scaled\.(jpg|jpeg|png|gif|webp)$/i', $relative_path)) {
        return false;
    }

    return true;
}

/**
 * Fungsi untuk mengunggah file ke Cloudflare R2.
 */
function iwp_offloader_upload_file($file_path, $object_key, $options)
{
    if (!file_exists($file_path)) {
        error_log('IWP R2 Upload Error: File tidak ditemukan - ' . $file_path);
        return false;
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

        // Cek apakah file sudah ada di R2
        try {
            $s3Client->headObject([
                'Bucket' => sanitize_text_field($options['r2_bucket']),
                'Key'    => $object_key,
            ]);
            error_log('IWP R2 Upload: File sudah ada di R2 - ' . $object_key);
            return true;
        } catch (S3Exception $e) {
            // File belum ada, lanjutkan upload
        }

        $s3Client->putObject([
            'Bucket'     => sanitize_text_field($options['r2_bucket']),
            'Key'        => $object_key,
            'SourceFile' => $file_path,
            'ACL'        => sanitize_text_field($options['r2_object_acl']),
        ]);

        error_log('IWP R2 Upload Success: ' . $object_key);
        return true;
    } catch (S3Exception $e) {
        error_log('IWP R2 Upload Error: ' . $e->getMessage() . ' - File: ' . $file_path);
        return false;
    }
}

/**
 * Mengunduh file dari Cloudflare R2 ke lokasi lokal.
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

        $local_dir = dirname($local_path);
        if (!is_dir($local_dir)) {
            wp_mkdir_p($local_dir);
        }

        file_put_contents($local_path, $result['Body']);
        error_log('IWP R2 Download Success: ' . $object_key);
        return true;
    } catch (S3Exception $e) {
        error_log('IWP R2 Download Error: ' . $e->getMessage() . ' - Key: ' . $object_key);
        return false;
    }
}

/**
 * Menghitung key objek di R2, termasuk prefix folder.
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
 * Menguji koneksi Cloudflare R2.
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
        $s3Client->listObjectsV2(['Bucket' => sanitize_text_field($options['r2_bucket']), 'MaxKeys' => 1]);
        return ['success' => true, 'message' => 'Koneksi ke R2 berhasil! 🎉'];
    } catch (\Aws\Exception\AwsException $e) {
        return ['success' => false, 'message' => 'Koneksi ke R2 gagal: ' . $e->getAwsErrorMessage()];
    } catch (\Exception $e) {
        return ['success' => false, 'message' => 'Terjadi kesalahan: ' . $e->getMessage()];
    }
}

/**
 * Mengunggah satu file attachment ke R2 dan memperbarui metadata.
 */
function iwp_offloader_process_attachment($attachment_id, $migration_action = 'copy')
{
    $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);
    $file_path = get_attached_file($attachment_id);

    if (get_post_meta($attachment_id, 'r2_offloaded', true) === 'yes' || !file_exists($file_path)) {
        return false;
    }

    if (!iwp_offloader_should_upload_file($file_path)) {
        return false;
    }

    $upload_dir = wp_get_upload_dir();
    $relative_path = str_replace($upload_dir['basedir'] . '/', '', $file_path);
    $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

    $uploaded = iwp_offloader_upload_file($file_path, $object_key, $options);

    if ($uploaded) {
        if ($migration_action === 'move') {
            if (is_file($file_path)) {
                unlink($file_path);
            }
        }
        update_post_meta($attachment_id, 'r2_offloaded', 'yes');
        error_log('IWP R2: Attachment processed successfully - ID: ' . $attachment_id);
        return true;
    }

    error_log('IWP R2: Attachment processing failed - ID: ' . $attachment_id);
    return false;
}

/**
 * Fungsi untuk melakukan migrasi massal dari lokal ke R2 secara bertahap.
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
        'post_status'    => 'inherit',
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
                'compare' => '=',
            ],
        ],
    ];

    $attachments_query = new WP_Query($query_args);
    $total_attachments = $attachments_query->found_posts;
    $attachments = $attachments_query->posts;

    if (empty($attachments)) {
        return [
            'total_files'      => $total_attachments,
            'processed_count'  => $processed_count,
            'failed_count'     => $failed_count,
            'next_page'        => 0,
            'total_pages'      => ceil($total_attachments / $limit),
            'message'          => 'Tidak ada file media baru untuk dimigrasi ke R2.',
        ];
    }

    foreach ($attachments as $attachment_id) {
        if (iwp_offloader_process_attachment($attachment_id, $migration_action)) {
            $processed_count++;
        } else {
            $failed_count++;
        }
    }

    $next_page = $page + 1;
    $total_pages = ceil($total_attachments / $limit);

    if ($next_page > $total_pages || $total_attachments == 0) {
        $next_page = 0;
    }

    return [
        'total_files'      => $total_attachments,
        'processed_count'  => $processed_count,
        'failed_count'     => $failed_count,
        'next_page'        => $next_page,
        'total_pages'      => $total_pages,
        'message'          => "Migrasi batch selesai. Berhasil: $processed_count, Gagal: $failed_count.",
    ];
}

/**
 * Fungsi untuk melakukan migrasi massal dari R2 kembali ke lokal.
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
        'post_status'    => 'inherit',
        'fields'         => 'ids',
        'meta_query' => [
            [
                'key'     => 'r2_offloaded',
                'value'   => 'yes',
                'compare' => '=',
            ],
        ],
    ];

    $attachments_query = new WP_Query($query_args);
    $total_attachments = $attachments_query->found_posts;
    $attachments = $attachments_query->posts;

    if (empty($attachments)) {
        return [
            'total_files'      => $total_attachments,
            'processed_count'  => $processed_count,
            'failed_count'     => $failed_count,
            'next_page'        => 0,
            'total_pages'      => ceil($total_attachments / $limit),
            'message'          => 'Tidak ada file media yang perlu dimigrasi dari R2.',
        ];
    }

    $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);

    foreach ($attachments as $attachment_id) {
        $file_path = get_attached_file($attachment_id);

        if (file_exists($file_path)) {
            update_post_meta($attachment_id, 'r2_offloaded', 'no');
            $processed_count++;
            continue;
        }

        $uploads_dir = wp_get_upload_dir();
        $relative_path = str_replace($uploads_dir['basedir'] . '/', '', $file_path);
        $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

        $downloaded = iwp_offloader_download_file($object_key, $file_path, $options);

        if ($downloaded) {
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
                }
            }
            update_post_meta($attachment_id, 'r2_offloaded', 'no');
            $processed_count++;
        } else {
            $failed_count++;
        }
    }

    $next_page = $page + 1;
    $total_pages = ceil($total_attachments / $limit);

    if ($next_page > $total_pages || $total_attachments == 0) {
        $next_page = 0;
    }

    return [
        'total_files'      => $total_attachments,
        'processed_count'  => $processed_count,
        'failed_count'     => $failed_count,
        'next_page'        => $next_page,
        'total_pages'      => $total_pages,
        'message'          => "Migrasi batch selesai. Berhasil: $processed_count, Gagal: $failed_count.",
    ];
}
