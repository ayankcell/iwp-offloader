<?php
/**
 * IWP S3 Client
 *
 * Lightweight S3-compatible client built on the WordPress HTTP API.
 * Supports Cloudflare R2, MinIO, Backblaze B2, DigitalOcean Spaces, Wasabi,
 * AWS S3, and other compatible services.
 *
 * Requires no external Composer or vendor dependencies.
 * Authentication uses AWS Signature Version 4.
 *
 * @package IWP_Offloader
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom exception for S3 errors.
 */
class IWP_S3_Exception extends RuntimeException {

	/** @var string */
	private $s3_error_code;

	/** @var int */
	private $status_code;

	/**
	 * @param string $message
 * @param string $s3_error_code Error code from the S3 XML response.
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
 * Minimal S3 client using AWS Signature V4.
 * Supports put_object, get_object, delete_object, list_objects_v2, and head_bucket.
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

	/** @var string Service name, always 's3'. */
	private $service = 's3';

	/**
	 * Constructor.
	 *
 * @param string $endpoint   Full endpoint URL, for example https://accountid.r2.cloudflarestorage.com.
 * @param string $region     Region, for example 'auto', 'us-east-1', or 'ap-southeast-1'.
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
 * Upload a file to S3 or R2.
	 *
	 * @param array $args {
 *   @type string $Bucket     Bucket name.
 *   @type string $Key        Object key (path inside the bucket).
 *   @type string $SourceFile Local file path to upload.
 *   @type string $Body       Request body (alternative to SourceFile).
 *   @type string $ACL        Optional ACL, for example 'private' or 'public-read'.
 *   @type string $ContentType Optional MIME type; detected automatically when omitted.
	 * }
 * @return array S3 response.
	 * @throws IWP_S3_Exception
	 */
	public function put_object( array $args ) {
		$bucket = $args['Bucket'];
		$key    = ltrim( $args['Key'], '/' );

		// Set the request body and content type.
		if ( isset( $args['SourceFile'] ) ) {
			if ( ! file_exists( $args['SourceFile'] ) ) {
				throw new IWP_S3_Exception( 'File not found: ' . $args['SourceFile'] );
			}
			$body = file_get_contents( $args['SourceFile'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $body ) {
				throw new IWP_S3_Exception( 'Unable to read the source file: ' . $args['SourceFile'] );
			}
			$content_type = isset( $args['ContentType'] )
				? $args['ContentType']
				: $this->detect_content_type( $args['SourceFile'] );
		} elseif ( isset( $args['Body'] ) ) {
			$body         = $args['Body'];
			$content_type = isset( $args['ContentType'] ) ? $args['ContentType'] : 'application/octet-stream';
		} else {
			throw new IWP_S3_Exception( 'put_object requires either "SourceFile" or "Body".' );
		}

		$url         = $this->build_url( $bucket, $key );
		$amz_headers = array();

		// Add the optional ACL header; R2 does not support every ACL value.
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
 * Download an object from S3 or R2.
	 *
	 * @param array $args {
 *   @type string $Bucket Bucket name.
 *   @type string $Key    Object key.
 *   @type string $SaveAs Optional local path where the response body is saved.
	 * }
 * @return array S3 response, including the response body.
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
			// Ensure the destination directory exists.
			wp_mkdir_p( dirname( $args['SaveAs'] ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
			if ( false === file_put_contents( $args['SaveAs'], $result['Body'] ) ) {
				throw new IWP_S3_Exception( 'Failed to save the file to: ' . $args['SaveAs'] );
			}
		}

		return $result;
	}

	/**
 * Delete an object from S3 or R2.
	 *
	 * @param array $args {
 *   @type string $Bucket Bucket name.
	 *   @type string $Key    Object key.
	 * }
 * @return array S3 response.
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

		// Treat 204 (deleted) and 404 (already absent) as successful responses.
		return $this->parse_response( $response, array( 200, 204, 404 ) );
	}

	/**
 * List objects in a bucket.
	 *
	 * @param array $args {
 *   @type string $Bucket    Bucket name.
 *   @type string $Prefix    Optional object key prefix filter.
 *   @type int    $MaxKeys   Maximum number of objects. Defaults to 1000.
 *   @type string $Delimiter Optional delimiter.
	 * }
 * @return array Response containing 'Contents' (object array) and 'KeyCount'.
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

		// Parse the XML response into an array.
		$result['Contents']  = $this->parse_list_objects_xml( $result['Body'] );
		$result['KeyCount']  = count( $result['Contents'] );

		return $result;
	}

	/**
 * Check whether a bucket exists and is accessible.
	 *
	 * @param array $args {
 *   @type string $Bucket Bucket name.
	 * }
 * @return array S3 response.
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
 * Build the required request headers and AWS Signature V4 authorization value.
	 *
	 * @param string $method       HTTP method.
 * @param string $bucket       Bucket name.
	 * @param string $key          Object key (tanpa leading slash).
	 * @param string $body         Body request (string).
	 * @param string $content_type Content-Type header.
 * @param array  $amz_headers  Additional x-amz-* headers.
 * @param array  $query_params Query string parameters to include in the signature.
 * @return array Headers ready for the HTTP request.
	 */
	private function sign_request( $method, $bucket, $key, $body, $content_type, $amz_headers, $query_params = array() ) {
		$now          = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
		$date_time    = $now->format( 'Ymd\THis\Z' ); // 20240101T120000Z
		$date_short   = $now->format( 'Ymd' );         // 20240101
		$payload_hash = hash( 'sha256', $body );

		// Collect the headers included in the signature.
		$headers_to_sign = array(
			'host'                 => $this->extract_host(),
			'x-amz-content-sha256' => $payload_hash,
			'x-amz-date'           => $date_time,
		);

		if ( ! empty( $content_type ) ) {
			$headers_to_sign['content-type'] = $content_type;
		}

		// Add custom x-amz-* headers.
		foreach ( $amz_headers as $h_name => $h_val ) {
			$headers_to_sign[ strtolower( $h_name ) ] = $h_val;
		}

		// Sort headers lexicographically as required by Signature V4.
		ksort( $headers_to_sign );

		// Build the canonical headers string.
		$canonical_headers = '';
		$signed_headers    = '';
		foreach ( $headers_to_sign as $h_name => $h_val ) {
			$canonical_headers .= $h_name . ':' . trim( $h_val ) . "\n";
			$signed_headers    .= $h_name . ';';
		}
		$signed_headers = rtrim( $signed_headers, ';' );

		// Build the canonical path-style URI: /bucket/key.
		$canonical_uri = $this->build_canonical_uri( $bucket, $key );

		// Build the canonical query string with sorted key-value pairs.
		$canonical_query = $this->build_canonical_query( $query_params );

		// Build the canonical request.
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

		// Build the credential scope.
		$credential_scope = implode( '/', array( $date_short, $this->region, $this->service, 'aws4_request' ) );

		// Build the string to sign.
		$string_to_sign = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$date_time,
				$credential_scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		// Derive the signing key through the HMAC chain.
		$signing_key = $this->derive_signing_key( $date_short );

		// Calculate the request signature.
		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		// Build the Authorization header.
		$authorization = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s',
			$this->access_key,
			$credential_scope,
			$signed_headers,
			$signature
		);

		// Assemble the headers for wp_remote_request.
		$final_headers                          = $headers_to_sign;
		$final_headers['Authorization']         = $authorization;

		// Use the expected capitalization for the Host header.
		if ( isset( $final_headers['host'] ) ) {
			$final_headers['Host'] = $final_headers['host'];
			unset( $final_headers['host'] );
		}

		// Normalize the Content-Type header name for WordPress HTTP requests.
		if ( isset( $final_headers['content-type'] ) ) {
			$final_headers['Content-Type'] = $final_headers['content-type'];
			unset( $final_headers['content-type'] );
		}

		return $final_headers;
	}

	/**
 * Derive the signing key through the AWS Signature V4 HMAC chain.
	 *
 * @param string $date_short Date in Ymd format, for example 20240101.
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
 * Build the full request URL using path-style addressing for compatibility.
	 *
 * @param string $bucket      Bucket name.
	 * @param string $key         Object key.
 * @param array  $query_params Query parameters.
 * @return string Full request URL.
	 */
	private function build_url( $bucket, $key, $query_params = array() ) {
		$url = $this->endpoint . '/' . rawurlencode( $bucket );

		if ( ! empty( $key ) ) {
			// Encode each path segment separately so slashes remain intact.
			$segments = explode( '/', $key );
			$url     .= '/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		}

		if ( ! empty( $query_params ) ) {
			$url .= '?' . http_build_query( $query_params, '', '&', PHP_QUERY_RFC3986 );
		}

		return $url;
	}

	/**
 * Build the canonical path-style URI used for signing.
	 *
 * @param string $bucket Bucket name.
	 * @param string $key    Object key.
	 * @return string
	 */
	private function build_canonical_uri( $bucket, $key ) {
		$endpoint_parts = wp_parse_url( $this->endpoint );
		$base_path      = ! empty( $endpoint_parts['path'] ) ? rtrim( $endpoint_parts['path'], '/' ) : '';
		$uri            = $base_path . '/' . rawurlencode( $bucket );

		if ( ! empty( $key ) ) {
			$segments = explode( '/', $key );
			$uri     .= '/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		}

		return $uri;
	}

	/**
 * Build a sorted and URL-encoded canonical query string for Signature V4.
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
 * Extract the hostname from the endpoint URL for the Host header.
	 *
 * @return string Hostname without the protocol or path.
	 */
	private function extract_host() {
		$parsed = wp_parse_url( $this->endpoint );
		if ( empty( $parsed['host'] ) ) {
			throw new IWP_S3_Exception( 'The storage endpoint must contain a valid hostname.' );
		}
		$host = $parsed['host'];

		// Include the port when it is not the standard HTTP or HTTPS port.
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
 * Parse an HTTP response from wp_remote_request.
	 *
 * @param array|WP_Error $response          Response from wp_remote_request.
 * @param array          $expected_statuses HTTP status codes treated as successful.
 * @return array Associative result containing StatusCode, Body, and Headers.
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
			// Try to read the error details from the S3 XML response.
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
 * Parse XML without failing when the response body is invalid XML.
	 *
	 * @param string $xml_string XML string.
	 * @return SimpleXMLElement|false
	 */
	private function safe_parse_xml( $xml_string ) {
		if ( empty( $xml_string ) ) {
			return false;
		}

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $xml_string, 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $previous );

		return $xml;
	}

	/**
 * Parse the ListObjectsV2 XML response.
	 *
	 * @param string $xml_body Response body XML.
 * @return array Objects containing Key, Size, and LastModified values.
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
 * Detect the MIME type from a file extension.
	 *
 * @param string $file_path File path.
	 * @return string MIME type.
	 */
	private function detect_content_type( $file_path ) {
		$extension = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );

		$mime_types = array(
			// Images.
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
			// Documents.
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
 * Calculate a request timeout based on the file size.
	 *
 * @param int $bytes File size in bytes.
 * @return int Timeout in seconds.
	 */
	private function get_timeout( $bytes ) {
		// Start at 60 seconds and add 30 seconds for every 5 MB.
		$mb      = $bytes / ( 1024 * 1024 );
		$timeout = 60 + ( ceil( $mb / 5 ) * 30 );
		return min( (int) $timeout, 300 ); // Cap the timeout at 5 minutes.
	}
}
