// What Enter does in the prompt (`assets/js/keyboard.js`), against stand-ins for a desktop, a
// phone with its keyboard down and up, Android's shrinking window, and an iPad with a hardware
// keyboard. Run by WebKeyboardTest with the assets folder as its argument.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const { onScreenKeyboard, watchKeyboard } = await import(`${process.argv[2]}/js/keyboard.js`);
globalThis.localStorage = { getItem: () => null };
const { SlashAutocomplete } = await import(`${process.argv[2]}/js/components/SlashAutocomplete.js`);

function screen({ touch, width, innerHeight, viewport, webkit = false }) {
  return {
    CSS: { supports: () => webkit },
    innerWidth: width,
    innerHeight,
    matchMedia: () => ({ matches: touch }),
    visualViewport: viewport === null ? undefined : { height: viewport, scale: 1, addEventListener() {} },
  };
}

// A desktop: never, whatever the window.
assert.equal(onScreenKeyboard(screen({ touch: false, width: 1440, innerHeight: 900, viewport: 300 })), false);

// An iPhone: the layout viewport keeps its height, the visual one loses the keyboard's.
const phone = screen({ touch: true, width: 390, innerHeight: 760, viewport: 760, webkit: true });
watchKeyboard(phone);
assert.equal(onScreenKeyboard(phone), false, "keyboard down");
phone.visualViewport.height = 420;
assert.equal(onScreenKeyboard(phone), true, "keyboard up: Enter is a new line");

// Android: the window shrinks with the keyboard, so the tallest seen is what counts.
const android = screen({ touch: true, width: 412, innerHeight: 860, viewport: 860 });
watchKeyboard(android);
android.innerHeight = android.visualViewport.height = 520;
assert.equal(onScreenKeyboard(android), true, "Android, keyboard up");

// An iPad with a Magic Keyboard: a shortcut bar, not a keyboard; Enter sends.
const ipad = screen({ touch: true, width: 1024, innerHeight: 1300, viewport: 1300, webkit: true });
watchKeyboard(ipad);
ipad.visualViewport.height = 1245;
assert.equal(onScreenKeyboard(ipad), false, "iPad, hardware keyboard");
ipad.innerHeight = 760;
ipad.visualViewport.height = 705;
assert.equal(onScreenKeyboard(ipad), false, "a shorter iPad window at the same width is not a software keyboard");
ipad.visualViewport.height = 460;
assert.equal(onScreenKeyboard(ipad), true, "the software keyboard can still open in the smaller window");

// A touch screen that cannot say: the glass keyboard is the one it has.
assert.equal(onScreenKeyboard(screen({ touch: true, width: 360, innerHeight: 640, viewport: null })), true);

// Run the prompt and page handlers separately: Enter sends in the prompt, but the
// page shortcut only focuses the prompt or the open terminal.
function events() {
  const handlers = new Map();
  return {
    addEventListener(type, handler) { handlers.set(type, handler); },
    fire(type, e) { handlers.get(type)?.(e); },
  };
}
const app = readFileSync(`${process.argv[2]}/js/app.js`, "utf8");
const promptStart = app.indexOf("    watchKeyboard();");
const pageStart = app.indexOf("    // An unused Enter");
const installEnter = new Function("promptInput", "document", "Element", "watchKeyboard",
  "webTerminal", "moreMenuDropdown", "isComposing", "compositionEndTime", "onScreenKeyboard",
  "hideCommandHud", "submitMessage", "slashAutocomplete", "active", "isRunning", "abortTurn",
  app.slice(promptStart, app.indexOf("    // Command key long-press HUD", promptStart))
  + app.slice(pageStart, app.indexOf("    // ---- session tabs", pageStart)));
const page = {
  doc: events(),
  focusCalls: [],
  input: {
    ...events(),
    value: "一段 draft",
    focus() { page.focusCalls.push("focus"); page.doc.activeElement = this; },
    setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; },
  },
};
page.doc.activeElement = page.input;
const sent = [];
let terminalFocuses = 0;
const terminal = { isOpen: false, focusFromEnter() { terminalFocuses++; return true; } };
let overlayOpen = false;
let aborts = 0;
const slash = Object.assign(Object.create(SlashAutocomplete.prototype), { input: page.input,
  popup: { style: {} }, isOpen: false, selectedIndex: 0, filteredValue: "/di", filteredCommands: [{ name: "diff" }] });
