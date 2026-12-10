<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;

/** Echoes who called it, so a test sees the actor and tenant the endpoint passed. */
#[AsTool(
    name: 'shop-orders',
    summary: 'List the shop orders.',
    inputSchema: ['properties' => ['limit' => ['type' => 'integer']]],
    surfaces: ['mcp'],
    readOnly: true,
)]
final class EndpointShopTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text(sprintf('%s|%s|%s', $call->surface, $call->actorId, $call->tenantId));
    }
}

#[AsTool(name: 'shared-notes', summary: 'Read the notes.', surfaces: ['mcp', 'web'])]
final class EndpointNotesTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('notes');
    }
}

#[AsTool(name: 'server-restart', summary: 'Restart the server.', surfaces: ['mcp'], operatorOnly: true)]
final class EndpointOperatorTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('restarted');
    }
}

#[AsTool(name: 'web-only', summary: 'Only in the browser.', surfaces: ['web'])]
final class EndpointWebTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('web');
    }
}
