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
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Tenant\TenancyBootstrapperInterface;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Mcp\Application\Payload\Request\McpEndpointPayload;
use Semitexa\Mcp\Application\Service\Endpoint\CallerToolProvider;
use Semitexa\Mcp\Application\Service\Endpoint\RequestOrigin;
use Semitexa\Mcp\Application\Service\McpServer;
use Semitexa\Mcp\Domain\Contract\McpCallerResolverInterface;
use Semitexa\Mcp\Domain\Contract\McpIntroductionInterface;
use Semitexa\Mcp\Domain\Model\McpIntroduction;

/**
 * POST /mcp: one JSON-RPC message in, its answer out.
 *
 * The server is built per request around the caller's own tool list, so
 * nothing one caller may see is cached where another reads it.
 */
#[AsPayloadHandler(payload: McpEndpointPayload::class, resource: ResourceResponse::class)]
final class McpEndpointHandler implements TypedHandlerInterface
{
    /** One JSON-RPC message is small; a body past this is refused before it is decoded. */
    public const MAX_BODY_BYTES = 1048576;

    /** @var list<ToolDefinition>|null */
    #[WorkerState('The #[AsTool] definitions on the mcp surface: the same for every caller, read once per worker.')]
    private static ?array $surfaceTools = null;

    #[WorkerState('The tenant scope holds the module registry it reads; caller-independent.')]
    private static ?ToolTenantScope $scope = null;

    #[WorkerState('The apps of the running code and which app a tool belongs to: derived from code, read once per worker; holds no request data.')]
    private static ?AppCatalog $apps = null;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /** Bound by semitexa/tenancy; absent in an install without it. */
    #[InjectAsReadonly(optional: true)]
    protected TenancyBootstrapperInterface $tenancy;

    /** Where each site's app state and grants are kept (semitexa/platform-user); absent in an install that keeps none. */
    #[InjectAsReadonly(optional: true)]
    protected AppAccessInterface $appAccess;

    /** Bound by the project; unbound, the server has the framework's name. */
    #[InjectAsReadonly(optional: true)]
    protected McpIntroductionInterface $introduction;

    #[InjectAsReadonly]
    protected McpCallerResolverInterface $callers;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    public function handle(McpEndpointPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $request = CurrentRequestStore::get();
        $origin = $request?->getHeader('Origin') ?? '';
        if ($origin !== '' && !RequestOrigin::isAllowed(
            $origin,
            $request?->getHeader('Host') ?? '',
            (string) Environment::getEnvValue('APP_URL', ''),
            (string) Environment::getEnvValue('CORS_ALLOW_ORIGIN', ''),
        )) {
            return self::plain($resource, HttpStatus::Forbidden->value, 'A page on another site may not call this endpoint. Name a browser client of yours in CORS_ALLOW_ORIGIN, and add MCP-Protocol-Version to CORS_ALLOW_HEADERS beside Content-Type and Authorization.');
        }

        $caller = $this->callers->resolve(AuthContextStore::getResult());
        if ($caller === null) {
            return self::plain($resource, HttpStatus::Forbidden->value, 'This endpoint needs a machine credential with the mcp scope.');
        }

        $body = $request?->getContent() ?? '';
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return self::plain($resource, 413, 'One JSON-RPC message is at most 1 MiB.');
        }
        $message = self::message($body);
        if (is_int($message)) {
            $text = $message === McpServer::PARSE_ERROR ? 'The body is not JSON.' : 'The body is one JSON-RPC message object.';

            return self::json($resource, McpServer::error(null, $message, $text));
        }
        // Not of initialize: there the version is still being agreed on.
        $version = $request?->getHeader('MCP-Protocol-Version') ?? '';
        if ($version !== '' && ($message['method'] ?? null) !== 'initialize' && !in_array($version, McpServer::PROTOCOL_VERSIONS, true)) {
            return self::plain($resource, HttpStatus::BadRequest->value, 'This server speaks MCP ' . implode(', ', McpServer::PROTOCOL_VERSIONS) . '.');
        }
        if (self::isResponse($message)) {
            // The client answering a request of ours: accepted, nothing to say.
            return $resource->setStatusCode(202)->setHeader('Cache-Control', 'no-store')->setContent('');
        }

