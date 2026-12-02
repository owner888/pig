import { escapeHtml, copyText } from "../utils.js";
import { t } from "../i18n.js";
import { renderDiff, renderDiffFromUnified } from "../markdown.js";
import { highlightDiffs } from "../difftext.js";

/** Browser affordances; all tools use the active theme's execution colors. */
const TOOL_CONFIGS = {
  bash: { icon: "⚡", defaultOpen: true },
  read: { icon: "📄", defaultOpen: false },
  edit: { icon: "✏️", defaultOpen: true },
  write: { icon: "💾", defaultOpen: true },
  grep: { icon: "🔍", defaultOpen: false },
  find: { icon: "🔎", defaultOpen: false },
  ls: { icon: "📁", defaultOpen: false },
  web_search: { icon: "🌐", defaultOpen: false },
  fetch_content: { icon: "🌐", defaultOpen: false },
  fetch_web_page: { icon: "🌐", defaultOpen: false },
  browse_web_page: { icon: "🖥️", defaultOpen: false },
  computer: { icon: "🖱️", defaultOpen: true },
  generate_image: { icon: "🎨", defaultOpen: true },
  // Its arguments are shown in the confirmation card drawn under it (`scheduleConfirmCard()`).
  schedule: { icon: "🕒", defaultOpen: false },
  codemode: { icon: "🧩", defaultOpen: true },
};

/**
 * ToolCard Component
 *
 * Browser tool execution cards sharing the TUI's result data and theme semantics:
 * - Specific tool icons and accent left-borders
 * - Status pills (running pulse, done checkmark, error badge)
 * - Rich action summaries (file paths, bash commands, diffs)
 * - Output copy action button
 * - Clean collapsible container
 */
/**
 * The copy button over a card's output, top right, staying in view as the output scrolls. The
 * header's button copies the command for `bash` — the thing one most often wants to run again —
 * so the output gets a button of its own, where code blocks keep theirs.
 */
function bodyCopyButton() {
  return `<button class="tool-body-copy" title="${escapeHtml(t("copy_output"))}" onclick="event.stopPropagation(); window.copyToolOutput?.(this)">📋</button>`;
}

/**
 * A running tool's `details.progress` (0 to 1) as a bar under the header, the first line of its
 * text beside it — the TUI's `[███░░░░░░░] label`. Under the header rather than in the body, so a
 * collapsed card shows it too, as it shows the footer; an update without one hides it.
 */
function drawProgress(element, progress, text) {
  const el = element.querySelector(".tool-progress");
  if (!el) return;
  if (typeof progress !== "number" || !(progress >= 0 && progress <= 1)) {
    el.hidden = true;
    return;
  }
  const label = String(text ?? "").split("\n")[0];
  el.innerHTML = `<div class="panel-meter-bar"><div style="width: ${Math.round(progress * 100)}%"></div></div>`
    + `<span class="tool-progress-label">${escapeHtml(label)}</span>`;
  el.hidden = false;
}

export class ToolCard {
  /** For a body drawn outside this class (`app.js`), so it gets the same button. */
  static bodyCopyButton() {
    return bodyCopyButton();
  }

  /** For a card drawn outside this class (`app.js`, after a reconnect), so it gets the same bar. */
  static drawProgress(element, progress, text) {
    drawProgress(element, progress, text);
  }

  constructor(evt) {
    this.toolCallId = evt.toolCallId;
    this.toolName = evt.toolName || "";
    this.args = evt.arguments || {};
    this.rawOutput = "";
    this.result = null;
    this.isError = false;
    this.isFinished = false;
    // The calls this tool made through the session while it ran (a codemode script's): rows under
    // the header, drawn live from the nested `tool_execution_*` events and, read back later, from
    // the result message's `nestedCalls` record — upstream's "shown inside their parent's row".
    this.nested = [];
    this.startTime = Date.now();

    const cfg = TOOL_CONFIGS[this.toolName] || { icon: "🔧", defaultOpen: true };
    this.config = cfg;

    this.element = document.createElement("div");
    this.element.id = `tool-${this.toolCallId}`;
    this.element.className = "tool-card";
    this.element.dataset.tool = this.toolName;
    this.element.dataset.args = JSON.stringify(this.args);

    this.renderInitial();
  }

  /** The path argument as the model wrote it — `file_path` too, as upstream reads it. */
  rawPath() {
    const path = this.args.file_path ?? this.args.path;
    return typeof path === "string" ? path : "";
  }

