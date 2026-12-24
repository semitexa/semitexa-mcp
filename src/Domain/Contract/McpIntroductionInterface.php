<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Domain\Contract;

use Semitexa\Mcp\Domain\Model\McpIntroduction;

/**
 * Bound by the project (#[SatisfiesServiceContract]) to give its MCP endpoint a name and instructions
 * of its own. Unbound, or where it answers null, the server is called `semitexa` and gives none.
 *
 * Everybody who may connect reads the answer, so it says nothing about one person or one credential.
 */
interface McpIntroductionInterface
{
    /** @param string $tenantId the site asked; `default` for the root site and in an install without tenancy */
    public function introduce(string $tenantId): ?McpIntroduction;
}
