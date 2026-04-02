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
 * Fungsi untuk mengintervensi proses unggahan media dan mengunggah langsung ke R2.
 *
 * @param array $file Array data file dari wp_handle_upload.
 * @return array Array data file yang sudah diubah.
 */
function iwp_offloader_handle_upload($file)
{
    $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);

    // Cek apakah fitur offload diaktifkan
    if (!isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes') {
        return $file;
    }

    // FIX #1: Skip jika ini adalah proses instalasi/upgrade plugin atau theme.
    // WordPress menggunakan filter yang sama untuk semua jenis upload,
    // termasuk installer plugin/theme. Kita harus mengecualikannya agar
    // installer tidak gagal karena file ZIP dihapus dari lokal.
    $upload_action = isset($_REQUEST['action']) ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : '';
    $non_media_actions = [
        'install-plugin',
        'upgrade-plugin',
        'upload-plugin',
        'install-theme',
        'upgrade-theme',
        'upload-theme',
    ];
    if (in_array($upload_action, $non_media_actions, true)) {
        return $file;
    }

    // FIX #2 & #3: Hanya proses tipe file media yang didukung.
    // Fungsi ini sudah ada tapi sebelumnya tidak pernah dipanggil.
    if (!iwp_offloader_should_upload_file($file)) {
        return $file;
    }

    $upload_dir = wp_get_upload_dir();
    $relative_path = substr($file['file'], strlen($upload_dir['basedir']) + 1);
    $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

    // Unggah file utama ke R2
    $uploaded = iwp_offloader_upload_file($file['file'], $object_key, $options);

    if (!$uploaded) {
        error_log('IWP R2 Upload Error: Gagal mengunggah file utama ke R2.');
        return $file;
    }

    // Ubah URL di array unggahan agar WordPress tahu bahwa file ada di R2
    $r2_bucket_url = iwp_offloader_get_r2_prefixed_base_url($options);
    $r2_url = rtrim($r2_bucket_url, '/') . '/' . ltrim($object_key, '/');

    $file['url'] = $r2_url;

    // Hapus file lokal setelah berhasil diunggah ke R2
    if (file_exists($file['file'])) {
        unlink($file['file']);
    }

    // Set filter untuk mencegah pembuatan varian ukuran gambar di lokal
    add_filter('intermediate_image_sizes_advanced', 'iwp_offloader_remove_image_sizes');

    return $file;
}

/**
 * Fungsi untuk menghapus semua varian ukuran gambar.
 * Ini mencegah WordPress membuat ukuran gambar yang lebih kecil saat unggahan.
 *
 * @param array $sizes Array dari ukuran gambar.
 * @return array Array kosong.
 */
function iwp_offloader_remove_image_sizes($sizes)
{
    return array();
}

/**
 * Fungsi untuk menghapus file dari R2 saat lampiran dihapus dari Media Library.
 *
 * @param int $attachment_id ID dari lampiran.
 */
function iwp_offloader_delete_attachment_from_r2($attachment_id)
{
    $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);

    if (!isset($options['upload_to_r2']) || $options['upload_to_r2'] !== 'yes') {
        return;
    }

    $file_path = get_attached_file($attachment_id, true);
    if (!$file_path) {
        return;
    }

    $uploads_dir = wp_get_upload_dir();
    $relative_path = str_replace($uploads_dir['basedir'] . '/', '', $file_path);
    $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

    // Hapus file utama dari R2
    iwp_offloader_delete_file_from_r2($object_key, $options);

    // Hapus juga varian gambar yang mungkin ada di R2
    $metadata = wp_get_attachment_metadata($attachment_id);
    if (isset($metadata['sizes'])) {
        foreach ($metadata['sizes'] as $size_data) {
            $relative_size_path = dirname($relative_path) . '/' . $size_data['file'];
            $object_size_key = iwp_offloader_get_object_key($relative_size_path, $options['r2_upload_path_prefix']);
            iwp_offloader_delete_file_from_r2($object_size_key, $options);
        }
    }
}

/**
 * Fungsi pembantu untuk menghapus objek dari R2.
 *
 * @param string $object_key Kunci objek yang akan dihapus di R2.
 * @param array $options Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_delete_file_from_r2($object_key, $options)
{
    if (!class_exists('Aws\S3\S3Client')) {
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
        $s3Client->deleteObject([
            'Bucket' => sanitize_text_field($options['r2_bucket']),
            'Key'    => $object_key,
        ]);
        error_log('IWP R2 Deletion Success: ' . $object_key);
        return true;
    } catch (S3Exception $e) {
        error_log('IWP R2 Deletion Error: ' . $e->getMessage() . ' - Key: ' . $object_key);
        return false;
    }
}

/**
 * Fungsi pembantu untuk menentukan apakah file harus diunggah ke R2 berdasarkan filternya.
 * Fungsi ini mengabaikan file yang bukan gambar (untuk saat ini).
 *
 * @param array $file
 * @return bool
 */
