import { __t } from "./i18n.js";
import { clientId, network } from "./network.js";

/** A fresh page has no xterm buffers. Ask only for this tab's PTYs, once, then attach from byte zero. */
export function restoreTerminals(drawer, workbench) {
  const offOpen = network.addOpenListener(() => {
    drawer.restoring = workbench.restoring = true;
    network.send({ type: "terminal_list", restore: clientId });
  });
  const offMessage = network.addMessageListener(async msg => {
    if (msg.type !== "terminal_list" || !msg.restore) return;
    offOpen();
    offMessage();
    try {
      for (const term of msg.terminals) {
        if (term.node) await workbench.openRemoteTerminal(term.node.id, term);
        else await drawer.createTab(null, null, term);
      }
      if (workbench.remoteTerminals.size) workbench.requestState();
    } finally {
      drawer.restoring = workbench.restoring = false;
      if (drawer.isOpen && !drawer.tabs.length && !msg.terminals.some(t => !t.node)) drawer.createTab();
    }
  });
}

/** Both the local drawer and SSH use the same PTY stream and resume it after a reconnect. */
export function bindTerminalSession(tab, redraw, restore = false) {
  const { term, id } = tab;
  let offset = 0;
  const input = term.onData((data) => {
    if (!tab.starting && !tab.reconnecting && !tab.exited && network.isOpen()) {
      network.send({ type: "terminal_input", terminalId: id, data: tab.modifyInput ? tab.modifyInput(data) : data });
    }
  });
  const offClose = network.addCloseListener(() => {
    if (tab.reconnecting) return;
    tab.reconnecting = true;
    term.options.disableStdin = true;
    redraw();
  });
  const attach = () => network.send({
    type: "terminal_attach", terminalId: id, offset, cols: term.cols, rows: term.rows,
  });
  const offOpen = network.addOpenListener(attach);
  if (restore) {
    tab.reconnecting = true;
    term.options.disableStdin = true;
    attach();
  }
  const offMessage = network.addMessageListener((msg) => {
    if (msg?.terminalId !== id) return;
    if (msg.type === "node_event" && msg.action === "terminal_open" && msg.event === "result") {
      tab.starting = false;
      tab.keepAlive = msg.data?.keepAlive;
      term.options.disableStdin = false;
      redraw();
    } else if (msg.type === "terminal_output") {
      if (Number.isSafeInteger(msg.offset)) offset = msg.offset;
      const data = (msg.reset ? "\x1bc" : "") + msg.data;
      if (tab.reconnecting && "reset" in msg) {
        // A replay can contain terminal queries. Do not answer them as fresh input.
        const socket = network.ws;
        const ready = () => {
          if (tab.exited || socket !== network.ws || !network.isOpen()) return;
          tab.starting = false;
          tab.reconnecting = false;
          term.options.disableStdin = false;
          redraw();
        };
        if (data) term.write(data, ready);
        else ready();
      } else {
        term.write(data);
      }
    } else if (msg.type === "terminal_exit") {
      tab.reconnecting = false;
      tab.starting = false;
      tab.exited = true;
      tab.exitCode = msg.exitCode;
      term.options.disableStdin = true;
      const status = typeof msg.exitCode === "number" ? __t("term_exit_code", { code: msg.exitCode }) : __t("term_unavailable");
      const detail = msg.targetChanged ? ` ${__t("node_session_changed")}` : msg.error ? ` ${String(msg.error).replace(/[\x00-\x1f\x7f]/g, " ")}` : "";
      term.write(`\r\n\x1b[90m[${status}]${detail}\x1b[0m\r\n`);
      detach();
      redraw();
    }
  });

  function detach() {
    input.dispose();
    offClose();
    offOpen();
    offMessage();
  }
  return detach;
}
