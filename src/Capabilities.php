<?php

declare(strict_types=1);

namespace Semitexa\Mcp;

use Semitexa\Core\Attribute\Capability;

/**
 * What this package offers, for the capability catalog. Nothing reads this at
 * runtime.
 */
#[Capability(
    id: 'mcp.server',
    summary: 'The Model Context Protocol server: the protocol, a stdio transport, and providers (#[AsMcpProvider]) through which installed packages offer tools, resources and prompts.',
    useWhen: 'A package or an app serves tools, resources or prompts to MCP clients.',
    avoidWhen: 'A coding agent builds this project: that server, with the framework\'s tools and checks, is semitexa/mcp-dev.',
    replaces: [
        'a hand-written JSON-RPC loop for MCP',
    ],
)]
final class Capabilities
{
}
