<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mcp\Application\Service\Endpoint\RequestOrigin;

final class RequestOriginTest extends TestCase
{
    /** @return iterable<string, array{bool, string, string, string, string}> */
    public static function pages(): iterable
    {
        $app = 'https://site.example/';
        yield 'the app itself' => [true, 'https://site.example', 'internal:9507', $app, '*'];
        yield 'the app with its port said' => [true, 'https://Site.example:443', 'internal', $app, '*'];
        yield 'the host it calls, over https' => [true, 'https://museum.example', 'museum.example', $app, '*'];
        yield 'the host and port it calls' => [true, 'https://museum.example:8443', 'museum.example:8443', '', ''];
        yield 'a developer\'s own machine' => [true, 'http://demo.localhost:9507', 'demo.localhost:9507', '', '*'];
        yield 'a developer\'s domain named in the settings' => [true, 'http://demo.semitexa.test', 'demo.semitexa.test', 'http://demo.semitexa.test', '*'];
        yield 'a client named in the settings' => [true, 'http://localhost:6274', 'site.example', $app, 'https://a.example, http://localhost:6274'];

        yield 'a name pointed at this machine' => [false, 'http://evil.example:9507', 'evil.example:9507', $app, '*'];
        yield 'a developer\'s domain nobody named' => [false, 'http://demo.semitexa.test', 'demo.semitexa.test', '', '*'];
        yield 'another site' => [false, 'https://evil.example', 'site.example', $app, '*'];
        yield 'the app over plain http' => [false, 'http://site.example', 'site.example', $app, '*'];
        yield 'another port of the machine' => [false, 'http://localhost:3000', 'localhost:9507', '', '*'];
        yield 'a page without an origin' => [false, 'null', 'site.example', $app, '*'];
        yield 'a host written as a user' => [false, 'https://site.example@evil.example', 'site.example', $app, '*'];
        yield 'a host header written as a user' => [false, 'https://evil.example', 'site.example@evil.example', $app, '*'];
        yield 'a page of an extension' => [false, 'chrome-extension://abcdef', 'abcdef', $app, '*'];
    }

    #[Test]
    #[DataProvider('pages')]
    public function a_page_may_call_only_from_the_site_or_where_the_settings_say(bool $allowed, string $origin, string $host, string $appUrl, string $cors): void
    {
        self::assertSame($allowed, RequestOrigin::isAllowed($origin, $host, $appUrl, $cors));
    }
}
