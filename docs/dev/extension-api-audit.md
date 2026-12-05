# Extension API alignment audit

Reference: pi `main` at `0c09d43a7262fcf1142a0ec0ea54f36bf46cd934`. Compare the declared interfaces in `core/extensions/types.ts`, `core/extensions/loader.ts`, `core/agent-session.ts`, `core/model-registry.ts`, `core/session-manager.ts`, and the corresponding PHP interfaces. Counts exclude constructors, static helpers and methods marked `@internal`. A TypeScript property represented by a PHP accessor counts as the same contract, not a new API.

## Surface coverage

| Surface | Upstream named methods | Missing in pig |
|---|---:|---:|
| ExtensionAPI | 33, plus the `events` property | 0 |
| ExtensionUIContext | 27, plus the `theme` property | 0 |
| ExtensionContext | 8, plus context properties | 0 |
| ExtensionToolContext (additional methods) | 1 | 0 |
| ExtensionCommandContext (additional methods) | 7 | 0 |
| ReplacedSessionContext (additional methods) | 2 | 0 |
| ReadonlySessionManager | 15 | 0 |
| Extension event names | 41 | 0 |

The ten pig-specific top-level methods are `registerWebPanel`, `registerUsage`, `registerLocale`, `registerExternalAgent`, `registerSessionDeletionHandler`, `isIncognito`, `artifactsDirectory`, `createToolExecutionComponent`, `ExtensionUi::systemNotify` and `ExtensionContext::toolExecutionRenderer`. They support product behavior not represented by upstream's surface. In particular, the two tool display methods serve live external events and historical cards respectively; neither executes a tool. Do not combine them merely to reduce the count.

The latest alignment includes tool execution callbacks and argument preparation, message delivery options, command registration options, exec result/options, dialog options, custom overlays, rendering contexts, tool annotations and loadout queries, actual resource source metadata, `on()` unsubscribe closures, and structured `getCommands()` shared with RPC. These are ports of existing interfaces, not new pig-specific entry points.

## Remaining differences, in recommended order

**Completed: settings access.** `getSettings()` now returns `Settings::snapshot()`, with detached global/project scopes and no persistent paths. Typed getters continue to work. Antigravity's explicit credit preference lives in its own user file, reread on each use; legacy settings remain fallback, project settings do not authorize spending. Quant merges existing defaults in memory without rewriting host settings. No replacement write API was introduced.

1. **Tool result error contract.** Upstream `AgentToolResult.isError` can report failure without throwing. pig currently reports tool failures via `AgentError`/exceptions and carries the error in `AgentToolCallOutcome` and execution events. The result flag must be handled consistently in top-level and nested finalization and the existing result hooks before it can be advertised. Keep guard order and durable replay unchanged. Upstream progress callbacks are also scoped to execution lifetime; audit late updates in the same change.
2. **Markdown transform context.** Upstream supplies `messageType`, `isStreaming`, `availableWidth`, optional persisted `messageId` and `timestamp`. pig supplies the first two plus the historical `role` alias. The width must come from the actual renderer after padding; persisted IDs and timestamps must come from the entry being displayed, not a new generated ID. This is a render lifecycle port, not another registration convenience API.
3. **Active versus declared tools.** Upstream `getActiveTools()` is explicitly the set declared to the model. pig's existing active set can include entries whose declarations `prepareLoadout` suppresses. MCP/tool-search and persisted active-set restoration currently use that distinction; audit callers before changing the query. `getAllTools().active` is an existing pig report field. Hidden exposure cannot be overridden into reachability.
4. **ModelRegistry.** Request authentication, availability, stream/complete and auth-status queries share the runtime path. Upstream `getProvider()` returns a real provider object; built-in providers in pig still use the static catalogue/protocol representation. Do not synthesize an incomplete provider facade or duplicate provider registration through registry and extension API before unifying that representation.

## Deliberate constraints

- `executionMode` is not advertised: the upstream parallel scheduler differs from pig's sequential batches, steering checks and durable single-interruption replay. Adding an ignored property would misstate the contract. A change requires a separate scheduler/recovery design review; annotations never authorize execution or replay.
- PHP uses synchronous-looking fiber calls and native value objects; `theme()`, `mode()`, `scopedModels()`, `thinkingLevel()`, and `events()` represent upstream properties. `hasUi` uses the PHP spelling. Nullable session-bound values when there is no session are existing behavior. Command completion remains synchronous and local.
- Preserve explicit user selection for managed OAuth accounts, same-account refresh, runtime/project scope restrictions, cancellation, and the existing tool-call pipeline. External Agent display history does not imply host-tool execution.
- `exec` retains pig's bounded output, timeout and turn cancellation; manual compaction refuses busy sessions instead of silently interrupting a turn. Web does not execute PHP terminal-component render callbacks. These differences are documented at their implementation boundaries.

## Verification and release

Before this final audit, the accumulated P0–P5 work passed the complete core suite (7,414 tests, 193,635 assertions, 35 skipped, no failures). Coordinate the affected independent extensions and bilingual documentation when releasing any incompatible signatures. No release is implied by an audit or a local commit.
