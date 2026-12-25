# IWP Offloader

IWP Offloader moves WordPress media uploads to Cloudflare R2 or another S3-compatible object storage service. It can keep media on the web server or remove local copies after a successful upload, and can rewrite image URLs through supported image CDNs.

The plugin includes a lightweight S3 client built on the WordPress HTTP API, so the plugin does not need Composer or bundled vendor dependencies at runtime.

## Features

- Upload new media to an S3-compatible bucket, including Cloudflare R2.
- Configure the storage endpoint, bucket, region, public base URL, object ACL, and key prefix.
- Choose whether local upload files are retained after offloading.
- Rewrite image URLs through wsrv.nl or the WordPress.com CDN, with image sizing and crop options.
- Migrate existing Media Library attachments to storage or restore them to the local uploads directory in batches.
- Test storage connectivity from the plugin settings screen.

## Requirements

- WordPress with the Media Library and the Settings API.
- PHP supported by the WordPress version used by the site. Set and verify the plugin's declared minimum PHP version before publishing.
- An S3-compatible bucket and credentials. For Cloudflare R2, configure the S3 API endpoint and a public bucket URL or custom domain if media should be publicly viewable.

## Installation

1. Copy the `iwp-offloader` directory to `wp-content/plugins/`, or install the release ZIP from **Plugins → Add New → Upload Plugin**.
2. Activate **IWP - IWakPeyek Offloader**.
3. Open **Settings → IWP Offloader**.
4. Choose English or Indonesian in **Plugin Language**.
5. Enter the endpoint, bucket, access key, secret key, region, and public bucket URL.
6. Use **Test Connection** before enabling uploads to confirm the credentials and endpoint.
7. Enable offloading when ready. Use the migration controls to process existing Media Library files in batches.

## Settings and behavior

New uploads are offloaded only when **Enable R2 Offloading** is turned on. The **copy** migration action retains local files; **move** removes the original local file after a successful transfer. Existing generated image-size files can remain in the uploads directory. Restoring media from storage follows the equivalent copy or move choice. Back up the site and storage bucket before using move operations.

The public bucket URL is the base URL used when generating media links. The bucket must be configured for the access level required by the site. CDN URL rewriting is configured separately and can use the selected image service to resize or optimize image responses.

## Development

The main plugin bootstrap is `iwp-offload.php`. Admin settings and AJAX handlers live in `admin/`; S3-compatible requests, upload and migration workflows, image URL handling, and WordPress integration live in `includes/`.

The plugin has no runtime Composer dependencies. The bundled `IWP_S3_Client` implements the storage requests through the WordPress HTTP API.

Before submitting a change, check PHP syntax and run the WordPress Coding Standards and Plugin Check against a local WordPress installation. The repository currently does not include an automated test suite.

## Security and support

Storage credentials are saved in the WordPress options table. Restrict dashboard access to trusted administrators and use credentials with only the bucket permissions required by the site. Report bugs and feature requests through the repository issue tracker.

## License

GPL-2.0-or-later. See the plugin header and repository license files for release-specific licensing details.
