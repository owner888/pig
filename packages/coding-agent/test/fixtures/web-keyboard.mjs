// What Enter does in the prompt (`assets/js/keyboard.js`), against stand-ins for a desktop, a
// phone with its keyboard down and up, Android's shrinking window, and an iPad with a hardware
// keyboard. Run by WebKeyboardTest with the assets folder as its argument.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const { onScreenKeyboard, watchKeyboard, watchPromptFocus } = await import(`${process.argv[2]}/js/keyboard.js`);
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

// The iPad can keep a DOM-focused caret while its window no longer delivers text. A tap or
// Enter can reattach focus; resizing or switching apps must not open a keyboard on its own.
function composer({ standaloneTablet = true, webkit = true } = {}) {
  const events = () => {
    const handlers = new Map();
    return {
      addEventListener(type, handler) { handlers.set(type, handler); },
      fire(type, e) { handlers.get(type)?.(e); },
    };
  };
  const doc = { ...events(), hidden: false };
  const focusCalls = [];
  const input = {
    ...events(),
    value: "一段 draft",
    selectionStart: 1,
    selectionEnd: 3,
    selectionDirection: "backward",
    blur() { focusCalls.push("blur"); doc.activeElement = null; this.fire("blur"); },
    focus(options) {
      focusCalls.push(options);
      doc.activeElement = this;
      this.selectionStart = this.selectionEnd = this.value.length;
      this.selectionDirection = "none";
    },
    setSelectionRange(start, end, direction) {
      [this.selectionStart, this.selectionEnd, this.selectionDirection] = [start, end, direction];
    },
  };
  const win = {
    ...events(),
    document: doc,
    CSS: { supports: () => webkit },
    matchMedia: () => ({ matches: standaloneTablet }),
  };
  doc.activeElement = input;
  const restore = watchPromptFocus(input, win);
  return { doc, win, input, focusCalls, restore, tap: () => input.fire("click", { isTrusted: true }) };
}

const pwa = composer();
pwa.tap();
pwa.win.fire("resize");
pwa.input.fire("input", { isTrusted: false });
pwa.input.fire("click", { isTrusted: false });
assert.equal(pwa.restore({ key: "Enter", isTrusted: false }), false, "scripted Enter cannot refocus");
assert.deepEqual(pwa.focusCalls, [], "resize and synthetic events must not change focus");
pwa.tap();
pwa.tap();
assert.deepEqual(pwa.focusCalls, ["blur", { preventScroll: true }], "restore once on the next tap");
assert.deepEqual(
  [pwa.input.value, pwa.input.selectionStart, pwa.input.selectionEnd, pwa.input.selectionDirection],
  ["一段 draft", 1, 3, "backward"],
  "preserve the draft and selection",
);

pwa.focusCalls.length = 0;
pwa.win.fire("resize");
pwa.input.fire("input", { isTrusted: true });
pwa.tap();
assert.deepEqual(pwa.focusCalls, [], "typing proves focus still works");

pwa.win.fire("blur");
pwa.tap();
assert.deepEqual(pwa.focusCalls, ["blur", { preventScroll: true }], "cover window deactivation without a resize");
pwa.focusCalls.length = 0;
pwa.doc.hidden = true;
pwa.doc.fire("visibilitychange");
pwa.doc.hidden = false;
pwa.doc.fire("visibilitychange");
assert.deepEqual(pwa.focusCalls, [], "returning to the page must not raise the keyboard");
pwa.tap();
assert.deepEqual(pwa.focusCalls, ["blur", { preventScroll: true }], "cover app switching without a window blur");

pwa.win.fire("resize");
pwa.input.blur();
pwa.doc.activeElement = pwa.input; // the browser focused it again on a normal tap
pwa.focusCalls.length = 0;
pwa.tap();
assert.deepEqual(pwa.focusCalls, [], "a new native focus doesn't need repairing");

