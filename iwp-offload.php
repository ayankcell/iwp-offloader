<?php

/**
 * Plugin Name: IWP - IWakPeyek Offloader
 * Plugin URI: https://sadiskon.com
 * Description: Offload WordPress media to Cloudflare R2 or S3-compatible object storage.
 * Version: 1.2.3
 * Author: Ahyar
 * Author URI: https://ahyar.id
 * License: GPL2
 * Text Domain: iwp-offloader
 * Domain Path: /languages
 */

// Prevent direct access.
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin paths and the settings option name.
define('IWP_OFFLOADER_PATH', plugin_dir_path(__FILE__));
define('IWP_OFFLOADER_URL', plugin_dir_url(__FILE__));
define('IWP_OFFLOADER_SETTINGS_KEY', 'iwp_offloader_settings');

/**
 * Load the plugin translation selected in its settings.
 */
function iwp_offloader_load_textdomain()
{
    $settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    $locale = is_array($settings) && isset($settings['admin_language']) && 'id_ID' === $settings['admin_language'] ? 'id_ID' : 'en_US';
    load_textdomain('iwp-offloader', IWP_OFFLOADER_PATH . 'languages/iwp-offloader-' . $locale . '.mo');
}
add_action('plugins_loaded', 'iwp_offloader_load_textdomain');

/**
 * Sanitize settings submitted through the WordPress Settings API.
 *
 * @param mixed $input Submitted settings.
 * @return array Sanitized settings.
 */
function iwp_offloader_sanitize_settings($input)
{
    $input = is_array($input) ? $input : array();
    $sanitized = array();
    if (isset($input['storage_provider']) && is_scalar($input['storage_provider'])) {
        $provider = sanitize_key((string) $input['storage_provider']);
        $sanitized['storage_provider'] = in_array($provider, array('cloudflare_r2', 's3_compatible'), true) ? $provider : 'cloudflare_r2';
    }
    $text_fields = array(
        'r2_bucket',
        'r2_access_key',
        'r2_secret_key',
        'r2_region',
        'r2_upload_path_prefix',
    );

    foreach ($text_fields as $field) {
        if (isset($input[$field]) && is_scalar($input[$field])) {
            $sanitized[$field] = sanitize_text_field((string) $input[$field]);
        }
    }

    if (isset($sanitized['r2_upload_path_prefix'])) {
        $prefix = iwp_offloader_normalize_object_prefix($sanitized['r2_upload_path_prefix']);
        $sanitized['r2_upload_path_prefix'] = false === $prefix ? '' : $prefix;
    }

    foreach (array('r2_endpoint', 'r2_bucket_url') as $field) {
        if (isset($input[$field]) && is_scalar($input[$field])) {
            $sanitized[$field] = esc_url_raw((string) $input[$field]);
        }
    }

    if (isset($input['upload_to_r2']) && is_scalar($input['upload_to_r2'])) {
        $sanitized['upload_to_r2'] = 'yes' === (string) $input['upload_to_r2'] ? 'yes' : 'no';
    } else {
        $sanitized['upload_to_r2'] = 'no';
    }

    if (isset($input['r2_object_acl']) && is_scalar($input['r2_object_acl'])) {
        $acl = sanitize_key((string) $input['r2_object_acl']);
        $sanitized['r2_object_acl'] = in_array($acl, array('private', 'public-read', 'none'), true) ? $acl : 'private';
    }

    if (isset($input['cdn_option']) && is_scalar($input['cdn_option'])) {
        $cdn = sanitize_key((string) $input['cdn_option']);
        $sanitized['cdn_option'] = in_array($cdn, array('none', 'wsrv_nl', 'wpcom'), true) ? $cdn : 'none';
    }

    if (isset($input['wsrv_nl_crop_position']) && is_scalar($input['wsrv_nl_crop_position'])) {
        $position = sanitize_key((string) $input['wsrv_nl_crop_position']);
        $sanitized['wsrv_nl_crop_position'] = in_array($position, array('center', 'top', 'bottom', 'left', 'right', 'auto'), true) ? $position : 'center';
    }

    if (isset($input['admin_language']) && is_scalar($input['admin_language'])) {
        $language = sanitize_key((string) $input['admin_language']);
        $sanitized['admin_language'] = 'id_id' === $language ? 'id_ID' : 'en_US';
    }

    return $sanitized;
}

