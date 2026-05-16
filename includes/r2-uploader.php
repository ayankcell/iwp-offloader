<?php
/**
 * IWP R2 Uploader
 *
 * Menangani upload, download, dan pengelolaan file media di S3-compatible storage
 * (Cloudflare R2, MinIO, Backblaze B2, DigitalOcean Spaces, AWS S3, dll.)
 * menggunakan IWP_S3_Client (tanpa dependensi vendor/AWS SDK).
 *
 * @package IWP_Offloader
 */

// Pastikan file tidak diakses secara langsung
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Muat custom S3 client
if ( ! class_exists( 'IWP_S3_Client' ) ) {
	require_once IWP_OFFLOADER_PATH . 'includes/class-iwp-s3-client.php';
}

/**
 * Fungsi pembantu untuk membuat instance IWP_S3_Client dari options plugin.
 *
 * @param array $options Pengaturan plugin.
 * @return IWP_S3_Client
 */
function iwp_offloader_get_s3_client( $options ) {
	return new IWP_S3_Client(
		sanitize_url( $options['r2_endpoint'] ),
		sanitize_text_field( $options['r2_region'] ),
		sanitize_text_field( $options['r2_access_key'] ),
		sanitize_text_field( $options['r2_secret_key'] )
	);
}

/**
 * Fungsi untuk mengintervensi proses unggahan media dan mengunggah langsung ke R2.
 *
 * @param array $file Array data file dari wp_handle_upload.
 * @return array Array data file yang sudah diubah.
 */
