<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Service\Endpoint;

use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Mcp\Domain\Contract\McpCallerResolverInterface;
use Semitexa\Mcp\Domain\Model\McpCaller;

/**
 * The default caller: a semitexa/api machine credential holding the `mcp` scope.
 *
 * Any other authentication (a user session, another service principal) is
 * refused, though the endpoint's #[RequiresScope] has refused it already: without
 * that attribute it would stay closed rather than open to whatever authenticated.
 *
 * The credential's tenant binding is already checked by api's
 * MachineAuthHandler (a credential bound to tenant a fails on tenant b's
 * host); its tenant is the caller's.
 */
#[SatisfiesServiceContract(of: McpCallerResolverInterface::class)]
final class MachineCredentialCallerResolver implements McpCallerResolverInterface
{
    public const SCOPE = 'mcp';

    public function resolve(?AuthResult $auth): ?McpCaller
    {
        if ($auth === null || $auth->success !== true) {
            return null;
        }
        $principal = $auth->user;
        if (!$principal instanceof MachinePrincipal || !$principal->hasScope(self::SCOPE)) {
            return null;
        }

        $owner = $principal->actingAccountId();
        $tenant = $principal->credential->getTenantId();
        // A personal access token works on one site; one bound to none would read as the
        // operator, who sees every tool. api refuses to authenticate it too; this holds alone.
        if ($owner !== null && ($tenant === null || $tenant === '')) {
            return null;
        }

        return new McpCaller($principal->getId(), $tenant, $owner);
    }
}
