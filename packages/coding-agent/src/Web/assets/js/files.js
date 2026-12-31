import { escapeHtml } from "./utils.js";

/**
 * Files on the server's disk, as the page shows them: the tiles of an attachment, and the links and
 * cards of a file the agent made. A file is read through `/api/file` — where the server reads it,
 * so a Docker or SSH account's paths are its own — because a browser cannot open a `file://` link
 * from a web page, and the page is often open on another machine.
 */

/** Kinds of file by extension: the tile's colour and the glyph drawn on it. */
export const FILE_KINDS = [
  ["code", "</>", ["php", "js", "mjs", "ts", "tsx", "jsx", "py", "go", "rs", "java", "kt", "swift", "c", "h", "cpp", "hpp", "m", "mm", "sh", "rb", "dart", "lua", "css", "vue", "sql"]],
  ["html", "</>", ["html", "htm"]],
  ["image", "IMG", ["png", "jpg", "jpeg", "gif", "webp", "svg", "avif", "bmp"]],
  ["pdf", "PDF", ["pdf"]],
  ["archive", "ZIP", ["zip", "tar", "gz", "tgz", "bz2", "xz", "7z", "rar", "apk", "ipa", "jar"]],
  ["audio", "♪", ["mp3", "wav", "m4a", "aac", "flac", "ogg", "opus"]],
  ["video", "▶", ["mp4", "mov", "mkv", "webm", "avi", "m4v"]],
  ["sheet", "⊞", ["xls", "xlsx", "csv", "tsv", "numbers"]],
  ["doc", "¶", ["doc", "docx", "rtf", "pages", "odt"]],
  ["text", "TXT", ["txt", "md", "log", "json", "yaml", "yml", "xml", "toml", "ini", "conf", "env"]],
];

export function fileKindOf(name) {
  const ext = (name || "").split(".").pop()?.toLowerCase() || "";
  for (const [kind, glyph, exts] of FILE_KINDS) {
    if (exts.includes(ext)) return { kind, glyph };
  }
  return { kind: "other", glyph: (ext || "file").slice(0, 4).toUpperCase() };
}

/** The lines of a message that are files the page staged (`/api/upload`), and the rest of it. */
const UPLOAD_LINE = /^\/\S.*\/(?:pig-upload-|\.pig-uploads\/)[0-9a-f]+\/[^\/\n]+$/;
export function splitUploadLines(text) {
  if (!text.includes("pig-upload")) return { files: [], text: text.trim() };
  const files = [];
  const rest = [];
  for (const line of text.split("\n")) {
    const path = line.trim();
    if (UPLOAD_LINE.test(path)) {
      const name = path.split("/").pop();
      files.push({ name, path, ...fileKindOf(name), meta: "" });
    } else {
      rest.push(line);
    }
  }
  return { files, text: rest.join("\n").trim() };
}

export function isTextPreview(kind) {
  return kind === "text" || kind === "code";
}

export function isDocumentPreview(kind) {
  return kind === "html" || kind === "pdf" || isTextPreview(kind);
}

export const TEXT_PREVIEW_LIMIT = 4 * 1024 * 1024;

export function fileLineCount(text) {
  return text === "" ? 0 : text.split("\n").length - (text.endsWith("\n") ? 1 : 0);
}

export function humanSize(bytes) {
  const units = ["B", "KB", "MB", "GB"];
  let i = 0;
  let n = bytes;
  while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
  if (i === 0) return `${n} B`;
  return `${n < 10 ? n.toFixed(1) : Math.round(n)} ${units[i]}`;
}

/** The card a file is shown as, before and after it is sent. */
export function fileTileHtml(file) {
  return `
      <div class="pending-file-tile" data-kind="${file.kind}">
        <span class="pending-file-name">${escapeHtml(file.name)}</span>
        <span class="pending-file-meta">${escapeHtml(file.meta || "")}</span>
        <span class="pending-file-glyph">${escapeHtml(file.glyph)}</span>
      </div>`;
}

/**
 * The path on the server's disk a link names — a `file://` URL, or an absolute path — or null for
 * anything else: a web address, an anchor, and the page's own `/api/…`. `url` is as written in the
 * Markdown, entities already decoded.
 */
export function localFilePath(url) {
  const u = String(url || "").trim();
  if (/^file:\/\//i.test(u)) {
    try {
      return decodeURIComponent(new URL(u).pathname) || null;
    } catch {
      return null;
    }
  }
  // An absolute path's `#L12` (a line, as the TUI's links write it) or `?…` is not in the file's name.
  if (u.startsWith("/") && !u.startsWith("//") && !u.startsWith("/api/")) return u.replace(/[?#].*$/, "") || null;
  return null;
}

/** Where the page reads a file on the server's disk. */
export function fileUrl(path) {
  return `/api/file?path=${encodeURIComponent(path)}`;
}

/** A new tab can leave a Home Screen app's login behind. Let the browser stream downloads
 * from this page's authenticated URL; only previews need a tab when opened separately. */
export function fileLinkAttrs(path, kind) {
  const action = isDocumentPreview(kind) || ["image", "audio", "video"].includes(kind)
    ? 'target="_blank" rel="noopener noreferrer"'
    : `download="${escapeHtml(path.split("/").pop())}"`;
  return `href="${escapeHtml(fileUrl(path))}" ${action} data-kind="${kind}" data-path="${escapeHtml(path)}"`;
}

/** The last segment of a path, and the two folders above it, for a card's second line. */
function placeOf(path) {
  const parts = path.split("/").filter(Boolean);
  parts.pop();
  const dir = parts.slice(-2).join("/");
  return parts.length > 2 ? `…/${dir}` : `/${dir}`;
}

/**
 * The files an answer linked to, one card each under it, as the Claude app shows a file it made:
 * a picture for an image, the attachment's tile for anything else. A card is a link to the file,
 * which the page opens in its viewer or lightbox where it has one (`app.js`), and the browser
 * otherwise.
 */
export function fileCardsHtml(paths) {
  const unique = [...new Set(paths)];
  if (unique.length === 0) return "";
  const cards = unique.map((path) => {
    const name = path.split("/").pop() || path;
    const { kind, glyph } = fileKindOf(name);
    const attrs = `class="file-card" ${fileLinkAttrs(path, kind)} title="${escapeHtml(path)}"`;
    return kind === "image"
      ? `<a ${attrs}><img class="msg-image-thumb" src="${escapeHtml(fileUrl(path))}" alt="${escapeHtml(name)}" loading="lazy"></a>`
      : `<a ${attrs}>${fileTileHtml({ name, kind, glyph, meta: placeOf(path) })}</a>`;
  });
  return `<div class="msg-files-grid file-cards">${cards.join("")}</div>`;
}
