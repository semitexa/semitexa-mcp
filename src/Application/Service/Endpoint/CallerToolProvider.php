<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Application\Service\Endpoint;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Core\Tool\UnknownAppException;
use Semitexa\Mcp\Domain\Contract\McpToolProviderInterface;
use Semitexa\Mcp\Domain\Model\McpCaller;
use Semitexa\Mcp\Domain\Model\McpTool;
use Semitexa\Mcp\Domain\Model\McpToolResult;

/**
 * The tools one caller of POST /mcp may see and call, built per request.
 *
 * Only tools whose surfaces include `mcp`, only those the caller's tenant may
 * see ({@see ToolTenantScope}: operatorOnly ones for the operator alone), and
 * only {@see ToolInterface} tools: a console-command tool runs in the CLI,
 * which a web request does not reach.
 *
 * A tool follows its app ({@see AppCatalog::appOf()}): what the site says about
 * the app ({@see AppAccessRule}) decides for the tool too. Off hides it from the
 * site's credentials and tokens alike; restricted leaves it to the site's own
 * service credential and to a personal token whose account holds the grant; on
 * gives a site a project app's tools its modules never mapped. The operator is
 * the install's owner and keeps every allowed app. A site's yes lifts no
 * ceiling: an operatorOnly tool stays the operator's, a staff tool stays out
 * of a personal token's reach. A tool of no app keeps the module rule alone.
 *
 * A credential bound to a site is that site's alone: on a request for any other
 * site it sees no tool at all, a service credential and a personal token alike,
 * whatever that site turned on. semitexa/api refuses such a request before it
 * gets here; this holds alone.
 *
 * A call is looked up in the same filtered list, so a tool the caller cannot
 * see cannot be called by guessing its name: it answers as a name no tool has.
 *
 * A tool runs in the request's tenant: ToolCall::$tenantId is the tenant the
 * request resolved to, the same one its injected tenant-aware stores use. A
 * tenant credential only authenticates on its own tenant (semitexa/api), so
 * there the two are one; the operator credential, valid everywhere, acts on
 * the tenant whose host it called. Being the operator changes what is
 * listed, never whose data a call touches.
 */
final class CallerToolProvider implements McpToolProviderInterface
{
    public const SURFACE = 'mcp';

    /** @var array<string, ToolDefinition>|null by MCP name */
    private ?array $visible = null;

    /**
     * @param list<ToolDefinition> $surfaceTools every tool on the mcp surface, operatorOnly ones too
     *        (ToolRegistry::forSurface('mcp', includeOperatorOnly: true)): the scope decides
     * @param \Closure(class-string): object $instantiate builds a tool with its injections
     */
    public function __construct(
        private readonly McpCaller $caller,
        private readonly array $surfaceTools,
        private readonly ToolTenantScope $scope,
        private readonly \Closure $instantiate,
        /** The tenant the request resolved to: the one every call runs in. */
        private readonly string $requestTenantId,
        /** The apps of the running code: which app a tool belongs to. */
        private readonly AppCatalog $apps,
        /** The one rule every door of an app asks; built around the install's store, or none. */
        private readonly AppAccessRule $rule,
        /**
         * The site the request is for, as the rule takes it ({@see self::siteOf()}): '' for the
         * single or the root site, null for a site a tenancy install could not name.
         */
        private readonly ?string $siteId,
    ) {}

    /** @return list<McpTool> */
    public function tools(): array
    {
        $listed = [];
        foreach ($this->visible() as $tool) {
            try {
                $listed[] = new McpTool(
                    name: $tool->mcpName(),
                    description: $tool->description(),
                    inputSchema: $tool->inputSchema,
                    title: $tool->title,
                    readOnly: $tool->readOnly,
                    destructive: $tool->destructive,
                    idempotent: $tool->idempotent,
                    openWorld: $tool->openWorld,
                );
            } catch (\InvalidArgumentException $e) {
                // One tool MCP cannot name must not empty everyone's list.
                StaticLoggerBridge::warning('mcp', 'A tool is left out of POST /mcp: ' . $e->getMessage(), ['class' => $tool->class]);
            }
        }

        return $listed;
    }

