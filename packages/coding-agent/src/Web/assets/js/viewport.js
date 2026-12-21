/**
 * An iPad Home Screen app reserves the floating input bar's strip below the controls from
 * the start. Fit the sidebar to the layout viewport and keep the prompt still even if WebKit
 * subtracts the bar from that viewport. 100lvh can include the status bar.
 * Other browsers use CSS for the page height and measure any overlap in the focused prompt.
 *
 * A full on-screen keyboard shortens the page. Safari can pan the page to keep the field
 * in sight, taking the header with it, so follow both visualViewport.height and offsetTop.
 *
 * Two things made the page shake with the bar:
 * - **The bar slides in**, so `visualViewport` reports a few heights on the way. Any of them under
 *   a threshold meant "shrink", the next one "full height" — a jump on every focus. Everything
 *   short of a keyboard is the full height now, with no lower bound.
 * - **Safari keeps the field 40px clear of what covers the screen** (`MARGIN`). Closer than that,
 *   it panned the page up as the bar came up and back a frame later — on every focus — and
 *   scrolled it on every keystroke, which `fit()` scrolled back. The prompt is now raised by what
 *   that takes (`--bar-lift`), and by nothing when it is clear already, so Safari has nothing to
 *   reveal.
 *
 * Keep the lift across blur in this window, not in localStorage. Another window size, or even a
 * transient reading during a resize, used to set a permanent minimum for every future launch.
 */
import { isIPadHomeScreen } from "./keyboard.js";

const ipadApp = isIPadHomeScreen(window);
if (ipadApp) {
  // Keep the strip beside the floating bar available to the sidebar. We already handle
  // the full keyboard via visualViewport; leave resizes-content on phones and Android.
  const meta = document.querySelector('meta[name="viewport"]');
  meta.content = meta.content.replace("interactive-widget=resizes-content", "interactive-widget=resizes-visual");
}
// On the iPad mini the capsule starts 68 CSS pixels from the bottom. This also leaves the
// prompt itself more than MARGIN above the capsule, with the controls in between.
const IPAD_BAR = 68;
const vv = window.visualViewport;
const root = document.documentElement;
const KEYBOARD = 150;
// Measured on an iPad in Safari, with a `?vvdebug` overlay since removed: with the bar up
// the visible height was 770 and Safari panned the page whenever the prompt's bottom edge was
// lower than 40px above that (731 panned, 730 did not).
const MARGIN = 40;
let kept = 0;
let beforeBar = 0;
let width, height;
let appWindow;

/** Remember the pre-focus height for the prompt reserve, not the workspace height.
 * An actual window resize wins. On blur the capsule can still be sliding out. */
function ipadWindowHeight(clientHeight) {
  const { innerWidth, outerHeight } = window;
  if (appWindow && appWindow.innerWidth === innerWidth && appWindow.outerHeight === outerHeight
    && clientHeight < appWindow.clientHeight && appWindow.clientHeight - clientHeight <= IPAD_BAR
    && (appWindow.covered || document.activeElement?.id === "prompt-input")) {
    appWindow.covered = true;
    return appWindow.clientHeight;
  }
  appWindow = { innerWidth, outerHeight, clientHeight, covered: false };
  return clientHeight;
}

/** What the bar overlaps of the focused prompt now, with its margin. */
function overlap(input) {
  // Where the prompt's bottom edge would be without the current lift.
  const current = parseFloat(root.style.getPropertyValue("--bar-lift")) || 0;
  const bottom = input.getBoundingClientRect().bottom + current;
  return Math.ceil(bottom + MARGIN - vv.height);
}

function fit() {
  // A pinch zoom (a Mac trackpad; `user-scalable=no` does not stop it) shrinks the visual viewport
  // by `scale`, and is neither a keyboard nor a bar: measured as one with the prompt focused, its
  // lift was kept for good, empty space under the prompt once zoomed back out.
  if (vv.scale > 1) return;
  // As the bar comes up, Safari can report a shrunken innerHeight with the visible part panned
  // down by the bar's height (inner=770 vv=770@68, then inner=838 vv=770@0).
  const layout = ipadApp ? root.clientHeight : Math.max(window.innerHeight, vv.height + vv.offsetTop);
  const full = ipadApp ? ipadWindowHeight(layout) : layout;
  const covered = Math.max(full - vv.height, vv.offsetTop);
  const keyboard = covered >= KEYBOARD;
  if (keyboard || ipadApp) root.style.setProperty("--app-height", `${Math.round(keyboard ? vv.height : layout)}px`);
  else root.style.removeProperty("--app-height");
  // What Safari scrolled to bring the field into view; with the page fitting, nothing needs to be.
  // First, so the prompt is measured where it will be seen. `vv.offsetTop` is not `scrollY`, so
  // `scrollTo` cannot undo it: on a portrait phone (where the shrunk page's prompt still lies inside
  // the panned visual viewport), `--app-offset` moves the page down to the visual viewport's top
  // instead of leaving an extra keyboard height of empty space above the keyboard.
  if (window.scrollY !== 0 || (!keyboard && vv.offsetTop !== 0)) window.scrollTo(0, 0);
  root.style.setProperty("--app-offset", `${Math.max(0, Math.round(keyboard ? vv.offsetTop : 0))}px`);
  if (ipadApp) {
    // On the device, 724px can become 656px with scrollY still zero. The missing
    // 68px already clears the bar; reserving it again would lift the controls.
    const reserve = keyboard ? 0 : IPAD_BAR - (full - layout);
    root.style.setProperty("--bar-lift", `${reserve}px`);
    return;
  }
  const bar = !keyboard && covered > 0;
  if (width !== window.innerWidth || height !== full) {
    width = window.innerWidth;
    height = full;
    kept = beforeBar = 0;
  }
  // Keep the last resting position as the bar slides back in, not the largest sample of
  // the animation. Wait for the unpanned frame to measure the actual overlap.
  if (!bar) beforeBar = kept;
  else if (vv.offsetTop === 0) {
    const input = document.getElementById("prompt-input");
    if (input && document.activeElement === input) kept = Math.max(beforeBar, overlap(input));
  }
  root.style.setProperty("--bar-lift", `${keyboard ? 0 : kept}px`);
}

if (vv) {
  window.addEventListener("resize", fit);
  vv.addEventListener("resize", fit);
  vv.addEventListener("scroll", fit);
  // The bar can be up before the prompt has focus (another field had it), and focus moves without
  // the viewport changing.
  document.addEventListener("focusin", fit);
  document.addEventListener("focusout", () => setTimeout(fit, 0));
  fit();
}

