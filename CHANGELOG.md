# Changelog

Changes to `semitexa/mcp` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.30.0435 — 2026-12-30

### Changed
- A credential that a project's own `McpCallerResolverInterface` refuses at `POST /mcp` is told "This credential may not use this endpoint.", with status 403 as before. It was told that it needs the `mcp` scope, which it has.
- The README and the interface say what such a resolver can do: let in fewer of the credentials that hold the `mcp` scope, or say which site and account one works as. It was never asked about anybody else, though the text said so. Agents that prove themselves in another way need an auth handler of the project (`#[AsAuthHandler]`).
