<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test;

use PHPUnit\Framework\TestCase;

/**
 * Opening a conversation, the folder picker, the session list, a terminal drawer or the login page
 * must not focus an input on a phone or touch screen, where focus brings up the on-screen keyboard
 * over half a small viewport before anything is read.
 */
final class WebAutoFocusTest extends TestCase
{
    public function testInitialFocusGoesThroughMobileGuard(): void
    {
        $assets = dirname(__DIR__) . '/src/Web/assets';
        $js = $assets . '/js';

        foreach (['index.html', 'login.html'] as $html) {
            $contents = (string) file_get_contents($assets . '/' . $html);
            $this->assertDoesNotMatchRegularExpression(
                '/\bautofocus\b/i',
                $contents,
                "$html must not carry a static autofocus attribute.",
            );
            $this->assertStringContainsString(
                'interactive-widget=resizes-content',
                $contents,
                "$html must opt into layout-viewport resize when the mobile keyboard opens.",
            );
        }

        $app = (string) file_get_contents($js . '/app.js');
        $this->assertMatchesRegularExpression('/function openTab\(tab\)\s*\{[\s\S]*?autoFocus\(promptInput\);\s*\}/', $app);
        $this->assertMatchesRegularExpression('/function openSessionSearch\(\)\s*\{[\s\S]*?autoFocus\(input\);/', $app);

        $cwd = (string) file_get_contents($js . '/components/CwdPicker.js');
        $this->assertStringContainsString('autoFocus(input);', $cwd);
        $this->assertStringNotContainsString('input.focus();', $cwd);

        $term = (string) file_get_contents($js . '/components/WebTerminal.js');
        $this->assertStringContainsString('autoFocus(tab.term);', $term);
        $this->assertStringContainsString('autoFocus(tab?.term);', $term);

        $login = (string) file_get_contents($js . '/login.js');
        $this->assertDoesNotMatchRegularExpression('/^\s*name\.focus\(\);/m', $login);
        $this->assertStringContainsString('(hover: none) and (pointer: coarse), (max-width: 768px)', $login);
    }

    public function testAutoFocusSkipsPhonesAndFocusesDesktop(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser module');
        }

        $utilsUrl = 'file://' . realpath(dirname(__DIR__) . '/src/Web/assets/js/utils.js');
        $script = <<<JS
const { autoFocus } = await import({$this->jsString($utilsUrl)});
let calls = 0;
const el = { focus() { calls++; } };

globalThis.window = { matchMedia: () => ({ matches: true }) };
autoFocus(el);
if (calls !== 0) { console.error("focused on mobile"); process.exit(1); }

globalThis.window = { matchMedia: () => ({ matches: false }) };
autoFocus(el);
if (calls !== 1) { console.error("did not focus on desktop"); process.exit(1); }
console.log("WebAutoFocus: passed");
JS;

        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' --input-type=module -e ' . escapeshellarg($script) . ' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('WebAutoFocus: passed', implode("\n", $out));
    }

    public function testViewportAlignsWithPannedVisualViewportWhenOnScreenKeyboardRises(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser module');
        }

        $viewportUrl = 'file://' . realpath(dirname(__DIR__) . '/src/Web/assets/js/viewport.js');
        $script = <<<JS
const props = new Map();
const vvListeners = {};
const windowListeners = {};
const vv = {
  height: 800,
  offsetTop: 0,
  scale: 1,
  addEventListener(type, fn) { vvListeners[type] = fn; },
};

globalThis.localStorage = { getItem: () => "0", setItem() {} };
globalThis.window = {
  innerHeight: 800,
  CSS: { supports: () => false },
  scrollY: 0,
  visualViewport: vv,
  scrollTo() {},
  addEventListener(type, fn) { windowListeners[type] = fn; },
};
globalThis.document = {
  activeElement: null,
  documentElement: {
    style: {
      setProperty(k, v) { props.set(k, v); },
      getPropertyValue(k) { return props.get(k) || ""; },
      removeProperty(k) { props.delete(k); },
    },
  },
  getElementById: () => null,
  addEventListener() {},
};

await import({$this->jsString($viewportUrl)});

// Portrait phone with an on-screen keyboard (height 320): the visual viewport shrinks to 480 and
// pans down by 320 inside the 800px layout viewport. Both --app-height and --app-offset must track
// the visual viewport so the page is not shifted up by an extra keyboard height.
vv.height = 480;
vv.offsetTop = 320;
vvListeners.resize();
if (props.get("--app-height") !== "480px" || props.get("--app-offset") !== "320px") {
  console.error("unexpected keyboard viewport vars", Object.fromEntries(props));
  process.exit(1);
}

// iPad hardware-keyboard bar (68px < 150px): CSS owns the full window height, with no offset.
vv.height = 732;
vv.offsetTop = 68;
vvListeners.resize();
if (props.has("--app-height") || props.get("--app-offset") !== "0px") {
  console.error("the hardware bar overrode the window height", Object.fromEntries(props));
  process.exit(1);
}

