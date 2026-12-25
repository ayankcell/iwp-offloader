<?php
/**
 * IWP R2 Uploader
 *
 * Handle media uploads, downloads, and file management for S3-compatible storage
 * (Cloudflare R2, MinIO, Backblaze B2, DigitalOcean Spaces, AWS S3, and others)
 * using IWP_S3_Client without vendor or AWS SDK dependencies.
 *
 * @package IWP_Offloader
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load the bundled S3 client when it has not already been loaded.
if ( ! class_exists( 'IWP_S3_Client' ) ) {
	require_once IWP_OFFLOADER_PATH . 'includes/class-iwp-s3-client.php';
}

/**
 * Create an IWP_S3_Client instance from the plugin settings.
 *
 * @param array $options Plugin settings.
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
 * Intercept media uploads and upload supported files directly to R2.
 *
 * @param array $file File data returned by wp_handle_upload.
 * @return array Updated file data.
 */
function iwp_offloader_handle_upload( $file ) {
	$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

	// Return early when offloading is disabled.
	if ( ! isset( $options['upload_to_r2'] ) || $options['upload_to_r2'] !== 'yes' ) {
		return $file;
	}

	// Skip plugin and theme installation or upgrade uploads.
	// WordPress uses the same upload filter for these files, so keep their
	// archives on the local filesystem for the installer.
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

	$file_name = isset( $file['name'] ) ? $file['name'] : ( isset( $file['file'] ) ? $file['file'] : '' );
	if ( is_string( $file_name ) && 'zip' === strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) ) ) {
		return $file;
	}

	// Process only supported media types.
	if ( ! iwp_offloader_should_upload_file( $file ) ) {
		return $file;
	}

	$relative_path = iwp_offloader_get_relative_upload_path( $file['file'] );
	$object_key    = iwp_offloader_get_object_key( $file['file'], $options['r2_upload_path_prefix'] );
	if ( false === $relative_path || '' === $object_key ) {
		return $file;
	}

	// Upload the original file to R2.
	$uploaded = iwp_offloader_upload_file( $file['file'], $object_key, $options );

	if ( ! $uploaded ) {
		error_log( 'IWP R2 Upload Error: Failed to upload the original file to R2.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return $file;
	}

	// Return the R2 URL so WordPress records the remote file location.
	$r2_url = iwp_offloader_get_public_object_url( $relative_path, $options );
	if ( empty( $r2_url ) ) {
		return $file;
	}

	$file['url'] = $r2_url;

	// Keep the source file until WordPress has generated attachment metadata.
	// The metadata filter removes it after the image dimensions are available.
	if ( ! isset( $GLOBALS['iwp_offloader_uploaded_files'] ) ) {
		$GLOBALS['iwp_offloader_uploaded_files'] = array();
	}
	$GLOBALS['iwp_offloader_uploaded_files'][ $file['file'] ] = true;

	// Prevent WordPress from generating local intermediate image sizes.
	add_filter( 'intermediate_image_sizes_advanced', 'iwp_offloader_remove_image_sizes' );

	return $file;
}

/**
 * Remove all intermediate image sizes.
 * This prevents WordPress from creating smaller local image copies during upload.
 *
 * @param array $sizes Registered image sizes.
 * @return array An empty array.
 */
function iwp_offloader_remove_image_sizes( $sizes ) {
	return array();
}

/**
 * Delete remote media files when an attachment is deleted from the Media Library.
 *
 * @param int $attachment_id Attachment ID.
 */
