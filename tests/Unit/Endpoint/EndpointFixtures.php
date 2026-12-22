<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Tests\Unit\Endpoint;

use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;

/** Echoes who called it, so a test sees the actor and tenant the endpoint passed. */
#[AsTool(
    name: 'shop-orders',
    summary: 'List the shop orders.',
    inputSchema: ['properties' => ['limit' => ['type' => 'integer']]],
    surfaces: ['mcp'],
    readOnly: true,
)]
final class EndpointShopTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text(sprintf('%s|%s|%s', $call->surface, $call->actorId, $call->tenantId));
    }
}

#[AsTool(name: 'shared-notes', summary: 'Read the notes.', surfaces: ['mcp', 'web'])]
final class EndpointNotesTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('notes');
    }
}

#[AsTool(name: 'server-restart', summary: 'Restart the server.', surfaces: ['mcp'], operatorOnly: true)]
final class EndpointOperatorTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('restarted');
    }
}

#[AsTool(name: 'web-only', summary: 'Only in the browser.', surfaces: ['web'])]
final class EndpointWebTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('web');
    }
}

#[AsTool(name: 'shop-broken', summary: 'Fails inside.', surfaces: ['mcp'])]
final class EndpointBrokenTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        throw new \RuntimeException('SQLSTATE[42S02]: Table shop_secret.orders does not exist');
    }
}

#[AsTool(name: 'shop-check', summary: 'A check that does not pass.', surfaces: ['mcp'])]
final class EndpointFailingCheckTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return new ToolResult('2 files fail the check.', true, ($arguments['empty'] ?? false) === true ? [] : ['failing' => ['src/A.php', 'src/B.php']]);
    }
}

/** Longer than the 64 characters an MCP tool name may have. */
#[AsTool(name: 'a-tool-whose-name-is-far-too-long-for-mcp-to-accept-as-a-name-at-all', summary: 'Too long.', surfaces: ['mcp'])]
final class EndpointLongNameTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('long');
    }
}

/** A tool a site's members may use; echoes the actor, so a test sees whose call it was. */
#[AsTool(name: 'my-notes', summary: 'Read my notes.', surfaces: ['mcp'], audience: ToolAudience::Members)]
final class EndpointMemberTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text(sprintf('%s|%s', $call->actorId, $call->tenantId));
    }
}

/** An app a site may turn off or restrict; its tools below go with it. */
#[AsApp(name: 'Ledger', title: 'Ledger', entry: '/os/app/ledger', audience: ToolAudience::Members)]
final class EndpointLedgerApp
{
}

/** A member's tool of the Ledger app; echoes the actor, so a test sees the call ran. */
#[PartOfApp(EndpointLedgerApp::class)]
#[AsTool(name: 'ledger-entries', summary: 'Read my ledger entries.', surfaces: ['mcp'], audience: ToolAudience::Members)]
final class EndpointLedgerTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text(sprintf('ledger|%s|%s', $call->actorId, $call->tenantId));
    }
}

/** A staff tool of the same app: a grant of the app never hands it to a personal token. */
#[PartOfApp(EndpointLedgerApp::class)]
#[AsTool(name: 'ledger-close', summary: 'Close the ledger period.', surfaces: ['mcp'])]
final class EndpointLedgerStaffTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('closed');
    }
}

/** A project's own app, in a module mapped to no tenant: the operator's, until a site turns it on. */
#[AsApp(name: 'Backoffice', title: 'Backoffice', entry: '/os/app/backoffice')]
final class EndpointBackofficeApp
{
}

#[PartOfApp(EndpointBackofficeApp::class)]
#[AsTool(name: 'backoffice-report', summary: 'Read the backoffice report.', surfaces: ['mcp'])]
final class EndpointBackofficeTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('report');
    }
}

/** An app this install does not allow: nobody's, the operator's neither. */
#[AsApp(name: 'Vault', title: 'Vault', entry: '/os/app/vault', allowed: false)]
final class EndpointVaultApp
{
}

#[PartOfApp(EndpointVaultApp::class)]
#[AsTool(name: 'vault-read', summary: 'Read the vault.', surfaces: ['mcp'])]
final class EndpointVaultTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('vault');
    }
}

/** Says it is part of a class that is no app: nobody can vouch for it. */
#[PartOfApp(EndpointNotesTool::class)]
#[AsTool(name: 'orphan-tool', summary: 'Part of no app.', surfaces: ['mcp'])]
final class EndpointOrphanTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('orphan');
    }
}

/** What each site says about its apps, held in memory; $down makes every read fail. */
final class EndpointAppAccess implements AppAccessInterface
{
    /**
     * @param array<string, array<string, AppSiteState>> $states site => app => state
     * @param list<array{0: string, 1: string, 2: string}> $grants [site, app, account]
     */
    public function __construct(
        private readonly array $states = [],
        private readonly array $grants = [],
        private readonly bool $down = false,
    ) {
    }

    public function siteState(string $app, string $tenantId): ?AppSiteState
    {
        if ($this->down) {
            throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }

        return $this->states[$tenantId][$app] ?? null;
    }

    public function granted(string $app, string $tenantId, string $accountId): bool
    {
        if ($this->down) {
            throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }

        return in_array([$tenantId, $app, $accountId], $this->grants, true);
    }
}

/** An operatorOnly tool of a project app: a site that turns the app on never gets it. */
#[PartOfApp(EndpointBackofficeApp::class)]
#[AsTool(name: 'backoffice-purge', summary: 'Purge the backoffice.', surfaces: ['mcp'], operatorOnly: true)]
final class EndpointBackofficePurgeTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('purged');
    }
}
