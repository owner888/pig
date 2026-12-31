import { fileLineCount, fileUrl, humanSize, isTextPreview, TEXT_PREVIEW_LIMIT } from "../files.js";
import { t } from "../i18n.js";
import { apiFetch, escapeHtml, openModal } from "../utils.js";
import { openImageLightbox } from "./ImageLightbox.js";
import { mountVideo } from "./VideoPlayer.js";

export function openFileViewer(item, tab, playlist) {
  const { name, path, kind, file = null } = item;
  // A composer tile already has a staged path, just like the tile in a saved conversation.
  const url = fileUrl(path);
  if (kind === "image") {
    openImageLightbox(url, [{ src: url, name }]);
    return;
  }
  const html = kind === "html";
  const pdf = kind === "pdf";
  const video = kind === "video";
  const framed = html || pdf || video;
  const textual = isTextPreview(kind);
  const escapedUrl = escapeHtml(url);
  const controller = new AbortController();
  const fullLabel = escapeHtml(t("file_fullscreen"));

  openModal({
    title: name,
    width: null,
    hideFooter: true,
    headerExtraHtml: `
      ${pdf ? `<a class="file-viewer-action" href="${escapedUrl}" target="_blank" rel="noopener noreferrer"
        aria-label="${escapeHtml(t("file_open_pdf"))}" title="${escapeHtml(t("file_open_pdf"))}">↗</a>` : ""}
      <a class="file-viewer-action" href="${escapedUrl}" download="${escapeHtml(name)}"
        aria-label="${escapeHtml(t("file_download"))}" title="${escapeHtml(t("file_download"))}">↓</a>
      <button type="button" class="file-viewer-action file-viewer-fullscreen" aria-pressed="false"
        aria-label="${fullLabel}" title="${fullLabel}">⛶</button>`,
    // HTML uses two sandbox boundaries. A sandbox attribute on the PDF frame would disable
    // Chromium's native PDF viewer; that frame uses the endpoint's own MIME and CSP headers.
    bodyHtml: video
      ? ""
      : framed
        ? `<iframe class="file-viewer-frame" title="${escapeHtml(name)}" src="${escapedUrl}"${html ? ' sandbox=""' : ""}></iframe>`
        : `<div class="file-viewer-none" role="status">${escapeHtml(t(textual ? "loading" : "file_no_preview"))}</div>`,
    onOpen(modal) {
      modal.classList.add("file-viewer");
      modal.classList.toggle("file-viewer-framed", framed);
      const fullscreen = modal.querySelector(".file-viewer-fullscreen");
      fullscreen.addEventListener("click", () => {
        const expanded = modal.parentElement.classList.toggle("file-viewer-expanded");
        fullscreen.setAttribute("aria-pressed", String(expanded));
        fullscreen.title = t(expanded ? "file_exit_fullscreen" : "file_fullscreen");
      });
      if (video) mountVideo(modal, item, tab, playlist, controller.signal);
      if (textual) showText(modal, url, file, controller.signal);
    },
    onCancel: () => controller.abort(),
  });
}

async function showText(modal, url, file, signal) {
  const status = modal.querySelector(".file-viewer-none");
  try {
    const blob = file || await readTextFile(url, signal);
    if (!blob || blob.size > TEXT_PREVIEW_LIMIT) {
      status.textContent = t("file_preview_too_large");
      return;
    }
    const content = await blob.text();
    if (signal.aborted) return;
    const meta = document.createElement("div");
    meta.className = "file-viewer-meta";
    meta.textContent = `${humanSize(blob.size)} · ${t("file_lines", { n: fileLineCount(content) })}`;
    const pre = document.createElement("pre");
    pre.className = "file-viewer-pre";
    pre.textContent = content;
    status.replaceWith(meta, pre);
  } catch (error) {
    if (!signal.aborted) status.textContent = t("file_preview_failed", { error: error.message });
  }
}

async function readTextFile(url, signal) {
  const response = await apiFetch(url, { signal });
  if (!response.ok) throw new Error(`HTTP ${response.status}`);
  // SSH and Docker stream without a length. Stop reading at the same limit as a local file.
  const reader = response.body.getReader();
  const chunks = [];
  let size = 0;
  try {
    while (size <= TEXT_PREVIEW_LIMIT) {
      const { value, done } = await reader.read();
      if (done) return new Blob(chunks);
      size += value.byteLength;
      chunks.push(value);
    }
    await reader.cancel();
    return null;
  } finally {
    reader.releaseLock();
  }
}