function iwp_offloader_delete_attachment_from_r2( $attachment_id ) {
	$options = get_option( IWP_OFFLOADER_SETTINGS_KEY );

	if ( '1' !== get_post_meta( $attachment_id, 'iwp_offloaded_to_r2', true ) ) {
		return;
	}

	$file_path = get_attached_file( $attachment_id, true );
	if ( ! $file_path ) {
		return;
	}

	$uploads_dir   = wp_get_upload_dir();
	$relative_path = iwp_offloader_get_relative_upload_path( $file_path, $uploads_dir );
	$object_key    = iwp_offloader_get_object_key( $file_path, $options['r2_upload_path_prefix'] );
	if ( false === $relative_path || '' === $object_key ) {
		return;
	}

	// Delete the original file from R2.
	iwp_offloader_delete_file_from_r2( $object_key, $options );

	// Delete any image size variants stored in R2.
	$metadata = wp_get_attachment_metadata( $attachment_id );
	if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
		foreach ( $metadata['sizes'] as $size_data ) {
			if ( empty( $size_data['file'] ) || ! is_string( $size_data['file'] ) ) {
				continue;
			}
			$relative_dir       = dirname( $relative_path );
			$relative_size_path = ( '.' === $relative_dir ? '' : $relative_dir . '/' ) . $size_data['file'];
			$object_size_key    = iwp_offloader_get_object_key( $relative_size_path, $options['r2_upload_path_prefix'] );
			iwp_offloader_delete_file_from_r2( $object_size_key, $options );
		}
	}
}

/**
 * Delete an object from R2.
 *
 * @param string $object_key Object key to delete from R2.
 * @param array  $options    Plugin settings.
 * @return bool True on success, false on failure.
 */
