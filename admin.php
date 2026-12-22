<?php

declare(strict_types=1);

namespace PoppyProtocol;

use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

add_filter('plugin_action_links_poppy-protocol/poppy-protocol.php', static function (array $links): array {
    $url = admin_url('options-general.php?page=poppy-protocol');
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'poppy-protocol') . '</a>');
    return $links;
});

add_action('admin_menu', static function (): void {
    $page = add_options_page(
        __('Poppy Discovery', 'poppy-protocol'),
        __('Poppy Discovery', 'poppy-protocol'),
        'manage_options',
        'poppy-protocol',
        __NAMESPACE__ . '\\settings_page'
    );
    add_action("load-$page", static function (): void {
        if (server_value('REQUEST_METHOD') === 'POST') {
            check_admin_referer('poppy_protocol_save');
        }
    });
});

function settings_page(): void {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You cannot edit discovery settings.', 'poppy-protocol'), '', ['response' => 403]);
    }
    if (is_multisite()) {
        echo '<p>' . esc_html__('Poppy Discovery requires single-site WordPress.', 'poppy-protocol') . '</p>';
        return;
    }
    $home = wp_parse_url(home_url());
    $host = strtolower($home['host'] ?? '');
    if (isset($home['port']) && $home['port'] !== 443) {
        $host .= ':' . $home['port'];
    }
    $stored = get_option(OPTION);
    try {
        $config = $stored === false ? new stdClass() : parse_json($stored);
        if ($stored !== false) {
            validate($config);
        }
    } catch (InvalidArgumentException $error) {
        echo '<p>' . esc_html__('Invalid stored settings. Restore them with wp poppy configure.', 'poppy-protocol') . '</p>';
        return;
    }
    $saved = false;
    $message = '';
    if (server_value('REQUEST_METHOD') === 'POST') {
        $name = trim((string) filter_input(INPUT_POST, 'company'));
        $domain = trim((string) filter_input(INPUT_POST, 'domain'));
        $domain = (string) preg_replace('~^https://([^/?#]+)/?$~iD', '$1', $domain);
        $logo = trim((string) filter_input(INPUT_POST, 'logo'));
        $advanced = trim((string) filter_input(INPUT_POST, 'advanced'));
        $enabled = filter_has_var(INPUT_POST, 'enabled');
        try {
            $input = fields(parse_json($advanced === '' ? '{}' : $advanced), 'Advanced', 'protocol_version', 'hosts', 'web', 'apis', 'oauth', 'auth');
            $input->enabled = $enabled;
            $input->organization = (object) ['name' => $name, 'domain' => $domain];
            if ($logo !== '') {
                $input->organization->logo_uri = $logo;
            }
            save($input);
            $config = $input;
            $saved = true;
        } catch (InvalidArgumentException $error) {
            $message = $error->getMessage();
        }
    } else {
        $name = $config->organization->name ?? get_bloginfo('name');
        $domain = $config->organization->domain ?? $host;
        $logo = $config->organization->logo_uri ?? '';
        $enabled = $config->enabled ?? true;
        $options = clone $config;
        unset($options->organization, $options->enabled);
        $advanced = (string) wp_json_encode($options, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Poppy Discovery', 'poppy-protocol'); ?></h1>
        <?php if ($message !== '') : ?>
            <div class="notice notice-error inline"><p><?php echo esc_html($message); ?></p></div>
        <?php elseif ($saved) : ?>
            <div class="notice notice-success inline"><p><?php esc_html_e('Settings saved.', 'poppy-protocol'); ?></p></div>
        <?php endif; ?>
        <?php if (defined('POPPY_MANAGE_OAUTH_ROUTE') && !is_bool(POPPY_MANAGE_OAUTH_ROUTE)) : ?>
            <div class="notice notice-error inline"><p><?php esc_html_e('POPPY_MANAGE_OAUTH_ROUTE must be a boolean. Leaving OAuth discovery to the site.', 'poppy-protocol'); ?></p></div>
        <?php endif; ?>
        <?php
        try {
            $effective = effective_settings($config);
            if (defined('POPPY_ENABLED')) {
                echo '<p><code>POPPY_ENABLED = ' . ($effective->enabled ? 'true' : 'false') . '</code></p>';
            }
            if (defined('POPPY_HOSTS')) {
                echo '<p><code>POPPY_HOSTS = ' . esc_html((string) wp_json_encode($effective->hosts)) . '</code></p>';
            }
            if (!isset($effective->organization)) {
                esc_html_e('Not published yet. Confirm your public domain before saving.', 'poppy-protocol');
            } elseif (!($effective->enabled ?? true)) {
                esc_html_e('Not published: discovery is disabled.', 'poppy-protocol');
            } elseif (!in_array($host, $effective->hosts ?? [$effective->organization->domain], true)) {
                esc_html_e('Not published here: the site host is not on the allowlist.', 'poppy-protocol');
            } else {
                $url = 'https://' . $host . POPPY_PATH;
                echo '<a href="' . esc_url($url) . '">' . esc_html($url) . '</a>';
            }
        } catch (InvalidArgumentException $error) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($error->getMessage()) . '</p></div>';
        }
        ?>
        <p><?php esc_html_e('Tell personal agents which services they can use. Everything you publish here is public.', 'poppy-protocol'); ?></p>
        <?php if (manages_oauth()) : ?>
            <p><?php esc_html_e('Saving claims /.well-known/oauth-protected-resource, returning 404 without an issuer. If another plugin serves it, set POPPY_MANAGE_OAUTH_ROUTE to false in wp-config.php first.', 'poppy-protocol'); ?></p>
        <?php endif; ?>
        <form method="post">
            <?php wp_nonce_field('poppy_protocol_save'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="poppy-name"><?php esc_html_e('Organization name', 'poppy-protocol'); ?></label></th>
                    <td><input id="poppy-name" name="company" class="regular-text" required value="<?php echo esc_attr($name); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="poppy-domain"><?php esc_html_e('Public domain', 'poppy-protocol'); ?></label></th>
                    <td><input id="poppy-domain" name="domain" class="regular-text" required placeholder="example.com" value="<?php echo esc_attr($domain); ?>">
                        <p class="description"><?php esc_html_e('Use your public host without a path. An advanced hosts list replaces this default.', 'poppy-protocol'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="poppy-logo"><?php esc_html_e('Logo URL (optional)', 'poppy-protocol'); ?></label></th>
                    <td><input id="poppy-logo" type="url" name="logo" class="regular-text" placeholder="https://example.com/logo.png" value="<?php echo esc_attr($logo); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Publication', 'poppy-protocol'); ?></th>
                    <td><label><input type="checkbox" name="enabled" <?php checked($enabled); ?>> <?php esc_html_e('Publish discovery on allowed hosts', 'poppy-protocol'); ?></label></td>
                </tr>
            </table>
            <details <?php echo $message !== '' ? 'open' : ''; ?>>
                <summary><?php esc_html_e('Advanced: hosts, APIs, web and OAuth', 'poppy-protocol'); ?></summary>
                <p><label for="poppy-options"><?php esc_html_e('Optional JSON object. Only advertise existing services. Never enter secrets.', 'poppy-protocol'); ?></label></p>
                <textarea id="poppy-options" name="advanced" rows="8" class="large-text code"><?php echo esc_textarea($advanced); ?></textarea>
            </details>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}
