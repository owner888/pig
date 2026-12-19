import { currentLocale, t } from "../i18n.js";
import { markdownPictures } from "../markdown.js";
import { fileUrl } from "../files.js";
import { loadPicture, openImageLightbox } from "./ImageLightbox.js";

// Widget keys come from extensions. Keep the built-in sections in a separate namespace.
const messages = Symbol("messages"), images = Symbol("images");

export function sessionImageUrl(tab, ref) {
  return `/api/session-image?${new URLSearchParams({ cwd: tab.cwd, file: tab.sessionFile, ref })}`;
}

function picture(tab, ref, thumbnail) {
  if (tab.sessionFile && tab.cwd) return sessionImageUrl(tab, ref) + (thumbnail ? "&thumb=1" : "");
  // A private session has no file to identify it to the HTTP server. Ask its own child,
  // only when the tile enters the viewport. Never write private images into storage.
  return async () => {
    const image = await tab.rpc({ type: "get_image", ref, thumbnail });
    return `data:${image.mimeType};base64,${image.data}`;
  };
}

function appendRow(tab, state, row) {
  const { at, timestamp, text, refs } = row;
  const user = row.role === "user";
  const items = [];
  const files = new Set(markdownPictures(text));
  const paste = user && !refs.length && text.match(/^\s*(\/[^\s\n]+\.(?:png|jpg|jpeg|gif|webp))/i);
  if (paste) files.add(paste[1]);
  for (const path of files) {
    items.push({ src: fileUrl(path), thumb: fileUrl(path) + "&thumb=1", name: path.split("/").pop() });
  }
  for (const ref of refs) items.push({ src: picture(tab, ref, false), thumb: picture(tab, ref, true), ref });
  for (const item of items) state.images.push(Object.assign(item, { at, user, timestamp }));
  if (user) state.messages.push({ at, timestamp, text, items });
}

function element(tag, cls, text) {
  const el = document.createElement(tag);
  el.className = cls;
  if (text !== undefined) el.textContent = text;
  if (tag === "button") el.type = "button";
  return el;
}

/** One workspace, one lazy directory per conversation. No dependency on the mounted chat page. */
export class ConversationBrowser {
  constructor(jump, error) {
    this.jump = jump;
    this.error = error;
    this.visible = new IntersectionObserver(entries => {
      for (const { target, isIntersecting } of entries) {
        if (!isIntersecting || !target.isConnected) continue;
        this.visible.unobserve(target);
        loadPicture(target, target.picture);
      }
    }, { rootMargin: "160px" });
  }

  sections(tab) {
    const s = tab.directory;
    const label = (key, count) => count ? `${t(key)} ${count}` : t(key);
    return [{ key: messages, title: label("ws_messages", s?.messages.length) },
      { key: images, title: label("ws_images", s?.images.length) }];
  }

  update(tab, reset = false) {
    if (reset) tab.directory = null;
    else if (tab.directory) tab.directory.dirty = true;
    if (tab === this.workspace.tab && !this.workspace.pane.hidden) this.workspace.render(tab);
  }

  async read(tab) {
    const s = tab.directory ??= { messages: [], images: [], next: 0, dirty: true, filter: "all", search: "" };
    if (s.pending) return s.pending;
    if (!s.dirty) return s;
    s.pending = (async () => {
      do {
        s.dirty = false;
        const d = await tab.rpc({ type: "get_conversation_index", from: s.next, cursor: s.cursor });
        if (tab.directory !== s || tab.closed) return;
        if (d.start === 0) { s.images = []; s.messages = []; }
        for (const row of d.rows) appendRow(tab, s, row);
        s.next = d.next;
        s.cursor = d.cursor;
        if (d.next < d.total) s.dirty = true;
      } while (s.dirty);
      return s;
    })();
    try {
      return await s.pending;
    } catch (error) {
      s.dirty = true;
      throw error;
    } finally { s.pending = null; }
  }

  locate(tab, at) {
    if (!this.workspace.wide.matches) this.workspace.setOpen(false);
    this.jump(tab, at).catch(error => this.error(error.message, "error"));
  }

  show(tab, list, item) {
    openImageLightbox(item.src, list.slice(), list.indexOf(item), at => this.locate(tab, at));
  }

  async open(tab, target, src) {
    if (!tab?.scroller.contains(target)) return openImageLightbox(src);
    const block = target.closest("[data-history]");
    const at = Number(block?.dataset.history);
    const n = [...(block?.querySelectorAll("img.msg-image-thumb:not(a img)") || [])].indexOf(target);
    const matches = item => typeof item.src === "string" && new URL(item.src, location.href).href === src;
    try {
      const s = await this.read(tab);
      if (!s || tab !== this.workspace.tab) return;
      const same = s.images.filter(item => item.at === at);
      const item = same.find(matches) || same.filter(i => i.ref)[n] || s.images.findLast(matches);
      if (item) return this.show(tab, s.images, item);
    } catch (error) {
      if (tab !== this.workspace.tab) return;
      this.error(error.message, "error");
    }
    // A live picture (e.g. a Markdown link in an answer still streaming) isn't persisted yet.
    openImageLightbox(src);
  }

