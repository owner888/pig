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

export function isIPad(win) {
  return isIOS(win)
    && win.matchMedia("(min-device-width: 744px) and (min-device-height: 744px)").matches;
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