  getDisplayTitle() {
    const args = this.args;
    const limit = (format) => (args.limit === undefined || args.limit === null ? "" : format.replace("%s", String(args.limit)));
    switch (this.toolName) {
      case "bash": {
        const cmd = args.command || "";
        const timeout = Number(args.timeout) > 0 ? ` (timeout ${args.timeout}s)` : "";
        return `$ ${cmd}${timeout}`;
      }
      case "read":
        return compactRead(this.rawPath()) ?? `read ${this.rawPath()}${readRange(args.offset, args.limit)}`;
      case "edit":
        return `edit ${this.rawPath()}`;
      case "write":
        return `write ${this.rawPath()}`;
      // Upstream's titles: grep writes ` limit N`, find and ls ` (limit N)`.
      case "grep":
        return `grep /${args.pattern || ""}/ in ${args.path || "."}${args.glob ? ` (${args.glob})` : ""}${limit(" limit %s")}`;
      case "find":
        return `find ${args.pattern || ""} in ${args.path || "."}${limit(" (limit %s)")}`;
      case "ls":
        return `ls ${args.path || "."}${limit(" (limit %s)")}`;
      // pig-web-search's: `queries` and `urls` as pi-web-access takes them, or the one `query`/`url`.
      case "web_search": {
        const queries = Array.isArray(args.queries) && args.queries.length > 0 ? args.queries : [args.query || ""];
        return `web_search ${queries.map((q) => `"${q}"`).join(", ")}`;
      }
      case "fetch_content": {
        const urls = Array.isArray(args.urls) && args.urls.length > 0 ? args.urls : [args.url || ""];
        return `fetch_content ${urls.join(", ")}`;
      }
      case "fetch_web_page":
      case "browse_web_page":
        return `${this.toolName} ${args.url || ""}`;
      case "computer":
        return `computer ${args.action || "action"}${args.coordinate ? ` [${args.coordinate.join(", ")}]` : ""}${args.text ? ` "${args.text}"` : ""}`;
      case "generate_image":
        return `generate_image "${(args.prompt || "").slice(0, 50)}"`;
      // The script is the body, as upstream's codemode row draws it under the title.
      case "codemode":
        return "codemode";
      default:
        return callWithArgs(this.toolName, args);
    }
  }

  renderInitial() {
    const title = this.getDisplayTitle();
    const isExpanded = this.config.defaultOpen;

    let bodyHtml = "";
    const edits = this.toolName === "edit" ? editPairs(this.args) : null;
    if (edits) {
      bodyHtml = edits.map((edit) => renderDiff(edit.oldText, edit.newText)).join("");
    } else if (this.toolName === "codemode" && typeof this.args.code === "string") {
      bodyHtml = codemodeScript(this.args.code);
    } else {
      bodyHtml = `<div class="tool-terminal">${escapeHtml(t("tool_running"))}</div>`;
    }

    if (this.toolName === "bash") this.element.dataset.command = String(this.args.command ?? "");
    this.element.innerHTML = `
      <div class="tool-header">
        <div class="tool-header-left">
          <span class="tool-header-chevron ${isExpanded ? 'expanded' : ''}">▶</span>
          <span class="tool-header-icon">${this.config.icon}</span>
          <span class="tool-header-title" title="${escapeHtml(title)}">${escapeHtml(title)}</span>
        </div>
        <div class="tool-header-right">
          ${this.toolName === "bash" && typeof this.args.command === "string" && this.args.command !== ""
            ? `<button class="tool-copy-btn" title="${escapeHtml(t("copy_command"))}" onclick="event.stopPropagation(); window.copyToolCommand?.(this)">📋</button>`
            : `<button class="tool-copy-btn" title="${escapeHtml(t("copy"))}" onclick="event.stopPropagation(); window.copyToolOutput?.(this)">📋</button>`}
          <span class="tool-header-status running">
            <span class="tool-status-dot"></span>
            ${escapeHtml(t("tool_running"))}
          </span>
        </div>
      </div>
      <div class="tool-progress" hidden></div>
      <div class="tool-nested" hidden></div>
      <div class="tool-body ${isExpanded ? 'expanded' : ''}">${bodyHtml}</div>
      <div class="tool-details-footer" hidden></div>
    `;

    const header = this.element.querySelector(".tool-header");
    // The title can be selected and copied; a click that ends a selection in the header is that
    // selection, not a request to expand or collapse.
    header.addEventListener("click", () => {
      const selection = window.getSelection?.();
      if (selection && !selection.isCollapsed && header.contains(selection.anchorNode)) return;
      this.toggleExpand();
    });
  }

