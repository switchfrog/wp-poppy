# Poppy Protocol for WordPress

Publish [Personal Agent Protocol (Poppy 1.0)](https://personalagentprotocol.org/docs/1.0/spec) discovery for AI agents on your own site. No service, account, tracking, or client script. Requires single-site WordPress 6.5+ and PHP 8.1+. Multisite strips ports 80 and 443 before plugins load and is not supported.

## Quick start

Before directory publication, build the ZIP from a standalone checkout and install in one command. Replace `/path/to/wordpress` with your site root:

```sh
git archive --format=zip --prefix=poppy-protocol/ -o poppy-protocol.zip HEAD && wp --path=/path/to/wordpress plugin install "$PWD/poppy-protocol.zip" --activate
```

Already have the ZIP? Use **Plugins → Add New → Upload Plugin**, then activate.

In **Settings → Poppy Discovery**, confirm your organization name and public domain (for example, `example.com`) and save. Activation alone leaves existing routes untouched.

**Already publishing OAuth metadata?** Set `define('POPPY_MANAGE_OAUTH_ROUTE', false);` in `wp-config.php` **before saving**. Your handler then owns that path, including its host and cache policy.

To test locally, run `wp server --host=127.0.0.1 --port=8080` from your WordPress root and use the same domain in the Host header:

```sh
curl -i -H 'Host: example.com' http://127.0.0.1:8080/.well-known/poppy.json
curl -i -H 'Host: example.com' http://127.0.0.1:8080/.well-known/oauth-protected-resource
```

Expect **200** with `{"protocol_version":"1.0","organization":{"name":"Example","domain":"example.com"},"web":{}}` for a company named Example, then **404** JSON because there's no issuer. Use HTTPS in production. An unlisted host gets 404 on both paths.

## Configuration

`wp poppy configure` replaces the same settings as the form. It rejects invalid settings without replacing the last valid configuration.

```sh
wp poppy configure '{"organization":{"name":"Example","domain":"example.com"}}'
```

| Field | Default | Meaning |
| --- | --- | --- |
| `organization` | Required | `name`, exact `domain`, optional HTTPS `logo_uri` |
| `protocol_version` | `"1.0"` | No other version accepted |
| `enabled` | `true` | Publish managed documents |
| `hosts` | `[organization.domain]` | Replacement allowlist; `[]` denies all |
| `web` | `{}` | Signed-out browsing; optional `disabled`, `browser_session_endpoint`, `unscoped` |
| `apis` | Omitted | List of `type` (`openapi` or `mcp`), HTTPS `url`, `description` |
| `oauth` | Omitted | HTTPS `issuer`, optional `disabled` and `scopes_supported` token list |
| `auth` | Omitted | `scopes` descriptions and `scope_hints` keyed by scope name, alongside `oauth` |
| `POPPY_MANAGE_OAUTH_ROUTE` | `true` | Boolean in `wp-config.php` only |

The form's **Advanced** box takes the optional `hosts`, `web`, `apis`, `oauth`, `auth` and `protocol_version` fields. Only describe services you already provide:

```json
{
  "apis": [
    { "type": "openapi", "url": "https://example.com/catalog.json", "description": "Product catalog" }
  ],
  "web": { "browser_session_endpoint": "https://example.com/session" },
  "oauth": {
    "issuer": "https://auth.example.com",
    "scopes_supported": ["catalog:read", "poppy:browser-sign-in"]
  },
  "auth": {
    "scopes": {
      "catalog:read": "Read the catalog",
      "poppy:browser-sign-in": "Use the site signed in with the access you approve"
    },
    "scope_hints": { "catalog:read": { "changes": "none", "personal_data": false } }
  }
}
```

APIs must accept `Poppy-Session`. Use `web.disabled: true` only with an API and no browser join. Join and issuer URLs must be HTTPS bases without explicit `:443`, a trailing slash, query or fragment. Agents append `/authorize` to the join URL. Signed-in browser join requires `poppy:browser-sign-in`; `web.unscoped: true` signals full account access. This plugin does **not** implement those endpoints, verify sessions or detect agents.

`oauth` publishes `auth.issuer` and [RFC 9728](https://www.rfc-editor.org/rfc/rfc9728) metadata with `resource` exactly `https://<matched-host>` and `authorization_servers` containing the issuer. The issuer must list every such origin in its `protected_resources`; no trailing slash. If your site owns the route, keep its metadata consistent. Use `oauth.disabled: true` to retain issuer identity without sign-in. Omit `oauth` for no issuer. Never include secrets.

## Deployment

Only exact dotted hosts match, ignoring case and a single incoming `:443`. Include any other port. A copied site on `www`, staging, WP Engine, Pantheon or Kinsta preview domains won't answer unless you explicitly list that host. Each allowed host gets its own `organization.domain`. Keep the original `Host` at your proxy; `X-Forwarded-Host` is ignored.

To replace the allowlist on one deployment, before WordPress loads in `wp-config.php`:

```php
define('POPPY_HOSTS', ['example.com', 'shop.example.com']);
```

To switch off managed discovery instead:

```php
define('POPPY_ENABLED', false);
```

Use native PHP arrays and booleans, not environment strings. Invalid `POPPY_ENABLED` or `POPPY_HOSTS` disables managed discovery. A mistyped `POPPY_MANAGE_OAUTH_ROUTE` leaves OAuth to the site and shows an admin error without disabling `poppy.json`. If a preview shares the production Host, disable discovery there explicitly.

Route the exact origin-root paths to the front controller, even for subdirectory installs. The plugin answers at `init` priority -100, before locale redirects, REST, `send_headers` and templates. GET and HEAD only, no query strings. Both managed routes set `DONOTCACHEPAGE` and `Cache-Control: no-store`. Exclude them from earlier `advanced-cache.php` drop-ins, static exports, redirects and CDN caches. Purge old responses when changing policy. Apply required site-wide security headers at the server. Other plugins can still set cookies at shutdown.

## Troubleshooting

- **404 or HTML:** Check publication, `wp-config.php`, Host and port. Confirm your web server forwards dot paths and `.json` files to WordPress. Remove physical files and bypass edge caches. Missing OAuth is an intentional JSON 404.
- **429:** Check your WAF, CDN or security plugin rate limits on these two paths. Retry after the advertised interval; a rate limit does not mean there's no issuer.

## Verification

`phpunit verification` tests the protocol rules. From the standalone checkout, build the ZIP above and run `node verification/live.ts`. This needs Node 24, WP-CLI 3.0.1, PHP 8.3 with SQLite and ZIP, curl and unzip. It creates a disposable WordPress site with WooCommerce, Yoast SEO, Plugin Check and W3 Total Cache. See [CI](.github/workflows/ci.yml) for the exact tool versions.

[GPLv2 or later](LICENSE).
