import assert from 'node:assert/strict';
import fs from 'node:fs';

const app = fs.readFileSync(`${process.argv[2]}/app.js`, 'utf8');
const start = app.indexOf('    async function mergeAgentModels()');
const end = app.indexOf('    providerSelect.addEventListener(', start);
assert.ok(start >= 0 && end > start);
const tiersStart = app.indexOf('    const SERVICE_TIERS = ');
const tiersEnd = app.indexOf('\n', tiersStart);
const tierControlStart = app.indexOf('    function updateServiceTierControl(');
const tierControlEnd = app.indexOf('    updateServiceTierControl(null, "default");', tierControlStart);
assert.ok(tiersStart >= 0 && tiersEnd > tiersStart && tierControlStart >= 0 && tierControlEnd > tierControlStart);

class Select {
  constructor() { this.options = []; this.value = ''; this.disabled = false; this.hidden = false; }
  set innerHTML(value) { this.options = []; this.value = ''; }
  appendChild(option) { this.options.push(option); }
  closest() { return null; }
}
const providerSelect = new Select();
const modelSelect = new Select();
const thinkingSelect = new Select();
const serviceTierSelect = new Select();
const document = { createElement: () => ({}) };
const availableModels = [{ provider: 'native', id: 'fast', reasoning: true, thinkingLevels: ['off', 'low', 'medium'], supportsServiceTier: true }];
let agentRows = [
  { provider: 'agy', id: 'fast', label: 'agy', thinkingLevels: ['low', 'medium', 'high'] },
  { provider: 'legacy', id: 'old', label: 'legacy' },
];
const active = { bound: true, rpc: async () => ({ agents: agentRows }) };
const factory = new Function('availableModels', 'active', 'providerSelect', 'modelSelect', 'thinkingSelect', 'serviceTierSelect', 'document', `
  let preferredThinkingLevel = 'medium', currentProvider = '', currentModelId = '';
  ${app.slice(tiersStart, tiersEnd)}
  ${app.slice(tierControlStart, tierControlEnd)}
  ${app.slice(start, end)}
  return { mergeAgentModels, updateModelsForProvider, preferred: () => preferredThinkingLevel };
`);
const { mergeAgentModels, updateModelsForProvider, preferred } = factory(availableModels, active, providerSelect, modelSelect, thinkingSelect, serviceTierSelect, document);
assert.equal(await mergeAgentModels(), true);
assert.equal(await mergeAgentModels(), false, 'unchanged cached rows do not redraw the selector');
assert.deepEqual(availableModels[1].thinkingLevels, ['low', 'medium', 'high']);
assert.deepEqual(availableModels[2].thinkingLevels, ['off']);

providerSelect.value = 'agy';
updateModelsForProvider('agy', 'fast');
assert.equal(thinkingSelect.disabled, true, 'catalogue hints alone cannot authorize a live change');
assert.equal(serviceTierSelect.hidden, true, 'external Agent models have no service-tier control');
assert.deepEqual(thinkingSelect.options.map(o => o.value), ['low', 'medium', 'high']);
updateModelsForProvider('agy', 'fast', 'high', ['low', 'high']);
assert.equal(thinkingSelect.disabled, false);
assert.deepEqual(thinkingSelect.options.map(o => o.value), ['low', 'high']);
assert.equal(thinkingSelect.value, 'high');
assert.equal(preferred(), 'medium', 'the Agent never overwrites the native preference');
updateModelsForProvider('agy', 'fast', null, []);
assert.equal(thinkingSelect.disabled, true);

providerSelect.value = 'native';
updateModelsForProvider('native', 'fast');
assert.equal(thinkingSelect.disabled, false);
assert.equal(thinkingSelect.value, 'medium');
assert.equal(serviceTierSelect.hidden, false, 'supported native model exposes its service-tier control');
assert.deepEqual(thinkingSelect.options.map(o => o.value), ['off', 'low', 'medium']);
providerSelect.value = 'legacy';
updateModelsForProvider('legacy', 'old');
assert.equal(serviceTierSelect.hidden, true);
assert.equal(thinkingSelect.disabled, true);
assert.deepEqual(thinkingSelect.options.map(o => o.value), ['off']);
agentRows = [{ provider: 'agy', id: 'fast', label: 'agy', thinkingLevels: ['high'] }];
assert.equal(await mergeAgentModels(), true);
assert.deepEqual(availableModels.map(m => m.provider), ['native', 'agy']);
assert.deepEqual(availableModels[1].thinkingLevels, ['high'], 'refresh replaces, not appends, cached Agent rows');
console.log('Web agent thinking: passed');
