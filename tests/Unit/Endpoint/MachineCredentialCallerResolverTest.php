<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Mcp\Application\Service\Endpoint\MachineCredentialCallerResolver;

final class MachineCredentialCallerResolverTest extends TestCase
{
    /** @param list<string> $scopes */
    private static function machine(array $scopes, ?string $tenant): AuthResult
    {
        return AuthResult::successAsService(new MachinePrincipal(
            new MachineCredential(id: 'cred-1', clientName: 'agent', secretHash: 'x', scopes: $scopes, tenantId: $tenant),
        ));
    }

    #[Test]
    public function a_credential_with_the_mcp_scope_is_the_caller_with_its_tenant(): void
    {
        $caller = (new MachineCredentialCallerResolver())->resolve(self::machine(['mcp'], 'a'));

        self::assertNotNull($caller);
        self::assertSame('cred-1', $caller->id);
        self::assertSame('a', $caller->tenantId);
        self::assertFalse($caller->isOperator());
    }

    #[Test]
    public function a_credential_bound_to_no_tenant_is_the_operator(): void
    {
        $caller = (new MachineCredentialCallerResolver())->resolve(self::machine(['orders:read', 'mcp'], null));

        self::assertNotNull($caller);
        self::assertTrue($caller->isOperator());
    }

    /** A personal access token is its account on its one site, never the operator. */
    #[Test]
    public function a_personal_token_is_its_account_and_one_bound_to_no_site_is_refused(): void
    {
        $resolver = new MachineCredentialCallerResolver();
        $owned = static fn (?string $tenant): AuthResult => AuthResult::successAsService(new MachinePrincipal(
            new MachineCredential(id: 'cred-2', clientName: 'claude', secretHash: 'x', scopes: ['mcp'], tenantId: $tenant, ownerUserId: 'alice'),
        ));

        $caller = $resolver->resolve($owned('a'));
        self::assertNotNull($caller);
        self::assertSame(['cred-2', 'a', 'alice', 'alice'], [$caller->id, $caller->tenantId, $caller->ownerId, $caller->actorId()]);
        self::assertFalse($caller->isOperator());

        self::assertNull($resolver->resolve($owned(null)), 'a personal token bound to no site would read as the operator');
        self::assertNull($resolver->resolve($owned('')));
    }

    #[Test]
    public function no_scope_no_authentication_a_failure_or_a_user_is_refused(): void
    {
        $user = $this->createStub(AuthenticatableInterface::class);
        $resolver = new MachineCredentialCallerResolver();

        self::assertNull($resolver->resolve(self::machine(['orders:read'], 'a')), 'without the mcp scope');
        self::assertNull($resolver->resolve(null), 'with no authentication');
        self::assertNull($resolver->resolve(AuthResult::failed('Invalid machine credential secret.')), 'after a failed one');
        self::assertNull($resolver->resolve(AuthResult::successAsUser($user)), 'as a signed-in user');
    }
}
