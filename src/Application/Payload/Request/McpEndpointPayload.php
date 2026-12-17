<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Payload\Request;

use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Authorization\Attribute\AsServicePayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Csrf\Attribute\CsrfExempt;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimitKey;

/**
 * The app's MCP endpoint: Streamable HTTP, stateless, one JSON-RPC message per
 * POST, answered with application/json.
 *
 * Off unless the project sets MCP_ENDPOINT=on (404 otherwise). A service route:
 * only a service-domain authentication (a semitexa/api machine credential)
 * reaches the handler, and the handler asks McpCallerResolverInterface again,
 * which wants the `mcp` scope.
 *
 * #[RequiresScope('mcp')]: a personal access token reaches only routes that name its scope
 * (semitexa/api), and this one does.
 *
 * CSRF-exempt: the caller is an agent with a bearer token and no session; a
 * browser cannot send that Authorization header across sites.
 */
#[CsrfExempt]
#[RequiresScope('mcp')]
#[RateLimit(self::CALLS_PER_MINUTE, 60, by: RateLimitKey::User)]
#[AsServicePayload(
    path: '/mcp',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
)]
final class McpEndpointPayload
{
    /**
     * Messages one credential may send a minute. Counted after authentication, by the
     * principal's id, which for a token is its credential id: each personal access token has
     * a budget of its own, and one runaway agent cannot spend another's or its account's.
     */
    public const int CALLS_PER_MINUTE = 120;
}
