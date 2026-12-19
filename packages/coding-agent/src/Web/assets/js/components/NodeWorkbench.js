import { clientId, network } from "../network.js";
import { autoFocus, escapeHtml } from "../utils.js";
import { attachSelectSheet } from "./SelectSheet.js";
import { t, applyI18n } from "../i18n.js";
import { terminalTheme } from "../theme.js";
import { loadXterm } from "../xterm-loader.js";
import { bindTerminalTouchScroll, terminalKeys } from "../terminal-touch.js";
import { bindTerminalSession } from "../terminal-session.js";

/**
 * NodeWorkbench Component
 *
 * Full-featured SSH Node Workbench & SFTP File Explorer:
 * - Remote SSH Nodes management (CRUD, group organization, OpenSSH ~/.ssh/config discovery)
 * - Host key SHA-256 fingerprint verification and trust prompt
 * - Interactive Remote SSH Terminal powered by xterm.js
 * - SFTP remote directory browser and 512 KiB file editor/viewer
 */
export class NodeWorkbench {
  constructor() {
    this.nodes = [];
    this.selectedNodeId = null;
    this.pendingConnect = null;
    this.activeSubTab = "terminal"; // "terminal" | "sftp"

    // Remote terminals: nodeId => array of { id, term, fit, container, active }
    this.remoteTerminals = new Map();
    this.activeTerminalIds = new Map(); // nodeId => terminalId

    // SFTP state
    this.currentRemotePath = "/";
    this.remoteEntries = [];
    this.fileRequest = null;
    this.pendingSave = null;

    this.isOpen = false;
    this.initElement();
    this.initNetwork();
  }

  initElement() {
    this.element = document.createElement("div");
    this.element.className = "node-workbench-modal modal-backdrop";
    this.element.style.display = "none";

    this.element.innerHTML = `
      <div class="node-workbench-window">
        <div class="node-workbench-sidebar">
          <div class="node-sidebar-header">
            <div class="node-sidebar-title-row">
              <span class="node-sidebar-title" data-i18n="nodes_title">SSH 节点工作台</span>
              <button class="node-btn-icon node-mobile-close" data-i18n-attr="title:close">✕</button>
              <button class="node-btn-icon node-add-btn" data-i18n-attr="title:add_node" title="Add Node">+</button>
            </div>
            <div class="node-sidebar-search-row">
              <input type="text" class="node-search-input" data-i18n-attr="placeholder:node_search_placeholder" placeholder="Search..." spellcheck="false">
            </div>
          </div>
          <div class="node-sidebar-list" id="node-sidebar-list">
            <div class="node-empty-hint" data-i18n="loading">Loading...</div>
          </div>
          <div class="node-sidebar-footer">
            <button class="node-import-btn" id="node-refresh-ssh-btn" data-i18n="node_refresh_ssh">刷新 ~/.ssh/config</button>
          </div>
        </div>

        <div class="node-workbench-content">
          <div class="node-content-header" id="node-content-header" style="display:none;">
            <button class="node-btn-icon node-mobile-back" data-i18n-attr="title:nodes_title">←</button>
            <div class="node-header-info">
              <span class="node-header-name" id="node-header-name">Node</span>
              <span class="node-header-target" id="node-header-target">user@host:22</span>
              <span class="node-badge" id="node-badge-status" data-i18n="node_disconnected">Not connected</span>
              <span class="node-badge-fp" id="node-badge-fp" style="display:none;"></span>
            </div>
            <div class="node-header-actions">
              <button class="node-action-btn" id="node-connect-btn" data-i18n="node_connect">连接</button>
              <button class="node-action-btn node-btn-danger" id="node-disconnect-btn" style="display:none;" data-i18n="node_disconnect">断开</button>
              <button class="node-action-btn" id="node-edit-btn" data-i18n="edit_node">编辑</button>
              <button class="node-close-window-btn" id="node-close-window-btn">✕</button>
            </div>
          </div>

          <!-- Sub-tabs bar: SSH Terminal vs SFTP Files -->
          <div class="node-subtabs-bar" id="node-subtabs-bar" style="display:none;">
            <div class="node-subtabs-left">
              <button class="node-subtab-btn active" data-subtab="terminal" data-i18n="node_terminal">SSH 终端</button>
              <button class="node-subtab-btn" data-subtab="sftp" data-i18n="node_sftp">SFTP 文件</button>
            </div>
            <div class="node-subtabs-right" id="node-terminal-tabs-ctrl">
              <div class="web-term-tabs-list"></div>
              <button class="node-subtab-add-term" id="node-add-term-btn" data-i18n-attr="title:node_new_terminal" title="New Terminal">+</button>
              <button class="web-term-btn term-clipboard" data-i18n-attr="title:term_clipboard">⎘</button>
              <button class="web-term-btn node-max-btn" data-i18n-attr="title:term_fullscreen" aria-pressed="false">⛶</button>
            </div>
          </div>

          <!-- Empty View -->
          <div class="node-empty-view" id="node-empty-view">
            <div class="node-empty-icon">🖥️</div>
            <div class="node-empty-title" data-i18n="nodes_title">SSH 节点工作台</div>
            <div class="node-empty-desc" data-i18n="node_empty_desc"></div>
          </div>

          <!-- Terminal Workspace Pane -->
          <div class="node-pane-terminal" id="node-pane-terminal" style="display:none;">
            <div class="node-terminal-instances" id="node-terminal-instances"></div>
          </div>

          <!-- SFTP Workspace Pane -->
          <div class="node-pane-sftp" id="node-pane-sftp" style="display:none;">
            <div class="node-sftp-toolbar">
              <button class="node-sftp-up-btn" id="node-sftp-up-btn" data-i18n-attr="title:node_up" title="Up">↑</button>
              <input type="text" class="node-sftp-path-input" id="node-sftp-path-input" value="/">
              <button class="node-sftp-browse-btn" id="node-sftp-browse-btn" data-i18n="node_browse">浏览</button>
            </div>
            <div class="node-sftp-filelist" id="node-sftp-filelist"></div>
          </div>
        </div>
      </div>
    `;

    this.sidebarListEl = this.element.querySelector("#node-sidebar-list");
    this.searchInput = this.element.querySelector(".node-search-input");
    this.contentHeader = this.element.querySelector("#node-content-header");
    this.headerNameEl = this.element.querySelector("#node-header-name");
    this.headerTargetEl = this.element.querySelector("#node-header-target");
    this.statusBadgeEl = this.element.querySelector("#node-badge-status");
    this.fpBadgeEl = this.element.querySelector("#node-badge-fp");
    this.connectBtn = this.element.querySelector("#node-connect-btn");
    this.disconnectBtn = this.element.querySelector("#node-disconnect-btn");
    this.editBtn = this.element.querySelector("#node-edit-btn");
    this.closeWindowBtn = this.element.querySelector("#node-close-window-btn");
    this.subtabsBar = this.element.querySelector("#node-subtabs-bar");
    this.emptyView = this.element.querySelector("#node-empty-view");
    this.paneTerminal = this.element.querySelector("#node-pane-terminal");
    this.clipboardBtn = this.element.querySelector(".term-clipboard");
    this.updateKeys = terminalKeys(this.paneTerminal, this.clipboardBtn);
    this.maxBtn = this.element.querySelector(".node-max-btn");
    this.maxBtn.addEventListener("click", () => this.maximize(!this.element.classList.contains("maximized")));
    this.element.querySelector(".node-mobile-back").addEventListener("click", () => this.selectNode(null));
    this.element.querySelector(".node-mobile-close").addEventListener("click", () => this.close());
    this.terminalInstancesEl = this.element.querySelector("#node-terminal-instances");
    this.tabsListEl = this.element.querySelector(".web-term-tabs-list");
    this.paneSftp = this.element.querySelector("#node-pane-sftp");
    this.sftpPathInput = this.element.querySelector("#node-sftp-path-input");
    this.sftpFileListEl = this.element.querySelector("#node-sftp-filelist");

    this.bindEvents();
    document.body.appendChild(this.element);
    // Its `data-i18n` markup is built after the page's own pass at startup.
    applyI18n(this.element);
  }

