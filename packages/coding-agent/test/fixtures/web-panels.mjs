import assert from 'node:assert/strict';

// The core provider account panel's actual blocks, drawn by the page's panels.js.
const root = process.argv[2];
const fixture = JSON.parse(Buffer.from(process.argv[3], 'base64').toString('utf8'));
const { blocksToHtml, createPanels, panelForCommand, placementOf } = await import(`${root}/panels.js`);

const accounts = blocksToHtml(fixture.accounts);

// Two accounts, the active one marked; every string is text, so the address's `<two>` is escaped.
assert.equal((accounts.match(/class="panel-item[" ]/g) || []).length, 2);
assert.equal((accounts.match(/class="panel-item active"/g) || []).length, 1);
assert.ok(accounts.includes('&lt;two&gt;@example.com'));
assert.ok(!accounts.includes('<two>'));
assert.ok(accounts.includes('&lt;b&gt;bad&lt;/b&gt;'), 'a problem is text too');
assert.ok(accounts.includes('<span class="panel-item-meta tone-warning">token expired</span>'));

// The buttons carry their action, arguments and question for `openPanel()`.
const inactive = fixture.accounts.find(block => block.type === 'list').items.find(row => !row.active);
const selectArgs = JSON.stringify(inactive.actions[0].args).replace(/"/g, '&quot;');
assert.ok(accounts.includes(`data-action="select" data-args="${selectArgs}"`));
assert.ok(accounts.includes('data-confirm="Stop other sessions using this provider before changing accounts. Continue?"'));
assert.equal((accounts.match(/data-action="remove"/g) || []).length, 2);
assert.ok(accounts.includes('class="mini-btn panel-action danger"'));
assert.ok(accounts.includes('data-confirm="Remove &lt;two&gt;@example.com from pig? Legacy backups are not changed."'));

// A meter: its share as a number and a bar, and what it says under it.
const meter = blocksToHtml([{ type: 'meter', label: 'Weekly limit', value: 0.15, detail: 'resets in 1h 30m' }]);
assert.ok(meter.includes('<span class="panel-meter-pct">15%</span>'));
assert.ok(meter.includes('<div class="panel-meter-bar out"><div style="width:15%"></div></div>'));
assert.ok(meter.includes('<div class="panel-meter-detail">resets in 1h 30m</div>'));

// A meter's colour is the terminal's (`UsageView::barRole()`): green from half, yellow from a fifth.
const level = (value) => blocksToHtml([{ type: 'meter', label: 'x', value }]).match(/panel-meter-bar (\w+)/)[1];
assert.deepEqual([1, 0.5, 0.49, 0.2, 0.19, 0].map(level), ['plenty', 'plenty', 'low', 'low', 'out', 'out']);

// What the page does not know, or that is not a block, draws nothing rather than breaking.
assert.equal(blocksToHtml([{ type: 'chart' }, null, 'x', { type: 'lazy' }, { type: 'actions', actions: [{ label: 'no action' }] }]), '<div class="panel-actions"></div>');
assert.equal(blocksToHtml(undefined), '');
assert.ok(blocksToHtml([{ type: 'meter', label: 'over', value: 7 }]).includes('width:100%'));
assert.ok(blocksToHtml([{ type: 'text', text: 'x', tone: 'evil" onclick="' }]).includes('class="panel-text"'), 'an unknown tone is no tone');

// Tabs: a bar and a pane each, the first shown and the rest hidden until chosen.
const tabs = blocksToHtml([{ type: 'tabs', tabs: [
  { label: 'Installed (1)', blocks: [{ type: 'text', text: 'one' }] },
  { label: '<Market>', blocks: [{ type: 'lazy', section: 'market', placeholder: '…' }] },
  null,
] }]);
assert.equal((tabs.match(/class="panel-tab[" ]/g) || []).length, 2);
assert.ok(tabs.includes('<button class="panel-tab active" role="tab" data-tab="0">Installed (1)</button>'));
assert.ok(tabs.includes('data-tab="1">&lt;Market&gt;</button>'));
assert.ok(tabs.includes('<div class="panel-tab-pane" data-tab="0"><div class="panel-text">one</div></div>'));
assert.ok(tabs.includes('<div class="panel-tab-pane" data-tab="1" hidden><div class="panel-lazy" data-section="market">'));
assert.equal(blocksToHtml([{ type: 'tabs', tabs: [] }]), '');