function iwp_offloader_handle_upload( $file ) {
	$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

	// Cek apakah fitur offload diaktifkan
	if ( ! isset( $options['upload_to_r2'] ) || $options['upload_to_r2'] !== 'yes' ) {
		return $file;
	}

	// Skip jika ini adalah proses instalasi/upgrade plugin atau theme.
	// WordPress menggunakan filter yang sama untuk semua jenis upload,
	// termasuk installer plugin/theme. Kita harus mengecualikannya agar
	// installer tidak gagal karena file ZIP dihapus dari lokal.
	$upload_action    = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$non_media_actions = array(
		'install-plugin',
		'upgrade-plugin',
		'upload-plugin',
		'install-theme',
		'upgrade-theme',
		'upload-theme',
	);
	if ( in_array( $upload_action, $non_media_actions, true ) ) {
		return $file;
	}

	// Hanya proses tipe file media yang didukung.
	if ( ! iwp_offloader_should_upload_file( $file ) ) {
		return $file;
	}

	$upload_dir    = wp_get_upload_dir();
	$relative_path = substr( $file['file'], strlen( $upload_dir['basedir'] ) + 1 );
	$object_key    = iwp_offloader_get_object_key( $relative_path, $options['r2_upload_path_prefix'] );

	// Unggah file utama ke R2
	$uploaded = iwp_offloader_upload_file( $file['file'], $object_key, $options );

	if ( ! $uploaded ) {
		error_log( 'IWP R2 Upload Error: Gagal mengunggah file utama ke R2.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return $file;
	}

	// Ubah URL di array unggahan agar WordPress tahu bahwa file ada di R2
	$r2_bucket_url = iwp_offloader_get_r2_prefixed_base_url( $options );
	$r2_url        = rtrim( $r2_bucket_url, '/' ) . '/' . ltrim( $object_key, '/' );

	$file['url'] = $r2_url;

	// Hapus file lokal setelah berhasil diunggah ke R2
	if ( file_exists( $file['file'] ) ) {
		unlink( $file['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}

	// Set filter untuk mencegah pembuatan varian ukuran gambar di lokal
	add_filter( 'intermediate_image_sizes_advanced', 'iwp_offloader_remove_image_sizes' );

	return $file;
}

/**
 * Fungsi untuk menghapus semua varian ukuran gambar.
 * Ini mencegah WordPress membuat ukuran gambar yang lebih kecil saat unggahan.
 *
 * @param array $sizes Array dari ukuran gambar.
 * @return array Array kosong.
 */
function iwp_offloader_remove_image_sizes( $sizes ) {
	return array();
}

/**
 * Fungsi untuk menghapus file dari R2 saat lampiran dihapus dari Media Library.
 *
 * @param int $attachment_id ID dari lampiran.
 */
function iwp_offloader_delete_attachment_from_r2( $attachment_id ) {
	$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

	if ( ! isset( $options['upload_to_r2'] ) || $options['upload_to_r2'] !== 'yes' ) {
		return;
	}

	$file_path = get_attached_file( $attachment_id, true );
	if ( ! $file_path ) {
		return;
	}

	$uploads_dir   = wp_get_upload_dir();
	$relative_path = str_replace( $uploads_dir['basedir'] . '/', '', $file_path );
	$object_key    = iwp_offloader_get_object_key( $relative_path, $options['r2_upload_path_prefix'] );

	// Hapus file utama dari R2
	iwp_offloader_delete_file_from_r2( $object_key, $options );

	// Hapus juga varian gambar yang mungkin ada di R2
	$metadata = wp_get_attachment_metadata( $attachment_id );
	if ( isset( $metadata['sizes'] ) ) {
		foreach ( $metadata['sizes'] as $size_data ) {
			$relative_size_path = dirname( $relative_path ) . '/' . $size_data['file'];
			$object_size_key    = iwp_offloader_get_object_key( $relative_size_path, $options['r2_upload_path_prefix'] );
			iwp_offloader_delete_file_from_r2( $object_size_key, $options );
		}
	}
}

/**
 * Fungsi pembantu untuk menghapus objek dari R2.
 *
 * @param string $object_key Kunci objek yang akan dihapus di R2.
 * @param array  $options    Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_delete_file_from_r2( $object_key, $options ) {
	try {
		$s3 = iwp_offloader_get_s3_client( $options );
		$s3->delete_object( array(
			'Bucket' => sanitize_text_field( $options['r2_bucket'] ),
			'Key'    => $object_key,
		) );
		error_log( 'IWP R2 Deletion Success: ' . $object_key ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return true;
	} catch ( IWP_S3_Exception $e ) {
		error_log( 'IWP R2 Deletion Error: ' . $e->getMessage() . ' - Key: ' . $object_key ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return false;
	}
}

/**
 * Fungsi pembantu untuk menentukan apakah file harus diunggah ke R2 berdasarkan filternya.
 *
 * @param array $file Array data file.
 * @return bool
 */
function iwp_offloader_should_upload_file( $file ) {
	$allowed_types = array(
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
	);
	return isset( $file['type'] ) && in_array( $file['type'], $allowed_types, true );
}

/**
 * Unggah file ke R2.
 *
 * @param string $file_path  Jalur file lokal.
 * @param string $object_key Kunci objek di R2.
 * @param array  $options    Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_upload_file( $file_path, $object_key, $options ) {
	if ( ! file_exists( $file_path ) ) {
		return false;
	}

	$args = array(
		'Bucket'     => sanitize_text_field( $options['r2_bucket'] ),
		'Key'        => $object_key,
		'SourceFile' => $file_path,
	);

	// Tambahkan ACL hanya jika bukan kosong (R2 tidak support semua ACL)
	$acl = sanitize_text_field( $options['r2_object_acl'] );
	if ( ! empty( $acl ) && 'none' !== $acl ) {
		$args['ACL'] = $acl;
	}

	try {
		$s3 = iwp_offloader_get_s3_client( $options );
		$s3->put_object( $args );
		// Jika tidak ada exception, upload berhasil
		return true;
	} catch ( IWP_S3_Exception $e ) {
		error_log( 'IWP R2 Upload Error: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return false;
	}
}

/**
 * Fungsi untuk memigrasi file media lokal ke R2.
 *
 * @param int    $page             Halaman migrasi.
 * @param int    $limit            Batas file per halaman.
 * @param string $migration_action Aksi migrasi ('copy' atau 'move').
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_to_r2_logic( $page = 1, $limit = 10, $migration_action = 'copy' ) {
	$offset     = ( $page - 1 ) * $limit;
	$media_args = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => $limit,
		'offset'         => $offset,
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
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

	$media_query    = new WP_Query( $media_args );
	$migrated_count = 0;
	$errors         = array();

	if ( $media_query->have_posts() ) {
		$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

		while ( $media_query->have_posts() ) {
			$media_query->the_post();
			$attachment_id = get_the_ID();
			$file_path     = get_attached_file( $attachment_id );
			$uploads_dir   = wp_get_upload_dir();
			$relative_path = str_replace( $uploads_dir['basedir'] . '/', '', $file_path );
			$object_key    = iwp_offloader_get_object_key( $relative_path, $options['r2_upload_path_prefix'] );

			$uploaded = iwp_offloader_upload_file( $file_path, $object_key, $options );

			if ( $uploaded ) {
				// Simpan relative path (bukan URL penuh) di _wp_attached_file.
				update_post_meta( $attachment_id, '_wp_attached_file', $relative_path );
				update_post_meta( $attachment_id, 'iwp_offloaded_to_r2', '1' );

				// Hapus file lokal jika migrasi 'move'
				if ( 'move' === $migration_action && file_exists( $file_path ) ) {
					unlink( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}

				$migrated_count++;
			} else {
				$errors[] = 'Gagal memigrasi file: ' . basename( $file_path );
			}
		}
	}

	wp_reset_postdata();

	$total       = $media_query->found_posts;
	$total_pages = $total > 0 ? (int) ceil( $total / $limit ) : 0;
	$has_more    = ( $offset + $limit ) < $total;

	return array(
		'total_files'     => $total,
		'processed_count' => $migrated_count,
		'failed_count'    => count( $errors ),
		'next_page'       => $has_more ? ( $page + 1 ) : 0,
		'total_pages'     => $total_pages,
		'errors'          => $errors,
		'message'         => sprintf( '%d dari %d berhasil diunggah ke R2.', $migrated_count, $migrated_count + count( $errors ) ),
	);
}

/**
 * Fungsi untuk memigrasi file media dari R2 kembali ke lokal.
 *
 * @param int    $page             Halaman migrasi.
 * @param int    $limit            Batas file per halaman.
 * @param string $migration_action Aksi migrasi ('copy' atau 'move').
 * @return array Hasil migrasi.
 */
function iwp_offloader_migrate_from_r2_logic( $page = 1, $limit = 10, $migration_action = 'copy' ) {
	$offset     = ( $page - 1 ) * $limit;

	// Cari attachment yang ditandai offloaded ke R2.
	// Ini mencakup:
	// 1. File yang dimigrasikan via tombol "Migrasi ke R2" (meta iwp_offloaded_to_r2 = '1')
	// 2. File yang diupload langsung via offload otomatis (ditandai di wp_generate_attachment_metadata)
	$media_args = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => $limit,
		'offset'         => $offset,
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			array(
				'key'     => 'iwp_offloaded_to_r2',
				'value'   => '1',
				'compare' => '=',
			),
		),
	);

	$media_query    = new WP_Query( $media_args );
	$migrated_count = 0;
	$errors         = array();

	if ( $media_query->have_posts() ) {
		$options     = get_option( IWP_OFFLOADER_SETTINGS_KEY );
		$uploads_dir = wp_get_upload_dir();

		while ( $media_query->have_posts() ) {
			$media_query->the_post();
			$attachment_id = get_the_ID();
			// _wp_attached_file menyimpan relative path dari folder uploads (contoh: '2024/01/foto.jpg')
			$relative_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$local_path    = $uploads_dir['basedir'] . '/' . $relative_path;

			// Skip jika file lokal sudah ada (tidak perlu didownload ulang)
			if ( file_exists( $local_path ) ) {
				delete_post_meta( $attachment_id, 'iwp_offloaded_to_r2' );
				$migrated_count++;
				continue;
			}

			// Pastikan direktori lokal ada
			wp_mkdir_p( dirname( $local_path ) );

			// Object key mungkin menggunakan prefix
			$object_key = iwp_offloader_get_object_key( $relative_path, $options['r2_upload_path_prefix'] );

			// Unduh file dari R2
			$downloaded = iwp_offloader_download_file( $object_key, $local_path, $options );

			if ( $downloaded ) {
				$relative_file = str_replace( trailingslashit( $uploads_dir['basedir'] ), '', $local_path );
				update_post_meta( $attachment_id, '_wp_attached_file', $relative_file );
				delete_post_meta( $attachment_id, 'iwp_offloaded_to_r2' );

				// Hapus file dari R2 jika migrasi 'move'
				if ( 'move' === $migration_action ) {
					iwp_offloader_delete_file_from_r2( $object_key, $options );
				}

				$migrated_count++;
			} else {
				$errors[] = 'Gagal mendownload file: ' . basename( $relative_path );
			}
		}
	}

	wp_reset_postdata();

	$total       = $media_query->found_posts;
	$total_pages = $total > 0 ? (int) ceil( $total / $limit ) : 0;
	$has_more    = ( $offset + $limit ) < $total;

	return array(
		'total_files'     => $total,
		'processed_count' => $migrated_count,
		'failed_count'    => count( $errors ),
		'next_page'       => $has_more ? ( $page + 1 ) : 0,
		'total_pages'     => $total_pages,
		'errors'          => $errors,
		'message'         => sprintf( '%d dari %d berhasil diunduh dari R2.', $migrated_count, $migrated_count + count( $errors ) ),
	);
}

/**
 * Fungsi pembantu untuk mengunduh file dari R2.
 *
 * @param string $object_key Kunci objek di R2.
 * @param string $file_path  Jalur file lokal untuk menyimpan hasil unduhan.
 * @param array  $options    Pengaturan plugin.
 * @return bool True jika berhasil, False jika gagal.
 */
function iwp_offloader_download_file( $object_key, $file_path, $options ) {
	try {
		$s3 = iwp_offloader_get_s3_client( $options );
		$s3->get_object( array(
			'Bucket' => sanitize_text_field( $options['r2_bucket'] ),
			'Key'    => $object_key,
			'SaveAs' => $file_path,
		) );
		return true;
	} catch ( IWP_S3_Exception $e ) {
		error_log( 'IWP R2 Download Error: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return false;
	}
}

/**
 * Fungsi pembantu untuk mendapatkan kunci objek yang benar.
 *
 * @param string $file_path Jalur file (bisa relative atau absolute).
 * @param string $prefix    Prefix unggahan opsional.
 * @return string Object key untuk S3.
 */
function iwp_offloader_get_object_key( $file_path, $prefix ) {
	$uploads_dir   = wp_get_upload_dir();
	$relative_path = str_replace( trailingslashit( $uploads_dir['basedir'] ), '', $file_path );
	$relative_path = ltrim( $relative_path, '/' );

	if ( ! empty( $prefix ) ) {
		return rtrim( $prefix, '/' ) . '/' . $relative_path;
	}

	return $relative_path;
}

/**
 * Fungsi untuk menguji koneksi R2.
 *
 * @param array $options Pengaturan plugin.
 * @return array Hasil tes: ['success' => bool, 'message' => string].
 */
function iwp_offloader_test_r2_connection( $options ) {
	// Validasi input
	if ( empty( $options['r2_endpoint'] ) || empty( $options['r2_bucket'] ) || empty( $options['r2_access_key'] ) || empty( $options['r2_secret_key'] ) ) {
		return array( 'success' => false, 'message' => 'Semua bidang R2 harus diisi.' );
	}

	try {
		$s3       = iwp_offloader_get_s3_client( $options );
		$test_key = 'iwp-test-connection-' . time() . '.txt';

		// Upload file tes kecil
		$s3->put_object( array(
			'Bucket' => sanitize_text_field( $options['r2_bucket'] ),
			'Key'    => $test_key,
			'Body'   => 'IWP Offloader connection test',
		) );

		// Jika berhasil, hapus file tes
		$s3->delete_object( array(
			'Bucket' => sanitize_text_field( $options['r2_bucket'] ),
			'Key'    => $test_key,
		) );

		return array( 'success' => true, 'message' => 'Koneksi ke R2 berhasil!' );
	} catch ( IWP_S3_Exception $e ) {
		return array( 'success' => false, 'message' => 'Koneksi ke R2 gagal: ' . $e->getMessage() );
	} catch ( Exception $e ) {
		return array( 'success' => false, 'message' => 'Terjadi kesalahan: ' . $e->getMessage() );
	}
}