  render(workspace, tab, key) {
    this.workspace = workspace;
    const host = workspace.content;
    const builtIn = key === images || key === messages;
    if (!builtIn || workspace.pane.hidden) {
      this.visible.disconnect();
      this.view = null;
      host.classList.remove("directory");
      if (builtIn) host.replaceChildren();
      return builtIn;
    }
    host.classList.add("directory");
    if (this.view?.tab !== tab || this.view.key !== key || this.view.state !== tab.directory || this.view.locale !== currentLocale) {
      this.visible.disconnect();
      this.view = { tab, key, state: tab.directory, locale: currentLocale };
      host.replaceChildren(element("div", "directory-note", t("loading")));
    }
    const view = this.view;
    if (!tab.bound || !tab.messagesLoaded || view.loading || (view.list && !tab.directory?.dirty)) return true;
    view.loading = true;
    const result = this.read(tab);
    view.state = tab.directory;
    result.then(s => {
      if (!s || this.view !== view || tab.directory !== s) return;
      const rows = key === messages ? s.messages : s.images;
      if (!view.list) this.controls(view);
      if (view.rows !== rows || view.count !== rows.length) {
        this.draw(view);
        view.rows = rows;
        view.count = rows.length;
      }
      view.loading = false;
      workspace.render(tab);
    }).catch(error => {
      if (view !== this.view) return;
      view.loading = false;
      view.list = view.rows = null;
      const retry = element("button", "workspace-tab", t("ws_retry"));
      retry.onclick = () => { this.view = null; workspace.render(tab); };
      host.replaceChildren(element("div", "directory-note", error.message), retry);
    });
    return true;
  }

  controls(view) {
    const s = view.state;
    const tools = element("div", "directory-tools");
    view.list = element("div", "directory-list");
    if (view.key === messages) {
      const input = element("input", "modal-input");
      input.type = "search";
      input.placeholder = t("ws_search");
      input.setAttribute("aria-label", input.placeholder);
      input.value = s.search;
      input.oninput = () => { s.search = input.value; this.draw(view, true); };
      tools.append(input);
    } else {
      for (const filter of ["all", "user", "assistant"]) {
        const btn = element("button", "workspace-tab", t(`ws_${filter}`));
        btn.setAttribute("aria-pressed", String(s.filter === filter));
        btn.onclick = () => {
          s.filter = filter;
          for (const child of tools.children) child.setAttribute("aria-pressed", String(child === btn));
          this.draw(view, true);
        };
        tools.append(btn);
      }
    }
    this.workspace.content.replaceChildren(tools, view.list);
  }

  thumbnail(item) {
    const img = document.createElement("img");
    img.alt = item.name || t("image_preview");
    img.decoding = "async";
    img.picture = item.thumb;
    img.onerror = () => { img.alt = t("ws_unavailable"); };
    this.visible.observe(img);
    return img;
  }

  draw({ tab, state: s, key, list }, reset = false) {
    this.visible.disconnect();
    const query = s.search.trim().toLowerCase();
    const prompts = key === messages;
    const rows = prompts ? s.messages.filter(m => m.text.toLowerCase().includes(query))
      : s.images.filter(i => s.filter === "all" || i.user === (s.filter === "user"));
    // The gallery follows the tiles (newest first); a picture in chat follows reading order.
    rows.reverse();
    const fragment = document.createDocumentFragment();
    const today = new Date(), yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    const locale = currentLocale === "zh-CN" ? "zh-CN" : "en";
    const clock = new Intl.DateTimeFormat(locale, { hour: "2-digit", minute: "2-digit" });
    let day, group;
    for (const row of rows) {
      const date = new Date(row.timestamp);
      if (date.toDateString() !== day) {
        day = date.toDateString();
        const title = day === today.toDateString() ? t("today") : day === yesterday.toDateString() ? t("yesterday") : date.toLocaleDateString(locale);
        group = element("div", prompts ? "directory-prompts" : "directory-grid");
        fragment.append(element("div", "directory-day", title), group);
      }
      const button = element("button", prompts ? "directory-message" : "directory-photo");
      if (prompts) {
        const at = query ? row.text.toLowerCase().indexOf(query) : 0;
        const start = Math.max(0, at - 30);
        const text = row.text.slice(start, start + 240);
        if (text) button.append(element("span", "directory-excerpt", (start ? "…" : "") + text));
        const meta = element("span", "directory-meta");
        for (const item of row.items.slice(0, 3)) {
          const img = this.thumbnail(item);
          img.onclick = event => { event.stopPropagation(); this.show(tab, s.images, item); };
          meta.append(img);
        }
        if (row.items.length > 3) meta.append(`+${row.items.length - 3}`);
        meta.append(element("time", "", clock.format(date)));
        button.append(meta);
        button.onclick = () => this.locate(tab, row.at);
      } else {
        button.append(this.thumbnail(row));
        button.onclick = () => this.show(tab, rows, row);
      }
      group.append(button);
    }
    if (!rows.length) fragment.append(element("div", "directory-note", t(!prompts ? "ws_no_images" : query ? "ws_not_found" : "ws_none")));
    const top = list.scrollTop;
    list.replaceChildren(fragment);
    list.scrollTop = reset ? 0 : top;
  }
}
