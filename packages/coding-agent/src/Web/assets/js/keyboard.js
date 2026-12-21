/**
 * Whether the person is typing on an on-screen keyboard, for what Enter does in the prompt: there
 * Enter breaks the line and the send button sends, since glass has no Shift to break it with; with
 * a hardware keyboard — a desktop's, an iPad's — Enter sends, as in the terminal.
 *
 * No browser says which keyboard typed a key. An on-screen one shrinks the visual viewport by
 * much more than a hardware keyboard's shortcut bar. On iOS compare to the current layout
 * viewport: the window may have been resized at the same width. Android can resize the layout
 * viewport for the keyboard too, so keep the tallest height seen at that width.
 */

/** Below this share of the full height, the keyboard on screen is a typing one. */
const SHARE = 0.8;

const tallest = new Map(); // window.innerWidth → the tallest visual viewport seen at it

function isIOS(win) {
  return win.CSS.supports("-webkit-touch-callout", "none");
}

export function isIPadHomeScreen(win) {
  return isIOS(win)
    && win.matchMedia("(display-mode: standalone) and (min-device-width: 744px) and (min-device-height: 744px)").matches;
}

function height(viewport) {
  return viewport.height * viewport.scale;
}

function measure(win) {
  const viewport = win.visualViewport;
  if (!viewport) return;
  const width = win.innerWidth;
  tallest.set(width, Math.max(tallest.get(width) ?? 0, height(viewport)));
}

/** True on a touch screen with its keyboard up; there Enter is a new line. */
export function onScreenKeyboard(win = window) {
  if (!win.matchMedia("(hover: none) and (pointer: coarse)").matches) return false;
  const viewport = win.visualViewport;
  if (!viewport) return true;
  if (isIOS(win)) return height(viewport) < win.innerHeight * SHARE;
  measure(win);
  const full = Math.max(tallest.get(win.innerWidth) ?? 0, win.innerHeight);
  return height(viewport) < full * SHARE;
}

/** Keep the tallest heights current; once, from the page. */
export function watchKeyboard(win = window) {
  if (isIOS(win)) return;
  measure(win);
  win.visualViewport?.addEventListener("resize", () => measure(win));
}

/** Recover stale iPad Home Screen focus on a tap or when a caller handles Enter. */
export function watchPromptFocus(input, win = window) {
  if (!isIPadHomeScreen(win)) return () => false;
  const doc = win.document;
  let stale = false;
  const suspect = () => { stale = doc.activeElement === input; };
  const clear = () => { stale = false; };
  win.addEventListener("resize", suspect);
  win.addEventListener("blur", suspect);
  doc.addEventListener("visibilitychange", () => { if (doc.hidden) suspect(); });
  input.addEventListener("blur", clear);
  input.addEventListener("input", (event) => { if (event.isTrusted) clear(); });
  const restore = (event) => {
    if (!event.isTrusted || !stale || doc.activeElement !== input) return false;
    clear();
    // Calling focus() on an already focused textarea does nothing. Re-enter editing within
    // the gesture so WebKit can attach the native keyboard without moving the caret.
    const { selectionStart, selectionEnd, selectionDirection } = input;
    input.blur();
    input.focus({ preventScroll: true });
    input.setSelectionRange(selectionStart, selectionEnd, selectionDirection);
    return true;
  };
  input.addEventListener("click", restore);
  return restore;
}
