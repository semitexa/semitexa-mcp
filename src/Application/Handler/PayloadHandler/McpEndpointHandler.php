<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Handler\PayloadHandler;

use Psr\Container\ContainerInterface;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Environment;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Mcp\Application\Payload\Request\McpEndpointPayload;
use Semitexa\Mcp\Application\Service\Endpoint\CallerToolProvider;
use Semitexa\Mcp\Application\Service\McpServer;
use Semitexa\Mcp\Domain\Contract\McpCallerResolverInterface;

/**
 * POST /mcp: one JSON-RPC message in, its answer out.
 *
 * The server is built per request around the caller's own tool list, so
 * nothing one caller may see is cached where another reads it.
 */
#[AsPayloadHandler(payload: McpEndpointPayload::class, resource: ResourceResponse::class)]
final class McpEndpointHandler implements TypedHandlerInterface
{
    public const ENABLE = 'MCP_ENDPOINT';

    /** One JSON-RPC message is small; a body past this is refused before it is decoded. */
    public const MAX_BODY_BYTES = 1048576;

    /** @var list<ToolDefinition>|null */
    #[WorkerState('The #[AsTool] definitions on the mcp surface: the same for every caller, read once per worker.')]
    private static ?array $surfaceTools = null;

    #[WorkerState('The tenant scope holds the module registry it reads; caller-independent.')]
    private static ?ToolTenantScope $scope = null;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    #[InjectAsReadonly]
    protected McpCallerResolverInterface $callers;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    public function handle(McpEndpointPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        if (!self::enabled()) {
            return self::plain($resource, HttpStatus::NotFound->value, 'Not Found');
        }

        $caller = $this->callers->resolve(AuthContextStore::getResult());
        if ($caller === null) {
            return self::plain($resource, HttpStatus::Forbidden->value, 'This endpoint needs a machine credential with the mcp scope.');
        }

        $body = CurrentRequestStore::get()?->getContent() ?? '';
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return self::plain($resource, 413, 'One JSON-RPC message is at most 1 MiB.');
        }
        $message = json_decode($body, true);
        if (!is_array($message) || array_is_list($message)) {
            // A batch (a list) is not part of Streamable HTTP since 2025-06-18.
            return self::json($resource, McpServer::error(null, McpServer::PARSE_ERROR, 'The body is one JSON-RPC message object.'));
        }

        $container = $this->container;
        $server = new McpServer([new CallerToolProvider(
            caller: $caller,
            surfaceTools: self::$surfaceTools ??= (new ToolRegistry())->forSurface(CallerToolProvider::SURFACE, includeOperatorOnly: true),
            scope: self::$scope ??= new ToolTenantScope(),
            instantiate: static function (string $class) use ($container): object {
                if ($container instanceof SemitexaContainer) {
                    $tool = $container->resolve($class);
                    $container->injectInto($tool);

                    return $tool;
                }

                return new $class();
            },
            requestTenantId: TenantContextAccess::tenantIdOrDefault($this->tenantContextStore->tryGet()),
        )]);

        $answer = $server->handle($message);
        if ($answer === null) {
            // A notification or a response: accepted, nothing to say.
            return $resource->setStatusCode(202)->setHeader('Cache-Control', 'no-store')->setContent('');
        }

        return self::json($resource, $answer);
    }

    public static function enabled(): bool
    {
        return in_array(strtolower((string) Environment::getEnvValue(self::ENABLE, 'off')), ['1', 'on', 'true', 'yes'], true);
    }

    /** @param array<string, mixed> $answer */
    private static function json(ResourceResponse $resource, array $answer): ResourceResponse
    {
        return $resource
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Cache-Control', 'no-store')
            ->setContent((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function plain(ResourceResponse $resource, int $status, string $text): ResourceResponse
    {
        return $resource
            ->setStatusCode($status)
            ->setHeader('Content-Type', 'text/plain; charset=utf-8')
            ->setHeader('Cache-Control', 'no-store')
            ->setContent($text);
    }
}
