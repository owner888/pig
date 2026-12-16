import { __t } from "./i18n.js";
import { network } from "./network.js";

/** Both the local drawer and SSH use the same PTY stream and resume it after a reconnect. */
export function bindTerminalSession(tab, redraw = () => {}) {
  const { term, id } = tab;
  let offset = 0;
  const input = term.onData((data) => {
    if (!tab.reconnecting) network.send({ type: "terminal_input", terminalId: id, data });
  });
  const offClose = network.addCloseListener(() => {
    if (tab.reconnecting) return;
    tab.reconnecting = true;
    term.options.disableStdin = true;
    redraw();
  });
  const offOpen = network.addOpenListener(() => network.send({
    type: "terminal_attach", terminalId: id, offset, cols: term.cols, rows: term.rows,
  }));
  const offMessage = network.addMessageListener((msg) => {
    if (msg?.terminalId !== id) return;
    if (msg.type === "terminal_output") {
      if (tab.reconnecting) {
        // Even an empty replay acknowledges that the original PTY still exists.
        tab.reconnecting = false;
        term.options.disableStdin = false;
        redraw();
      }
      if (Number.isSafeInteger(msg.offset)) offset = msg.offset;
      // Queue the reset with the text, behind any older writes still in xterm's parser.
      term.write((msg.reset ? "\x1bc" : "") + msg.data);
    } else if (msg.type === "terminal_exit") {
      tab.reconnecting = false;
      tab.exited = true;
      term.options.disableStdin = true;
      const status = typeof msg.exitCode === "number" ? __t("term_exit_code", { code: msg.exitCode }) : __t("term_unavailable");
      const detail = msg.error ? ` ${String(msg.error).replace(/[\x00-\x1f\x7f]/g, " ")}` : "";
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
