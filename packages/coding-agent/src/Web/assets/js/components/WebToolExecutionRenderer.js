// The Web implementation of the tool-card lifecycle: the RPC tool_execution_* events
// are the same start/update/finish contract consumed by the PHP TUI adapter.
// ToolExecutionComponent owns all drawing; this adapter only connects events to existing instances.
export class WebToolExecutionRenderer {
  constructor({ create, append, textOf, progressFallback, finishFallback }) {
    this.create = create;
    this.append = append;
    this.textOf = textOf;
    this.progressFallback = progressFallback;
    this.finishFallback = finishFallback;
  }

  parent(tab, id) {
    const cards = tab?.toolCards;
    return cards?.get(id) ?? cards?.get(String(id).split("/")[0]) ?? null;
  }

  start(tab, event, { replay = false } = {}) {
    if (event.parentToolCallId) {
      this.parent(tab, event.parentToolCallId)?.nestedStart(event);
      return;
    }
    if (tab) tab.toolCards ||= new Map();
    const old = tab?.toolCards?.get(event.toolCallId);
    // Continuing an interrupted run updates the card already drawn, not a second one.
    if (!replay && old?.element.isConnected) return;
    const card = this.create({ ...event, arguments: event.args });
    tab?.toolCards?.set(event.toolCallId, card);
    this.append(card);
  }

  update(tab, event) {
    if (event.parentToolCallId) return; // nested progress belongs to its parent
    const card = tab?.toolCards?.get(event.toolCallId);
    const output = this.textOf(event.partialResult?.content);
    const progress = event.partialResult?.details?.progress;
    if (card?.element.isConnected) {
      card.updateProgress(output, progress);
    } else {
      this.progressFallback({ toolCallId: event.toolCallId, output, progress });
    }
  }

  finish(tab, event, { replay = false } = {}) {
    if (event.parentToolCallId) {
      this.parent(tab, event.parentToolCallId)?.nestedEnd(event);
      return;
    }
    let card = tab?.toolCards?.get(event.toolCallId);
    tab?.toolCards?.delete(event.toolCallId);
    if (replay && !card) {
      // History can contain a result whose preceding call is not in the page.
      card = this.create({ toolCallId: event.toolCallId, toolName: event.toolName || "tool", arguments: {} });
      this.append(card);
    }
    if (card && (replay || card.element.isConnected)) {
      card.finish({ result: event.result, isError: event.isError, nestedCalls: event.nestedCalls, presentation: event.presentation, durationMs: event.durationMs });
    } else {
      this.finishFallback(event);
    }
  }
}
