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
        /** The credential's id. */
        public string $id,
        public ?string $tenantId,
        /**
         * The account a personal access token acts as; null for a service credential. Such a
         * caller is that account: it sees only the tools a site's members may use, and every
         * call is recorded as the account's.
         */
        public ?string $ownerId = null,
    ) {}

    /** A personal access token is never the operator, whatever its tenant says. */
    public function isOperator(): bool
    {
        return $this->tenantId === null && $this->ownerId === null;
    }

    /** Who a call is recorded as: the account a personal token acts as, else the credential. */
    public function actorId(): string
    {
        return $this->ownerId ?? $this->id;
    }
}
