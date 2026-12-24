<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Domain\Model;

/** Who a site's MCP server says it is, and what an agent should know before its first call. */
final readonly class McpIntroduction
{
    /**
     * @param string $name         what a client shows the person: the product, not the framework
     * @param string $instructions how the tools are used together, in the words of the product; read by the agent once, on connecting
     */
    public function __construct(
        public string $name,
        public string $instructions = '',
        public string $version = '1',
    ) {}
}
