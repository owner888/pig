import { clientId, network } from "../network.js";
import { __t } from "../i18n.js";
import { autoFocus, escapeHtml, copyText } from "../utils.js";
import { terminalTheme } from "../theme.js";
import { loadXterm } from "../xterm-loader.js";
import { bindTerminalTouchScroll, terminalKeys } from "../terminal-touch.js";
import { bindTerminalSession } from "../terminal-session.js";

/**
 * WebTerminal Component
 *
 * Full-featured interactive PTY pseudo-terminal powered by xterm.js:
 * - Real terminal emulation (supports vim, htop, less, interactive git, ssh)
 * - Multi-tab terminal sessions (create, close, switch tabs)
 * - 16ms micro-batching non-blocking streaming
 * - Window sizing and auto-fit on drawer resize / maximize
 * - Terminal palette from the active theme's tokens (terminalTheme())
 * - Native clipboard copy / paste
 */
export class WebTerminal {
  constructor({ getActiveCwd, onCwdChanged }) {
    this.getActiveCwd = getActiveCwd;
    this.onCwdChanged = onCwdChanged;
    this.cwd = getActiveCwd() || "";

    this.isOpen = false;
    this.isMaximized = false;
    this.blockEnterRepeat = false;
    this.tabs = [];
    this.activeTabId = null;
    this.tabCounter = 1;

    this.initElement();
    this.observeTheme();
  }

  initElement() {
    this.element = document.createElement("div");
    this.element.className = "web-terminal-drawer";
    this.element.style.display = "none";

    this.element.innerHTML = `
      <div class="web-term-header">
        <div class="web-term-header-left">
          <span class="web-term-icon">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
              <polyline points="4 17 10 11 4 5"></polyline>
              <line x1="12" y1="19" x2="20" y2="19"></line>
            </svg>
          </span>
          <div class="web-term-tabs-container">
            <div class="web-term-tabs-list" id="web-term-tabs-list"></div>
            <button class="web-term-add-tab-btn" id="web-term-add-tab-btn" title="${escapeHtml(__t("term_new_tab"))}">+</button>
          </div>
          <span class="web-term-cwd" title="${escapeHtml(__t("term_copy_path"))}">~</span>
        </div>
        <div class="web-term-header-right">
          <button class="web-term-quick-btn" data-cmd="git status" title="git status">git status</button>
          <button class="web-term-quick-btn" data-cmd="ls -la" title="ls -la">ls -la</button>
          <button class="web-term-btn term-clipboard" title="${escapeHtml(__t("term_clipboard"))}">⎘</button>
          <button class="web-term-btn web-term-clear-btn" title="${escapeHtml(__t("term_clear"))}">🧹</button>
          <button class="web-term-btn web-term-max-btn" title="${escapeHtml(__t("term_fullscreen"))}">⛶</button>
          <button class="web-term-btn web-term-close-btn" title="${escapeHtml(__t("close"))}">✕</button>
        </div>
      </div>
      <div class="web-term-viewport" id="web-term-viewport"></div>
    `;

    this.tabsListEl = this.element.querySelector("#web-term-tabs-list");
    this.addTabBtn = this.element.querySelector("#web-term-add-tab-btn");
    this.viewportEl = this.element.querySelector("#web-term-viewport");
    this.cwdBadge = this.element.querySelector(".web-term-cwd");
    this.clipboardBtn = this.element.querySelector(".term-clipboard");
    this.updateKeys = terminalKeys(this.element, this.clipboardBtn);

    this.bindEvents();
    document.body.appendChild(this.element);
  }

  bindEvents() {
    this.element.querySelector(".web-term-close-btn").addEventListener("click", () => this.close());
    this.element.querySelector(".web-term-clear-btn").addEventListener("click", () => this.clearActive());
    this.element.querySelector(".web-term-max-btn").addEventListener("click", () => this.toggleMaximize());
    this.addTabBtn.addEventListener("click", () => this.createTab());

    this.cwdBadge.addEventListener("click", () => {
      const activeCwd = this.tabs.find(t => t.id === this.activeTabId)?.cwd || this.getActiveCwd() || this.cwd;
      copyText(activeCwd).then(() => {
        this.cwdBadge.textContent = "✓ " + __t("copied");
        setTimeout(() => this.updateCwdBadge(), 1200);
      }, (error) => console.error("Copy failed:", error));
    });

    this.element.querySelectorAll(".web-term-quick-btn").forEach((btn) => {
      btn.addEventListener("click", () => {
        const cmd = btn.getAttribute("data-cmd");
        if (cmd) {
          this.sendInput(cmd + "\r");
        }
      });
    });

    window.addEventListener("resize", () => {
      if (this.isOpen) {
        this.fitActiveTab();
      }
    });

    if (typeof ResizeObserver !== "undefined") {
      this.resizeObserver = new ResizeObserver(() => {
        if (this.isOpen) {
          this.fitActiveTab();
        }
      });
      this.resizeObserver.observe(this.viewportEl);
    }

    this.viewportEl.addEventListener("click", () => {
      const tab = this.tabs.find((t) => t.id === this.activeTabId);
      if (tab && tab.term) {
        tab.term.focus();
      }
    });
  }