// The window shrinks while the keyboard is visible. At first only the layout viewport resizes.
vv.height = 480;
vv.offsetTop = 0;
vvListeners.resize();
window.innerHeight = 540;
windowListeners.resize();
if (props.has("--app-height") || props.get("--app-offset") !== "0px") {
  console.error("window resize left a stale keyboard height", Object.fromEntries(props));
  process.exit(1);
}

// The bar is dismissed and the window grows again. Even if WebKit reports the same (now stale)
// height for both APIs, no pixel override may prevent the CSS height from following the window.
vv.height = 540;
vvListeners.resize();
if (props.has("--app-height") || props.get("--app-offset") !== "0px") {
  console.error("the idle viewport overrode CSS", Object.fromEntries(props));
  process.exit(1);
}

console.log("WebViewport: passed");
JS;

        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' --input-type=module -e ' . escapeshellarg($script) . ' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('WebViewport: passed', implode("\n", $out));
    }

    public function testIPadReservesTheBarInSafariAndOnTheHomeScreen(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser module');
        }

        $viewportUrl = 'file://' . realpath(dirname(__DIR__) . '/src/Web/assets/js/viewport.js');
        $script = <<<'JS'
import assert from 'node:assert/strict';
const props = new Map();
const root = { clientHeight: 724, style: {
  setProperty: (k, v) => props.set(k, v), removeProperty: k => props.delete(k),
  getPropertyValue: k => props.get(k) || '',
} };
const vv = Object.assign(new EventTarget(), { height: 724, offsetTop: 0, scale: 1 });
const input = { id: 'prompt-input', getBoundingClientRect() { throw Error('the capsule must not reposition the prompt'); } };
const meta = { content: 'viewport-fit=cover, interactive-widget=resizes-content' };
globalThis.document = Object.assign(new EventTarget(), {
  documentElement: root, activeElement: null, getElementById: () => input,
  querySelector: selector => selector === 'meta[name="viewport"]' ? meta : null,
});
globalThis.window = Object.assign(new EventTarget(), {
  innerHeight: 724, innerWidth: 1158, outerHeight: 756, visualViewport: vv, scrollY: 0, scrollTo() {},
  CSS: { supports: () => true },
  matchMedia: query => ({ matches: !query.includes('standalone') || process.argv[2] === 'standalone' }),
});
await import(process.argv[1]);
function check(height, reserve, offset = 0) {
  assert.equal(props.get('--app-height'), height + 'px', 'sidebar and workspace height');
  assert.equal(props.get('--bar-lift'), reserve + 'px', 'reserved space below the controls');
  assert.equal(props.get('--app-offset'), offset + 'px', 'workspace top');
}
check(724, 68);
for (let cycle = 0; cycle < 2; cycle++) {
  document.activeElement = input;
  document.dispatchEvent(new Event('focusin'));
  check(724, 68);
  for (const [inner, visible, pan] of [[724, 710, 0], [656, 656, 68], [656, 656, 0], [724, 656, 0]]) {
    window.innerHeight = inner;
    vv.height = visible;
    vv.offsetTop = pan;
    vv.dispatchEvent(new Event('resize'));
    check(724, 68);
  }
  // On device the layout viewport also lost 68px. Deduct only what WebKit took:
  // the list must fit, while the controls stay at 724 - 68 - 16 = 640 through blur.
  for (const h of [700, 656]) {
    root.clientHeight = window.innerHeight = vv.height = h;
    window.dispatchEvent(new Event('resize'));
    check(h, h - 656);
  }
  document.activeElement = null;
  document.dispatchEvent(new Event('focusout'));
  await new Promise(resolve => setTimeout(resolve, 0));
  check(656, 0);
  root.clientHeight = window.innerHeight = vv.height = 724;
  vv.dispatchEvent(new Event('resize'));
  check(724, 68);
}
assert.equal(meta.content, 'viewport-fit=cover, interactive-widget=resizes-visual');
// Even a resize by exactly the bar height is a real resize if the window changed.
document.activeElement = input;
window.outerHeight -= 68;
root.clientHeight = window.innerHeight = vv.height = 656;
window.dispatchEvent(new Event('resize'));
check(656, 68);
root.clientHeight = window.innerHeight = vv.height = 540;
window.dispatchEvent(new Event('resize'));
check(540, 68);
vv.height = 240;
vv.offsetTop = 300;
vv.dispatchEvent(new Event('resize'));
check(240, 0, 300);
vv.height = 472;
vv.offsetTop = 0;
vv.dispatchEvent(new Event('resize'));
check(540, 68);
JS;
        foreach (['standalone', 'browser'] as $mode) {
            $out = [];
            $code = 0;
            exec(escapeshellarg($node) . ' --input-type=module -e ' . escapeshellarg($script)
                . ' ' . escapeshellarg($viewportUrl) . ' ' . $mode . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, $mode . ': ' . implode("\n", $out));
        }
    }

    public function testNonTabletWebKitMeasuresTheBarWithoutReusingAnOldLift(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser module');
        }

        $assets = dirname(__DIR__) . '/src/Web/assets';
        $viewportUrl = 'file://' . realpath($assets . '/js/viewport.js');
        $script = <<<'JS'
