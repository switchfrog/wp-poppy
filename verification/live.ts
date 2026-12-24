import assert from "node:assert/strict";
import { execFileSync, spawn, spawnSync } from "node:child_process";
import { once } from "node:events";
import { copyFileSync, mkdirSync, mkdtempSync, rmSync } from "node:fs";
import { createConnection, createServer } from "node:net";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { parseArgs } from "node:util";

const { values, positionals } = parseArgs({
  options: { "plugin-check-only": { type: "boolean" } },
  allowPositionals: true,
});
const checkOnly = values["plugin-check-only"];
const root = resolve(import.meta.dirname, "..");
const poppy = "/.well-known/poppy.json";
const oauth = "/.well-known/oauth-protected-resource";
const organization = { name: "Example", domain: "shop.test" };
const site = mkdtempSync(join(tmpdir(), "poppy-wp-"));
const cli = [
  "--no-color",
  "--exec=ini_set('memory_limit','512M');",
  "--skip-plugins=woocommerce,wordpress-seo",
];

function wp(...args: string[]) {
  const { status, stdout, stderr } = spawnSync("wp", [...cli, ...args], {
    cwd: site,
    encoding: "utf8",
  });
  assert.equal(status, 0, `${args.slice(0, 2).join(" ")}: ${stderr.slice(-600)}`);
  return stdout.trim();
}

function install(local: string) {
  wp("core", "download", "--version=7.2");
  wp("config", "create", "--dbname=wp", "--dbuser=local", "--skip-check", "--skip-salts");
  wp("config", "set", "DISABLE_WP_CRON", "true", "--raw");
  wp("config", "set", "WP_HTTP_BLOCK_EXTERNAL", "true", "--raw");
  const plugins = join(site, "wp-content/plugins");
  const slugs = ["sqlite-database-integration.3.2.1", "plugin-check.2.2.0"];
  if (!checkOnly) slugs.push("woocommerce.11.4.1", "wordpress-seo.29.1", "w3-total-cache.2.11.1");
  for (const slug of slugs) {
    const zip = join(site, `${slug}.zip`);
    execFileSync("curl", [
      "-fsSL",
      `https://downloads.wordpress.org/plugin/${slug}.zip`,
      "-o",
      zip,
    ]);
    execFileSync("unzip", ["-q", zip, "-d", plugins]);
  }
  copyFileSync(
    join(plugins, "sqlite-database-integration/db.copy"),
    join(site, "wp-content/db.php"),
  );
  wp(
    "core",
    "install",
    `--url=http://${local}`,
    "--title=Example",
    "--admin_user=admin",
    "--admin_email=admin@example.test",
    "--skip-email",
  );
  const zip = resolve(positionals[0] ?? "poppy-protocol.zip");
  wp("plugin", "install", zip, "--activate");
  wp("plugin", "is-active", "poppy-protocol");
  wp("plugin", "activate", "plugin-check");
  const report = wp(
    "plugin",
    "check",
    "poppy-protocol",
    // Plugin Check silently skips the readme's "Tested up to" comparison without the version API.
    "--exec=define('WP_ACCESSIBLE_HOSTS','api.wordpress.org');",
    "--require=wp-content/plugins/plugin-check/cli.php",
    "--mode=new",
    "--format=strict-json",
    "--include-low-severity-warnings",
    "--include-low-severity-errors",
  );
  assert.equal(report, "Success: Checks complete. No errors found.");
  console.log("Plugin Check 2.2.0:", report);
}

