<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Mcp\Application\Handler\PayloadHandler\McpEndpointHandler;
use Semitexa\Mcp\Application\Payload\Request\McpEndpointPayload;
use Semitexa\Mcp\Domain\Contract\McpCallerResolverInterface;
use Semitexa\Mcp\Domain\Model\McpCaller;

/** What POST /mcp says to the headers of Streamable HTTP: Origin and MCP-Protocol-Version. */
final class McpEndpointRequestTest extends TestCase
{
    private const array SETTINGS = ['MCP_ENDPOINT' => 'on', 'APP_URL' => 'https://site.example', 'CORS_ALLOW_ORIGIN' => '*'];

    /** @var array<string, string|false> */
    private array $before = [];

    private ?Request $requestBefore = null;

    protected function setUp(): void
    {
        $this->requestBefore = CurrentRequestStore::get();
        foreach (self::SETTINGS as $name => $value) {
            $this->before[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        CurrentRequestStore::clear();
        if ($this->requestBefore !== null) {
            CurrentRequestStore::set($this->requestBefore);
        }
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function a_page_on_another_site_is_refused_and_an_agent_or_the_site_itself_is_answered(): void
    {
        self::assertSame(403, $this->post('ping', ['Origin' => 'https://evil.example'])->getStatusCode());
        self::assertSame(403, $this->post('ping', ['origin' => 'null'])->getStatusCode());
        self::assertSame(200, $this->post('ping', ['Origin' => 'https://site.example'])->getStatusCode());
        self::assertSame(200, $this->post('ping', [])->getStatusCode());
    }

    #[Test]
    public function a_version_this_server_does_not_speak_is_a_bad_request_except_while_agreeing_on_one(): void
    {
        $refused = $this->post('ping', ['MCP-Protocol-Version' => '2099-01-01']);
        self::assertSame(400, $refused->getStatusCode());
        self::assertSame('This server speaks MCP 2025-11-25, 2025-06-18, 2025-03-26, 2024-11-05.', $refused->getContent());

        self::assertSame(200, $this->post('ping', ['MCP-Protocol-Version' => '2025-11-25'])->getStatusCode());
        $agreed = $this->post('initialize', ['MCP-Protocol-Version' => '2099-01-01']);
        self::assertSame(200, $agreed->getStatusCode());
        self::assertStringContainsString('"protocolVersion":"2025-11-25"', $agreed->getContent());
    }

    /** @param array<string, string> $headers */
    private function post(string $method, array $headers): ResourceResponse
    {
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method]);
        CurrentRequestStore::set(new Request('POST', '/mcp', ['Host' => 'site.example', ...$headers], [], [], [], [], $body));

        $handler = new McpEndpointHandler();
        foreach ([
            'callers' => new class implements McpCallerResolverInterface {
                public function resolve(?AuthResult $auth): McpCaller
                {
                    return new McpCaller('credential', 'site');
                }
            },
            'container' => new class implements ContainerInterface {
                public function get(string $id): never
                {
                    throw new \LogicException($id . ' is not asked for here.');
                }

                public function has(string $id): bool
                {
                    return false;
                }
            },
            'tenantContextStore' => new class implements TenantContextStoreInterface {
                public function get(): TenantContextInterface
                {
                    throw new \LogicException('No tenant here.');
                }

                public function tryGet(): ?TenantContextInterface
                {
                    return null;
                }

                public function set(TenantContextInterface $context): void
                {
                }

                public function clear(): void
                {
                }
            },
        ] as $property => $value) {
            (new \ReflectionProperty($handler, $property))->setValue($handler, $value);
        }

        return $handler->handle(new McpEndpointPayload(), new ResourceResponse());
    }
}
