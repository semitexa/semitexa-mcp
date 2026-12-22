<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Mcp\Application\Service\Endpoint\CallerToolProvider;
use Semitexa\Mcp\Application\Service\McpServer;
use Semitexa\Mcp\Domain\Model\McpCaller;

require_once __DIR__ . '/EndpointFixtures.php';

/**
 * A tool follows its app: what a site says about the app decides whether POST /mcp lists the
 * tool and whether a call by its name runs, for each kind of caller.
 *
 *  - a personal token is its account: a restricted app needs a grant to that account;
 *  - a tenant service credential is the site: it passes restricted;
 *  - off hides from both;
 *  - the operator, a credential bound to no site, is the install's owner: every app, every site.
 *
 * The Ledger app's tools sit in a packaged module, which every site sees by the module rule; the
 * Backoffice app's sit in a project module mapped to no site, the operator's by that rule. The
 * scope and the store are given to the provider, so no TENANT_* of the environment is read.
 */
final class CallerToolAppAccessTest extends TestCase
{
    private const MODULE_OF = [
        EndpointNotesTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointMemberTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointLedgerTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointLedgerStaffTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointVaultTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointOrphanTool::class => ['name' => 'Notes', 'packaged' => true],
        EndpointBackofficeTool::class => ['name' => 'Backoffice', 'packaged' => false],
        EndpointBackofficePurgeTool::class => ['name' => 'Backoffice', 'packaged' => false],
    ];

    private const TOOLS = [
        EndpointNotesTool::class,
        EndpointMemberTool::class,
        EndpointLedgerTool::class,
        EndpointLedgerStaffTool::class,
        EndpointBackofficeTool::class,
        EndpointBackofficePurgeTool::class,
    ];

    private const APPS = [EndpointLedgerApp::class, EndpointBackofficeApp::class, EndpointVaultApp::class];

    private const NOBODYS = "\0";

    /**
     * @param string|null $tenant the credential's site; null is the operator
     * @param string|null $owner the account a personal token acts as
     * @param list<class-string> $extra
     * @param string|null $site the site of the request as the rule takes it; defaults to the credential's
     */
    private function server(
        ?string $tenant,
        ?AppAccessInterface $access,
        ?string $owner = null,
        array $extra = [],
        ?string $site = self::NOBODYS,
        ?string $requestTenant = null,
    ): McpServer {
        $classes = [...self::TOOLS, ...$extra];

        return new McpServer([new CallerToolProvider(
            caller: new McpCaller('cred-1', $tenant, $owner),
            surfaceTools: (new ToolRegistry())->fromClasses($classes),
            scope: new ToolTenantScope(
                moduleOf: static fn (string $class): ?array => self::MODULE_OF[$class] ?? null,
                tenantsOf: static fn (string $module): array => [],
            ),
            instantiate: static fn (string $class): object => new $class(),
            requestTenantId: $requestTenant ?? $tenant ?? 'a',
            apps: new AppCatalog(classes: [...self::APPS, ...$classes]),
            rule: new AppAccessRule($access),
            siteId: $site === self::NOBODYS ? ($requestTenant ?? $tenant ?? 'a') : $site,
        )]);
    }

    /**
     * @param array<string, AppSiteState> $ofSiteA
     * @param string ...$grantedOnA the accounts the Ledger app is granted to on site a
     */
    private static function site(array $ofSiteA, string ...$grantedOnA): EndpointAppAccess
    {
        $grants = [];
        foreach ($grantedOnA as $account) {
            $grants[] = ['a', 'Ledger', $account];
        }

        return new EndpointAppAccess(['a' => $ofSiteA], $grants);
    }

