import fs from 'node:fs';
import assert from 'node:assert/strict';

const root = process.argv[2];
const fixture = JSON.parse(Buffer.from(process.argv[3], 'base64').toString('utf8'));

class Element {
  constructor(tag = 'div') {
    this.tagName = tag.toUpperCase();
    this.className = '';
    this.id = '';
    this.dataset = {};
    this.style = {};
    this.innerHTML = '';
    this.textContent = '';
    this.title = '';
    this.hidden = false;
    this.open = false;
    this.children = [];
    this.scrollTop = 0;
    this.scrollHeight = 0;
    this.clientHeight = 400;
    this._queries = new Map();
    this.classList = {
      add: (...names) => { for (const n of names) if (!this.className.split(/\s+/).includes(n)) this.className = `${this.className} ${n}`.trim(); },
      remove: (...names) => { this.className = this.className.split(/\s+/).filter(n => n && !names.includes(n)).join(' '); },
      toggle: (name, force) => {
        const has = this.className.split(/\s+/).includes(name);
        const next = force === undefined ? !has : !!force;
        if (next) this.classList.add(name); else this.classList.remove(name);
        return next;
      },
      contains: (name) => this.className.split(/\s+/).includes(name),
    };
  }
  appendChild(child) { this.children.push(child); child.parentNode = this; child.isConnected = true; this.scrollHeight = this.children.length * 100; return child; }
  insertBefore(child) { this.children.unshift(child); child.parentNode = this; return child; }
  addEventListener() {}
  removeEventListener() {}
  remove() { this.removed = true; }
  focus() {}
  closest() { return null; }
  querySelector(selector) {
    if (!this._queries.has(selector)) this._queries.set(selector, new Element('div'));
    return this._queries.get(selector);
  }
  querySelectorAll(selector) {
    if (selector === '[data-summary-key]') {
      return this.children.filter((c) => c.dataset && c.dataset.summaryKey !== undefined);
    }
    return [];
  }
}

const byId = new Map();
function el(id) { if (!byId.has(id)) byId.set(id, new Element('div')); return byId.get(id); }

globalThis.document = { createElement: (tag) => new Element(tag), body: new Element('body'), getElementById: el };
globalThis.window = globalThis;
globalThis.localStorage = { getItem: () => null, setItem() {} };
Object.defineProperty(globalThis, 'navigator', { value: { language: 'en', clipboard: { writeText: async () => {} } }, configurable: true });
globalThis.requestAnimationFrame = (f) => f();
globalThis.fetch = async () => ({ ok: true, json: async () => ({ success: true, locales: {} }) });

const { escapeHtml, copyText } = await import(`${root}/utils.js`);
// The page's own translate button and its rules (`attachTranslate()` in app.js), not a stub.
const { t, needsTranslation, translateSettings, translateRequest } = await import(`${root}/i18n.js`);
const { renderMarkdown } = await import(`${root}/markdown.js`);
const { ToolExecutionComponent } = await import(`${root}/components/ToolExecutionComponent.js`);
const { WebToolExecutionRenderer } = await import(`${root}/components/WebToolExecutionRenderer.js`);
const { ThinkingBlock } = await import(`${root}/components/ThinkingBlock.js`);
const { EmptyState } = await import(`${root}/components/EmptyState.js`);

const chatScroll = new Element('div');
const promptInput = new Element('textarea');
const active = { toolCards: new Map(), emptyState: null };
const T = () => active;
const scrollToBottomIfNeeded = () => { chatScroll.scrollTop = chatScroll.scrollHeight; active.lastScrollTop = chatScroll.scrollTop; };
const openImageLightbox = () => {};
function textOf(content) { if (!Array.isArray(content)) return ''; return content.filter((c) => c && c.type === 'text').map((c) => c.text || '').join(''); }
function appendErrorMessage(errorText) { const block = new Element('div'); block.className = 'msg-block msg-error'; block.innerHTML = `<strong>Error:</strong> ${escapeHtml(errorText)}`; chatScroll.appendChild(block); }

