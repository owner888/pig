// What Enter does in the prompt (`assets/js/keyboard.js`), against stand-ins for a desktop, a
// phone with its keyboard down and up, Android's shrinking window, and an iPad with a hardware
// keyboard. Run by WebKeyboardTest with the assets folder as its argument.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const { onScreenKeyboard, watchKeyboard } = await import(`${process.argv[2]}/js/keyboard.js`);
globalThis.localStorage = { getItem: () => null };
const { SlashAutocomplete, COMMANDS } = await import(`${process.argv[2]}/js/components/SlashAutocomplete.js`);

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

const { branchRows } = await import(`${process.argv[2]}/js/components/SessionCommands.js`);
const rows = [
  { id: "a", parentId: null }, { id: "b", parentId: "a" }, { id: "c", parentId: "a" }, { id: "d", parentId: "b" },
];
assert.deepEqual(branchRows({ rows, leafId: "c" }).map(({ id, depth, current }) => [id, depth, current]), [
  ["a", 0, false], ["b", 1, false], ["d", 1, false], ["c", 1, true],
]);

// Exercise submission, not just completion. Every suggested built-in needs a real effect.
const submit = new Function("active", "promptInput", "COMMANDS", "calls", "pendingImages", `
  const pendingFiles = [], network = { canSendInput: () => true, diagnostics: () => "" };
  const slashAutocomplete = { close() {}, extraCommands: [], describe: cmd => cmd.descEn };
  const modelSelect = {}, thinkingSelect = {}, commandHudModal = { querySelector: () => ({ outerHTML: "shortcuts" }) };
  const document = { createElement: () => ({ querySelector: () => ({}), remove() {} }) };
  const chatScroll = { appendChild() {} }, noop = () => {};
  const primeAttention = noop, renderPendingImages = noop, rememberPrompt = noop, storeHistory = noop;
  const appendUserMessage = noop, scrollToBottomIfNeeded = noop, refreshSidebar = noop, confirm = () => false;
  const startNewSession = (...options) => calls.push(["new", ...options]);
  const pickBranch = name => name === "fork" ? { type: "fork", entryId: "a" } : { type: "navigate_tree", targetId: "b" };
  const showMemory = () => calls.push("memory-panel");
  const prependDraft = (tab, texts) => calls.push(texts);
  const openModelPicker = () => calls.push("model-picker"), openThinkingPicker = () => calls.push("thinking-picker");
  const openThemeModal = () => calls.push("theme-picker"), hasTheme = name => name === "light";
  const appendNoticeMessage = msg => calls.push(msg), appendErrorMessage = error => calls.push({ error });
  const openModal = ({ bodyHtml }) => calls.push(bodyHtml), escapeHtml = s => String(s).replaceAll("<", "&lt;");
  const applyTheme = appendNoticeMessage, setRunningState = appendNoticeMessage, t = key => key;
  ${app.slice(app.indexOf("    function showSystemPrompt("), app.indexOf("    /** The built-in tools a custom session"))}
  ${app.slice(app.indexOf("    async function submitMessage("), app.indexOf("    // ---- the queue,"))}
  return submitMessage();
`);
async function run(value, { busy = false, images = [] } = {}) {
  const calls = [];
  const tab = {
    bound: true, cwd: "/test", incognito: true, custom: { tools: ["read"] },
    render: draw => draw(),
    async rpc(command) {
      calls.push(command);
      if (busy) throw new Error("busy");
      switch (command.type) {
        case "get_session_stats": return { totalMessages: 3, toolCalls: 1, tokens: { total: 42 }, cost: 0.01 };
        case "get_system_prompt": return { systemPrompt: "private prompt",
          tools: [{ name: "test-tool", active: true }, { name: "inactive-tool", active: false }],
          skills: [{ name: "test-skill", path: "/skills/test" }] };
        case "get_available_thinking_levels": return { levels: ["off", "high"] };
        case "get_changelog": return { markdown: "# v1 <unsafe>" };
        case "commit": return { message: "cancelled" };
        case "fork": return { cancelled: false, text: "earlier question" };
        case "navigate_tree": return { cancelled: false, editorText: "edit me" };
        default: return {};
      }
    },
    continueRun() { return this.rpc({ type: "continue" }); },
    refreshBranch() { calls.push("branch"); },
    loadCommands() { calls.push("commands"); },
    loadResources() { calls.push("resources"); },
    refreshState() { this.state = { sessionName: "Example" }; calls.push("state"); },
  };
  await submit(tab, { value, style: {} }, COMMANDS, calls, images);
  return calls;
}