// A panel's commands open it: `/accounts` and the extension's own name.
const panels = [{ id: 'provider-accounts', commands: ['accounts'] }];
assert.equal(panelForCommand(panels, '/accounts')?.id, 'provider-accounts');
assert.equal(panelForCommand(panels, ' /accounts ')?.id, 'provider-accounts');
assert.equal(panelForCommand(panels, '/antigravity.accounts migrate'), null);
assert.equal(panelForCommand(panels, '/accounts now'), null);
assert.equal(panelForCommand([], '/accounts'), null);

// Where a panel goes: the person's move, else the extension's placement, else the sidebar.
const top = { id: 'a', placement: 'header' };
assert.equal(placementOf(top, {}), 'header');
assert.equal(placementOf(top, { a: 'sidebar' }), 'sidebar');
assert.equal(placementOf({ id: 'b' }, {}), 'sidebar');
assert.equal(placementOf({ id: 'b', placement: 'footer' }, { b: 'nowhere' }), 'sidebar', 'nonsense is neither');
assert.equal(placementOf({ id: 'b' }, { b: 'header' }), 'header');
assert.equal(placementOf(top, null), 'header');

// A dialog can dismiss without changes or update just the lazy list. Both return the same tabs.
const section = { dataset: { section: 'items' }, isConnected: true, closest: () => null };
let click, refresh, redraws = 0, replacements = 0;
const body = {
  set innerHTML(html) { redraws++; this.html = html; },
  addEventListener(type, fn) { if (type === 'click') click = fn; },
  querySelectorAll(selector) { return selector === '.panel-lazy' && this.html.includes('panel-lazy') ? [section] : []; },
};
Object.defineProperty(section, 'innerHTML', { set(html) { replacements++; section.html = html; } });
const layout = [{ type: 'tabs', tabs: [{ label: 'Items', blocks: [{ type: 'lazy', section: 'items' }] }] }];
const requests = [];
const textBlocks = text => [{ type: 'text', text }];
let actionBlocks = layout;
let panelResponse = () => ({ ok: true, blocks: layout });
globalThis.document = { getElementById: () => null };
globalThis.fetch = async url => ({
  json: () => url.includes('section=')
    ? new Promise(resolve => requests.push(text => resolve({ ok: true, blocks: textBlocks(text) })))
    : url.startsWith('/api/panels?') ? { panels } : panelResponse(),
});
const page = createPanels({
  locale: () => 'en', t: key => key,
  openModal({ onOpen }) {
    onOpen({
      classList: { add() {} },
      querySelector(s) {
        if (s === '.panel-body') return body;
        if (s === '.panel-refresh') return { addEventListener(_, fn) { refresh = fn; } };
        return null;
      },
    });
    return {};
  },
  act: async () => ({ ok: true, blocks: actionBlocks }),
});
const tick = () => new Promise(resolve => setImmediate(resolve));
const act = async () => {
  const button = { dataset: { action: 'inspect' } };
  click({ target: { closest: s => s === '.panel-action' ? button : null } });
  await tick();
  assert.equal(button.disabled, false);
};
await page.load();
page.open(panels[0].id);
await tick();
requests.shift()('original');
await tick();
await act();
requests.shift()('original');
await tick();
assert.deepEqual([redraws, replacements], [1, 1], 'a dismissed dialog keeps the list and its scroll container');
await act();
await act();
const older = requests.shift();
requests.shift()('updated');
await tick();
older('stale');
await tick();
assert.deepEqual([redraws, replacements], [1, 2], 'refresh only the changed section');
assert.ok(section.html.includes('updated'), 'a slow section response cannot revert a newer edit');

// A full refresh can finish after an action has already rendered a new layout.
for (const fail of [false, true]) {
  let finish;
  panelResponse = () => new Promise((resolve, reject) => {
    finish = () => fail ? reject(new Error('offline')) : resolve({ ok: true, blocks: textBlocks('old snapshot') });
  });
  const pending = refresh();
  await tick();
  actionBlocks = textBlocks('saved edit');
  await act();
  const updated = body.html;
  assert.ok(updated.includes('saved edit'));
  finish();
  await pending;
  assert.equal(body.html, updated, 'an older panel refresh cannot overwrite an action result');
}
panelResponse = () => ({ ok: true, blocks: textBlocks('latest snapshot') });
await refresh();
assert.ok(body.html.includes('latest snapshot'), 'a subsequent refresh still updates the panel');

console.log('Web panels: passed');
