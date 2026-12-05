<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Core (`phramecms/core`)

The tiny micro-kernel of **PhrameCMS** — an AI-first, API-native, modular PHP 8.5 CMS.

`phramecms/core` intentionally contains **zero CMS logic**: no database layer, no HTTP routing, no users, no configuration storage, and no entity/field system. Everything beyond kernel orchestration is provided by composable modules.

## Responsibilities

- **PSR-11 Dependency Injection Container with Service Tags**: Supports singletons, factories, aliases, and tagged services so modules can register field types, routes, operations, CLI commands, and event listeners without tight coupling.
- **Topological Module Loader & Lifecycle**: Resolves module dependency graphs deterministically, rejects missing or circular dependencies, and runs clean two-phase booting (`register()` -> `boot()`).
- **PSR-14 Event & Alter Bus**: Priority-ordered typed events enabling Drupal-style alterability without global procedural hooks.
- **AI-First Operation Pipeline & Contracts**:
  - `OperationInterface` with self-describing JSON Schema for inputs/outputs, required permissions, `mutatesState`, and `supportsDryRun`.
  - Centralized `OperationBus` enforcing Actor/Policy authorization, strict JSON Schema validation, optional `idempotency_key` deduplication, dry-run previewing, and immutable audit emission.
- **Kernel Contracts**: `ActorInterface` (`human` vs `agent`), `PolicyEnforcerInterface`, `AuditLoggerInterface`, `SchemaValidatorInterface`, and PSR-20 `\Psr\Clock\ClockInterface` (`SystemClock`).

## Explicitly Out of Scope

- Database connections or SQL queries (see [`phramecms/database`](https://github.com/PhrameCMS/database))
- Configuration persistence or import/export (see [`phramecms/config`](https://github.com/PhrameCMS/config))
- HTTP request/response handling or routing (see [`phramecms/routing`](https://github.com/PhrameCMS/routing))
- Entities, fields, users, REST API, MCP, or CLI (each is its own module)

## Dependencies

- PHP `^8.5`
- `psr/clock`, `psr/container`, `psr/event-dispatcher`, `psr/log`

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution, architecture docs, and cross-module integration tests.