  observeTheme() {
    const observer = new MutationObserver(() => {
      const newTheme = terminalTheme();
      for (const t of this.tabs) {
        if (t.term) {
          t.term.options.theme = newTheme;
        }
      }
    });
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
  }

  async createTab(command = null, name = null, prior = null) {
    // One at a time: a second open while xterm is still on its way would make a second tab.
    if (this.loadingTab || (this.restoring && !prior)) return;
    this.loadingTab = true;
    let Terminal, FitAddon;
    try {
      ({ Terminal, FitAddon } = await loadXterm());
    } catch (e) {
      console.error("Could not load the terminal:", e);
      return;
    } finally {
      this.loadingTab = false;
    }

    if (!prior && !network.isOpen()) return;
    const id = prior?.id || "term-" + Math.random().toString(36).slice(2, 9);
    const tabName = name || `Term ${this.tabCounter++}`;
    const targetCwd = prior?.cwd || this.getActiveCwd() || this.cwd || "/";

    const container = document.createElement("div");
    container.className = "web-term-xterm-instance";
    container.style.display = "block";
    this.viewportEl.appendChild(container);

    const term = new Terminal({
      ...(prior ? { cols: prior.cols, rows: prior.rows } : {}),
      theme: terminalTheme(),
      fontFamily: '"SF Mono", "JetBrains Mono", ui-monospace, Menlo, Consolas, monospace',
      fontSize: 13,
      cursorBlink: true,
      scrollback: 8000,
      allowProposedApi: true,
    });

    const fit = new FitAddon();
    term.loadAddon(fit);
    term.open(container);
    bindTerminalTouchScroll(term, this.clipboardBtn);

    term.attachCustomKeyEventHandler((event) => {
      if (event.type !== "keydown") return true;
      if (event.key === "Enter" && this.blockEnterRepeat) {
        if (event.repeat) {
          event.preventDefault();
          return false;
        }
        this.blockEnterRepeat = false;
      }

      // Native copy / paste binding
      const key = event.key?.toLowerCase();
      if ((event.ctrlKey || event.metaKey) && key === "v") {
        return false;
      }
      if (event.ctrlKey && !event.shiftKey && !event.altKey && key === "c") {
        if (term.hasSelection()) {
          const ta = term.textarea;
          if (ta) {
            ta.value = term.getSelection();
            ta.select();
          }
          return false;
        }
      }
      return true;
    });

    const tab = {
      id,
      name: tabName,
      cwd: targetCwd,
      container,
      term,
      fit,
      exited: false,
    };
    tab.detach = bindTerminalSession(tab, () => this.renderTabs(), !!prior);

    this.tabs.push(tab);
    this.renderTabs();
    this.switchTab(id);

    if (prior) return tab;

    // Initial spawn on backend
    requestAnimationFrame(() => {
      if (!this.tabs.includes(tab) || tab.reconnecting || tab.exited) return;
      try {
        fit.fit();
      } catch (e) {}

      // Guard against layout-in-progress / 0px dimensions (clamp to minimum 20x4 or 80x24 default)
      const initialCols = term.cols && term.cols >= 20 ? term.cols : 80;
      const initialRows = term.rows && term.rows >= 4 ? term.rows : 24;

      network.send({
        type: "terminal_create", clientId,
        terminalId: id,
        cwd: targetCwd,
        cols: initialCols,
        rows: initialRows,
        command: command || undefined,
      });
    });

    return tab;
  }

  switchTab(id) {
    const tab = this.tabs.find((t) => t.id === id);
    if (!tab) return;

    this.activeTabId = id;
    this.updateCwdBadge();

    for (const t of this.tabs) {
      if (t.id === id) {
        t.container.style.display = "block";
      } else {
        t.container.style.display = "none";
      }
    }

    this.renderTabs();

    requestAnimationFrame(() => {
      if (tab.id !== this.activeTabId || !this.isOpen) return;
      try {
        tab.fit.fit();
        network.send({
          type: "terminal_resize",
          terminalId: tab.id,
          cols: tab.term.cols,
          rows: tab.term.rows,
        });
      } catch (e) {}
      autoFocus(tab.term);
    });
  }

