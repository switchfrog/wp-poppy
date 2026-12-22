<?php

declare(strict_types=1);

namespace PoppyProtocol;

use InvalidArgumentException;
use stdClass;

defined('ABSPATH') || exit;

function invalid(string $message): never {
    throw new InvalidArgumentException($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI needs plain text; the settings page escapes errors when rendering.
}

/** Dotted ASCII DNS name or IPv4, optionally with a canonical non-default port. */
function valid_host(mixed $host): bool {
    if (!is_string($host) || !preg_match('/^([^:]+)(?::([1-9][0-9]{0,4}))?$/D', $host, $match)) {
        return false;
    }
    $name = $match[1];
    $port = $match[2] ?? null;
    return str_contains($name, '.')
        && !str_ends_with($name, '.')
        && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        && (!preg_match('/^[0-9.]+$/D', $name) || filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
        && $port !== '443' && (int) $port <= 65535;
}

/** Reject unknown options rather than silently advertising a misspelled policy. */
function fields(mixed $value, string $path, string ...$allowed): stdClass {
    if (!$value instanceof stdClass) {
        invalid("$path: expected a JSON object.");
    }
    foreach (get_object_vars($value) as $key => $item) {
        if (!in_array($key, $allowed, true) || $item === null) {
            $field = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', (string) $key) ? ".$key" : '';
            invalid("$path$field: unsupported or null field. Expected: " . implode(', ', $allowed));
        }
        if (in_array($key, ['enabled', 'disabled', 'unscoped'], true) && !is_bool($item)) {
            invalid("$path.$key: use true or false.");
        }
    }
    return $value;
}

function require_text(mixed $value, string $path): void {
    if (!is_string($value) || !preg_match('/\S/u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        invalid("$path: enter non-empty, single-line text.");
    }
}

function require_https(mixed $value, string $path, bool $base = false): void {
    if (!is_string($value)
        || !preg_match('~^https://([^/?#]+)~', $value, $matches)
        || !valid_host($matches[1])
        || !filter_var($value, FILTER_VALIDATE_URL)
        || preg_match('/[\\\\<>"`{}|^\[\]]|%(?![a-fA-F0-9]{2})/', $value)
        || ($base && (strpbrk($value, '?#') !== false || str_ends_with($value, '/')))
    ) {
        invalid("$path: enter an absolute HTTPS URL without credentials or :443"
            . ($base ? ', query, fragment or trailing slash.' : '.'));
    }
}

/** Decode as objects to distinguish an empty web object from a JSON list. */
function parse_json(mixed $json): stdClass {
    $value = is_string($json) ? json_decode($json, false, 16) : null;
    if (!$value instanceof stdClass) {
        invalid('Enter a valid JSON object, for example {}.');
    }
    return $value;
}

/** @return list<string> Exact lowercase authorities. */
function parse_hosts(mixed $hosts): array {
    if (!is_array($hosts) || !array_is_list($hosts)) {
        invalid('hosts: enter an array of exact domains.');
    }
    foreach ($hosts as $index => $value) {
        if (!valid_host($value)) {
            invalid("hosts.$index: use example.com or example.com:8443, without a scheme or :443.");
        }
    }
    return array_map('strtolower', $hosts);
}

function require_scope(mixed $scope, string $path): void {
    if (!is_string($scope) || !preg_match('/^[\x21\x23-\x5b\x5d-\x7e]+$/D', $scope)) {
        invalid("$path: enter a single OAuth scope token.");
    }
}

/** Normalize settings once, before persisting them. */
function validate(stdClass $config): void {
    fields($config, 'poppy', 'protocol_version', 'organization', 'enabled', 'hosts', 'web', 'apis', 'oauth', 'auth');
    if (($config->protocol_version ?? '1.0') !== '1.0') {
        invalid('poppy.protocol_version: only the string "1.0" is supported.');
    }
    if (!isset($config->organization)) {
        invalid('Set organization.name and organization.domain in Settings → Poppy Discovery.');
    }
    $org = fields($config->organization, 'organization', 'name', 'domain', 'logo_uri');
    require_text($org->name ?? null, 'organization.name');
    if (!valid_host($org->domain ?? null)) {
        invalid('organization.domain: enter a dotted ASCII domain like example.com, without a scheme, path or :443. Use Punycode for international domains.');
    }
    if (isset($org->logo_uri)) {
        require_https($org->logo_uri, 'organization.logo_uri');
    }
    $org->domain = strtolower($org->domain);
    if (isset($config->hosts)) {
        $config->hosts = parse_hosts($config->hosts);
    }
    $web = fields($config->web ?? new stdClass(), 'web', 'disabled', 'unscoped', 'browser_session_endpoint');
    if (isset($web->browser_session_endpoint)) {
        require_https($web->browser_session_endpoint, 'web.browser_session_endpoint', true);
    } elseif ($web->unscoped ?? false) {
        invalid('web.unscoped: set web.browser_session_endpoint first.');
    }
    if (($web->disabled ?? false) && (empty($config->apis) || isset($web->browser_session_endpoint))) {
        invalid('web.disabled: list an API and remove browser_session_endpoint.');
    }
    if (isset($config->apis) && !is_array($config->apis)) {
        invalid('apis: enter an array of API descriptions.');
    }
    foreach ($config->apis ?? [] as $i => $api) {
        fields($api, "apis.$i", 'type', 'url', 'description');
        if (!in_array($api->type ?? null, ['openapi', 'mcp'], true)) {
            invalid("apis.$i.type: use openapi or mcp.");
        }
        require_https($api->url ?? null, "apis.$i.url");
        require_text($api->description ?? null, "apis.$i.description");
    }
    if (isset($config->oauth)) {
        $oauth = fields($config->oauth, 'oauth', 'issuer', 'disabled', 'scopes_supported');
        require_https($oauth->issuer ?? null, 'oauth.issuer', true);
        if (!is_array($oauth->scopes_supported ?? [])) {
            invalid('oauth.scopes_supported: enter an array of scope tokens.');
        }
        if (!empty($oauth->scopes_supported)) {
            foreach ($oauth->scopes_supported as $i => $scope) {
                require_scope($scope, "oauth.scopes_supported.$i");
            }
            $oauth->scopes_supported = array_values(array_unique($oauth->scopes_supported));
        } else {
            unset($oauth->scopes_supported);
        }
    }
    if (isset($config->auth)) {
        if (!isset($config->oauth)) {
            invalid('auth: set oauth.issuer before describing sign-in scopes.');
        }
        $auth = fields($config->auth, 'auth', 'scopes', 'scope_hints');
        foreach (['scopes', 'scope_hints'] as $field) {
            $entries = $auth->$field ?? new stdClass();
            if (!$entries instanceof stdClass) {
                invalid("auth.$field: enter an object keyed by scope name.");
            }
            foreach (get_object_vars($entries) as $scope => $value) {
                require_scope((string) $scope, "auth.$field");
                if ($field === 'scopes') {
                    require_text($value, 'auth.scopes');
                    continue;
                }
                $hint = fields($value, 'auth.scope_hints', 'changes', 'personal_data');
                if (!in_array($hint->changes ?? null, ['none', 'reversible', 'irreversible'], true)
                    || !is_bool($hint->personal_data ?? null)) {
                    invalid('auth.scope_hints: specify changes (none, reversible or irreversible) and a personal_data boolean.');
                }
            }
        }
    }
}

/** Return public discovery fields only, or null for a managed 404. */
function document(stdClass $config, string $authority, bool $resource): ?stdClass {
    $domain = strtolower((string) preg_replace('/^([^:]+):443$/D', '$1', $authority));
    $allowed = $config->hosts ?? [$config->organization->domain ?? null];
    if (($config->enabled ?? true) !== true || !is_array($allowed) || !in_array($domain, $allowed, true)) {
        return null;
    }
    $oauth = $config->oauth ?? null;
    if ($resource) {
        if (!$oauth) {
            return null;
        }
        $metadata = (object) [
            'resource' => "https://$domain",
            'resource_name' => $config->organization->name,
            'authorization_servers' => [$oauth->issuer],
        ];
        if (!empty($oauth->scopes_supported)) {
            $metadata->scopes_supported = $oauth->scopes_supported;
        }
        return $metadata;
    }
    $org = (object) array_replace((array) $config->organization, ['domain' => $domain]);
    $poppy = (object) ['protocol_version' => '1.0', 'organization' => $org, 'web' => $config->web ?? new stdClass()];
    if (isset($config->apis)) {
        $poppy->apis = $config->apis;
    }
    if ($oauth) {
        $poppy->auth = (object) array_merge((array) ($config->auth ?? []), ['issuer' => $oauth->issuer]);
        if (isset($oauth->disabled)) {
            $poppy->auth->disabled = $oauth->disabled;
        }
    }
    return $poppy;
}
