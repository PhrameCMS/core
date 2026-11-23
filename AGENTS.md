# AGENTS.md — `phramecms/core`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/core` is the **tiny micro-kernel** of PhrameCMS. It provides ONLY:
- PSR-11 DI Container with service tags
- Deterministic topological module loader (`ModuleInterface`, `Kernel`)
- PSR-14 Event & Alter Bus
- AI-first Operation Pipeline (`OperationInterface`, `OperationBus`, `ExecutionContext`, `OperationResult`)
- Kernel contracts (`ActorInterface`, `PolicyEnforcerInterface`, `AuditLoggerInterface`, `SchemaValidatorInterface`, plus PSR-20 `\Psr\Clock\ClockInterface` via `SystemClock`)

## Strict Boundaries (Non-Goals)
NEVER add the following to `phramecms/core`:
- Database/PDO/SQL abstractions (`phramecms/database`)
- Config storage or file import/export (`phramecms/config`)
- HTTP/PSR-7/routing logic (`phramecms/routing`)
- Entities, fields, users, REST API, MCP, or CLI

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Core\` -> `src/`, tests: `PhrameCms\Core\Tests\` -> `tests/`.
- Prefer `readonly` DTOs, backed enums, explicit return types, and zero global mutable state.
- Follow PER-CS coding style and PHPStan max level with zero baseline suppressions unless justified in a comment.

## Workflow & Verification
1. Work ONLY on issues labeled `status/ready` (and `agent/autonomous` for unattended runs) with zero open Forgejo blockers.
2. Claim the issue by switching to `status/in-progress` and posting a short claim comment.
3. Branch from `main`: `feat/issue-<id>-<short-slug>` (or `fix/`, `docs/`, `chore/`).
4. Run `composer check` (lint + PHPStan + CS check + PHPUnit) before pushing.
5. Open a PR targeting `main` referencing `Closes #<id>` and flip the issue to `status/in-review`.
6. **Merging**: Human-only by default. Auto-merge is ONLY permitted when the issue explicitly carries `agent/auto-merge` AND CI is green.
