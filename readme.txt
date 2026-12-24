=== Poppy Protocol ===
Tags: poppy, personal-agent-protocol, agent-discovery, ai-agents, oauth
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Serve Personal Agent Protocol discovery at /.well-known/poppy.json and optional RFC 9728 OAuth protected resource metadata from WordPress.

== Description ==

Tell personal agents where to find your website, APIs and existing OAuth issuer. No account, hosted service, tracking script or outbound request is needed.

* Serve `/.well-known/poppy.json` as JSON on your exact public domain.
* Keep unlisted previews and staging copies private from discovery.
* Return JSON 404 at `/.well-known/oauth-protected-resource` until you configure an issuer.

Only publish capabilities you already provide. This plugin does not authenticate agents, start sessions, implement OAuth or control access to pages. The settings are public metadata: never enter credentials.

== Installation ==

Requires single-site WordPress. Multisite strips ports 80 and 443 before plugins load.

1. Install and activate Poppy Protocol.
2. In Settings > Poppy Discovery, enter your organization name and exact domain, then save.
3. Visit `https://example.com/.well-known/poppy.json` on that domain. Use HTTPS in production.

Route both paths at the origin root to WordPress and exclude them from page and CDN caches. Remove conflicting static files. If another plugin serves OAuth metadata, set `define( 'POPPY_MANAGE_OAUTH_ROUTE', false );` in wp-config.php before saving your first configuration.

== Frequently Asked Questions ==

= Why do I see a 404? =

Check the publication checkbox, the incoming Host including any non-default port and deployment constants. An unlisted www subdomain is a different host. Missing OAuth metadata is expected without an issuer.

= What goes in Advanced? =

An optional JSON object, for example `{"oauth":{"issuer":"https://auth.example.com"}}`. Your issuer must publish the site origin in protected_resources. You can also declare hosts, web and APIs. See the [Poppy specification](https://personalagentprotocol.org/docs/1.0/spec) for their meaning.

= Can I disable publication at deployment? =

Set `define( 'POPPY_ENABLED', false );` in wp-config.php and purge caches. Delete the plugin to remove the current site's settings.

== Changelog ==

= 1.0.0 =
* Initial release with guest discovery, optional APIs and OAuth metadata, host isolation, settings and WP-CLI.
