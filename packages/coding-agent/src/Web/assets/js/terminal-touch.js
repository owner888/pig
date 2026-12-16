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
export function terminalKeys(parent) {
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
  let active;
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
  reset();
  return tab => {
    if (tab?.exited || tab?.reconnecting) tab = null;
    row.hidden = !tab;
    if (active === tab) return;
    if (active) {
      active.term.textarea?.removeEventListener("paste", reset, true);
      active.modifyInput = null;
    }
    reset();
    active = tab;
    if (active) {
      active.modifyInput = modify;
      active.term.textarea?.addEventListener("paste", reset, true);
    }
  };
}
