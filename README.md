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

## Installation

```bash
composer require phramecms/core
```

## Responsibilities

- **PSR-11 Dependency Injection Container with Service Tags & Overrides**: Supports singletons, factories, aliases, opt-in constructor `autowire()`, priority-aware service overrides (`PRIORITY_FALLBACK` / `PRIORITY_DEFAULT` / `PRIORITY_OVERRIDE`), chainable alias-safe `decorate()`, tag removal (`untag()`), builder inspection (`has()`), typed lookups (`getTyped()`, `taggedAs()`), and priority-ordered tagged services (`ContainerBuilderInterface`, `TaggedContainerInterface`) so modules can register, override, or wrap services without tight coupling.
- **Topological Module Loader & Lifecycle**: Resolves `ModuleInterface` dependency graphs deterministically, rejects missing or circular dependencies, and runs clean booting (`register()` -> optional `ContainerAlterModuleInterface::alter()` -> `boot()`) via `Kernel`.
- **PSR-14 Event & Alter Bus**: Priority-ordered typed events (`EventDispatcher`, `ListenerProvider`, `AlterEvent`, `EventSubscriberInterface`, `EventSubscription`) enabling Drupal-style alterability without global procedural hooks.
- **AI-First Operation Pipeline & Contracts**:
  - `OperationInterface` with self-describing JSON Schema (`OperationMetadata`) for inputs/outputs, `requiredPermissions`, `mutatesState`, `supportsDryRun`, `discoveryPermissionPatterns`, and `supportsProposals`.
  - Centralized `OperationBus` enforcing Actor/Policy authorization, strict JSON Schema validation (`SchemaValidatorInterface` / `JsonSchemaValidator`), optional `ExecutionContext::$idempotencyKey` deduplication (`IdempotencyStoreInterface`), dry-run previewing, and immutable audit emission (`AuditLoggerInterface`).
- **Kernel Contracts**: `ActorInterface` (`ActorType::Human`, `ActorType::Agent`, `ActorType::System`), `PolicyEnforcerInterface` (fail-closed — unbound by default in `Kernel`; `AllowAllPolicyEnforcer` is available for explicit dev/test wiring), `OperationVisibilityEnforcerInterface`, `AuditLoggerInterface`, `SchemaValidatorInterface`, `IdempotencyStoreInterface`, `EventSubscriberInterface`, `DisplayableInterface`, and PSR-20 `\Psr\Clock\ClockInterface` (`SystemClock`).

## Explicitly Out of Scope

- Database connections or SQL queries (see [`phramecms/database`](https://github.com/PhrameCMS/database))
- Configuration persistence or import/export (see [`phramecms/config`](https://github.com/PhrameCMS/config))
- HTTP request/response handling or routing (see [`phramecms/routing`](https://github.com/PhrameCMS/routing))
- Entities, fields, users, REST API, MCP, or CLI (each is its own module)

## Dependencies

- PHP `^8.5`
- `ext-mbstring`
- `psr/clock`, `psr/container`, `psr/event-dispatcher`

## Local Verification

```bash
composer check
```

Runs PHP syntax linting, PHPStan (`max`), PHP-CS-Fixer (`--dry-run`), and the PHPUnit test suite.

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution, architecture docs, and cross-module integration tests.
