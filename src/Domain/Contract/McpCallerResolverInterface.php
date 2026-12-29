<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Domain\Contract;

use Semitexa\Core\Auth\AuthResult;
use Semitexa\Mcp\Domain\Model\McpCaller;

/**
 * Turns the request's authentication into an MCP caller, or refuses it.
 *
 * Asked only of a machine credential (semitexa/api) that holds the `mcp` scope: one the
 * operator issued, a personal access token, or a connected application (OAuth). The endpoint
 * is #[RequiresScope('mcp')], so anybody else is answered 401 or 403 before this is reached.
 *
 * A project binds its own implementation to let in fewer of them, or to say which site and
 * account one works as. It cannot let in anybody the scope keeps out. A project whose agents
 * prove themselves in another way gives them a MachinePrincipal in an auth handler of its own
 * (#[AsAuthHandler]), bound to its site: the default takes one with no tenant for the operator.
 */
interface McpCallerResolverInterface
{
    /** null: this credential may not use the endpoint, and is answered 403. */
    public function resolve(?AuthResult $auth): ?McpCaller;
}
