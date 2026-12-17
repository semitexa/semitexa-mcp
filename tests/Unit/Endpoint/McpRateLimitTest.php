<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Request;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\RateLimit\RateLimitKey;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Mcp\Application\Payload\Request\McpEndpointPayload;

/**
 * Each personal access token has its own MCP budget (tk-osbase-mcp-acts-as-member): the
 * endpoint's limit counts by the authenticated principal, which for a token is its credential,
 * so one token spending its budget leaves another token of the same account and address alone.
 */
final class McpRateLimitTest extends TestCase
{
    #[Test]
    public function one_token_past_its_budget_is_refused_and_another_token_is_not(): void
    {
        $attributes = (new \ReflectionClass(McpEndpointPayload::class))->getAttributes(RateLimit::class);
        self::assertCount(1, $attributes);
        $limit = $attributes[0]->newInstance();
        self::assertSame(RateLimitKey::User, $limit->by, 'counted by the principal, not the address');
        self::assertSame(McpEndpointPayload::CALLS_PER_MINUTE, $limit->limit);

        $store = new InMemoryRateLimitStore();
        $laptop = self::limiter($store, self::token('cred-laptop'));
        $phone = self::limiter($store, self::token('cred-phone'));
        $bucket = McpEndpointPayload::class;

        for ($i = 0; $i < $limit->limit; $i++) {
            self::assertTrue($laptop->attempt($bucket, $limit->limit, $limit->perSeconds, $limit->by, 100.0)->allowed, "call {$i}");
        }
        self::assertFalse($laptop->attempt($bucket, $limit->limit, $limit->perSeconds, $limit->by, 100.0)->allowed, 'past its budget');
        self::assertTrue($phone->attempt($bucket, $limit->limit, $limit->perSeconds, $limit->by, 100.0)->allowed, 'the same account and address, another token');
        self::assertTrue($laptop->attempt($bucket, $limit->limit, $limit->perSeconds, $limit->by, 100.0 + 2 * $limit->perSeconds)->allowed, 'until the window ends');
    }

    private static function token(string $id): MachinePrincipal
    {
        return new MachinePrincipal(new MachineCredential(
            id: $id,
            clientName: 'agent',
            secretHash: 'x',
            scopes: ['mcp'],
            tenantId: 'museum',
            ownerUserId: 'alice',
        ));
    }

    private static function limiter(InMemoryRateLimitStore $store, AuthenticatableInterface $principal): RateLimiter
    {
        $storage = new RateLimitStorage();
        $storage->use($store);
        $auth = new class ($principal) implements AuthContextInterface {
            public function __construct(private ?AuthenticatableInterface $user) {}
            public function getUser(): ?AuthenticatableInterface { return $this->user; }
            public function isGuest(): bool { return $this->user === null; }
            public function setUser(?AuthenticatableInterface $user): void { $this->user = $user; }
            public static function get(): ?AuthContextInterface { return null; }
            public static function getOrFail(): AuthContextInterface { throw new \LogicException('not used here'); }
        };
        $limiter = new RateLimiter();
        foreach (['storage' => $storage, 'request' => new Request('POST', '/mcp', [], [], [], ['remote_addr' => '198.51.100.7'], []), 'authContext' => $auth] as $property => $value) {
            (new \ReflectionProperty($limiter, $property))->setValue($limiter, $value);
        }

        return $limiter;
    }
}