    /** @param array<string, mixed> $arguments */
    public function call(string $name, array $arguments): McpToolResult
    {
        $tool = $this->visible()[$name] ?? null;
        if ($tool === null) {
            return McpToolResult::error(sprintf('No tool "%s".', $name));
        }

        try {
            $instance = ($this->instantiate)($tool->class);
            if (!$instance instanceof ToolInterface) {
                return McpToolResult::error(sprintf('"%s" cannot be called here.', $name));
            }
            $result = $instance->call($arguments, new ToolCall(
                surface: self::SURFACE,
                actorId: $this->caller->actorId(),
                tenantId: $this->requestTenantId,
            ));
        } catch (\Throwable $e) {
            // The text of an exception (SQL, paths, class names) is not the
            // caller's to read; the log keeps it under a reference.
            $ref = bin2hex(random_bytes(6));
            StaticLoggerBridge::error('mcp', sprintf('Tool "%s" failed on POST /mcp: %s', $name, $e->getMessage()), [
                'ref' => $ref,
                'actor' => $this->caller->actorId(),
                'tenant' => $this->requestTenantId,
                'exception' => $e::class,
            ]);

            return McpToolResult::error(sprintf('"%s" failed (ref %s).', $name, $ref));
        }
        if ($result->isError) {
            return McpToolResult::error($result->text, structured: $result->structured);
        }

        return $result->structured !== null ? McpToolResult::json($result->structured) : McpToolResult::text($result->text);
    }

    /** @return array<string, ToolDefinition> */
    private function visible(): array
    {
        if ($this->visible !== null) {
            return $this->visible;
        }

        $tenant = $this->caller->tenantId;
        // A credential bound to a site has nothing on another one: no module's tools, no app
        // that site turned on for everyone. Compared as semitexa/api compares the binding.
        if ($tenant !== null && $tenant !== $this->requestTenantId) {
            return $this->visible = [];
        }
        $operator = $this->caller->isOperator();
        $subject = $this->subject();
        /** @var array<string, AppAccessDecision> $said by app name: one answer per app per request */
        $said = [];
        $visible = [];
        foreach ($this->surfaceTools as $tool) {
            if (!$tool->isOn(self::SURFACE) || $tool->command !== null || !is_subclass_of($tool->class, ToolInterface::class)) {
                continue;
            }
            // Ceilings first, and no site lifts them: an operatorOnly tool is the operator's.
            if ($tool->operatorOnly && !$operator) {
                continue;
            }
            // A personal access token is its account, whose role this package cannot read: it
            // gets what a site's members may use, never a staff tool (Fable, api#48).
            if ($this->caller->ownerId !== null && $tool->audience !== ToolAudience::Members) {
                continue;
            }
            // The module rule: a null tenant sees every module's tools, a tenant its own and the packaged ones.
            $moduleRule = $tenant === null || $this->scope->moduleAllows($tool->class, $tenant);

            try {
                $app = $this->apps->appOf($tool->class);
            } catch (UnknownAppException) {
                // Part of an app nobody can vouch for (AppCatalog::problems() names it): nobody's.
                continue;
            }
            if ($app !== null) {
                $asApp = $this->apps->find($app);
                if ($asApp === null) {
                    continue;
                }
                $said[$app] ??= $this->rule->decide($asApp, $subject, $this->siteId);
                if (!$said[$app]->opens($moduleRule)) {
                    continue;
                }
            } elseif (!$moduleRule) {
                continue;
            }
            $visible[$tool->mcpName()] = $tool;
        }

        return $this->visible = $visible;
    }

    /**
     * Who the caller is to the app rule, by what its credential is:
     *
     *  - a personal access token: the account it acts as, opened by a grant; never an admin or
     *    the owner, whoever issued it;
     *  - a credential bound to no site: the operator, the install's owner;
     *  - a site's service credential: the site itself, which passes restricted. Only on its own
     *    site: on any other {@see visible()} gave it nothing before asking, and here it is a guest.
     */
    private function subject(): AppAccessSubject
    {
        if ($this->caller->ownerId !== null) {
            return $this->caller->ownerId !== '' ? AppAccessSubject::account($this->caller->ownerId) : AppAccessSubject::guest();
        }
        if ($this->caller->tenantId === null) {
            return AppAccessSubject::owner($this->caller->id);
        }

        return $this->siteId !== null && $this->caller->tenantId === $this->requestTenantId
            ? AppAccessSubject::siteCredential($this->siteId)
            : AppAccessSubject::guest();
    }

    /**
     * The site $context names, as the app rule takes it: '' for the single site of an install
     * without tenancy and for the root site of one with it, a tenant's id for that site, null for
     * a tenancy install whose request has no site it can name. A lost site is never read as '':
     * that is a real site's state. The same naming semitexa/platform-user keeps its rows under
     * (its RequestSite), which this package does not require.
     */
    public static function siteOf(?TenantContextInterface $context, bool $tenancyEnabled): ?string
    {
        if ($context === null) {
            return $tenancyEnabled ? null : '';
        }

        return TenantContextAccess::isDefault($context) ? '' : TenantContextAccess::tenantId($context);
    }
}
