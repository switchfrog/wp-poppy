<?php

declare(strict_types=1);

namespace PoppyProtocol;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

defined('ABSPATH') || define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../discovery.php';

final class DiscoveryTest extends TestCase {
    private const BASE = '{"organization":{"name":"Company","domain":"shop.test"}}';

    public function testGuestDiscoveryOnlyContainsPublicFields(): void {
        $config = parse_json(self::BASE);
        $config->hosts = ['SHOP.TEST', 'shop.test:8443'];
        $config->enabled = true;
        validate($config);
        $this->assertSame(
            '{"protocol_version":"1.0","organization":{"name":"Company","domain":"shop.test"},"web":{}}',
            json_encode(document($config, 'Shop.Test:443', false))
        );
        $this->assertNull(document($config, 'shop.test', true));
        $this->assertSame('shop.test:8443', document($config, 'SHOP.TEST:8443', false)->organization->domain);
        $this->assertNull(document($config, 'shop.test:8443:443', false));
        $config->enabled = false;
        $this->assertNull(document($config, 'shop.test', false));
    }

    public function testApiOnlyWithIssuerAndNoSignIn(): void {
        $config = parse_json(self::BASE);
        $config->hosts = ['api.test:8443'];
        $config->web = (object) ['disabled' => true];
        $config->apis = [(object) ['type' => 'mcp', 'url' => 'https://api.test/mcp', 'description' => 'Catalog']];
        $config->oauth = (object) ['issuer' => 'https://auth.test/issuer', 'disabled' => true, 'scopes_supported' => ['catalog:read']];
        validate($config);
        $doc = document($config, 'api.test:8443', false);
        $this->assertEquals((object) ['issuer' => 'https://auth.test/issuer', 'disabled' => true], $doc->auth);
        $this->assertSame($config->apis, $doc->apis);
        $this->assertEquals((object) [
            'resource' => 'https://api.test:8443',
            'resource_name' => 'Company',
            'authorization_servers' => ['https://auth.test/issuer'],
            'scopes_supported' => ['catalog:read'],
        ], document($config, 'api.test:8443', true));
        $this->assertNull(document($config, 'shop.test', true));
    }

    public function testIssuerKeepsItsExactDefaultPort(): void {
        $config = parse_json(self::BASE);
        $issuer = 'https://auth.test:443/tenant';
        $config->oauth = (object) ['issuer' => $issuer];
        $this->assertSame($issuer, document($config, 'shop.test', false)->auth->issuer);
        $this->assertSame([$issuer], document($config, 'shop.test', true)->authorization_servers);
        $this->expectExceptionMessage('oauth.issuer');
        validate($config);
    }

    public function testScopeMetadata(): void {
        $config = parse_json(self::BASE);
        $config->protocol_version = '1.0';
        $config->oauth = (object) ['issuer' => 'https://auth.test', 'scopes_supported' => []];
        $config->auth = parse_json('{"scopes":{"read":"See orders"},"scope_hints":{"read":{"changes":"none","personal_data":true}}}');
        validate($config);
        $this->assertObjectNotHasProperty('scopes_supported', document($config, 'shop.test', true));
        $auth = document($config, 'shop.test', false)->auth;
        $this->assertSame('See orders', $auth->scopes->read);
        $this->assertTrue($auth->scope_hints->read->personal_data);
        $this->assertSame('https://auth.test', $auth->issuer);
        $config->oauth->scopes_supported = ['read', 'read', 'write'];
        validate($config);
        $this->assertSame(['read', 'write'], document($config, 'shop.test', true)->scopes_supported);
    }

    public static function invalidFields(): iterable {
        yield ['{"organization":{"name":" "}}', 'organization.name'];
        yield ['{"organization":{"name":"Example"}}', 'organization.domain'];
        yield ['{"organization":{"name":"Example","domain":"shop.test","logo_uri":"http://shop.test/l"}}', 'organization.logo_uri'];
        yield ['{"enabled":"true"}', 'enabled'];
        yield ['{"protocol_version":"1.1"}', 'poppy'];
        yield ['{"hosts":null}', 'poppy'];
        yield ['{"hosts":{}}', 'hosts'];
        yield ['{"web":[]}', 'web'];
        yield ['{"web":{"disabled":true}}', 'web.disabled'];
        yield ['{"web":{"unscoped":true}}', 'web.unscoped'];
        yield ['{"web":{"browser_session_endpoint":"https://site.test/join?q"}}', 'browser_session_endpoint'];
        yield ['{"web":{"disabled":true,"browser_session_endpoint":"https://site.test/join"}}', 'web.disabled'];
        yield ['{"apis":[{"type":"graphql"}]}', 'apis.0.type'];
        yield ['{"apis":[{"type":"openapi","url":"https://user@site.test"}]}', 'apis.0.url'];
        yield ['{"apis":[{"type":"mcp","url":"https://api.test","description":""}]}', 'apis.0.description'];
        yield ['{"oauth":{"issuer":"https://bad..test"}}', 'oauth.issuer'];
        yield ['{"oauth":{"issuer":"https://auth.test#"}}', 'oauth.issuer'];
        yield ['{"oauth":{"issuer":"https://auth.test","disabled":1}}', 'oauth.disabled'];
        yield ['{"oauth":{"issuer":"https://auth.test","scopes_supported":["bad scope"]}}', 'scopes_supported.0'];
        yield ['{"oauth":{"issuer":"https://auth.test","secret":"invalid"}}', 'oauth'];
        yield ['{"oauth":{"issuer":"https://999.999.999.999"}}', 'oauth.issuer'];
        yield ['{"oauth":{"issuer":"https://auth.test/[bad]"}}', 'oauth.issuer'];
        yield ['{"oauth":{"issuer":"https://auth.test/"} }', 'oauth.issuer'];
        yield ['{"oauth":{"issuer":"https://auth.test"},"auth":{"scopes":[]}}', 'auth.scopes'];
        yield ['{"oauth":{"issuer":"https://auth.test"},"auth":{"scopes":{"bad name":"read"}}}', 'auth.scopes'];
        yield ['{"oauth":{"issuer":"https://auth.test"},"auth":{"scope_hints":{"read":{"changes":"some","personal_data":true}}}}', 'auth.scope_hints'];
        yield ['{"oauth":{"issuer":"https://auth.test"},"auth":{"scope_hints":{"read":{"changes":"none","personal_data":"false"}}}}', 'auth.scope_hints'];
        foreach (['', '*.test', 'localhost', 'bad..test', 'shop.test.', 'shop.test:443', 'shop.test:0',
            '999.999.999.999', '256.1.1.1', '01.2.3.4', '1.2',
            'shop.test:01', 'shop.test:65536', 'shop.test:8443:443', 'shop.test/', '-bad.test', "shop.test\n",
            'https://shop.test', 'a@shop.test', str_repeat('a', 64) . '.test', true] as $bad) {
            yield [json_encode(['hosts' => ['shop.test', $bad]]), 'hosts.1'];
        }
    }

    #[DataProvider('invalidFields')]
    public function testInvalidFieldIsActionable(string $json, string $path): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($path);
        validate((object) array_replace((array) parse_json(self::BASE), (array) parse_json($json)));
    }

    public function testMissingOrganization(): void {
        $this->expectExceptionMessage('Set organization.name and organization.domain');
        validate(parse_json('{}'));
    }
}
