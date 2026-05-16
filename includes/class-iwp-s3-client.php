<?php
/**
 * IWP S3 Client
 *
 * Lightweight S3-compatible client menggunakan WordPress HTTP API.
 * Mendukung semua layanan S3-compatible: Cloudflare R2, MinIO, Backblaze B2,
 * DigitalOcean Spaces, Wasabi, AWS S3, dll.
 *
 * Tidak membutuhkan dependensi eksternal (no Composer/vendor).
 * Autentikasi menggunakan AWS Signature Version 4.
 *
 * @package IWP_Offloader
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exception kustom untuk error S3.
 */
class IWP_S3_Exception extends RuntimeException {

	/** @var string */
	private $s3_error_code;

	/** @var int */
	private $status_code;

	/**
	 * @param string $message
	 * @param string $s3_error_code Kode error dari response XML S3.
	 * @param int    $status_code   HTTP status code.
	 */
	public function __construct( $message, $s3_error_code = '', $status_code = 0 ) {
		parent::__construct( $message );
		$this->s3_error_code = $s3_error_code;
		$this->status_code   = $status_code;
	}

	/** @return string */
	public function getErrorCode() {
		return $this->s3_error_code;
	}

	/** @return int */
	public function getStatusCode() {
		return $this->status_code;
	}
}

/**
 * Class IWP_S3_Client
 *
 * Minimal S3 client dengan AWS Signature V4.
 * Mendukung: put_object, get_object, delete_object, list_objects_v2, head_bucket.
 */
class IWP_S3_Client {

	/** @var string */
	private $endpoint;

	/** @var string */
	private $region;

	/** @var string */
	private $access_key;

	/** @var string */
	private $secret_key;

	/** @var string Versi service (selalu 's3') */
	private $service = 's3';

	/**
	 * Constructor.
	 *
	 * @param string $endpoint   URL endpoint penuh, contoh: https://accountid.r2.cloudflarestorage.com
	 * @param string $region     Region, contoh: 'auto', 'us-east-1', 'ap-southeast-1'
	 * @param string $access_key Access key ID.
	 * @param string $secret_key Secret access key.
	 */
	public function __construct( $endpoint, $region, $access_key, $secret_key ) {
		$this->endpoint   = rtrim( $endpoint, '/' );
		$this->region     = $region ?: 'auto';
		$this->access_key = $access_key;
		$this->secret_key = $secret_key;
	}

	// =========================================================================
	// PUBLIC API METHODS
	// =========================================================================

	/**
	 * Upload file ke S3/R2.
	 *
	 * @param array $args {
	 *   @type string $Bucket     Nama bucket.
	 *   @type string $Key        Object key (path di dalam bucket).
	 *   @type string $SourceFile Jalur file lokal yang akan diupload.
	 *   @type string $Body       String body (alternatif SourceFile).
	 *   @type string $ACL        ACL, contoh: 'private', 'public-read'. Opsional.
	 *   @type string $ContentType MIME type. Opsional, akan di-detect otomatis.
	 * }
	 * @return array Response dari S3.
	 * @throws IWP_S3_Exception
	 */
	public function put_object( array $args ) {
		$bucket = $args['Bucket'];
		$key    = ltrim( $args['Key'], '/' );

		// Tentukan body dan content type
		if ( isset( $args['SourceFile'] ) ) {
			if ( ! file_exists( $args['SourceFile'] ) ) {
				throw new IWP_S3_Exception( 'File tidak ditemukan: ' . $args['SourceFile'] );
			}
			$body         = file_get_contents( $args['SourceFile'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$content_type = isset( $args['ContentType'] )
				? $args['ContentType']
				: $this->detect_content_type( $args['SourceFile'] );
		} elseif ( isset( $args['Body'] ) ) {
			$body         = $args['Body'];
			$content_type = isset( $args['ContentType'] ) ? $args['ContentType'] : 'application/octet-stream';
		} else {
			throw new IWP_S3_Exception( 'put_object membutuhkan "SourceFile" atau "Body".' );
		}

		$url         = $this->build_url( $bucket, $key );
		$amz_headers = array();

		// ACL header (opsional — R2 tidak support semua ACL)
		if ( ! empty( $args['ACL'] ) ) {
			$amz_headers['x-amz-acl'] = $args['ACL'];
		}

		$headers = $this->sign_request(
			'PUT',
			$bucket,
			$key,
			$body,
			$content_type,
			$amz_headers
		);

		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'PUT',
				'headers' => $headers,
				'body'    => $body,
				'timeout' => $this->get_timeout( strlen( $body ) ),
			)
		);

		return $this->parse_response( $response, array( 200 ) );
	}

