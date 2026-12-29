# Semitexa MCP

The Model Context Protocol server of Semitexa: the protocol (versions `2025-11-25`, `2025-06-18`, `2025-03-26` and `2024-11-05`), a stdio transport, and the contracts packages implement to offer tools, resources and prompts.

## Install

```bash
composer require semitexa/mcp
```

## Develop with an agent

The server a coding agent (Claude Code, Cursor, Claude Desktop) uses while it builds a Semitexa project, with `bin/semitexa mcp`, the framework's tools, prompts and docs, is in **`semitexa/mcp-dev`**:

```bash
composer require --dev semitexa/mcp-dev
```

Until 2026.12 it was part of this package.

## Role in Semitexa

Depends on `semitexa/core`, and on `semitexa/api`, `semitexa/auth` and `semitexa/authorization` for `POST /mcp`. The tools, resources and prompts come from providers in the installed packages, so a package adds its own without this one knowing it.

## Key Features

- `#[AsMcpProvider]` to declare a provider, built through the container
- `McpToolProviderInterface`, `McpResourceProviderInterface`, `McpPromptProviderInterface`
- Read-only, destructive and idempotent hints on every tool, so a client can ask the user first
- A tool's failure reaches the agent as a result it can read, not as a protocol error
- A provider that cannot be built is left out and named on stderr; the others keep working
- `POST /mcp` serves the app's own tools to a credential that holds the `mcp` scope, once `MCP_ENDPOINT` turns it on; a project's own `McpCallerResolverInterface` may let in fewer of those credentials, never anybody else
- stdout carries protocol messages only, even when a tool prints

## Docs

https://semitexa.com/docs/reference/commands-mcp
