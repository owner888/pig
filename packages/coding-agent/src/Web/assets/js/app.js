/**
 * Main application controller for pig web UI (Native ES Module).
 */

import "./viewport.js";
import { autoFocus, escapeHtml, copyText, cleanSessionTitle, formatSessionFilename, openModal, enterModalLayer, leaveModalLayer, isTopModal, apiFetch } from "./utils.js";
import { t, __t, currentLocale, setLocale, applyI18n, onLocaleChanged, loadExtensionLocales, openLangModal, customLocales, extensionLocales, translateSettings, translateRequest, needsTranslation } from "./i18n.js";
import { openThemeModal, initTheme, applyTheme, hasTheme, onThemeApplied, currentTheme } from "./theme.js";
import { clientId, network } from "./network.js";
import { renderMarkdown, renderDiff, renderDiffFromUnified, copyCode, copyQuote } from "./markdown.js";
import { fileKindOf, fileLineCount, fileTileHtml, humanSize, isDocumentPreview, isTextPreview, TEXT_PREVIEW_LIMIT } from "./files.js";
import { createPanels } from "./panels.js";
import { ThinkingBlock } from "./components/ThinkingBlock.js";
import { ToolExecutionComponent, fitCollapsePad } from "./components/ToolExecutionComponent.js";
import { WebToolExecutionRenderer } from "./components/WebToolExecutionRenderer.js";
import { EmptyState } from "./components/EmptyState.js";
import { openImageLightbox } from "./components/ImageLightbox.js";
import { openFileViewer } from "./components/FileViewer.js";
import { COMMANDS, SlashAutocomplete } from "./components/SlashAutocomplete.js";
import { pickBranch, showMemory } from "./components/SessionCommands.js";
import { primeAttention, notifyAway, onPushOpen } from "./attention.js";
import { onScreenKeyboard, watchKeyboard } from "./keyboard.js";
import { away, catchUp, overCap, DRAWS_MESSAGES } from "./catchup.js";
import { createHookState, applyHookRequest, widgetsAt, clearWorkspaceWidgets, statusHtml, ansiToHtml, notifyKind, countdownTitle, timeoutSeconds, slashCommandsFrom } from "./hooks.js";
import { WebTerminal } from "./components/WebTerminal.js";
import { NodeWorkbench } from "./components/NodeWorkbench.js";
import { restoreTerminals } from "./terminal-session.js";
import { createScheduledPages, watchScheduledTasks, scheduleConfirmCard, SCHEDULE_ICONS } from "./components/ScheduledTasks.js";
import { openCwdPicker, folderName } from "./components/CwdPicker.js";
import { Workspace } from "./components/Workspace.js";
import { ConversationBrowser, sessionImageUrl } from "./components/ConversationBrowser.js";
import { attachSelectSheet } from "./components/SelectSheet.js";

    const chatArea = document.getElementById("chat-area");
    const promptInput = document.getElementById("prompt-input");
    const sendBtn = document.getElementById("send-btn");
    const stopBtn = document.getElementById("stop-btn");
    const attachBtn = document.getElementById("attach-btn");
    const attachMenu = document.getElementById("attach-menu");
    const pendingImagesBar = document.getElementById("pending-images");
    const toggleSidebar = document.getElementById("toggle-sidebar");
    const sidebar = document.getElementById("sidebar");
    const sidebarList = document.getElementById("sidebar-list");
    const cwdDisplay = document.getElementById("cwd-display");
    const sessionTitleDisplay = document.getElementById("session-title-display");
    const sessionFileBadge = document.getElementById("session-file-badge");
    const sessionFileText = document.getElementById("session-file-text");
    const filenameDisplay = sessionFileText;
    const telemetryStats = document.getElementById("telemetry-stats");
    const providerSelect = document.getElementById("provider-select");
    const modelSelect = document.getElementById("model-select");
    const thinkingSelect = document.getElementById("thinking-select");
    const serviceTierSelect = document.getElementById("service-tier-select");
    const scrollBottomBtn = document.getElementById("scroll-bottom-btn");
    const newSessionBtn = document.getElementById("new-session-btn");
    const newCustomSessionBtn = document.getElementById("new-custom-session-btn");
    const searchSessionsBtn = document.getElementById("search-sessions-btn");
    const sidebarBackdrop = document.getElementById("sidebar-backdrop");
    const langBtn = document.getElementById("lang-btn");
    const themeBtn = document.getElementById("theme-btn");

    let tabSeq = 0;

    // The scheduled tasks' pages (`createScheduledPages()`), made at boot, and the task whose page is open.
    let scheduledPages = null;
    let openTaskId = null;
    let workspace = null; // one browser pane, active conversation's hook state

    // 32 hex digits. `crypto.getRandomValues()` rather than `randomUUID()`, which a page served over
    // plain http to another device does not have.
    const randomHex = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, "0")).join("");
    // This page load's id, the same across reconnects (`HttpServer`'s `start_session`).
    const pageId = randomHex();

    class Tab {
      constructor(cwd, sessionFile, incognito = false, custom = null) {
        this.id = "tab-" + (++tabSeq);
        this.cwd = cwd;
        // A private session (`pig --incognito`): no file, not kept among the tabs a reload reopens.
        this.incognito = !!incognito;
        // A custom session ("New custom session"): `{tools, disabledExtensions}`, what its child is
        // started with (`HttpServer::customSession()`). Sent with every `start_session`, so a child
        // started again for this tab is started the same way.
        this.custom = custom;
        this.sessionFile = this.incognito ? null : (sessionFile || null);   // null until the child names its file
        this.sessionPath = null;
        this.name = null;
        this.opening = null;
        this.bound = false;
        this.pending = new Map();                 // rpc id -> {resolve, reject, timer}
        this.nextId = 0;
        this.state = null;                        // last get_state answer
        this.ended = false;                       // the child is gone; next bind restarts it

        // Stream state, per tab.
        this.isRunning = false;
        this.compaction = null;
        // What is waiting to go in, from `queue_update`, and what has just left that queue and is
        // about to arrive as a user message — drawn then, and not when it was typed.
        this.queue = { steering: [], followUp: [] };
        this.delivering = [];
        // Prompts this page sent that started a run and whose user message is still to arrive:
        // drawn when they were sent, so their `message_start` is not drawn again. Any other user
        // message that starts a run is someone else's — another device's page on the same
        // conversation, an extension's `sendUserMessage()` — and is drawn when it arrives.
        this.echoes = 0;
        this.currentAssistantBlock = null;
        this.currentAssistantText = "";
        this.textFrame = null;
        this.textDirty = false;
        this.currentThinkingText = "";
        this.currentThinkingBox = null;
        this.userScrolledUp = false;
        this.toolCards = new Map();
        this.unsent = null;             // {text, requestId} of a prompt whose answer was lost (see sendPrompt)
        this.bashCards = new Map();   // rpc id -> ToolExecutionComponent for a `!command`
        this.bashRunning = false;     // a `!command` is in flight (Stop sends abort_bash)
        this._emptyState = null;
        this.hook = createHookState();  // what this child's extensions have put on screen
        this.workspaceKey = null;      // selected workspace section in this tab
        this.commands = [];             // `get_commands`: extension, prompt template and skill commands
        this.resources = null;          // `get_loaded_resources`: what the welcome lists, as the TUI's header does
        this.promptHistory = [];        // prompts sent from this tab, newest first (`rememberPrompt()`)
        this.historyIndex = -1;         // -1: not browsing; 0: the newest; 1: the one before …
        this.historyDraft = null;       // what was being typed when browsing began
        // What is in the input box for this tab: its text while another tab is on screen, and its
        // attachments always — the page's `pendingImages`/`pendingFiles`/`uploadingFiles` are the
        // active tab's arrays themselves (`openTab()`), so a picture read or a file uploaded after a
        // switch still lands in the tab it was added to.
        this.draft = { text: "", images: [], files: [], uploads: [] };
        this.messagesLoaded = false;    // until the first `get_messages` is drawn, which clears the chat
        this.stale = false;             // events not drawn while away (`catchup.js`): the last page is loaded when seen
        this.liveMessages = 0;          // messages added live since the last page was drawn (`LIVE_CAP`)
        this.earlyNotices = [];         // `notify` lines that arrived before that, drawn after it

        this.scroller = document.createElement("div");
        this.scroller.className = "chat-scroll";
        this.scroller.hidden = true;
        // The browser waits for a few pixels of movement before it starts scrolling.
        // Keep the line under the finger still during that interval too.
        this.scroller.addEventListener("touchstart", ({ target }) => {
          this.touching = true;
          // Streaming Markdown can replace the touched paragraph before release.
          // The end event still goes to it, not to its former parent.
          const release = () => {
            target.removeEventListener("touchend", release);
            target.removeEventListener("touchcancel", release);
            this.touching = false;
            if (this.followOnRelease) {
              this.followOnRelease = false;
              scrollToBottomIfNeeded(this);
            }
          };
          target.addEventListener("touchend", release, { passive: true });
          target.addEventListener("touchcancel", release, { passive: true });
        }, { passive: true });

        // Even a small step up must stop following before the next delta pulls it back.
        // scrollTop can be fractional; scrollHeight and clientHeight are rounded.
        this.lastScrollTop = 0;
        this.scroller.addEventListener("scroll", () => {
          const top = this.scroller.scrollTop;
          if (!this.scroller.dataset.userToggling) fitCollapsePad(this.scroller);
          const d = this.scroller.scrollHeight - top - this.scroller.clientHeight;
          if (d <= 1 && !this.scroller.dataset.collapsePad) this.userScrolledUp = false;
          else if (top < this.lastScrollTop) this.userScrolledUp = true;
          this.lastScrollTop = top;
          if (this === active) scrollBottomBtn.style.display = this.userScrolledUp ? "flex" : "none";
          // Coming up on the top of what is drawn: draw the part before it (`backfill()`), asking
          // the child for it first once what was fetched has all been drawn (`fetchOlder()`).
          if (this.olderMessages && nearTop(this)) backfill(this, 0);
          else if (this.remoteStart > 0 && nearTop(this)) fetchOlder(this);
        });
        // A block that grows after it was added (an image decoding, a card filling in) is followed too.
        // Only growth (`scrollHeight > this.lastScrollHeight`) scrolls to the bottom: when the user
        // collapses a tool card or `<details>` block, `scrollHeight` shrinks, and pulling `scrollTop`
        // down to `scrollHeight` would yank the clicked header from the top of the screen to the middle.
        this.scroller.lastScrollHeight = 0;
        this.blockResized = new ResizeObserver(() => {
          if (!this.scroller.dataset.userToggling) fitCollapsePad(this.scroller);
          const h = this.scroller.scrollHeight;
          if (this.scroller.dataset?.userToggling) {
            this.scroller.lastScrollHeight = h;
            this.lastScrollTop = this.scroller.scrollTop;
            return;
          }
          const grew = h > (this.scroller.lastScrollHeight || 0);
          this.scroller.lastScrollHeight = h;
          if (grew) scrollToBottomIfNeeded(this);
        });
        this.scrollerObserver = new MutationObserver((records) => {
          for (const r of records) {
            for (const n of r.addedNodes) if (n.nodeType === Node.ELEMENT_NODE) this.blockResized.observe(n);
            for (const n of r.removedNodes) if (n.nodeType === Node.ELEMENT_NODE) this.blockResized.unobserve(n);
          }
        });
        this.scrollerObserver.observe(this.scroller, { childList: true });
        chatArea.appendChild(this.scroller);
      }

      // A wheel or touch move can change scrollTop before the scroll event runs.
      get readingHistory() {
        return this.userScrolledUp || this.scroller.scrollTop < this.lastScrollTop;
      }

      // The welcome shown until the first message. While it is there the conversation has not
      // started, and its folder can still be changed (`drawCwdChip()`).
      get emptyState() { return this._emptyState; }
      set emptyState(value) {
        this._emptyState = value;
        if (this === active) drawCwdChip();
        // The welcome lists what the conversation loaded: what is known now, and the rest when
        // its process answers.
        if (value) {
          value.setResources(this.resources);
          this.loadResources();
        }
      }

      get key() { return (this.cwd || "") + "::" + (this.sessionFile || ((this.incognito ? "__incognito__::" : "__new__::") + clientId + ":" + this.id)); }

      subscribe() {
        this.bound = false;
        network.send({
          type: "start_session",
          tabId: this.id,
          cwd: this.cwd,
          sessionFile: this.sessionFile || undefined,
          incognito: this.incognito || undefined,
          custom: this.custom || undefined,
          // So a reconnect finds this tab's child again even before its conversation is saved.
          pageId,
          // The page's theme, so a child started for this tab draws its extensions' colours in it
          // from the first line — `session_start` included.
          theme: currentTheme || undefined,
        });
      }

      // A burst of deltas may arrive between two paints. Keep the text immediately,
      // but parse Markdown only once for the visible tab. On a message boundary flush
      // synchronously, before a tool, translation or new answer takes over the block.
      queueText() {
        this.textDirty = true;
        if (this === active && this.textFrame === null) {
          this.textFrame = requestAnimationFrame(() => {
            this.textFrame = null;
            if (this === active) this.flushText();
          });
        }
      }

      flushText() {
        if (!this.textDirty) return;
        this.cancelText();
        this.render(drawStreamingText);
      }

      cancelText() {
        if (this.textFrame !== null) cancelAnimationFrame(this.textFrame);
        this.textFrame = null;
        this.textDirty = false;
      }

      close() {
        this.closed = true;
        clearHookDialogs(this);
        this.cancelText();
        this.olderMessages = null;
        this.currentThinkingBox?.finish();
        this.currentThinkingBox = null;
        this.currentAssistantBlock = null;
        this.toolCards.clear();
        this.bashCards.clear();
        this.blockResized?.disconnect();
        this.scrollerObserver?.disconnect();
        network.send({ type: "detach_session", tabId: this.id });
        this.failPending("tab closed");
        this.scroller.remove();
      }

      onConnectionLost() {
        this.bound = false;
        this.failPending("connection closed");
      }

      /** Send an rpc command and resolve with its response's `data` (or reject on failure). */
      rpc(command, timeoutMs = 30000, onId = null) {
        return new Promise((resolve, reject) => {
          if (!this.bound) { reject(new Error("no active session")); return; }
          // Responses fan out to all browsers on this child, including after a branch switch.
          const id = `ui-${pageId}-${this.id}-${++this.nextId}`;
          if (typeof onId === "function") onId(id);
          // timeoutMs <= 0 means "wait as long as it takes": a `!command` has no deadline.
          const timer = timeoutMs > 0 ? setTimeout(() => {
            this.pending.delete(id);
            reject(new Error(`${command.type}: no answer in ${timeoutMs / 1000}s`));
          }, timeoutMs) : null;
          this.pending.set(id, { resolve, reject, timer });
          network.send({
            type: "rpc_command",
            tabId: this.id,
            command: { ...command, id },
          });
        });
      }

      failPending(why) {
        for (const [id, p] of this.pending) { clearTimeout(p.timer); p.reject(new Error(why)); }
        this.pending.clear();
      }
      // ---- what the server says ----------------------------------------------------------
      onServerMessage(m) {
        if (m.type === "session_bound") {
          this.bound = true;
          this.ended = false;
          // The server replays current questions and widgets after the bind. Another browser
          // may have answered a card while this one was disconnected.
          for (const card of this.scroller.querySelectorAll(".sc-card[data-req]")) {
            card.withdraw();
            card.remove();
          }
          clearWorkspaceWidgets(this.hook);
          if (this === active) workspace?.render(this);
          if (m.sessionFile) this.sessionFile = m.sessionFile;
          if (m.incognito) this.incognito = true;
          if (this === active) { pigReachable(); hideStatusBanner(); }
          this.onBound();
          return;
        }
        if (m.type === "session_ended") {
          clearHookDialogs(this);
          this.bound = false;
          this.ended = true;
          this.compaction = null;
          if (this === active) drawCompactionStatus();
          this.failPending("the agent exited");
          this.render(() => { setRunningState(false); appendErrorMessage(t("agent_exited", { reason: m.reason ? ": " + m.reason : "" })); });
          agentWorkingChanged();
          return;
        }
        if (m.type === "error") {
          const p = m.id ? this.pending.get(m.id) : null;
          if (p) { this.pending.delete(m.id); clearTimeout(p.timer); p.reject(new Error(m.message)); }
          this.render(() => {
            setRunningState(false);
            appendErrorMessage(m.message);
          });
          return;
        }
        if (m.type === "rpc_event") this.onRpcEvent(m.event);
      }

      onRpcEvent(evt) {
        if (!evt) return;
        if (evt.type === "response") {
          const p = this.pending.get(evt.id);
          if (p) {
            this.pending.delete(evt.id); clearTimeout(p.timer);
            if (evt.success) p.resolve(evt.data ?? null);
            else p.reject(Object.assign(new Error(evt.error || `${evt.command} refused`), { refused: true }));
          } else if (evt.success && ["fork", "clone", "navigate_tree"].includes(evt.command)
              && !evt.data?.cancelled && !evt.data?.aborted) {
            // Another browser bound to this child made the move. Only its editor gets the draft.
            this.refreshBranch();
          } else if (!evt.success) {
            // An asynchronous failure (e.g. prompt threw in child process) or mismatched ID:
            // render the error banner so failures never disappear in silence.
            this.render(() => {
              setRunningState(false);
              appendErrorMessage(evt.error || `${evt.command || "command"} failed`);
            });
          }
          return;
        }
        if (evt.type === "bash_execution_update") {
          const card = this.bashCards?.get(evt.id);
          if (card) card.updateProgress((card.rawOutput || "") + (evt.delta || ""));
          return;
        }
        if (evt.type === "agent_settled") clearHookDialogs(this);
        if (evt.type === "extension_ui_request") { this.render(() => onHookUiRequest(evt)); return; }
        if (evt.type === "extension_error") {
          this.render(() => appendErrorMessage((evt.extensionPath ? evt.extensionPath + ": " : "") + evt.error));
          return;
        }
        // Away (`catchup.js`): a message is kept as far as the next draw needs it, not drawn; the
        // tab loads its last page when it is seen. Everything else — running state, the queue, an
        // extension's notification — goes on as ever.
        // A wake probe's ack comes after the queued frames. Skip drawing that backlog, not
        // the socket carrying it: pending RPCs, questions and terminals are still live.
        if (DRAWS_MESSAGES.has(evt.type) && (this.stale || network.waking || away(pageHiddenAt, Date.now()))) {
          this.markStale();
          catchUp(this, evt);
          return;
        }
        this.render(() => onEvent(evt));
        if (evt.type === "message_end") this.messageAdded();
        if (evt.type === "message_end" || evt.type === "agent_end" || evt.type === "compaction_end") workspace?.browser.update(this);
      }

      /** Stop drawing until the tab is seen: what is on its page is from before, and is replaced then. */
      markStale() {
        if (this.stale) return;
        this.stale = true;
        this.cancelText();
        this.needsMessages = true;
        // The answer that was streaming is drawn afresh from its text, not continued in its block.
        this.currentThinkingBox?.finish();
        this.currentAssistantBlock = null;
        this.currentThinkingBox = null;
        this.toolCards.clear();
      }

      /** Seen again after being away: the last page, as after a reconnect, and what the child is doing. */
      async catchUpNow() {
        if (!this.stale) return;
        // A reconnect in progress (`network.js` after a sleep) binds the tab, and `onBound()` loads
        // the same page; asking over a connection that is gone only fails.
        if (!this.bound) return;
        await this.refreshState();
        await this.loadMessages();
      }

      /**
       * A message added live. A tab in view that has had `LIVE_CAP` of them draws its last page
       * afresh, which takes the oldest off the page — scrolling up brings them back (`fetchOlder()`);
       * one out of view stops drawing and does the same when it is opened.
       */
      messageAdded() {
        this.liveMessages++;
        if (!overCap(this)) return;
        this.liveMessages = 0;
        if (this === active) this.loadMessages();
        else this.markStale();
      }

      /** Run `fn` with this tab as the one the DOM helpers draw into. */
      render(fn) {
        const before = renderingTab;
        renderingTab = this;
        try { fn(); } finally { renderingTab = before; }
      }

      async onBound() {
        // A child someone else started — another browser, a scheduled run — draws in whatever
        // theme it was given; this page's is the one it should draw in now.
        this.tellTheme(currentTheme);
        // A model list belongs to the active picker, not every tab rebinding after a sleep.
        // Let the child's state request start while the server reads its catalogue.
        await Promise.all([this.refreshState(), this === active ? loadModels() : null]);
        if (!this.bound || this.closed) return;
        // A fresh child, or a reconnect to one: load what it has. A tab in the background loads
        // its conversation when it is opened (`openTab()`): after a reconnect every tab binds at
        // once, and every history at once is the biggest thing a page asks the server to send it.
        if (this === active) {
          await this.loadMessages();
          this.loadCommands();
          this.loadResources();
          for (const t of tabs) {
            if (t !== this && !t.bound && !t.ended) t.subscribe();
          }
        } else {
          this.needsMessages = true;
        }
        if (this === active) applyActiveTabToChrome();
      }

      /** pig's `set_theme`: what `theme()` gives this child's extensions is the page's theme. */
      tellTheme(theme) {
        if (!theme || !this.bound) return;
        // A theme only this page has (a child in another directory finds other custom themes) is
        // refused, and the child keeps the one it had: nothing to tell anyone.
        this.rpc({ type: "set_theme", theme }).catch(() => {});
      }

      /**
       * What this conversation loaded — context files, skills, prompt templates, extensions — for
       * the welcome to list as the TUI lists them under its header. Asked for while the welcome
       * is up, and again on each bind: a new folder or a reload has other files.
       */
      loadResources() {
        if (!this.bound || !this._emptyState) return Promise.resolve();
        if (this.loadingResources) return this.loadingResources;
        return this.loadingResources = (async () => {
          try {
            this.resources = await this.rpc({ type: "get_loaded_resources" });
            this._emptyState?.setResources(this.resources);
          } catch { /* a welcome without the list: nothing to tell anyone */ }
          finally { this.loadingResources = null; }
        })();
      }

      /** The commands the `/` list offers beyond the built-ins, as the TUI's list does. */
      loadCommands() {
        if (!this.bound) return Promise.resolve();
        if (this.loadingCommands) return this.loadingCommands;
        return this.loadingCommands = (async () => {
          try {
            this.commands = slashCommandsFrom(await this.rpc({ type: "get_commands" }));
            if (this === active) slashAutocomplete?.setExtraCommands(extraCommands(this));
          } catch (err) { if (this === active && this.bound && !this.ended) pigUnreachable(t("what_command_list"), err); }
          finally { this.loadingCommands = null; }
        })();
      }

      refreshState() {
        if (!this.bound) return Promise.resolve();
        if (this.refreshingState) return this.refreshingState;
        return this.refreshingState = (async () => {
          try {
            const s = await this.rpc({ type: "get_state" });
            if (this === active) pigReachable();
            // Up brings back this conversation's prompts, not those of the one the tab held before
            // (an extension's `newSession()`/`switchSession()` replaces it in place): the history
            // starts over, and `loadMessages()` fills it from the new conversation.
            if (this.state && this.state.sessionId !== s.sessionId) {
              this.directory = null;
              this.promptHistory = [];
              this.historyIndex = -1;
              this.historyDraft = null;
            }
            this.state = s;
            this.compaction = s.compaction ?? null;
            this.isPersisted = (typeof s.isPersisted === "boolean") ? s.isPersisted : !!(s.sessionFile && (s.messageCount > 0));
            if (this.isPersisted && s.sessionFile) {
              this.sessionPath = s.sessionFile;
              this.sessionFile = s.sessionFile.split("/").pop();
            } else if (!this.isPersisted) {
              this.sessionPath = null;
              this.sessionFile = null;
            }
            if (s.cwd) this.cwd = s.cwd;
            this.name = s.sessionName || null;
            if (s.opening) this.opening = s.opening;
            this.isRunning = !!s.isStreaming;
            this.render(() => setRunningState(this.isRunning));
            this.showStoppedMidRun();
            saveTabs(); renderTabs();
            if (this === active) applyActiveTabToChrome();
          } catch (err) {
            if (this === active && this.bound && !this.ended) pigUnreachable(t("what_session_state"), err);
            return;
          } finally {
            this.refreshingState = null;
          }
        })();
      }

      /**
       * pig's: a conversation a stopped process left mid-run says so under it, with a button that
       * carries it on (`continue`, `AgentSession::continueRun()`) — the TUI's notice and `/continue`.
       * Nothing runs on its own. Drawn once both the state and the conversation are in.
       */
      showStoppedMidRun() {
        this.scroller.querySelector(".msg-stopped")?.remove();
        if (!this.messagesLoaded || !this.state?.isStoppedMidRun || this.isRunning) return;
        this.render(() => {
          const block = document.createElement("div");
          block.className = "msg-block msg-warning msg-stopped";
          block.innerHTML = `${escapeHtml(t("stopped_mid_run"))} <button class="modal-btn primary">${escapeHtml(t("continue_run"))}</button>`;
          block.querySelector("button").addEventListener("click", () => this.continueRun());
          chatScroll.appendChild(block);
          scrollToBottomIfNeeded();
        });
      }

      async continueRun() {
        try {
          const { outcome } = await this.rpc({ type: "continue" });
          this.scroller.querySelector(".msg-stopped")?.remove();
          if (this.state) this.state.isStoppedMidRun = false;
          if (outcome === "finished") this.render(() => appendNoticeMessage(t("continue_finished")));
        } catch (err) {
          this.render(() => appendErrorMessage(err.message || t("send_failed")));
        }
      }

      async refreshBranch() {
        // A pending page and its image references still belong to the previous branch.
        await Promise.all([this.refreshingState, this.loadingMessages]);
        this.userScrolledUp = false;
        this.lastScrollTop = 0;
        this.opening = null;
        this.unsent = null;
        await this.refreshState();
        await this.loadMessages();
        refreshSidebar();
      }

      loadMessages() {
        if (!this.bound) return Promise.resolve();
        if (this.loadingMessages) return this.loadingMessages;
        return this.loadingMessages = (async () => {
          try {
            // A new conversation's file is written on its first message; learn it before asking for
            // messages so `imageRefs()` can ask for images by reference (`images: "refs"`).
            if (!this.sessionFile && !this.incognito && (this.messagesLoaded || this.isRunning)) {
              await this.refreshState();
              if (!this.bound) return;
            }
            // The end of the conversation only (`RpcMode::messagesPage()`): the whole of a long one —
            // screenshots and all — was hundreds of megabytes, more than the server could pass on.
            // The rest is asked for as the reader scrolls up (`fetchOlder()`). A child from before
            // `limit` answers with everything and no `start`, which is drawn as it was.
            this.needsMessages = false;
            this.stale = false;
            this.liveMessages = 0;
            const token = this.remoteToken = {};
            const d = await this.rpc({ type: "get_messages", history: true, limit: FIRST_LOAD, ...imageRefs(this) });
            if (this === active) pigReachable();
            if (this.remoteToken !== token) return;
            this.cancelText();
            const place = this.messagesLoaded && this.readingHistory ? readingPlace(this.scroller) : null;
            this.render(() => renderMessages(withImageUrls(this, d.messages || []), place));
            // The answer still streaming is not among them (`get_messages` holds ended messages), but
            // its text so far is known: drawn whole, and the rest of it follows into the same block.
            if (this.isRunning && this.currentAssistantText.trim()) this.render(() => drawStreamingText());
            // The prompts of the conversation, for Up — upstream's `renderInitialMessages()` fills
            // the editor's history the same way. The page is the last part only, and what this tab
            // remembers (newest first) is merged around it: a remembered prompt the page lacks is newer
            // than the page when it comes before any the page has — the one just sent, still being
            // answered, or typed as a form the conversation does not keep (`/skill`, `@file`, `!cmd`) —
            // and goes in front, so Up still brings back the last thing said; the rest is older than the
            // page — drawn afresh after `LIVE_CAP`, or after a reconnect — and is kept behind it.
            // After a reload this tab remembers nothing yet: what this browser kept is used.
            const remembered = this.promptHistory.length > 0 ? this.promptHistory : storedHistory(this);
            this.promptHistory = [];
            for (const m of d.messages || []) {
              if (m.role === "user") rememberPrompt(this, typeof m.content === "string" ? m.content : textOf(m.content));
            }
            const onPage = this.promptHistory;
            const newer = [];
            const older = [];
            let pastKnown = false;
            for (const prompt of remembered) {
              if (onPage.includes(prompt)) { pastKnown = true; continue; }
              (pastKnown ? older : newer).push(prompt);
            }
            this.promptHistory = [...newer, ...onPage, ...older].slice(0, HISTORY_LIMIT);
            storeHistory(this);
            this.remoteStart = Number.isInteger(d.start) ? d.start : 0;
            // A `session_start` handler's `notify` arrives before the conversation does, and drawing
            // the conversation clears the chat; the TUI keeps those lines, so they are put back.
            if (!this.messagesLoaded) {
              this.messagesLoaded = true;
              this.render(() => this.earlyNotices.forEach(drawNotify));
              this.earlyNotices = [];
            }
            // Drawing the conversation cleared the chat, so the private session's notice goes back on
            // top of it each time.
            workspace?.browser.update(this, true);
            if (this.incognito) this.render(() => prependIncognitoNotice());
            this.showStoppedMidRun();
            if (place && place.index < this.remoteStart) {
              // Outside the latest page: use the same bounded lookup as a history jump.
              await jumpToMessage(this, place.index, place);
            } else if (this.remoteStart > 0 && nearTop(this)) fetchOlder(this);
          } catch (err) {
            if (this === active && this.bound && !this.ended) pigUnreachable(t("what_conversation"), err);
          } finally {
            this.loadingMessages = null;
          }
        })();
      }
    }

    let tabs = [];
    let active = null;        // the tab the person is looking at
    let slashAutocomplete = null;
    let renderingTab = null;  // the tab an event is being drawn into right now (see Tab.render)

    // Since when the page has been hidden (`catchup.js`); null while it is shown. Seen again, the
    // tab in view loads its last page if it stopped drawing; the others do when they are opened.
    let pageHiddenAt = document.visibilityState === "hidden" ? Date.now() : null;
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState === "hidden") {
        pageHiddenAt ??= Date.now();
        return;
      }
      pageHiddenAt = null;
      if (!network.waking) active?.catchUpNow();
    });

    // The old page-wide names, resolved against the tab being rendered into (an event) or the
    // active one (a keystroke). Reads and writes both go to the same tab, so the helpers below
    // are unchanged.
    const T = () => renderingTab || active;
    try {
      Object.defineProperties(window, {
        // `renderTarget`: where an older part of a long conversation is being drawn, off the page
        // (`backfill()`); otherwise the tab's scroller.
        chatScroll:            { configurable: true, get: () => T()?.renderTarget || T()?.scroller || chatArea },
        isRunning:             { configurable: true, get: () => !!T()?.isRunning,            set: (v) => { if (T()) T().isRunning = v; } },
        currentAssistantBlock: { configurable: true, get: () => T()?.currentAssistantBlock ?? null, set: (v) => { if (T()) T().currentAssistantBlock = v; } },
        currentAssistantText:  { configurable: true, get: () => T()?.currentAssistantText ?? "",    set: (v) => { if (T()) T().currentAssistantText = v; } },
        currentThinkingText:   { configurable: true, get: () => T()?.currentThinkingText ?? "",     set: (v) => { if (T()) T().currentThinkingText = v; } },
        currentThinkingBox:    { configurable: true, get: () => T()?.currentThinkingBox ?? null,    set: (v) => { if (T()) T().currentThinkingBox = v; } },
        userScrolledUp:        { configurable: true, get: () => !!T()?.userScrolledUp,       set: (v) => { if (T()) T().userScrolledUp = v; } },
      });
    } catch (e) {}

    // 3-Level Cascading Selectors: Provider -> Model -> Thinking Level
    let currentProvider = "";
    let currentModelId = "";
    let availableModels = [];
    let pendingImages = []; // list of {mimeType: string, data: string, url: string}
    // Files other than pictures, uploaded and waiting to go with the next message as their paths:
    // {name, path}. Shown as tiles beside the pictures, not as paths in the prompt — the developer
    // asked for the two to look alike. A `!` bash line still gets the quoted path in place.
    let pendingFiles = [];
    let userIsInteracting = false;
    let preferredThinkingLevel = "medium";

    // Sidebar Toggle: the arrow and accessible state follow every way of opening or closing it.
    function setSidebarOpen(open) {
      sidebar.classList.toggle("collapsed", !open);
      toggleSidebar.textContent = open ? "‹" : "›";
      toggleSidebar.setAttribute("aria-expanded", String(open));
    }
    function closeSidebarOnPhone() {
      if (window.innerWidth <= 768) setSidebarOpen(false);
    }
    toggleSidebar.addEventListener("click", () => {
      setSidebarOpen(sidebar.classList.contains("collapsed"));
      refreshSidebar();
    });

    if (sidebarBackdrop) {
      sidebarBackdrop.addEventListener("click", () => setSidebarOpen(false));
    }

    // Wide enough for the conversations beside the chat — a MacBook, an iPad held sideways — the
    // sidebar starts open; a phone or an iPad upright keeps it closed, where it would cover or
    // squeeze the chat. Crossing the width (turning the iPad, resizing the window) opens or closes
    // it once; a toggle in between is left alone until the next crossing.
    const wideScreen = window.matchMedia("(min-width: 1024px)");
    const sidebarFollowsWidth = () => {
      setSidebarOpen(wideScreen.matches);
      refreshSidebar();
    };
    wideScreen.addEventListener("change", sidebarFollowsWidth);

    // The central column can be phone-sized even on a desktop with both panels open.
    // Keep both edge controls visible and move the labelled actions into the existing ⋯ menu.
    const conversationHeader = toggleSidebar.closest(".top-header");
    const headerObserver = new ResizeObserver(() => {
      conversationHeader.classList.toggle("compact-header", conversationHeader.clientWidth <= 768);
    });
    headerObserver.observe(conversationHeader);

    // ---- custom dropdown over native <select> ------------------------------------------------
    //
    // A native <select> opens its list wherever the OS decides: macOS anchors it on the *selected*
    // row, so with the sixth of seven providers chosen the menu floats a hundred pixels above the
    // pill with nothing between. The menu here is a DOM element anchored flush above the pill,
    // whatever is selected. The <select> stays as the source of truth (its options, its value,
    // its "change" event) so the three cascading handlers below do not know the difference.
    //
    // Use the same touch sheet inside dialogs as under the prompt.
    let openDropdown = null;

    function closeDropdown() {
      if (!openDropdown) return;
      openDropdown.menu.classList.remove("show");
      openDropdown.wrap.classList.remove("open");
      openDropdown = null;
    }

    // `floating`: the menu opens below the select at a fixed position, for a select inside a
    // dialog, whose scrolling body would otherwise clip a menu hung off the select.
    function enhanceSelect(select, { floating = false, ...sheet } = {}) {
      const openSheet = attachSelectSheet(select, sheet);
      if (openSheet) return openSheet;

      const wrap = document.createElement("div");
      wrap.className = "select-wrap";
      select.parentNode.insertBefore(wrap, select);
      wrap.appendChild(select);

      const menu = document.createElement("div");
      menu.className = "dropdown-menu" + (floating ? " floating" : "");
      menu.setAttribute("role", "listbox");
      wrap.appendChild(menu);

      let activeIndex = -1;

      function build() {
        menu.innerHTML = "";
        const options = Array.from(select.options);
        options.forEach((opt, i) => {
          const item = document.createElement("div");
          item.className = "dropdown-item" + (opt.selected ? " selected" : "") + (opt.disabled ? " disabled" : "");
          item.setAttribute("role", "option");
          item.dataset.index = String(i);
          item.textContent = opt.textContent;
          if (!opt.disabled) {
            item.addEventListener("mousedown", (e) => { e.preventDefault(); choose(i); });
            item.addEventListener("mouseenter", () => setActive(i));
          }
          menu.appendChild(item);
        });
        activeIndex = select.selectedIndex;
      }

      function setActive(i) {
        activeIndex = i;
        menu.querySelectorAll(".dropdown-item").forEach((el, idx) => {
          el.classList.toggle("active", idx === i);
        });
        const el = menu.children[i];
        if (el && typeof el.scrollIntoView === "function") {
          el.scrollIntoView({ block: "nearest" });
        }
      }

      function choose(i) {
        if (i < 0 || i >= select.options.length || select.options[i].disabled) return;
        const changed = select.selectedIndex !== i;
        select.selectedIndex = i;
        close();
        if (changed) select.dispatchEvent(new Event("change", { bubbles: true }));
      }

      function open() {
        if (select.disabled) return;
        closeDropdown();
        build();
        if (floating) {
          const r = select.getBoundingClientRect();
          menu.style.top = `${r.bottom + 6}px`;
          menu.style.left = `${r.left}px`;
          menu.style.width = `${r.width}px`;
          menu.style.maxHeight = `${Math.max(120, Math.min(280, window.innerHeight - r.bottom - 18))}px`;
        }
        menu.classList.add("show");
        wrap.classList.add("open");
        openDropdown = { menu, wrap };
        setActive(select.selectedIndex);
      }

      function close() {
        if (openDropdown && openDropdown.menu === menu) closeDropdown();
      }

      // Swallow the native popup: mousedown is what opens it, and preventing that leaves the
      // pill focusable and the keyboard working on the <select> itself.
      select.addEventListener("mousedown", (e) => {
        e.preventDefault();
        select.focus();
        if (menu.classList.contains("show")) close(); else open();
      });

      select.addEventListener("keydown", (e) => {
        const isOpen = menu.classList.contains("show");
        if (e.key === "ArrowDown" || e.key === "ArrowUp") {
          e.preventDefault();
          if (!isOpen) { open(); return; }
          const dir = e.key === "ArrowDown" ? 1 : -1;
          let next = activeIndex;
          for (let n = 0; n < select.options.length; n++) {
            next = (next + dir + select.options.length) % select.options.length;
            if (!select.options[next].disabled) break;
          }
          setActive(next);
        } else if (e.key === "Enter" || e.key === " ") {
          e.preventDefault();
          if (isOpen) choose(activeIndex); else open();
        } else if (e.key === "Escape" && isOpen) {
          e.preventDefault();
          close();
        } else if (e.key === "Tab") {
          close();
        }
      });

      select.addEventListener("blur", () => setTimeout(close, 0));
      return () => { select.focus(); open(); };
    }

    document.addEventListener("mousedown", (e) => {
      if (openDropdown && !openDropdown.wrap.contains(e.target)) closeDropdown();
    });
    window.addEventListener("resize", closeDropdown);
    // A floating menu stays where it was opened, so scrolling whatever holds the select closes it.
    window.addEventListener("scroll", (e) => {
      if (openDropdown?.menu.classList.contains("floating") && !openDropdown.menu.contains(e.target)) closeDropdown();
    }, true);

    enhanceSelect(providerSelect, { search: "search_provider", refresh: refreshCachedAgentModels });
    const openModelPicker = enhanceSelect(modelSelect, { search: "search_model", refresh: refreshCachedAgentModels });
    const openThinkingPicker = enhanceSelect(thinkingSelect);
    enhanceSelect(serviceTierSelect);

    const SERVICE_TIERS = ["default", "fast", "ultrafast", "priority", "flex"];
    function populateServiceTierOptions() {
      const current = serviceTierSelect.value || "default";
      serviceTierSelect.innerHTML = "";
      for (const tier of SERVICE_TIERS) {
        const opt = document.createElement("option");
        opt.value = tier;
        opt.textContent = t(`service_tier_${tier}`);
        serviceTierSelect.appendChild(opt);
      }
      serviceTierSelect.value = SERVICE_TIERS.includes(current) ? current : "default";
    }
    populateServiceTierOptions();
    onLocaleChanged(populateServiceTierOptions);

    function updateServiceTierControl(model, tier = null) {
      const supported = !!model?.supportsServiceTier && !model?.agent;
      const host = serviceTierSelect.closest(".select-wrap") || serviceTierSelect;
      host.hidden = !supported;
      serviceTierSelect.hidden = !supported;
      if (tier && SERVICE_TIERS.includes(tier) && serviceTierSelect.value !== tier) {
        serviceTierSelect.value = tier;
      }
    }
    updateServiceTierControl(null, "default");

    // Auto-grow textarea, to its content's height (padding included) up to 160px; it scrolls only
    // past that. Measured from `auto`, not a fixed 40px: the touch layout's padding makes one line
    // 42px, and a box 2px short of its content is a scrolling one — Android drew its scrollbar.
    function resizePrompt() {
      promptInput.style.height = "auto";
      const full = promptInput.scrollHeight;
      promptInput.style.height = Math.max(40, Math.min(full, 160)) + "px";
      promptInput.style.overflowY = full > 160 ? "auto" : "hidden";
    }

    // ---- prompt history ------------------------------------------------------------------------
    // The TUI editor's (upstream `Editor.addToHistory()` / `navigateHistory()`): Up on the first
    // line — with the box empty, the caret at its start, or already browsing — brings back the
    // prompts sent before, newest first; Down on the last line goes forward again, and past the
    // newest returns what was being typed. Per tab, filled from the conversation when it is drawn
    // (upstream's `populateHistory`) and from every prompt sent: 100 kept, no repeat in a row.
    const HISTORY_LIMIT = 100;

    function rememberPrompt(tab, text) {
      tab.historyIndex = -1;
      tab.historyDraft = null;
      const trimmed = (text || "").trim();
      if (!trimmed || tab.promptHistory[0] === trimmed) return;
      tab.promptHistory.unshift(trimmed);
      if (tab.promptHistory.length > HISTORY_LIMIT) tab.promptHistory.length = HISTORY_LIMIT;
    }

    // Kept in this browser per conversation (`sessionId`), so a reload brings back what Up had:
    // the page a conversation loads with holds only its last messages, and none of the forms it
    // does not keep (`/skill`, `@file`, `!cmd`). Not for a private tab, and only the conversations
    // used most recently.
    const PROMPTS_KEY = "pig-prompt-history:" + location.host;
    const PROMPTS_KEPT = 30;

    function storedHistory(tab) {
      const id = tab.state?.sessionId;
      if (!id || tab.incognito) return [];
      try {
        const kept = JSON.parse(localStorage.getItem(PROMPTS_KEY) || "{}")[id];
        return Array.isArray(kept?.prompts) ? kept.prompts : [];
      } catch (e) { return []; }
    }

    function storeHistory(tab) {
      const id = tab.state?.sessionId;
      if (!id || tab.incognito) return;
      try {
        const all = JSON.parse(localStorage.getItem(PROMPTS_KEY) || "{}");
        all[id] = { at: Date.now(), prompts: tab.promptHistory };
        for (const old of Object.keys(all).sort((a, b) => all[b].at - all[a].at).slice(PROMPTS_KEPT)) delete all[old];
        localStorage.setItem(PROMPTS_KEY, JSON.stringify(all));
      } catch (e) {}
    }

    /** -1 is Up, to an older prompt; 1 is Down. Past either end nothing changes. */
    function browseHistory(tab, direction) {
      const next = tab.historyIndex - direction;
      if (tab.promptHistory.length === 0 || next < -1 || next >= tab.promptHistory.length) return;
      if (tab.historyIndex === -1) tab.historyDraft = promptInput.value;
      tab.historyIndex = next;
      promptInput.value = next === -1 ? (tab.historyDraft ?? "") : tab.promptHistory[next];
      if (next === -1) tab.historyDraft = null;
      // Upstream's: an older prompt opens at its start, so a second Up goes on back.
      const at = direction === -1 && next !== -1 ? 0 : promptInput.value.length;
      promptInput.setSelectionRange(at, at);
      resizePrompt();
    }

    /** Whether this Up or Down is the history's rather than the caret's. */
    function historyKey(tab, key) {
      const { value, selectionStart: start, selectionEnd: end } = promptInput;
      if (start !== end) return false;
      if (key === "ArrowUp") {
        const onFirstLine = !value.slice(0, start).includes("\n");
        return onFirstLine && (value === "" || tab.historyIndex > -1 || start === 0);
      }
      return tab.historyIndex > -1 && !value.slice(end).includes("\n");
    }

    promptInput.addEventListener("input", () => {
      resizePrompt();
      // Typing into a prompt brought back makes it a new one.
      if (active) {
        active.historyIndex = -1;
        active.historyDraft = null;
      }
    });

    // Return to bottom (whether a tab follows its turn is the tab's own scroll listener)
    scrollBottomBtn.addEventListener("click", () => {
      userScrolledUp = false;
      scrollBottomBtn.style.display = "none";
      if (chatScroll.dataset.collapsePad) scrollToBottomIfNeeded();
      else chatScroll.scrollTo({ top: chatScroll.scrollHeight, behavior: "smooth" });
    });

    function scrollToBottomIfNeeded(tab = T()) {
      if (!tab || tab.renderTarget || tab.readingHistory) return;
      const scroller = tab.scroller;
      if (scroller.dataset.userToggling) return;
      if (tab.touching) {
        tab.followOnRelease = true;
        return;
      }
      if (scroller.dataset.collapsePad) {
        delete scroller.dataset.collapsePad;
        scroller.style.removeProperty("--collapse-pad");
      }
      scroller.scrollTop = scroller.scrollHeight;
      tab.lastScrollTop = scroller.scrollTop;
    }

    /** The tab bar shows a working dot per tab, so any tab's running state changing redraws it. */
    function agentWorkingChanged() {
      renderTabs();
    }

    let isComposing = false;
    let compositionEndTime = 0;
    promptInput.addEventListener("compositionstart", () => { isComposing = true; });
    promptInput.addEventListener("blur", () => { isComposing = false; });
    promptInput.addEventListener("compositionend", () => {
      isComposing = false;
      compositionEndTime = Date.now();
    });

    watchKeyboard();
    function chatShortcutBlocked() {
      if (moreMenuDropdown && moreMenuDropdown.style.display !== "none") return true;
      const overlays = document.querySelectorAll(".modal-backdrop, .hud-backdrop, .image-lightbox-overlay, .session-dropdown-menu");
      return [...overlays].some(el => el.getClientRects().length > 0);
    }

    promptInput.addEventListener("keydown", (e) => {
      if (!["Enter", "Escape", "Tab", "ArrowUp", "ArrowDown"].includes(e.key) || e.defaultPrevented
        || e.isComposing || isComposing || e.keyCode === 229 || Date.now() - compositionEndTime < 60) return;
      const enter = e.key === "Enter";
      if (enter) hideCommandHud();
      if (chatShortcutBlocked()) {
        if (enter) e.preventDefault();
        return;
      }

      // Shift/Alt+Enter and the on-screen keyboard's Enter stay native. Cmd/Ctrl+Enter queues
      // a follow-up. Plain hardware Enter completes any active slash suggestion before sending.
      const followUp = e.metaKey || e.ctrlKey;
      if (enter) {
        if (!followUp && (e.shiftKey || e.altKey || onScreenKeyboard())) return;
        e.preventDefault();
        if (e.repeat) return;
        if (!followUp) slashAutocomplete?.handleKeyDown(e);
        submitMessage(followUp);
        return;
      }

      slashAutocomplete?.handleKeyDown(e);
      if (e.defaultPrevented) return;
      if (e.key === "Escape" && isRunning) {
        e.preventDefault();
        if (!e.repeat) abortTurn();
      } else if ((e.key === "ArrowUp" || e.key === "ArrowDown") && active
        && !e.shiftKey && !e.altKey && !e.metaKey && !e.ctrlKey && historyKey(active, e.key)) {
        e.preventDefault();
        browseHistory(active, e.key === "ArrowUp" ? -1 : 1);
      }
    });

    // Command key long-press HUD (Blink Shell / iPadOS strict solo-modifier style)
    let commandHudTimer = null;
    let isCommandHudOpen = false;
    let metaIsCombo = false;
    const commandHudModal = document.getElementById("command-hud-modal");

    function showCommandHud() {
      if (isCommandHudOpen || metaIsCombo) return;
      isCommandHudOpen = true;
      if (commandHudModal) commandHudModal.style.display = "flex";
    }

    function hideCommandHud() {
      if (commandHudTimer) {
        clearTimeout(commandHudTimer);
        commandHudTimer = null;
      }
      if (isCommandHudOpen) {
        isCommandHudOpen = false;
        if (commandHudModal) commandHudModal.style.display = "none";
      }
    }

    document.addEventListener("keydown", (e) => {
      if (e.key === "Meta") {
        // Strict Solo-Modifier check: if Shift, Alt, or Ctrl is pressed simultaneously
        // (such as macOS Shift+Cmd+4 screenshot shortcut), abort immediately!
        if (e.shiftKey || e.altKey || e.ctrlKey) {
          metaIsCombo = true;
          hideCommandHud();
          return;
        }

        if (!commandHudTimer && !isCommandHudOpen) {
          metaIsCombo = false;
          // 850ms threshold matching iPadOS/Blink standards to eliminate hesitation false-positives
          commandHudTimer = setTimeout(() => {
            showCommandHud();
          }, 850);
        }
      } else {
        // Any subsequent keypress immediately marks this Command press as a combo and cancels HUD
        metaIsCombo = true;
        hideCommandHud();
      }
    });

    document.addEventListener("keyup", (e) => {
      if (e.key === "Meta") {
        metaIsCombo = false;
        hideCommandHud();
      }
    });

    window.addEventListener("blur", () => {
      metaIsCombo = false;
      hideCommandHud();
    });

    sendBtn.addEventListener("click", () => submitMessage());
    stopBtn.addEventListener("click", abortTurn);
    newSessionBtn.addEventListener("click", () => startNewSession());
    newCustomSessionBtn.addEventListener("click", () => openCustomSessionDialog());
    searchSessionsBtn.addEventListener("click", () => openSessionSearch());

    // Separate capture inputs: a mixed accept list can open a still camera with no video mode.
    function showAttachments(show) {
      attachBtn.setAttribute("aria-expanded", String(show));
      attachMenu.classList.toggle("show", show);
      if (!show) attachMenu.querySelector("details").open = false;
    }
    attachBtn.addEventListener("click", () => showAttachments(!attachMenu.classList.contains("show")));
    for (const button of attachMenu.querySelectorAll("[data-picker]")) {
      const input = document.getElementById(button.dataset.picker);
      button.addEventListener("click", () => {
        showAttachments(false);
        attachBtn.focus({ preventScroll: true });
        input.click(); // keep the original user gesture for mobile browsers
      });
      input.addEventListener("change", () => {
        handleFiles(input.files);
        input.value = ""; // allow selecting the same file again
      });
    }
    for (const event of ["pointerdown", "focusin"]) {
      document.addEventListener(event, (e) => {
        if (attachMenu.classList.contains("show") && !attachBtn.parentElement.contains(e.target)) showAttachments(false);
      });
    }
    document.addEventListener("keydown", (e) => {
      if (e.key !== "Escape" || e.defaultPrevented || e.isComposing || e.keyCode === 229
        || !attachMenu.classList.contains("show")) return;
      e.preventDefault();
      showAttachments(false);
      attachBtn.focus({ preventScroll: true });
    });

    // Generated markup has no inline scripts. Catch copy before a tool header toggles.
    document.addEventListener("click", (event) => {
      const target = event.target.closest?.(".code-copy-btn, .quote-copy-btn, .tool-copy-btn, .tool-body-copy, img[data-tool-image]");
      if (!target) return;
      event.stopPropagation();
      if (target.matches(".code-copy-btn")) copyCode(target);
      else if (target.matches(".quote-copy-btn")) copyQuote(target);
      else if (target.matches("img")) workspace.browser.open(active, target, target.src);
      else if (target.hasAttribute("data-copy-command")) window.copyToolCommand(target);
      else window.copyToolOutput(target);
    }, true);

    // A file an answer linked to (`files.js`), as its link in the text or its card under it: an
    // image in the lightbox, or a document in the same viewer that attachments use.
    document.addEventListener("click", (e) => {
      const link = e.target.closest?.("a.file-card, a.file-link");
      if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      const { kind, path } = link.dataset;
      if (kind === "image") {
        e.preventDefault();
        workspace.browser.open(active, link, link.href);
      } else if (isDocumentPreview(kind)) {
        e.preventDefault();
        openFileViewer({ name: path.split("/").pop(), path, kind });
      }
    });
    // A card's picture that is not there (yet) — the file was moved, or the answer names it before
    // writing it — becomes the tile any other file has, rather than a broken image; a picture in
    // the text becomes its link's words.
    document.addEventListener("error", (e) => {
      const img = e.target;
      if (img?.tagName !== "IMG") return;
      const link = img.closest("a.file-link, a.file-card");
      if (!link) return;
      const fallback = document.createElement("span");
      fallback.className = `${img.className} msg-image-missing`;
      if (link.classList.contains("file-link")) fallback.textContent = img.alt;
      else {
        const name = link.dataset.path.split("/").pop();
        fallback.innerHTML = fileTileHtml({ name, kind: "other", glyph: fileKindOf(name).glyph, meta: "" });
      }
      img.replaceWith(fallback);
    }, true);

    // Clipboard file / image paste
    window.addEventListener("paste", (e) => {
      const items = e.clipboardData?.items;
      if (!items) return;
      const files = [];
      for (const item of items) {
        if (item.kind === "file") {
          const file = item.getAsFile();
          if (file) files.push(file);
        }
      }
      if (files.length > 0) {
        e.preventDefault();
        handleFiles(files);
      }
    });

    // Drag and drop files / images (capture phase so dropping onto the textarea works too)
    const inputWrapper = document.querySelector(".input-wrapper");
    window.addEventListener("dragover", (e) => {
      if (!Array.from(e.dataTransfer?.types || []).includes("Files")) return;
      e.preventDefault();
      if (e.dataTransfer) e.dataTransfer.dropEffect = "copy";
      inputWrapper?.classList.add("drag-over");
    }, true);
    window.addEventListener("dragleave", (e) => {
      if (!e.relatedTarget) inputWrapper?.classList.remove("drag-over");
    }, true);
    window.addEventListener("drop", (e) => {
      inputWrapper?.classList.remove("drag-over");
      if (!e.dataTransfer?.files?.length) return;
      e.preventDefault();
      e.stopPropagation();
      handleFiles(e.dataTransfer.files);
    }, true);

    const IMAGE_MIME_BY_EXT = {
      png: "image/png",
      jpg: "image/jpeg",
      jpeg: "image/jpeg",
      gif: "image/gif",
      webp: "image/webp",
    };
    const SUPPORTED_IMAGE_MIMES = new Set(Object.values(IMAGE_MIME_BY_EXT));
    const UPLOAD_CHUNK = 4 * 1024 * 1024;
    let uploadingFiles = []; // list of { id, name, progress }

    /** "70 lines" for a text file (read here, before it is sent), its size for anything else. */
    async function fileMetaOf(file, kind) {
      if (isTextPreview(kind) && file.size <= TEXT_PREVIEW_LIMIT) {
        try {
          return t("file_lines", { n: fileLineCount(await file.text()) });
        } catch {}
      }
      return humanSize(file.size);
    }

    const DEL_ICON = `<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M4 4l8 8M12 4l-8 8"/></svg>`;

    function imageMimeOf(file) {
      if (SUPPORTED_IMAGE_MIMES.has(file.type)) return file.type;
      const ext = (file.name || "").split(".").pop()?.toLowerCase() || "";
      return IMAGE_MIME_BY_EXT[ext] || null;
    }

    function quotePathIfNeeded(value) {
      return value !== "" && !/[^a-zA-Z0-9_\-./~:@]/.test(value)
        ? value
        : "'" + value.replace(/'/g, "'\\''") + "'";
    }

    function insertPathsAtCursor(paths) {
      if (!paths.length) return;
      const value = promptInput.value;
      const start = typeof promptInput.selectionStart === "number" ? promptInput.selectionStart : value.length;
      const end = typeof promptInput.selectionEnd === "number" ? promptInput.selectionEnd : value.length;
      const bash = value.trimStart().startsWith("!");
      const joined = bash ? paths.map(quotePathIfNeeded).join(" ") : paths.join("\n");
      const before = start > 0 ? value[start - 1] : "";
      const after = end < value.length ? value[end] : "";
      const leading = before !== "" && !/\s/.test(before) ? " " : "";
      const trailing = after === "" || !/\s/.test(after) ? " " : "";
      const inserted = leading + joined + trailing;
      promptInput.value = value.slice(0, start) + inserted + value.slice(end);
      const caret = start + inserted.length;
      promptInput.focus();
      promptInput.setSelectionRange(caret, caret);
      resizePrompt();
    }

    async function uploadFile(file, onProgress = null) {
      const id = randomHex().slice(0, 16);
      const name = file.name || "file";
      let path = null;
      const total = Math.max(1, file.size || 0);
      for (let offset = 0; offset < total; offset += UPLOAD_CHUNK) {
        const chunk = file.slice(offset, offset + UPLOAD_CHUNK);
        const params = new URLSearchParams({ id, name, ...(offset > 0 ? { append: "1" } : {}) });
        const res = await apiFetch(`/api/upload?${params}`, {
          method: "POST",
          headers: { "Content-Type": "application/octet-stream" },
          body: await chunk.arrayBuffer(),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || `HTTP ${res.status}`);
        path = data.path;
        onProgress?.(Math.min(100, Math.round((Math.min(offset + UPLOAD_CHUNK, total) / total) * 100)));
      }
      return path;
    }

    async function handleFiles(files) {
      // The tab's own arrays, held for what finishes after a switch (`Tab.draft`).
      const tab = active;
      const images = pendingImages;
      const attached = pendingFiles;
      const uploading = uploadingFiles;
      const uploads = [];
      for (const f of Array.from(files || [])) {
        const mime = imageMimeOf(f);
        if (mime) {
          const reader = new FileReader();
          reader.onload = (e) => {
            const result = e.target.result;
            const base64 = result.split(",")[1];
            images.push({
              mimeType: mime,
              data: base64,
              url: result,
              name: f.name || "image",
            });
            renderPendingImages();
          };
          reader.readAsDataURL(f);
        } else {
          uploads.push(f);
        }
      }
      if (uploads.length === 0) return;
      const entries = uploads.map((file) => ({
        id: randomHex().slice(0, 16),
        name: file.name || "file",
        progress: 0,
        file,
      }));
      uploading.push(...entries);
      renderPendingImages();
      try {
        const paths = [];
        for (const entry of entries) {
          try {
            const path = await uploadFile(entry.file, (pct) => {
              entry.progress = pct;
              renderPendingImages();
            });
            if (path) paths.push(path);
          } finally {
            const idx = uploading.indexOf(entry);
            if (idx !== -1) uploading.splice(idx, 1);
            renderPendingImages();
          }
        }
        // A `!` bash line wants the path where the cursor is, quoted; a prompt gets a tile, and
        // the path goes with the message when it is sent.
        const typedNow = tab && tab !== active ? tab.draft.text : promptInput.value;
        if (typedNow.trimStart().startsWith("!")) {
          if (tab && tab !== active) tab.draft.text = typedNow.trimEnd() + " " + paths.map(quotePathIfNeeded).join(" ");
          else insertPathsAtCursor(paths);
        } else {
          for (let i = 0; i < paths.length; i++) {
            const entry = entries[i];
            const name = entry?.name || paths[i].split("/").pop();
            const { kind, glyph } = fileKindOf(name);
            const pending = { name, path: paths[i], kind, glyph, file: entry?.file || null, meta: humanSize(entry?.file?.size || 0) };
            attached.push(pending);
            if (entry?.file) fileMetaOf(entry.file, kind).then((meta) => { pending.meta = meta; renderPendingImages(); });
          }
          renderPendingImages();
        }
      } catch (err) {
        appendErrorMessage(err.message || t("send_failed"));
      }
    }

    function renderPendingImages() {
      // The paperclip is busy while this tab is uploading, whichever tab started first.
      const busy = uploadingFiles.length > 0;
      if (attachBtn.disabled !== busy) {
        if (busy) showAttachments(false);
        attachBtn.disabled = busy;
        attachBtn.classList?.toggle("uploading", busy);
        if (busy) attachBtn.innerHTML = `<span class="upload-spinner"></span>`;
        else attachBtn.textContent = "📎";
      }
      if (pendingImages.length === 0 && pendingFiles.length === 0 && uploadingFiles.length === 0) {
        pendingImagesBar.style.display = "none";
        pendingImagesBar.innerHTML = "";
        return;
      }
      pendingImagesBar.style.display = "flex";
      pendingImagesBar.innerHTML = "";
      pendingImages.forEach((img, idx) => {
        const item = document.createElement("div");
        item.className = "pending-img-item";
        item.innerHTML = `
          <img src="${img.url}" class="pending-img-thumb" alt="${escapeHtml(img.name || "")}" title="${escapeHtml(img.name || "")}">
          <button type="button" class="pending-img-del" data-tip="${escapeHtml(t("remove_named", { name: img.name || t("remove_image") }))}" aria-label="${escapeHtml(t("remove_image"))}">${DEL_ICON}</button>
        `;
        item.querySelector(".pending-img-thumb").addEventListener("click", () => openImageLightbox(img.url));
        item.querySelector(".pending-img-del").addEventListener("click", () => {
          pendingImages.splice(idx, 1);
          renderPendingImages();
        });
        pendingImagesBar.appendChild(item);
      });
      pendingFiles.forEach((file, idx) => {
        const item = document.createElement("div");
        item.className = "pending-img-item";
        item.innerHTML = `${fileTileHtml(file)}
          <button type="button" class="pending-img-del" data-tip="${escapeHtml(t("remove_named", { name: file.name }))}" aria-label="${escapeHtml(t("remove_file"))}">${DEL_ICON}</button>
        `;
        item.querySelector(".pending-file-tile").addEventListener("click", () => openFileViewer(file));
        item.querySelector(".pending-img-del").addEventListener("click", () => {
          pendingFiles.splice(idx, 1);
          renderPendingImages();
        });
        pendingImagesBar.appendChild(item);
      });
      for (const u of uploadingFiles) {
        const chip = document.createElement("div");
        chip.className = "pending-upload-chip";
        chip.innerHTML = `
          <span class="upload-spinner"></span>
          <span class="pending-upload-name">${escapeHtml(u.name)}</span>
          <span class="pending-upload-pct">${u.progress}%</span>
          <div class="pending-upload-bar"><div style="width:${u.progress}%"></div></div>
        `;
        pendingImagesBar.appendChild(chip);
      }
    }

    function setRunningState(running) {
      const was = isRunning;
      isRunning = running;
      // The buttons are the page's, so only the tab being looked at drives them; a background
      // tab finishing its turn must not flip the stop button under a foreground one still running.
      if (T() === active) {
        sendBtn.style.display = running ? "none" : "flex";
        stopBtn.style.display = running ? "flex" : "none";
      }
      // The tab bar is drawn afresh for a change only: `turn_start` and `turn_end` come with every
      // tool call, and a run of thousands redrew it thousands of times with nothing different.
      if (was !== running) agentWorkingChanged();
    }

    // The header of a skill, summary or hook block can be selected; the click that ends that
    // selection would otherwise also open or close the block, which `<summary>` does on any click.
    // On the document: each tab has its own conversation element, and `chatScroll` is the current one.
    document.addEventListener("click", (e) => {
      const summary = e.target instanceof Element ? e.target.closest("summary.compaction-header") : null;
      const selection = window.getSelection?.();
      if (summary && selection && !selection.isCollapsed && summary.contains(selection.anchorNode)) e.preventDefault();
    });

    // `Prompt\SkillBlock::parse()`'s pattern: a `/skill:name` prompt is recorded as the skill's
    // text in a `<skill>` block, with whatever the person typed after it below. The TUI draws
    // that as a collapsed `[skill] name` line (`SkillInvocationMessageComponent`); before this
    // the page poured the whole SKILL.md into the user bubble on every replay.
    const toolExecutionRenderer = new WebToolExecutionRenderer({
      create: event => new ToolExecutionComponent(event),
      append: card => chatScroll.appendChild(card.element),
      textOf,
      progressFallback: updateToolCardProgress,
      finishFallback: updateToolCard,
    });

    // ---- files: kinds, tiles, staged lines --------------------------------------------------
    // Shared by the composer (the tiles before a send) and the conversation (the tiles a sent
    // message is drawn with); the kinds and the tile itself are `files.js`'s. The test fixtures
    // slice this region by its two marker lines.

    /** The lines of a message that are files the page staged (`/api/upload`), and the rest of it. */
    const UPLOAD_LINE = /^\/\S.*\/pig-upload-[0-9a-f]+\/[^\n]+$/;
    function splitUploadLines(text) {
      const files = [];
      const rest = [];
      for (const line of text.split("\n")) {
        if (UPLOAD_LINE.test(line.trim())) {
          const path = line.trim();
          const name = path.split("/").pop();
          files.push({ name, path, ...fileKindOf(name), meta: "" });
        } else {
          rest.push(line);
        }
      }
      return { files, text: rest.join("\n").trim() };
    }

    // ---- end files ---------------------------------------------------------------------------

    const SKILL_BLOCK = /^<skill name="([^"]+)" location="([^"]+)">\n([\s\S]*?)\n<\/skill>(?:\n\n([\s\S]+))?$/;

    function appendSkillInvocation(name, location, content) {
      const block = document.createElement("details");
      block.className = "compaction-box hook-message skill-invocation";
      block.innerHTML = `<summary class="compaction-header"><span class="compaction-title">[skill]</span> ${escapeHtml(name)}<span class="skill-location">${escapeHtml(location)}</span></summary><div class="compaction-summary-text prose">${renderMarkdown(content)}</div>`;
      chatScroll.appendChild(block);
      return block;
    }

    function appendUserMessage(text, images = []) {
      const tab = T();
      if (tab?.emptyState) {
        tab.emptyState.remove();
        tab.emptyState = null;
      }
      chatScroll.querySelector(".empty-state-hero")?.remove();

      const skill = text ? text.match(SKILL_BLOCK) : null;
      let skillEl = null;
      if (skill) {
        skillEl = appendSkillInvocation(skill[1], skill[2], skill[3]);
        text = skill[4] || "";
        if (!text && images.length === 0) {
          scrollToBottomIfNeeded();
          return skillEl;
        }
      }

      const block = document.createElement("div");
      block.className = "msg-block msg-user";

      // Files the page staged go with the message as their paths, one a line; they are drawn as
      // the tiles they were before the send, and the question is the rest of the text.
      const staged = text ? splitUploadLines(text) : { files: [], text: "" };
      if (staged.files.length > 0) {
        const grid = document.createElement("div");
        grid.className = "msg-files-grid";
        for (const file of staged.files) {
          const tile = document.createElement("div");
          tile.innerHTML = fileTileHtml(file);
          const el = tile.firstElementChild;
          el.title = file.path;
          el.addEventListener("click", () => openFileViewer(file));
          grid.appendChild(el);
        }
        block.appendChild(grid);
        text = staged.text;
      }

      if (text) {
        const p = document.createElement("div");
        p.className = "msg-user-text prose";
        p.innerHTML = renderMarkdown(text);
        block.appendChild(p);

        // Also check if text contains an image file path (like clipboard paste /path/to/pig-clipboard-xxx.png)
        const match = text.match(/^\s*(\/[^\s\n]+\.(?:png|jpg|jpeg|gif|webp))/i);
        if (match && images.length === 0) {
          const imgPath = match[1];
          const grid = document.createElement("div");
          grid.className = "msg-images-grid";
          const imgEl = document.createElement("img");
          imgEl.src = `/api/file?path=${encodeURIComponent(imgPath)}`;
          imgEl.className = "msg-image-thumb";
          imgEl.title = t("clipboard_image", { path: imgPath });
          imgEl.addEventListener("click", () => workspace.browser.open(tab, imgEl, imgEl.src));
          grid.appendChild(imgEl);
          block.appendChild(grid);
        }
      }

      if (images.length > 0) {
        const grid = document.createElement("div");
        grid.className = "msg-images-grid";
        for (const img of images) {
          const src = img.url || `data:${img.mimeType};base64,${img.data}`;
          const imgEl = document.createElement("img");
          imgEl.loading = "lazy";
          imgEl.src = src;
          imgEl.className = "msg-image-thumb";
          imgEl.title = t("open_full_image");
          imgEl.addEventListener("click", () => workspace.browser.open(tab, imgEl, imgEl.src));
          grid.appendChild(imgEl);
        }
        block.appendChild(grid);
      }

      // A question gets the Translate button an answer does; a `/command` is not prose.
      if (text && !text.startsWith("/")) attachTranslate(block, text, block.querySelector(".msg-user-text"));

      chatScroll.appendChild(block);
      scrollToBottomIfNeeded();
      return block;
    }

    function appendErrorMessage(errorText) {
      const block = document.createElement("div");
      block.className = "msg-block msg-error";
      block.innerHTML = `<strong>Error:</strong> ${escapeHtml(errorText)}`;
      chatScroll.appendChild(block);
      scrollToBottomIfNeeded();
    }

    // The TUI's `Warning:` line, which `notify(…, "warning")` draws.
    function appendWarningMessage(text) {
      const block = document.createElement("div");
      block.className = "msg-block msg-warning";
      block.innerHTML = `<strong>Warning:</strong> ${escapeHtml(text)}`;
      chatScroll.appendChild(block);
      scrollToBottomIfNeeded();
    }

    // The TUI's `sayIncognito()`: what a private session keeps off this machine, and what it does not.
    function prependIncognitoNotice() {
      const block = document.createElement("div");
      block.className = "msg-block msg-incognito";
      const strong = document.createElement("strong");
      strong.innerText = t("incognito");
      block.appendChild(strong);
      block.appendChild(document.createTextNode(" — " + t("incognito_notice")));
      chatScroll.prepend(block);
    }

    // The TUI's `say()`: one dim line in the transcript for something the session did on its
    // own (a model fallback, say) — not an error, not the model speaking.
    function appendNoticeMessage(text) {
      const block = document.createElement("div");
      block.className = "msg-block msg-notice";
      block.innerText = text;
      chatScroll.appendChild(block);
      scrollToBottomIfNeeded();
    }

    /**
     * Action bar under a finished answer or question: a one-tap Copy button (so mobile users
     * never have to long-press and drag selection handles across a message), and — when
     * "Translate messages" is on — the Translate button beside it (`target` is the element
     * holding its markdown), which swaps the text for the model's translation and back; pressed
     * at once when "Translate entire chats" is on. An answer whose script says it is in a
     * "Do not translate" language gets no Translate button; one the script cannot place is asked,
     * and the child answers `text: null` when it was in one.
     */
    function attachTranslate(block, text, target = block) {
      if (!text.trim()) return;
      const tab = T();
      const bar = document.createElement("div");
      bar.className = "msg-translate";

      let translated = null;
      let showing = false;

      const copyBtn = document.createElement("button");
      copyBtn.className = "mini-btn msg-copy-btn";
      copyBtn.title = t("copy");
      copyBtn.textContent = `📋 ${t("copy")}`;
      copyBtn.addEventListener("click", () => {
        const current = (showing && translated ? translated : text).trim();
        copyText(current).then(() => {
          copyBtn.classList.add("copied");
          copyBtn.textContent = `✓ ${t("copied")}`;
          setTimeout(() => {
            copyBtn.classList.remove("copied");
            copyBtn.textContent = `📋 ${t("copy")}`;
          }, 1500);
        }, () => {
          copyBtn.textContent = `✗ ${t("copy")}`;
          setTimeout(() => { copyBtn.textContent = `📋 ${t("copy")}`; }, 1500);
        });
      });
      bar.appendChild(copyBtn);
      block.appendChild(bar);

      if (!needsTranslation(text)) return;

      const btn = document.createElement("button");
      btn.className = "mini-btn";
      btn.dataset.i18n = "translate_btn";
      btn.textContent = t("translate_btn");
      bar.appendChild(btn);

      const show = (markdown) => {
        target.innerHTML = renderMarkdown(markdown);
        if (target === block) block.appendChild(bar);
      };
      const label = (key) => { btn.dataset.i18n = key; btn.textContent = t(key); };

      btn.addEventListener("click", async () => {
        if (translated === null) {
          label("translating");
          btn.disabled = true;
          try {
            const data = await tab.rpc({ type: "translate", text, ...translateRequest() }, 180000);
            btn.disabled = false;
            if (data.text === null) { label("translate_same"); btn.disabled = true; return; }
            translated = data.text;
          } catch (err) {
            btn.disabled = false;
            label("translate_btn");
            appendErrorMessage(err.message);
            return;
          }
        }
        showing = !showing;
        show(showing ? translated : text);
        label(showing ? "translate_original" : "translate_btn");
      });

      if (translateSettings.entireChats) btn.click();
    }

    function ensureAssistantBlock() {
      if (!currentAssistantBlock) {
        currentAssistantBlock = document.createElement("div");
        currentAssistantBlock.className = "msg-block msg-assistant prose";
        chatScroll.appendChild(currentAssistantBlock);
      } else if (!currentAssistantBlock.isConnected) {
        // A reconnect mid-answer (`onBound()`) redraws the conversation from `get_messages`, which
        // has no answer still streaming — and drawing it took this block, the answer so far, off
        // the page. The rest of the answer kept arriving into it there. Put back, it goes on.
        chatScroll.appendChild(currentAssistantBlock);
      }
      return currentAssistantBlock;
    }

    // Folding a tall thought can move the viewport by a whole screen without
    // writing scrollTop: the browser clamps it when the bottom disappears.
    function finishThinking(tab) {
      const box = tab.currentThinkingBox;
      if (box && !box.isFinished) box.finish({ collapse: !tab.touching && !tab.readingHistory });
    }

    /** The answer streaming so far, into its block. */
    function drawStreamingText() {
      const box = ensureAssistantBlock();
      let prose = box.querySelector(".assistant-prose");
      if (!prose) {
        prose = document.createElement("div");
        prose.className = "assistant-prose";
        box.appendChild(prose);
      }
      // The block observer follows growth. Do not force layout and scroll on every delta.
      const html = renderMarkdown(currentAssistantText);
      const pictures = prose.querySelectorAll("img");
      if (!pictures.length) {
        prose.innerHTML = html;
        return;
      }
      // Replacing a lazy image on every delta can restart its request before it ever paints.
      const next = document.createElement("div");
      next.innerHTML = html;
      next.querySelectorAll("img").forEach((img, i) => {
        if (pictures[i]?.isEqualNode(img)) img.replaceWith(pictures[i]);
      });
      prose.replaceChildren(...next.childNodes);
    }

    // ---- events from a tab's child -----------------------------------------------------------
    //
    // Always called inside `Tab.render()`, so `chatScroll`, `currentAssistantBlock` and the rest
    // resolve to the tab the event belongs to — a turn in a background tab draws into that
    // tab's hidden scroller. `refreshState()` with no argument is the rendering tab's.
    function onEvent(evt) {
      const tab = T();
      if (evt.type !== "message_update" && tab?.textDirty) tab.flushText();
      if (tab?.emptyState) {
        tab.emptyState.remove();
        tab.emptyState = null;
      }
      if (evt.type !== "message_update") chatScroll.querySelector(".empty-state-hero")?.remove();

      if (evt.type === "queue_update") {
        const was = [...tab.queue.steering, ...tab.queue.followUp];
        tab.queue = { steering: evt.steering || [], followUp: evt.followUp || [] };
        const now = [...tab.queue.steering, ...tab.queue.followUp];
        // What left the queue is either about to be delivered or was taken back; `message_start`
        // tells which, and the turn's end forgets the rest.
        for (const text of was) {
          const at = now.indexOf(text);
          if (at === -1) tab.delivering.push(text); else now.splice(at, 1);
        }
        if (tab === active) renderQueue();
        return;
      }

      if (evt.type === "message_start" && evt.message?.role === "user") {
        const content = Array.isArray(evt.message.content) ? evt.message.content : [{ type: "text", text: String(evt.message.content ?? "") }];
        const text = content.filter((c) => c.type === "text").map((c) => c.text).join("");
        // By its text, as `AgentSession` takes it off the queue; else the oldest, for a queued
        // `/template` whose text was expanded on the way in.
        let at = tab.delivering.indexOf(text);
        if (at === -1 && tab.delivering.length > 0) at = 0;
        if (at !== -1) tab.delivering.splice(at, 1);
        // The child answers a prompt `started` before the run's first message goes out, on the
        // same connection, so the next user message after that answer is the prompt's own.
        if (at === -1 && tab.echoes > 0) tab.echoes--;
        else appendUserMessage(text, content.filter((c) => c.type === "image").map((c) => ({ mimeType: c.mimeType, data: c.data })));
      }

      // The telemetry line follows each answer, as the terminal's footer does: `⚡ …` when it
      // starts, the reading and the new counts when it ends.
      if ((evt.type === "message_start" || evt.type === "message_end") && evt.message?.role === "assistant") {
        tab?.refreshState();
      }

      if (evt.type === "message_start") {
        finishThinking(tab);
        if (tab) tab.lastFailedAssistantBlock = null;
        currentAssistantBlock = null;
        currentAssistantText = "";
      } else if (evt.type === "message_end") {
        const message = evt.message;
        // A rebind in the middle of an answer can miss deltas. get_messages
        // only has finished messages; message_end carries the complete text.
        if (message?.role === "assistant" && message.stopReason !== "error") {
          const text = textOf(message.content);
          if (text && text !== currentAssistantText) {
            currentAssistantText = text;
            drawStreamingText();
          }
        }
        if (Number.isInteger(message?.historyIndex)) {
          let target;
          if (message.role === "user") target = [...chatScroll.querySelectorAll(".msg-user:not([data-history])")].at(-1);
          if (message.role === "assistant") target = currentAssistantBlock;
          if (message.role === "toolResult") target = toolCardFor(message.toolCallId);
          if (target) target.dataset.history = message.historyIndex;
        }
        // Ended with nothing more to draw since a reconnect took it off the page: back on it.
        if (message?.role === "assistant" && currentAssistantBlock && !currentAssistantBlock.isConnected) ensureAssistantBlock();
        if (message?.role === "assistant" && message.stopReason === "error" && tab) {
          tab.lastFailedAssistantBlock = currentAssistantBlock;
        }
        if (message?.role === "assistant" && currentAssistantBlock && currentAssistantText.trim() && message.stopReason !== "error") {
          attachTranslate(currentAssistantBlock, currentAssistantText, currentAssistantBlock.querySelector(".assistant-prose"));
        }
        if (message?.role === "custom") {
          // A display record can carry the session's new name and end of an external turn.
          const last = chatScroll.lastElementChild;
          appendHookMessage(message);
          if (last !== chatScroll.lastElementChild && Number.isInteger(message.historyIndex)) {
            chatScroll.lastElementChild.dataset.history = message.historyIndex;
          }
          tab?.refreshState();
        }
        if (message?.role === "compactionSummary" || message?.role === "branchSummary") appendSummaryMessage(message);
        // Upstream's: a length stop is said whether or not there were tool calls.
        if (message?.role === "assistant" && message.stopReason === "length") {
          appendErrorMessage(t("response_truncated"));
        } else if (message?.role === "assistant" && message.stopReason === "aborted" && !message.content?.some(c => c.type === "toolCall")) {
          appendErrorMessage(t("operation_aborted"));
        }
      } else if (evt.type === "agent_start" || evt.type === "turn_start") {
        setRunningState(true);
        // The retry it was waiting for has started.
        if (tab === active) hideRetryBanner();
        // A run started — by the button or anyone else — so it is not stopped any more.
        if (tab?.state) tab.state.isStoppedMidRun = false;
        tab?.scroller.querySelector(".msg-stopped")?.remove();
      } else if (evt.type === "agent_end" || evt.type === "turn_end") {
        finishThinking(tab);
        currentAssistantBlock = null;
        currentAssistantText = "";
        currentThinkingText = "";
        currentThinkingBox = null;
        // A failed attempt that will be retried (`dropLastAssistantMessage()` on the server)
        // removes its partial bubble (`call:default_api:…`) and waits for `auto_retry_start`.
        if (evt.type === "agent_end" && evt.willRetry) {
          tab?.lastFailedAssistantBlock?.remove();
          if (tab) tab.lastFailedAssistantBlock = null;
          return;
        }
        setRunningState(false);
        if (evt.type === "agent_end") {
          if (tab) {
            tab.delivering = [];
            // A prompt that started a run which failed before its message went out has no echo.
            tab.echoes = 0;
            tab.lastFailedAssistantBlock = null;
          }
          tab?.refreshState();
          refreshSidebar();
        }
        const err = evt.error || lastErrorMessage(evt.messages);
        if (err) {
          appendErrorMessage(err);
        }
      } else if (evt.type === "message_update") {
        // `RpcMode` sends upstream's `assistantMessageEvent`, the delta alone; it is what is drawn.
        const d = evt.assistantMessageEvent || {};
        if (d.type === "thinking_delta") {
          currentThinkingText += d.delta || "";
          const box = ensureAssistantBlock();
          if (!currentThinkingBox) {
            currentThinkingBox = new ThinkingBlock("", { hidden: tab?.state?.hideThinkingBlock === true });
            box.insertBefore(currentThinkingBox.element, box.firstChild);
          }
          if (currentThinkingBox.appendDelta) {
            currentThinkingBox.appendDelta(d.delta || "");
          }
        } else if (d.type === "text_delta") {
          finishThinking(tab);
          currentAssistantText += d.delta || "";
          tab.queueText();
        }
      } else if (evt.type === "tool_execution_start") {
        if (!evt.parentToolCallId) {
          finishThinking(tab);
          currentAssistantBlock = null;
          currentAssistantText = "";
        }
        toolExecutionRenderer.start(tab, evt);
        if (!evt.parentToolCallId) scrollToBottomIfNeeded();
      } else if (evt.type === "tool_execution_update" || evt.type === "tool_execution_end") {
        const card = !evt.parentToolCallId && tab.toolCards.get(evt.toolCallId);
        const hold = card && (tab.touching || tab.readingHistory) && !tab.scroller.dataset.userToggling;
        if (hold) fitCollapsePad(tab.scroller, card.element.offsetHeight);
        const ended = evt.type === "tool_execution_end";
        if (ended) toolExecutionRenderer.finish(tab, evt);
        else toolExecutionRenderer.update(tab, evt);
        if (hold) {
          fitCollapsePad(tab.scroller);
          if (tab.touching && tab.scroller.dataset.collapsePad) tab.followOnRelease = true;
        }
        if (ended && !evt.parentToolCallId) {
          currentAssistantBlock = null;
          currentAssistantText = "";
        }
      } else if (evt.type === "auto_retry_start") {
        if (tab === active) showRetryBanner(evt);
      } else if (evt.type === "auto_retry_end") {
        if (tab === active) hideStatusBanner();
        if (!evt.success) {
          setRunningState(false);
          if (evt.finalError) appendErrorMessage(evt.finalError);
        }
        tab?.refreshState();
      } else if (evt.type === "model_fallback") {
        // pig's own event (v0.5.4): the quota wall moved the session to a `fallbackModels` entry
        // and the turn is already running again on it. Same sentence as the TUI, and the model
        // bar is re-read so it shows where the session went.
        (tab ? tab.refreshState() : Promise.resolve()).then(() => {
          const level = tab?.state?.thinkingLevel;
          const suffix = level && level !== "off" ? ` · ${t("thinking_level_suffix", { level })}` : "";
          appendNoticeMessage(t("model_fallback_notice", { from: `${evt.from.provider}/${evt.from.id}`, to: `${evt.to.provider}/${evt.to.id}` }) + suffix);
        });
      } else if (evt.type === "summarization_retry_scheduled") {
        // Upstream's three summarization retry events: a compaction or branch summary hit a
        // transient error and will be tried again — the same banner the turn's own retry uses.
        if (evt.errorMessage) appendErrorMessage(evt.errorMessage);
        if (tab === active) showRetryBanner(evt);
      } else if (evt.type === "summarization_retry_attempt_start") {
        if (tab === active) {
          if (evt.source === "branchSummary") showStatusBanner(t("summarising_branch_banner"));
          else hideRetryBanner();
        }
      } else if (evt.type === "summarization_retry_finished") {
        if (tab === active) hideStatusBanner();
      } else if (evt.type === "compaction_start") {
        tab.compaction = evt;
        if (tab === active) drawCompactionStatus();
      } else if (evt.type === "compaction_end") {
        tab.compaction = null;
        if (tab === active) drawCompactionStatus();
        if (evt.result) appendSummaryMessage({ role: "compactionSummary", summary: evt.result.summary, tokensBefore: evt.result.tokensBefore, timestamp: Date.now() });
        if (evt.errorMessage) appendErrorMessage(evt.errorMessage);
        tab?.refreshState();
      } else if (evt.type === "session_info_changed") {
        if (tab) {
          tab.name = evt.name || null;
          saveTabs();
          renderTabs();
          if (tab === active) applyActiveTabToChrome();
        }
        tab?.refreshState();
        refreshSidebar();
      }
    }

    /** Extract any fatal error recorded on the last assistant message of a turn. */
    function lastErrorMessage(messages) {
      if (!Array.isArray(messages) || messages.length === 0) return null;
      const last = messages[messages.length - 1];
      if (!last) return null;
      if (last.errorMessage) return last.errorMessage;
      if (last.stopReason === "error") return t("generation_error");
      return null;
    }

    /** The text blocks of an rpc content list, joined — what a tool's partial output reads as. */
    function textOf(content) {
      if (!Array.isArray(content)) return "";
      return content.filter((c) => c && c.type === "text").map((c) => c.text || "").join("");
    }

    /**
     * The card for a tool call — in the tab being rendered into, not the document. Two children
     * can mint the same `call_N` id, and `getElementById` would find whichever tab drew first.
     */
    function toolCardFor(toolCallId) {
      const root = chatScroll;
      return root ? root.querySelector(`#${CSS.escape("tool-" + toolCallId)}`) : null;
    }

    function updateToolCard(evt) {
      const card = toolCardFor(evt.toolCallId);
      if (!card) return;

      let args = {};
      try {
        if (card.dataset.args) args = JSON.parse(card.dataset.args);
      } catch (e) {}
      const replacement = new ToolExecutionComponent({
        toolCallId: evt.toolCallId,
        toolName: card.dataset.tool || "tool",
        arguments: args,
        presentation: card.dataset.presentation ? JSON.parse(card.dataset.presentation) : {},
      });
      replacement.finish(evt);
      card.replaceWith(replacement.element);
    }

    function updateToolCardProgress(evt) {
      const card = toolCardFor(evt.toolCallId);
      if (!card) return;

      ToolExecutionComponent.drawProgress(card, evt.progress, evt.output);
      const body = card.querySelector(".tool-body");
      if (body && evt.output) {
        body.innerHTML = ToolExecutionComponent.bodyCopyButton() + `<div class="tool-terminal">${escapeHtml(evt.output)}</div>`;
        body.scrollTop = body.scrollHeight;
      }
    }

    function drawCompactionStatus() {
      const banner = document.getElementById("compaction-status");
      const compaction = active?.compaction;
      const label = compaction ? t(compaction.afterReply ? "compacting_after_reply" : "compacting_banner") : "";
      if (banner.textContent !== label) banner.textContent = label;
      banner.style.display = label ? "flex" : "none";
    }

    /** @param {"info"|"warning"|"error"} level how much it needs looking at — the banner's colour */
    function showStatusBanner(text, level = "info") {
      stopRetryCountdown();
      retryBannerUp = false;
      drawStatusBanner(text, level);
    }

    function drawStatusBanner(text, level) {
      const banner = document.getElementById("status-banner");
      if (banner) {
        banner.innerText = text;
        banner.dataset.level = level;
        banner.style.display = "flex";
      }
    }

    // A retry's wait counted down, as the terminal's `RetryStatusIndicator` (upstream's
    // `CountdownTimer`): the seconds rounded up, one fewer each second until the retry starts.
    // One countdown at most; another banner, or the banner going away, stops it. And it goes when
    // the retry starts (`hideRetryBanner()` on `agent_start`), as the terminal's indicator gives
    // way to `Working`: `auto_retry_end` comes only once the retried request has an answer, which
    // a request that hangs again makes minutes later, with "retrying in 2s" on screen all along.
    let retryCountdown = null;
    let retryBannerUp = false;
    function showRetryBanner(evt) {
      let remaining = Math.ceil((evt.delayMs || 0) / 1000);
      const draw = () => drawStatusBanner(t("retrying_banner", { delay: Math.max(0, remaining), attempt: evt.attempt, maxAttempts: evt.maxAttempts, error: evt.errorMessage || "" }), "warning");
      stopRetryCountdown();
      draw();
      retryBannerUp = true;
      if (remaining <= 0) return;
      retryCountdown = setInterval(() => {
        remaining--;
        draw();
        if (remaining <= 0) stopRetryCountdown();
      }, 1000);
    }

    function hideRetryBanner() {
      if (retryBannerUp) hideStatusBanner();
    }

    function stopRetryCountdown() {
      if (retryCountdown !== null) {
        clearInterval(retryCountdown);
        retryCountdown = null;
      }
    }

    // A page that cannot reach pig must say so. Every loader used to swallow its failure, so a
    // server that was not answering looked like a page that was still loading — "Loading
    // session..." in the header, for ever, with nothing to read. One function owns the sentence
    // and retries; a later success clears it. One timer at most: three failing loaders each
    // scheduling one that retried all three multiplied by 3 every 3 seconds.
    let unreachable = null;
    let unreachableTimer = null;
    function pigUnreachable(what, err) {
      const why = err && err.message ? err.message : String(err);
      unreachable = t("unreachable", { error: `${what}: ${why}` });
      showStatusBanner(unreachable, "error");
      unreachableTimer ??= setTimeout(() => {
        unreachableTimer = null;
        if (active?.bound) {
          refreshState();
          active.loadMessages();
        }
        if (availableModels.length === 0) loadModels();
      }, 3000);
    }
    function pigReachable() {
      if (unreachableTimer) { clearTimeout(unreachableTimer); unreachableTimer = null; }
      if (unreachable) { unreachable = null; hideStatusBanner(); }
    }
    async function fetchJson(url, what) {
      const res = await apiFetch(url);
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const d = await res.json();
      pigReachable();
      return d;
    }

    function hideStatusBanner() {
      stopRetryCountdown();
      retryBannerUp = false;
      const banner = document.getElementById("status-banner");
      if (banner) {
        banner.style.display = "none";
        banner.innerText = "";
        delete banner.dataset.level;
      }
    }

    /**
     * `get_system_prompt`'s answer as a dialog: the prompt as the next request sends it, each tool
     * offered with its parameters, the ones registered and not offered, and the skills, each with
     * whether its description is in the prompt (the terminal's `/system-prompt`).
     */
    function showSystemPrompt(data, section) {
      const prompt = typeof data?.systemPrompt === "string" ? data.systemPrompt : "";
      const tools = Array.isArray(data?.tools) ? data.tools : [];
      const skills = Array.isArray(data?.skills) ? data.skills : [];
      const offered = tools.filter((tool) => tool.active);
      const held = tools.filter((tool) => !tool.active);
      const dim = (html) => `<span style="color:var(--color-dim);">${html}</span>`;
      const heading = (label, count) => `<div class="modal-section">${escapeHtml(label)} ${dim("· " + escapeHtml(String(count)))}</div>`;
      const parameters = (schema) => {
        const properties = schema && typeof schema.properties === "object" && schema.properties ? schema.properties : {};
        const required = Array.isArray(schema?.required) ? schema.required : [];
        const rows = Object.entries(properties).map(([name, property]) => {
          const type = Array.isArray(property?.type) ? property.type.join("|") : (property?.type || "any");
          const note = typeof property?.description === "string" && property.description !== "" ? " — " + escapeHtml(property.description) : "";
          return `<li><code>${escapeHtml(name)}</code> ${dim(escapeHtml(type) + " · " + escapeHtml(t(required.includes(name) ? "system_prompt_required" : "system_prompt_optional")))}${note}</li>`;
        });
        return rows.length ? `<ul style="margin:4px 0 0 18px;">${rows.join("")}</ul>` : "";
      };
      const toolRows = offered.map((tool) => `<li style="margin-bottom:8px;"><code>${escapeHtml(tool.name)}</code> — ${escapeHtml(tool.description || "")}${parameters(tool.parameters)}</li>`).join("");
      const skillRows = skills.map((skill) => `<li style="margin-bottom:6px;"><code>${escapeHtml(skill.name)}</code>${skill.inPrompt ? "" : " " + dim(escapeHtml(t("system_prompt_not_in_prompt")))} — ${escapeHtml(skill.description || "")}<div>${dim(escapeHtml(skill.path || ""))}</div></li>`).join("");

      const toolSection = `
            ${heading(t("system_prompt_tools"), offered.length)}
            ${offered.length ? `<ul style="margin:0 0 0 18px; padding:0;">${toolRows}</ul>` : dim(escapeHtml(t("system_prompt_no_tools")))}
            ${held.length ? `<div>${dim(escapeHtml(t("system_prompt_not_offered")) + " " + held.map((tool) => escapeHtml(tool.name)).join(", "))}</div>` : ""}`;
      const skillSection = `
            ${heading(t("system_prompt_skills"), skills.length)}
            ${skills.length ? `<ul style="margin:0 0 0 18px; padding:0;">${skillRows}</ul>` : dim(escapeHtml(t("system_prompt_no_skills")))}`;
      if (section === "tools" || section === "skills") {
        openModal({ title: section === "tools" ? t("system_prompt_tools") : t("system_prompt_skills"),
          hideFooter: true, width: "min(760px, 94vw)", bodyHtml: section === "tools" ? toolSection : skillSection });
        return;
      }

      openModal({
        title: t("system_prompt_title"),
        width: "min(760px, 94vw)",
        hideFooter: true,
        headerExtraHtml: `<button type="button" class="modal-btn" data-copy-prompt>${escapeHtml(t("copy"))}</button>`,
        bodyHtml: `
          <div style="display:flex; flex-direction:column; gap:10px; font-size:var(--text-base);">
            ${heading(t("system_prompt_section"), t("system_prompt_chars", { count: prompt.length.toLocaleString() }))}
            <pre style="white-space:pre-wrap; word-break:break-word; margin:0; padding:10px 12px; font-size:var(--text-sm); background:var(--color-background); border:1px solid var(--color-divider); border-radius:var(--radius-md);">${prompt === "" ? escapeHtml(t("system_prompt_empty")) : escapeHtml(prompt)}</pre>
            ${toolSection}${skillSection}
          </div>
        `,
        onOpen: (modalEl) => {
          const copy = modalEl.querySelector("[data-copy-prompt]");
          copy.addEventListener("click", async () => {
            try {
              await navigator.clipboard.writeText(prompt);
              copy.textContent = t("copied");
            } catch (err) {
              copy.textContent = err.message;
              throw err;
            }
          });
        },
      });
    }

    /** The built-in tools a custom session starts with ticked: pig's default, `ToolSet::CODING`. */
    const CUSTOM_SESSION_TOOLS = ["read", "bash", "edit", "write"];

    /**
     * "New custom session": private or not, which built-in tools are on, and which extensions load.
     * The extensions offered are the ones the active conversation loaded (`get_loaded_resources`)
     * and the ones a custom conversation left out; the built-ins start ticked and the rest not, as
     * the developer asked. A ticked one has every tool it brings on (`HttpServer::customSession()`).
     * Built afresh every time: nothing ticked or unticked last time carries over.
     */
    async function openCustomSessionDialog() {
      let resources = null;
      let failure = "";
      try {
        if (!active?.bound) throw new Error(t("no_active_session"));
        resources = await active.rpc({ type: "get_loaded_resources" });
      } catch (err) {
        failure = err.message;
      }

      const check = (group, value, label, checked, hint = "") =>
        `<label style="display:flex; align-items:center; gap:6px; font-size:var(--text-base);"><input type="checkbox" data-group="${group}" value="${escapeHtml(value)}"${checked ? " checked" : ""}> ${escapeHtml(label)}${hint ? ` <span style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(hint)}</span>` : ""}</label>`;
      const tools = resources?.builtinTools || [];
      // Every dialog starts at the default: what the conversation loaded and what a custom one it
      // was opened from left out (`leftOutExtensions`), the built-ins ticked and the rest not.
      const extensions = [...(resources?.loadedExtensions || []), ...(resources?.leftOutExtensions || [])]
        .filter((ext, index, all) => all.findIndex((other) => other.name === ext.name) === index);
      const choices = resources ? `
            <div class="modal-section">${escapeHtml(t("custom_session_tools"))}</div>
            <div style="display:flex; flex-wrap:wrap; gap:8px 16px;">${tools.map((tool) => check("tool", tool, tool, CUSTOM_SESSION_TOOLS.includes(tool))).join("")}</div>
            <div class="modal-section">${escapeHtml(t("custom_session_extensions"))}</div>
            ${extensions.length
              ? `<div style="display:flex; flex-direction:column; gap:6px;">${extensions.map((ext) => check("extension", ext.name, ext.builtin || ext.name, !!ext.builtin, ext.builtin ? t("custom_session_builtin") : "")).join("")}</div>`
              : `<div style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("custom_session_no_extensions"))}</div>`}`
        : `<div style="color:var(--color-error); font-size:var(--text-sm);">${escapeHtml(t("custom_session_unavailable", { reason: failure }))}</div>`;

      openModal({
        title: t("new_custom_session"),
        bodyHtml: `
          <div style="display:flex; flex-direction:column; gap:10px;">
            <select class="select-pill" id="custom-session-mode">
              <option value="normal">${escapeHtml(t("custom_session_normal"))}</option>
              <option value="private">${escapeHtml(t("custom_session_private"))}</option>
            </select>
            ${choices}
          </div>
        `,
        confirmText: t("custom_session_start"),
        cancelText: t("cancel"),
        onOpen: (modalEl) => enhanceSelect(modalEl.querySelector("#custom-session-mode"), { floating: true, title: t("session_mode") }),
        onConfirm: async (modalEl) => {
          const incognito = modalEl.querySelector("#custom-session-mode").value === "private";
          const boxes = (group) => [...modalEl.querySelectorAll(`input[data-group="${group}"]`)];
          // Without the list nothing was chosen, and the session is the mode's default one.
          const custom = resources ? {
            tools: boxes("tool").filter((box) => box.checked).map((box) => box.value),
            disabledExtensions: boxes("extension").filter((box) => !box.checked).map((box) => box.value),
          } : null;
          startNewSession(null, incognito, custom);
          return true;
        },
      });
    }

    /** A new conversation is a new tab — and a new child. */
    async function startNewSession(cwd = null, incognito = false, custom = null) {
      // A cwd passed in (the tab bar's '+') wins; otherwise the active tab's, then the server's.
      const targetCwd = (typeof cwd === "string" && cwd.trim() !== "")
        ? cwd.trim()
        : (active?.cwd || serverCwd);

      openTab(new Tab(targetCwd, null, incognito, custom));

      closeSidebarOnPhone();
      refreshSidebar();
    }

    /** A message that did not go out, back in the input of the tab it was sent from. */
    function putBack(tab, typed, images, files) {
      tab.draft.images.push(...images);
      tab.draft.files.push(...files);
      if (tab === active) {
        promptInput.value = typed;
        resizePrompt();
        renderPendingImages();
      } else {
        tab.draft.text = typed;
      }
    }

    async function submitMessage(followUp = false) {
      // A keystroke or a click: the moment a page may unlock sound and ask about notifications.
      primeAttention();
      const typed = promptInput.value.trim();
      const imgsToSend = [...pendingImages];
      const filesToSend = [...pendingFiles];
      // The uploaded files go as their paths, one a line ahead of the question — what the prompt
      // held before they became tiles, so the model and the transcript see the same thing.
      const text = [...filesToSend.map((f) => f.path), typed].filter((line) => line !== "").join("\n");

      if (!text && imgsToSend.length === 0) return;
      const head = typed.startsWith("/") ? typed.split(/\s+/, 1)[0] : "";
      const builtin = head && COMMANDS.find(cmd => cmd.name === head.slice(1));
      const args = builtin ? typed.slice(head.length).trim() : "";
      if (builtin && (imgsToSend.length || filesToSend.length)) {
        appendErrorMessage(t("slash_attachments"));
        return;
      }
      if (builtin && args && ["new", "session", "help", "tools", "skills", "system-prompt", "changelog", "reload", "doctor", "tree", "fork", "clone", "continue", "memory", "dream"].includes(builtin.name)) {
        appendErrorMessage(t("slash_no_args", { command: head }));
        return;
      }
      // A fast wake reconnect has no banner. Leave the draft and attachments in
      // place until there is a socket to send them on. /doctor also works offline.
      const rebinding = active?.messagesLoaded && !active.bound && !active.ended;
      if ((!network.canSendInput() || rebinding) && text !== "/doctor") return;

      slashAutocomplete?.close();
      promptInput.value = "";
      promptInput.style.height = "38px";
      // Emptied in place: they are the tab's own (`Tab.draft`).
      pendingImages.length = 0;
      pendingFiles.length = 0;
      renderPendingImages();

      if (!active) return;
      const tab = active;
      rememberPrompt(tab, text);
      storeHistory(tab);

      // ---- `!command` / `!!command` ---------------------------------------------------------
      // The TUI's two bash doors, over rpc. `!` runs the command and its output joins the
      // conversation as a BashExecution (the model reads it next turn, zero tokens to run);
      // `!!` runs it and remembers nothing. Neither goes anywhere near the model to execute,
      // which is what makes it deterministic — before this they were sent as prompt text and
      // the model decided whether to run them. The card streams through `bash_execution_update` events
      // and the Stop button sends `abort_bash`, so a `flutter run` can be ended from here.
      if (text.startsWith("!")) {
        const remember = !text.startsWith("!!");
        const command = text.replace(/^!!?/, "").trim();
        if (!command) return;
        await runBangCommand(tab, command, remember);
        return;
      }

      // ---- the slash commands the page answers itself -------------------------------------
      // Each is an rpc command to the active tab's child (`RpcMode`'s `doctor`, `bug`, `diff`,
      // `export_markdown`): the child owns the session, so the child answers about it.

      if (text === "/doctor") {
        appendUserMessage(text);
        // The page can diagnose its own connection even when the child is unreachable.
        const card = document.createElement("div");
        card.className = "tool-card";
        card.innerHTML = `
          <div class="tool-header">
            <span class="tool-header-title">pig doctor</span>
            <span class="tool-header-status">${escapeHtml(t("doctor_status"))}</span>
          </div>
          <div class="tool-body expanded"><pre><code></code></pre></div>
        `;
        const output = card.querySelector("code");
        output.textContent = `WebSocket\n${network.diagnostics()}`;
        chatScroll.appendChild(card);
        scrollToBottomIfNeeded();
        if (!tab.bound || !network.canSendInput()) return;
        try {
          const data = await tab.rpc({ type: "doctor" });
          if (data?.plain) output.textContent += `\n\n${data.plain}`;
        } catch (err) { output.textContent += `\n\n${err.message}`; }
        return;
      }

      // A command an extension's panel answers in this page — `/accounts` opens Antigravity's.
      if (!builtin && panels.openForCommand(text)) return;

      if (head === "/bug") {
        appendUserMessage(text);
        const hint = args;
        const includeTranscript = confirm(t("bug_include_transcript"));
        try {
          const data = await active.rpc({ type: "bug", hint, includeTranscript });
          const block = document.createElement("div");
          block.className = "msg-block msg-assistant prose";
          block.innerHTML = `<p>\u2713 Bug report written to <code>${escapeHtml(data.path)}</code>.</p><p><a href="${escapeHtml(data.issueUrl)}" target="_blank" rel="noopener" style="color:var(--color-primary);">Open a GitHub issue with it prefilled \u2197</a></p>`;
          chatScroll.appendChild(block);
          if (navigator.clipboard) navigator.clipboard.writeText(data.report).catch(() => {});
        } catch (err) { appendErrorMessage(err.message); }
        scrollToBottomIfNeeded();
        return;
      }

      if (head === "/export") {
        appendUserMessage(text);
        const sub = args;
        const asPr = sub === "pr" || sub.startsWith("pr ");
        const asMd = asPr || sub === "md" || sub === "markdown";
        const loading = document.createElement("div");
        loading.className = "msg-block msg-assistant";
        loading.innerText = t(asPr ? "export_pr_generating" : "exporting");
        chatScroll.appendChild(loading);
        scrollToBottomIfNeeded();
        try {
          if (asMd) {
            const data = await active.rpc({ type: "export_markdown", format: asPr ? "pr" : "md" }, 180000);
            loading.remove();
            if (asPr) {
              const card = document.createElement("div");
              card.className = "msg-block msg-assistant prose";
              card.innerHTML = renderMarkdown(data.markdown || "");
              chatScroll.appendChild(card);
            } else {
              const blob = new Blob([data.markdown || ""], { type: "text/markdown" });
              window.open(URL.createObjectURL(blob), "_blank");
            }
          } else {
            const data = await active.rpc({ type: "export_html" });
            loading.remove();
            const block = document.createElement("div");
            block.className = "msg-block msg-assistant prose";
            block.innerHTML = `<p>\u2713 Exported to <code>${escapeHtml(data.path || "")}</code></p>`;
            chatScroll.appendChild(block);
          }
        } catch (err) { loading.remove(); appendErrorMessage(err.message); }
        scrollToBottomIfNeeded();
        return;
      }

      if (head === "/service-tier") {
        appendUserMessage(text);
        const arg = args.toLowerCase();
        try {
          if (!arg) {
            const current = active.state?.serviceTier || serviceTierSelect.value || "default";
            const block = document.createElement("div");
            block.className = "msg-block msg-assistant";
            block.innerText = `${t("service_tier")}: ${current} (${SERVICE_TIERS.join(" | ")})`;
            chatScroll.appendChild(block);
          } else {
            await active.rpc({ type: "set_service_tier", serviceTier: arg });
            await active.refreshState();
            const block = document.createElement("div");
            block.className = "msg-block msg-assistant";
            block.innerText = `${t("service_tier")}: ${arg}`;
            chatScroll.appendChild(block);
          }
        } catch (err) { appendErrorMessage(err.message); }
        scrollToBottomIfNeeded();
        return;
      }

      if (head === "/diff") {
        appendUserMessage(text);
        try {
          const data = await tab.rpc({ type: "diff", args });
          if (data.diff) {
            const card = document.createElement("div");
            card.className = "tool-card";
            card.innerHTML = `
              <div class="tool-header">
                <span class="tool-header-title">git diff</span>
                <span class="tool-header-status">${escapeHtml(t("diff_status"))}</span>
              </div>
              <div class="tool-body">${renderDiffFromUnified(data.diff)}</div>
            `;
            chatScroll.appendChild(card);
          } else {
            const empty = document.createElement("div");
            empty.className = "msg-block msg-assistant";
            empty.innerText = t("diff_empty");
            chatScroll.appendChild(empty);
          }
          if (Array.isArray(data.untracked) && data.untracked.length > 0) {
            const note = document.createElement("div");
            note.className = "msg-block msg-assistant";
            note.innerText = t("diff_untracked") + data.untracked.join(", ");
            chatScroll.appendChild(note);
          }
        } catch (err) { appendErrorMessage(err.message); }
        scrollToBottomIfNeeded();
        return;
      }

      // A tab whose child exited restarts it on the next message: re-bind, wait for the child,
      // then send. `subscribe()` with the same file reaches the same key, and the pool spawns anew.
      if (tab.ended || !tab.bound) {
        tab.subscribe();
        const until = Date.now() + 10000;
        while (!tab.bound && Date.now() < until) await new Promise((r) => setTimeout(r, 50));
        if (!tab.bound) {
          putBack(tab, typed, imgsToSend, filesToSend);
          appendErrorMessage(t("agent_unreachable"));
          return;
        }
      }

      if (builtin) {
        // A command in the Web list is never a prompt, including a refusal or a typo in its arguments.
        const notice = message => tab.render(() => appendNoticeMessage(message));
        try {
          switch (builtin.name) {
            case "reload":
              await tab.rpc({ type: "reload" });
              // A bind already in flight may still be reading the old runner's commands.
              await Promise.all([tab.loadingCommands, tab.loadingResources, tab.refreshingState]);
              await Promise.all([tab.loadCommands(), tab.loadResources(), tab.refreshState()]);
              notice(t("session_reloaded"));
              break;
            case "continue":
              await tab.continueRun();
              break;
            case "memory": {
              const state = await tab.rpc({ type: "memory" });
              if (tab === active) showMemory(tab, state);
              break;
            }
            case "dream":
              await tab.rpc({ type: "dream", streamingBehavior: followUp ? "followUp" : "steer" }, 0);
              break;
            case "tree":
            case "fork":
            case "clone": {
              if (tab.isRunning || tab.compaction || tab.bashRunning) throw new Error(t("command_running"));
              let command = { type: "clone" };
              if (builtin.name !== "clone") {
                const outline = await tab.rpc({ type: "get_tree", outline: true });
                if (tab !== active) return;
                command = await pickBranch(builtin.name, outline);
                if (!command) return;
              }
              if (tab.isRunning || tab.compaction || tab.bashRunning) throw new Error(t("command_running"));
              const result = await tab.rpc(command, 0);
              if (result.cancelled || result.aborted) {
                notice(t("branch_cancelled"));
                return;
              }
              await tab.refreshBranch();
              const draft = result.editorText ?? result.text;
              if (draft) prependDraft(tab, [draft]);
              if (builtin.name !== "tree") notice(t("branch_copied"));
              break;
            }
            case "new":
              await startNewSession(tab.cwd, tab.incognito, tab.custom);
              break;
            case "compact":
              if (tab.isRunning || tab.compaction) throw new Error(t("command_running"));
              // compaction_start/end already draw progress and the summary. Stop sends abort.
              tab.render(() => setRunningState(true));
              try {
                await tab.rpc({ type: "compact", customInstructions: args }, 0);
              } finally {
                await tab.refreshState();
              }
              break;
            case "name":
              if (args) {
                await tab.rpc({ type: "set_session_name", name: args });
                refreshSidebar();
              }
              await tab.refreshState();
              notice(tab.state?.sessionName || t("slash_unnamed"));
              break;
            case "session": {
              const stats = await tab.rpc({ type: "get_session_stats" });
              notice(t("slash_session", { messages: stats.totalMessages, tools: stats.toolCalls,
                tokens: stats.tokens.total.toLocaleString(), cost: stats.cost.toFixed(4) }));
              break;
            }
            case "model":
            case "thinking": {
              const model = builtin.name === "model";
              const select = model ? modelSelect : thinkingSelect;
              if (tab.isRunning || tab.compaction) throw new Error(t("command_running"));
              if (select.disabled || select.hidden) throw new Error(t("slash_unavailable", { command: head }));
              if (!args) {
                if (model) openModelPicker(); else openThinkingPicker();
                break;
              }
              if (model) {
                await tab.rpc({ type: "set_model", modelId: args });
              } else {
                const { levels } = await tab.rpc({ type: "get_available_thinking_levels" });
                if (!levels.includes(args)) throw new Error(`/thinking ${levels.join(" | ")}`);
                await tab.rpc({ type: "set_thinking_level", level: args });
              }
              await tab.refreshState();
              break;
            }
            case "theme":
              if (!args) openThemeModal();
              else if (hasTheme(args)) applyTheme(args);
              else throw new Error(t("slash_unknown_theme", { name: args }));
              break;
            case "skills":
            case "tools":
            case "system-prompt": {
              const report = await tab.rpc({ type: "get_system_prompt" });
              if (tab === active) showSystemPrompt(report, builtin.name);
              break;
            }
            case "changelog": {
              const { markdown } = await tab.rpc({ type: "get_changelog" });
              if (tab === active) openModal({ title: head, hideFooter: true, width: "min(760px, 94vw)",
                bodyHtml: `<pre style="white-space:pre-wrap; overflow-wrap:anywhere">${escapeHtml(markdown || t("slash_no_changes"))}</pre>` });
              break;
            }
            case "help": {
              const rows = [...COMMANDS, ...slashAutocomplete.extraCommands].map(cmd =>
                `<li><code>/${escapeHtml(cmd.name)}</code> — ${escapeHtml(slashAutocomplete.describe(cmd))}</li>`);
              openModal({ title: head, hideFooter: true, width: "min(760px, 94vw)",
                bodyHtml: commandHudModal.querySelector(".hud-grid").outerHTML + `<ul>${rows.join("")}</ul>` });
              break;
            }
            case "commit":
              notice((await tab.rpc({ type: "commit", message: args }, 0)).message);
              break;
            default:
              throw new Error(t("slash_unavailable", { command: head }));
          }
        } catch (err) {
          tab.render(() => appendErrorMessage(err.message));
        }
        return;
      }

      const wasRunning = tab.isRunning;
      setRunningState(true);
      // Draw the question at once when the tab is idle, so a prompt with screenshots or over a
      // slow link appears the instant Enter is pressed rather than after the upload and
      // `prepareRun()` finish on the server. If the child later says it queued or deduplicated
      // the message, or if the send fails, the optimistic bubble is removed.
      let optimisticBlock = null;
      if (!wasRunning) {
        tab.render(() => { optimisticBlock = appendUserMessage(text, imgsToSend); });
      }

      // Always `prompt`, always with a `streamingBehavior`: the child decides whether a turn is
      // running at the moment the message arrives, and only then does the behavior count. The
      // page used to decide from `tab.state.isStreaming`, which is `get_state`'s answer from when
      // the tab was bound and never follows a turn, so a message sent mid-turn went out as a
      // plain `prompt` and came back "Agent is already processing".
      const images = imgsToSend.map(img => ({ type: "image", mimeType: img.mimeType, data: img.data }));
      let requestId = null;
      try {
        // Drawn by what the child did with it, as the TUI does: a message that started a turn is
        // the conversation now; a queued one waits above the input as `Steering:`/`Follow-up:`
        // and joins the conversation when it is delivered (`message_start` in `onEvent()`).
        //
        // `requestId` (pig's): a prompt whose answer never came — the connection dropped, the child
        // went away — may or may not have been taken, so sending the same text again sends the same
        // id, and a child that already took it answers `duplicate` rather than asking twice.
        requestId = tab.unsent?.text === text ? tab.unsent.requestId : randomHex();
        tab.unsent = null;
        // An input hook can own the entire external turn before answering `handled`.
        const { disposition } = await tab.rpc({ type: "prompt", message: text, images, streamingBehavior: followUp ? "followUp" : "steer", requestId }, 0);
        if (disposition === "started") tab.echoes++;
        if (disposition === "handled") {
          if (!wasRunning) tab.render(() => setRunningState(false));
          await tab.refreshState();
          // A user extension command may have replaced the session or moved its tree.
          // Read the resulting transcript, not the optimistic prompt from the old branch.
          if (text.trimStart().startsWith("/")) {
            optimisticBlock?.remove();
            await tab.loadMessages();
            refreshSidebar();
            return;
          }
          refreshSidebar();
        }
        if (disposition === "duplicate") {
          optimisticBlock?.remove();
          tab.refreshState();
        } else if (disposition === "queued") {
          optimisticBlock?.remove();
        } else if (!optimisticBlock) {
          tab.render(() => appendUserMessage(text, imgsToSend));
        }
      } catch (err) {
        optimisticBlock?.remove();
        // Refused by the child: nothing was taken, so the next send is a new request.
        if (!err.refused && requestId !== null) tab.unsent = { text, requestId };
        setRunningState(false);
        putBack(tab, typed, imgsToSend, filesToSend);
        appendErrorMessage(err.message || t("send_failed"));
      }
    }

    // ---- the queue, above the input — the TUI's `showQueue()` ------------------------------
    //
    // Each line says which queue it is in, because the two mean different things: `Steering:`
    // arrives after the tool that is running, `Follow-up:` after the turn. The way back out is
    // under them, as in the TUI: everything queued goes back into the input, in front of what
    // is being typed, and the turn carries on.
    const queuedBar = document.getElementById("queued-messages");

    function renderQueue() {
      const q = active?.queue || { steering: [], followUp: [] };
      const lines = [...q.steering.map((m) => ["Steering", m]), ...q.followUp.map((m) => ["Follow-up", m])];
      queuedBar.hidden = lines.length === 0;
      queuedBar.innerHTML = lines.map(([kind, m]) => `<div class="queued-line">${escapeHtml(kind)}: ${escapeHtml(m)}</div>`).join("")
        + (lines.length ? `<button type="button" class="queued-dequeue">↳ ${escapeHtml(t("queue_dequeue"))}</button>` : "");
    }

    async function takeQueueBack(tab) {
      let queued;
      try { queued = await tab.rpc({ type: "clear_queue" }); } catch (err) { return; }
      const texts = [...(queued.steering || []), ...(queued.followUp || [])];
      if (texts.length) prependDraft(tab, texts);
    }

    function prependDraft(tab, texts) {
      // Into the originating tab's draft, even if another is on screen by now.
      if (tab !== active) {
        tab.draft.text = [...texts, tab.draft.text].filter((x) => x.trim() !== "").join("\n\n");
        return;
      }
      promptInput.value = [...texts, promptInput.value].filter((x) => x.trim() !== "").join("\n\n");
      promptInput.dispatchEvent(new Event("input"));
      promptInput.focus();
    }

    queuedBar.addEventListener("click", (e) => {
      if (e.target.closest(".queued-dequeue") && active) takeQueueBack(active);
    });

    async function abortTurn() {
      // Stop means "stop whatever this tab is doing": a `!command` has no agent turn to abort.
      if (active?.bashRunning) {
        try { await active.rpc({ type: "abort_bash" }); } catch (err) {}
        return;
      }
      // As the TUI's Escape: what was queued comes back into the input instead of going with
      // the turn it was waiting for.
      if (active) await takeQueueBack(active);
      try { await active?.rpc({ type: "abort" }); } catch (err) {}
    }

    /**
     * Run a `!command` through the child's `bash` rpc command and draw it as a bash card.
     *
     * The card is registered under the rpc id *before* the command is sent (via `onId`), so
     * the first `bash_execution_update` event — which can arrive before the response — finds it. The
     * rpc has no timeout: `!` is "I am watching this", and the Stop button is how it ends.
     */
    async function runBangCommand(tab, command, remember) {
      if (tab.bashRunning) {
        appendErrorMessage(t("command_running"));
        return;
      }
      if (tab.ended || !tab.bound) {
        tab.subscribe();
        const until = Date.now() + 10000;
        while (!tab.bound && Date.now() < until) await new Promise((r) => setTimeout(r, 50));
        if (!tab.bound) { appendErrorMessage(t("agent_unreachable")); return; }
      }

      tab.render(() => {
        tab.emptyState?.remove(); tab.emptyState = null;
        chatScroll.querySelector(".empty-state-hero")?.remove();
      });

      const card = new ToolExecutionComponent({ toolCallId: "bang-" + Date.now(), toolName: "bash", arguments: { command }, presentation: { title: "$ " + command } });
      if (!remember) {
        const title = card.element.querySelector(".tool-header-title");
        if (title) title.textContent = "$$ " + command;
        card.element.title = t("bang_not_added");
      }
      tab.render(() => { chatScroll.appendChild(card.element); scrollToBottomIfNeeded(); });

      tab.bashRunning = true;
      tab.render(() => setRunningState(true));

      let rpcId = null;
      try {
        const data = await tab.rpc(
          { type: "bash", command, excludeFromContext: !remember },
          0,
          (id) => { rpcId = id; tab.bashCards.set(id, card); },
        );
        // `data` is upstream's BashResult: output, exitCode?, cancelled, truncated, fullOutputPath?.
        const details = {};
        if (data?.exitCode !== undefined && data.exitCode !== null) details.exitCode = data.exitCode;
        if (data?.cancelled) details.cancelled = true;
        if (data?.fullOutputPath) details.fullOutputPath = data.fullOutputPath;
        card.finish({
          result: { content: [{ type: "text", text: data?.output ?? "" }], details },
          presentation: data?.presentation,
          isError: !!data?.cancelled || (typeof data?.exitCode === "number" && data.exitCode !== 0),
        });
      } catch (err) {
        card.finish({ result: String(err?.message || err), isError: true });
      } finally {
        if (rpcId) tab.bashCards.delete(rpcId);
        tab.bashRunning = false;
        tab.render(() => { setRunningState(false); scrollToBottomIfNeeded(); });
      }
    }

    /** The active tab's state, refreshed — what the old page-wide `refreshState()` meant. */
    async function refreshState() {
      await active?.refreshState();
    }

    // ---- a hook asks ----------------------------------------------------------------------
    //
    // A tool is waiting for a reply. Neither a backdrop tap nor another question is an
    // answer. Keep each dialog until it is answered, expires or its owner goes away.
    const hookDialogs = new Map();

    // The answer goes to whoever asked: by default the child of the tab the dialog was opened for —
    // `openHookDialog` records it, because the person may have switched tabs since — and for an
    // extension panel's action, the server, which hands it to the action (`panels.js`).
    function replyTo(tab) {
      // Not `tab.rpc()`: that puts an id of its own on the command, and the answer's id is the question's.
      return (reply) => {
        if (!tab?.bound || !network.canSendInput()) return false;
        network.send({ type: "rpc_command", tabId: tab.id, command: { type: "extension_ui_response", ...reply } });
        return true;
      };
    }

    /**
     * A `schedule` call's confirmation as a card in the conversation, under the call: the Claude
     * app's "Claude wants to create a scheduled task". False when the question is not one — no
     * `schedule` call is waiting in the tab it came from — and the dialog is drawn instead.
     */
    function drawScheduleCard(req) {
      const tab = T() || active;
      if (!tab) return false;
      if (tab.scroller.querySelector(`.sc-card[data-req="${CSS.escape(req.id)}"]`)) return true;
      const call = [...(tab.toolCards?.values() || [])].reverse().find((c) => c.toolName === "schedule" && !c.isFinished && c.element.isConnected);
      if (!call) return false;
      const send = replyTo(tab);
      const card = scheduleConfirmCard({ call: { arguments: call.args }, req, answer: (yes) => send({ id: req.id, confirmed: yes }) });
      card.dataset.req = req.id;
      card.dataset.toolCallId = call.toolCallId;
      call.element.after(card);
      if (tab === active) scrollToBottomIfNeeded();
      return true;
    }

    function clearHookDialogs(tab) {
      for (const dialog of hookDialogs.values()) {
        if (dialog.tab === tab) dialog.close();
      }
      tab?.scroller.querySelectorAll(".sc-card[data-req]:not(.answered)").forEach(card => card.withdraw());
    }

    function openHookDialog(req, reply = null) {
      // The same question arriving again is not a second question.
      if (hookDialogs.has(req.id)) return;
      // A `schedule` call asking to go ahead is a card in the conversation, as the Claude app draws it.
      if (req.method === "confirm" && !reply && drawScheduleCard(req)) return;

      const el = document.createElement("div");
      el.className = "modal-backdrop hook-dialog";
      const tab = reply ? null : T();
      const send = reply ?? replyTo(tab);
      let countdown = null;
      const close = () => {
        clearInterval(countdown);
        hookDialogs.delete(req.id);
        leaveModalLayer(el);
        el.remove();
      };
      const answered = (answer) => {
        if (!isTopModal(el) || !network.canSendInput()) return;
        if (send({ id: req.id, ...answer }) !== false) close();
      };
      const cancel = () => answered(req.method === "confirm" ? { confirmed: false } : { cancelled: true });

      // The page's other dialogs' footer (`openModal()`): the hint on the left, the answers on the
      // right as `modal-btn`s, the one Enter gives filled in.
      const footer = (hint, buttons = "") => `<div class="modal-footer"><span class="hook-hint">${escapeHtml(t(hint))}</span>${buttons}</div>`;
      const pair = (no, yes) => `<button class="modal-btn" ${no[0]}>${escapeHtml(t(no[1]))}</button><button class="modal-btn primary" ${yes[0]}>${escapeHtml(t(yes[1]))}</button>`;
      let body = "";
      let foot = "";
      if (req.method === "confirm") {
        body = `<div class="hook-message">${escapeHtml(req.message || "")}</div>`;
        foot = footer("hook_hint_confirm", pair(["data-no", "hook_no"], ["data-yes autofocus", "hook_yes"]));
      } else if (req.method === "select") {
        body = `<div>${(req.options || []).map((o, i) => `<div class="hook-option" data-i="${i}">${escapeHtml(o)}</div>`).join("")}</div>`;
        foot = footer("hook_hint_select", `<button class="modal-btn" data-cancel>${escapeHtml(t("cancel"))}</button>`);
      } else if (req.method === "input") {
        body = `<input class="hook-input" placeholder="${escapeHtml(req.placeholder || "")}" autofocus>`;
        foot = footer("hook_hint_input", pair(["data-cancel", "cancel"], ["data-ok", "hook_ok"]));
      } else if (req.method === "editor") {
        body = `<textarea class="hook-editor" autofocus>${escapeHtml(req.prefill || "")}</textarea>`;
        foot = footer("hook_hint_editor", pair(["data-cancel", "cancel"], ["data-ok", "hook_submit"]));
      } else {
        return;
      }

      const title = req.title || t("hook_asks");
      let remaining = timeoutSeconds(req);
      el.innerHTML = `<div class="modal"><div class="modal-header"><span class="hook-title">${escapeHtml(remaining === null ? title : countdownTitle(title, remaining))}</span></div><div class="modal-body">${body}</div>${foot}</div>`;
      document.body.appendChild(el);
      hookDialogs.set(req.id, { tab, el, close, cancel });
      enterModalLayer(el);
      // `TerminalUi::countdown()`: the heading counts down, and at zero the dialog goes. The child
      // has given up on it by then (`RpcUi` withdraws the question), so nothing is sent back.
      if (remaining !== null) {
        const heading = el.querySelector(".hook-title");
        countdown = setInterval(() => {
          remaining--;
          if (remaining <= 0) { close(); return; }
          heading.textContent = countdownTitle(title, remaining);
        }, 1000);
      }
      el.querySelector("[data-cancel]")?.addEventListener("click", cancel);

      if (req.method === "confirm") {
        el.querySelector("[data-yes]").addEventListener("click", () => answered({ confirmed: true }));
        el.querySelector("[data-no]").addEventListener("click", cancel);
        // Native Enter activates the focused button, including No after a keyboard Tab.
        el.querySelector("[data-yes]").focus();
      } else if (req.method === "select") {
        const opts = [...el.querySelectorAll(".hook-option")];
        let at = 0;
        const focus = () => opts.forEach((o, i) => o.classList.toggle("focus", i === at));
        focus();
        opts.forEach((o) => o.addEventListener("click", () => answered({ value: req.options[+o.dataset.i] })));
        el.tabIndex = -1; el.focus();
        el.onkeydown = (e) => {
          if (e.target !== el) return;
          if (e.key === "ArrowDown") { at = Math.min(opts.length - 1, at + 1); focus(); e.preventDefault(); }
          else if (e.key === "ArrowUp") { at = Math.max(0, at - 1); focus(); e.preventDefault(); }
          else if (e.key === "Enter" && opts.length) answered({ value: req.options[at] });
        };
      } else {
        const field = el.querySelector(".hook-input, .hook-editor");
        field.focus();
        el.querySelector("[data-ok]").addEventListener("click", () => answered({ value: field.value }));
        field.onkeydown = (e) => {
          if (e.isComposing || e.keyCode === 229) return;
          if (e.key === "Enter" && (req.method === "input" || e.ctrlKey || e.metaKey)) { e.preventDefault(); answered({ value: field.value }); }
        };
      }
    }

    function onHookUiRequest(req) {
      // An extension's `$ctx->ui->systemNotify()`: for someone looking elsewhere (`attention.js`).
      if (req.method === "systemNotify") {
        const tab = T();
        notifyAway({ title: req.title || "pig", body: req.body || "", pushed: req.pushed === true, onOpen: tab ? () => openTab(tab) : null });
        return;
      }
      if (req.method === "notify") {
        const tab = T();
        if (tab && !tab.messagesLoaded) tab.earlyNotices.push(req); else drawNotify(req);
        return;
      }
      // The input of the tab whose extension asked, on screen or not (`Tab.draft`).
      if (req.method === "set_editor_text") {
        if (T() === active) { promptInput.value = req.text || ""; resizePrompt(); } else T().draft.text = req.text || "";
        return;
      }
      // pig's own: an extension's `setTheme()`. The page has one theme, so every tab changes, and
      // `onThemeApplied` tells each tab's child. A name the page does not have changes nothing.
      if (req.method === "setTheme") { if (hasTheme(req.theme)) applyTheme(req.theme); return; }
      const tab = T();
      const changed = applyHookRequest(tab.hook, req);
      if (changed !== null) {
        if (tab === active) {
          drawHookChrome(tab);
          if (changed === "statuses" && tab.state) applyState(tab.state);
        }
        return;
      }
      openHookDialog(req);
    }

    /** `TerminalUi::notify()`: all three levels are lines in the transcript. */
    function drawNotify(req) {
      const kind = notifyKind(req);
      if (kind === "error") appendErrorMessage(req.message || "");
      else if (kind === "warning") appendWarningMessage(req.message || "");
      else appendNoticeMessage(req.message || "");
    }

    // The widgets above and below the prompt, the status in the footer line, the page title:
    // what `TerminalUi` draws around its editor, from the active tab's extensions.
    const hookWidgetsAbove = document.getElementById("hook-widgets-above");
    const hookWidgetsBelow = document.getElementById("hook-widgets-below");
    const pageTitle = document.title;
    /** The active tab's statuses as HTML, drawn ahead of the numbers by `applyState()`. */
    let hookStatus = "";
    onThemeApplied((theme) => { for (const tab of tabs) tab.tellTheme(theme); });
    function drawHookChrome(tab) {
      for (const [el, placement] of [[hookWidgetsAbove, "above"], [hookWidgetsBelow, "below"]]) {
        if (!el) continue;
        const widgets = widgetsAt(tab.hook, placement);
        el.innerHTML = widgets.map((w) => `<div class="hook-widget" data-key="${escapeHtml(w.key)}">${w.lines.map(ansiToHtml).join("\n")}</div>`).join("");
        el.hidden = widgets.length === 0;
      }
      hookStatus = statusHtml(tab.hook);
      document.title = tab.hook.title ?? pageTitle;
      workspace?.render(tab);
    }

    document.addEventListener("keydown", (e) => {
      // The key is this dialog's alone: a panel under it must not close with it.
      if (e.key !== "Escape" || e.defaultPrevented || e.isComposing || e.keyCode === 229 || e.repeat) return;
      for (const dialog of hookDialogs.values()) {
        if (!isTopModal(dialog.el)) continue;
        e.preventDefault();
        e.stopPropagation();
        dialog.cancel();
        break;
      }
    });

    // ---- the extensions' panels ----------------------------------------------------------
    //
    // An entry each in the sidebar's Extensions group (`panels.js`); an action may change what a
    // conversation can use — an account switched — so the active tab is asked again after one.
    // A panel's action runs on the server over the WebSocket, so what it asks (`$ui->confirm()`…)
    // is drawn here as a hook's question is, and answered back to it; what it tells (`notify()`)
    // goes to the panel. One entry per action still running, by request id.
    const panelRuns = new Map();
    network.addMessageListener((m) => {
      const run = m.requestId ? panelRuns.get(m.requestId) : null;
      if (!run) return;
      if (m.type === "panel_ui" && m.request) {
        if (m.request.method === "notify") run.onNotice(m.request);
        else openHookDialog(m.request, (reply) => network.send({ type: "panel_ui_response", requestId: m.requestId, reply }));
      } else if (m.type === "panel_result") {
        panelRuns.delete(m.requestId);
        run.resolve(m);
      }
    });
    network.addCloseListener(() => {
      clearHookDialogs(null); // Panel actions end with the socket; a tab's child survives.
      for (const [id, run] of panelRuns) run.resolve({ ok: false, error: t("panel_unreachable") });
      panelRuns.clear();
    });
    function actOnPanel(panel, action, args, locale, onNotice) {
      return new Promise((resolve) => {
        const requestId = "panel-" + Date.now().toString(36) + "-" + Math.random().toString(36).slice(2, 10);
        panelRuns.set(requestId, { resolve, onNotice });
        network.send({ type: "panel_action", requestId, panel, action, args, locale });
      });
    }
    const panels = createPanels({ openModal, t, locale: () => currentLocale, act: actOnPanel, onChanged: () => refreshState() });
    /** The `/` list's rows beyond the built-ins: the panels' commands, then the conversation's own. */
    function extraCommands(tab) {
      const own = panels.commands();
      const names = new Set(own.map((c) => c.name));
      return [...own, ...(tab?.commands ?? []).filter((c) => !names.has(c.name))];
    }
    async function loadPanels() {
      await panels.load();
      if (active) slashAutocomplete?.setExtraCommands(extraCommands(active));
    }

    if (themeBtn) {
      themeBtn.addEventListener("click", openThemeModal);
    }

    if (langBtn) {
      langBtn.addEventListener("click", openLangModal);
    }

    // The header's ⋯ menu
    const moreMenuBtn = document.getElementById("more-menu-btn");
    const moreMenuDropdown = document.getElementById("more-menu-dropdown");
    const moreThemeBtn = document.getElementById("more-theme-btn");
    const moreLangBtn = document.getElementById("more-lang-btn");

    function toggleMoreMenu(show) {
      if (!moreMenuDropdown) return;
      const willShow = (typeof show === "boolean") ? show : (moreMenuDropdown.style.display === "none");
      moreMenuDropdown.style.display = willShow ? "flex" : "none";
    }

    if (moreMenuBtn) {
      moreMenuBtn.addEventListener("click", (e) => {
        e.stopPropagation();
        toggleMoreMenu();
      });
    }
    // Whatever was picked — an entry here or an extension's panel (`panels.js`) — the menu closes.
    moreMenuDropdown?.addEventListener("click", (e) => {
      if (e.target.closest(".more-dropdown-item")) toggleMoreMenu(false);
    });

    if (moreThemeBtn) {
      moreThemeBtn.addEventListener("click", (e) => {
        e.stopPropagation();
        toggleMoreMenu(false);
        openThemeModal();
      });
    }

    // API keys (`/api/keys`): every provider a key can be typed in for, what it has now, and a
    // field to store or replace one. Opened from the ⋯ menu, and by itself when no model has a key
    // (`loadModels()`), because then nothing in the page can answer.
    async function openKeysModal(noModels = false) {
      let providers;
      try {
        providers = (await fetchJson("/api/keys", t("what_keys"))).providers;
      } catch (err) {
        pigUnreachable(t("what_keys"), err);
        return;
      }

      const stateText = (p) => ({
        stored: t("key_stored"),
        oauth: t("key_oauth"),
        env: t("key_env", { env: p.env.join(", ") }),
      })[p.state] || t("key_none");

      const post = async (path, body) => {
        const res = await apiFetch(path, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
        providers = data.providers;
      };

      openModal({
        title: t("api_keys"),
        bodyHtml: `
          <div style="display:flex; flex-direction:column; gap:10px;">
            ${noModels ? `<div style="color:var(--color-text-secondary); font-size:var(--text-base);">${escapeHtml(t("keys_none_hint"))}</div>` : ""}
            <select class="select-pill select-wide" id="key-provider"></select>
            <div id="key-provider-hint" style="color:var(--color-dim); font-size:var(--text-sm);"></div>
            <input class="modal-input" id="key-value" type="password" autocomplete="off" placeholder="${escapeHtml(t("key_placeholder"))}">
            <div id="key-error" style="color:var(--color-error); font-size:var(--text-sm);" hidden></div>
            <div class="modal-section">${escapeHtml(t("keys_configured"))}</div>
            <div id="key-list" class="key-list"></div>
          </div>
        `,
        confirmText: t("save"),
        cancelText: t("close"),
        onOpen: (modalEl) => {
          const select = modalEl.querySelector("#key-provider");
          const hint = modalEl.querySelector("#key-provider-hint");
          const input = modalEl.querySelector("#key-value");
          const error = modalEl.querySelector("#key-error");
          const list = modalEl.querySelector("#key-list");
          const say = (text) => { error.hidden = !text; error.textContent = text || ""; };

          const showHint = () => {
            const p = providers.find((x) => x.id === select.value);
            hint.textContent = p ? stateText(p) : "";
            // A subscription is signed in from the terminal; a key typed here would sign it out.
            input.disabled = p?.state === "oauth";
          };

          const render = () => {
            // What is chosen stays chosen; the first time, the provider picked under the input,
            // then the first one with a key, then the first.
            const pick = (id) => (providers.some((p) => p.id === id) ? id : null);
            const chosen = pick(select.value) ?? pick(providerSelect.value)
              ?? providers.find((p) => p.state !== "none")?.id ?? providers[0]?.id;
            select.innerHTML = "";
            for (const p of providers) {
              const opt = document.createElement("option");
              opt.value = p.id;
              opt.textContent = p.state === "none" ? p.id : `${p.id} (${t("keys_configured")})`;
              select.appendChild(opt);
            }
            if (chosen) select.value = chosen;
            showHint();

            list.innerHTML = "";
            const configured = providers.filter((p) => p.state !== "none");
            if (configured.length === 0) {
              list.innerHTML = `<div style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("keys_empty"))}</div>`;
            }
            for (const p of configured) {
              // Every row is one height (`.key-row`), so a row with a Delete button sits as the others do.
              const row = document.createElement("div");
              row.className = "key-row";
              row.innerHTML = `<span class="key-row-name">${escapeHtml(p.id)} <span class="key-row-state">${escapeHtml(stateText(p))}</span></span>`;
              if (p.state === "stored") {
                const remove = document.createElement("button");
                remove.className = "mini-btn danger";
                remove.textContent = t("delete");
                remove.addEventListener("click", async () => {
                  try {
                    await post("/api/keys/remove", { provider: p.id });
                    say("");
                    render();
                    loadModels();
                  } catch (err) { say(err.message); }
                });
                row.appendChild(remove);
              }
              list.appendChild(row);
            }
          };

          enhanceSelect(select, { floating: true, title: t("provider"), search: "search_provider" });
          select.addEventListener("change", () => { say(""); showHint(); });
          modalEl._keys = { select, input, say, render };
          render();
          input.focus();
        },
        onConfirm: async (modalEl) => {
          const { select, input, say } = modalEl._keys;
          const key = input.value.trim();
          if (!key) return true;
          try {
            await post("/api/keys/set", { provider: select.value, key });
          } catch (err) {
            say(err.message);
            return false;
          }
          await loadModels();
          return true;
        },
      });
    }
    document.getElementById("more-keys-btn")?.addEventListener("click", (e) => {
      e.stopPropagation();
      toggleMoreMenu(false);
      openKeysModal();
    });

    // Who is logged in (`/api/login/state`). With accounts (sessions kept in a database) what is the
    // server's — the API keys, the SSH nodes, the accounts — is an admin's, and the menu shows each
    // person only what they may use; the server refuses the rest anyway (`AdminMiddleware`).
    let me = { accounts: false, admin: true, name: "" };
    const meReady = (async () => {
      try {
        const state = await (await fetch("/api/login/state", { cache: "no-store" })).json();
        me = { accounts: state.accounts === true, admin: state.user?.admin !== false, name: state.user?.name || "" };
      } catch {}
      const notAdmin = me.accounts && !me.admin;
      for (const id of ["more-keys-btn", "nodes-btn", "more-nodes-btn"]) {
        const item = document.getElementById(id);
        if (item) item.hidden = notAdmin;
      }
      const accountsItem = document.getElementById("more-accounts-btn");
      if (accountsItem) accountsItem.hidden = !(me.accounts && me.admin);
    })();

    // The accounts (`/api/accounts`), an admin's: who may log in, who else is an admin, and where
    // each one's tools run — this machine, or a container of their own (docs/dev/design/storage.md,
    // phase 4). Nothing of anybody's conversations is here: those are theirs.
    async function openAccountsModal() {
      let accounts = [];
      const call = async (path, body) => {
        const res = await apiFetch(path, body === undefined ? undefined : { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || `HTTP ${res.status}`);
        accounts = data.accounts;
      };
      try {
        await call("/api/accounts");
      } catch (err) {
        pigUnreachable(t("accounts"), err);
        return;
      }

      const runtimeOptions = (chosen) => ["docker", "ssh", "host"]
        .map((r) => `<option value="${r}"${r === chosen ? " selected" : ""}>${escapeHtml(t(`runtime_${r}`))}</option>`).join("");

      openModal({
        title: t("accounts"),
        width: "560px",
        bodyHtml: `
          <div style="display:flex; flex-direction:column; gap:10px;">
            <div class="modal-section">${escapeHtml(t("accounts_add"))}</div>
            <input class="modal-input" id="account-name" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="${escapeHtml(t("account_name"))}">
            <input class="modal-input" id="account-password" type="password" autocomplete="new-password" placeholder="${escapeHtml(t("account_password"))}">
            <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
              <select class="select-pill" id="account-runtime">${runtimeOptions("docker")}</select>
              <label style="display:flex; align-items:center; gap:6px; font-size:var(--text-base);"><input type="checkbox" id="account-admin"> ${escapeHtml(t("account_admin"))}</label>
            </div>
            <div style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("account_runtime_hint"))}</div>
            <div id="account-error" style="color:var(--color-error); font-size:var(--text-sm);" hidden></div>
            <div class="modal-section">${escapeHtml(t("accounts"))}</div>
            <div id="account-list" style="display:flex; flex-direction:column; gap:6px;"></div>
          </div>
        `,
        confirmText: t("accounts_add"),
        cancelText: t("close"),
        onOpen: (modalEl) => {
          attachSelectSheet(modalEl.querySelector("#account-runtime"), { title: t("account_runtime") });
          const error = modalEl.querySelector("#account-error");
          const list = modalEl.querySelector("#account-list");
          const say = (text) => { error.hidden = !text; error.textContent = text || ""; };
          const change = async (path, body) => {
            try {
              await call(path, body);
              say("");
            } catch (err) { say(err.message); }
            render();
          };

          const render = () => {
            list.innerHTML = "";
            for (const a of accounts) {
              const row = document.createElement("div");
              row.style.cssText = "display:flex; align-items:center; gap:8px; font-size:var(--text-base); flex-wrap:wrap;";
              const you = a.name === me.name ? ` <span style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("account_you"))}</span>` : "";
              row.innerHTML = `
                <span style="flex:1; min-width:120px;">${escapeHtml(a.name)}${you}</span>
                <select class="select-pill">${runtimeOptions(a.runtime)}</select>
                <label style="display:flex; align-items:center; gap:4px; font-size:var(--text-sm);"><input type="checkbox"${a.admin ? " checked" : ""}> ${escapeHtml(t("account_admin"))}</label>
              `;
              const runtime = row.querySelector("select");
              attachSelectSheet(runtime, { title: `${t("account_runtime")} · ${a.name}` });
              runtime.addEventListener("change", (e) => change("/api/accounts/update", { name: a.name, runtime: e.target.value }));
              row.querySelector("input[type=checkbox]").addEventListener("change", (e) => change("/api/accounts/update", { name: a.name, admin: e.target.checked }));

              const reset = document.createElement("button");
              reset.className = "mini-btn";
              reset.textContent = t("account_reset_password");
              reset.addEventListener("click", () => openModal({
                title: `${t("account_reset_password")} · ${a.name}`,
                bodyHtml: `<input class="modal-input" id="account-new-password" type="password" autocomplete="new-password" placeholder="${escapeHtml(t("account_password"))}">
                  <div id="account-new-error" style="color:var(--color-error); font-size:var(--text-sm); margin-top:8px;" hidden></div>`,
                confirmText: t("save"),
                cancelText: t("cancel"),
                onOpen: (inner) => inner.querySelector("#account-new-password").focus(),
                onConfirm: async (inner) => {
                  try {
                    await call("/api/accounts/password", { name: a.name, password: inner.querySelector("#account-new-password").value });
                  } catch (err) {
                    const e = inner.querySelector("#account-new-error");
                    e.hidden = false;
                    e.textContent = err.message;
                    return false;
                  }
                  render();
                  if (a.name === me.name) location.replace("/login");
                  return true;
                },
              }));
              row.appendChild(reset);

              // Where an SSH account connects (`SshSandbox`): host, port, user, a key on this
              // server, and the folder there its conversations start in.
              if (a.runtime === "ssh") {
                const connection = document.createElement("button");
                connection.className = "mini-btn";
                connection.textContent = a.ssh ? `${t("account_ssh")} · ${a.ssh.user}@${a.ssh.host}` : `${t("account_ssh")} · ${t("account_ssh_unset")}`;
                connection.addEventListener("click", () => openSshModal(a));
                row.insertBefore(connection, reset);
              }

              // Folders of this machine a Docker account may work in too, mounted in its container
              // at the same path (`DockerSandbox`). Changed here, saved together.
              if (a.runtime === "docker") {
                const folders = document.createElement("button");
                folders.className = "mini-btn";
                folders.textContent = (a.folders || []).length ? `${t("account_folders")} · ${a.folders.length}` : t("account_folders");
                folders.addEventListener("click", () => openFoldersModal(a));
                row.insertBefore(folders, reset);
              }

              const remove = document.createElement("button");
              remove.className = "mini-btn danger";
              remove.textContent = t("delete");
              remove.addEventListener("click", () => openModal({
                title: t("delete"),
                bodyHtml: `<div>${escapeHtml(t("account_remove_confirm", { name: a.name }))}</div>`,
                confirmText: t("delete"),
                cancelText: t("cancel"),
                isDanger: true,
                onConfirm: async () => {
                  await change("/api/accounts/remove", { name: a.name });
                  if (a.name === me.name && !accounts.some((x) => x.name === me.name)) location.replace("/login");
                  return true;
                },
              }));
              row.appendChild(remove);
              list.appendChild(row);
            }
          };

          const openSshModal = (a) => {
            const now = a.ssh || { host: "", port: 22, user: "", key: "", workspace: "" };
            const field = (id, label, value, placeholder) => `
              <label style="display:flex; flex-direction:column; gap:4px; font-size:var(--text-sm); color:var(--color-dim);">${escapeHtml(label)}
                <input class="modal-input" id="${id}" autocomplete="off" autocapitalize="off" spellcheck="false" value="${escapeHtml(String(value ?? ""))}" placeholder="${escapeHtml(placeholder)}">
              </label>`;
            openModal({
              title: `${t("account_ssh")} · ${a.name}`,
              width: "520px",
              bodyHtml: `
                <div style="display:flex; flex-direction:column; gap:10px;">
                  <div style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("account_ssh_hint"))}</div>
                  <div style="display:flex; gap:8px;">
                    <div style="flex:1;">${field("account-ssh-host", t("account_ssh_host"), now.host, "10.0.0.5")}</div>
                    <div style="width:90px;">${field("account-ssh-port", t("account_ssh_port"), now.port, "22")}</div>
                  </div>
                  ${field("account-ssh-user", t("account_ssh_user"), now.user, "bob")}
                  ${field("account-ssh-key", t("account_ssh_key"), now.key, "/home/pig/.ssh/id_ed25519")}
                  ${field("account-ssh-workspace", t("account_ssh_workspace"), now.workspace, "/home/bob/work")}
                  <div style="display:flex; align-items:center; gap:8px;">
                    <button class="mini-btn" id="account-ssh-test">${escapeHtml(t("account_ssh_test"))}</button>
                    <span id="account-ssh-result" style="font-size:var(--text-sm);"></span>
                  </div>
                  <div id="account-ssh-error" style="color:var(--color-error); font-size:var(--text-sm);" hidden></div>
                </div>
              `,
              confirmText: t("save"),
              cancelText: t("cancel"),
              onOpen: (inner) => {
                const value = (id) => inner.querySelector(`#account-ssh-${id}`).value.trim();
                const result = inner.querySelector("#account-ssh-result");
                const error = inner.querySelector("#account-ssh-error");
                inner._save = async () => {
                  error.hidden = true;
                  try {
                    await call("/api/accounts/ssh", {
                      name: a.name,
                      ssh: { host: value("host"), port: value("port") || "22", user: value("user"), key: value("key"), workspace: value("workspace") },
                    });
                  } catch (err) {
                    error.hidden = false;
                    error.textContent = err.message;
                    return false;
                  }
                  return true;
                };
                // Saved first, then tried: what is tested is what the account will use.
                inner.querySelector("#account-ssh-test").addEventListener("click", async () => {
                  result.style.color = "var(--color-dim)";
                  result.textContent = t("account_ssh_testing");
                  if (!(await inner._save())) {
                    result.textContent = "";
                    return;
                  }
                  render();
                  try {
                    const res = await apiFetch("/api/accounts/check", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ name: a.name }) });
                    const data = await res.json();
                    result.style.color = data.reachable ? "var(--color-success)" : "var(--color-error)";
                    result.textContent = data.reachable ? t("account_ssh_ok") : (data.error || `HTTP ${res.status}`);
                  } catch (err) {
                    result.style.color = "var(--color-error)";
                    result.textContent = err.message;
                  }
                });
                inner.querySelector("#account-ssh-host").focus();
              },
              onConfirm: async (inner) => {
                if (!(await inner._save())) return false;
                say("");
                render();
                return true;
              },
            });
          };

          const openFoldersModal = (a) => {
            let kept = (a.folders || []).map((f) => ({ ...f }));
            openModal({
              title: `${t("account_folders")} · ${a.name}`,
              width: "560px",
              bodyHtml: `
                <div style="display:flex; flex-direction:column; gap:10px;">
                  <div style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("account_folders_hint"))}</div>
                  <div id="account-folder-list" style="display:flex; flex-direction:column; gap:6px;"></div>
                  <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <input class="modal-input" id="account-folder-path" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="/srv/projects/site" style="flex:1; min-width:200px;">
                    <label style="display:flex; align-items:center; gap:4px; font-size:var(--text-sm);"><input type="checkbox" id="account-folder-readonly"> ${escapeHtml(t("account_folder_readonly"))}</label>
                    <button class="mini-btn" id="account-folder-add">${escapeHtml(t("account_folder_add"))}</button>
                  </div>
                  <div id="account-folder-error" style="color:var(--color-error); font-size:var(--text-sm);" hidden></div>
                </div>
              `,
              confirmText: t("save"),
              cancelText: t("cancel"),
              onOpen: (inner) => {
                const listEl = inner.querySelector("#account-folder-list");
                const path = inner.querySelector("#account-folder-path");
                const draw = () => {
                  listEl.innerHTML = kept.length ? "" : `<div style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(t("account_folders_none"))}</div>`;
                  kept.forEach((f, i) => {
                    const item = document.createElement("div");
                    item.style.cssText = "display:flex; align-items:center; gap:8px; font-size:var(--text-base);";
                    item.innerHTML = `
                      <span style="flex:1; min-width:0; overflow-wrap:anywhere; font-family:var(--font-mono);">${escapeHtml(f.path)}</span>
                      <label style="display:flex; align-items:center; gap:4px; font-size:var(--text-sm);"><input type="checkbox"${f.readonly ? " checked" : ""}> ${escapeHtml(t("account_folder_readonly"))}</label>
                      <button class="mini-btn danger">${escapeHtml(t("delete"))}</button>
                    `;
                    item.querySelector("input").addEventListener("change", (e) => { f.readonly = e.target.checked; });
                    item.querySelector("button").addEventListener("click", () => { kept.splice(i, 1); draw(); });
                    listEl.appendChild(item);
                  });
                };
                const add = () => {
                  const value = path.value.trim();
                  if (!value) return;
                  kept = [...kept.filter((f) => f.path !== value), { path: value, readonly: inner.querySelector("#account-folder-readonly").checked }];
                  path.value = "";
                  draw();
                  path.focus();
                };
                inner.querySelector("#account-folder-add").addEventListener("click", add);
                path.addEventListener("keydown", (e) => {
                  if (e.key === "Enter") { e.preventDefault(); e.stopPropagation(); add(); }
                });
                draw();
                path.focus();
              },
              onConfirm: async (inner) => {
                // What is still typed and not added is added: nobody means to lose it.
                const typed = inner.querySelector("#account-folder-path").value.trim();
                const folders = typed ? [...kept, { path: typed, readonly: inner.querySelector("#account-folder-readonly").checked }] : kept;
                try {
                  await call("/api/accounts/folders", { name: a.name, folders });
                } catch (err) {
                  const e = inner.querySelector("#account-folder-error");
                  e.hidden = false;
                  e.textContent = err.message;
                  return false;
                }
                say("");
                render();
                return true;
              },
            });
          };

          modalEl._accounts = { say, render };
          render();
          modalEl.querySelector("#account-name").focus();
        },
        onConfirm: async (modalEl) => {
          const { say, render } = modalEl._accounts;
          const name = modalEl.querySelector("#account-name");
          const password = modalEl.querySelector("#account-password");
          if (!name.value.trim()) return true;
          try {
            await call("/api/accounts/add", {
              name: name.value.trim(),
              password: password.value,
              runtime: modalEl.querySelector("#account-runtime").value,
              admin: modalEl.querySelector("#account-admin").checked,
            });
          } catch (err) {
            say(err.message);
            return false;
          }
          say("");
          name.value = "";
          password.value = "";
          render();
          name.focus();
          return false;
        },
      });
    }
    document.getElementById("more-accounts-btn")?.addEventListener("click", (e) => {
      e.stopPropagation();
      toggleMoreMenu(false);
      openAccountsModal();
    });

    // Logging out (`WebLogin`): the session ends on the server, and the page goes to the login.
    async function logOut() {
      try { await fetch("/api/logout", { method: "POST" }); } catch {}
      location.replace("/login");
    }
    document.getElementById("more-logout-btn")?.addEventListener("click", (e) => {
      e.stopPropagation();
      toggleMoreMenu(false);
      logOut();
    });

    if (moreLangBtn) {
      moreLangBtn.addEventListener("click", (e) => {
        e.stopPropagation();
        toggleMoreMenu(false);
        openLangModal();
      });
    }

    document.addEventListener("click", (e) => {
      if (activeSessionDropdown) {
        if (!activeSessionDropdown.menu.contains(e.target) && !activeSessionDropdown.btn.contains(e.target)) {
          closeSessionDropdown();
        }
      }
      if (moreMenuDropdown && moreMenuDropdown.style.display !== "none") {
        if (!moreMenuDropdown.contains(e.target) && !moreMenuBtn.contains(e.target)) {
          toggleMoreMenu(false);
        }
      }
    });

    window.addEventListener("scroll", (e) => {
      if (activeSessionDropdown && !activeSessionDropdown.menu.contains(e.target)) {
        closeSessionDropdown();
      }
    }, true);
    window.addEventListener("resize", closeSessionDropdown);
    document.addEventListener("keydown", (e) => {
      if (e.key !== "Escape" || e.defaultPrevented || e.isComposing || e.keyCode === 229 || !activeSessionDropdown) return;
      e.preventDefault();
      closeSessionDropdown();
    });

    // An unused Enter puts the cursor back where typing happens: in the open terminal or the prompt.
    // A focused control, dialog, menu, HUD or lightbox keeps its Enter.
    document.addEventListener("keydown", (e) => {
      if (e.key !== "Enter" || e.defaultPrevented || e.repeat || e.isComposing || e.keyCode === 229
        || e.shiftKey || e.altKey || e.metaKey || e.ctrlKey) return;
      const target = e.target instanceof Element ? e.target : null;
      if (target?.closest("input, textarea, select, button, a[href], summary, [contenteditable], [role='button'], [tabindex]")) return;
      if (chatShortcutBlocked()) return;
      if (webTerminal.isOpen) {
        if (webTerminal.focusFromEnter()) e.preventDefault();
        return;
      }
      e.preventDefault();
      promptInput.focus();
      const end = promptInput.value.length;
      promptInput.setSelectionRange(end, end);
    });

    // ---- session tabs -------------------------------------------------------------------
    //
    // ---- the tab bar -----------------------------------------------------------------------
    //
    // A tab is a `Tab` above: a conversation with a child process of its own. `localStorage`
    // keeps which ones were open (directory + file), so a reload reopens them; the children
    // are the server's and survive the reload for `IDLE_TTL`, which is why a reopened tab is
    // usually the same process and not a cold start.
    const sessionTabs = document.getElementById("session-tabs");
    const TABS_KEY = "pig-session-tabs:" + location.host;
    let serverCwd = null;

    function saveTabs() {
      try {
        localStorage.setItem(TABS_KEY, JSON.stringify({
          active: active && !active.incognito ? active.key : null,
          // Not a private one: like an incognito window, it is gone once the page is.
          tabs: tabs.filter((t) => !t.incognito).map((t) => ({ cwd: t.cwd, sessionFile: t.sessionFile, name: t.name, opening: t.opening })),
        }));
      } catch (e) {}
    }

    function tabLabel(tab) {
      // Not the filename: a UUID is not a label anybody can tell from the next one.
      const fallback = __t(tab.incognito ? "tab_private_session" : "tab_new_session");
      const raw = tab.name || tab.opening || fallback;
      return cleanSessionTitle(raw) || fallback;
    }

    /** Make `tab` the one on screen. */
    function openTab(tab) {
      scheduledPages?.close();
      if (!tabs.includes(tab)) tabs.push(tab);
      if (active && active !== tab) {
        active.scroller.hidden = true;
        active.draft.text = promptInput.value;
      }
      if (active !== tab) {
        // Each tab its own input: what was typed and attached in it comes back with it.
        promptInput.value = tab.draft.text;
        pendingImages = tab.draft.images;
        pendingFiles = tab.draft.files;
        uploadingFiles = tab.draft.uploads;
        resizePrompt();
        renderPendingImages();
      }
      active = tab;
      tab.scroller.hidden = false;
      if (tab.textDirty) tab.flushText();
      if (tab.olderMessages && !tab.needsMessages) backfill(tab, 0);
      if (!tab.bound) tab.subscribe();
      else {
        if (tab.needsMessages) tab.loadMessages();
        if (tab.commands.length === 0) tab.loadCommands();
        if (!tab.resources) tab.loadResources();
      }

      // Show friendly EmptyState if tab has no messages yet — but not for a conversation that is
      // only still loading: the welcome screen over a long one's file, for as long as its process
      // took to read it, looked like a conversation that had lost everything. `renderMessages()`
      // replaces this either way.
      if (tab.scroller.children.length === 0 && !tab.emptyState) {
        if (tab.sessionFile && !tab.messagesLoaded) {
          const waiting = document.createElement("div");
          waiting.className = "chat-loading";
          waiting.textContent = t("loading_session");
          tab.scroller.appendChild(waiting);
        } else {
          tab.emptyState = new EmptyState((prompt) => {
            promptInput.value = prompt;
            promptInput.focus();
          });
          tab.scroller.appendChild(tab.emptyState.element);
        }
      }

      applyActiveTabToChrome();
      saveTabs();
      renderTabs();
      // The scroller was hidden, so its scroll position is whatever it was; a tab you come back
      // to that was following its turn should still be at the bottom.
      if (!tab.userScrolledUp) {
        tab.scroller.scrollTop = tab.scroller.scrollHeight;
        tab.lastScrollTop = tab.scroller.scrollTop;
      }
      scrollBottomBtn.style.display = tab.userScrolledUp ? "flex" : "none";
      autoFocus(promptInput);
    }

    /** Find the tab on `cwd`/`sessionFile`, or open one. */
    function openOrFocus(cwd, sessionFile) {
      const found = tabs.find((t) => t.cwd === cwd && t.sessionFile && t.sessionFile === sessionFile);
      openTab(found || new Tab(cwd, sessionFile));
    }
    // A notification the server pushed (`sw.js`) names the conversation it was about, by its path.
    onPushOpen((cwd, sessionFile) => openOrFocus(cwd, sessionFile.split("/").pop()));

    // The strip scrolls sideways when the tabs do not fit (a swipe, a trackpad, or the wheel — see
    // below). Redrawing it empties it, which puts it back at the start, so the scroll is carried
    // over; and when the active tab changes, it is brought into view — only then, because the strip
    // is redrawn on every turn's start and end, and someone scrolled left to close an old tab
    // should not be thrown back to the live one.
    let revealedTab = null;
    function renderTabs() {
      const scrolled = sessionTabs.scrollLeft;
      sessionTabs.innerHTML = "";
      for (const t of tabs) {
        const el = document.createElement("div");
        const isActive = t === active;
        el.className = "session-tab" + (isActive ? " active" : "") + (t.isRunning ? " working" : "") + (t.ended ? " ended" : "") + (t.incognito ? " incognito" : "");
        el.title = (t.cwd ? t.cwd + "\n" : "") + (t.incognito ? __t("incognito") : (t.sessionFile || "")) + (t.ended ? "\n(agent exited)" : "");
        const label = document.createElement("span");
        label.className = "session-tab-label";
        label.textContent = tabLabel(t);
        const close = document.createElement("span");
        close.className = "session-tab-close";
        close.textContent = "×";
        close.title = __t("close_tab"); // `t` is the tab here
        close.addEventListener("click", (e) => { e.stopPropagation(); closeTab(t); });
        el.appendChild(label);
        el.appendChild(close);
        el.addEventListener("click", () => { if (!isActive) openTab(t); else scheduledPages?.close(); });
        sessionTabs.appendChild(el);
      }
      const plus = document.createElement("div");
      plus.className = "session-tab-new";
      plus.textContent = "+";
      plus.title = t("new_session");
      plus.addEventListener("click", () => startNewSession(active?.cwd));
      sessionTabs.appendChild(plus);

      sessionTabs.scrollLeft = scrolled;
      if (active !== revealedTab) {
        revealedTab = active;
        revealActiveTab(plus.offsetWidth);
      }
    }

    /** Scroll the strip, and only the strip, until the active tab is clear of its edges and the `+`. */
    function revealActiveTab(covered) {
      const el = sessionTabs.querySelector(".session-tab.active");
      if (!el) return;
      const left = el.offsetLeft;
      const right = left + el.offsetWidth;
      const visible = sessionTabs.clientWidth - covered;
      if (left < sessionTabs.scrollLeft) sessionTabs.scrollLeft = left;
      else if (right > sessionTabs.scrollLeft + visible) sessionTabs.scrollLeft = right - visible;
    }

    // A mouse wheel turns vertically; over the strip that means sideways, or a desktop without a
    // trackpad has no way to reach the tabs off the edge.
    sessionTabs.addEventListener("wheel", (e) => {
      if (sessionTabs.scrollWidth <= sessionTabs.clientWidth || Math.abs(e.deltaY) <= Math.abs(e.deltaX)) return;
      sessionTabs.scrollLeft += e.deltaY;
      e.preventDefault();
    }, { passive: false });

    /**
     * Closing a tab detaches this browser from its child; the server reaps the child after
     * `IDLE_TTL` if nobody else is on it and no turn is running — so closing a tab mid-turn does
     * not kill the turn, and reopening the file within the minute finds the same process.
     */
    async function closeTab(tab) {
      const at = tabs.indexOf(tab);
      if (at === -1) return;
      const wasActive = tab === active;
      tabs.splice(at, 1);
      tab.close();
      if (!wasActive) { saveTabs(); renderTabs(); return; }
      active = null;
      workspace?.render(null);
      const next = tabs[Math.min(at, tabs.length - 1)];
      if (next) openTab(next); else await startNewSession();
    }

    function updateSessionFileBadge(tObj) {
      if (!sessionFileBadge || !sessionFileText) return;
      if (!tObj) {
        sessionFileText.innerText = "";
        sessionFileBadge.title = "";
        return;
      }
      const rawName = tObj.sessionFile;
      const fullPath = tObj.sessionPath || (rawName && tObj.cwd ? `${tObj.cwd}/${rawName}` : rawName);
      if (tObj.incognito) {
        sessionFileText.innerText = t("incognito");
        sessionFileText.style.fontStyle = "normal";
        sessionFileText.style.opacity = "1";
        sessionFileBadge.title = t("incognito") + " — " + t("incognito_notice");
      } else if (!rawName) {
        sessionFileText.innerText = t("in_memory");
        sessionFileText.style.fontStyle = "italic";
        sessionFileText.style.opacity = "0.75";
        sessionFileBadge.title = t("in_memory_hint");
      } else {
        sessionFileText.innerText = formatSessionFilename(rawName);
        sessionFileText.style.fontStyle = "normal";
        sessionFileText.style.opacity = "1";
        sessionFileBadge.title = (fullPath ? `${fullPath}\n` : `${rawName}\n`) + t("click_to_copy");
      }
    }

    if (sessionFileBadge) {
      sessionFileBadge.addEventListener("click", () => {
        const cur = active;
        if (!cur) return;
        const targetText = cur.sessionPath || cur.sessionFile;
        if (!targetText) return;
        const copyFn = (navigator.clipboard && navigator.clipboard.writeText)
          ? navigator.clipboard.writeText(targetText)
          : Promise.reject(new Error("No clipboard API"));
        copyFn.then(() => {
          sessionFileBadge.classList.add("copied");
          sessionFileText.innerText = __t("copied");
          setTimeout(() => {
            sessionFileBadge.classList.remove("copied");
            if (active === cur) updateSessionFileBadge(cur);
          }, 1200);
        }).catch(() => {
          const temp = document.createElement("textarea");
          temp.value = targetText;
          document.body.appendChild(temp);
          temp.select();
          try {
            document.execCommand("copy");
            sessionFileBadge.classList.add("copied");
            sessionFileText.innerText = __t("copied");
            setTimeout(() => {
              sessionFileBadge.classList.remove("copied");
              if (active === cur) updateSessionFileBadge(cur);
            }, 1200);
          } catch (e) {}
          document.body.removeChild(temp);
        });
      });
    }

    /** The header, the dropdowns and the telemetry line all describe the active tab. */
    // ---- the folder a new conversation starts in ------------------------------------------
    //
    // The terminal's `pig` starts where it was run; here the person chooses, until the first
    // message: the chip by the model pickers shows the folder and opens the picker. Choosing
    // another folder replaces the empty tab with one there — a new child in that directory.
    const cwdChip = document.getElementById("cwd-chip");
    function drawCwdChip() {
      if (!cwdChip) return;
      const tab = active;
      const open = !!tab && !!tab.emptyState && !tab.isRunning;
      cwdChip.hidden = !open;
      if (!open) return;
      cwdChip.textContent = "📁 " + folderName(tab.cwd || serverCwd || "~");
      cwdChip.title = (tab.cwd || serverCwd || "") + "\n" + t("cwd_chip_title");
    }
    cwdChip?.addEventListener("click", () => {
      const tab = active;
      if (!tab?.emptyState) return;
      openCwdPicker({ current: tab.cwd || serverCwd || "", onPick: (path) => moveEmptyTab(tab, path) });
    });
    function moveEmptyTab(tab, path) {
      if (!tab.emptyState || path === tab.cwd) return;
      const at = tabs.indexOf(tab);
      if (at === -1) return;
      const fresh = new Tab(path, null);
      tabs.splice(at, 1, fresh);
      tab.close();
      openTab(fresh);
      refreshSidebar();
    }

    /** The task conversations with a run nobody has looked at yet, by file name (`watchScheduledTasks`). */
    let unreadTasks = new Set();

    /**
     * The conversation on screen, if it is a task's with news, is read now — on screen meaning the
     * active tab of a page that is not in the background.
     */
    function markScheduledSeen() {
      const file = active?.sessionFile;
      if (!file || !unreadTasks.has(file) || document.visibilityState !== "visible") return;
      unreadTasks.delete(file);
      apiFetch("/api/scheduled/seen", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ sessionFile: file }),
      }).catch(() => { /* the next scheduled_update asks again */ });
    }

    function applyActiveTabToChrome() {
      drawCompactionStatus();
      const cur = active;
      if (!cur) return;
      // The prompt's border in the private session's colour, as the TUI's editor border.
      document.body.classList.toggle("incognito", !!cur.incognito);
      drawCwdChip();
      cwdDisplay.innerText = cur.cwd ? (cur.cwd.split("/").filter(Boolean).pop() || cur.cwd) : "~";
      if (sessionTitleDisplay) {
        const cleanName = cleanSessionTitle(cur.name || cur.opening);
        sessionTitleDisplay.innerText = cleanName ? ` • ${cleanName}` : "";
      }
      updateSessionFileBadge(cur);
      renderQueue();
      markScheduledSeen();
      // The sidebar row of the conversation on screen follows the tab, without a refetch.
      sidebarList.querySelectorAll(".session-item").forEach((el) => {
        el.classList.toggle("active", !!cur.sessionPath && el.dataset.sessionPath === cur.sessionPath);
      });
      sendBtn.style.display = cur.isRunning ? "none" : "flex";
      stopBtn.style.display = cur.isRunning ? "flex" : "none";
      drawHookChrome(cur);
      slashAutocomplete?.setExtraCommands(extraCommands(cur));
      const s = cur.state;
      if (!s) { telemetryStats.innerText = ""; return; }
      applyState(s);
    }

    /** `get_state`'s answer, drawn into the chrome. Shape is `RpcMode::state()`'s. */
    function applyState(s) {
      if (!s || !active) return;
      const model = s.model || {};
      // The terminal footer's own text (`FooterComponent::usage()`, sent as `footer`), so the two
      // read the same: the counts, the cache hit rate, the cost and the context, which takes a
      // colour past 70% and 90%, then the `⚡` reading from the footer's top line.
      const footer = s.footer;
      // A virtual model routes each request; say where the latest response went, as the TUI's
      // footer does (`model → routed-id • level`).
      const routed = s.routedModel ? ` → ${s.routedModel.id}${s.routedModel.thinkingLevel ? ` • ${s.routedModel.thinkingLevel}` : ""}` : "";
      // A conversation whose process started before `footer` existed (one still running across
      // `pig update`) has none, and reading it threw out of `refreshState()` — the page then said
      // pig was unreachable and kept reconnecting. Its line is the hooks' alone until it restarts.
      // The `⚡` reading last: the line is cut at its end when it does not fit, and the context is
      // the number that decides whether to start a new session, so it is the one kept.
      const usage = !footer ? "" : escapeHtml([...footer.parts, ""].join(" "))
        + (footer.level ? `<span class="telemetry-${footer.level}">${escapeHtml(footer.context)}</span>` : escapeHtml(footer.context))
        + escapeHtml(routed)
        + (footer.tokenSpeed ? escapeHtml(" • " + footer.tokenSpeed) : "");
      telemetryStats.innerHTML = (hookStatus ? `<span class="hook-status">${hookStatus}</span>  ` : "") + usage;
      // Cut to one line by the stylesheet; the whole of it on hover.
      telemetryStats.title = telemetryStats.textContent;

      if (userIsInteracting) return;
      // An external Agent is not a Model: its own state names the id and the model it is on.
      const agent = s.externalAgent;
      if (agent && agent.id && availableModels.some(m => m.provider === agent.id)) {
        if (providerSelect.value !== agent.id) {
          currentProvider = agent.id;
          providerSelect.value = agent.id;
        }
        updateModelsForProvider(agent.id, agent.model || null, agent.thinkingLevel || null, agent.thinkingLevels);
        updateServiceTierControl(null);
        if (agent.busy === true) thinkingSelect.disabled = true;
        // The Stop button follows the Agent's own turn: pig's `isStreaming` is not it.
        setRunningState(agent.busy === true);
        return;
      }
      const provider = model.provider, modelId = model.id, level = s.thinkingLevel, serviceTier = s.serviceTier || "default";
      if (provider && availableModels.length > 0 && providerSelect.value !== provider) {
        currentProvider = provider;
        providerSelect.value = provider;
        updateModelsForProvider(provider, modelId, level);
      } else if (modelId && availableModels.length > 0 && modelSelect.value !== modelId) {
        currentModelId = modelId;
        modelSelect.value = modelId;
        updateThinkingLevels(modelId, level);
      } else if (level && thinkingSelect.value !== level) {
        thinkingSelect.value = level;
      }
      const activeModel = availableModels.find(m => m.provider === provider && m.id === modelId);
      updateServiceTierControl(activeModel, serviceTier);
    }


    // 3-Level Cascading Selectors: Provider -> Model -> Thinking Level
    let keysAsked = false;
    async function loadModels() {
      try {
        availableModels = await fetchJson("/api/models", t("what_model_list"));
        await mergeAgentModels();
        populateProviders(availableModels);
        // No model has a key, so nothing in the page can answer: ask for one, once per page — or,
        // where the keys are an admin's and this is not one, say who to ask.
        if (availableModels.length === 0 && !keysAsked) {
          keysAsked = true;
          await meReady;
          if (me.accounts && !me.admin) {
            openModal({ title: t("api_keys"), bodyHtml: `<div>${escapeHtml(t("keys_ask_admin"))}</div>`, confirmText: t("close"), hideFooter: false, cancelText: t("close") });
          } else {
            openKeysModal(true);
          }
        }
      } catch (err) { pigUnreachable(t("what_model_list"), err); }
    }

    /**
     * An external Agent's own models, asked of the child because only it loaded that extension.
     * They are ordinary entries: the Agent's id is the `provider`, so both dropdowns and
     * `set_model` need no second kind of request.
     */
    async function mergeAgentModels() {
      const tab = active;
      if (!tab?.bound) return false;
      try {
        const data = await tab.rpc({ type: "get_available_models" });
        if (active !== tab) return false;
        const native = availableModels.filter(m => !m.agent);
        const agents = [];
        for (const m of data?.agents || []) {
          if (!m?.provider || !m?.id) continue;
          if ([...native, ...agents].some(x => x.provider === m.provider && x.id === m.id)) continue;
          const levels = Array.isArray(m.thinkingLevels) && m.thinkingLevels.length ? m.thinkingLevels : ["off"];
          agents.push({ provider: m.provider, id: m.id, name: m.name || m.id, label: m.label || m.provider, agent: true, reasoning: levels.some(l => l !== "off"), thinkingLevels: levels });
        }
        const changed = JSON.stringify(availableModels.filter(m => m.agent)) !== JSON.stringify(agents);
        if (changed) availableModels.splice(0, availableModels.length, ...native, ...agents);
        return changed;
      } catch (err) {
        // A host without the extension, or one that refuses: the native models are still there.
        return false;
      }
    }

    function populateProviders(models) {
      const providers = [...new Set(models.map(m => m.provider))].filter(Boolean);
      providerSelect.innerHTML = "";
      for (const p of providers) {
        const opt = document.createElement("option");
        opt.value = p;
        opt.innerText = p;
        providerSelect.appendChild(opt);
      }

      if (currentProvider && providers.includes(currentProvider)) {
        providerSelect.value = currentProvider;
      } else if (providers.length > 0) {
        providerSelect.value = providers[0];
      }

      currentProvider = providerSelect.value;
      updateModelsForProvider(currentProvider, currentModelId);
    }

    function updateModelsForProvider(provider, targetModelId = null, targetLevel = null, agentLevels = null) {
      const filtered = availableModels.filter(m => m.provider === provider);
      modelSelect.innerHTML = "";

      for (const m of filtered) {
        const opt = document.createElement("option");
        opt.value = m.id;
        opt.innerText = m.id;
        modelSelect.appendChild(opt);
      }

      if (targetModelId && filtered.some(m => m.id === targetModelId)) {
        modelSelect.value = targetModelId;
      } else if (filtered.length > 0) {
        modelSelect.value = filtered[0].id;
      }

      currentModelId = modelSelect.value;
      updateThinkingLevels(currentModelId, targetLevel, agentLevels);
    }

    function updateThinkingLevels(modelId, targetLevel = null, agentLevels = null) {
      // By provider *and* id: the same id is often offered by several providers (raccoonx's and
      // Google's gemini-3.8-flash), and the first match drew another model's levels.
      const model = availableModels.find(m => m.provider === providerSelect.value && m.id === modelId);
      // Catalogue levels describe the row; only the active Agent's advertised session options
      // authorize a change. Never use the native model's preferred level for an Agent.
      const isAgent = !!model?.agent;
      const offered = isAgent && Array.isArray(agentLevels) ? agentLevels : [];
      thinkingSelect.disabled = isAgent && offered.length === 0;
      const levels = isAgent ? (offered.length ? offered : model.thinkingLevels || ["off"]) : (model?.thinkingLevels || ["off", "low", "medium", "high"]);
      const canReason = model ? (model.reasoning && levels.some(l => l !== "off")) : true;

      thinkingSelect.innerHTML = "";
      for (const lvl of levels) {
        const opt = document.createElement("option");
        opt.value = lvl;
        opt.innerText = lvl;
        thinkingSelect.appendChild(opt);
      }

      if (isAgent) {
        thinkingSelect.value = levels.includes(targetLevel) ? targetLevel : levels[0];
        updateServiceTierControl(null);
        return;
      }
      updateServiceTierControl(model);

      // Determine active level preserving user preference
      let chosen = null;

      if (targetLevel && levels.includes(targetLevel)) {
        chosen = targetLevel;
      } else if (canReason) {
        // If model supports thinking, NEVER default to off!
        if (levels.includes(preferredThinkingLevel)) {
          chosen = preferredThinkingLevel;
        } else if (levels.includes("medium")) {
          chosen = "medium";
        } else if (levels.includes("high")) {
          chosen = "high";
        } else {
          // First non-off level available
          chosen = levels.find(l => l !== "off") || levels[0] || "medium";
        }
      } else {
        // Non-reasoning model can only be off
        chosen = "off";
      }

      thinkingSelect.value = chosen;
      if (chosen !== "off") {
        preferredThinkingLevel = chosen;
      }
    }

    // A cold startup may still be warming its local Agent catalogue when the page first binds.
    // Reopening either selector reads the child's cache; it never waits for a CLI/network refresh.
    let agentModelsReading = false;
    async function refreshCachedAgentModels() {
      if (agentModelsReading || userIsInteracting) return;
      const tab = active;
      agentModelsReading = true;
      try {
        if (await mergeAgentModels() && active === tab && !userIsInteracting) {
          populateProviders(availableModels);
          if (tab?.state) applyState(tab.state);
        }
      } finally {
        agentModelsReading = false;
      }
    }
    providerSelect.addEventListener("focus", refreshCachedAgentModels);
    modelSelect.addEventListener("focus", refreshCachedAgentModels);

    providerSelect.addEventListener("change", () => {
      currentProvider = providerSelect.value;
      updateModelsForProvider(currentProvider);
      sendModelChange();
    });

    modelSelect.addEventListener("change", () => {
      currentModelId = modelSelect.value;
      updateThinkingLevels(currentModelId);
      sendModelChange();
    });

    thinkingSelect.addEventListener("change", async () => {
      const level = thinkingSelect.value;
      const model = availableModels.find(m => m.provider === providerSelect.value && m.id === modelSelect.value);
      if (!model?.agent && level !== "off") preferredThinkingLevel = level;
      try {
        await active?.rpc({ type: "set_thinking_level", level });
        await active?.refreshState();
      } catch (err) { appendErrorMessage(err.message); }
    });

    serviceTierSelect.addEventListener("change", async () => {
      const serviceTier = serviceTierSelect.value;
      try {
        await active?.rpc({ type: "set_service_tier", serviceTier });
        await active?.refreshState();
      } catch (err) { appendErrorMessage(err.message); }
    });

    // One `set_model` to the active tab's child; its `get_state` afterwards is what the dropdowns
    // redraw from — and the refusal, when there is one, is the response's error. No thinking level:
    // the child chooses it as the terminal's `/model` does — the model's `modelThinkingLevels`
    // entry, then `defaultThinkingLevel`, then the level already set — where the page's own guess
    // used to override both settings on every switch.
    async function sendModelChange() {
      if (!active) return;
      userIsInteracting = true;
      const modelId = modelSelect.value;
      const provider = providerSelect.value;
      try {
        await active.rpc({ type: "set_model", modelId, provider });
        userIsInteracting = false;
        await active.refreshState();
      } catch (err) {
        appendErrorMessage(err.message);
        await active.refreshState();
      } finally {
        setTimeout(() => { userIsInteracting = false; }, 300);
      }
    }

    // ---- Sidebar: conversations across every project, grouped by the day they were last written to ----

    const SIDEBAR_RECENTS = 30;
    const SEARCH_PAGE = 50;
    let sidebarSeq = 0;

    /** Today, Yesterday, or the date — of the day a conversation was last written to. */
    function dayLabel(ms) {
      const day = new Date(ms);
      day.setHours(0, 0, 0, 0);
      const today = new Date();
      today.setHours(0, 0, 0, 0);
      const days = Math.round((today - day) / 86400000);
      if (days <= 0) return t("today");
      if (days === 1) return t("yesterday");
      const options = { month: "long", day: "numeric" };
      if (day.getFullYear() !== today.getFullYear()) options.year = "numeric";
      return new Intl.DateTimeFormat(currentLocale, options).format(day);
    }

    function groupTitle(text) {
      const el = document.createElement("div");
      el.className = "sidebar-group-title";
      el.textContent = text;
      return el;
    }

    function emptyNote(text, isError = false) {
      const el = document.createElement("div");
      el.className = "sidebar-empty" + (isError ? " error" : "");
      el.textContent = text;
      return el;
    }

    let activeSessionDropdown = null;

    function closeSessionDropdown() {
      if (!activeSessionDropdown) return;
      activeSessionDropdown.item.classList.remove("menu-open");
      activeSessionDropdown.menu.remove();
      activeSessionDropdown = null;
    }

    function toggleSessionDropdown(item, btn, s, labelEl) {
      if (activeSessionDropdown?.btn === btn) {
        closeSessionDropdown();
        return;
      }
      closeSessionDropdown();

      item.classList.add("menu-open");

      const menu = document.createElement("div");
      menu.className = "session-dropdown-menu";

      // 1. 重命名 (Rename)
      const renameItem = document.createElement("button");
      renameItem.className = "session-dropdown-item";
      renameItem.type = "button";
      renameItem.innerHTML = `
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/>
          <path d="m15 5 4 4"/>
        </svg>
        <span>${escapeHtml(t("rename") || t("rename_session"))}</span>
      `;
      renameItem.addEventListener("click", (e) => {
        e.stopPropagation();
        closeSessionDropdown();
        startRenameSession(item, labelEl, s, s.cwd);
      });

      // 2. 删除 (Delete)
      const deleteItem = document.createElement("button");
      deleteItem.className = "session-dropdown-item danger";
      deleteItem.type = "button";
      deleteItem.innerHTML = `
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 6h18"/>
          <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
          <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
          <line x1="10" y1="11" x2="10" y2="17"/>
          <line x1="14" y1="11" x2="14" y2="17"/>
        </svg>
        <span>${escapeHtml(t("delete") || t("delete_session"))}</span>
      `;
      deleteItem.addEventListener("click", (e) => {
        e.stopPropagation();
        closeSessionDropdown();
        confirmDeleteSession(item, s, s.cwd);
      });

      menu.append(renameItem, deleteItem);
      document.body.appendChild(menu);

      const rect = btn.getBoundingClientRect();
      const menuRect = menu.getBoundingClientRect();

      let left = rect.right - menuRect.width;
      if (left < 8) left = 8;
      if (left + menuRect.width > window.innerWidth - 8) {
        left = window.innerWidth - menuRect.width - 8;
      }
      menu.style.left = `${left}px`;

      let top = rect.bottom + 4;
      if (top + menuRect.height > window.innerHeight - 8 && rect.top > menuRect.height + 8) {
        top = rect.top - menuRect.height - 4;
      }
      menu.style.top = `${top}px`;

      activeSessionDropdown = { item, btn, menu };
    }

    /** One conversation: its name, the folder it belongs to, more options menu on hover. */
    function sessionRow(s, onOpen = null) {
      const item = document.createElement("div");
      item.className = "drawer-item session-item" + (active?.sessionPath === s.path ? " active" : "");
      item.dataset.sessionPath = s.path;

      const label = document.createElement("span");
      label.className = "drawer-label";
      label.title = s.filename;
      label.textContent = cleanSessionTitle(s.opening) || s.filename;

      const folder = document.createElement("span");
      folder.className = "drawer-badge";
      folder.title = s.cwd;
      folder.textContent = s.cwd.split("/").filter(Boolean).pop() || s.cwd;

      const moreBtn = document.createElement("button");
      moreBtn.className = "drawer-more-btn";
      moreBtn.type = "button";
      moreBtn.title = t("more_options");
      moreBtn.setAttribute("aria-label", t("more_options"));
      moreBtn.innerHTML = `
        <svg width="16" height="16" viewBox="0 0 16 16" fill="currentColor">
          <circle cx="3" cy="8" r="1.5"></circle>
          <circle cx="8" cy="8" r="1.5"></circle>
          <circle cx="13" cy="8" r="1.5"></circle>
        </svg>
      `;
      moreBtn.addEventListener("click", (e) => {
        e.stopPropagation();
        toggleSessionDropdown(item, moreBtn, s, label);
      });

      // A scheduled task's own conversation is the task in the sidebar, as the Claude app lists it:
      // a clock at the end where the folder would be — a dot on it when a run has news — and a
      // click opens the task's page rather than the conversation.
      if (s.scheduledTask) {
        const clock = document.createElement("span");
        clock.className = "drawer-scheduled" + (s.scheduledUnread ? " unread" : "");
        clock.title = s.scheduledUnread ? t("sched_unread") : t("sched_started_by", { name: s.scheduledTask });
        clock.innerHTML = SCHEDULE_ICONS.clock;
        item.classList.add("task-item");
        if (s.scheduledTaskId) item.dataset.taskId = s.scheduledTaskId;
        item.classList.toggle("active", !!s.scheduledTaskId && scheduledPages?.isOpen() && openTaskId === s.scheduledTaskId);
        item.append(label, clock, moreBtn);
      } else {
        item.append(label, folder, moreBtn);
      }
      item.addEventListener("click", () => {
        closeSessionDropdown();
        onOpen?.();
        if (s.scheduledTaskId) {
          closeSidebarOnPhone();
          scheduledPages.openTask(s.scheduledTaskId);
          return;
        }
        switchSession(s.path, s.filename, s.cwd);
      });
      return item;
    }

    // agent_end, a new session name and a schedule update can all arrive together.
    // Start at most one scan per frame, and retire an obsolete scan before replacing it.
    let sidebarFrame = null;
    let sidebarRequest = null;
    function refreshSidebar() {
      if (sidebarFrame !== null) return;
      sidebarFrame = requestAnimationFrame(() => {
        sidebarFrame = null;
        loadSidebar();
      });
    }

    async function loadSidebar() {
      const mine = ++sidebarSeq;
      sidebarRequest?.abort();
      if (sidebar.classList.contains("collapsed")) return;
      sidebarRequest = new AbortController();
      let data;
      try {
        const res = await apiFetch(`/api/sessions/all?limit=${SIDEBAR_RECENTS}`, { signal: sidebarRequest.signal });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        data = await res.json();
      } catch (err) {
        if (mine === sidebarSeq) sidebarList.replaceChildren(emptyNote(t("failed_sessions"), true));
        return;
      }
      if (mine !== sidebarSeq || sidebar.classList.contains("collapsed")) return;

      closeSessionDropdown();
      sidebarList.replaceChildren();
      if (data.sessions.length === 0) {
        sidebarList.appendChild(emptyNote(t("no_sessions")));
        return;
      }

      let group = null;
      for (const s of data.sessions) {
        const label = dayLabel(s.modified);
        if (label !== group) {
          group = label;
          sidebarList.appendChild(groupTitle(label));
        }
        sidebarList.appendChild(sessionRow(s));
      }

      if (data.total > data.sessions.length) {
        const all = document.createElement("button");
        all.className = "sidebar-view-all";
        all.textContent = t("view_all", { count: data.total });
        all.addEventListener("click", () => openSessionSearch());
        sidebarList.appendChild(all);
      }
    }

    /**
     * Search and "View all" are one panel: an empty query lists every conversation newest first,
     * a query lists the best matches — over the name and everything said, as `--resume` searches.
     */
    function openSessionSearch() {
      let seq = 0;
      let timer = null;
      let search = null;
      const cancel = () => {
        ++seq;
        clearTimeout(timer);
        search?.abort();
      };
      openModal({
        onCancel: cancel,
        title: t("all_sessions"),
        hideFooter: true,
        width: "640px",
        bodyHtml: `
          <input class="modal-input" id="session-search-input" type="text" placeholder="${escapeHtml(t("search_sessions_placeholder"))}" autocomplete="off">
          <div id="session-search-results" class="session-search-results"></div>
        `,
        onOpen: (modalEl, close) => {
          const input = modalEl.querySelector("#session-search-input");
          const results = modalEl.querySelector("#session-search-results");
          let offset = 0;
          let group = null;

          const load = async (append) => {
            search?.abort();
            search = new AbortController();
            const q = input.value.trim();
            const mine = ++seq;
            if (!append) {
              offset = 0;
              group = null;
            }
            const url = q === ""
              ? `/api/sessions/all?limit=${SEARCH_PAGE}&offset=${offset}`
              : `/api/sessions/all?limit=${SEARCH_PAGE}&q=${encodeURIComponent(q)}`;

            let data;
            try {
              const res = await apiFetch(url, { signal: search.signal });
              if (!res.ok) throw new Error(`HTTP ${res.status}`);
              data = await res.json();
            } catch (err) {
              if (mine === seq) results.replaceChildren(emptyNote(t("failed_sessions"), true));
              return;
            }
            if (mine !== seq) return;

            if (!append) results.replaceChildren();
            results.querySelector(".sidebar-view-all")?.remove();
            if (!append && data.sessions.length === 0) {
              results.appendChild(emptyNote(q === "" ? t("no_sessions") : t("no_results")));
              return;
            }

            for (const s of data.sessions) {
              // Matches come best first, so only the full list is grouped by day.
              if (q === "") {
                const label = dayLabel(s.modified);
                if (label !== group) {
                  group = label;
                  results.appendChild(groupTitle(label));
                }
              }
              results.appendChild(sessionRow(s, () => { cancel(); close(); }));
            }

            offset += data.sessions.length;
            if (q === "" && offset < data.total) {
              const more = document.createElement("button");
              more.className = "sidebar-view-all";
              more.textContent = t("load_more", { count: data.total - offset });
              more.addEventListener("click", () => load(true));
              results.appendChild(more);
            }
          };

          input.addEventListener("input", () => {
            cancel();
            results.querySelector(".sidebar-view-all")?.remove();
            timer = setTimeout(() => load(false), 250);
          });
          autoFocus(input);
          load(false);
        },
      });
    }

    /** Rename session via a clean, mobile-friendly centered Modal (matching Account popup) */
    function startRenameSession(item, labelEl, session, cwd) {
      const currentCleanName = cleanSessionTitle(labelEl.textContent) || session.filename;

      openModal({
        title: t("rename_session"),
        bodyHtml: `
          <div style="display:flex; flex-direction:column; gap:10px;">
            <label style="color:var(--color-text-secondary); font-size:var(--text-sm);">${escapeHtml(t("rename_label"))}</label>
            <input class="modal-input" id="rename-session-input" type="text" value="${escapeHtml(currentCleanName)}" placeholder="${escapeHtml(t("rename_placeholder"))}" autocomplete="off">
            <div style="color:var(--color-dim); font-size:var(--text-xs); font-family:var(--font-mono); margin-top:2px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(session.filename)}">
              ${escapeHtml(t("file_label"))}${escapeHtml(session.filename)}
            </div>
          </div>
        `,
        confirmText: t("save"),
        cancelText: t("cancel"),
        onOpen: (modalEl) => {
          const input = modalEl.querySelector("#rename-session-input");
          if (input) {
            input.focus();
            input.select();
          }
        },
        onConfirm: async (modalEl) => {
          const input = modalEl.querySelector("#rename-session-input");
          const newName = cleanSessionTitle(input?.value ?? "");
          if (!newName || newName === currentCleanName) {
            return true;
          }

          try {
            const res = await apiFetch("/api/sessions/rename", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ path: session.path, name: newName, cwd: cwd }),
            });
            const data = await res.json();
            if (!data.success) {
              alert(data.error || t("rename_failed"));
              return false;
            }
            labelEl.textContent = newName;
            refreshSidebar();
            const matchedTab = tabs.find((t) => t.sessionPath === session.path || t.sessionFile === session.filename);
            if (matchedTab) {
              matchedTab.name = newName;
              renderTabs();
              if (active === matchedTab) applyActiveTabToChrome();
            }
            return true;
          } catch (e) {
            alert("Network error renaming session");
            return false;
          }
        }
      });
    }

    /** Delete session via unified Modal dialog */
    function confirmDeleteSession(item, session, cwd) {
      const displayName = cleanSessionTitle(session.opening) || session.filename;

      openModal({
        title: t("delete_session"),
        bodyHtml: `
          <div style="line-height:1.6; font-size:var(--text-base);">
            ${escapeHtml(t("delete_confirm"))}
            <div style="margin:12px 0; padding:10px 12px; background:var(--color-hover); border:1px solid var(--color-border); border-radius:var(--radius-md); font-weight:600; color:var(--color-text-primary); word-break:break-word;">
              ${escapeHtml(displayName)}
            </div>
            <div style="color:var(--color-error); font-size:var(--text-sm);">⚠️ ${escapeHtml(t("delete_hint"))}</div>
          </div>
        `,
        confirmText: t("delete"),
        cancelText: t("cancel"),
        isDanger: true,
        onConfirm: async () => {
          try {
            const res = await apiFetch("/api/sessions/delete", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ path: session.path, cwd: cwd }),
            });
            const data = await res.json();
            if (!data.success) {
              alert(data.error || t("delete_failed"));
              return false;
            }

            item.style.transition = "opacity 0.2s, height 0.2s, padding 0.2s";
            item.style.opacity = "0";
            item.style.height = "0px";
            item.style.paddingTop = "0px";
            item.style.paddingBottom = "0px";
            setTimeout(() => {
              item.remove();
              refreshSidebar();
            }, 200);

            const matchedTab = tabs.find((t) => t.sessionPath === session.path || t.sessionFile === session.filename);
            if (matchedTab) {
              closeTab(matchedTab);
            }
            return true;
          } catch (e) {
            alert("Network error deleting session");
            return false;
          }
        }
      });
    }

    /** Picking a conversation in the sidebar opens it as a tab (or focuses the one it is in). */
    async function switchSession(path, filename, cwd) {
      closeSidebarOnPhone();
      openOrFocus(cwd, filename);
    }

    /**
     * Draw a conversation from `get_messages`' answer. Called inside `Tab.render()`, so
     * `chatScroll` is that tab's. The shapes are `SessionCodec::encode()`'s — pi's file
     * format, which is why `toolCall` / `toolResult` are the names here and `thinking` carries
     * its text under `thinking`.
     */
    function appendSummaryMessage(message) {
      // Both a message event and compaction_end may announce the same summary.
      if (Array.from(chatScroll.querySelectorAll("[data-summary-key]")).some(el => el.dataset.summaryKey === `${message.role}:${message.timestamp}`)) return;
      const branch = message.role === "branchSummary";
      const block = document.createElement("details");
      block.className = "compaction-box";
      block.dataset.summaryKey = `${message.role}:${message.timestamp}`;
      // Upstream's `[branch]` / `Branch summary` and `[compaction]` / `Compacted from N tokens`.
      const description = branch
        ? t("branch_summary_done")
        : (message.tokensBefore > 0 ? t("compacted_from", { count: Number(message.tokensBefore).toLocaleString() }) : t("compacted_done"));
      block.innerHTML = `<summary class="compaction-header"><span class="compaction-title">[${branch ? "branch" : "compaction"}]</span><span class="compaction-description">${escapeHtml(description)}</span></summary><div class="compaction-summary-text prose">${renderMarkdown(message.summary || "")}</div>`;
      chatScroll.appendChild(block);
      scrollToBottomIfNeeded();
    }

    function appendHookMessage(message, { replay = false } = {}) {
      if (message.display === false) return;
      if (message.customType === "pig-tool-execution") {
        const { start, end } = message.details || {};
        if (!start || !end || start.toolCallId !== end.toolCallId) return;
        const card = replay ? null : toolCardFor(start.toolCallId);
        if (!card) {
          toolExecutionRenderer.start(T(), start, { replay: true });
          toolExecutionRenderer.finish(T(), end, { replay: true });
        } else if (card.dataset.status !== "done" && card.dataset.status !== "error") {
          toolExecutionRenderer.finish(T(), end);
        }
        return;
      }
      // An explicitly display-only user/assistant message from an extension; never model context.
      const shown = message.details?.displayMessage;
      if (Array.isArray(message.content) && message.content.length === 0 && ["user", "assistant"].includes(shown?.role) && Array.isArray(shown.content)) {
        if (replay || !shown.replayOnly) drawMessages([{ role: shown.role, content: shown.content.filter(c => c && ["text", "thinking", "image"].includes(c.type)) }]);
        return;
      }
      const text = textOf(message.content);
      // Upstream's `CustomMessageComponent`: the type as a bold label, the whole text, not folded.
      const block = document.createElement("div");
      block.className = "compaction-box hook-message";
      const label = `<span class="compaction-title">[${escapeHtml(message.customType)}]</span>`;
      block.innerHTML = `${label}<div class="compaction-summary-text prose">${renderMarkdown(text)}</div>`;
      for (const image of (message.content || []).filter(c => c.type === "image")) {
        const img = document.createElement("img");
        img.className = "msg-image-thumb";
        img.loading = "lazy";
        img.src = image.url || `data:${image.mimeType};base64,${image.data}`;
        img.addEventListener("click", () => workspace.browser.open(active, img, img.src));
        block.appendChild(img);
      }
      chatScroll.appendChild(block);
      scrollToBottomIfNeeded();
    }

    /** Draw `msgs` into `chatScroll`, in order. */
    function drawMessages(msgs) {
      const tab = T();
      for (const m of msgs) {
        const previous = chatScroll.lastElementChild;
        if (m.role === "user") {
          let text = "";
          let images = [];
          if (typeof m.content === "string") {
            text = m.content;
          } else if (Array.isArray(m.content)) {
            for (const c of m.content) {
              if (c.type === "text") text += c.text || "";
              if (c.type === "image") images.push(c);
            }
          }
          appendUserMessage(text, images);
        } else if (m.role === "assistant") {
          if (Array.isArray(m.content)) {
            for (const c of m.content) {
              if (c.type === "thinking" && (c.thinking || c.text)) {
                const tb = new ThinkingBlock(c.thinking || c.text, { hidden: tab?.state?.hideThinkingBlock === true });
                tb.finish();
                chatScroll.appendChild(tb.element);
              } else if (c.type === "tool_call" || c.type === "toolCall") {
                toolExecutionRenderer.start(tab, { toolCallId: c.id, toolName: c.name, args: c.arguments, presentation: c.presentation }, { replay: true });
              } else if (c.type === "text" && c.text) {
                const block = document.createElement("div");
                block.className = "msg-block msg-assistant prose";
                block.innerHTML = renderMarkdown(c.text);
                chatScroll.appendChild(block);
                attachTranslate(block, c.text);
              }
            }
          }
          if (m.stopReason === "length") {
            appendErrorMessage(t("response_truncated"));
          } else if (m.stopReason === "error" && m.errorMessage) {
            appendErrorMessage(m.errorMessage);
          } else if (m.stopReason === "aborted" && !m.content?.some(c => c.type === "toolCall")) {
            appendErrorMessage(t("operation_aborted"));
          }
        } else if (m.role === "tool_result" || m.role === "toolResult") {
          toolExecutionRenderer.finish(tab, {
            toolCallId: m.toolCallId, toolName: m.toolName,
            result: { content: m.content || [], details: m.details },
            isError: m.isError, nestedCalls: m.nestedCalls, presentation: m.presentation, durationMs: m.durationMs,
          }, { replay: true });
        } else if (m.role === "compactionSummary" || m.role === "branchSummary") {
          appendSummaryMessage(m);
        } else if (m.role === "custom") {
          appendHookMessage(m, { replay: true });
        } else if (m.role === "bashExecution") {
          const card = new ToolExecutionComponent({ toolCallId: `bash-${m.timestamp}`, toolName: "bash", arguments: { command: m.command }, presentation: { title: "$ " + m.command } });
          card.finish({
            result: { content: [{ type: "text", text: m.output }], details: { exitCode: m.exitCode, cancelled: m.cancelled, fullOutputPath: m.fullOutputPath } },
            presentation: m.presentation,
            isError: !!m.cancelled || (typeof m.exitCode === "number" && m.exitCode !== 0),
          });
          chatScroll.appendChild(card.element);
        }
        if (Number.isInteger(m.historyIndex)) {
          const card = m.role === "toolResult" ? toolCardFor(m.toolCallId) : null;
          if (card) card.dataset.history = m.historyIndex;
          for (let node = chatScroll.lastElementChild; node && node !== previous; node = node.previousElementSibling) {
            node.dataset.history = m.historyIndex;
          }
        }
      }
    }

    /**
     * How much of a conversation is drawn, and when. A long one is drawn from the end: the last
     * `FIRST_DRAW` messages at once, so it opens as fast as a short one; then about `PREFILL` more
     * before them while the page is idle; and the rest only as the reader scrolls up — a `BACKFILL`
     * at a time whenever they come within `NEAR_TOP` screens of the top, so the next part is drawn
     * before it is reached. Every block is a real one when it comes into view (the stutter
     * `content-visibility` had, drawing each block as it scrolled in, is not back), and a
     * conversation nobody scrolls back through does not cost its whole history in the page.
     * Cuts are made at a user message, so a tool call and its result are always drawn together —
     * or, when the nearest is more than another `count` back (one prompt, then a long run of tool
     * calls), at the nearest message that is not a tool result, which keeps them together too.
     * Walking back to the prompt drew the whole run at once, thousands of cards, before anything
     * showed; `RpcMode::messagesPage()` cuts its pages the same way.
     */
    const FIRST_DRAW = 24;
    const PREFILL = 36;
    // Keep the same initial page for prompt recall. Only its tail needs layout before paint.
    const FIRST_LOAD = 60;
    const FETCH_MORE = 180;
    const BACKFILL = 24;
    const NEAR_TOP = 2;

    /** Where to cut `msgs` so that about `count` messages are after it: at a user message. */
    function cutBefore(msgs, end, count) {
      const from = Math.max(0, end - count);
      for (let i = from; i > 0 && i >= from - count; i--) {
        if (msgs[i].role === "user") return i;
      }
      if (from - count <= 0) return 0;
      for (let i = from; i > 0; i--) {
        if (msgs[i].role !== "toolResult") return i;
      }
      return 0;
    }

    // The fetched page shifts when messages arrive while disconnected. Keep the
    // first visible history block at its pixel offset, not a distance from either end.
    function readingPlace(scroller) {
      const { top, bottom } = scroller.getBoundingClientRect();
      for (const block of scroller.querySelectorAll("[data-history]")) {
        const rect = block.getBoundingClientRect();
        if (rect.top >= bottom) break;
        if (rect.bottom <= top) continue;
        // One assistant message may span a thought, several tools and text.
        const index = Number(block.dataset.history);
        const first = scroller.querySelector(`[data-history="${index}"]`);
        return { index, offset: first.getBoundingClientRect().top - top };
      }
      return null;
    }

    function positionMessage(tab, target, place) {
      const root = tab.scroller;
      const rect = target.getBoundingClientRect();
      const offset = place ? place.offset : Math.max(0, (root.clientHeight - rect.height) / 2);
      tab.userScrolledUp = true;
      root.scrollTop += rect.top - root.getBoundingClientRect().top - offset;
      tab.lastScrollTop = root.scrollTop;
    }

    function renderMessages(msgs, place) {
      {
        const tab = T();
        // get_messages replaces the transcript, not the questions waiting on this tab.
        const questions = chatScroll.querySelectorAll(".sc-card[data-req]:not(.answered)");
        chatScroll.innerHTML = "";
        if (tab) {
          tab.currentThinkingBox?.finish();
          tab.currentThinkingBox = null;
          tab.currentAssistantBlock = null;
          tab.toolCards = tab.toolCards || new Map();
          tab.toolCards.clear();
          // What was not drawn of the conversation before is not drawn now.
          tab.olderMessages = null;
        }

        if (!Array.isArray(msgs) || msgs.length === 0) {
          if (questions.length) return chatScroll.append(...questions);
          if (tab) {
            tab.lastScrollTop = 0;
            tab.emptyState = new EmptyState((prompt) => {
              promptInput.value = prompt;
              promptInput.focus();
            });
            chatScroll.appendChild(tab.emptyState.element);
          }
          return;
        }

        if (tab?.emptyState) {
          tab.emptyState.remove();
          tab.emptyState = null;
        }

        const at = place ? msgs.findIndex(m => m.historyIndex === place.index) : -1;
        // Leave a preceding row for an anchor just below the top padding (see jumpToMessage).
        const count = at < 0 ? FIRST_DRAW : Math.max(FIRST_DRAW, msgs.length - at + 1);
        const cut = tab ? cutBefore(msgs, msgs.length, count) : 0;
        const page = cut > 0 ? msgs.slice(cut) : msgs;
        if (tab) {
          tab.mountedStart = page[0]?.historyIndex;
          tab.renderTarget = chatScroll; // Suppress per-message scrollHeight reads until the page is complete.
        }
        try { drawMessages(page); } finally { if (tab) tab.renderTarget = null; }
        for (const card of questions) {
          const call = tab.toolCards.get(card.dataset.toolCallId);
          if (call) call.element.after(card);
          else chatScroll.appendChild(card); // The call may be outside this page.
        }
        const target = place && chatScroll.querySelector(`[data-history="${place.index}"]`);
        if (target) positionMessage(tab, target, place);
        else if (!place || place.index >= msgs[0].historyIndex) {
          chatScroll.scrollTop = chatScroll.scrollHeight;
          if (tab) tab.lastScrollTop = chatScroll.scrollTop;
        }
        if (cut > 0) {
          tab.olderMessages = { msgs, end: cut };
          backfill(tab, PREFILL);
        }
      }
    }

    /** Whether the reader is within `NEAR_TOP` screens of the top of what is drawn. */
    function nearTop(tab) {
      return tab.scroller.scrollTop < tab.scroller.clientHeight * NEAR_TOP;
    }

    /**
     * Draw the next part of `tab.olderMessages` before what is on screen, when the page is idle;
     * and the part after that while `budget` lasts or the reader is near the top. Each part is
     * drawn into a fragment (`renderTarget`) and put in front in one go; the reader's place is kept
     * — at the bottom if they were there (the tab's ResizeObserver follows), or on the same line
     * if they had scrolled up.
     */
    function backfill(tab, budget) {
      const older = tab.olderMessages;
      if (!older || tab.closed || tab.backfilling || tab !== active) return;
      tab.backfilling = true;
      const idle = window.requestIdleCallback || ((fn) => setTimeout(fn, 16));
      idle(() => {
        tab.backfilling = false;
        // Drawn afresh since (a reload, a reconnect): this part belongs to what was there before.
        if (tab.olderMessages !== older || tab.closed || tab !== active) return;
        const start = cutBefore(older.msgs, older.end, BACKFILL);
        const scroller = tab.scroller;
        const fromBottom = scroller.scrollHeight - scroller.scrollTop;
        const fragment = document.createDocumentFragment();
        tab.render(() => {
          tab.renderTarget = fragment;
          try { drawMessages(older.msgs.slice(start, older.end)); } finally { tab.renderTarget = null; }
        });
        tab.mountedStart = older.msgs[start].historyIndex;
        scroller.prepend(fragment);
        scroller.scrollTop = tab.userScrolledUp ? scroller.scrollHeight - fromBottom : scroller.scrollHeight;
        tab.lastScrollTop = scroller.scrollTop;
        const left = budget - (older.end - start);
        older.end = start;
        if (start === 0) {
          tab.olderMessages = null;
          if (tab === active && tab.remoteStart > 0 && nearTop(tab)) fetchOlder(tab);
          return;
        }
        if (left > 0 || nearTop(tab)) backfill(tab, left);
      }, { timeout: 500 });
    }

    /**
     * History's images by reference (`RpcMode::imagesAsRefs()`), each fetched from
     * `/api/session-image` by an `<img loading="lazy">` as it comes into view: a conversation of
     * screenshots was megabytes for every part of its history the page asked for. Only for a
     * conversation with a file, which is what the server finds the image's child by.
     */
    function imageRefs(tab) {
      return tab.sessionFile && tab.cwd ? { images: "refs" } : {};
    }

    /** Give every image `ref` a URL the server answers with the image. */
    function withImageUrls(tab, messages) {
      const walk = (node) => {
        if (Array.isArray(node)) { node.forEach(walk); return; }
        if (!node || typeof node !== "object") return;
        if (node.type === "image" && node.ref && !node.data) {
          node.url = sessionImageUrl(tab, node.ref);
          return;
        }
        Object.values(node).forEach(walk);
      };
      walk(messages);
      return messages;
    }

    /**
     * Ask the child for the part of the conversation before what has been fetched, and draw it
     * (`backfill()`). One request at a time per tab; a reload in the meantime (`remoteToken`)
     * leaves the answer unused.
     */
    async function fetchOlder(tab) {
      if (tab.closed || tab !== active || tab.fetchingOlder || !(tab.remoteStart > 0) || tab.olderMessages) return;
      tab.fetchingOlder = true;
      const token = tab.remoteToken;
      try {
        const d = await tab.rpc({ type: "get_messages", history: true, limit: FETCH_MORE, before: tab.remoteStart, ...imageRefs(tab) });
        if (tab.remoteToken !== token || tab.closed) return;
        const msgs = withImageUrls(tab, d.messages || []);
        tab.remoteStart = Number.isInteger(d.start) ? d.start : 0;
        if (msgs.length > 0) {
          tab.olderMessages = { msgs, end: msgs.length };
          backfill(tab, 0);
        }
      } catch (err) {
        // Asked again on the next scroll near the top.
      } finally {
        tab.fetchingOlder = false;
      }
    }

    // Jump straight to the requested history page. A marker bridges the unread interval
    // instead of fetching and building thousands of tool cards to reach an old prompt.
    async function jumpToMessage(tab, at, place = null) {
      if (tab !== active || tab.closed) return;
      const token = tab.remoteToken;
      const root = tab.scroller;
      const find = () => root.querySelector(`[data-history="${at}"]`);
      let target = find();
      if (!target) {
        const gaps = () => [...root.querySelectorAll(".history-gap")];
        const gapAt = () => gaps().find(g => at >= +g.dataset.from && at < +g.dataset.end);
        const end = +(gapAt()?.dataset.end ?? tab.mountedStart);
        if (!(at < end)) throw new Error(t("ws_missing"));
        // A saved offset can include the gap above the first visible row. Without a row
        // before it, restoring that gap would need a negative scrollTop.
        const before = Math.min(at + FIRST_DRAW - (place ? 1 : 0), end);
        const d = await tab.rpc({ type: "get_messages", history: true, limit: FIRST_DRAW, before, ...imageRefs(tab) });
        if (tab.closed || tab !== active || tab.remoteToken !== token) return;
        if (find()) return jumpToMessage(tab, at, place);
        const gap = gapAt();
        const upper = +(gap?.dataset.end ?? tab.mountedStart);
        if (at >= upper) throw new Error(t("ws_missing"));
        const first = Math.max(d.start, +(gap?.dataset.from ?? 0));
        const last = Math.min(before, upper);
        const page = d.messages.filter(m => m.historyIndex >= first && m.historyIndex < last);
        const fragment = document.createDocumentFragment();
        tab.render(() => {
          tab.renderTarget = fragment;
          try { drawMessages(withImageUrls(tab, page)); } finally { tab.renderTarget = null; }
        });
        target = fragment.querySelector(`[data-history="${at}"]`);
        if (!target) throw new Error(t("ws_missing"));
        const bridge = (from, end) => {
          const button = document.createElement("button");
          button.className = "workspace-tab history-gap";
          button.dataset.from = from;
          button.dataset.end = end;
          button.textContent = t("ws_more");
          button.onclick = () => workspace.browser.locate(tab, from);
          return button;
        };
        if (last < upper) fragment.append(bridge(last, upper));
        if (gap) {
          if (first > +gap.dataset.from) fragment.prepend(bridge(+gap.dataset.from, first));
          gap.replaceWith(fragment);
        } else {
          tab.remoteToken = {};
          tab.olderMessages = null;
          tab.mountedStart = tab.remoteStart = first;
          root.prepend(fragment);
        }
      }
      positionMessage(tab, target, place);
      if (place) return;
      target.animate([{ backgroundColor: "var(--color-hover)", outline: "2px solid var(--color-primary)" },
        { backgroundColor: "transparent", outline: "2px solid transparent" }], { duration: 1600 });
    }

    // ---- boot ------------------------------------------------------------------------------
    //
    // The tabs this browser had open come back from localStorage; the one that was active
    // comes back active. With none saved, one new conversation in the server's directory —
    // `/api/running` says which that is, and also names children still alive from before a
    // reload, which is how a tab reopened within the minute finds its process rather than a
    // cold start.
    async function boot() {
      applyI18n();
      sidebarFollowsWidth();
      workspace = new Workspace(new ConversationBrowser(jumpToMessage, showStatusBanner));
      loadExtensionLocales();
      loadModels();
      network.connect();
      let saved = null;
      try { saved = JSON.parse(localStorage.getItem(TABS_KEY) || "null"); } catch (e) {}
      try {
        const r = await fetchJson("/api/running", t("what_server"));
        serverCwd = r.cwd;
      } catch (err) { serverCwd = null; }

      const list = Array.isArray(saved?.tabs) ? saved.tabs : (Array.isArray(saved) ? [] : []);
      for (const t of list) {
        if (!t || !t.cwd) continue;
        const tab = new Tab(t.cwd, t.sessionFile || null);
        tab.name = t.name || null;
        tab.opening = t.opening || null;
        tabs.push(tab);
      }
      const wanted = saved?.active ? tabs.find((t) => t.key === saved.active) : null;
      if (tabs.length === 0) {
        openTab(new Tab(serverCwd || "", null));
      } else {
        openTab(wanted || tabs[0]);
      }
      renderTabs();
    }

    loadPanels();
    network.init({
      getTabs: () => tabs,
      getActiveTab: () => active,
      showStatus: showStatusBanner,
      hideStatus: hideStatusBanner,
      onReachable: pigReachable,
    });

    initTheme();

    slashAutocomplete = new SlashAutocomplete({
      inputElement: promptInput,
      anchorElement: document.querySelector(".input-wrapper"),
    });

    const webTerminal = new WebTerminal({
      getActiveCwd: () => active?.cwd || serverCwd || "",
      onCwdChanged: (newCwd) => {
        if (active && !active.sessionFile) {
          active.cwd = newCwd;
          applyActiveTabToChrome();
          saveTabs();
          renderTabs();
        }
      }
    });
    window.webTerminal = webTerminal;

    // The scheduled tasks' pages, in the main area in place of the conversation.
    const pageView = document.getElementById("page-view");
    const mainView = document.getElementById("main-view");
    scheduledPages = createScheduledPages({
      host: pageView,
      onShow: () => { mainView.classList.add("page-mode"); pageView.hidden = false; workspace?.setPageMode(true); },
      onHide: () => { mainView.classList.remove("page-mode"); pageView.hidden = true; workspace?.setPageMode(false); },
      onOpenConversation: (cwd, sessionFile) => switchSession(null, sessionFile, cwd),
      // The Claude app's "Create with Claude": a new conversation with its sentence in the prompt, not sent.
      onCreateWithChat: () => {
        startNewSession();
        promptInput.value = t("sched_chat_prompt");
        resizePrompt();
        promptInput.focus();
        promptInput.setSelectionRange(promptInput.value.length, promptInput.value.length);
      },
      onPageChange: (taskId) => {
        openTaskId = taskId;
        document.getElementById("scheduled-tasks-btn")?.classList.toggle("active", scheduledPages?.isOpen() && taskId === null);
        sidebarList.querySelectorAll(".session-item").forEach((el) => {
          el.classList.toggle("active", taskId !== null ? el.dataset.taskId === taskId : (!scheduledPages?.isOpen() && !!active?.sessionPath && el.dataset.sessionPath === active.sessionPath));
        });
      },
    });

    // Scheduled tasks: the panel, and the dot beside it — a run waiting for an answer, or else a run
    // that has finished since its conversation was last open, as the Claude app marks one.
    const scheduledDot = document.getElementById("scheduled-tasks-dot");
    document.getElementById("scheduled-tasks-btn")?.addEventListener("click", () => {
      closeSidebarOnPhone();
      scheduledPages.openList();
    });
    watchScheduledTasks({ onAttention: (waiting, tasks) => {
      unreadTasks = new Set(tasks.filter((task) => task.unread && task.sessionFile).map((task) => task.sessionFile.split("/").pop()));
      if (scheduledDot) {
        scheduledDot.hidden = !waiting && unreadTasks.size === 0;
        scheduledDot.classList.toggle("unread", !waiting);
        scheduledDot.title = t(waiting ? "sched_status_needs_input" : "sched_unread");
      }
      markScheduledSeen();
    } });
    document.addEventListener("visibilitychange", () => markScheduledSeen());
    // A run is a new conversation, and its time in the list moves as it works.
    network.addMessageListener((m) => { if (m.type === "scheduled_update") refreshSidebar(); });

    const nodeWorkbench = new NodeWorkbench();
    restoreTerminals(webTerminal, nodeWorkbench);
    document.getElementById("nodes-btn")?.addEventListener("click", () => nodeWorkbench.open());
    document.getElementById("more-nodes-btn")?.addEventListener("click", () => {
      moreMenuDropdown.style.display = "none";
      nodeWorkbench.open();
    });

    document.getElementById("terminal-btn")?.addEventListener("click", () => webTerminal.toggle());
    document.getElementById("more-terminal-btn")?.addEventListener("click", () => {
      moreMenuDropdown.style.display = "none";
      webTerminal.toggle();
    });

    window.addEventListener("keydown", (e) => {
      if (e.defaultPrevented || e.repeat || e.isComposing || e.keyCode === 229 || !(e.ctrlKey || e.metaKey)) return;
      if (e.key !== "`" && e.key !== "k" && e.key !== "K") return;
      if (chatShortcutBlocked()) return;
      e.preventDefault();
      if (e.key === "`") webTerminal.toggle();
      else openSessionSearch();
    });

    onLocaleChanged(() => { refreshSidebar(); loadPanels(); workspace?.render(active); });
    boot();

