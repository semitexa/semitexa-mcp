<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Domain\Model;

/**
 * Who is calling the app endpoint (POST /mcp).
 *
 * The tenant comes from the credential, never from an argument: a tool call
 * cannot name another tenant. A null tenant is the operator, a credential
 * bound to no tenant, who sees every tool on the mcp surface, operatorOnly
 * ones too.
 */
final readonly class McpCaller
{
    public function __construct(
        /** The credential's id: recorded as the actor of every call. */
        public string $id,
        public ?string $tenantId,
    ) {}

    public function isOperator(): bool
    {
        return $this->tenantId === null;
    }
}
