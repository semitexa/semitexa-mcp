<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Service\Endpoint;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Tool\ToolAudience;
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
 *
 * A tool runs in the request's tenant: ToolCall::$tenantId is the tenant the
 * request resolved to, the same one its injected tenant-aware stores use. A
 * tenant credential only authenticates on its own tenant (semitexa/api), so
 * there the two are one; the operator credential, valid everywhere, acts on
 * the tenant whose host it called. Being the operator changes what is
 * listed, never whose data a call touches.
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
        /** The tenant the request resolved to: the one every call runs in. */
        private readonly string $requestTenantId,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        $listed = [];
        foreach ($this->visible() as $tool) {
            try {
                $listed[] = new McpTool(
                    name: $tool->mcpName(),
                    description: $tool->description(),
                    inputSchema: $tool->inputSchema,
                    title: $tool->title,
                    readOnly: $tool->readOnly,
                    destructive: $tool->destructive,
                    idempotent: $tool->idempotent,
                    openWorld: $tool->openWorld,
                );
            } catch (\InvalidArgumentException $e) {
                // One tool MCP cannot name must not empty everyone's list.
                StaticLoggerBridge::warning('mcp', 'A tool is left out of POST /mcp: ' . $e->getMessage(), ['class' => $tool->class]);
            }
        }

        return $listed;
    }

    /** @param array<string, mixed> $arguments */
    public function call(string $name, array $arguments): McpToolResult
    {
        $tool = $this->visible()[$name] ?? null;
        if ($tool === null) {
            return McpToolResult::error(sprintf('No tool "%s".', $name));
        }

        try {
            $instance = ($this->instantiate)($tool->class);
            if (!$instance instanceof ToolInterface) {
                return McpToolResult::error(sprintf('"%s" cannot be called here.', $name));
            }
            $result = $instance->call($arguments, new ToolCall(
                surface: self::SURFACE,
                actorId: $this->caller->actorId(),
                tenantId: $this->requestTenantId,
            ));
        } catch (\Throwable $e) {
            // The text of an exception (SQL, paths, class names) is not the
            // caller's to read; the log keeps it under a reference.
            $ref = bin2hex(random_bytes(6));
            StaticLoggerBridge::error('mcp', sprintf('Tool "%s" failed on POST /mcp: %s', $name, $e->getMessage()), [
                'ref' => $ref,
                'actor' => $this->caller->actorId(),
                'tenant' => $this->requestTenantId,
                'exception' => $e::class,
            ]);

            return McpToolResult::error(sprintf('"%s" failed (ref %s).', $name, $ref));
        }
        if ($result->isError) {
            return McpToolResult::error($result->text, structured: $result->structured);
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
            // A personal access token is its account, whose role this package cannot read: it
            // gets what a site's members may use, never a staff tool (Fable, api#48).
            if ($this->caller->ownerId !== null && $tool->audience !== ToolAudience::Members) {
                continue;
            }
            if ($tool->command === null && is_subclass_of($tool->class, ToolInterface::class)) {
                $visible[$tool->mcpName()] = $tool;
            }
        }

        return $this->visible = $visible;
    }
}
