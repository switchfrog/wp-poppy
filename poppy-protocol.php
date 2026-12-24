<?php
/**
 * Plugin Name: Poppy Protocol
 * Description: Publish Personal Agent Protocol (Poppy 1.0) discovery and optional RFC 9728 OAuth metadata from WordPress.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Switchfrog
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: poppy-protocol
 */

declare(strict_types=1);

namespace PoppyProtocol;

use InvalidArgumentException;
use stdClass;
use WP_CLI;

defined('ABSPATH') || exit;

require_once __DIR__ . '/discovery.php';

const OPTION = 'poppy_protocol_settings';
const POPPY_PATH = '/.well-known/poppy.json';
const OAUTH_PATH = '/.well-known/oauth-protected-resource';

function manages_oauth(): bool {
    return !defined('POPPY_MANAGE_OAUTH_ROUTE') || POPPY_MANAGE_OAUTH_ROUTE === true;
}

register_activation_hook(__FILE__, static function (): void {
    if (is_multisite()) {
        wp_die(esc_html__('Poppy Discovery requires single-site WordPress. Multisite removes ports 80 and 443 before plugins load.', 'poppy-protocol'));
    }
});

/** Only deployment overrides are untrusted after a successful settings save. */
function effective_settings(stdClass $stored): stdClass {
    $config = clone $stored;
    if (defined('POPPY_ENABLED')) {
        if (!is_bool(POPPY_ENABLED)) {
            invalid('POPPY_ENABLED must be a PHP boolean.');
        }
        $config->enabled = POPPY_ENABLED;
    }
    if (defined('POPPY_HOSTS')) {
        $config->hosts = parse_hosts(POPPY_HOSTS);
    }
    return $config;
}

function server_value(string $key): string {
    return (string) filter_var(wp_unslash($_SERVER[$key] ?? ''), FILTER_VALIDATE_REGEXP, [
        'options' => ['regexp' => '/^[^\x00-\x1f\x7f]*$/D'],
    ]);
}

add_action('init', static function (): void {
    $uri = server_value('REQUEST_URI');
    $path = explode('?', $uri, 2)[0];
    if ($path !== POPPY_PATH && ($path !== OAUTH_PATH || !manages_oauth())) {
        return;
    }
    $stored = get_option(OPTION);
    if ($stored === false || is_multisite()) {
        return;
    }
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared page-cache constant.
    }
    $method = server_value('REQUEST_METHOD');
    try {
        $body = $uri === $path && in_array($method, ['GET', 'HEAD'], true)
            ? document(effective_settings(parse_json($stored)), server_value('HTTP_HOST'), $path === OAUTH_PATH)
            : null;
    } catch (InvalidArgumentException) {
        $body = null;
    }
    status_header($body ? 200 : 404);
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'HEAD') {
        echo wp_json_encode($body ?? ['statusCode' => 404], JSON_UNESCAPED_SLASHES);
    }
    exit;
}, -100);

function save(stdClass $config): void {
    if (is_multisite()) {
        invalid('Poppy Discovery requires single-site WordPress.');
    }
    validate($config);
    $json = wp_json_encode($config, JSON_UNESCAPED_SLASHES);
    if (!$json || (!update_option(OPTION, $json, false) && get_option(OPTION) !== $json)) {
        throw new InvalidArgumentException('Could not save Poppy Discovery settings.');
    }
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('poppy configure', static function (array $args): void {
        try {
            save(parse_json($args[0]));
            WP_CLI::success('Saved Poppy Discovery settings.');
            if (defined('POPPY_MANAGE_OAUTH_ROUTE') && !is_bool(POPPY_MANAGE_OAUTH_ROUTE)) {
                WP_CLI::warning('POPPY_MANAGE_OAUTH_ROUTE must be a boolean. Leaving OAuth discovery to the site.');
            }
        } catch (InvalidArgumentException $error) {
            WP_CLI::error($error->getMessage());
        }
    }, ['shortdesc' => 'Replace the public discovery settings with a JSON object.', 'synopsis' => '<json>']);
}

if (is_admin()) {
    require_once __DIR__ . '/admin.php';
}
