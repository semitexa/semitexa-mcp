<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Mcp\Application\Service\Endpoint\CallerToolProvider;
use Semitexa\Mcp\Application\Service\McpServer;
use Semitexa\Mcp\Domain\Model\McpCaller;

require_once __DIR__ . '/EndpointFixtures.php';

/**
 * What one caller of POST /mcp sees and may call, through the JSON-RPC server
 * the endpoint builds. The shop tool's module is mapped to tenant a; the notes
 * tool's module ships with a package; the restart tool is operatorOnly.
 */
final class CallerToolProviderTest extends TestCase
{
    private const MODULE_OF = [
        EndpointShopTool::class => ['name' => 'Shop', 'packaged' => false],
        EndpointNotesTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointOperatorTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointWebTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointBrokenTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointFailingCheckTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointLongNameTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointMemberTool::class => ['name' => 'Notes', 'packaged' => true],
    ];

    /** @param list<class-string> $extra */
    private function server(?string $tenant, array $extra = [], ?string $owner = null): McpServer
    {
        $tools = (new ToolRegistry())->fromClasses([
            EndpointShopTool::class,
            EndpointNotesTool::class,
            EndpointOperatorTool::class,
            EndpointWebTool::class,
            ...$extra,
        ]);

        return new McpServer([new CallerToolProvider(
            caller: new McpCaller('cred-1', $tenant, $owner),
            surfaceTools: $tools,
            scope: new ToolTenantScope(
                moduleOf: static fn (string $class): ?array => self::MODULE_OF[$class] ?? null,
                tenantsOf: static fn (string $module): array => $module === 'Shop' ? ['a'] : [],
            ),
            instantiate: static fn (string $class): object => new $class(),
            requestTenantId: $tenant ?? 'default',
            apps: new AppCatalog(classes: []),
            rule: new AppAccessRule(),
            siteId: $tenant ?? '',
        )]);
    }

    /** @return list<string> */
    private static function listed(McpServer $server): array
    {
        $tools = self::dig($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), 'result', 'tools');
        self::assertIsArray($tools, 'tools/list answered with a result');
        $names = [];
        foreach ($tools as $tool) {
            $name = self::dig($tool, 'name');
            self::assertIsString($name);
            $names[] = $name;
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function call(McpServer $server, string $name, array $arguments = []): mixed
    {
        return $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
    }

    /** One value deep in a decoded answer, or null when any step is missing. */
    private static function dig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $key = ctype_digit($key) ? (int) $key : $key;
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    #[Test]
    public function the_operator_lists_every_mcp_tool_and_no_web_only_one(): void
    {
        self::assertSame(['server-restart', 'shared-notes', 'shop-orders'], self::listed($this->server(null)));
    }

    #[Test]
    public function a_tenant_lists_its_own_module_and_packaged_tools_never_an_operator_only_one(): void
    {
        self::assertSame(['shared-notes', 'shop-orders'], self::listed($this->server('a')));
    }

    #[Test]
    public function another_tenant_does_not_list_a_tool_mapped_to_someone_else(): void
    {
        self::assertSame(['shared-notes'], self::listed($this->server('b')));
    }

    #[Test]
    public function a_call_runs_on_the_mcp_surface_as_the_credential_in_its_tenant(): void
    {
        $answer = self::call($this->server('a'), 'shop-orders', ['limit' => 5]);

        self::assertSame([['type' => 'text', 'text' => 'mcp|cred-1|a']], self::dig($answer, 'result', 'content'));
        self::assertFalse(self::dig($answer, 'result', 'isError'));
    }

    #[Test]
    public function a_tool_the_caller_cannot_see_cannot_be_called_by_its_name(): void
    {
        foreach ([['b', 'shop-orders'], ['a', 'server-restart'], [null, 'web-only']] as [$tenant, $name]) {
            $answer = self::call($this->server($tenant), $name);
            self::assertSame(McpServer::INVALID_PARAMS, self::dig($answer, 'error', 'code'), "$name for " . ($tenant ?? 'the operator'));
        }
    }

    #[Test]
    public function a_failing_tool_tells_the_caller_a_reference_never_the_exception(): void
    {
        $answer = self::call($this->server('a', [EndpointBrokenTool::class]), 'shop-broken');
        $text = self::dig($answer, 'result', 'content', '0', 'text');

        self::assertTrue(self::dig($answer, 'result', 'isError'));
        self::assertIsString($text);
        self::assertMatchesRegularExpression('/^"shop-broken" failed \(ref [0-9a-f]{12}\)\.$/', $text);
        self::assertStringNotContainsString('SQLSTATE', $text);
    }

    /** A tool's failure kept its text and lost its data: Cloud's failing files had to be read out of prose. */
    #[Test]
    public function a_tool_that_reports_a_failure_keeps_its_structured_content(): void
    {
        $answer = self::call($this->server('a', [EndpointFailingCheckTool::class]), 'shop-check');

        self::assertTrue(self::dig($answer, 'result', 'isError'));
        self::assertSame('2 files fail the check.', self::dig($answer, 'result', 'content', '0', 'text'));
        self::assertSame(['failing' => ['src/A.php', 'src/B.php']], self::dig($answer, 'result', 'structuredContent'));
    }

    /** CodeRabbit on #12: an empty structured value is an empty object, not "none". */
    #[Test]
    public function an_empty_structured_failure_is_sent_as_an_empty_object(): void
    {
        $answer = self::call($this->server('a', [EndpointFailingCheckTool::class]), 'shop-check', ['empty' => true]);

        self::assertTrue(self::dig($answer, 'result', 'isError'));
        self::assertSame('{}', json_encode(self::dig($answer, 'result', 'structuredContent')));
    }

    #[Test]
    public function one_tool_mcp_cannot_name_leaves_the_others_listed(): void
    {
        self::assertSame(['server-restart', 'shared-notes', 'shop-orders'], self::listed($this->server(null, [EndpointLongNameTool::class])));
    }

    /**
     * A personal access token is its account: only what a site's members may use, every call
     * recorded as the account's, and a staff tool cannot be called by guessing its name (Fable, api#48).
     */
    #[Test]
    public function a_personal_token_sees_only_member_tools_and_acts_as_its_account(): void
    {
        $server = $this->server('a', [EndpointMemberTool::class], owner: 'alice');

        self::assertSame(['my-notes'], self::listed($server));
        self::assertSame('alice|a', self::dig(self::call($server, 'my-notes'), 'result', 'content', '0', 'text'));
        self::assertSame(McpServer::INVALID_PARAMS, self::dig(self::call($server, 'shop-orders'), 'error', 'code'), 'a staff tool is no tool for it');

        // A service credential of the same site still sees the staff tools.
        self::assertSame(['my-notes', 'shared-notes', 'shop-orders'], self::listed($this->server('a', [EndpointMemberTool::class])));
    }
}
