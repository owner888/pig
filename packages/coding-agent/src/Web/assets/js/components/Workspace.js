import { widgetsAt, ansiToHtml, stripAnsi } from '../hooks.js';

const OPEN_KEY = 'pig_workspace_open';
const WIDTH_KEY = 'pig_workspace_width';
const DESKTOP = '(min-width: 1280px)';
const DEFAULT_WIDTH = 320;

/** Leave at least 500px for the conversation on a wide screen. */
export function workspaceWidth(width, viewport, sidebarWidth = 0) {
  const max = Math.max(240, Math.min(600, viewport - sidebarWidth - 500));
  return Math.max(240, Math.min(max, Number.isFinite(width) && width > 0 ? width : DEFAULT_WIDTH));
}

/** Selection belongs to the conversation, not to the pane shared by all tabs. */
export function selectedWorkspaceKey(widgets, key) {
  return widgets.some((widget) => widget.key === key) ? key : widgets[0]?.key ?? null;
}

/**
 * Built-in history sections sit alongside a tab's hook state. Extensions supply text
 * widgets, never client-side HTML or executable code. Opening/resizing is a browser preference;
 * the current section key is kept on the tab, and the contents are replayed by the session pool.
 */
export class Workspace {
  constructor(browser) {
    this.browser = browser;
    this.pane = document.getElementById('workspace-pane');
    this.toggleButton = document.getElementById('workspace-toggle');
    this.closeButton = document.getElementById('workspace-close');
    this.resizeHandle = document.getElementById('workspace-resize');
    this.backdrop = document.getElementById('workspace-backdrop');
    this.tabs = document.getElementById('workspace-tabs');
    this.content = document.getElementById('workspace-content');
    this.empty = document.getElementById('workspace-empty');
    this.wide = window.matchMedia(DESKTOP);
    this.tab = null;
    this.section = null;
    this.pageMode = false;
    this.width = Number(localStorage.getItem(WIDTH_KEY)) || DEFAULT_WIDTH;
    this.desktopOpen = localStorage.getItem(OPEN_KEY) !== '0';
    this.open = this.wide.matches && this.desktopOpen;
    this.drag = null;

    this.toggleButton.addEventListener('click', () => this.setOpen(!this.open));
    this.closeButton.addEventListener('click', () => this.setOpen(false));
    this.backdrop.addEventListener('click', () => this.setOpen(false));
    this.pane.addEventListener('keydown', (event) => {
      // Only a focused workspace handles Escape, not a dialog above it or the conversation.
      if (event.key === 'Escape' && this.open) {
        event.stopPropagation();
        this.setOpen(false);
        this.toggleButton.focus();
      }
    });
    this.wide.addEventListener('change', () => {
      this.open = this.wide.matches && this.desktopOpen;
      this.sync();
    });
    window.addEventListener('resize', () => { if (this.wide.matches) this.applyWidth(); });
    // The left drawer can independently open/rescale on the same viewport.
    this.sidebarObserver = new ResizeObserver(() => { if (this.wide.matches && this.open) this.applyWidth(); });
    this.sidebarObserver.observe(document.getElementById('sidebar'));
    this.resizeHandle.addEventListener('pointerdown', (event) => {
      if (!this.wide.matches || event.button !== 0) return;
      event.preventDefault();
      this.drag = { id: event.pointerId, x: event.clientX, width: this.pane.getBoundingClientRect().width };
      this.resizeHandle.setPointerCapture(event.pointerId);
    });
    this.resizeHandle.addEventListener('pointermove', (event) => {
      if (this.drag?.id !== event.pointerId) return;
      this.width = this.drag.width + this.drag.x - event.clientX;
      this.applyWidth();
    });
    const finish = (event) => {
      if (this.drag?.id !== event.pointerId) return;
      this.drag = null;
      localStorage.setItem(WIDTH_KEY, String(this.width));
      if (this.resizeHandle.hasPointerCapture(event.pointerId)) this.resizeHandle.releasePointerCapture(event.pointerId);
    };
    this.resizeHandle.addEventListener('pointerup', finish);
    this.resizeHandle.addEventListener('pointercancel', finish);
    this.resizeHandle.addEventListener('lostpointercapture', finish);
    this.resizeHandle.addEventListener('keydown', (event) => {
      if (!this.wide.matches || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
      event.preventDefault();
      this.width += event.key === 'ArrowLeft' ? 24 : -24;
      this.applyWidth();
      localStorage.setItem(WIDTH_KEY, String(this.width));
    });
    this.sync();
  }

  applyWidth() {
    const sidebar = document.getElementById('sidebar');
    if (this.wide.matches) this.width = workspaceWidth(this.width, window.innerWidth, sidebar.getBoundingClientRect().width);
    this.pane.style.setProperty('--workspace-width', `${this.width}px`);
    this.resizeHandle.setAttribute('aria-valuemin', '240');
    this.resizeHandle.setAttribute('aria-valuemax', String(workspaceWidth(600, window.innerWidth, sidebar.getBoundingClientRect().width)));
    this.resizeHandle.setAttribute('aria-valuenow', String(Math.round(this.width)));
  }

  setOpen(open) {
    this.open = open;
    if (this.wide.matches) {
      this.desktopOpen = open;
      localStorage.setItem(OPEN_KEY, open ? '1' : '0');
    }
    this.sync();
  }

  setPageMode(pageMode) {
    this.pageMode = pageMode;
    this.sync();
  }

  sync() {
    const visible = this.open && !this.pageMode;
    this.pane.hidden = !visible;
    this.backdrop.hidden = !visible || this.wide.matches;
    this.toggleButton.hidden = this.pageMode;
    this.toggleButton.setAttribute('aria-expanded', String(visible));
    this.toggleButton.textContent = visible ? '›' : '‹';
    if (visible) this.applyWidth();
    this.render(this.tab);
  }

  render(tab) {
    const widgets = tab ? [...this.browser.sections(tab), ...widgetsAt(tab.hook, 'workspace')] : [];
    const key = selectedWorkspaceKey(widgets, tab?.workspaceKey);
    const same = tab === this.tab && key === this.section;
    const scroll = same ? this.content.scrollTop : 0;
    this.tab = tab;
    this.section = key;
    if (tab) tab.workspaceKey = key;
    this.tabs.replaceChildren();
    this.tabs.hidden = widgets.length === 0;
    this.empty.hidden = widgets.length !== 0;
    this.content.hidden = widgets.length === 0;
    for (const w of widgets) {
      const button = document.createElement('button');
      button.className = 'workspace-tab';
      button.type = 'button';
      button.setAttribute('role', 'tab');
      button.setAttribute('aria-selected', String(w.key === key));
      button.setAttribute('aria-controls', 'workspace-content');
      button.textContent = stripAnsi(w.title || w.key);
      button.title = button.textContent;
      button.addEventListener('click', () => { tab.workspaceKey = w.key; this.render(tab); });
      this.tabs.appendChild(button);
    }
    if (this.browser.render(this, tab, key)) return;
    const selected = widgets.find((w) => w.key === key);
    this.content.innerHTML = selected ? selected.lines.map(ansiToHtml).join('\n') : '';
    this.content.scrollTop = scroll;
  }
}