async function exercise(port: number) {
  const local = `127.0.0.1:${port}`;
  async function request(path: string, host: string, method = "GET") {
    const socket = createConnection(port, "127.0.0.1");
    socket.setTimeout(30000, () => socket.destroy(new Error("HTTP timeout")));
    const form = method === "POST" ? "woocommerce_checkout_update_totals=1" : "";
    socket.write(
      `${method} ${path} HTTP/1.1\r\nHost: ${host}\r\nX-Forwarded-Host: shop.test\r\nConnection: close\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: ${form.length}\r\n\r\n${form}`,
    );
    let raw = "";
    for await (const chunk of socket.setEncoding("utf8")) raw += chunk;
    const boundary = raw.indexOf("\r\n\r\n");
    const [line, ...headers] = raw.slice(0, boundary).split("\r\n");
    const status = Number(line?.split(" ")[1]);
    return {
      status,
      headers: new Headers(
        headers.map((h): [string, string] => [
          h.slice(0, h.indexOf(":")),
          h.slice(h.indexOf(":") + 1),
        ]),
      ),
      body: raw.slice(boundary + 4),
    };
  }

  async function check(path: string, host: string, expected: number, method = "GET") {
    const { status, headers, body } = await request(path, host, method);
    assert.equal(
      status,
      expected,
      `${method} ${path} Host: ${host} returned ${status}: ${body.slice(0, 160)}`,
    );
    assert.equal(headers.get("content-type"), "application/json; charset=utf-8");
    assert.equal(headers.get("cache-control"), "no-store");
    assert.equal(headers.get("x-fixture-cache"), "bypass");
    assert.equal(headers.get("content-security-policy"), "default-src 'self'");
    assert.equal(headers.get("x-content-type-options"), "nosniff");
    assert(!headers.has("location"));
    if (method === "HEAD") {
      assert.equal(body, "");
      return;
    }
    const data = JSON.parse(body);
    if (expected === 404) assert.deepEqual(data, { statusCode: 404 });
    return data;
  }

  async function siteOwned() {
    const { status, headers, body } = await request(oauth, local);
    assert.equal(status, 200);
    assert.deepEqual(JSON.parse(body), { owner: "site" });
    assert(!headers.has("x-fixture-cache"));
  }

  await siteOwned();
  await settings(local);
  for (const path of [`${poppy}/`, `${oauth}/`, "/%2Ewell-known/poppy.json"]) {
    assert.equal((await request(path, local)).status, 404, path);
  }
  wp("plugin", "activate", "wordpress-seo", "w3-total-cache", "woocommerce");
  for (const plugin of ["woocommerce", "wordpress-seo", "w3-total-cache"])
    wp("plugin", "is-active", plugin);
  wp("w3-total-cache", "option", "set", "pgcache.reject.uri", '["/.well-known/*"]', "--type=json");
  wp("w3-total-cache", "option", "set", "pgcache.enabled", "true", "--type=boolean");
  assert.equal(wp("w3-total-cache", "option", "get", "pgcache.enabled", "--type=boolean"), "true");
  assert.equal((await request("/unrelated", "alias.test")).status, 301);
  assert.match(wp("poppy", "configure", JSON.stringify({ organization })), /Success/);
  const failure = spawnSync("wp", [...cli, "poppy", "configure", "{}"], {
    cwd: site,
    encoding: "utf8",
  });
  assert.notEqual(failure.status, 0);
  assert.match(failure.stderr, /organization.name.*Settings → Poppy Discovery/);
  for (const host of ["shop.test", "SHOP.TEST", "Shop.Test:443"]) {
    assert.deepEqual(await check(poppy, host, 200), {
      protocol_version: "1.0",
      organization,
      web: {},
    });
    await check(poppy, host, 200, "HEAD");
    await check(oauth, host, 404);
  }
  await check(`${poppy}?rest_route=/`, "shop.test", 404);
  for (const path of [poppy, oauth])
    await check(`${path}?preview_id=1&preview_nonce=invalid`, "shop.test", 404);
  await check(poppy, "shop.test", 404, "POST");
  const issuer = "https://auth.test";
  const config = {
    organization,
    hosts: ["shop.test", "shop.test:8443", "alias.test"],
    oauth: { issuer, scopes_supported: ["orders:read"] },
  };
  wp("poppy", "configure", JSON.stringify(config));
  assert.deepEqual((await check(poppy, "alias.test", 200)).auth, { issuer });
  assert.deepEqual(await check(oauth, "shop.test:8443", 200), {
    resource: "https://shop.test:8443",
    resource_name: "Example",
    authorization_servers: [issuer],
    scopes_supported: ["orders:read"],
  });
  await check(oauth, "shop.test:443", 200, "HEAD");
  for (const host of [
    "www.shop.test",
    "staging.shop.test",
    "shop.wpengine.com",
    "shop.test.",
    "shop.test:8443:443",
    "",
    "bad..test",
    "shop.test,evil.test",
    "shop.test:0443",
    "shop.test@evil.test",
    "shop.test%00",
    "<b>shop.test",
  ]) {
    for (const path of [poppy, oauth]) await check(path, host, 404);
  }
  for (const path of [
    "/wp-json/",
    "/wp-json/wc/store/v1/products",
    "/robots.txt",
    "/sitemap_index.xml",
  ]) {
    const { status, headers, body } = await request(path, local);
    assert.equal(status, 200, path);
    assert(!headers.has("x-fixture-cache"));
    if (path.startsWith("/wp-json/")) JSON.parse(body);
    else assert.match(body, path === "/robots.txt" ? /User-agent/ : /sitemapindex/);
  }
  assert.match(
    (await request("/.well-known/other", local)).headers.get("location") ?? "",
    /\/en\/login\/$/,
  );
  wp("config", "set", "POPPY_HOSTS", "['other.test']", "--raw");
  await check(poppy, "shop.test", 404);
  assert.equal((await check(poppy, "other.test", 200)).organization.domain, "other.test");
  wp("config", "set", "POPPY_HOSTS", "['shop.test','*']", "--raw");
  await check(poppy, "shop.test", 404);
  wp("config", "delete", "POPPY_HOSTS");
  wp("config", "set", "POPPY_MANAGE_OAUTH_ROUTE", "false");
  await siteOwned();
  await check(poppy, "shop.test", 200);
  wp("config", "set", "POPPY_MANAGE_OAUTH_ROUTE", "false", "--raw");
  await siteOwned();
  wp("config", "delete", "POPPY_MANAGE_OAUTH_ROUTE");
  wp("config", "set", "POPPY_ENABLED", "true");
  await check(poppy, "shop.test", 404);
  wp("config", "set", "POPPY_ENABLED", "false", "--raw");
  await check(oauth, "shop.test", 404);
  wp("plugin", "uninstall", "poppy-protocol", "--deactivate");
  assert.equal(
    wp("eval", "echo get_option('poppy_protocol_settings') === false ? 'removed' : 'present';"),
    "removed",
  );
}