    /** @return list<string> */
    private static function listed(McpServer $server): array
    {
        $tools = self::dig($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']), 'result', 'tools');
        self::assertIsArray($tools, 'tools/list answered with a result');
        $names = [];
        foreach ($tools as $tool) {
            $name = self::dig($tool, 'name');
            self::assertIsString($name);
            $names[] = $name;
        }

        return $names;
    }

    /** The text a call answered with: its result's, or its JSON-RPC error's with the code. */
    private static function call(McpServer $server, string $name): string
    {
        $answer = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => []]]);
        $code = self::dig($answer, 'error', 'code');
        $text = $code !== null ? self::dig($answer, 'error', 'message') : self::dig($answer, 'result', 'content', '0', 'text');
        self::assertIsString($text, 'the call answered with a text');

        return is_int($code) ? sprintf('error %d: %s', $code, $text) : $text;
    }

    /** One value deep in a decoded answer, or null when any step is missing. */
    private static function dig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $key = ctype_digit($key) ? (int) $key : $key;
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /** What a caller reads when it names a tool that does not exist at all. */
    private static function unknown(string $name): string
    {
        return sprintf('error %d: No tool "%s".', McpServer::INVALID_PARAMS, $name);
    }

    #[Test]
    public function an_install_that_keeps_no_app_access_lists_and_calls_as_before(): void
    {
        self::assertSame(['ledger-entries', 'my-notes'], self::listed($this->server('a', null, 'alice')));
        self::assertSame(['ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'], self::listed($this->server('a', null)));
        self::assertSame(
            ['backoffice-purge', 'backoffice-report', 'ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'],
            self::listed($this->server(null, null)),
        );
        self::assertSame('ledger|alice|a', self::call($this->server('a', null, 'alice'), 'ledger-entries'));
    }

    #[Test]
    public function a_site_that_says_nothing_about_an_app_keeps_the_module_rule(): void
    {
        $access = self::site([]);

        self::assertSame(['ledger-entries', 'my-notes'], self::listed($this->server('a', $access, 'alice')));
        self::assertSame(['ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'], self::listed($this->server('a', $access)));
        self::assertSame(self::unknown('backoffice-report'), self::call($this->server('a', $access), 'backoffice-report'));
    }

    #[Test]
    public function a_personal_token_without_the_grant_neither_lists_nor_calls_a_restricted_apps_tool(): void
    {
        $server = $this->server('a', self::site(['Ledger' => AppSiteState::Restricted], 'bob'), 'alice');

        self::assertSame(['my-notes'], self::listed($server));
        self::assertSame(self::unknown('ledger-entries'), self::call($server, 'ledger-entries'));
    }

    #[Test]
    public function a_personal_token_with_the_grant_lists_and_calls_the_members_tool_and_no_staff_one(): void
    {
        $server = $this->server('a', self::site(['Ledger' => AppSiteState::Restricted], 'alice'), 'alice');

        self::assertSame(['ledger-entries', 'my-notes'], self::listed($server));
        self::assertSame('ledger|alice|a', self::call($server, 'ledger-entries'));
        // The grant is the site's yes to the app, never a lift past the token's ceiling.
        self::assertSame(self::unknown('ledger-close'), self::call($server, 'ledger-close'));
    }

    #[Test]
    public function a_grant_on_another_site_opens_nothing_here(): void
    {
        $access = new EndpointAppAccess(
            ['a' => ['Ledger' => AppSiteState::Restricted], 'b' => ['Ledger' => AppSiteState::Restricted]],
            [['b', 'Ledger', 'alice']],
        );

        self::assertSame(['my-notes'], self::listed($this->server('a', $access, 'alice')));
        self::assertSame(self::unknown('ledger-entries'), self::call($this->server('a', $access, 'alice'), 'ledger-entries'));
        self::assertSame(['ledger-entries', 'my-notes'], self::listed($this->server('b', $access, 'alice')));
    }

    #[Test]
    public function an_app_turned_off_hides_its_tools_from_a_personal_token_even_with_a_grant(): void
    {
        $server = $this->server('a', self::site(['Ledger' => AppSiteState::Off], 'alice'), 'alice');

        self::assertSame(['my-notes'], self::listed($server));
        self::assertSame(self::unknown('ledger-entries'), self::call($server, 'ledger-entries'));
    }

    #[Test]
    public function a_tenant_service_credential_is_the_site_and_passes_restricted(): void
    {
        $server = $this->server('a', self::site(['Ledger' => AppSiteState::Restricted]));

        self::assertSame(['ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'], self::listed($server));
        self::assertSame('closed', self::call($server, 'ledger-close'));
        self::assertSame('ledger|cred-1|a', self::call($server, 'ledger-entries'));
    }

    #[Test]
    public function an_app_turned_off_hides_its_tools_from_a_tenant_service_credential(): void
    {
        $server = $this->server('a', self::site(['Ledger' => AppSiteState::Off]));

        self::assertSame(['my-notes', 'shared-notes'], self::listed($server));
        self::assertSame(self::unknown('ledger-close'), self::call($server, 'ledger-close'));
        self::assertSame(self::unknown('ledger-entries'), self::call($server, 'ledger-entries'));
    }

    #[Test]
    public function what_one_site_turned_off_stays_on_another(): void
    {
        $access = self::site(['Ledger' => AppSiteState::Off]);

        self::assertSame(['ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'], self::listed($this->server('b', $access)));
        self::assertSame('closed', self::call($this->server('b', $access), 'ledger-close'));
    }

    #[Test]
    public function the_operator_lists_and_calls_whatever_a_site_says(): void
    {
        foreach ([AppSiteState::Off, AppSiteState::Restricted] as $state) {
            // The operator's credential is bound to no site; it called site a's host.
            $server = $this->server(null, self::site(['Ledger' => $state, 'Backoffice' => $state]));

            self::assertSame(
                ['backoffice-purge', 'backoffice-report', 'ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'],
                self::listed($server),
                $state->value,
            );
            self::assertSame('ledger|cred-1|a', self::call($server, 'ledger-entries'), $state->value);
            self::assertSame('closed', self::call($server, 'ledger-close'), $state->value);
        }
    }

    #[Test]
    public function a_site_that_turns_a_project_app_on_gets_its_tools_never_an_operator_only_one(): void
    {
        $access = self::site(['Backoffice' => AppSiteState::On]);
        $server = $this->server('a', $access);

        self::assertSame(['backoffice-report', 'ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'], self::listed($server));
        self::assertSame('report', self::call($server, 'backoffice-report'));
        self::assertSame(self::unknown('backoffice-purge'), self::call($server, 'backoffice-purge'));
        // A staff tool stays out of a personal token's reach, on or not.
        self::assertSame(['ledger-entries', 'my-notes'], self::listed($this->server('a', $access, 'alice')));
        self::assertSame(self::unknown('backoffice-report'), self::call($this->server('a', $access, 'alice'), 'backoffice-report'));
    }

    #[Test]
    public function a_store_that_cannot_be_read_closes_every_managed_app_to_a_site_and_not_to_the_operator(): void
    {
        $down = new EndpointAppAccess(down: true);

        self::assertSame(['my-notes'], self::listed($this->server('a', $down, 'alice')));
        self::assertSame(self::unknown('ledger-entries'), self::call($this->server('a', $down, 'alice'), 'ledger-entries'));
        self::assertSame(['my-notes', 'shared-notes'], self::listed($this->server('a', $down)));
        self::assertSame(self::unknown('ledger-close'), self::call($this->server('a', $down), 'ledger-close'));
        self::assertSame('closed', self::call($this->server(null, $down), 'ledger-close'));
    }

    #[Test]
    public function a_request_whose_site_was_lost_opens_no_managed_app_but_to_the_operator(): void
    {
        $access = self::site(['Ledger' => AppSiteState::On]);

        self::assertSame(['my-notes', 'shared-notes'], self::listed($this->server('a', $access, site: null)));
        self::assertSame(self::unknown('ledger-close'), self::call($this->server('a', $access, site: null), 'ledger-close'));
        self::assertSame(['my-notes'], self::listed($this->server('a', $access, 'alice', site: null)));
        self::assertSame('closed', self::call($this->server(null, $access, site: null), 'ledger-close'));
    }

    #[Test]
    public function a_service_credential_of_another_site_is_not_this_sites_credential(): void
    {
        // semitexa/api refuses such a request before it gets here; this holds alone.
        $server = $this->server('b', self::site(['Ledger' => AppSiteState::Restricted]), requestTenant: 'a');

        // verify:accept-test-change security review M3: a credential bound to another site sees no tool at all, not a guest's share
        self::assertSame([], self::listed($server));
        self::assertSame(self::unknown('ledger-close'), self::call($server, 'ledger-close'));
        self::assertSame(self::unknown('shared-notes'), self::call($server, 'shared-notes'));
    }

    #[Test]
    public function a_credential_of_another_site_sees_nothing_of_what_this_site_turned_on(): void
    {
        // On answers yes to a guest, and overrides the module rule: it must not reach a stranger.
        $access = new EndpointAppAccess(
            ['a' => ['Ledger' => AppSiteState::On, 'Backoffice' => AppSiteState::On], 'b' => ['Ledger' => AppSiteState::On]],
            [['a', 'Ledger', 'alice'], ['b', 'Ledger', 'alice']],
        );

        $service = $this->server('b', $access, requestTenant: 'a');
        self::assertSame([], self::listed($service));
        foreach (['ledger-close', 'ledger-entries', 'backoffice-report', 'my-notes', 'shared-notes'] as $name) {
            self::assertSame(self::unknown($name), self::call($service, $name), $name);
        }

        $token = $this->server('b', $access, 'alice', requestTenant: 'a');
        self::assertSame([], self::listed($token));
        foreach (['ledger-entries', 'my-notes'] as $name) {
            self::assertSame(self::unknown($name), self::call($token, $name), $name);
        }

        // The same two on their own site, so the empty lists above are the mismatch's doing.
        self::assertSame(['ledger-close', 'ledger-entries', 'my-notes', 'shared-notes'], self::listed($this->server('b', $access)));
        self::assertSame(['ledger-entries', 'my-notes'], self::listed($this->server('b', $access, 'alice')));
        // And the operator, bound to no site, is on every site.
        self::assertSame('report', self::call($this->server(null, $access, requestTenant: 'a'), 'backoffice-report'));
    }

    #[Test]
    public function a_credential_of_another_site_sees_nothing_where_no_app_access_is_kept_or_the_site_was_lost(): void
    {
        self::assertSame([], self::listed($this->server('b', null, requestTenant: 'a')));
        self::assertSame([], self::listed($this->server('b', null, 'alice', requestTenant: 'a')));
        self::assertSame(self::unknown('my-notes'), self::call($this->server('b', null, 'alice', requestTenant: 'a'), 'my-notes'));
        self::assertSame([], self::listed($this->server('b', self::site(['Ledger' => AppSiteState::On]), site: null, requestTenant: 'a')));
    }

    #[Test]
    public function a_tool_of_an_app_nobody_can_open_is_nobodys_the_operators_neither(): void
    {
        $extra = [EndpointVaultTool::class, EndpointOrphanTool::class];
        foreach ([null, self::site([])] as $access) {
            $callers = [
                [null, null, ['backoffice-purge', 'backoffice-report', 'ledger-close', 'ledger-entries', 'my-notes', 'shared-notes']],
                ['a', null, ['ledger-close', 'ledger-entries', 'my-notes', 'shared-notes']],
                ['a', 'alice', ['ledger-entries', 'my-notes']],
            ];
            foreach ($callers as [$tenant, $owner, $others]) {
                $server = $this->server($tenant, $access, $owner, $extra);
                $who = ($tenant ?? 'operator') . '/' . ($owner ?? 'service') . '/' . ($access === null ? 'no store' : 'store');

                // Every other tool is listed, so the two are left out and the list is not just empty.
                self::assertSame($others, self::listed($server), $who);
                self::assertSame(self::unknown('vault-read'), self::call($server, 'vault-read'), $who);
                self::assertSame(self::unknown('orphan-tool'), self::call($server, 'orphan-tool'), $who);
            }
        }
    }

    #[Test]
    public function the_site_of_a_request_is_named_as_the_rule_takes_it(): void
    {
        $tenantA = new class implements TenantContextInterface {
            public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface
            {
                return null;
            }

            public function hasLayer(TenantLayerInterface $layer): bool
            {
                return false;
            }

            public function getTenantId(): string
            {
                return 'a';
            }

            public function isDefault(): bool
            {
                return false;
            }
        };

        self::assertSame('', CallerToolProvider::siteOf(null, false), 'no tenancy: the single site');
        self::assertNull(CallerToolProvider::siteOf(null, true), 'tenancy on and no site resolved: lost, never the root site');
        self::assertSame('', CallerToolProvider::siteOf(new DefaultTenantContext(), true), 'the root site');
        self::assertSame('a', CallerToolProvider::siteOf($tenantA, true));
    }
}