  toggleExpand() {
    const body = this.element.querySelector(".tool-body");
    const chevron = this.element.querySelector(".tool-header-chevron");
    if (!body || !chevron) return;

    const scroller = this.element.closest?.(".chat-scroll");
    const wasExpanded = body.classList.contains("expanded");
    const isExp = !wasExpanded;

    body.getAnimations?.().forEach((a) => a.cancel());

    const currentPad = scroller ? (parseFloat(scroller.dataset.collapsePad || "0") || 0) : 0;
    const basePad = scroller
      ? Math.max(0, (parseFloat(window.getComputedStyle?.(scroller)?.paddingBottom || "16") || 16) - currentPad)
      : 16;

    // Web Animations API (SwiftUI spring curve `cubic-bezier(0.32, 0.72, 0, 1)`):
    // Before collapsing, pre-reserve any bottom headroom the scroller will need at height 0 so
    // `scrollTop` is never clamped on any animation frame and the clicked header stays pinned.
    if (typeof body.animate === "function") {
      if (!isExp) {
        const startHeight = body.offsetHeight;
        if (scroller && startHeight > 0) {
          const maxWithoutPadAfter = (scroller.scrollHeight - currentPad - startHeight) - scroller.clientHeight;
          const neededPad = Math.max(0, Math.ceil(scroller.scrollTop - maxWithoutPadAfter));
          if (neededPad > currentPad) {
            scroller.dataset.collapsePad = String(neededPad);
            scroller.style.paddingBottom = `${basePad + neededPad}px`;
          }
          scroller.dataset.userToggling = "1";
        }
        chevron.classList.remove("expanded");
        body.style.overflow = "hidden";
        const anim = body.animate([
          { height: `${startHeight}px`, paddingTop: "12px", paddingBottom: "12px", opacity: 1 },
          { height: "0px", paddingTop: "0px", paddingBottom: "0px", opacity: 0 },
        ], { duration: 220, easing: "cubic-bezier(0.32, 0.72, 0, 1)" });
        const finish = (done) => {
          if (done) body.classList.remove("expanded");
          body.style.overflow = "";
          if (scroller) {
            scroller.lastScrollHeight = scroller.scrollHeight;
            delete scroller.dataset.userToggling;
          }
        };
        anim.onfinish = () => finish(true);
        anim.oncancel = () => finish(false);
        return;
      }

      body.classList.add("expanded");
      chevron.classList.add("expanded");
      const endHeight = body.offsetHeight;
      if (scroller) scroller.dataset.userToggling = "1";
      body.style.overflow = "hidden";
      const anim = body.animate([
        { height: "0px", paddingTop: "0px", paddingBottom: "0px", opacity: 0 },
        { height: `${endHeight}px`, paddingTop: "12px", paddingBottom: "12px", opacity: 1 },
      ], { duration: 220, easing: "cubic-bezier(0.32, 0.72, 0, 1)" });
      const finish = () => {
        body.style.overflow = "";
        if (scroller) {
          if (scroller.dataset.collapsePad) {
            const p = parseFloat(scroller.dataset.collapsePad || "0") || 0;
            const maxWithout = (scroller.scrollHeight - p) - scroller.clientHeight;
            const stillNeeded = Math.max(0, Math.ceil(scroller.scrollTop - maxWithout));
            if (stillNeeded <= 0) {
              delete scroller.dataset.collapsePad;
              scroller.style.paddingBottom = "";
            } else if (stillNeeded < p) {
              scroller.dataset.collapsePad = String(stillNeeded);
              scroller.style.paddingBottom = `${basePad + stillNeeded}px`;
            }
          }
          scroller.lastScrollHeight = scroller.scrollHeight;
          delete scroller.dataset.userToggling;
        }
      };
      anim.onfinish = finish;
      anim.oncancel = finish;
      return;
    }

    body.classList.toggle("expanded", isExp);
    chevron.classList.toggle("expanded", isExp);
  }

