import { fileUrl } from "../files.js";
import { t } from "../i18n.js";
import { attachSelectSheet } from "./SelectSheet.js";

const PROGRESS = "pig-video-progress";
const RATES = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];

// Private and unsaved conversations keep positions only on their tab, like prompt history.
function positions(tab) {
  const session = tab?.sessionFile && !tab.incognito && (tab.state?.sessionId || tab.sessionFile);
  const memory = tab ? (tab.videoPositions ??= new Map()) : new Map();
  const key = path => JSON.stringify([session, path]);
  function read() {
    if (!session || tab.videoStorageBlocked) return memory;
    try {
      return new Map(JSON.parse(localStorage.getItem(PROGRESS) || "[]"));
    } catch (error) {
      // Storage may be blocked by the browser. Playback must still work in memory.
      if (!(error instanceof DOMException || error instanceof SyntaxError || error instanceof TypeError)) throw error;
      tab.videoStorageBlocked = true;
      return memory;
    }
  }
  return {
    get: path => read().get(key(path)),
    save(path, video) {
      if (!Number.isFinite(video.duration) || video.error) return;
      const entries = read(), id = key(path);
      entries.delete(id);
      if (!video.ended && video.currentTime > 0 && video.currentTime < video.duration) {
        entries.set(id, { time: video.currentTime, duration: video.duration });
      }
      if (entries.size > 64) entries.delete(entries.keys().next().value);
      if (!session || entries === memory) return;
      try {
        localStorage.setItem(PROGRESS, JSON.stringify([...entries]));
      } catch (error) {
        if (!(error instanceof DOMException)) throw error;
        tab.videoStorageBlocked = true;
        for (const [id, entry] of entries) memory.set(id, entry);
      }
    },
  };
}

/** Keep the native controls, with a second row that stays available in the expanded viewer. */
export function mountVideo(modal, item, tab, playlist, signal) {
  const body = modal.querySelector(".modal-body");
  body.classList.add("video-viewer");
  body.innerHTML = `
    <div class="video-stage">
      <video class="file-viewer-frame" controls playsinline></video>
      <div class="file-viewer-none" role="status" hidden></div>
    </div>
    <div class="video-toolbar">
      <button type="button" class="file-viewer-action video-prev">⏮︎</button>
      <button type="button" class="file-viewer-action video-back">−10</button>
      <select class="select-pill"></select>
      <button type="button" class="file-viewer-action video-forward">+10</button>
      <button type="button" class="file-viewer-action video-next">⏭︎</button>
    </div>`;
  const player = body.querySelector("video"), speed = body.querySelector("select");
  const status = body.querySelector(".file-viewer-none");
  const download = modal.querySelector("a[download]");
  const progress = positions(tab);
  let list = [item], index = 0;
  function control(cls, label, action) {
    const button = body.querySelector(cls);
    button.title = t(label);
    button.setAttribute("aria-label", button.title);
    button.onclick = action;
    return button;
  }
  const prev = control(".video-prev", "video_previous", () => play(index - 1));
  const next = control(".video-next", "video_next", () => play(index + 1));
  control(".video-back", "video_rewind", () => seek(-10));
  control(".video-forward", "video_forward", () => seek(10));
  speed.title = t("video_speed");
  speed.setAttribute("aria-label", speed.title);
  for (const rate of RATES) speed.add(new Option(`${rate}×`, String(rate), rate === 1, rate === 1));
  attachSelectSheet(speed, { title: speed.title });
  speed.onchange = () => { player.defaultPlaybackRate = player.playbackRate = Number(speed.value); };
  player.onratechange = () => {
    if (RATES.includes(player.playbackRate)) speed.value = String(player.playbackRate);
  };

  function seek(delta) {
    if (Number.isFinite(player.duration)) player.currentTime = Math.max(0, Math.min(player.duration, player.currentTime + delta));
  }
  function side(point) {
    const rect = player.getBoundingClientRect();
    if (point.clientY > rect.top + rect.height * 0.8) return 0; // Native control strip.
    return point.clientX < rect.left + rect.width / 2 ? -10 : 10;
  }
  // Mobile browsers need not synthesize dblclick. Cancel the second touchend so a
  // browser with its own double-tap seek doesn't add another ten seconds.
  let start, tap;
  player.addEventListener("touchstart", e => {
    start = e.touches.length === 1 ? e.touches[0] : null;
  }, { passive: true });
  player.addEventListener("touchend", e => {
    const point = e.changedTouches[0];
    const delta = side(point);
    if (!start || Math.hypot(point.clientX - start.clientX, point.clientY - start.clientY) > 8 || !delta) {
      tap = null;
    } else if (tap && e.timeStamp - tap.time < 320 && tap.delta === delta) {
      e.preventDefault();
      seek(tap.delta);
      tap = null;
    } else tap = { time: e.timeStamp, delta };
  }, { passive: false });
  player.ondblclick = e => {
    const delta = side(e);
    if (!delta) return;
    e.preventDefault();
    seek(delta);
  };

  const save = () => progress.save(list[index].path, player);
  player.onpause = player.onended = save;
  document.addEventListener("visibilitychange", () => { if (document.hidden) save(); }, { signal });
  window.addEventListener("pagehide", save, { signal });
  signal.addEventListener("abort", () => {
    save();
    player.onpause = player.onended = null;
    player.pause();
    player.removeAttribute("src");
    player.load();
  });
  player.onloadedmetadata = () => {
    const saved = progress.get(list[index].path);
    if (saved?.duration === player.duration) player.currentTime = saved.time;
  };
  function navigation() {
    prev.disabled = index === 0;
    next.disabled = index === list.length - 1;
  }
  function failed() {
    player.hidden = true;
    status.textContent = t("file_video_failed");
    status.hidden = false;
  }
  player.addEventListener("error", failed, { signal });
  function play(i) {
    if (!list[i]) return;
    if (player.hasAttribute("src")) save();
    index = i;
    tap = start = null;
    const { name, path } = list[index];
    navigation();
    modal.querySelector(".modal-header > span").textContent = name;
    download.download = name;
    const url = fileUrl(path);
    download.href = url;
    player.setAttribute("aria-label", name);
    status.hidden = true;
    player.hidden = false;
    // Play during the tap, not after a fetch. Keep native controls if policy blocks it.
    player.src = url;
    player.play().catch(error => {
      if (!signal.aborted && index === i && error.name !== "NotAllowedError" && error.name !== "AbortError") failed();
    });
  }
  play(0);
  // Chat may still be indexing older messages. Never delay playback for the index.
  if (playlist) Promise.resolve(playlist).then(rows => {
    if (signal.aborted || !rows) return;
    const at = rows.findLastIndex(row => row.path === item.path && (row.at === item.at || !Number.isFinite(item.at)));
    list = at < 0 ? [...rows, item] : rows;
    index = at < 0 ? rows.length : at;
    navigation();
  });
}