// Load the bundled S3 client; Composer dependencies are not required at runtime.
require_once IWP_OFFLOADER_PATH . 'includes/class-iwp-s3-client.php';

// Load the plugin components.
require_once IWP_OFFLOADER_PATH . 'includes/r2-uploader.php';
require_once IWP_OFFLOADER_PATH . 'admin/settings-page.php';
require_once IWP_OFFLOADER_PATH . 'includes/image-processor.php';
require_once IWP_OFFLOADER_PATH . 'includes/wp-integration.php';

/**
 * Set defaults and schedule maintenance when the plugin is activated.
 */
function iwp_offloader_activate()
{
    $default_settings = array(
        'storage_provider'      => 'cloudflare_r2',
        'r2_endpoint'           => '',
        'r2_bucket'             => '',
        'r2_access_key'         => '',
        'r2_secret_key'         => '',
        'r2_bucket_url'         => '',
        'r2_region'             => 'auto',
        'r2_object_acl'         => 'none',
        'upload_to_r2'          => 'no',
        'r2_upload_path_prefix' => '',
        'cdn_option'            => 'none',
        'wsrv_nl_crop_position' => 'center',
        'admin_language'        => 'en_US'
    );

    $current_settings = get_option(IWP_OFFLOADER_SETTINGS_KEY, array());
    $merged_settings = array_merge($default_settings, $current_settings);

    update_option(IWP_OFFLOADER_SETTINGS_KEY, $merged_settings, 'no');

}
register_activation_hook(__FILE__, 'iwp_offloader_activate');

/**
 * Clear scheduled maintenance when the plugin is deactivated.
 */
function iwp_offloader_deactivate()
{
    // Clear any maintenance event scheduled by an earlier plugin version.
    wp_clear_scheduled_hook('iwp_offloader_daily_maintenance');
}
register_deactivation_hook(__FILE__, 'iwp_offloader_deactivate');

/**
 * Enqueue the admin script and pass AJAX settings.
 */