  /** @param {number} [progress] the update's `details.progress`, drawn as a bar when it has one */
  updateProgress(output, progress) {
    if (output === undefined || output === null) return;
    this.rawOutput = String(output);
    drawProgress(this.element, progress, this.rawOutput);
    const body = this.element.querySelector(".tool-body");
    if (!body) return;

    if (this.toolName === "edit") return; // keep diff view intact
    if (this.toolName === "codemode") return; // the script stays until the result

    body.innerHTML = bodyCopyButton() + `<div class="tool-terminal">${this.#terminalHtml(this.rawOutput)}</div>`;
  }

  /** A command's output, with any unified diff in it coloured (`difftext.js`). */
  #terminalHtml(text) {
    return this.toolName === "bash" ? highlightDiffs(text, escapeHtml) : escapeHtml(text);
  }

  /** A nested call started: a row, running. */
  nestedStart({ toolCallId, toolName, args }) {
    this.nested.push({ id: toolCallId, name: toolName || "", arguments: args, status: "running", startedAt: Date.now() });
    this.#renderNested();
  }

  /** A nested call ended: its row's status, time and, on an error, the first line of what it said. */
  nestedEnd({ toolCallId, isError, durationMs, result }) {
    const row = this.nested.find((r) => r.id === toolCallId);
    if (!row) return;
    row.status = isError ? "error" : "ok";
    row.durationMs = durationMs ?? Date.now() - row.startedAt;
    if (isError) {
      const text = (result?.content || []).filter((b) => b?.type === "text").map((b) => b.text || "").join("\n").trim();
      if (text) row.error = text.split("\n")[0].slice(0, 200);
    }
    this.#renderNested();
  }

  /** The record a finished result carries (`nestedCalls`), for a conversation read back later. */
  #nestedFromRecord(record) {
    const calls = Array.isArray(record?.calls) ? record.calls : [];
    this.nested = calls.map((call) => ({
      id: call.id,
      name: call.name || "",
      arguments: call.arguments,
      argumentsBytes: call.argumentsBytes,
      status: call.status === "unfinished" ? "running" : call.status,
      durationMs: call.durationMs,
      error: call.error ? String(call.error).split("\n")[0].slice(0, 200) : undefined,
    }));
    this.nestedIncomplete = record && record.complete === false;
  }

  #renderNested() {
    const el = this.element.querySelector(".tool-nested");
    if (!el) return;
    // A codemode result lists its calls itself (`details.calls`, with costs); no second list.
    const own = Array.isArray(this.result?.details?.calls);
    if (this.nested.length === 0 || own) {
      el.hidden = true;
      el.innerHTML = "";
      return;
    }
    const icon = { running: "…", ok: "✓", error: "✗" };
    const rows = this.nested.map((row) => {
      const args = row.arguments && typeof row.arguments === "object"
        ? Object.entries(row.arguments).map(([k, v]) => `${k}=${typeof v === "string" ? v : JSON.stringify(v)}`).join(" ")
        : row.argumentsBytes ? t("nested_args_omitted", { size: formatSize(row.argumentsBytes) }) : "";
      const shown = args.length > 80 ? `${args.slice(0, 77)}...` : args;
      const duration = row.durationMs === undefined ? "" : row.durationMs < 1000 ? `${Math.round(row.durationMs)}ms` : `${(row.durationMs / 1000).toFixed(1)}s`;
      return `<div class="tool-nested-row" data-status="${row.status}">`
        + `<span class="tool-nested-icon">${icon[row.status] ?? "⊘"}</span>`
        + `<span class="tool-nested-name">${escapeHtml(row.name)}</span>`
        + (shown ? ` <span class="tool-nested-args" title="${escapeHtml(args)}">${escapeHtml(shown)}</span>` : "")
        + (duration ? ` <span class="tool-nested-time">${duration}</span>` : "")
        + (row.error ? `<div class="tool-nested-error">${escapeHtml(row.error)}</div>` : "")
        + `</div>`;
    });
    if (this.nestedIncomplete) rows.push(`<div class="tool-nested-row tool-nested-note">${escapeHtml(t("nested_incomplete"))}</div>`);
    el.innerHTML = rows.join("");
    el.hidden = false;
  }

  finish({ result, isError, nestedCalls }) {
    this.isFinished = true;
    this.isError = !!isError;
    this.result = result;
    if (nestedCalls) this.#nestedFromRecord(nestedCalls);
    this.#renderNested();

    const elapsed = ((Date.now() - this.startTime) / 1000).toFixed(1);

    const statusEl = this.element.querySelector(".tool-header-status");
    if (statusEl) {
      statusEl.className = `tool-header-status ${this.isError ? 'error' : 'done'}`;
      statusEl.innerHTML = this.isError
        ? `<span>✖</span> ${escapeHtml(t("tool_failed"))}`
        : `<span>✔</span> ${escapeHtml(t("tool_done"))} <span class="tool-duration">${elapsed}s</span>`;
    }

    this.element.dataset.status = this.isError ? "error" : "done";
    drawProgress(this.element, undefined);
    const body = this.element.querySelector(".tool-body");
    if (body) {
      body.innerHTML = bodyCopyButton() + this.formatResultBody();
      if (this.isError) {
        body.classList.add("expanded");
        this.element.querySelector(".tool-header-chevron")?.classList.add("expanded");
      }
    }
    // Status and truncation must remain visible even when the output is collapsed.
    const footer = this.element.querySelector(".tool-details-footer");
    footer.textContent = this.#resultNotes().join("\n");
    footer.hidden = footer.textContent === "";
    this.result = null;
    this.rawOutput = "";
    this.args = {};
    delete this.element.dataset.args;
  }

  /**
   * Upstream's warning lines, which stay visible with the card collapsed: what the tool left
   * out, from its details. The exit code and a cancel are not repeated — the output says them.
   */
  #resultNotes() {
    const det = this.result?.details;
    if (!det || typeof det !== "object") return [];
    const tr = det.truncation && typeof det.truncation === "object" ? det.truncation : null;
    const cut = !!tr?.truncated;
    const size = formatSize(Number(tr?.maxBytes) || 50 * 1024);
    switch (this.toolName) {
      case "bash": {
        const parts = [];
        if (det.fullOutputPath) parts.push(t("full_output", { path: det.fullOutputPath }));
        if (cut) parts.push(tr.truncatedBy === "lines"
          ? t("truncated_showing", { shown: tr.outputLines, total: tr.totalLines })
          : t("truncated_shown", { shown: tr.outputLines, size }));
        return parts.length ? [`[${parts.join(". ")}]`] : [];
      }
      case "read":
        if (!cut) return [];
        if (tr.firstLineExceedsLimit) return [`[${t("first_line_exceeds", { size })}]`];
        return [`[${tr.truncatedBy === "lines"
          ? t("truncated_read_lines", { shown: tr.outputLines, total: tr.totalLines, max: tr.maxLines || 2000 })
          : t("truncated_shown", { shown: tr.outputLines, size })}]`];
      case "ls":
      case "find":
      case "grep": {
        const what = [
          det.entryLimitReached ? t("limit_entries", { count: det.entryLimitReached }) : null,
          det.resultLimitReached ? t("limit_results", { count: det.resultLimitReached }) : null,
          det.matchLimitReached ? t("limit_matches", { count: det.matchLimitReached }) : null,
          cut ? t("limit_size", { size }) : null,
          det.linesTruncated ? t("limit_long_lines") : null,
        ].filter(Boolean);
        return what.length ? [`[${t("truncated_limits", { what: what.join(", ") })}]`] : [];
      }
      default:
        return det.notice ? [det.notice] : [];
    }
  }

  formatResultBody() {
    const result = this.result;
    if (result === undefined || result === null) {
      return "";
    }

    // The execution result's diff wins over the arguments' preview.
    if (this.toolName === "edit" && result.details?.diff) {
      this.rawOutput = result.details.diff;
      return renderDiffFromUnified(result.details.diff);
    }

    // 2. Extract text and images if structured AgentToolResult
    let textOutput = "";
    const images = [];

    if (typeof result === "string") {
      textOutput = result;
    } else if (Array.isArray(result)) {
      for (const item of result) {
        if (item?.type === "text" && item.text) textOutput += item.text;
        if (item?.type === "image" && (item.data || item.url)) images.push(item);
      }
    } else if (result.content && Array.isArray(result.content)) {
      for (const item of result.content) {
        if (item?.type === "text" && item.text) textOutput += item.text;
        if (item?.type === "image" && (item.data || item.url)) images.push(item);
      }
    } else if (result.output) {
      textOutput = typeof result.output === "string" ? result.output : JSON.stringify(result.output, null, 2);
    } else if (result.text) {
      textOutput = result.text;
    } else {
      textOutput = JSON.stringify(result, null, 2);
    }

    // Upstream's: the tool's own `[… Full output: …]` footer goes, since the warning says it.
    const det = result?.details;
    if (this.toolName === "bash" && det?.fullOutputPath && det?.truncation?.truncated) {
      const footer = textOutput.lastIndexOf("\n\n[");
      if (footer !== -1 && textOutput.trimEnd().endsWith("]") && textOutput.slice(footer).includes(det.fullOutputPath)) {
        textOutput = textOutput.slice(0, footer).trimEnd();
      }
    }

    this.rawOutput = textOutput;

    let imagesHtml = "";
    if (images.length > 0) {
      imagesHtml = `<div class="msg-images-grid" style="margin-top:8px;">${images.map(img => `<img src="${escapeHtml(img.url || `data:${img.mimeType || 'image/png'};base64,${img.data}`)}" loading="lazy" class="msg-image-thumb" onclick="window.openImageLightbox?.(this.src)" title="${escapeHtml(t("open_full_image"))}">`).join("")}</div>`;
    }

    if (this.toolName === "codemode") {
      this.rawOutput = textOutput;
      return codemodeResult(this.args.code, result, this.isError) + imagesHtml;
    }
    const edits = !this.isError && this.toolName === "edit" ? editPairs(this.args) : null;
    if (edits) {
      return edits.map((edit) => renderDiff(edit.oldText, edit.newText)).join("") + imagesHtml;
    }
    // Upstream's write: the content without `\r` or trailing blank lines; a failure under it in red.
    if (this.toolName === "write") {
      const content = this.args.content ?? "";
      const shown = typeof content === "string"
        ? `<div class="tool-terminal">${escapeHtml(content.replace(/\r/g, "").replace(/\n+$/, ""))}</div>`
        : `<div class="tool-terminal tool-error-text">${escapeHtml(t("invalid_content_arg"))}</div>`;
      this.rawOutput = typeof content === "string" ? content : "";
      const failure = this.isError && textOutput ? `<div class="tool-terminal tool-error-text">${escapeHtml(textOutput)}</div>` : "";
      return shown + failure + imagesHtml;
    }

    return `<div class="tool-terminal">${this.#terminalHtml(textOutput)}</div>${imagesHtml}`;
  }
}

