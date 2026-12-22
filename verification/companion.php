<?php

defined('ABSPATH') || exit;

add_action('init', static function (): void {
    if (!defined('WP_CLI') && str_starts_with($_SERVER['REQUEST_URI'], '/.well-known/')) {
        header("Content-Security-Policy: default-src 'self'");
        header_register_callback(static function () {
            if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
                header('X-Fixture-Cache: bypass');
            }
        });
    }
}, -200);

add_action('init', static function (): void {
    if (defined('WP_CLI')) {
        return;
    }
    if ($_SERVER['REQUEST_URI'] === '/.well-known/oauth-protected-resource') {
        wp_send_json(['owner' => 'site'], 200);
    }
    if ($_SERVER['REQUEST_URI'] === '/.well-known/poppy.json' || $_SERVER['REQUEST_URI'] === '/.well-known/other') {
        wp_safe_redirect('/en/login/');
        exit;
    }
});
