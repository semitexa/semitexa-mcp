<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolAudience;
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

#[AsTool(name: 'shop-broken', summary: 'Fails inside.', surfaces: ['mcp'])]
final class EndpointBrokenTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        throw new \RuntimeException('SQLSTATE[42S02]: Table shop_secret.orders does not exist');
    }
}

#[AsTool(name: 'shop-check', summary: 'A check that does not pass.', surfaces: ['mcp'])]
final class EndpointFailingCheckTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return new ToolResult('2 files fail the check.', true, ($arguments['empty'] ?? false) === true ? [] : ['failing' => ['src/A.php', 'src/B.php']]);
    }
}

/** Longer than the 64 characters an MCP tool name may have. */
#[AsTool(name: 'a-tool-whose-name-is-far-too-long-for-mcp-to-accept-as-a-name-at-all', summary: 'Too long.', surfaces: ['mcp'])]
final class EndpointLongNameTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('long');
    }
}

/** A tool a site's members may use; echoes the actor, so a test sees whose call it was. */
#[AsTool(name: 'my-notes', summary: 'Read my notes.', surfaces: ['mcp'], audience: ToolAudience::Members)]
final class EndpointMemberTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text(sprintf('%s|%s', $call->actorId, $call->tenantId));
    }
}
