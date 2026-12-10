<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Domain\Contract;

use Semitexa\Core\Auth\AuthResult;
use Semitexa\Mcp\Domain\Model\McpCaller;

/**
 * Turns the request's authentication into an MCP caller, or refuses it.
 *
 * The default reads a machine credential (semitexa/api) that holds the `mcp`
 * scope. OAuth comes later behind this same interface; a project that
 * authenticates agents its own way binds its own implementation.
 */
interface McpCallerResolverInterface
{
    /** null: the request may not use the endpoint. */
    public function resolve(?AuthResult $auth): ?McpCaller;
}
