import { __t } from "./i18n.js";

// Even a single trailing newline can execute a command. Do not include clipboard contents
// in the prompt (they can be passwords). xterm still handles bracketed paste itself.
function confirmPaste(text) {
  return !/[\x00-\x08\x0a-\x1f\x7f]/.test(text) || window.confirm(__t("term_confirm_paste"));
}

/** xterm 6.0 scrolls its buffer on wheel events, but does not scroll it on touch. */
export function bindTerminalTouchScroll(term) {
  const element = term.element;
  let lastY = null;
  let pixels = 0;

  element.addEventListener("touchstart", (e) => {
    lastY = e.touches.length === 1 ? e.touches[0].clientY : null;
    pixels = 0;
  }, { passive: true });

  element.addEventListener("touchmove", (e) => {
    // Leave pinch gestures and full-screen programs' mouse handling alone.
    if (e.touches.length !== 1) lastY = null;
    if (lastY === null || term.buffer.active.baseY === 0 || term.modes.mouseTrackingMode !== "none") return;

    const rowHeight = element.clientHeight / term.rows;
    if (rowHeight === 0) return;
    const y = e.touches[0].clientY;
    pixels += lastY - y;
    lastY = y;
    if (e.cancelable) e.preventDefault();

    const lines = Math.trunc(pixels / rowHeight);
    if (lines === 0) return;
    pixels -= lines * rowHeight;
    term.scrollLines(lines);
  }, { passive: false });
}

/** One row per pane. Ctrl/Alt apply to one key on the current tab only. */
export function terminalKeys(parent, clipboard) {
  const row = document.createElement("div");
  row.className = "terminal-keys";
  const arrows = { "←": "D", "↑": "A", "↓": "B", "→": "C" };
  const buttons = ["Esc", "Tab", "Ctrl", "Alt", ...Object.keys(arrows)].map(key => {
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = key;
    row.append(button);
    return button;
  });
  parent.append(row);
  const [, , ctrl, alt] = buttons;
  let active, dialog;

  // Native text selection works on phones where dragging on xterm scrolls instead.
  // Take just the visible lines, as text, without reading the system clipboard.
  clipboard.addEventListener("click", () => {
    const tab = active;
    if (!tab || dialog) return;
    reset();
    const { term } = tab;
    const buffer = term.buffer.active;
    const box = document.createElement("dialog");
    dialog = box;
    box.className = "terminal-clipboard";
    box.setAttribute("aria-label", __t("term_clipboard"));
    const screen = document.createElement("pre");
    screen.tabIndex = 0; // Focus the snapshot, not the soft keyboard, on open.
    for (let i = 0; i < term.rows; i++) {
      const line = buffer.getLine(buffer.viewportY + i);
      if (!line) break;
      if (i && !line.isWrapped) screen.append("\n");
      screen.append(line.translateToString(true));
    }
    const draft = document.createElement("textarea");
    draft.placeholder = __t("term_paste_hint");
    draft.spellcheck = false;
    draft.autocomplete = "off";
    const cancel = document.createElement("button");
    cancel.className = "btn btn-secondary";
    cancel.textContent = __t("close");
    cancel.addEventListener("click", () => box.close());
    const paste = document.createElement("button");
    paste.className = "btn btn-primary";
    paste.textContent = __t("term_paste");
    paste.addEventListener("click", () => {
      if (active !== tab || !draft.value || !confirmPaste(draft.value)) return;
      box.close();
      term.focus();
      term.paste(draft.value);
    });
    box.append(screen, draft, cancel, paste);
    box.addEventListener("paste", e => e.stopPropagation());
    box.addEventListener("close", () => { box.remove(); dialog = null; });
    document.body.append(box);
    box.showModal();
  });
  const pressed = button => button.getAttribute("aria-pressed") === "true";
  function reset() {
    for (const key of [ctrl, alt]) key.setAttribute("aria-pressed", "false");
  }
  function modify(data) {
    const control = pressed(ctrl), meta = pressed(alt);
    if (!control && !meta) return data;
    reset();
    if (data.length !== 1 || data.charCodeAt(0) > 127) return data;
    if (control && /^[a-z@-_\x20]$/i.test(data)) data = String.fromCharCode(data.toUpperCase().charCodeAt(0) & 31);
    return meta ? "\x1b" + data : data;
  }
  row.addEventListener("pointerdown", e => e.preventDefault());
  row.addEventListener("click", e => {
    const button = e.target.closest("button");
    if (!button || !active || active.exited || active.reconnecting) return;
    const term = active.term;
    term.focus();
    if (button === ctrl || button === alt) {
      button.setAttribute("aria-pressed", String(!pressed(button)));
      return;
    }
    const arrow = arrows[button.textContent];
    if (arrow) {
      const modifier = 1 + (pressed(ctrl) ? 4 : 0) + (pressed(alt) ? 2 : 0);
      const prefix = modifier > 1 ? `\x1b[1;${modifier}` : term.modes.applicationCursorKeysMode ? "\x1bO" : "\x1b[";
      reset();
      term.input(prefix + arrow);
    } else {
      term.input(button.textContent === "Tab" ? "\t" : "\x1b");
    }
  });
  function onPaste(event) {
    reset();
    const text = event.clipboardData?.getData("text/plain");
    if (!text || !confirmPaste(text)) {
      event.preventDefault();
      event.stopImmediatePropagation();
    }
  }
  reset();
  clipboard.disabled = true;
  return tab => {
    if (tab?.exited || tab?.reconnecting || tab?.starting) tab = null;
    clipboard.disabled = !tab;
    row.hidden = !tab;
    if (active === tab) return;
    dialog?.close();
    if (active) {
      active.term.element.removeEventListener("paste", onPaste, true);
      active.modifyInput = null;
    }
    reset();
    active = tab;
    if (active) {
      active.modifyInput = modify;
      active.term.element.addEventListener("paste", onPaste, true);
    }
  };
}
