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
