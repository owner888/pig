import { fileUrl } from "../files.js";

function duration(seconds) {
  const total = Math.floor(seconds);
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor(total / 60) % 60;
  const pad = n => String(n).padStart(2, "0");
  return `${hours ? `${hours}:${pad(minutes)}` : minutes}:${pad(total % 60)}`;
}

/** Decode one frame without playing or keeping a media element for every tile. */
async function firstFrame(url, signal) {
  const video = document.createElement("video");
  video.muted = true;
  video.playsInline = true;
  video.preload = "metadata";
  try {
    await new Promise(resolve => {
      signal.addEventListener("abort", resolve, { once: true });
      video.onerror = video.onseeked = resolve;
      video.onloadeddata = () => { if (!video.seeking) resolve(); };
      // A metadata preload alone need not decode a frame on mobile Safari.
      video.onloadedmetadata = () => { video.currentTime = 0; };
      video.src = url;
    });
    if (signal.aborted || video.error || !video.videoWidth || !video.videoHeight) return null;
    const canvas = document.createElement("canvas");
    canvas.width = 360;
    canvas.height = 270;
    const ctx = canvas.getContext("2d");
    if (!ctx) return null;
    const scale = Math.max(canvas.width / video.videoWidth, canvas.height / video.videoHeight);
    const w = video.videoWidth * scale, h = video.videoHeight * scale;
    ctx.drawImage(video, (canvas.width - w) / 2, (canvas.height - h) / 2, w, h);
    return { src: canvas.toDataURL("image/jpeg", 0.8), time: Number.isFinite(video.duration) ? duration(video.duration) : "" };
  } finally {
    video.removeAttribute("src");
    video.load();
  }
}

/** One decoder for the visible grid. Keep only small covers in page memory, never private files on disk. */
export class VideoCovers {
  cache = new Map();
  pending = new Set();
  active = null;

  visible(tile, inView) {
    if (inView) {
      tile.classList.add("media-skeleton");
      this.pending.add(tile);
      this.drawNext();
    } else {
      this.pending.delete(tile);
      if (this.active?.tile === tile) this.active.controller.abort();
    }
  }

  clear() {
    this.pending.clear();
    this.active?.controller.abort();
  }

  async drawNext() {
    if (this.active || !this.pending.size) return;
    const [tile] = this.pending;
    this.pending.delete(tile);
    const controller = new AbortController();
    this.active = { tile, controller };
    const timer = setTimeout(() => controller.abort(), 10000);
    try {
      const cover = await this.read(fileUrl(tile.dataset.video), controller.signal);
      if (!cover || !tile.isConnected || controller.signal.aborted) return;
      const img = document.createElement("img");
      img.alt = "";
      img.src = cover.src;
      tile.prepend(img);
      if (cover.time) {
        const time = document.createElement("span");
        time.className = "directory-duration";
        time.textContent = cover.time;
        tile.append(time);
      }
      delete tile.dataset.video;
    } finally {
      clearTimeout(timer);
      if (!this.pending.has(tile)) tile.classList.remove("media-skeleton");
      this.active = null;
      this.drawNext();
    }
  }

  async read(url, signal) {
    // Remote accounts stream the whole file. Never start that transfer just to show a poster.
    let head;
    try {
      head = await fetch(url, { method: "HEAD", signal });
    } catch (error) {
      if (signal.aborted || error instanceof TypeError) return null;
      throw error;
    }
    if (!head.ok || signal.aborted || head.headers.get("Accept-Ranges") !== "bytes") return null;
    const tag = head.headers.get("ETag");
    if (tag && this.cache.get(url)?.tag === tag) return this.cache.get(url);
    const cover = await firstFrame(url, signal);
    if (cover && tag) {
      this.cache.set(url, { tag, ...cover });
      if (this.cache.size > 64) this.cache.delete(this.cache.keys().next().value);
    }
    return cover;
  }
}
