<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Pipeline\RequiresScopeListener;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Exception\AccessDeniedException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Mcp\Application\Handler\PayloadHandler\McpEndpointHandler;
use Semitexa\Mcp\Application\Payload\Request\McpEndpointPayload;
use Semitexa\Mcp\Domain\Contract\McpCallerResolverInterface;
use Semitexa\Mcp\Domain\Contract\McpIntroductionInterface;
use Semitexa\Mcp\Domain\Model\McpCaller;
use Semitexa\Mcp\Domain\Model\McpIntroduction;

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

    /** One app may answer for several sites, and the door is only where the setting puts it. */
    #[Test]
    public function the_endpoint_is_on_every_site_on_none_or_on_those_named(): void
    {
        $sites = ['cloud', 'museum', 'default'];
        foreach ([
            'on' => [true, true, true], 'off' => [false, false, false], '' => [false, false, false],
            'cloud' => [true, false, false], ' Cloud , default' => [true, false, true], 'on,cloud' => [true, false, false],
        ] as $setting => $served) {
            putenv('MCP_ENDPOINT=' . $setting);
            self::assertSame($served, array_map(McpEndpointPayload::isServedOn(...), $sites), "'{$setting}'");
        }
    }

    #[Test]
    public function the_project_names_its_server_and_tells_the_agent_how_to_work(): void
    {
        $cloud = new class implements McpIntroductionInterface {
            public function introduce(string $tenantId): ?McpIntroduction
            {
                return $tenantId === 'default' ? new McpIntroduction('Example Cloud', 'Create, write, verify, deploy.', '3') : null;
            }
        };
        $said = $this->post('initialize', [], $cloud)->getContent();
        self::assertStringContainsString('"serverInfo":{"name":"Example Cloud","version":"3"},"instructions":"Create, write, verify, deploy."', $said);

        $unnamed = $this->post('initialize', [])->getContent();
        self::assertStringContainsString('"serverInfo":{"name":"semitexa","version":"1"}}', $unnamed);
        $elsewhere = new class implements McpIntroductionInterface {
            public function introduce(string $tenantId): ?McpIntroduction
            {
                return null;
            }
        };
        self::assertSame($unnamed, $this->post('initialize', [], $elsewhere)->getContent(), 'nothing to say of this site');
    }

    /** The tools work without a name, so a mistake in the project's words must not keep every agent out. */
    #[Test]
    public function an_introduction_that_fails_is_logged_and_the_server_keeps_its_plain_name(): void
    {
        $log = $this->createMock(LoggerInterface::class);
        $log->expects(self::once())->method('error')->with(self::stringContains('no such product'));
        StaticLoggerBridge::set($log);
        try {
            $answer = $this->post('initialize', [], new class implements McpIntroductionInterface {
                public function introduce(string $tenantId): never
                {
                    throw new \RuntimeException('no such product');
                }
            });
        } finally {
            StaticLoggerBridge::reset();
        }

        self::assertSame(200, $answer->getStatusCode());
        self::assertSame($this->post('initialize', [])->getContent(), $answer->getContent());
    }

    /** A project's resolver chooses among the credentials the scope lets in, and is asked of nobody else. */
    #[Test]
    public function a_projects_own_resolver_lets_in_fewer_credentials_and_nobody_the_scope_keeps_out(): void
    {
        $callers = new class implements McpCallerResolverInterface {
            /** @var list<string> */
            public array $asked = [];

            public function resolve(?AuthResult $auth): ?McpCaller
            {
                $id = $auth?->user?->getId() ?? '';
                $this->asked[] = $id;

                return $id === 'banned' ? null : new McpCaller($id, 'site');
            }
        };
        $credential = static fn (string $id, string ...$scopes): AuthResult => AuthResult::successAsService(new MachinePrincipal(
            new MachineCredential(id: $id, clientName: 'agent', secretHash: 'x', scopes: array_values($scopes), tenantId: 'site'),
        ));
        $member = new class implements AuthenticatableInterface {
            public function getId(): string
            {
                return 'member';
            }

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): string
            {
                return 'member';
            }
        };

        self::assertSame('This route needs a machine credential.', $this->ask($callers, AuthResult::successAsUser($member)));
        self::assertSame('This route needs a machine credential.', $this->ask($callers, null));
        self::assertSame('This credential lacks the scope mcp.', $this->ask($callers, $credential('orders', 'orders:read')));
        self::assertSame([], $callers->asked, 'the scope refused them first');

        self::assertSame('403 This credential may not use this endpoint.', $this->ask($callers, $credential('banned', 'mcp')));
        self::assertStringStartsWith('200 {"jsonrpc":"2.0","id":1,"result":', $this->ask($callers, $credential('agent', 'mcp')));
        self::assertSame(['banned', 'agent'], $callers->asked);
    }

    /** What the caller reads: the scope check's refusal, as the pipeline runs it, or the endpoint's answer. */
    private function ask(McpCallerResolverInterface $callers, ?AuthResult $auth): string
    {
        $context = new RequestPipelineContext(
            new McpEndpointPayload(),
            DiscoveredRoute::fromArray(['path' => '/mcp', 'methods' => ['POST'], 'class' => McpEndpointPayload::class]),
            new Request('POST', '/mcp', [], [], [], [], []),
        );
        $context->authResult = $auth;
        try {
            (new RequiresScopeListener())->handle($context);
        } catch (AccessDeniedException $refused) {
            return $refused->getMessage();
        }
        [$userBefore, $resultBefore] = [AuthContextStore::getUser(), AuthContextStore::getResult()];
        AuthContextStore::clear();
        if ($auth !== null) {
            AuthContextStore::setResult($auth);
        }
        try {
            $answer = $this->post('ping', [], null, $callers);
        } finally {
            AuthContextStore::clear();
            if ($userBefore !== null) {
                AuthContextStore::setUser($userBefore);
            }
            if ($resultBefore !== null) {
                AuthContextStore::setResult($resultBefore);
            }
        }

        return $answer->getStatusCode() . ' ' . $answer->getContent();
    }

    /** @param array<string, string> $headers */
    private function post(string $method, array $headers, ?McpIntroductionInterface $introduction = null, ?McpCallerResolverInterface $callers = null): ResourceResponse
    {
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method]);
        CurrentRequestStore::set(new Request('POST', '/mcp', ['Host' => 'site.example', ...$headers], [], [], [], [], $body));

        $handler = new McpEndpointHandler();
        if ($introduction !== null) {
            (new \ReflectionProperty($handler, 'introduction'))->setValue($handler, $introduction);
        }
        foreach ([
            'callers' => $callers ?? new class implements McpCallerResolverInterface {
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