async function settings(local: string) {
  const url = `http://${local}/wp-admin/options-general.php?page=poppy-protocol`;
  const login = (id: number) =>
    wp(
      "eval",
      `echo AUTH_COOKIE.'='.wp_generate_auth_cookie(${id},time()+600,'auth').'; '.LOGGED_IN_COOKIE.'='.wp_generate_auth_cookie(${id},time()+600,'logged_in');`,
    );
  const user = Number(
    wp("user", "create", "reader", "reader@example.test", "--role=subscriber", "--porcelain"),
  );
  assert.equal((await fetch(url, { headers: { cookie: login(user) } })).status, 403);
  const cookie = login(1);
  const load = async () => (await fetch(url, { headers: { cookie } })).text();
  const page = await load();
  assert(page.match(/name="domain"[^>]+/)?.[0].includes(`value="${local}"`));
  const nonce = page.match(/name="_wpnonce" value="([^"]+)"/)?.[1];
  assert(nonce);
  const submit = (domain: string, token: string) =>
    fetch(url, {
      headers: { cookie },
      method: "POST",
      body: new URLSearchParams({
        _wpnonce: token,
        domain,
        company: "100%AB Shop",
        enabled: "on",
        advanced: "{}",
      }),
    });
  assert.equal((await submit(local, "invalid")).status, 403);
  const invalid = await (await submit("bad..test", nonce)).text();
  assert(invalid.includes("organization.domain") && invalid.includes('value="bad..test"'));
  const saved = await (await submit(`https://${local}/`, nonce)).text();
  assert(saved.includes("Settings saved."));
  const result = await (await fetch(`http://${local}${poppy}`)).json();
  assert.deepEqual(result, {
    organization: { name: "100%AB Shop", domain: local },
    protocol_version: "1.0",
    web: {},
  });
  wp("config", "set", "POPPY_MANAGE_OAUTH_ROUTE", "false");
  assert((await load()).includes("POPPY_MANAGE_OAUTH_ROUTE must be a boolean"));
  wp("config", "delete", "POPPY_MANAGE_OAUTH_ROUTE");
}

async function live() {
  const listener = createServer().listen(0, "127.0.0.1");
  await once(listener, "listening");
  const address = listener.address();
  assert(address && typeof address === "object");
  listener.close();
  const local = `127.0.0.1:${address.port}`;
  install(local);
  wp("rewrite", "structure", "/%postname%/");
  const mu = join(site, "wp-content/mu-plugins");
  mkdirSync(mu, { recursive: true });
  copyFileSync(join(root, "verification/companion.php"), join(mu, "companion.php"));
  const server = spawn(
    "php",
    [
      "-d",
      "memory_limit=512M",
      "-d",
      "opcache.enable=0",
      "-S",
      local,
      join(root, "verification/router.php"),
    ],
    { cwd: site, stdio: "ignore" },
  );
  try {
    for (let i = 0; i < 100; ++i) {
      const socket = createConnection(address.port, "127.0.0.1");
      try {
        await once(socket, "connect");
        socket.destroy();
        break;
      } catch {
        await delay(50);
      }
    }
    await exercise(address.port);
    console.log("WordPress HTTP and settings matrix passed");
  } finally {
    server.kill();
  }
}

try {
  if (checkOnly) install("127.0.0.1");
  else await live();
} finally {
  rmSync(site, { recursive: true, force: true });
}