  bindEvents() {
    this.closeWindowBtn.addEventListener("click", () => this.close());
    this.element.addEventListener("click", (e) => {
      if (e.target === this.element) this.close();
    });

    this.element.querySelector(".node-add-btn").addEventListener("click", () => this.showEditModal());
    this.editBtn.addEventListener("click", () => {
      const node = this.nodes.find((n) => n.id === this.selectedNodeId);
      if (node && node.auth !== "config") this.showEditModal(node);
    });

    this.element.querySelector("#node-refresh-ssh-btn").addEventListener("click", () => this.requestState());

    this.searchInput.addEventListener("input", () => this.renderSidebar());

    this.connectBtn.addEventListener("click", () => this.connectNode());
    this.element.querySelector("#node-add-term-btn").addEventListener("click", () => this.connectNode());

    this.disconnectBtn.addEventListener("click", () => {
      if (!this.selectedNodeId) return;
      this.disconnectNode(this.selectedNodeId);
    });

    this.subtabsBar.querySelectorAll(".node-subtab-btn").forEach((btn) => {
      btn.addEventListener("click", () => {
        const subtab = btn.getAttribute("data-subtab");
        if (subtab) this.switchSubTab(subtab);
      });
    });

    new ResizeObserver(() => {
      const tab = this.activeTerminal();
      if (tab && this.terminalInstancesEl.clientWidth) this.fitTerminal(tab);
    }).observe(this.terminalInstancesEl);

    this.element.querySelector("#node-sftp-browse-btn").addEventListener("click", () => {
      this.browseRemoteDir(this.sftpPathInput.value.trim());
    });

    this.element.querySelector("#node-sftp-up-btn").addEventListener("click", () => {
      const cur = this.sftpPathInput.value.trim().replace(/\/+$/, "") || "/";
      const parts = cur.split("/").filter(Boolean);
      parts.pop();
      const parent = "/" + parts.join("/");
      this.sftpPathInput.value = parent;
      this.browseRemoteDir(parent);
    });

    this.sftpPathInput.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        this.browseRemoteDir(this.sftpPathInput.value.trim());
      }
    });

    this.terminalInstancesEl.addEventListener("click", () => this.activeTerminal()?.term.focus());
  }

  connectNode(forFiles = false) {
    if (!network.isOpen() || !this.selectedNodeId || this.pendingConnect) return;
    const node = this.nodes.find(n => n.id === this.selectedNodeId);
    if (!node || node.removed) return;
    if (node.auth === "config") {
      // Only OpenSSH can check this host, possibly through a jump host.
      if (forFiles) this.browseRemoteDir(this.currentRemotePath);
      else this.openRemoteTerminal(node.id);
      return;
    }
    const requestId = "req-" + Math.random().toString(36).slice(2);
    this.pendingConnect = { requestId, forFiles };
    network.send({ type: "node_request", action: "connect", requestId, nodeId: this.selectedNodeId });
  }

  initNetwork() {
    network.addCloseListener(() => {
      this.fileRequest = this.pendingConnect = null;
      this.finishSave(false);
    });
    network.addOpenListener(() => {
      if (this.isOpen || this.remoteTerminals.size) this.requestState();
    });
    network.addMessageListener((msg) => {
      if (!msg || typeof msg !== "object") return;

      if (msg.type === "node_event") {
        this.handleNodeEvent(msg);
      }
    });
  }

  handleNodeEvent(msg) {
    if (msg.event === "state") {
      const nodes = Array.isArray(msg.data?.nodes) ? [...msg.data.nodes] : [];
      for (const old of this.nodes) {
        const node = nodes.find(n => n.id === old.id);
        // Refreshing a config file must not kill a job on a now-removed alias.
        if (!node && old.auth === "config" && this.hasLiveTerminal(old.id)) {
          nodes.push({ ...old, removed: true });
          if (this.selectedNodeId === old.id) {
            this.fileRequest = null;
            this.switchSubTab("terminal");
          }
          continue;
        }
        if (!node || node.host !== old.host || node.port !== old.port || node.username !== old.username) {
          this.disconnectNode(old.id);
          if (this.selectedNodeId === old.id) this.selectNode(null);
        }
      }
      this.nodes = nodes;
      this.renderSidebar();
      if (this.selectedNodeId) this.updateHeader(this.selectedNodeId);
      return;
    }

    if (msg.event === "failure") {
      if (msg.action === "list" || msg.action === "read") {
        if (msg.requestId !== this.fileRequest || msg.nodeId !== this.selectedNodeId) return;
        this.fileRequest = null;
        this.sftpFileListEl.replaceChildren();
      }
      if (msg.requestId === this.pendingConnect?.requestId) this.pendingConnect = null;
      if (this.pendingSave?.requestId === msg.requestId) this.finishSave(false);
      if (msg.targetChanged) {
        alert(t("node_session_changed"));
        return;
      }
      alert(msg.conflict ? t("node_file_conflict") : t("node_ssh_error", { message: msg.message || t("node_operation_failed") }));
      return;
    }

    if (msg.event === "fingerprint_prompt" || msg.action === "connect" || msg.action === "trust") {
      const pending = this.pendingConnect;
      const nodeId = msg.nodeId ?? msg.data?.nodeId;
      if (!pending || nodeId !== this.selectedNodeId || msg.requestId !== pending.requestId) return;
      if (msg.event === "fingerprint_prompt") {
        this.showFingerprintPrompt(nodeId, msg.data.fingerprint, pending);
        return;
      }
      this.pendingConnect = null;
      if (pending.forFiles) this.browseRemoteDir(this.currentRemotePath);
      else this.openRemoteTerminal(nodeId);
      return;
    }

    if (msg.event !== "result") return;
    if (msg.action === "list" || msg.action === "read") {
      // Even two visits to the same node can have overlapping requests.
      if (msg.nodeId !== this.selectedNodeId || msg.requestId !== this.fileRequest) return;
      this.fileRequest = null;
      if (msg.action === "list") {
        this.directoryTarget = msg.data.target;
        this.remoteEntries = msg.data.entries;
        this.currentRemotePath = msg.data.path;
        this.sftpPathInput.value = this.currentRemotePath;
        this.renderSftpFiles();
      } else {
        this.showFileEditor(msg.nodeId, msg.data.path, msg.data.text, msg.data.target, msg.data.revision);
      }
    } else if (msg.action === "write" && this.pendingSave?.requestId === msg.requestId && msg.nodeId === this.pendingSave.nodeId) {
      this.finishSave(true);
    }
  }

  open() {
    this.element.style.display = "flex";
    this.isOpen = true;
    this.showTerminal();
    this.requestState();
  }

  requestState() {
    network.send({
      type: "node_request",
      action: "state",
      requestId: "init-state",
    });
  }

  maximize(on) {
    this.element.classList.toggle("maximized", on);
    this.maxBtn.setAttribute("aria-pressed", String(on));
    this.maxBtn.textContent = on ? "⊡" : "⛶";
  }

  close() {
    this.maximize(false);
    this.updateKeys(null);
    this.element.style.display = "none";
    this.isOpen = false;
    this.fileRequest = this.pendingConnect = null;
  }

  renderSidebar() {
    const q = this.searchInput.value.toLowerCase().trim();
    const filtered = this.nodes.filter(
      (n) =>
        !q ||
        n.name.toLowerCase().includes(q) ||
        n.host.toLowerCase().includes(q) ||
        (n.group && n.group.toLowerCase().includes(q))
    );

    if (filtered.length === 0) {
      this.sidebarListEl.innerHTML = `<div class="node-empty-hint">${
        escapeHtml(t(this.nodes.length === 0 ? "node_empty_first" : "node_no_match"))
      }</div>`;
      return;
    }

    // Group nodes
    const groups = Object.create(null);
    for (const node of filtered) {
      const g = node.group || "Default";
      groups[g] = groups[g] || [];
      groups[g].push(node);
    }

    let html = "";
    for (const [groupName, groupNodes] of Object.entries(groups)) {
      html += `<div class="node-group-label">${escapeHtml(groupName)}</div>`;
      for (const node of groupNodes) {
        const isSelected = node.id === this.selectedNodeId;
        const isConnected = this.remoteTerminals.get(node.id)?.some(tab => !tab.exited && !tab.starting && !tab.reconnecting);
        html += `
          <div class="node-item ${isSelected ? "active" : ""}" data-node-id="${escapeHtml(node.id)}">
            <div class="node-item-status ${isConnected ? "connected" : ""}"></div>
            <div class="node-item-content">
              <div class="node-item-name">${escapeHtml(node.name)}</div>
              <div class="node-item-target">${escapeHtml(this.nodeTarget(node))}</div>
            </div>
            ${node.auth === "config" ? "" : `<button class="node-item-delete-btn" data-delete-id="${escapeHtml(node.id)}" title="${escapeHtml(t("delete"))}">×</button>`}
          </div>
        `;
      }
    }

    this.sidebarListEl.innerHTML = html;

    this.sidebarListEl.querySelectorAll(".node-item").forEach((el) => {
      el.addEventListener("click", (e) => {
        if (e.target.closest(".node-item-delete-btn")) return;
        const id = el.getAttribute("data-node-id");
        if (!id) return;
        this.selectNode(id);
        if (this.activeSubTab === "terminal" && this.nodes.find(n => n.id === id)?.auth === "config" && !this.remoteTerminals.has(id)) {
          this.connectNode();
        }
      });
    });

    this.sidebarListEl.querySelectorAll(".node-item-delete-btn").forEach((btn) => {
      btn.addEventListener("click", (e) => {
        e.stopPropagation();
        const id = btn.getAttribute("data-delete-id");
        if (id && confirm(t("node_delete_confirm"))) {
          network.send({
            type: "node_request",
            action: "delete",
            requestId: "del-" + id,
            nodeId: id,
          });
          // The state broadcast removes the node after the server accepts the deletion.
        }
      });
    });
  }

  selectNode(id) {
    if (id !== this.selectedNodeId) {
      this.fileRequest = this.pendingConnect = null;
      this.remoteEntries = [];
      this.sftpFileListEl.replaceChildren();
      this.directoryTarget = null;
      this.currentRemotePath = this.nodes.find(n => n.id === id)?.defaultDir || "/";
      this.sftpPathInput.value = this.currentRemotePath;
    }
    if (!id) this.maximize(false);
    this.selectedNodeId = id;
    this.element.classList.toggle("node-selected", !!id);
    this.emptyView.style.display = id ? "none" : "flex";
    this.contentHeader.style.display = id ? "flex" : "none";
    this.subtabsBar.style.display = id ? "flex" : "none";

    this.switchSubTab(this.activeSubTab);
  }

  nodeTarget(node) {
    if (node.removed) return t("node_alias_removed");
    if (node.auth === "config") return `ssh ${node.name}`;
    return `${node.username}@${node.host}:${node.port}`;
  }

  updateHeader(id) {
    const node = this.nodes.find((n) => n.id === id);
    if (!node) return;

    this.headerNameEl.textContent = node.name;
    this.subtabsBar.querySelector(".node-subtabs-right").dataset.label = node.name;
    this.headerTargetEl.textContent = this.nodeTarget(node);
    this.editBtn.style.display = node.auth === "config" ? "none" : "";
    this.connectBtn.disabled = !!node.removed;
    this.element.querySelector("#node-add-term-btn").disabled = !!node.removed;
    this.subtabsBar.querySelector('[data-subtab="sftp"]').disabled = !!node.removed;

    const isConnected = this.hasLiveTerminal(id);
    const reconnecting = this.remoteTerminals.get(id)?.some(tab => tab.reconnecting);
    this.disconnectBtn.disabled = !!reconnecting;
    const tab = this.activeTerminal();
    const status = tab?.reconnecting ? "disconnected" : tab?.starting ? "node_starting" :
      tab?.exitCode === 255 ? "node_ssh_failed" : tab && !tab.exited ? "node_connected" : "node_disconnected";
    this.statusBadgeEl.textContent = t(status);
    this.statusBadgeEl.className = "node-badge " + (status === "node_connected" ? "connected" : "");

    const policy = node.auth === "config" && !tab?.exited && tab?.keepAlive;
    this.fpBadgeEl.classList.toggle("node-keepalive", !!policy);
    if (node.auth === "config") {
      this.fpBadgeEl.style.display = "inline-flex";
      this.fpBadgeEl.textContent = !policy ? "OpenSSH" : policy.interval
        ? t("node_keepalive", policy) : t("node_keepalive_off");
      this.fpBadgeEl.title = t("node_config_trust");
    } else if (node.fingerprint) {
      this.fpBadgeEl.style.display = "inline-block";
      this.fpBadgeEl.textContent = "🔒 " + (node.fingerprint.length > 20 ? node.fingerprint.slice(0, 18) + "…" : node.fingerprint);
      this.fpBadgeEl.title = node.fingerprint;
    } else {
      this.fpBadgeEl.style.display = "none";
    }

    this.connectBtn.style.display = isConnected ? "none" : "inline-flex";
    this.disconnectBtn.style.display = isConnected ? "inline-flex" : "none";
  }

  disconnectNode(id) {
    if (this.selectedNodeId === id) this.pendingConnect = null;
    for (const tab of [...(this.remoteTerminals.get(id) || [])]) this.closeTerminal(id, tab);
  }

  hasLiveTerminal(id) {
    return this.remoteTerminals.get(id)?.some(tab => !tab.exited);
  }

  activeTerminal() {
    const id = this.selectedNodeId;
    return this.remoteTerminals.get(id)?.find(tab => tab.id === this.activeTerminalIds.get(id));
  }

  switchSubTab(tabName) {
    if (tabName !== this.activeSubTab) this.pendingConnect = null;
    if (tabName !== "terminal") this.maximize(false);
    this.activeSubTab = tabName;
    this.element.querySelectorAll(".node-subtab-btn").forEach((btn) => {
      btn.classList.toggle("active", btn.getAttribute("data-subtab") === tabName);
    });
    const terminal = tabName === "terminal" && this.selectedNodeId;
    if (terminal) this.fileRequest = null;
    this.paneTerminal.style.display = terminal ? "flex" : "none";
    this.paneSftp.style.display = tabName === "sftp" && this.selectedNodeId ? "flex" : "none";
    this.element.querySelector("#node-terminal-tabs-ctrl").style.display = terminal ? "flex" : "none";
    this.showTerminal();
    if (tabName === "sftp" && this.selectedNodeId) {
      if (this.nodes.find(n => n.id === this.selectedNodeId)?.pinned) this.browseRemoteDir(this.currentRemotePath);
      else this.connectNode(true);
    }
  }

  async openRemoteTerminal(nodeId, prior = null) {
    // xterm on first use (`xterm-loader.js`); one at a time, so a double open is not two tabs.
    if (this.loadingTerminal || (this.restoring && !prior)) return;
    const node = this.nodes.find(n => n.id === nodeId);
    this.loadingTerminal = true;
    let Terminal, FitAddon;
    try {
      ({ Terminal, FitAddon } = await loadXterm());
    } catch (e) {
      console.error("Could not load the terminal:", e);
      return;
    } finally {
      this.loadingTerminal = false;
    }

    const current = this.nodes.find(n => n.id === nodeId);
    if (!prior && (!network.isOpen() || !this.isOpen || this.activeSubTab !== "terminal" || this.selectedNodeId !== nodeId ||
        !node || !current || current.removed ||
        current.host !== node.host || current.port !== node.port || current.username !== node.username)) return;
    if (prior && !current) this.nodes.push(prior.node);
    const termId = prior?.id || "ssh-" + Math.random().toString(36).slice(2, 9);
    const container = document.createElement("div");
    container.className = "node-xterm-instance";
    container.style.display = "block";
    this.terminalInstancesEl.appendChild(container);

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

    const tab = { id: termId, term, fit, container, exited: false, starting: !prior, keepAlive: prior?.node.keepAlive };
    term.options.disableStdin = true;
    tab.detach = bindTerminalSession(tab, () => this.renderTerminals(), !!prior);
    const terms = this.remoteTerminals.get(nodeId) || [];
    terms.push(tab);
    this.remoteTerminals.set(nodeId, terms);
    this.activeTerminalIds.set(nodeId, termId);
    if (prior) {
      this.showTerminal();
      return;
    }
    this.switchSubTab("terminal");
    fit.fit();
    network.send({
      type: "node_request", action: "terminal_open", requestId: "open-" + termId,
      nodeId, clientId, terminalId: termId, payload: { cols: term.cols, rows: term.rows },
    });
  }

  closeTerminal(nodeId, tab) {
    if (!tab.exited && !network.isOpen()) return;
    network.send({ type: "terminal_kill", terminalId: tab.id });
    tab.detach();
    tab.term.dispose();
    tab.container.remove();
    const tabs = this.remoteTerminals.get(nodeId);
    const index = tabs.indexOf(tab);
    tabs.splice(index, 1);
    if (!tabs.length) {
      this.remoteTerminals.delete(nodeId);
      this.activeTerminalIds.delete(nodeId);
      if (this.nodes.find(n => n.id === nodeId)?.removed) {
        this.nodes = this.nodes.filter(n => n.id !== nodeId);
        if (this.selectedNodeId === nodeId) this.selectNode(null);
      }
    } else if (this.activeTerminalIds.get(nodeId) === tab.id) {
      this.activeTerminalIds.set(nodeId, (tabs[index] || tabs[index - 1]).id);
    }
    this.showTerminal();
  }

  renderTerminals() {
    this.renderSidebar();
    const id = this.selectedNodeId;
    this.updateKeys(this.isOpen && this.activeSubTab === "terminal" ? this.activeTerminal() : null);
    if (id) this.updateHeader(id);
    this.tabsListEl.replaceChildren();
    for (const [index, tab] of (this.remoteTerminals.get(id) || []).entries()) {
      const el = document.createElement("div");
      el.className = "web-term-tab" + (tab === this.activeTerminal() ? " active" : "");
      el.textContent = `SSH ${index + 1}` + (tab.exited ? ` [${tab.exitCode ?? "exit"}]` :
        tab.reconnecting ? ` ${t("disconnected")}` : tab.starting ? " …" : "");
      if (tab.exitCode === 255) el.title = t("node_ssh_failed");
      el.addEventListener("click", () => {
        this.activeTerminalIds.set(id, tab.id);
        this.showTerminal();
      });
      const close = document.createElement("button");
      close.className = "web-term-tab-close";
      close.title = t("close");
      close.textContent = "×";
      close.disabled = !!tab.reconnecting;
      close.addEventListener("click", e => {
        e.stopPropagation();
        this.closeTerminal(id, tab);
      });
      el.append(close);
      this.tabsListEl.append(el);
    }
  }

  showTerminal() {
    const active = this.activeSubTab === "terminal" ? this.activeTerminal() : null;
    // All nodes share one viewport. Hide and blur the old shell even if the new node has none.
    for (const tabs of this.remoteTerminals.values()) {
      for (const tab of tabs) {
        if (tab !== active && tab.container.contains(document.activeElement)) tab.term.blur();
        tab.container.style.display = tab === active ? "block" : "none";
      }
    }
    this.renderTerminals();
    if (!active) return;
    requestAnimationFrame(() => {
      if (!this.isOpen || this.activeSubTab !== "terminal" || active !== this.activeTerminal()) return;
      this.fitTerminal(active);
      this.tabsListEl.querySelector(".active")?.scrollIntoView({ block: "nearest", inline: "nearest" });
      autoFocus(active.term);
    });
  }

  fitTerminal(tab) {
    tab.fit.fit();
    if (!tab.exited && !tab.reconnecting) {
      network.send({ type: "terminal_resize", terminalId: tab.id, cols: tab.term.cols, rows: tab.term.rows });
    }
  }

  browseRemoteDir(path) {
    this.requestFile("list", path);
  }

  requestFile(action, path, target) {
    if (!network.isOpen() || !this.selectedNodeId) return;
    this.fileRequest = action + "-" + Math.random().toString(36).slice(2);
    network.send({
      type: "node_request", action, requestId: this.fileRequest,
      nodeId: this.selectedNodeId, payload: { path, target },
    });
  }

  renderSftpFiles() {
    if (!this.remoteEntries.length) {
      this.sftpFileListEl.innerHTML = `<div class="node-empty-hint">${escapeHtml(t("node_empty_dir"))}</div>`;
      return;
    }

    let html = `
      <table class="node-sftp-table">
        <thead>
          <tr>
            <th style="width:40px;"></th>
            <th>${escapeHtml(t("node_name"))}</th>
            <th style="width:100px; text-align:right;">${escapeHtml(t("node_size"))}</th>
          </tr>
        </thead>
        <tbody>
    `;

    for (const item of this.remoteEntries) {
      const isDir = item.type === "dir";
      const icon = isDir ? "📁" : "📄";
      const sizeStr = isDir ? "-" : this.formatSize(item.size);
      html += `
        <tr class="node-sftp-row" data-name="${escapeHtml(item.name)}" data-is-dir="${isDir ? "1" : "0"}">
          <td style="text-align:center;">${icon}</td>
          <td class="node-sftp-name ${isDir ? "dir" : "file"}">${escapeHtml(item.name)}</td>
          <td style="text-align:right; color:var(--color-dim);">${sizeStr}</td>
        </tr>
      `;
    }

    html += `</tbody></table>`;
    this.sftpFileListEl.innerHTML = html;

    this.sftpFileListEl.querySelectorAll(".node-sftp-row").forEach((row) => {
      row.addEventListener("click", () => {
        const name = row.getAttribute("data-name");
        const isDir = row.getAttribute("data-is-dir") === "1";
        const basePath = this.currentRemotePath.replace(/\/+$/, "");
        const target = basePath + "/" + name;

        this.requestFile(isDir ? "list" : "read", target, this.directoryTarget);
      });
    });
  }

  formatSize(bytes) {
    if (!bytes || bytes < 1024) return (bytes || 0) + " B";
    if (bytes < 1048576) return (bytes / 1024).toFixed(1) + " KB";
    return (bytes / 1048576).toFixed(1) + " MB";
  }

  finishSave(success) {
    if (!this.pendingSave) return;
    const { modal, dismiss } = this.pendingSave;
    this.pendingSave = null;
    if (success) dismiss();
    else modal.querySelectorAll("button, textarea").forEach(el => el.disabled = false);
  }

  showFileEditor(nodeId, path, text, target, revision) {
    const source = this.nodes.find(n => n.id === nodeId);
    if (!source) return;
    const modal = document.createElement("div");
    modal.className = "modal-backdrop node-workbench-dialog";
    modal.innerHTML = `
      <div class="modal-card" style="width:720px; max-width:92vw;">
        <div class="modal-header">
          <div class="modal-title">📄 ${escapeHtml(source.name)} · ${escapeHtml(path)}</div>
          <button class="modal-close-btn" id="sftp-edit-close">✕</button>
        </div>
        <div style="padding:14px;">
          <textarea class="node-editor-textarea" style="width:100%; height:380px; font-family:var(--font-mono); font-size:var(--text-sm); background:var(--color-background); border:1px solid var(--color-border); color:var(--color-text-primary); padding:10px; border-radius:var(--radius-md); resize:none;" spellcheck="false" autocomplete="off"></textarea>
        </div>
        <div class="modal-footer" style="padding:10px 14px; display:flex; justify-content:flex-end; gap:8px;">
          <button class="btn btn-secondary" id="sftp-edit-cancel">${escapeHtml(t("cancel"))}</button>
          <button class="btn btn-primary" id="sftp-edit-save">${escapeHtml(t("node_save_remote"))}</button>
        </div>
      </div>
    `;

    document.body.appendChild(modal);

    const editor = modal.querySelector(".node-editor-textarea");
    // HTML drops an initial newline inside textarea. Assign text directly and compare
    // against the browser's LF view, not the original CRLF bytes used for the revision.
    editor.value = text;
    const initial = editor.value;
    const warn = event => {
      event.preventDefault();
      event.returnValue = true;
    };
    const dismiss = () => {
      window.removeEventListener("beforeunload", warn);
      modal.remove();
    };
    const cancel = () => {
      if (editor.value === initial || confirm(t("node_discard_changes"))) dismiss();
    };
    editor.addEventListener("input", () => {
      if (editor.value !== initial) window.addEventListener("beforeunload", warn);
      else window.removeEventListener("beforeunload", warn);
    });
    modal.querySelector("#sftp-edit-close").addEventListener("click", cancel);
    modal.querySelector("#sftp-edit-cancel").addEventListener("click", cancel);

    modal.querySelector("#sftp-edit-save").addEventListener("click", () => {
      const node = this.nodes.find(n => n.id === nodeId);
      if (nodeId !== this.selectedNodeId || !node || node.removed || node.host !== source.host ||
          node.port !== source.port || node.username !== source.username) {
        alert(t("node_target_changed"));
        return;
      }
      if (!network.isOpen()) {
        alert(t("disconnected"));
        return;
      }
      const requestId = "write-" + Math.random().toString(36).slice(2);
      this.pendingSave = { requestId, modal, nodeId, dismiss };
      let content = editor.value;
      if (text.includes("\r")) {
        const endings = text.match(/\r\n?|\n/g);
        let line = 0;
        content = content.replace(/\n/g, () => endings[line++] ?? endings[0]);
      }
      modal.querySelectorAll("button, textarea").forEach(el => el.disabled = true);
      network.send({
        type: "node_request", action: "write", requestId, nodeId,
        payload: { path, text: content, target, revision },
      });
    });
  }

  showFingerprintPrompt(nodeId, fingerprint, pending) {
    const modal = document.createElement("div");
    modal.className = "modal-backdrop node-workbench-dialog";
    modal.innerHTML = `
      <div class="modal-card" style="width:480px; max-width:90vw;">
        <div class="modal-header">
          <div class="modal-title">🔒 ${escapeHtml(t("node_verify_fp"))}</div>
          <button class="modal-close-btn" id="fp-close">✕</button>
        </div>
        <div style="padding:16px; font-size:var(--text-base); line-height:1.6;">
          <p style="color:var(--color-text-secondary); margin-bottom:12px;">${escapeHtml(this.headerTargetEl.textContent)} · ${escapeHtml(t("node_fingerprint_prompt"))}</p>
          <div style="font-family:var(--font-mono); font-size:var(--text-sm); background:color-mix(in srgb, var(--color-primary) 10%, transparent); border:1px solid color-mix(in srgb, var(--color-primary) 25%, transparent); color:var(--color-primary); padding:8px 12px; border-radius:var(--radius-md); word-break:break-all;">${escapeHtml(fingerprint)}</div>
        </div>
        <div class="modal-footer" style="padding:12px 16px; display:flex; justify-content:flex-end; gap:8px;">
          <button class="btn btn-secondary" id="fp-cancel">${escapeHtml(t("cancel"))}</button>
          <button class="btn btn-primary" id="fp-trust">${escapeHtml(t("node_trust"))}</button>
        </div>
      </div>
    `;

    document.body.appendChild(modal);

    const cancel = () => {
      if (this.pendingConnect === pending) this.pendingConnect = null;
      modal.remove();
    };
    modal.querySelector("#fp-close").addEventListener("click", cancel);
    modal.querySelector("#fp-cancel").addEventListener("click", cancel);
    modal.querySelector("#fp-trust").addEventListener("click", () => {
      if (!network.isOpen() || nodeId !== this.selectedNodeId || pending !== this.pendingConnect) {
        cancel();
        return;
      }
      pending.requestId = "trust-" + Math.random().toString(36).slice(2);
      network.send({
        type: "node_request",
        action: "trust",
        requestId: pending.requestId,
        nodeId,
        payload: { fingerprint },
      });
      modal.remove();
    });
  }

  showEditModal(node = null) {
    const isEdit = node !== null;
    const modal = document.createElement("div");
    modal.className = "modal-backdrop node-workbench-dialog";
    modal.innerHTML = `
      <div class="modal-card" style="width:520px; max-width:92vw;">
        <div class="modal-header">
          <div class="modal-title">${escapeHtml(t(isEdit ? "edit_node" : "add_node"))}</div>
          <button class="modal-close-btn" id="node-form-close">✕</button>
        </div>
        <div style="padding:16px; display:flex; flex-direction:column; gap:12px; font-size:var(--text-base);">
          <div style="display:flex; gap:10px;">
            <div style="flex:1;">
              <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_name"))}</label>
              <input type="text" id="f-name" class="node-input" value="${escapeHtml(node?.name || "")}" placeholder="${escapeHtml(t("node_name_placeholder"))}">
            </div>
            <div style="width:130px;">
              <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_group"))}</label>
              <input type="text" id="f-group" class="node-input" value="${escapeHtml(node?.group || "Default")}" placeholder="Default">
            </div>
          </div>
          <div style="display:flex; gap:10px;">
            <div style="flex:1;">
              <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_host"))}</label>
              <input type="text" id="f-host" class="node-input" value="${escapeHtml(node?.host || "")}" placeholder="192.168.1.100">
            </div>
            <div style="width:90px;">
              <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_port"))}</label>
              <input type="number" id="f-port" class="node-input" value="${node?.port || 22}">
            </div>
          </div>
          <div style="display:flex; gap:10px;">
            <div style="flex:1;">
              <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_user"))}</label>
              <input type="text" id="f-user" class="node-input" value="${escapeHtml(node?.username || "root")}">
            </div>
            <div style="flex:1;">
              <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_auth"))}</label>
              <select id="f-auth" class="node-input">
                <option value="key" ${node?.auth === "key" ? "selected" : ""}>${escapeHtml(t("node_auth_key"))}</option>
                <option value="password" ${node?.auth === "password" ? "selected" : ""}>${escapeHtml(t("node_auth_password"))}</option>
                <option value="agent" ${node?.auth === "agent" ? "selected" : ""}>SSH Agent</option>
              </select>
            </div>
          </div>
          <div id="f-key-row" style="display:${node?.auth === "password" || node?.auth === "agent" ? "none" : "block"};">
            <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_key_path"))}</label>
            <input type="text" id="f-keypath" class="node-input" value="${escapeHtml(node?.keyPath || "~/.ssh/id_ed25519")}" placeholder="~/.ssh/id_ed25519">
          </div>
          <div id="f-secret-row">
            <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);" id="f-secret-label">${escapeHtml(t(node?.auth === "password" ? "node_ssh_password" : "node_passphrase"))}</label>
            <input type="password" id="f-secret" class="node-input" placeholder="${isEdit ? escapeHtml(t("node_secret_keep")) : ""}">
          </div>
          <div>
            <label style="display:block; margin-bottom:4px; color:var(--color-text-secondary);">${escapeHtml(t("node_default_dir"))}</label>
            <input type="text" id="f-dir" class="node-input" value="${escapeHtml(node?.defaultDir || "/")}">
          </div>
        </div>
        <div class="modal-footer" style="padding:12px 16px; display:flex; justify-content:flex-end; gap:8px;">
          <button class="btn btn-secondary" id="node-form-cancel">${escapeHtml(t("cancel"))}</button>
          <button class="btn btn-primary" id="node-form-save">${escapeHtml(t("save"))}</button>
        </div>
      </div>
    `;

    document.body.appendChild(modal);

    const authSelect = modal.querySelector("#f-auth");
    attachSelectSheet(authSelect, { title: t("node_auth") });
    const keyRow = modal.querySelector("#f-key-row");
    const secretLabel = modal.querySelector("#f-secret-label");

    authSelect.addEventListener("change", () => {
      const val = authSelect.value;
      keyRow.style.display = val === "key" ? "block" : "none";
      secretLabel.textContent = t(val === "password" ? "node_ssh_password" : "node_passphrase");
    });

    modal.querySelector("#node-form-close").addEventListener("click", () => modal.remove());
    modal.querySelector("#node-form-cancel").addEventListener("click", () => modal.remove());

    modal.querySelector("#node-form-save").addEventListener("click", () => {
      const name = modal.querySelector("#f-name").value.trim();
      const host = modal.querySelector("#f-host").value.trim();
      if (!name || !host) {
        alert("请填写名称和主机地址");
        return;
      }

      const payload = {
        id: node?.id,
        name,
        group: modal.querySelector("#f-group").value.trim() || "Default",
        host,
        port: parseInt(modal.querySelector("#f-port").value, 10) || 22,
        username: modal.querySelector("#f-user").value.trim() || "root",
        auth: authSelect.value,
        keyPath: modal.querySelector("#f-keypath")?.value.trim() || undefined,
        defaultDir: modal.querySelector("#f-dir").value.trim() || "/",
      };

      const secret = modal.querySelector("#f-secret").value;
      if (secret) {
        payload.secret = secret;
      }

      network.send({
        type: "node_request",
        action: "save",
        requestId: "save-" + Math.random().toString(36).slice(2),
        payload,
      });

      modal.remove();
    });
  }
}