import assert from 'node:assert/strict';
const props = new Map();
const px = key => parseFloat(props.get(key)) || 0;
const vv = Object.assign(new EventTarget(), { height: 656, offsetTop: 0, scale: 1 });
let cssHeight = 724;
const bodyHeight = () => px('--app-height') || cssHeight;
const input = { getBoundingClientRect: () => ({ bottom: bodyHeight() - 52 - px('--bar-lift') }) };
globalThis.localStorage = { getItem: key => key === 'pig_bar_lift' ? '79' : null, setItem() {} };
globalThis.window = Object.assign(new EventTarget(), {
  innerHeight: 724, innerWidth: 1158, visualViewport: vv, scrollY: 0, scrollTo() {},
  CSS: { supports: () => true }, matchMedia: () => ({ matches: false }),
});
globalThis.document = Object.assign(new EventTarget(), {
  activeElement: input, getElementById: () => input,
  documentElement: { style: {
    setProperty: (k, v) => props.set(k, v), removeProperty: k => props.delete(k),
    getPropertyValue: k => props.get(k) || '',
  } },
});
await import(process.argv[1]);
assert.equal(bodyHeight(), 724, 'the 68px accessory must not shorten the sidebar');
assert.equal(input.getBoundingClientRect().bottom, 616, 'clear the visible edge by 40px, not a cached 79px lift');

document.activeElement = null;
vv.height = cssHeight = 724;
vv.dispatchEvent(new Event('resize'));
assert.equal(input.getBoundingClientRect().bottom, 616, 'blur must not make the prompt jump');
assert.equal(props.has('--app-height'), false);

document.activeElement = input;
for (const h of [705, 680, 656]) {
  vv.height = h;
  vv.dispatchEvent(new Event('resize'));
  assert.equal(input.getBoundingClientRect().bottom, 616, 'refocus must not follow the sliding bar');
}
window.innerHeight = 656;
vv.offsetTop = 68;
vv.dispatchEvent(new Event('scroll'));
assert.equal(bodyHeight(), 724, 'panned frame must not shrink the window');
assert.equal(px('--bar-lift'), 56);
vv.offsetTop = 0;
window.innerHeight = vv.height = cssHeight = 540;
window.dispatchEvent(new Event('resize'));
assert.equal(bodyHeight(), 540, 'the smaller window owns its height');
assert.equal(px('--bar-lift'), 0, 'do not carry the previous window lift into a resize');

document.activeElement = input;
vv.height = 450;
vv.dispatchEvent(new Event('resize'));
assert.equal(px('--bar-lift'), 78);
vv.height = 472;
vv.dispatchEvent(new Event('resize'));
assert.equal(px('--bar-lift'), 56, 'an oversized sample must not become a permanent minimum');
vv.height = 240;
vv.dispatchEvent(new Event('resize'));
assert.equal(bodyHeight(), 240);
assert.equal(px('--bar-lift'), 0);
JS;
        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' --input-type=module -e ' . escapeshellarg($script) . ' ' . escapeshellarg($viewportUrl) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    /** The mistake from a real run: pinch-zooming an image in the lightbox, the prompt still focused. */
    public function testAPinchZoomIsNotTakenForTheIpadsBar(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not available to run the browser module');
        }

        $viewportUrl = 'file://' . realpath(dirname(__DIR__) . '/src/Web/assets/js/viewport.js');
        $script = <<<JS
const props = new Map();
const vvListeners = {};
const stored = [];
const vv = {
  height: 800,
  offsetTop: 0,
  scale: 1,
  addEventListener(type, fn) { vvListeners[type] = fn; },
};
const input = { getBoundingClientRect: () => ({ bottom: 780 }) };

globalThis.localStorage = { getItem: () => "0", setItem(k, v) { stored.push(v); } };
globalThis.window = {
  innerHeight: 800,
  CSS: { supports: () => false },
  scrollY: 0,
  visualViewport: vv,
  scrollTo() {},
  addEventListener() {},
};
globalThis.document = {
  activeElement: input,
  documentElement: {
    style: {
      setProperty(k, v) { props.set(k, v); },
      getPropertyValue(k) { return props.get(k) || ""; },
      removeProperty(k) { props.delete(k); },
    },
  },
  getElementById: () => input,
  addEventListener() {},
};

await import({$this->jsString($viewportUrl)});

// Zoomed to 1.1: the visible height is 727, 73px short, which the bar's rule would lift the prompt for.
vv.scale = 1.1;
vv.height = 727;
vvListeners.resize();
vv.scale = 1;
vv.height = 800;
vvListeners.resize();
if (stored.length !== 0 || props.get("--bar-lift") !== "0px" || props.has("--app-height")) {
  console.error("a pinch zoom moved the page", stored, Object.fromEntries(props));
  process.exit(1);
}

console.log("WebPinchZoom: passed");
JS;

        $out = [];
        $code = 0;
        exec(escapeshellarg($node) . ' --input-type=module -e ' . escapeshellarg($script) . ' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('WebPinchZoom: passed', implode("\n", $out));
    }

    private function jsString(string $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