function iwp_offloader_admin_scripts($hook)
{
    // Load assets only on this plugin's settings page.
    if ($hook === 'settings_page_iwp-offloader') {
        wp_enqueue_script(
            'iwp-offloader-admin',
            IWP_OFFLOADER_URL . 'admin/admin.js',
            array('jquery'),
            '1.0.3',
            true
        );
        wp_localize_script(
            'iwp-offloader-admin',
            'iwpOffloaderAdmin',
            array(
                'ajax_url'              => admin_url('admin-ajax.php'),
                'test_connection_nonce' => wp_create_nonce('iwp_offloader_test_connection_nonce'),
                'migration_nonce'       => wp_create_nonce('iwp_offloader_migration_nonce'),
                'strings'               => array(
                    'testing'           => __('Testing connection...', 'iwp-offloader'),
                    'invalidResponse'   => __('The server returned an invalid response.', 'iwp-offloader'),
                    'success'           => __('Success', 'iwp-offloader'),
                    'failed'            => __('Failed', 'iwp-offloader'),
                    'unexpectedError'   => __('An unexpected error occurred. Check the server log.', 'iwp-offloader'),
                    'serverResponse'    => __('Server response: ', 'iwp-offloader'),
                    'startingMigration' => __('Starting migration...', 'iwp-offloader'),
                    'processing'        => __('Processing...', 'iwp-offloader'),
                    'progress'          => __('Processing page %1$s of %2$s — Total: %3$s, Migrated: %4$s, Skipped: %5$s, Failed: %6$s', 'iwp-offloader'),
                    'complete'          => __('Migration complete. Total: %1$s, Migrated: %2$s, Skipped: %3$s, Failed: %4$s', 'iwp-offloader'),
                    'timeout'           => __('The request timed out because the server took too long to respond.', 'iwp-offloader'),
                    'r2Endpoint'        => __('Cloudflare R2 uses an account-specific endpoint. Other providers use the S3 API endpoint they supply.', 'iwp-offloader'),
                    's3Endpoint'        => __('Enter the S3 API endpoint supplied by your storage provider.', 'iwp-offloader'),
                    'r2Region'          => __('Signing region for the S3 API. Cloudflare R2 generally uses "auto".', 'iwp-offloader'),
                    's3Region'          => __('Enter the signing region specified by your storage provider.', 'iwp-offloader'),
                ),
            )
        );

        // Add styles for migration status messages.
        wp_add_inline_style('wp-admin', '
            .iwp-migration-status {
                margin-top: 10px;
                padding: 10px;
                border-radius: 4px;
            }
            .iwp-migration-status .notice {
                margin: 5px 0;
            }
        ');
    }
}
add_action('admin_enqueue_scripts', 'iwp_offloader_admin_scripts');

/**
 * Handle AJAX requests to test the storage connection.
 */
function iwp_offloader_ajax_test_connection()
{
    if (!current_user_can('manage_options') || !check_ajax_referer('iwp_offloader_test_connection_nonce', 'nonce', false)) {
        wp_send_json_error(array('message' => __('You are not allowed to perform this action, or your session has expired.', 'iwp-offloader')), 403);
    }

    $posted_settings = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : array();
    $options = array_merge(get_option(IWP_OFFLOADER_SETTINGS_KEY, array()), iwp_offloader_sanitize_settings($posted_settings));

    $result = iwp_offloader_test_r2_connection($options);

    if ($result['success']) {
        wp_send_json_success(array('message' => $result['message']));
    } else {
        wp_send_json_error(array('message' => $result['message']));
    }
}

/**
 * Handle AJAX requests to migrate media to storage.
 */
function iwp_offloader_migrate_to_r2_callback()
{
    if (!current_user_can('manage_options') || !check_ajax_referer('iwp_offloader_migration_nonce', 'nonce', false)) {
        wp_send_json_error(array('message' => __('You are not allowed to perform this action, or your session has expired.', 'iwp-offloader')), 403);
    }

    $page = isset($_POST['page']) ? max(1, absint($_POST['page'])) : 1;
    $limit = 10;
    $migration_action = isset($_POST['migration_action']) && is_scalar($_POST['migration_action']) ? sanitize_key(wp_unslash((string) $_POST['migration_action'])) : 'copy';
    $migration_action = in_array($migration_action, array('copy', 'move'), true) ? $migration_action : 'copy';

    $result = iwp_offloader_migrate_to_r2_logic($page, $limit, $migration_action);

    wp_send_json_success($result);
}

/**
 * Handle AJAX requests to restore media from storage.
 */
function iwp_offloader_migrate_from_r2_callback()
{
    if (!current_user_can('manage_options') || !check_ajax_referer('iwp_offloader_migration_nonce', 'nonce', false)) {
        wp_send_json_error(array('message' => __('You are not allowed to perform this action, or your session has expired.', 'iwp-offloader')), 403);
    }

    $page = isset($_POST['page']) ? max(1, absint($_POST['page'])) : 1;
    $limit = 10;
    $migration_action = isset($_POST['migration_action']) && is_scalar($_POST['migration_action']) ? sanitize_key(wp_unslash((string) $_POST['migration_action'])) : 'copy';
    $migration_action = in_array($migration_action, array('copy', 'move'), true) ? $migration_action : 'copy';

    $result = iwp_offloader_migrate_from_r2_logic($page, $limit, $migration_action);

    wp_send_json_success($result);
}

/**
 * Register AJAX hooks.
 */
function iwp_offloader_register_ajax_hooks()
{
    add_action('wp_ajax_iwp_offloader_test_connection', 'iwp_offloader_ajax_test_connection');
    add_action('wp_ajax_iwp_offloader_migrate_to_r2', 'iwp_offloader_migrate_to_r2_callback');
    add_action('wp_ajax_iwp_offloader_migrate_from_r2', 'iwp_offloader_migrate_from_r2_callback');
}
add_action('init', 'iwp_offloader_register_ajax_hooks');

// Register media upload and deletion hooks.
add_filter('wp_handle_upload', 'iwp_offloader_handle_upload');
add_action('delete_attachment', 'iwp_offloader_delete_attachment_from_r2');

// Filter attachment metadata after image generation.
add_filter('wp_generate_attachment_metadata', 'iwp_offloader_modify_attachment_metadata', 10, 2);

// Initialize WordPress integration.
new IWP_WP_Integration();