// Global copy handlers: the output, and a command's own text.
if (typeof window !== "undefined") {
  const copyWithMark = (btn, text) => {
    const show = (mark, color) => {
      btn.innerText = mark;
      btn.style.color = color;
      setTimeout(() => {
        btn.innerText = "📋";
        btn.style.color = "";
      }, 1500);
    };
    copyText(text).then(
      () => show("✓", "var(--color-tool-diff-added)"),
      (error) => {
        console.error("Copy failed:", error);
        show("✗", "var(--color-error)");
      },
    );
  };
  window.copyToolOutput = function(btn) {
    const card = btn.closest(".tool-card");
    if (!card) return;
    const terminal = card.querySelector(".tool-terminal") || card.querySelector(".diff-container");
    // textContent, not innerText: a collapsed card's body is not rendered, and what innerText
    // answers for that differs between browsers.
    const text = terminal ? terminal.textContent : "";
    if (text) copyWithMark(btn, text);
  };
  window.copyToolCommand = function(btn) {
    const command = btn.closest(".tool-card")?.dataset.command ?? "";
    if (command) copyWithMark(btn, command);
  };
}

/** Upstream's `COMPACT_RESOURCE_FILE_NAMES`. */
const COMPACT_RESOURCE_FILES = ["AGENTS.override.md", "AGENTS.md", "AGENTS.MD", "CLAUDE.md", "CLAUDE.MD"];