function iwp_offloader_delete_file_from_r2( $object_key, $options ) {
	if ( ! is_string( $object_key ) || '' === $object_key ) {
		return false;
	}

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
 * Determine whether a file is an allowed media type for R2 uploads.
 *
 * @param array $file File data.
 * @return bool
 */
function iwp_offloader_should_upload_file( $file ) {
	$allowed_types = array(
		// Images.
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'image/svg+xml',
		'image/avif',
		// Documents.
		'application/pdf',
		// Video.
		'video/mp4',
		'video/webm',
		'video/ogg',
		'video/quicktime',
		// Audio.
		'audio/mpeg',
		'audio/ogg',
		'audio/wav',
		'audio/mp4',
		'audio/webm',
	);
	return isset( $file['type'] ) && in_array( $file['type'], $allowed_types, true );
}

/**
 * Upload a file to R2.
 *
 * @param string $file_path  Local file path.
 * @param string $object_key Object key in R2.
 * @param array  $options    Plugin settings.
 * @return bool True on success, false on failure.
 */
function iwp_offloader_upload_file( $file_path, $object_key, $options ) {
	if (
		! is_string( $object_key )
		|| '' === $object_key
		|| ! file_exists( $file_path )
		|| empty( iwp_offloader_get_r2_prefixed_base_url( $options ) )
	) {
		return false;
	}

	$args = array(
		'Bucket'     => sanitize_text_field( $options['r2_bucket'] ),
		'Key'        => $object_key,
		'SourceFile' => $file_path,
	);

	// Add the ACL only when set; R2 does not support every ACL value.
	$acl = sanitize_text_field( $options['r2_object_acl'] );
	$endpoint_host = wp_parse_url( $options['r2_endpoint'], PHP_URL_HOST );
	$is_cloudflare_r2 = is_string( $endpoint_host ) && '.r2.cloudflarestorage.com' === substr( $endpoint_host, -strlen( '.r2.cloudflarestorage.com' ) );
	if ( ! $is_cloudflare_r2 && ! empty( $acl ) && 'none' !== $acl ) {
		$args['ACL'] = $acl;
	}

	try {
		$s3 = iwp_offloader_get_s3_client( $options );
		$s3->put_object( $args );
		// The upload succeeded if no exception was thrown.
		return true;
	} catch ( IWP_S3_Exception $e ) {
		error_log( 'IWP R2 Upload Error: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return false;
	}
}

/**
 * Migrate local Media Library files to R2.
 *
 * @param int    $page             Migration batch number.
 * @param int    $limit            Maximum number of files per batch.
 * @param string $migration_action Migration action ('copy' or 'move').
 * @return array Migration results.
 */
function iwp_offloader_migrate_to_r2_logic( $page = 1, $limit = 10, $migration_action = 'copy' ) {
	$page             = max( 1, absint( $page ) );
	$limit            = max( 1, min( 100, absint( $limit ) ) );
	$migration_action = in_array( $migration_action, array( 'copy', 'move' ), true ) ? $migration_action : 'copy';
	$offset     = ( $page - 1 ) * $limit;
	$media_args = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => $limit,
		'offset'         => $offset,
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			array(
				'key'     => '_wp_attached_file',
				'compare' => 'EXISTS',
			),
		),
	);

	$media_query    = new WP_Query( $media_args );
	$migrated_count = 0;
	$skipped_count  = 0;
	$errors         = array();

	if ( $media_query->have_posts() ) {
		$options     = get_option( IWP_OFFLOADER_SETTINGS_KEY );
		$uploads_dir = wp_get_upload_dir();

		while ( $media_query->have_posts() ) {
			$media_query->the_post();
			$attachment_id = get_the_ID();
			if ( '1' === get_post_meta( $attachment_id, 'iwp_offloaded_to_r2', true ) ) {
				++$skipped_count;
				continue;
			}
			$file_path     = get_attached_file( $attachment_id );
			if ( ! $file_path || ! file_exists( $file_path ) ) {
				$errors[] = sprintf( __( 'Local file not found for attachment %d.', 'iwp-offloader' ), $attachment_id );
				continue;
			}
			$relative_path = iwp_offloader_get_relative_upload_path( $file_path, $uploads_dir );
			$object_key    = iwp_offloader_get_object_key( $file_path, $options['r2_upload_path_prefix'] );
			if ( false === $relative_path || '' === $object_key ) {
				$errors[] = sprintf( __( 'Local file is outside the uploads directory for attachment %d.', 'iwp-offloader' ), $attachment_id );
				continue;
			}

			$uploaded = iwp_offloader_upload_file( $file_path, $object_key, $options );

			if ( $uploaded ) {
				update_post_meta( $attachment_id, 'iwp_offloaded_to_r2', '1' );

				// Delete the local file when the migration action is 'move'.
				if ( 'move' === $migration_action && file_exists( $file_path ) ) {
					wp_delete_file( $file_path );
				}

				$migrated_count++;
			} else {
				$errors[] = sprintf( __( 'Failed to migrate file: %s', 'iwp-offloader' ), basename( $file_path ) );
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
		'skipped_count'   => $skipped_count,
		'failed_count'    => count( $errors ),
		'next_page'       => $has_more ? ( $page + 1 ) : 0,
		'total_pages'     => $total_pages,
		'errors'          => $errors,
		'message'         => sprintf( __( '%1$d of %2$d files were uploaded to R2.', 'iwp-offloader' ), $migrated_count, $migrated_count + count( $errors ) ),
	);
}

/**
 * Restore Media Library files from R2 to the local uploads directory.
 *
 * @param int    $page             Migration batch number.
 * @param int    $limit            Maximum number of files per batch.
 * @param string $migration_action Migration action ('copy' or 'move').
 * @return array Migration results.
 */
function iwp_offloader_migrate_from_r2_logic( $page = 1, $limit = 10, $migration_action = 'copy' ) {
	$page             = max( 1, absint( $page ) );
	$limit            = max( 1, min( 100, absint( $limit ) ) );
	$migration_action = in_array( $migration_action, array( 'copy', 'move' ), true ) ? $migration_action : 'copy';
	$offset     = ( $page - 1 ) * $limit;

	// Query all attachment records with a stable ordering. Filtering out records
	// whose offload marker changes during migration would make offset pagination
	// skip attachments on later batches.
	$media_args = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => $limit,
		'offset'         => $offset,
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			array(
				'key'     => '_wp_attached_file',
				'compare' => 'EXISTS',
			),
		),
	);

	$media_query    = new WP_Query( $media_args );
	$migrated_count = 0;
	$skipped_count  = 0;
	$errors         = array();

	if ( $media_query->have_posts() ) {
		$options     = get_option( IWP_OFFLOADER_SETTINGS_KEY );
		$uploads_dir = wp_get_upload_dir();

		while ( $media_query->have_posts() ) {
			$media_query->the_post();
			$attachment_id = get_the_ID();
			if ( '1' !== get_post_meta( $attachment_id, 'iwp_offloaded_to_r2', true ) ) {
				++$skipped_count;
				continue;
			}
			// _wp_attached_file stores a path relative to the uploads directory.
			$relative_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$local_path    = iwp_offloader_get_local_upload_path( $relative_path, $uploads_dir );
			if ( false === $local_path ) {
				$errors[] = __( 'The attachment has an invalid uploads path.', 'iwp-offloader' );
				continue;
			}

			$object_key = iwp_offloader_get_object_key( $relative_path, $options['r2_upload_path_prefix'] );

			// Keep existing local copies for copy mode. For move mode, remove the
			// remote object before clearing its offload marker.
			if ( file_exists( $local_path ) ) {
				if ( 'move' === $migration_action ) {
					if ( iwp_offloader_delete_file_from_r2( $object_key, $options ) ) {
						delete_post_meta( $attachment_id, 'iwp_offloaded_to_r2' );
						++$migrated_count;
					} else {
						$errors[] = sprintf( __( 'Failed to delete the remote file: %s', 'iwp-offloader' ), basename( $relative_path ) );
					}
				} else {
					++$skipped_count;
				}
				continue;
			}

			// Ensure the local directory exists.
			wp_mkdir_p( dirname( $local_path ) );

			// Download the file from R2.
			$downloaded = iwp_offloader_download_file( $object_key, $local_path, $options );

			if ( $downloaded ) {
				$relative_file = str_replace( trailingslashit( $uploads_dir['basedir'] ), '', $local_path );
				update_post_meta( $attachment_id, '_wp_attached_file', $relative_file );

				// Delete the remote file when the migration action is 'move'.
				if ( 'move' === $migration_action ) {
					if ( iwp_offloader_delete_file_from_r2( $object_key, $options ) ) {
						delete_post_meta( $attachment_id, 'iwp_offloaded_to_r2' );
					} else {
						$errors[] = sprintf( __( 'The local copy was restored, but the remote file could not be deleted: %s', 'iwp-offloader' ), basename( $relative_path ) );
					}
				}

				$migrated_count++;
			} else {
				$errors[] = sprintf( __( 'Failed to download file: %s', 'iwp-offloader' ), basename( $relative_path ) );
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
		'skipped_count'   => $skipped_count,
		'failed_count'    => count( $errors ),
		'next_page'       => $has_more ? ( $page + 1 ) : 0,
		'total_pages'     => $total_pages,
		'errors'          => $errors,
		'message'         => sprintf( __( '%1$d of %2$d files were downloaded from R2.', 'iwp-offloader' ), $migrated_count, $migrated_count + count( $errors ) ),
	);
}

/**
 * Download an object from R2 to a local file.
 *
 * @param string $object_key Object key in R2.
 * @param string $file_path  Local destination path.
 * @param array  $options    Plugin settings.
 * @return bool True on success, false on failure.
 */
function iwp_offloader_download_file( $object_key, $file_path, $options ) {
	if ( ! is_string( $object_key ) || '' === $object_key ) {
		return false;
	}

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
 * Build the object key for a local or relative file path.
 *
 * @param string $file_path File path, either relative or absolute.
 * @param string $prefix    Optional upload prefix.
 * @return string S3 object key.
 */
function iwp_offloader_get_object_key( $file_path, $prefix ) {
	if ( ! is_string( $file_path ) || '' === $file_path ) {
		return '';
	}

	$normalized    = wp_normalize_path( $file_path );
	$is_absolute   = '/' === substr( $normalized, 0, 1 ) || 1 === preg_match( '/^[A-Za-z]:\//', $normalized );

	if ( $is_absolute ) {
		$relative_path = iwp_offloader_get_relative_upload_path( $normalized );
		if ( false === $relative_path ) {
			return '';
		}
	} else {
		$relative_path = ltrim( $normalized, '/' );
	}

	$segments = explode( '/', $relative_path );
	if ( in_array( '..', $segments, true ) || '' === $relative_path ) {
		return '';
	}

	$prefix = iwp_offloader_normalize_object_prefix( $prefix );
	if ( false === $prefix ) {
		return '';
	}

	return '' !== $prefix ? $prefix . '/' . $relative_path : $relative_path;
}

/**
 * Normalize an optional object key prefix.
 *
 * @param mixed $prefix Prefix from the plugin settings.
 * @return string|false Normalized prefix, or false when the value is invalid.
 */
function iwp_offloader_normalize_object_prefix( $prefix ) {
	if ( ! is_scalar( $prefix ) ) {
		return false;
	}
	$prefix   = trim( str_replace( '\\', '/', sanitize_text_field( (string) $prefix ) ), '/' );
	$segments = explode( '/', $prefix );
	if ( in_array( '..', $segments, true ) ) {
		return false;
	}
	$segments = array_values( array_filter( $segments, static function ( $segment ) {
		return '' !== $segment && '.' !== $segment;
	} ) );
	return implode( '/', $segments );
}

/**
 * Get a file path relative to the WordPress uploads directory.
 *
 * @param string $file_path  Absolute file path.
 * @param array  $uploads_dir Optional result from wp_get_upload_dir().
 * @return string|false Relative path, or false when the file is outside uploads.
 */
function iwp_offloader_get_relative_upload_path( $file_path, $uploads_dir = null ) {
	if ( ! is_string( $file_path ) || '' === $file_path ) {
		return false;
	}
	$uploads_dir = is_array( $uploads_dir ) ? $uploads_dir : wp_get_upload_dir();
	$base_dir    = trailingslashit( wp_normalize_path( $uploads_dir['basedir'] ) );
	$normalized  = wp_normalize_path( $file_path );
	if ( 0 !== strpos( $normalized, $base_dir ) ) {
		return false;
	}
	$relative_path = substr( $normalized, strlen( $base_dir ) );
	$segments      = explode( '/', $relative_path );
	if ( '' === $relative_path || in_array( '..', $segments, true ) || in_array( '', $segments, true ) ) {
		return false;
	}
	return $relative_path;
}

/**
 * Resolve an attachment-relative path inside the uploads directory.
 *
 * @param string $relative_path Path stored in _wp_attached_file.
 * @param array  $uploads_dir   Result from wp_get_upload_dir().
 * @return string|false Absolute local path, or false for an invalid path.
 */
function iwp_offloader_get_local_upload_path( $relative_path, $uploads_dir ) {
	if ( ! is_string( $relative_path ) || '' === $relative_path || false !== strpos( $relative_path, "\0" ) ) {
		return false;
	}

	$relative_path = wp_normalize_path( $relative_path );
	if ( '/' === substr( $relative_path, 0, 1 ) || 1 === preg_match( '/^[A-Za-z]:\//', $relative_path ) ) {
		return false;
	}

	$segments = explode( '/', $relative_path );
	if ( in_array( '..', $segments, true ) || in_array( '', $segments, true ) ) {
		return false;
	}

	$base_dir = trailingslashit( wp_normalize_path( $uploads_dir['basedir'] ) );
	$path     = wp_normalize_path( $base_dir . $relative_path );
	return 0 === strpos( $path, $base_dir ) ? $path : false;
}

/**
 * Test access to the configured bucket without writing an object.
 *
 * @param array $options Plugin settings.
 * @return array Test result with 'success' and 'message' keys.
 */
function iwp_offloader_test_r2_connection( $options ) {
	// Validate the required connection settings.
	if ( empty( $options['r2_endpoint'] ) || empty( $options['r2_bucket'] ) || empty( $options['r2_access_key'] ) || empty( $options['r2_secret_key'] ) ) {
		return array( 'success' => false, 'message' => __( 'Complete all R2 settings before testing the connection.', 'iwp-offloader' ) );
	}

	try {
		$s3 = iwp_offloader_get_s3_client( $options );
		$s3->head_bucket( array(
			'Bucket' => sanitize_text_field( $options['r2_bucket'] ),
		) );

		return array( 'success' => true, 'message' => __( 'The connection to R2 was successful.', 'iwp-offloader' ) );
	} catch ( IWP_S3_Exception $e ) {
		return array( 'success' => false, 'message' => sprintf( __( 'The connection to R2 failed: %s', 'iwp-offloader' ), $e->getMessage() ) );
	} catch ( Exception $e ) {
		return array( 'success' => false, 'message' => sprintf( __( 'An error occurred: %s', 'iwp-offloader' ), $e->getMessage() ) );
	}
}
