# Poppy Protocol for WordPress

A WordPress plugin that publishes [Personal Agent Protocol (Poppy 1.0)](https://personalagentprotocol.org/docs/1.0/spec.md) discovery so personal AI agents can find your site, APIs, and OAuth server. It serves `/.well-known/poppy.json` and, when OAuth is configured, [RFC 9728](https://www.rfc-editor.org/rfc/rfc9728) protected-resource metadata at `/.well-known/oauth-protected-resource`.

Dropping a static `poppy.json` file into your web root causes problems in two common WordPress setups: staging clones can end up advertising production metadata, and theme catch-alls answer `/.well-known/oauth-protected-resource` with `200 text/html` where agents expect a JSON `404` when no OAuth server is configured. This plugin checks the incoming `Host` header early on `init` ahead of locale redirects, REST routing, and theme templates, returning uncached JSON for both URLs.

Requires single-site WordPress 6.5+ and PHP 8.1+. WordPress Multisite is not supported because Multisite strips `:80` and `:443` from `HTTP_HOST` before plugins load, hiding whether a request arrived on plain port `80` and breaking Poppy's host and port matching.

## Installation and setup

Download `poppy-protocol.zip` from GitHub Releases (or build it from a git checkout below), upload it under **Plugins → Add New → Upload Plugin**, and activate it.

With WP-CLI from a checkout of this repository:

```sh
git archive --format=zip --prefix=poppy-protocol/ -o poppy-protocol.zip HEAD
wp --path=/var/www/html plugin install "$PWD/poppy-protocol.zip" --activate
```

Until you save settings for the first time, the plugin leaves all requests untouched. Open **Settings → Poppy Discovery** in wp-admin, enter your organization name and public domain (such as `example.com`), and click **Save Changes**, or configure it via WP-CLI:

```sh
wp poppy configure '{"organization":{"name":"Example","domain":"example.com"}}'
```

### Testing locally

Run `wp server --host=127.0.0.1 --port=8080` from your WordPress root and pass your configured `Host` header to `curl`:

```sh
curl -H 'Host: example.com' http://127.0.0.1:8080/.well-known/poppy.json
```

```json
{
  "protocol_version": "1.0",
  "organization": { "name": "Example", "domain": "example.com" },
  "web": {}
}
```

`web: {}` advertises unauthenticated web browsing. Without `oauth` configured, `GET /.well-known/oauth-protected-resource` with `Host: example.com` returns a JSON `404` (`{"statusCode": 404}`), and requests arriving with any unlisted `Host` return a JSON `404` on both paths.

To check host isolation, `HEAD` parity, and `404` responses against `wp server` with [`poppy-conformance`](https://github.com/switchfrog/poppy-conformance) (Node.js 22.18+):

```sh
npx poppy-conformance --url http://127.0.0.1:8080 --host example.com
```

## Configuration

### wp-admin vs. WP-CLI

In **Settings → Poppy Discovery**, the main form inputs control `organization` (`name`, `domain`, optional `logo_uri`) and `enabled`. The **Advanced** JSON textarea below them accepts *only* the optional extra keys (`hosts`, `web`, `apis`, `oauth`, `auth`, and `protocol_version`). Leave `Advanced` empty for guest browsing discovery, or paste an object like:

```json
{
  "hosts": ["example.com", "shop.example.com"],
  "web": {
    "browser_session_endpoint": "https://example.com/session"
  },
  "apis": [
    {
      "type": "openapi",
      "url": "https://example.com/catalog.json",
      "description": "Product catalog"
    }
  ],
  "oauth": {
    "issuer": "https://auth.example.com",
    "scopes_supported": ["catalog:read", "poppy:browser-sign-in"]
  },
  "auth": {
    "scopes": {
      "catalog:read": "Read the product catalog",
      "poppy:browser-sign-in": "Browse the site signed in to your account"
    },
    "scope_hints": {
      "catalog:read": { "changes": "none", "personal_data": false }
    }
  }
}
```

When using `wp poppy configure '<json>'`, pass the complete JSON document including `organization` and optional `enabled`. Invalid JSON or unknown keys fail validation without overwriting your previously saved settings.

```sh
wp poppy configure '{
  "organization": { "name": "Example", "domain": "example.com" },
  "hosts": ["example.com", "shop.example.com"],
  "web": { "browser_session_endpoint": "https://example.com/session" },
  "apis": [
    { "type": "openapi", "url": "https://example.com/catalog.json", "description": "Product catalog" }
  ],
  "oauth": {
    "issuer": "https://auth.example.com",
    "scopes_supported": ["catalog:read", "poppy:browser-sign-in"]
  },
  "auth": {
    "scopes": {
      "catalog:read": "Read the product catalog",
      "poppy:browser-sign-in": "Browse the site signed in to your account"
    },
    "scope_hints": {
      "catalog:read": { "changes": "none", "personal_data": false }
    }
  }
}'
```

`oauth` configures your RFC 9728 authorization server and sets `auth.issuer` in `poppy.json`, whereas `auth` adds human-readable scope descriptions and side-effect hints to `poppy.json`. With the configuration above, requests to `example.com` return:

```jsonc
// GET /.well-known/oauth-protected-resource -> 200
{
  "resource": "https://example.com",
  "resource_name": "Example",
  "authorization_servers": ["https://auth.example.com"],
  "scopes_supported": ["catalog:read", "poppy:browser-sign-in"]
}

// GET /.well-known/poppy.json -> 200
{
  "protocol_version": "1.0",
  "organization": { "name": "Example", "domain": "example.com" },
  "web": { "browser_session_endpoint": "https://example.com/session" },
  // ...apis, plus:
  "auth": {
    "issuer": "https://auth.example.com",
    "scopes": {
      "catalog:read": "Read the product catalog",
      "poppy:browser-sign-in": "Browse the site signed in to your account"
    },
    "scope_hints": {
      "catalog:read": { "changes": "none", "personal_data": false }
    }
  }
}
```

### Field notes

- **Hosts:** `organization.domain` and `hosts` entries must be exact dotted ASCII domains or IPv4 addresses without a scheme or `:443` (use Punycode for international domains, and include non-default ports such as `example.com:8443`). Setting `hosts` replaces the default `[organization.domain]` allowlist, and each response rewrites `organization.domain` and `resource` (`https://<matched-host>`) to whichever allowed host matched the request.
- **Browser sessions and APIs:** `web.browser_session_endpoint` and `oauth.issuer` must be `https://` base URLs with no trailing slash, query string, or fragment; agents append `/authorize` to `browser_session_endpoint`. Set `web.unscoped: true` when browser sign-in grants full account access. For API-only services with no web UI, set `web.disabled: true` alongside at least one `apis` entry (`"openapi"` or `"mcp"`).
- **Disabling sign-in vs. disabling discovery:** `oauth.disabled: true` keeps returning `200` with issuer metadata on both routes and adds `"disabled": true` under `auth` in `poppy.json` so agents don't offer sign-in. Setting `enabled: false` (or unchecking publication in wp-admin) turns off discovery altogether and returns a JSON `404` on both routes.

## `wp-config.php` overrides and staging clones

Managed WordPress hosts such as WP Engine, Kinsta, and Pantheon routinely run `wp search-replace` on `wp_options` when cloning production to staging, rewriting your saved `organization.domain` to the staging hostname. To keep staging or dev clones dark (returning a JSON `404` on both routes), or to pin allowed hosts per environment, define constants above `/* That's all, stop editing! */` in `wp-config.php`:

```php
// wp-config.php (above "/* That's all, stop editing! */")

// Disable discovery on a staging or dev environment:
define('POPPY_ENABLED', false);

// Or override the allowed host list for this environment:
define('POPPY_HOSTS', ['example.com', 'shop.example.com']);

// Leave /.well-known/oauth-protected-resource to another OAuth plugin:
define('POPPY_MANAGE_OAUTH_ROUTE', false);
```

Use PHP booleans and arrays rather than string values.

## Web servers and caching

Both endpoints must resolve at the origin root and reach WordPress's `index.php` front controller. On subdirectory WordPress installs under Apache, make sure your root `.htaccess` routes `/.well-known/poppy.json` and `/.well-known/oauth-protected-resource` to WordPress's `index.php`.

On Nginx, two common server rules get in the way: blocking all dot-prefixed paths without exempting `/.well-known/`, and static `location ~* \.json$` blocks that return `404` when a file isn't on disk instead of routing to PHP:

```nginx
# Inside your Nginx server { ... } block:
location = /.well-known/poppy.json {
    rewrite ^ /index.php last;
}
location = /.well-known/oauth-protected-resource {
    rewrite ^ /index.php last;
}
```

Forward the original `Host` header from your reverse proxy (`X-Forwarded-Host` is ignored). The plugin sets `DONOTCACHEPAGE` and `Cache-Control: no-store` on both routes; if an `advanced-cache.php` drop-in or CDN cache rule runs ahead of `init`, bypass caching on both paths.

## Running the tests

With a global PHPUnit 10 or 11 binary installed (the plugin has no Composer runtime or test dependencies):

```sh
phpunit verification
```

To run the full end-to-end WordPress harness, build `poppy-protocol.zip` as shown under Installation and run `node verification/live.ts` (requires Node 24, WP-CLI, PHP 8.3+ with SQLite and ZIP, `curl`, and `unzip`). It spins up a disposable WordPress instance alongside WooCommerce, Yoast SEO, Plugin Check, and W3 Total Cache.

## License

[GPLv2 or later](LICENSE)