const app = fs.readFileSync(`${root}/app.js`, 'utf8');
// The page's own user-message renderer, skill block included — a stub here would be a second
// answer to what a user message looks like, which is the fork this test exists to prevent.
const { splitUploadLines, fileTileHtml } = await import(`${root}/files.js`);
const userStart = app.indexOf('    const SKILL_BLOCK =');
const userEnd = app.indexOf('    function ensureAssistantBlock', userStart);
assert.notEqual(userStart, -1);
assert.notEqual(userEnd, -1);
const start = app.indexOf('function appendSummaryMessage');
const end = app.indexOf('    // ---- boot', start);
assert.notEqual(start, -1);
assert.notEqual(end, -1);
const toolExecutionRenderer = new WebToolExecutionRenderer({
  create: event => new ToolExecutionComponent(event),
  append: card => chatScroll.appendChild(card.element),
  textOf,
  progressFallback: () => assert.fail('Unexpected progress fallback'),
  finishFallback: () => assert.fail('Unexpected finish fallback'),
});
const factory = new Function('chatScroll', 'promptInput', 'T', 'EmptyState', 'ThinkingBlock', 'ToolExecutionComponent', 'escapeHtml', 'copyText', 't', 'renderMarkdown', 'openImageLightbox', 'scrollToBottomIfNeeded', 'textOf', 'appendErrorMessage', 'needsTranslation', 'translateSettings', 'translateRequest', 'toolExecutionRenderer', 'toolCardFor', 'splitUploadLines', 'fileTileHtml', `${app.slice(userStart, userEnd)}\n${app.slice(start, end)}\nreturn { appendSummaryMessage, appendHookMessage, appendUserMessage, renderMessages };`);
const { appendSummaryMessage, appendHookMessage, appendUserMessage, renderMessages } = factory(chatScroll, promptInput, T, EmptyState, ThinkingBlock, ToolExecutionComponent, escapeHtml, copyText, t, renderMarkdown, openImageLightbox, scrollToBottomIfNeeded, textOf, appendErrorMessage, needsTranslation, translateSettings, translateRequest, toolExecutionRenderer, id => chatScroll.children.find(c => c.id === 'tool-' + id), splitUploadLines, fileTileHtml);

renderMessages(fixture.messages);
const html = chatScroll.children.map((c) => c.innerHTML).join('\n');
assert.match(html, /\[compaction\]/);
// The skill block is a collapsed card with the skill's name, its text inside, and the person's
// own words as the user message after it — the raw `<skill>` tag is nowhere on the page.
const skillCard = chatScroll.children.find((c) => c.className.includes('skill-invocation'));
assert.ok(skillCard, 'the skill invocation card was not drawn');
assert.equal(skillCard.tagName, 'DETAILS');
assert.match(skillCard.innerHTML, /\[skill\]<\/span> deploy/);
assert.match(skillCard.innerHTML, /run the pipeline/);
const userBlocks = chatScroll.children.filter((c) => c.className.includes('msg-user'));
// The page builds the bubble from child elements, so the text is one level down.
assert.ok(userBlocks.some((c) => c.children.some((ch) => /ship it/.test(ch.innerHTML))), 'the words typed after the skill were not shown as the user message');
assert.doesNotMatch(html, /&lt;skill name=|<skill name=/);
assert.match(html, /Compacted from 256,653 tokens/);
assert.match(html, /\[branch\]/);
assert.match(html, /Branch summary/);
assert.match(html, /\[build\]/);
assert.match(html, /one/);
assert.doesNotMatch(html, /more lines/, 'a hook message is not folded');
assert.doesNotMatch(html, /do not display/);
assert.match(html, /\$ exit 3/);
assert.match(html, /\$ seq 2500/);
assert.match(html, /\$ sleep 5/);

const before = chatScroll.children.length;
// `compaction_end` carries upstream's `CompactionResult`, not the entry: no pig-only `summary` on the wire.
const compactionEnd = fixture.events.find(e => e.type === 'compaction_end');
assert.equal(compactionEnd.result.summary, 'A **summary**');
assert.equal(compactionEnd.result.tokensBefore, 256653);
assert.equal(compactionEnd.summary, undefined);
appendSummaryMessage(fixture.events.find(e => e.type === 'message_end' && e.message.role === 'compactionSummary').message);
assert.equal(chatScroll.children.length, before, 'duplicate compaction event appended another block');
appendHookMessage(fixture.events.find(e => e.type === 'message_end' && e.message.role === 'custom').message);
assert.equal(chatScroll.children.length, before + 1, 'live hook message was not appended');
appendHookMessage(fixture.events.find(e => e.type === 'message_end' && e.message.role === 'custom' && e.message.display === false)?.message || { display: false });
assert.equal(chatScroll.children.length, before + 1, 'hidden hook message was appended');

const edit = new ToolExecutionComponent({ toolCallId: 'edit1', toolName: 'edit', arguments: { path: 'a.php', oldText: 'preview-old', newText: 'preview-new' }, presentation: fixture.previews[0] });
edit.result = { content: [{ type: 'text', text: 'Edited' }], details: { diff: '-1 actual-old\n+1 actual-new' } };
const editBody = edit.formatResultBody();
assert.match(editBody, /actual-old/);
assert.doesNotMatch(editBody, /preview-old/);

// The arguments' preview, before a result: `edits[]`, each pair drawn, and the top-level
// `oldText`/`newText` a session saved before `edits[]` has.
const multi = new ToolExecutionComponent({ toolCallId: 'edit2', toolName: 'edit', arguments: { path: 'a.php', edits: [{ oldText: 'first-old', newText: 'first-new' }, { oldText: 'second-old', newText: 'second-new' }] }, presentation: fixture.previews[1] });
assert.match(multi.element.innerHTML, /first-old[\s\S]*first-new[\s\S]*second-old[\s\S]*second-new/);
assert.match(edit.element.innerHTML, /preview-old[\s\S]*preview-new/, 'a saved session\'s edit lost its preview');
const stringly = new ToolExecutionComponent({ toolCallId: 'edit3', toolName: 'edit', arguments: { path: 'a.php', edits: '[{"oldText":"json-old","newText":"json-new"}]' }, presentation: fixture.previews[2] });
assert.match(stringly.element.innerHTML, /json-old[\s\S]*json-new/);
assert.equal(fixture.previews[3].edits, null, 'a half-written edit was drawn');