  closeTab(id, e) {
    if (e) {
      e.stopPropagation();
    }

    const index = this.tabs.findIndex((t) => t.id === id);
    if (index === -1) return;

    const tab = this.tabs[index];
    if (!tab.exited && !network.isOpen()) return;
    network.send({ type: "terminal_kill", terminalId: id });

    tab.detach();
    tab.term.dispose();
    tab.container.remove();
    this.tabs.splice(index, 1);

    if (this.activeTabId === id) {
      const nextTab = this.tabs[index] || this.tabs[index - 1] || null;
      if (nextTab) {
        this.switchTab(nextTab.id);
      } else {
        this.activeTabId = null;
        this.close();
      }
    } else {
      this.renderTabs();
    }
  }

  renderTabs() {
    this.updateKeys(this.tabs.find(t => t.id === this.activeTabId));
    this.tabsListEl.innerHTML = "";

    for (const t of this.tabs) {
      const tabEl = document.createElement("div");
      tabEl.className = "web-term-tab" + (t.id === this.activeTabId ? " active" : "");
      tabEl.innerHTML = `
        <span class="web-term-tab-name">${escapeHtml(t.name)}</span>
        ${t.exited ? `<span class="web-term-tab-status">[exit]</span>` : ""}
        ${t.reconnecting ? `<span class="web-term-tab-status">${escapeHtml(__t("disconnected"))}</span>` : ""}
        <button class="web-term-tab-close" title="${escapeHtml(__t("close"))}">×</button>
      `;

      tabEl.addEventListener("click", () => this.switchTab(t.id));
      const close = tabEl.querySelector(".web-term-tab-close");
      close.disabled = !!t.reconnecting;
      close.addEventListener("click", (e) => this.closeTab(t.id, e));

      this.tabsListEl.appendChild(tabEl);
    }
  }

  fitActiveTab() {
    const tab = this.tabs.find((t) => t.id === this.activeTabId);
    if (tab && tab.fit && tab.term) {
      try {
        tab.fit.fit();
        // Only send resize if terminal has legitimate dimensions (>10 cols, >2 rows)
        if (tab.term.cols >= 10 && tab.term.rows >= 2) {
          network.send({
            type: "terminal_resize",
            terminalId: tab.id,
            cols: tab.term.cols,
            rows: tab.term.rows,
          });
        }
      } catch (e) {}
    }
  }


  clearActive() {
    const tab = this.tabs.find((t) => t.id === this.activeTabId);
    if (tab && tab.term) {
      tab.term.clear();
      this.sendInput("\x0c"); // Ctrl+L
    }
  }

  focusFromEnter() {
    const tab = this.tabs.find((t) => t.id === this.activeTabId);
    if (!tab || tab.exited || tab.reconnecting) return false;

    // Holding the Enter that restored focus must not run a command in the shell.
    this.blockEnterRepeat = true;
    tab.term.focus();
    return true;
  }

  sendInput(data) {
    const tab = this.tabs.find((t) => t.id === this.activeTabId);
    if (!tab || tab.exited || tab.reconnecting) return;
    network.send({
      type: "terminal_input",
      terminalId: tab.id,
      data,
    });
  }

  updateCwdBadge() {
    const targetCwd = this.tabs.find(t => t.id === this.activeTabId)?.cwd || this.getActiveCwd() || this.cwd || "~";
    this.cwdBadge.textContent = targetCwd.length > 36 ? "..." + targetCwd.slice(-33) : targetCwd;
    this.cwdBadge.title = targetCwd;
  }

  toggle() {
    if (this.isOpen) {
      this.close();
    } else {
      this.open();
    }
  }

  open() {
    this.element.style.display = "flex";
    requestAnimationFrame(() => {
      this.element.classList.add("visible");
      this.isOpen = true;
      this.updateKeys(this.tabs.find(t => t.id === this.activeTabId));
      this.updateCwdBadge();

      if (this.tabs.length === 0) {
        this.createTab();
      } else {
        this.fitActiveTab();
        const tab = this.tabs.find((t) => t.id === this.activeTabId);
        if (tab && tab.term) {
          autoFocus(tab.term);
        }
      }

      // Re-fit once CSS slide-in transition finishes (220ms)
      setTimeout(() => {
        if (this.isOpen) {
          this.fitActiveTab();
          const tab = this.tabs.find((t) => t.id === this.activeTabId);
          autoFocus(tab?.term);
        }
      }, 240);
    });
  }

  close() {
    this.updateKeys(null);
    this.element.classList.remove("visible");
    this.isOpen = false;
    setTimeout(() => {
      if (!this.isOpen) {
        this.element.style.display = "none";
      }
    }, 220);
  }

  toggleMaximize() {
    this.isMaximized = !this.isMaximized;
    this.element.classList.toggle("maximized", this.isMaximized);
    const maxBtn = this.element.querySelector(".web-term-max-btn");
    if (maxBtn) {
      maxBtn.textContent = this.isMaximized ? "🗗" : "⛶";
    }
    setTimeout(() => this.fitActiveTab(), 220);
  }
}