/** Upstream's `formatCompactReadCall()`: a skill or an AGENTS/CLAUDE file as one label, or null. */
/**
 * An edit call's `{oldText, newText}` pairs, in whichever shape its arguments came — `edits[]`,
 * `edits` as a JSON string or as one object, or the top-level `oldText`/`newText` of a session
 * saved before `edits[]` — as `EditTool::prepare()` reads them. Null when they are not (yet) whole.
 */
export function editPairs(args) {
  const isPair = (value) => value !== null && typeof value === "object" && !Array.isArray(value)
    && typeof value.oldText === "string" && typeof value.newText === "string";
  let edits = args?.edits;
  if (typeof edits === "string") {
    try {
      edits = JSON.parse(edits);
    } catch {
      // Not JSON: the tool leaves it for its schema to refuse, so there are no edits to draw.
      edits = undefined;
    }
  }
  edits = isPair(edits) ? [edits] : Array.isArray(edits) ? [...edits] : [];
  if (typeof args?.oldText === "string" && typeof args?.newText === "string") {
    edits.push({ oldText: args.oldText, newText: args.newText });
  }
  return edits.length > 0 && edits.every(isPair) ? edits : null;
}

function compactRead(path) {
  if (!path) return null;
  const parts = path.split(/[\\/]/).filter(Boolean);
  const file = parts.at(-1) || "";
  if (file === "SKILL.md") return `[skill] ${parts.at(-2) || file}`;
  if (COMPACT_RESOURCE_FILES.includes(file)) return `read resource ${path}`;
  return null;
}