function iwp_offloader_should_upload_file($file)
{
    // FIX #3 (lanjutan): Diperluas untuk mencakup semua tipe media umum,
    // bukan hanya gambar. File ZIP dan skrip tetap dikecualikan.
    $allowed_types = [
        // Gambar
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/svg+xml',
        'image/avif',
        // Dokumen
        'application/pdf',
        // Video
        'video/mp4',
        'video/webm',
        'video/ogg',
        'video/quicktime',
        // Audio
        'audio/mpeg',
        'audio/ogg',
        'audio/wav',
        'audio/mp4',
        'audio/webm',
    ];
    return isset($file['type']) && in_array($file['type'], $allowed_types, true);
}

/**
 * Unggah file ke R2.
 *
 * @param string $file_path Jalur file lokal.
 * @param string $object_key Kunci objek di R2.
 * @param array $options Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_upload_file($file_path, $object_key, $options)
{
    if (!class_exists('Aws\S3\S3Client') || !file_exists($file_path)) {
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
        $s3Client->putObject([
            'Bucket'     => sanitize_text_field($options['r2_bucket']),
            'Key'        => $object_key,
            'SourceFile' => $file_path,
            'ACL'        => sanitize_text_field($options['r2_object_acl']),
        ]);
        // FIX #4: Cloudflare R2 tidak mengembalikan 'ObjectURL' dalam response
        // putObject (berbeda dengan AWS S3 public bucket). Jika tidak ada exception
        // yang dilempar, berarti upload berhasil.
        return true;
    } catch (S3Exception $e) {
        error_log('IWP R2 Upload Error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Fungsi untuk memigrasi file media lokal ke R2.
 *
 * @param int $page Halaman migrasi.
 * @param int $limit Batas file per halaman.
 * @param string $migration_action Aksi migrasi (contoh: 'copy' atau 'move').
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_to_r2_logic($page = 1, $limit = 10, $migration_action = 'copy')
{
    $offset = ($page - 1) * $limit;
    $media_args = array(
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'posts_per_page' => $limit,
        'offset'         => $offset,
        'meta_query'     => array(
            'relation' => 'AND',
            array(
                'key'     => '_wp_attached_file',
                'compare' => 'EXISTS',
            ),
            array(
                'key'     => 'iwp_offloaded_to_r2',
                'compare' => 'NOT EXISTS',
            ),
        ),
    );

    $media_query = new WP_Query($media_args);
    $migrated_count = 0;
    $errors = [];

    if ($media_query->have_posts()) {
        $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);

        while ($media_query->have_posts()) {
            $media_query->the_post();
            $attachment_id = get_the_ID();
            $file_path = get_attached_file($attachment_id);
            $uploads_dir = wp_get_upload_dir();
            $relative_path = str_replace($uploads_dir['basedir'] . '/', '', $file_path);
            $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

            $uploaded = iwp_offloader_upload_file($file_path, $object_key, $options);

            if ($uploaded) {
                // FIX #5: Simpan relative path (bukan URL penuh) di _wp_attached_file.
                // WordPress mengharapkan nilai ini berupa path relatif dari folder uploads,
                // contoh: '2024/01/foto.jpg', bukan 'https://r2.example.com/2024/01/foto.jpg'.
                update_post_meta($attachment_id, '_wp_attached_file', $relative_path);
                update_post_meta($attachment_id, 'iwp_offloaded_to_r2', '1');

                // Hapus file lokal jika migrasi 'move'
                if ($migration_action === 'move' && file_exists($file_path)) {
                    unlink($file_path);
                }

                $migrated_count++;
            } else {
                $errors[] = 'Gagal memigrasi file: ' . basename($file_path);
            }
        }
    }

    wp_reset_postdata();

    return [
        'total'          => $media_query->found_posts,
        'migrated_count' => $migrated_count,
        'errors'         => $errors,
        'has_more'       => ($offset + $limit) < $media_query->found_posts,
    ];
}

/**
 * Fungsi untuk memigrasi file media dari R2 kembali ke lokal.
 *
 * @param int $page Halaman migrasi.
 * @param int $limit Batas file per halaman.
 * @param string $migration_action Aksi migrasi (contoh: 'copy' atau 'move').
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_from_r2_logic($page = 1, $limit = 10, $migration_action = 'copy')
{
    $offset = ($page - 1) * $limit;
    $media_args = array(
        'post_type'      => 'attachment',
        'post_status'    => 'inherit',
        'posts_per_page' => $limit,
        'offset'         => $offset,
        'meta_query'     => array(
            array(
                'key'     => 'iwp_offloaded_to_r2',
                // FIX #7: Nilai yang disimpan adalah '1' (bukan string 'true').
                // WordPress menyimpan boolean true sebagai '1' di database.
                'value'   => '1',
                'compare' => '=',
            ),
        ),
    );

    $media_query = new WP_Query($media_args);
    $migrated_count = 0;
    $errors = [];

    if ($media_query->have_posts()) {
        $options = get_option(IWP_OFFLOADER_SETTINGS_KEY);
        $r2_prefixed_base_url = iwp_offloader_get_r2_prefixed_base_url($options);
        $uploads_dir = wp_get_upload_dir();

        while ($media_query->have_posts()) {
            $media_query->the_post();
            $attachment_id = get_the_ID();
            // _wp_attached_file menyimpan relative path dari folder uploads (contoh: '2024/01/foto.jpg')
            $relative_path = get_post_meta($attachment_id, '_wp_attached_file', true);
            $local_path = $uploads_dir['basedir'] . '/' . $relative_path;

            // Pastikan direktori lokal ada
            wp_mkdir_p(dirname($local_path));

            // FIX #8: Object key di R2 mungkin menggunakan prefix. Gunakan fungsi
            // get_object_key() agar konsisten dengan cara file diupload.
            $object_key = iwp_offloader_get_object_key($relative_path, $options['r2_upload_path_prefix']);

            // Unduh file dari R2 menggunakan object key yang benar (dengan prefix jika ada)
            $downloaded = iwp_offloader_download_file($object_key, $local_path, $options);

            if ($downloaded) {
                // FIX #6: Simpan relative path (bukan absolute path) di _wp_attached_file.
                // WordPress mengharapkan nilai ini berupa path relatif dari folder uploads,
                // contoh: '2024/01/foto.jpg', bukan '/var/www/html/wp-content/uploads/2024/01/foto.jpg'.
                $relative_file = str_replace(trailingslashit($uploads_dir['basedir']), '', $local_path);
                update_post_meta($attachment_id, '_wp_attached_file', $relative_file);
                delete_post_meta($attachment_id, 'iwp_offloaded_to_r2');

                // Hapus file dari R2 jika migrasi 'move'
                if ($migration_action === 'move') {
                    iwp_offloader_delete_file_from_r2($relative_path, $options);
                }

                $migrated_count++;
            } else {
                $errors[] = 'Gagal memigrasi file: ' . basename($r2_url);
            }
        }
    }

    wp_reset_postdata();

    return [
        'total'          => $media_query->found_posts,
        'migrated_count' => $migrated_count,
        'errors'         => $errors,
        'has_more'       => ($offset + $limit) < $media_query->found_posts,
    ];
}

/**
 * Fungsi pembantu untuk mengunduh file dari R2.
 *
 * @param string $object_key Kunci objek di R2.
 * @param string $file_path Jalur file lokal untuk menyimpan hasil unduhan.
 * @param array $options Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_download_file($object_key, $file_path, $options)
{
    if (!class_exists('Aws\S3\S3Client')) {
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
        $s3Client->getObject([
            'Bucket' => sanitize_text_field($options['r2_bucket']),
            'Key'    => $object_key,
            'SaveAs' => $file_path,
        ]);
        return true;
    } catch (S3Exception $e) {
        error_log('IWP R2 Download Error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Fungsi pembantu untuk mendapatkan kunci objek yang benar.
 *
 * @param string $file_path Jalur file.
 * @param string $prefix Prefix unggahan opsional.
 * @return string
 */
