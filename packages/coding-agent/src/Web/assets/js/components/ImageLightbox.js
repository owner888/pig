import { t } from "../i18n.js";

let activeLightbox = null;

export function closeImageLightbox() {
  activeLightbox?.close();
}

/** src may be a lazy RPC reader in a private tab, which has no addressable session file. */
export async function loadPicture(img, src) {
  try {
    if (typeof src === "function") src = await src();
    if (img.isConnected) img.src = src;
  } catch (error) {
    img.title = error.message;
    img.dispatchEvent(new Event("error"));
  }
}

export function openImageLightbox(src, items = [{ src }], index = 0, showMessage = null) {
  if (!src || !items[index]) return;
  closeImageLightbox();
  const overlay = document.createElement("dialog");
  overlay.className = "image-lightbox-overlay";
  overlay.setAttribute("aria-label", t("image_preview"));
  overlay.innerHTML = `
    <div class="gallery-stage" dir="ltr"></div>
    <header><button type="button" class="image-lightbox-close">✕</button>
      <span aria-live="polite"></span><a download>↓</a></header>
    <button class="gallery-prev" type="button">‹</button><button class="gallery-next" type="button">›</button>
    <footer><div class="gallery-strip" dir="ltr"></div><button class="gallery-original" type="button"></button></footer>`;
  const get = selector => overlay.querySelector(selector);
  const stage = get(".gallery-stage");
  const download = get("a");
  const strip = get(".gallery-strip");
  const prev = get(".gallery-prev"), next = get(".gallery-next");
  const original = get(".gallery-original");
  const close = () => overlay.close();
  for (const [node, key] of [[download, "ws_save"], [prev, "ws_previous"], [next, "ws_next"], [get(".image-lightbox-close"), "close_esc"]]) {
    node.setAttribute("aria-label", node.title = t(key));
  }
  original.textContent = t("ws_original");
  original.onclick = () => { close(); showMessage(items[index].at); };
  get(".image-lightbox-close").onclick = close;
  prev.onclick = () => go(index - 1);
  next.onclick = () => go(index + 1);
  overlay.onkeydown = e => {
    e.stopPropagation();
    if (e.key === "ArrowLeft" || e.key === "ArrowRight") {
      e.preventDefault();
      go(index + (e.key === "ArrowLeft" ? -1 : 1));
    }
    if (e.key === "Escape") { e.preventDefault(); close(); }
  };
  let scale = 1, x = 0, y = 0, slide = 0, down = 0, taps = 0;
  const pointers = new Map();
  const slides = new Map();
  let start, pinch, tapTimer;
  overlay.onclose = () => {
    clearTimeout(tapTimer);
    overlay.remove();
    if (activeLightbox === overlay) activeLightbox = null;
  };
  document.body.append(overlay);
  activeLightbox = overlay;
  overlay.showModal();

  function updateDownload() {
    const img = slides.get(index);
    download.hidden = !(img.complete && img.naturalWidth);
    if (!download.hidden) {
      download.href = img.src;
      download.download = items[index].name || `image-${index + 1}`;
    }
  }

  // Never mount more than the current full image and its immediate neighbours.
  function go(to) {
    if (!items[to]) return;
    clearTimeout(tapTimer);
    pointers.clear();
    pinch = null;
    stage.classList.remove("dragging");
    index = to;
    scale = 1;
    x = y = slide = down = taps = 0;
    for (const [i, img] of slides) {
      if (Math.abs(i - index) > 1) { img.remove(); slides.delete(i); }
    }
    for (const i of [index, index - 1, index + 1]) {
      if (!items[i] || slides.has(i)) continue;
      const img = document.createElement("img");
      img.draggable = false;
      img.className = "image-lightbox-img";
      img.alt = t("image_preview");
      img.style.transform = `translateX(${(i - index) * 100}%)`;
      img.onload = () => { if (index === i) updateDownload(); };
      img.onerror = () => { img.alt = t("ws_unavailable"); };
      stage.append(img);
      slides.set(i, img);
      loadPicture(img, items[i].src);
    }
    updateDownload();
    get("header span").textContent = `${index + 1} / ${items.length}`;
    prev.hidden = !items[index - 1];
    next.hidden = !items[index + 1];
    original.hidden = !showMessage || items[index].at == null;
    strip.replaceChildren();
    strip.hidden = items.length === 1;
    if (!strip.hidden) {
      for (let i = Math.max(0, index - 4); i <= Math.min(items.length - 1, index + 4); ++i) {
        const button = document.createElement("button");
        button.type = "button";
        button.setAttribute("aria-current", String(i === index));
        button.onclick = () => go(i);
        const img = document.createElement("img");
        img.alt = String(i + 1);
        img.className = "media-skeleton";
        img.onload = img.onerror = () => img.classList.remove("media-skeleton");
        button.append(img);
        strip.append(button);
        loadPicture(img, items[i].thumb || items[i].src);
      }
      const current = strip.querySelector('[aria-current="true"]');
      strip.scrollLeft = current.offsetLeft - (strip.clientWidth - current.offsetWidth) / 2;
    }
    paint();
  }

  function paint() {
    for (const [i, img] of slides) {
      img.setAttribute("aria-hidden", String(index !== i));
      img.style.visibility = scale > 1 && index !== i ? "hidden" : "";
      img.style.transform = i === index
        ? `translate(${x + slide}px,${y + down}px) scale(${scale})`
        : `translateX(calc(${(i - index) * 100}% + ${slide}px))`;
    }
  }

  const clamp = (v, max) => Math.min(max, Math.max(-max, v));
  function zoom(value, cx, cy, dx = 0, dy = 0) {
    const img = slides.get(index);
    if (!img.naturalWidth) return;
    const w = stage.clientWidth, h = stage.clientHeight;
    const fit = Math.min(w / img.naturalWidth, h / img.naturalHeight);
    const z = Math.min(8, Math.max(1, value));
    x = clamp(x + dx + (cx - w / 2 - x) * (1 - z / scale), Math.max(0, (img.naturalWidth * fit * z - w) / 2));
    y = clamp(y + dy + (cy - h / 2 - y) * (1 - z / scale), Math.max(0, (img.naturalHeight * fit * z - h) / 2));
    scale = z;
    paint();
  }

  function pair() {
    const [a, b] = pointers.values();
    return { x: (a.clientX + b.clientX) / 2, y: (a.clientY + b.clientY) / 2,
      gap: Math.max(1, Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY)) };
  }
  stage.onpointerdown = e => {
    if (e.button !== 0 || pointers.size >= 2) return;
    stage.setPointerCapture(e.pointerId);
    if (taps && (e.timeStamp - taps >= 300 || Math.hypot(start.clientX - e.clientX, start.clientY - e.clientY) > 32)) taps = 0;
    pointers.set(e.pointerId, e);
    clearTimeout(tapTimer);
    stage.classList.add("dragging");
    if (pointers.size === 2) {
      pinch = pair();
      slide = down = taps = 0;
      return;
    }
    start = e;
  };
  stage.onpointermove = e => {
    const last = pointers.get(e.pointerId);
    if (!last) return;
    pointers.set(e.pointerId, e);
    if (pointers.size === 2) {
      const p = pair();
      zoom(scale * p.gap / pinch.gap, pinch.x, pinch.y, p.x - pinch.x, p.y - pinch.y);
      pinch = p;
    } else if (scale > 1) {
      zoom(scale, e.clientX, e.clientY, e.clientX - last.clientX, e.clientY - last.clientY);
    } else if (!pinch) {
      const dx = e.clientX - start.clientX, dy = e.clientY - start.clientY;
      if (Math.abs(dx) > Math.abs(dy)) {
        slide = dx * (items[index - Math.sign(dx)] ? 1 : 0.2);
        down = 0;
      } else { slide = 0; down = Math.max(0, dy); }
      paint();
    }
  };
  stage.onpointercancel = stage.onpointerup = e => {
    if (!pointers.delete(e.pointerId) || pointers.size) return;
    stage.classList.remove("dragging");
    const distance = Math.hypot(e.clientX - start.clientX, e.clientY - start.clientY);
    const tap = distance < 8 && !pinch && e.type === "pointerup";
    if (!tap) taps = 0;
    const swipe = !pinch && scale === 1 && e.type === "pointerup";
    pinch = null;
    if (tap) {
      if (taps && e.timeStamp - taps < 300) {
        taps = 0;
        zoom(scale > 1 ? 1 : 2.5, e.clientX, e.clientY);
      } else {
        taps = e.timeStamp;
        tapTimer = setTimeout(() => overlay.classList.toggle("quiet"), 300);
      }
    }
    if (swipe && down > stage.clientHeight * 0.15) return close();
    const to = index - Math.sign(slide);
    if (swipe && items[to] && (Math.abs(slide) > stage.clientWidth * 0.2 || (Math.abs(slide) > 32 && e.timeStamp - start.timeStamp < 250))) return go(to);
    slide = down = 0;
    paint();
  };
  stage.onwheel = e => {
    e.preventDefault();
    zoom(scale * Math.exp(-e.deltaY / 400), e.clientX, e.clientY);
  };
  go(index);
}

if (typeof window !== "undefined") window.openImageLightbox = openImageLightbox;