        $container = $this->container;
        $tenantContext = $this->tenantContextStore->tryGet();
        $tenantId = TenantContextAccess::tenantIdOrDefault($tenantContext);
        // Said on connecting only; any other message does not ask for it.
        $introduction = ($message['method'] ?? null) === 'initialize' ? $this->introduce($tenantId) : null;
        $introduction ??= new McpIntroduction('semitexa');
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
            requestTenantId: $tenantId,
            apps: self::$apps ??= new AppCatalog(),
            // Built per request around the install's store (none: every app is as before);
            // the store keeps its answers for the request only, so a revoke is seen on the next.
            rule: new AppAccessRule(isset($this->appAccess) ? $this->appAccess : null),
            siteId: CallerToolProvider::siteOf($tenantContext, isset($this->tenancy) && $this->tenancy->isEnabled()),
        )], $introduction->name, $introduction->version, $introduction->instructions);

        $answer = $server->handle($message);
        if ($answer === null) {
            // A notification: accepted, nothing to say.
            return $resource->setStatusCode(202)->setHeader('Cache-Control', 'no-store')->setContent('');
        }

        return self::json($resource, $answer);
    }

    /** What the project says of this site's server. Its failure is logged and keeps no agent out: the tools work without a name. */
    private function introduce(string $tenantId): ?McpIntroduction
    {
        if (!isset($this->introduction)) {
            return null;
        }
        try {
            return $this->introduction->introduce($tenantId);
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('mcp', sprintf('%s failed on POST /mcp: %s', $this->introduction::class, $e->getMessage()), ['tenant' => $tenantId, 'exception' => $e::class]);

            return null;
        }
    }

    /**
     * The body as one JSON-RPC message, or the error code it earns: PARSE_ERROR
     * when it is not JSON, INVALID_REQUEST when it is JSON but not a message
     * object. Decoded once; whether the top level is an object is read off its
     * first byte, since `{}` and `[]` decode alike. A member whose name is a
     * number (PHP turns "1" into the key 1) is no JSON-RPC member and is
     * dropped; an object left with none is not a message.
     *
     * @return array<string, mixed>|int
     */
    public static function message(string $body): array|int
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return McpServer::PARSE_ERROR;
        }
        // A batch (a list) is not part of Streamable HTTP since 2025-06-18.
        if (!is_array($decoded) || !str_starts_with(ltrim($body, " \t\n\r"), '{')) {
            return McpServer::INVALID_REQUEST;
        }
        $message = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $message[$key] = $value;
            }
        }

        return $message === [] ? McpServer::INVALID_REQUEST : McpServer::keepArgumentsObject($message, $body);
    }

    /**
     * A well-formed JSON-RPC response: no method, a string or integer id (null
     * only on an error the sender could not tie to a request), and exactly one
     * of a result or an error object with an integer code and a string message.
     * Anything else goes on to validation as a request.
     *
     * @param array<string, mixed> $message
     */
    public static function isResponse(array $message): bool
    {
        if (array_key_exists('method', $message)
            || ($message['jsonrpc'] ?? null) !== '2.0'
            || !array_key_exists('id', $message)
            || array_key_exists('result', $message) === array_key_exists('error', $message)
        ) {
            return false;
        }
        $id = $message['id'];
        if (array_key_exists('result', $message)) {
            return is_string($id) || is_int($id);
        }
        $error = $message['error'];

        return (is_string($id) || is_int($id) || $id === null)
            && is_array($error)
            && is_int($error['code'] ?? null)
            && is_string($error['message'] ?? null);
    }

    /** @param array<string, mixed> $answer */
    private static function json(ResourceResponse $resource, array $answer): ResourceResponse
    {
        return $resource
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Cache-Control', 'no-store')
            ->setContent(self::encode($answer));
    }

    /**
     * The answer as JSON, never an empty body: bytes that are not UTF-8 (a
     * tool's file name) are substituted, and an answer that still cannot be
     * encoded becomes an internal error for its id.
     *
     * @param array<string, mixed> $answer
     */
    public static function encode(array $answer): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $json = json_encode($answer, $flags);

        return $json !== false
            ? $json
            : (string) json_encode(McpServer::error($answer['id'] ?? null, McpServer::INTERNAL_ERROR, 'The answer could not be encoded as JSON.'), $flags);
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
