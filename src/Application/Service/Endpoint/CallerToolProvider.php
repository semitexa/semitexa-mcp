<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Service\Endpoint;

use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Mcp\Domain\Contract\McpToolProviderInterface;
use Semitexa\Mcp\Domain\Model\McpCaller;
use Semitexa\Mcp\Domain\Model\McpTool;
use Semitexa\Mcp\Domain\Model\McpToolResult;

/**
 * The tools one caller of POST /mcp may see and call, built per request.
 *
 * Only tools whose surfaces include `mcp`, only those the caller's tenant may
 * see ({@see ToolTenantScope}: operatorOnly ones for the operator alone), and
 * only {@see ToolInterface} tools: a console-command tool runs in the CLI,
 * which a web request does not reach.
 *
 * A call is looked up in the same filtered list, so a tool the caller cannot
 * see cannot be called by guessing its name.
 */
final class CallerToolProvider implements McpToolProviderInterface
{
    public const SURFACE = 'mcp';

    /** @var array<string, ToolDefinition>|null by MCP name */
    private ?array $visible = null;

    /**
     * @param list<ToolDefinition> $surfaceTools every tool on the mcp surface, operatorOnly ones too
     *        (ToolRegistry::forSurface('mcp', includeOperatorOnly: true)): the scope decides
     * @param \Closure(class-string): object $instantiate builds a tool with its injections
     */
    public function __construct(
        private readonly McpCaller $caller,
        private readonly array $surfaceTools,
        private readonly ToolTenantScope $scope,
        private readonly \Closure $instantiate,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        return array_values(array_map(
            static fn (ToolDefinition $tool): McpTool => new McpTool(
                name: $tool->mcpName(),
                description: $tool->description(),
                inputSchema: $tool->inputSchema,
                title: $tool->title,
                readOnly: $tool->readOnly,
                destructive: $tool->destructive,
                idempotent: $tool->idempotent,
                openWorld: $tool->openWorld,
            ),
            $this->visible(),
        ));
    }

    /** @param array<string, mixed> $arguments */
    public function call(string $name, array $arguments): McpToolResult
    {
        $tool = $this->visible()[$name] ?? null;
        if ($tool === null) {
            return McpToolResult::error(sprintf('No tool "%s".', $name));
        }

        $instance = ($this->instantiate)($tool->class);
        if (!$instance instanceof ToolInterface) {
            return McpToolResult::error(sprintf('"%s" cannot be called here.', $name));
        }

        $result = $instance->call($arguments, new ToolCall(
            surface: self::SURFACE,
            actorId: $this->caller->id,
            tenantId: $this->caller->tenantId,
        ));
        if ($result->isError) {
            return McpToolResult::error($result->text);
        }

        return $result->structured !== null ? McpToolResult::json($result->structured) : McpToolResult::text($result->text);
    }

    /** @return array<string, ToolDefinition> */
    private function visible(): array
    {
        if ($this->visible !== null) {
            return $this->visible;
        }

        $onSurface = array_values(array_filter(
            $this->surfaceTools,
            static fn (ToolDefinition $tool): bool => $tool->isOn(self::SURFACE),
        ));
        // A null tenant is the operator: every tool. A tenant never sees an operatorOnly one.
        $tools = $this->scope->visibleTo($onSurface, $this->caller->tenantId);
        $visible = [];
        foreach ($tools as $tool) {
            if ($tool->command === null && is_subclass_of($tool->class, ToolInterface::class)) {
                $visible[$tool->mcpName()] = $tool;
            }
        }

        return $this->visible = $visible;
    }
}
