<?php
// Prevent direct access.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Add the plugin settings page to the WordPress dashboard.
 */
function iwp_offloader_add_admin_menu()
{
    add_options_page(
        __('IWP Offloader Settings', 'iwp-offloader'),
        __('IWP Offloader', 'iwp-offloader'),
        'manage_options',
        'iwp-offloader',
        'iwp_offloader_settings_page_callback'
    );
}
add_action('admin_menu', 'iwp_offloader_add_admin_menu');

/**
 * Register plugin settings and fields.
 */
function iwp_offloader_settings_init()
{
    register_setting(
        'iwp_offloader_group',
        'iwp_offloader_settings',
        array('sanitize_callback' => 'iwp_offloader_sanitize_settings')
    );

    add_settings_section(
        'iwp_offloader_section_general', // ID section
        __('Object Storage Settings', 'iwp-offloader'),
        'iwp_offloader_section_general_callback', // Callback that renders the section description.
        'iwp-offloader'
    );

    add_settings_field(
        'storage_provider',
        __('Storage Provider', 'iwp-offloader'),
        'iwp_offloader_select_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name' => 'storage_provider',
            'options' => array(
                'cloudflare_r2' => __('Cloudflare R2', 'iwp-offloader'),
                's3_compatible' => __('Other S3-compatible storage', 'iwp-offloader'),
            ),
            'description' => __('Choose a provider preset. Shared connection fields remain available for both options.', 'iwp-offloader'),
        )
    );

    add_settings_field(
        'admin_language',
        __('Plugin Language', 'iwp-offloader'),
        'iwp_offloader_select_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'    => 'admin_language',
            'options' => array(
                'en_US' => __('English', 'iwp-offloader'),
                'id_ID' => __('Indonesian', 'iwp-offloader'),
            ),
            'description' => __('Choose the language used on this settings page. Save the setting to apply it.', 'iwp-offloader'),
        )
    );

    add_settings_field(
        'upload_to_r2',
        __('Enable Media Offloading', 'iwp-offloader'),
        'iwp_offloader_toggle_upload_callback',
        'iwp-offloader',
        'iwp_offloader_section_general'
    );

    add_settings_field(
        'r2_endpoint',
        __('Storage Endpoint', 'iwp-offloader'),
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_endpoint',
            'placeholder' => 'https://<ACCOUNT_ID>.r2.cloudflarestorage.com',
            'description' => __('Cloudflare R2 uses an account-specific endpoint. Other providers use the S3 API endpoint they supply.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_bucket',
        __('Bucket Name', 'iwp-offloader'),
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_bucket',
            'placeholder' => __('Example: my-bucket', 'iwp-offloader'),
            'description' => __('Name of the bucket that stores offloaded media.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_access_key',
        'Access Key ID',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_access_key',
            'placeholder' => __('Example: 0123456789abcdef', 'iwp-offloader'),
            'description' => __('Access Key ID provided by your storage service.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_secret_key',
        'Secret Access Key',
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_secret_key',
            'placeholder' => __('Enter your secret access key', 'iwp-offloader'),
            'description' => __('Secret Access Key provided by your storage service.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_bucket_url',
        __('Public Base URL', 'iwp-offloader'),
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_bucket_url',
            'placeholder' => __('Example: https://media.example.com', 'iwp-offloader'),
            'description' => __('Public URL for the bucket root or CDN. This is separate from the API endpoint. Do not include the key prefix; the plugin adds it automatically.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_region',
        __('Region', 'iwp-offloader'),
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_region',
            'placeholder' => 'auto',
            'description' => __('Signing region for the S3 API. Cloudflare R2 generally uses "auto"; other providers specify a region.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_upload_path_prefix',
        __('Object Key Prefix', 'iwp-offloader'),
        'iwp_offloader_text_input_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_upload_path_prefix',
            'placeholder' => __('Example: media', 'iwp-offloader'),
            'description' => __('Optional folder prefix for media objects inside the bucket.', 'iwp-offloader')
        )
    );

    add_settings_field(
        'r2_object_acl',
        __('Object ACL (Advanced)', 'iwp-offloader'),
        'iwp_offloader_select_callback',
        'iwp-offloader',
        'iwp_offloader_section_general',
        array(
            'name'        => 'r2_object_acl',
            'options'     => array(
                'none'       => __('Do not send an ACL header (recommended)', 'iwp-offloader'),
                'private'    => __('Private', 'iwp-offloader'),
                'public-read' => __('Public Read', 'iwp-offloader'),
            ),
            'description' => __('R2 does not support S3 ACL headers. This setting is only used with other S3-compatible providers.', 'iwp-offloader')
        )
    );

    // Register CDN settings.
    add_settings_section(
        'iwp_offloader_section_cdn',
        __('CDN Settings', 'iwp-offloader'),
        'iwp_offloader_section_cdn_callback',
        'iwp-offloader'
    );

    add_settings_field(
        'cdn_option',
        __('Image CDN', 'iwp-offloader'),
        'iwp_offloader_cdn_option_callback',
        'iwp-offloader',
        'iwp_offloader_section_cdn'
    );

    add_settings_field(
        'wsrv_nl_crop_position',
        __('Default Crop Position', 'iwp-offloader'),
        'iwp_offloader_select_callback',
        'iwp-offloader',
        'iwp_offloader_section_cdn',
        array(
            'name'        => 'wsrv_nl_crop_position',
            'options'     => array(
                'center' => __('Center (Default)', 'iwp-offloader'),
                'top'    => __('Top', 'iwp-offloader'),
                'bottom' => __('Bottom', 'iwp-offloader'),
                'left'   => __('Left', 'iwp-offloader'),
                'right'  => __('Right', 'iwp-offloader'),
                'auto'   => __('Automatic', 'iwp-offloader')
            ),
            'description' => __('Default crop position for images.', 'iwp-offloader')
        )
    );

    // Register media migration controls.
    add_settings_section(
        'iwp_offloader_section_migration', // ID section
        __('Media Migration', 'iwp-offloader'),
        'iwp_offloader_section_migration_callback',
        'iwp-offloader'
    );

    add_settings_field(
        'migrate_to_r2_button',
        __('Migrate to Storage', 'iwp-offloader'),
        'iwp_offloader_migrate_to_r2_button_callback',
        'iwp-offloader',
        'iwp_offloader_section_migration'
    );

    add_settings_field(
        'migrate_from_r2_button',
        __('Restore from Storage', 'iwp-offloader'),
        'iwp_offloader_migrate_from_r2_button_callback',
        'iwp-offloader',
        'iwp_offloader_section_migration'
    );

}
add_action('admin_init', 'iwp_offloader_settings_init');

/**
 * Render the plugin settings page.
 */
function iwp_offloader_settings_page_callback()
{
?>
    <div class="wrap">
        <h2><?php echo esc_html(get_admin_page_title()); ?></h2>
        <?php settings_errors(); ?>
        <form action="options.php" method="post">
            <?php
            settings_fields('iwp_offloader_group');
            do_settings_sections('iwp-offloader');
            submit_button(__('Save Settings', 'iwp-offloader'));
            ?>
        </form>
        <hr>
        <h3><?php echo esc_html__('Test Connection', 'iwp-offloader'); ?></h3>
        <p><?php echo esc_html__('Use this button to check whether your storage credentials are valid.', 'iwp-offloader'); ?></p>
        <button id="iwp-offloader-test-connection" class="button button-secondary"><?php echo esc_html__('Test Connection', 'iwp-offloader'); ?></button>
        <div id="iwp-offloader-test-result"></div>
    </div>
<?php
}

/**
 * Render the storage settings section description.
 */
function iwp_offloader_section_general_callback()
{
    echo '<p>' . esc_html__('Enter your S3-compatible storage connection details.', 'iwp-offloader') . '</p>';
}

/**
 * Render the image CDN settings section description.
 */
function iwp_offloader_section_cdn_callback()
{
    echo '<p>' . esc_html__('Choose an image service to optimize image delivery.', 'iwp-offloader') . '</p>';
}

/**
 * Render a text settings field.
 * @param array $args Field arguments.
 */
function iwp_offloader_text_input_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $name = isset($args['name']) ? $args['name'] : '';
    $placeholder = isset($args['placeholder']) ? $args['placeholder'] : '';
    $description = isset($args['description']) ? $args['description'] : '';
    $value = isset($options[$name]) ? esc_attr($options[$name]) : '';
?>
    <input type="text" name="iwp_offloader_settings[<?php echo esc_attr($name); ?>]" value="<?php echo $value; ?>" placeholder="<?php echo esc_attr($placeholder); ?>" style="width: 100%; max-width: 500px;">
    <?php
    if (!empty($description)) {
        echo '<p class="description">' . esc_html($description) . '</p>';
    }
}

/**
 * Render the upload offload toggle.
 * @param array $args Field arguments.
 */
function iwp_offloader_toggle_upload_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $checked = isset($options['upload_to_r2']) && $options['upload_to_r2'] === 'yes' ? 'checked' : '';
    ?>
    <label class="switch">
        <input type="checkbox" name="iwp_offloader_settings[upload_to_r2]" value="yes" <?php echo $checked; ?>>
        <span class="slider round"></span>
    </label>
    <p class="description"><?php echo esc_html__('Enable this to upload new media to your configured storage bucket.', 'iwp-offloader'); ?></p>
<?php
}

/**
 * Render a select settings field.
 * @param array $args Field arguments.
 */
function iwp_offloader_select_callback($args)
{
    $options = get_option('iwp_offloader_settings');
    $name = isset($args['name']) ? $args['name'] : '';
    $field_options = isset($args['options']) ? $args['options'] : array();
    $description = isset($args['description']) ? $args['description'] : '';
    $defaults = array(
        'admin_language'   => 'en_US',
        'storage_provider' => 'cloudflare_r2',
    );
    $selected_value = isset($options[$name]) ? $options[$name] : (isset($defaults[$name]) ? $defaults[$name] : '');
?>
    <select name="iwp_offloader_settings[<?php echo esc_attr($name); ?>]">
        <?php foreach ($field_options as $value => $label) : ?>
            <option value="<?php echo esc_attr($value); ?>" <?php selected($selected_value, $value); ?>>
                <?php echo esc_html($label); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <?php
    if (!empty($description)) {
        echo '<p class="description">' . esc_html($description) . '</p>';
    }
}

/**
 * Render the image CDN radio options.
 */
function iwp_offloader_cdn_option_callback()
{
    $options = get_option('iwp_offloader_settings');
    $cdn_option = isset($options['cdn_option']) ? $options['cdn_option'] : 'none';
    ?>
    <fieldset>
        <legend class="screen-reader-text"><span><?php echo esc_html__('Image CDN', 'iwp-offloader'); ?></span></legend>
        <label>
            <input type="radio" name="iwp_offloader_settings[cdn_option]" value="none" <?php checked('none', $cdn_option); ?>>
            <?php echo esc_html__('Do not use a CDN', 'iwp-offloader'); ?>
        </label><br>
        <label>
            <input type="radio" name="iwp_offloader_settings[cdn_option]" value="wsrv_nl" <?php checked('wsrv_nl', $cdn_option); ?>>
            <?php echo esc_html__('wsrv.nl (Free, WebP optimization)', 'iwp-offloader'); ?>
        </label><br>
        <label>
            <input type="radio" name="iwp_offloader_settings[cdn_option]" value="wpcom" <?php checked('wpcom', $cdn_option); ?>>
            <?php echo esc_html__('WordPress.com CDN (Free, WebP optimization)', 'iwp-offloader'); ?>
        </label>
    </fieldset>
    <p class="description"><?php echo esc_html__('Choose an image service to optimize image delivery.', 'iwp-offloader'); ?></p>
<?php
}

/**
 * Render the media migration section description.
 */
function iwp_offloader_section_migration_callback()
{
    echo '<p>' . esc_html__('Use these tools to copy media between the local uploads directory and your storage bucket. Files are processed in batches to reduce the chance of server timeouts.', 'iwp-offloader') . '</p>';
}

/**
 * Render controls for migrating media to storage.
 */
function iwp_offloader_migrate_to_r2_button_callback()
{
?>
    <p class="description"><?php echo esc_html__('Find Media Library files in the uploads directory and upload files that are not already marked as offloaded.', 'iwp-offloader'); ?></p>

    <label for="iwp-offloader-migration-to-r2-action-copy">
        <input type="radio" id="iwp-offloader-migration-to-r2-action-copy" name="iwp-offloader-migration-to-r2-action" value="copy" checked>
        <?php echo esc_html__('Copy and keep the local file', 'iwp-offloader'); ?>
    </label><br>

    <label for="iwp-offloader-migration-to-r2-action-move">
        <input type="radio" id="iwp-offloader-migration-to-r2-action-move" name="iwp-offloader-migration-to-r2-action" value="move">
        <?php echo esc_html__('Copy and delete the local file', 'iwp-offloader'); ?>
    </label>

    <button id="iwp-offloader-migrate-to-r2" class="button button-primary" style="margin-top: 10px;">
        <?php echo esc_html__('Start Migration to Storage', 'iwp-offloader'); ?>
    </button>
    <div id="iwp-offloader-migration-to-r2-result" class="iwp-offloader-migration-status"></div>
<?php
}

/**
 * Render controls for restoring media from storage.
 */
function iwp_offloader_migrate_from_r2_button_callback()
{
?>
    <p class="description"><?php echo esc_html__('Restore files from storage to the uploads directory using the Media Library records.', 'iwp-offloader'); ?></p>

    <label for="iwp-offloader-migration-from-r2-action-copy">
        <input type="radio" id="iwp-offloader-migration-from-r2-action-copy" name="iwp-offloader-migration-from-r2-action" value="copy" checked>
        <?php echo esc_html__('Copy and keep the remote file', 'iwp-offloader'); ?>
    </label><br>

    <label for="iwp-offloader-migration-from-r2-action-move">
        <input type="radio" id="iwp-offloader-migration-from-r2-action-move" name="iwp-offloader-migration-from-r2-action" value="move">
        <?php echo esc_html__('Copy and delete the remote file', 'iwp-offloader'); ?>
    </label>

    <button id="iwp-offloader-migrate-from-r2" class="button button-secondary" style="margin-top: 10px; background-color: #e0e0e0;">
        <?php echo esc_html__('Start Restore from Storage', 'iwp-offloader'); ?>
    </button>
    <div id="iwp-offloader-migration-from-r2-result" class="iwp-offloader-migration-status"></div>
<?php
}