const examples = {
  memory: ["", "memory"], dream: ["", "dream"], continue: ["", "continue"],
  fork: ["", "fork"], clone: ["", "clone"], tree: ["", "navigate_tree"],
  compact: [" focus", "compact"], export: ["", "export_html"], name: [" Example", "set_session_name"],
  model: [" agent/model", "set_model"], thinking: [" high", "set_thinking_level"],
  "service-tier": [" fast", "set_service_tier"], diff: [" --staged", "diff"], commit: [" fix: a", "commit"],
  session: ["", "get_session_stats"], doctor: ["", "doctor"], theme: [" light", "light"],
  skills: ["", "get_system_prompt"], tools: ["", "get_system_prompt"], "system-prompt": ["", "get_system_prompt"],
  changelog: ["", "get_changelog"], reload: [" ", "reload"], bug: ["", "bug"], new: ["", "new"], help: ["", "shortcuts"],
};
assert.deepEqual(COMMANDS.map(cmd => cmd.name).sort(), Object.keys(examples).sort());
for (const [name, [args, effect]] of Object.entries(examples)) {
  const calls = await run(`/${name}${args}`);
  assert.ok(!calls.some(call => call?.type === "prompt" || call?.error), JSON.stringify({ name, calls }));
  assert.ok(calls.some(call => call?.type === effect || call?.[0] === effect ||
    (typeof call === "string" && call.includes(effect))), JSON.stringify({ name, calls }));
}
assert.deepEqual(await run("/reload "), [{ type: "reload" }, "commands", "resources", "state", "session_reloaded"]);
assert.deepEqual(await run("/reload", { busy: true }), [{ type: "reload" }, { error: "busy" }]);
assert.deepEqual(await run("/new"), [["new", "/test", true, { tools: ["read"] }]]);
assert.deepEqual(await run("/compact  focus"), [true, { type: "compact", customInstructions: "focus" }, "state"]);
assert.deepEqual(await run("/model"), ["model-picker"]);
assert.deepEqual(await run("/tree"), [{ type: "get_tree", outline: true }, { type: "navigate_tree", targetId: "b" }, "branch", ["edit me"]]);
assert.deepEqual(await run("/fork"), [{ type: "get_tree", outline: true }, { type: "fork", entryId: "a" }, "branch", ["earlier question"], "branch_copied"]);
assert.deepEqual(await run("/clone"), [{ type: "clone" }, "branch", "branch_copied"]);
assert.deepEqual(await run("/memory"), [{ type: "memory" }, "memory-panel"]);
assert.deepEqual(await run("/dream"), [{ type: "dream", streamingBehavior: "steer" }]);
assert.deepEqual(await run("/dream extra"), [{ error: "slash_no_args" }]);
assert.deepEqual(await run("/thinking"), ["thinking-picker"]);
assert.deepEqual(await run("/theme"), ["theme-picker"]);
assert.deepEqual(await run("/name"), ["state", "Example"]);
assert.deepEqual(await run("/new invalid"), [{ error: "slash_no_args" }]);
assert.deepEqual(await run("/commit", { images: [{}] }), [{ error: "slash_attachments" }]);
assert.deepEqual(await run("/theme absent"), [{ error: "slash_unknown_theme" }]);
assert.deepEqual(await run("/thinking invalid"), [{ type: "get_available_thinking_levels" }, { error: "/thinking off | high" }]);
assert.deepEqual((await run("/commit fix: test"))[0], { type: "commit", message: "fix: test" });
assert.match((await run("/changelog"))[1], /&lt;unsafe>/);
const tools = (await run("/tools"))[1], skills = (await run("/skills"))[1];
assert.match(tools, /test-tool/);
assert.match(tools, /inactive-tool/);
assert.doesNotMatch(tools, /test-skill|private prompt/);
assert.match(skills, /test-skill/);
assert.doesNotMatch(skills, /test-tool|private prompt/);
assert.match((await run("/system-prompt"))[1], /private prompt/);

console.log("Web keyboard: passed");