const write = new ToolExecutionComponent({ toolCallId: 'write1', toolName: 'write', arguments: { path: 'b.php', content: 'written contents' } });
write.result = { content: [{ type: 'text', text: 'Wrote 16 bytes' }] };
assert.match(write.formatResultBody(), /written contents/);

const bash = new ToolExecutionComponent({ toolCallId: 'bash1', toolName: 'bash', arguments: { command: 'exit 3' } });
bash.finish({ result: { content: [{ type: 'text', text: '' }], details: { exitCode: 3, fullOutputPath: '/tmp/full.txt' } }, isError: true, presentation: fixture.bashNotes });
assert.doesNotMatch(bash.element.querySelector('.tool-details-footer').textContent, /exit 3/, 'the output already says the exit code');
assert.match(bash.element.querySelector('.tool-details-footer').textContent, /Full output: \/tmp\/full.txt/);
assert.equal(bash.result, null, 'finished tool card released its raw result payload');
assert.equal(bash.rawOutput, '', 'finished tool card released its raw output copy');
assert.equal(bash.element.dataset.args, undefined, 'finished tool card released its serialized arguments');
assert.equal(active.toolCards.size, 0, 'completed tool cards are not retained in the tab map');
assert.equal(active.lastScrollTop, chatScroll.scrollTop, 'redrawing messages updates lastScrollTop so a shorter page is not read as scrolling up');

// The PHP RPC adapter and browser adapter agree on the lifecycle and original payload.
const [startEvent, progressEvent, nestedStart, nestedEnd, finishEvent] = fixture.toolEvents;
const liveCount = chatScroll.children.length;
toolExecutionRenderer.start(active, startEvent);
const live = active.toolCards.get('live1');
assert.ok(live);
assert.equal(chatScroll.children.length, liveCount + 1);
toolExecutionRenderer.start(active, startEvent);
assert.equal(active.toolCards.get('live1'), live, 'continue reuses the pending card');
assert.equal(chatScroll.children.length, liveCount + 1);
toolExecutionRenderer.update(active, progressEvent);
assert.match(live.element.querySelector('.tool-body').innerHTML, /working/);
toolExecutionRenderer.start(active, nestedStart);
toolExecutionRenderer.finish(active, nestedEnd);
assert.equal(chatScroll.children.length, liveCount + 1, 'nested call stays in its parent');
assert.match(live.element.querySelector('.tool-nested').innerHTML, /read/);
assert.match(live.element.querySelector('.tool-nested').innerHTML, /12ms/);
toolExecutionRenderer.finish(active, finishEvent);
assert.equal(live.element.dataset.status, 'done');
assert.match(live.element.querySelector('.tool-body').innerHTML, /hello/);
assert.equal(active.toolCards.size, 0);
const finishedCount = chatScroll.children.length;
appendHookMessage(fixture.durableMessage);
assert.equal(chatScroll.children.length, finishedCount, 'the saved record does not duplicate its completed live card');
appendHookMessage(fixture.displayPrompt);
assert.equal(chatScroll.children.length, finishedCount, 'the optimistic user bubble is not repeated');
appendHookMessage(fixture.displayReply);
assert.match(chatScroll.children.at(-1).innerHTML, /external answer/);
chatScroll.children = []; // The fixture's innerHTML setter does not clear its fake DOM.
renderMessages([fixture.displayPrompt, fixture.durableMessage, fixture.displayReply]);
assert.equal(chatScroll.children.filter(c => c.id === 'tool-live1').length, 1, 'history replays exactly one native tool card');
assert.match(chatScroll.children.find(c => c.id === 'tool-live1').querySelector('.tool-body').innerHTML, /hello/);
assert.match(chatScroll.children.find(c => c.id === 'tool-live1').querySelector('.tool-header-status').innerHTML, /1\.5s/);
assert.ok(chatScroll.children.some(c => c.children.some(ch => /external question/.test(ch.innerHTML))));
assert.match(chatScroll.children.at(-1).innerHTML, /external answer/);

// A name with underscores is a name: `_` emphasises only at a word's edge, and nothing inside a
// code span is markup.
assert.equal(renderMarkdown('php set_error_handler 和 go defer 的区别'), '<p>php set_error_handler 和 go defer 的区别</p>');
assert.equal(renderMarkdown('`set_error_handler` and `a*b*c`'), '<p><code>set_error_handler</code> and <code>a*b*c</code></p>');
assert.equal(renderMarkdown('_italic_ and __bold__'), '<p><em>italic</em> and <strong>bold</strong></p>');
assert.match(renderMarkdown('> English Post\n> Line 2'), /quote-copy-btn[\s\S]*<div class="quote-body">English Post<br>Line 2<\/div>/);

console.log('Web message blocks: passed');
