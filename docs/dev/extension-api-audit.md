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

**Completed: tool result error contract.** `AgentToolResult.isError` is supported in native and nested execution. Error details, usage, structured content and image blocks survive returned failures and result wrappers; result hooks receive the upstream fields. pig retains the deliberate rule that a hook cannot clear an actual failure and rethrows original exceptions unchanged after reporting. Shared progress scoping ignores callbacks invoked after settlement, including during result hooks; pre-aborted nested calls do not reach guards.
**Completed: Markdown transform context.** `Markdown` transforms raw source at its actual content width, with cached unchanged frames. Streaming state comes from the live message lifecycle, not a nullable stop reason; the final identical text is transformed again. Replay uses exact persisted entry IDs and ISO timestamps, retaining provenance through context edits and compaction projections. Live or ambiguous/non-persisted objects receive no invented metadata. The historical `role` alias was removed.
**Completed: active tool semantics.** The earlier concern was corrected by rereading upstream's implementation, not just its comment: `getActiveToolNames()` returns `agent.state.tools`, which `_applyToolLoadout()` retains even when `_installHiddenDeclarationsProjection()` filters declarations on the wire. pig's logical active set therefore stays the API answer; it now reflects the applied selection, with upstream's stable retained order and appended new names. Duplicate definitions use the existing winning registry definition consistently. Rejected hidden names are not retained as selections. pig continues to omit suppressed declarations from native executable tools, preserving its existing narrower boundary; callable exposure and durable restoration are unchanged. `getAllTools().active` remains pig's report field.

1. **ModelRegistry.** Request authentication, availability, stream/complete and auth-status queries share the runtime path. Upstream `getProvider()` returns a real provider object; built-in providers in pig still use the static catalogue/protocol representation. Do not synthesize an incomplete provider facade or duplicate provider registration through registry and extension API before unifying that representation.

## Deliberate constraints

- `executionMode` is not advertised: the upstream parallel scheduler differs from pig's sequential batches, steering checks and durable single-interruption replay. Adding an ignored property would misstate the contract. A change requires a separate scheduler/recovery design review; annotations never authorize execution or replay.
- PHP uses synchronous-looking fiber calls and native value objects; `theme()`, `mode()`, `scopedModels()`, `thinkingLevel()`, and `events()` represent upstream properties. `hasUi` uses the PHP spelling. Nullable session-bound values when there is no session are existing behavior. Command completion remains synchronous and local.
- Preserve explicit user selection for managed OAuth accounts, same-account refresh, runtime/project scope restrictions, cancellation, and the existing tool-call pipeline. External Agent display history does not imply host-tool execution.
- `exec` retains pig's bounded output, timeout and turn cancellation; manual compaction refuses busy sessions instead of silently interrupting a turn. Web does not execute PHP terminal-component render callbacks. These differences are documented at their implementation boundaries.

## Verification and release

Before this final audit, the accumulated P0–P5 work passed the complete core suite (7,414 tests, 193,635 assertions, 35 skipped, no failures). Coordinate the affected independent extensions and bilingual documentation when releasing any incompatible signatures. No release is implied by an audit or a local commit.