page.doc.querySelectorAll = () => overlayOpen ? [{ getClientRects: () => [1] }] : [];
installEnter(page.input, page.doc, class {}, () => watchKeyboard(ipad), terminal, null,
  false, 0, () => onScreenKeyboard(ipad), () => {}, (followUp) => sent.push(followUp), slash, null, true,
  () => { aborts++; });
function enter(target, options = {}) {
  const event = {
    key: "Enter", isTrusted: true, metaKey: false, ctrlKey: false, ...options,
    preventDefault() { this.defaultPrevented = true; },
  };
  target.fire("keydown", event);
  return event.defaultPrevented;
}
ipad.innerHeight = 724;
ipad.visualViewport.height = 656;
assert.equal(enter(page.input, { isComposing: true }), undefined, "Enter remains with the IME");
assert.equal(enter(page.input, { shiftKey: true }), undefined, "Shift+Enter still inserts a newline");
assert.equal(enter(page.input, { altKey: true }), undefined, "Alt+Enter still inserts a newline");
ipad.visualViewport.height = 380;
assert.equal(enter(page.input), undefined, "the glass keyboard's Enter is still a newline");
ipad.visualViewport.height = 656;
assert.equal(enter(page.input), true);
assert.equal(enter(page.input, { repeat: true }), true);
assert.deepEqual(sent, [false], "the first hardware Enter sends once, even after a resize");
assert.deepEqual(page.focusCalls, [], "sending does not cycle focus");

page.doc.activeElement = null;
assert.equal(enter(page.doc, { isComposing: true }), undefined);
assert.equal(enter(page.doc, { repeat: true }), undefined);
assert.equal(page.doc.activeElement, null, "composition and repeated Enter do not move focus");
assert.equal(enter(page.doc), true, "an unused page Enter focuses the prompt");
assert.equal(page.doc.activeElement, page.input);
assert.deepEqual([page.input.selectionStart, page.input.selectionEnd], [page.input.value.length, page.input.value.length]);
assert.deepEqual(sent, [false], "the page shortcut does not send");
page.focusCalls.length = 0;
enter(page.input, { metaKey: true });
assert.deepEqual(sent, [false, true], "Cmd+Enter is still the follow-up shortcut");
terminal.isOpen = true;
enter(page.doc);
assert.equal(terminalFocuses, 1, "the page shortcut still prefers an open terminal");
assert.deepEqual(page.focusCalls, []);
terminal.isOpen = false;

slash.isOpen = true;
page.input.value = "/di";
overlayOpen = true;
assert.equal(enter(page.input), true, "Enter must not even insert a newline behind a dialog");
enter(page.input, { key: "Escape" });
assert.equal(aborts, 0, "a dialog must not abort the turn via focus left on the prompt");
assert.deepEqual(sent, [false, true], "a dialog must not send a draft via focus left on the prompt");
overlayOpen = false;
enter(page.input, { key: "Tab", shiftKey: true });
assert.equal(page.input.value, "/di", "Shift+Tab keeps native focus navigation");
ipad.visualViewport.height = 380;
assert.equal(enter(page.input), undefined, "the software Enter remains a newline with slash suggestions open");
ipad.visualViewport.height = 656;
assert.equal(enter(page.input), true);
assert.equal(enter(page.input, { repeat: true }), true);
assert.equal(page.input.value, "/diff ");
assert.deepEqual(sent, [false, true, false], "a fresh Enter completes and sends the slash command once");

slash.isOpen = true;
page.input.value = "Edited programmatically";
enter(page.input);
assert.equal(page.input.value, "Edited programmatically", "a stale suggestion cannot replace a newer draft");

slash.isOpen = true;
page.input.value = "/di";
enter(page.input, { key: "Escape" });
enter(page.input, { key: "Escape", repeat: true });
assert.equal(aborts, 0, "holding Escape to close the suggestions cannot abort the turn");
enter(page.input, { key: "Escape" });
assert.equal(aborts, 1, "a fresh Escape still aborts the turn");

console.log("Web keyboard: passed");