	/**
	 * Download objek dari S3/R2.
	 *
	 * @param array $args {
	 *   @type string $Bucket Nama bucket.
	 *   @type string $Key    Object key.
	 *   @type string $SaveAs Jalur file lokal untuk menyimpan hasil download. Opsional.
	 * }
	 * @return array Response termasuk 'Body' berisi content.
	 * @throws IWP_S3_Exception
	 */
	public function get_object( array $args ) {
		$bucket = $args['Bucket'];
		$key    = ltrim( $args['Key'], '/' );
		$url    = $this->build_url( $bucket, $key );

		$headers = $this->sign_request( 'GET', $bucket, $key, '', '', array() );

		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'GET',
				'headers' => $headers,
				'timeout' => 120,
			)
		);

		$result = $this->parse_response( $response, array( 200 ) );

		if ( isset( $args['SaveAs'] ) ) {
			// Pastikan direktori tujuan ada
			wp_mkdir_p( dirname( $args['SaveAs'] ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
			if ( false === file_put_contents( $args['SaveAs'], $result['Body'] ) ) {
				throw new IWP_S3_Exception( 'Gagal menyimpan file ke: ' . $args['SaveAs'] );
			}
		}

		return $result;
	}

	/**
	 * Hapus objek dari S3/R2.
	 *
	 * @param array $args {
	 *   @type string $Bucket Nama bucket.
	 *   @type string $Key    Object key.
	 * }
	 * @return array Response dari S3.
	 * @throws IWP_S3_Exception
	 */
	public function delete_object( array $args ) {
		$bucket  = $args['Bucket'];
		$key     = ltrim( $args['Key'], '/' );
		$url     = $this->build_url( $bucket, $key );
		$headers = $this->sign_request( 'DELETE', $bucket, $key, '', '', array() );

		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'DELETE',
				'headers' => $headers,
				'timeout' => 30,
			)
		);

		// 204 = No Content (berhasil dihapus), 404 = tidak ada (tetap anggap sukses)
		return $this->parse_response( $response, array( 200, 204, 404 ) );
	}

	/**
	 * List objek di dalam bucket.
	 *
	 * @param array $args {
	 *   @type string $Bucket    Nama bucket.
	 *   @type string $Prefix    Filter prefix. Opsional.
	 *   @type int    $MaxKeys   Maks jumlah objek. Default 1000.
	 *   @type string $Delimiter Delimiter. Opsional.
	 * }
	 * @return array Response berisi 'Contents' (array objek) dan 'KeyCount'.
	 * @throws IWP_S3_Exception
	 */
	public function list_objects_v2( array $args ) {
		$bucket  = $args['Bucket'];
		$query   = array( 'list-type' => '2' );

		if ( ! empty( $args['Prefix'] ) ) {
			$query['prefix'] = $args['Prefix'];
		}
		if ( ! empty( $args['MaxKeys'] ) ) {
			$query['max-keys'] = (int) $args['MaxKeys'];
		}
		if ( ! empty( $args['Delimiter'] ) ) {
			$query['delimiter'] = $args['Delimiter'];
		}

		$url     = $this->build_url( $bucket, '', $query );
		$headers = $this->sign_request( 'GET', $bucket, '', '', '', array(), $query );

		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'GET',
				'headers' => $headers,
				'timeout' => 30,
			)
		);

		$result = $this->parse_response( $response, array( 200 ) );

		// Parse XML response ke array
		$result['Contents']  = $this->parse_list_objects_xml( $result['Body'] );
		$result['KeyCount']  = count( $result['Contents'] );

		return $result;
	}

	/**
	 * Cek apakah bucket ada dan bisa diakses (untuk connection test).
	 *
	 * @param array $args {
	 *   @type string $Bucket Nama bucket.
	 * }
	 * @return array Response dari S3.
	 * @throws IWP_S3_Exception
	 */
	public function head_bucket( array $args ) {
		$bucket  = $args['Bucket'];
		$url     = $this->build_url( $bucket, '' );
		$headers = $this->sign_request( 'HEAD', $bucket, '', '', '', array() );

		$response = wp_remote_request(
			$url,
			array(
				'method'  => 'HEAD',
				'headers' => $headers,
				'timeout' => 15,
			)
		);

		return $this->parse_response( $response, array( 200, 301 ) );
	}

	// =========================================================================
	// AWS SIGNATURE V4
	// =========================================================================

	/**
	 * Buat semua header yang dibutuhkan termasuk Authorization dengan Sig V4.
	 *
	 * @param string $method       HTTP method.
	 * @param string $bucket       Nama bucket.
	 * @param string $key          Object key (tanpa leading slash).
	 * @param string $body         Body request (string).
	 * @param string $content_type Content-Type header.
	 * @param array  $amz_headers  Header x-amz-* tambahan.
	 * @param array  $query_params Query string parameters untuk signing.
	 * @return array Array header siap pakai.
	 */
	private function sign_request( $method, $bucket, $key, $body, $content_type, $amz_headers, $query_params = array() ) {
		$now          = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
		$date_time    = $now->format( 'Ymd\THis\Z' ); // 20240101T120000Z
		$date_short   = $now->format( 'Ymd' );         // 20240101
		$payload_hash = hash( 'sha256', $body );

		// Kumpulkan semua header yang akan disign
		$headers_to_sign = array(
			'host'                 => $this->extract_host(),
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $date_time,
		);

		if ( ! empty( $content_type ) ) {
			$headers_to_sign['content-type'] = $content_type;
		}

		// Tambahkan header x-amz-* kustom
		foreach ( $amz_headers as $h_name => $h_val ) {
			$headers_to_sign[ strtolower( $h_name ) ] = $h_val;
		}

		// Urutkan header secara leksikografis (wajib untuk Sig V4)
		ksort( $headers_to_sign );

		// Buat canonical headers string
		$canonical_headers = '';
		$signed_headers    = '';
		foreach ( $headers_to_sign as $h_name => $h_val ) {
			$canonical_headers .= $h_name . ':' . trim( $h_val ) . "\n";
			$signed_headers    .= $h_name . ';';
		}
		$signed_headers = rtrim( $signed_headers, ';' );

		// Canonical URI: /bucket/key (path-style)
		$canonical_uri = $this->build_canonical_uri( $bucket, $key );

		// Canonical query string (key=value pairs diurutkan)
		$canonical_query = $this->build_canonical_query( $query_params );

		// Canonical Request
		$canonical_request = implode(
			"\n",
			array(
				$method,
				$canonical_uri,
				$canonical_query,
				$canonical_headers,
				$signed_headers,
				$payload_hash,
			)
		);

		// Credential scope
		$credential_scope = implode( '/', array( $date_short, $this->region, $this->service, 'aws4_request' ) );

		// String to Sign
		$string_to_sign = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$date_time,
				$credential_scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		// Signing key (HMAC chain)
		$signing_key = $this->derive_signing_key( $date_short );

		// Signature
		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		// Authorization header
		$authorization = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s',
			$this->access_key,
			$credential_scope,
			$signed_headers,
			$signature
		);

		// Susun header akhir untuk wp_remote_request
		$final_headers                          = $headers_to_sign;
		$final_headers['Authorization']         = $authorization;

		// wp_remote_request butuh 'Host' bukan 'host'
		if ( isset( $final_headers['host'] ) ) {
			$final_headers['Host'] = $final_headers['host'];
			unset( $final_headers['host'] );
		}

		// Normalkan key header untuk WP (Content-Type bukan content-type)
		if ( isset( $final_headers['content-type'] ) ) {
			$final_headers['Content-Type'] = $final_headers['content-type'];
			unset( $final_headers['content-type'] );
		}

		return $final_headers;
	}

	/**
	 * Derive signing key dengan HMAC chain sesuai spesifikasi AWS Sig V4.
	 *
	 * @param string $date_short Format: Ymd (contoh: 20240101).
	 * @return string Binary signing key.
	 */
	private function derive_signing_key( $date_short ) {
		$k_secret  = 'AWS4' . $this->secret_key;
		$k_date    = hash_hmac( 'sha256', $date_short, $k_secret, true );
		$k_region  = hash_hmac( 'sha256', $this->region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $this->service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		return $k_signing;
	}

	// =========================================================================
	// HELPER METHODS
	// =========================================================================

	/**
	 * Bangun URL lengkap untuk request (selalu path-style untuk kompatibilitas max).
	 *
	 * @param string $bucket      Nama bucket.
	 * @param string $key         Object key.
	 * @param array  $query_params Query parameters.
	 * @return string URL lengkap.
	 */
	private function build_url( $bucket, $key, $query_params = array() ) {
		$url = $this->endpoint . '/' . rawurlencode( $bucket );

		if ( ! empty( $key ) ) {
			// Encode setiap segment path secara terpisah (jangan encode '/')
			$segments = explode( '/', $key );
			$url     .= '/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		}

		if ( ! empty( $query_params ) ) {
			$url .= '?' . http_build_query( $query_params );
		}

		return $url;
	}

	/**
	 * Canonical URI untuk signing (path-style: /bucket/key).
	 *
	 * @param string $bucket Nama bucket.
	 * @param string $key    Object key.
	 * @return string
	 */
	private function build_canonical_uri( $bucket, $key ) {
		$uri = '/' . rawurlencode( $bucket );

		if ( ! empty( $key ) ) {
			$segments = explode( '/', $key );
			$uri     .= '/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		}

		return $uri;
	}

	/**
	 * Canonical query string (diurutkan dan URL-encoded sesuai spesifikasi Sig V4).
	 *
	 * @param array $params Query parameters.
	 * @return string
	 */
	private function build_canonical_query( $params ) {
		if ( empty( $params ) ) {
			return '';
		}

		ksort( $params );
		$parts = array();
		foreach ( $params as $k => $v ) {
			$parts[] = rawurlencode( $k ) . '=' . rawurlencode( $v );
		}

		return implode( '&', $parts );
	}

	/**
	 * Ekstrak hostname dari endpoint URL untuk header Host.
	 *
	 * @return string Hostname saja (tanpa protokol dan path).
	 */
	private function extract_host() {
		$parsed = wp_parse_url( $this->endpoint );
		$host   = $parsed['host'];

		// Sertakan port jika bukan port standard
		if ( ! empty( $parsed['port'] ) ) {
			$is_https      = ( isset( $parsed['scheme'] ) && 'https' === $parsed['scheme'] );
			$standard_port = $is_https ? 443 : 80;
			if ( (int) $parsed['port'] !== $standard_port ) {
				$host .= ':' . $parsed['port'];
			}
		}

		return $host;
	}

	/**
	 * Parse HTTP response dari wp_remote_request.
	 *
	 * @param array|WP_Error $response         Response dari wp_remote_request.
	 * @param array          $expected_statuses Array HTTP status code yang dianggap sukses.
	 * @return array Associative array hasil: StatusCode, Body, Headers.
	 * @throws IWP_S3_Exception
	 */
	private function parse_response( $response, $expected_statuses ) {
		if ( is_wp_error( $response ) ) {
			throw new IWP_S3_Exception( 'HTTP Error: ' . $response->get_error_message() );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$headers     = wp_remote_retrieve_headers( $response );

		if ( ! in_array( (int) $status_code, $expected_statuses, true ) ) {
			// Coba parse pesan error dari XML S3
			$error_code    = '';
			$error_message = "S3 Error: HTTP $status_code";

			if ( ! empty( $body ) ) {
				$xml = $this->safe_parse_xml( $body );
				if ( $xml ) {
					if ( isset( $xml->Code ) ) {
						$error_code = (string) $xml->Code;
					}
					if ( isset( $xml->Message ) ) {
						$error_message = (string) $xml->Message;
					}
				}
			}

			throw new IWP_S3_Exception( $error_message, $error_code, (int) $status_code );
		}

		return array(
			'StatusCode' => (int) $status_code,
			'Body'       => $body,
			'Headers'    => $headers,
		);
	}

	/**
	 * Parse XML dengan aman (tanpa crash jika body bukan XML valid).
	 *
	 * @param string $xml_string XML string.
	 * @return SimpleXMLElement|false
	 */
	private function safe_parse_xml( $xml_string ) {
		if ( empty( $xml_string ) ) {
			return false;
		}

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $xml_string );
		libxml_use_internal_errors( $previous );

		return $xml;
	}

	/**
	 * Parse XML response dari ListObjectsV2.
	 *
	 * @param string $xml_body Response body XML.
	 * @return array Array objek, masing-masing berisi Key, Size, LastModified.
	 */
	private function parse_list_objects_xml( $xml_body ) {
		$contents = array();
		$xml      = $this->safe_parse_xml( $xml_body );

		if ( ! $xml || ! isset( $xml->Contents ) ) {
			return $contents;
		}

		foreach ( $xml->Contents as $item ) {
			$contents[] = array(
				'Key'          => (string) $item->Key,
				'Size'         => (int) $item->Size,
				'LastModified' => (string) $item->LastModified,
				'ETag'         => isset( $item->ETag ) ? trim( (string) $item->ETag, '"' ) : '',
			);
		}

		return $contents;
	}

	/**
	 * Detect MIME type dari extension file.
	 *
	 * @param string $file_path Jalur file.
	 * @return string MIME type.
	 */
	private function detect_content_type( $file_path ) {
		$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

		$mime_types = array(
			// Gambar
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
			'avif' => 'image/avif',
			'ico'  => 'image/x-icon',
			// Video
			'mp4'  => 'video/mp4',
			'webm' => 'video/webm',
			'ogv'  => 'video/ogg',
			'mov'  => 'video/quicktime',
			'avi'  => 'video/x-msvideo',
			// Audio
			'mp3'  => 'audio/mpeg',
			'ogg'  => 'audio/ogg',
			'wav'  => 'audio/wav',
			'm4a'  => 'audio/mp4',
			// Dokumen
			'pdf'  => 'application/pdf',
			'doc'  => 'application/msword',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'  => 'application/vnd.ms-excel',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'ppt'  => 'application/vnd.ms-powerpoint',
			'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			// Teks
			'txt'  => 'text/plain',
			'csv'  => 'text/csv',
			'html' => 'text/html',
			'css'  => 'text/css',
			'js'   => 'application/javascript',
			'json' => 'application/json',
			'xml'  => 'application/xml',
		);

		return isset( $mime_types[ $extension ] ) ? $mime_types[ $extension ] : 'application/octet-stream';
	}

	/**
	 * Hitung timeout yang sesuai berdasarkan ukuran file.
	 *
	 * @param int $bytes Ukuran file dalam bytes.
	 * @return int Timeout dalam detik.
	 */
	private function get_timeout( $bytes ) {
		// Minimal 60 detik, tambah 30 detik per 5MB
		$mb      = $bytes / ( 1024 * 1024 );
		$timeout = 60 + ( ceil( $mb / 5 ) * 30 );
		return min( (int) $timeout, 300 ); // Maks 5 menit
	}
}