for (const config of [{ standaloneTablet: false }, { webkit: false }]) {
  const other = composer(config);
  other.win.fire("resize");
  other.tap();
  assert.equal(other.restore({ key: "Enter", isTrusted: true }), false);
  assert.deepEqual(other.focusCalls, [], "don't change focus outside iPad Home Screen mode");
}

// Run the page's two Enter handlers, not just the recovery callback. An Enter that reattaches
// editing must not reach Submit; the page-level focus shortcut should preserve the caret too.
const app = readFileSync(`${process.argv[2]}/js/app.js`, "utf8");
const promptStart = app.indexOf("    const restorePromptFocus =");
const pageStart = app.indexOf("    // An unused Enter");
const installEnter = new Function("promptInput", "watchPromptFocus", "document", "Element",
  "webTerminal", "moreMenuDropdown", "isComposing", "compositionEndTime", "onScreenKeyboard",
  "hideCommandHud", "submitMessage", "slashAutocomplete", "active", "isRunning", "abortTurn",
  app.slice(promptStart, app.indexOf("    // Command key long-press HUD", promptStart))
  + app.slice(pageStart, app.indexOf("    // ---- session tabs", pageStart)));
const page = composer();
const sent = [];
let softKeyboard = false;
let terminalFocuses = 0;
const terminal = { isOpen: false, focusFromEnter() { terminalFocuses++; return true; } };
let overlayOpen = false;
let aborts = 0;
const slash = Object.assign(Object.create(SlashAutocomplete.prototype), { input: page.input,
  popup: { style: {} }, isOpen: false, selectedIndex: 0, filteredValue: "/di", filteredCommands: [{ name: "diff" }] });
page.doc.querySelectorAll = () => overlayOpen ? [{ getClientRects: () => [1] }] : [];
installEnter(page.input, () => page.restore, page.doc, class {}, terminal, null,
  false, 0, () => softKeyboard, () => {}, (followUp) => sent.push(followUp), slash, null, true,
  () => { aborts++; });
function enter(target, options = {}) {
  const event = {
    key: "Enter", isTrusted: true, metaKey: false, ctrlKey: false, ...options,
    preventDefault() { this.defaultPrevented = true; },
  };
  target.fire("keydown", event);
  return event.defaultPrevented;
}
page.win.fire("resize");
assert.equal(enter(page.input, { isComposing: true }), undefined, "Enter remains with the IME");
assert.equal(enter(page.input, { shiftKey: true }), undefined, "Shift+Enter still inserts a newline");
softKeyboard = true;
assert.equal(enter(page.input), undefined, "the glass keyboard's Enter is still a newline");
softKeyboard = false;
assert.equal(enter(page.input), true);
assert.equal(enter(page.input, { repeat: true }), true);
assert.deepEqual(page.focusCalls, ["blur", { preventScroll: true }]);
assert.deepEqual(sent, [], "Enter to reconnect, including auto-repeat, must not send the draft");
enter(page.input);
assert.deepEqual(sent, [false], "the next press sends");

page.focusCalls.length = 0;
page.win.fire("resize");
assert.equal(enter(page.doc), true, "the page shortcut also reconnects stale prompt focus");
assert.deepEqual(page.focusCalls, ["blur", { preventScroll: true }]);
assert.deepEqual([page.input.selectionStart, page.input.selectionEnd], [1, 3]);
assert.deepEqual(sent, [false], "the page shortcut only restores editing");

page.focusCalls.length = 0;
page.win.fire("resize");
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
softKeyboard = true;
assert.equal(enter(page.input), undefined, "the software Enter remains a newline with slash suggestions open");
softKeyboard = false;
assert.equal(enter(page.input), true);
assert.equal(enter(page.input, { repeat: true }), true);
assert.equal(page.input.value, "/di", "focus recovery must not apply a slash suggestion");
assert.deepEqual(sent, [false, true]);
enter(page.input);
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