/** Upstream's `formatReadLineRange()`: `:start`, `:start-end`, or nothing. */
function readRange(offset, limit) {
  if (offset === undefined && limit === undefined) return "";
  const start = offset === undefined ? 1 : Number(offset);
  if (!Number.isFinite(start)) return "";
  if (limit === undefined) return `:${start}`;
  if (!Number.isFinite(Number(limit))) return "";
  const end = start + Number(limit) - 1;
  return `:${start}${end !== 0 ? `-${end}` : ""}`;
}

/** Upstream's `formatToolCallWithArgs()`, collapsed: `name key=value …`, cut to 100 characters. */
function callWithArgs(name, args) {
  const entries = Object.entries(args || {});
  if (entries.length === 0) return name;
  const pairs = entries.map(([key, value]) => `${key}=${JSON.stringify(value)}`).join(" ");
  return `${name} ${pairs.length > 100 ? `${pairs.slice(0, 97)}...` : pairs}`;
}

/** `Truncate::size()`. */
function formatSize(bytes) {
  if (bytes < 1024) return `${bytes}B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)}KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)}MB`;
}

function codemodeScript(code) {
  const text = String(code).replace(/\r/g, "").replace(/\t/g, "    ").trimEnd();
  return text ? `<div class="tool-terminal">${escapeHtml(text)}</div>` : "";
}

/** Cents for larger amounts, two significant digits for fractions of a cent — upstream's `formatCost()`. */
function formatCost(cost) {
  return `$${cost >= 0.01 ? cost.toFixed(2) : cost.toPrecision(2)}`;
}

/**
 * Upstream's codemode result: the script, the nested calls with their status, time and cost (and
 * the total when more than one was priced), then the output without the `Script completed` header,
 * red when the run failed.
 */
function codemodeResult(code, result, isError) {
  const parts = [codemodeScript(code ?? "")];
  const calls = Array.isArray(result?.details?.calls) ? result.details.calls : [];
  if (calls.length > 0) {
    const icon = { running: "…", ok: "✓", error: "✗" };
    const lines = calls.map((call) => {
      const duration = call.durationMs === undefined ? "" : call.durationMs < 1000 ? ` ${Math.round(call.durationMs)}ms` : ` ${(call.durationMs / 1000).toFixed(1)}s`;
      const cost = call.cost ? ` ${formatCost(call.cost)}` : "";
      const error = call.error ? `\n    ${String(call.error).split("\n").join("\n    ")}` : "";
      return `${icon[call.status] ?? "⊘"} ${call.name}${call.args ? ` ${call.args}` : ""}${duration}${cost}${error}`;
    });
    const priced = calls.filter((call) => call.cost);
    if (priced.length > 1) lines.push(`Model calls: ${formatCost(priced.reduce((sum, call) => sum + call.cost, 0))}`);
    parts.push(`<div class="tool-terminal">${escapeHtml(lines.join("\n"))}</div>`);
  }
  const blocks = Array.isArray(result?.content) ? result.content : [];
  const header = /^Script (completed|failed)\nWall time [\d.]+ seconds\nOutput:\n$/;
  const output = blocks
    .filter((block, index) => !(index === 0 && block?.type === "text" && header.test(block.text || "")))
    .map((block) => (block?.type === "text" ? block.text || "" : "[image]"))
    .join("\n")
    .trim();
  if (output) parts.push(`<div class="tool-terminal${isError ? " tool-error-text" : ""}">${escapeHtml(output.replace(/\t/g, "    "))}</div>`);
  return parts.join("");
}