function iwp_offloader_get_object_key($file_path, $prefix)
{
    $uploads_dir = wp_get_upload_dir();
    $relative_path = str_replace(trailingslashit($uploads_dir['basedir']), '', $file_path);
    $relative_path = ltrim($relative_path, '/');

    if (!empty($prefix)) {
        return rtrim($prefix, '/') . '/' . $relative_path;
    }

    return $relative_path;
}

/**
 * Fungsi untuk menguji koneksi R2.
 *
 * @param array $options Pengaturan plugin.
 * @return array Hasil tes.
 */
function iwp_offloader_test_r2_connection($options)
{
    if (!class_exists('Aws\S3\S3Client')) {
        return ['success' => false, 'message' => 'AWS SDK tidak ditemukan.'];
    }

    // Validasi input
    if (empty($options['r2_endpoint']) || empty($options['r2_bucket']) || empty($options['r2_access_key']) || empty($options['r2_secret_key'])) {
        return ['success' => false, 'message' => 'Semua bidang R2 harus diisi.'];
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
        // Cek apakah bucket ada dan bisa diakses dengan mencoba membuat file tes.
        $test_key = 'iwp-test-connection-' . time() . '.txt';
        $s3Client->putObject([
            'Bucket' => sanitize_text_field($options['r2_bucket']),
            'Key'    => $test_key,
            'Body'   => 'IWP connection test file',
        ]);
        // Jika berhasil, hapus file tes.
        $s3Client->deleteObject([
            'Bucket' => sanitize_text_field($options['r2_bucket']),
            'Key'    => $test_key,
        ]);

        return ['success' => true, 'message' => 'Koneksi ke R2 berhasil!'];
    } catch (S3Exception $e) {
        return ['success' => false, 'message' => 'Koneksi ke R2 gagal: ' . $e->getMessage()];
    } catch (Exception $e) {
        return ['success' => false, 'message' => 'Terjadi kesalahan: ' . $e->getMessage()];
    }
}
