import { escapeHtml, copyText } from "./utils.js";
import { t } from "./i18n.js";
import { localFilePath, fileUrl, fileKindOf, fileLinkAttrs, fileCardsHtml } from "./files.js";

/** The files the text being rendered links to, for its cards (`renderMarkdown()`); null outside it. */
let linkedFiles = null;

/** The images it already shows in the text (`![alt](path)`), which get no card. */
let shownImages = null;

/**
 * `![alt](target)`: a picture of a file on the server's disk, in the text, opening in the lightbox
 * (`app.js`); a link for a web address, which the page does not load unasked — a remote image
 * would tell its server who is reading — and the alt text for anything else. A local file that is
 * not an image is its link, as `[alt](target)` is.
 */
function imageHtml(alt, url) {
  const u = url.trim();
  const path = localFilePath(unescapeHtml(u));
  if (path !== null) {
    const name = path.split("/").pop();
    const { kind } = fileKindOf(name);
    const attrs = `class="file-link" ${fileLinkAttrs(path, kind)}`;
    if (kind !== "image") {
      linkedFiles?.push(path);
      return `<a ${attrs}>${alt || escapeHtml(name)}</a>`;
    }
    shownImages?.add(path);
    return `<a ${attrs}><img class="msg-image-inline" src="${escapeHtml(fileUrl(path))}" alt="${alt || escapeHtml(name)}" loading="lazy"></a>`;
  }
  if (/^https?:/i.test(u)) return `<a href="${u}" target="_blank" rel="noopener noreferrer">${alt || u}</a>`;
  return alt;
}

/** `escapeHtml()` undone, for a link's target taken out of escaped text. */
function unescapeHtml(str) {
  return str.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&amp;/g, "&");
}

/** Check if a line is a Markdown table separator (e.g. |:---|:---:|---:| or --- | ---) */
function isTableSeparator(line) {
  return /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/.test(line);
}

/**
 * Render inline Markdown elements: code, bold, italic, strikethrough, safe links.
 *
 * Code spans are taken out first and put back last, so nothing inside one is read as markup —
 * `set_error_handler` stays as typed. And `_` only emphasises at a word's edge, as CommonMark
 * has it: `set_error_handler` outside code is a name, not "set", an italic "error", and "handler".
 */
function renderInline(escapedStr) {
  if (!escapedStr) return "";
  const spans = [];
  const html = String(escapedStr)
    .replace(/`([^`]+)`/g, (m, code) => `\u0000${spans.push(`<code>${code}</code>`) - 1}\u0000`)
    // Before emphasis and links: an image is not `!` and a link, and its target and alt are not markup.
    .replace(/!\[([^\]]*)\]\(([^)]+)\)/g, (m, alt, url) => `\u0000${spans.push(imageHtml(alt, url)) - 1}\u0000`)
    .replace(/\*\*([^*]+)\*\*/g, "<strong>$1</strong>")
    .replace(/(^|[^\p{L}\p{N}_])__(?=\S)([^_]+?)(?<=\S)__(?![\p{L}\p{N}_])/gu, "$1<strong>$2</strong>")
    .replace(/\*([^*]+)\*/g, "<em>$1</em>")
    .replace(/(^|[^\p{L}\p{N}_])_(?=\S)([^_]+?)(?<=\S)_(?![\p{L}\p{N}_])/gu, "$1<em>$2</em>")
    .replace(/~~([^~]+)~~/g, "<del>$1</del>")
    .replace(/\[([^\]]+)\]\(([^)]+)\)/g, (m, txt, url) => {
      const u = url.trim();
      // A file on the server's disk — a `file://` URL or an absolute path — opens through
      // `/api/file`: the browser cannot follow `file://` from a page, and an absolute path was a
      // link to this page's own server, "Not Found". It also gets a card under the answer.
      const path = localFilePath(unescapeHtml(u));
      if (path !== null) {
        linkedFiles?.push(path);
        const { kind } = fileKindOf(path.split("/").pop());
        return `<a class="file-link" ${fileLinkAttrs(path, kind)}>${txt}</a>`;
      }
      // Allow only safe protocols, forbid javascript:, data:, vbscript:
      if (/^(https?:|\/|#|mailto:)/i.test(u) && !/^(javascript:|data:|vbscript:)/i.test(u)) {
        return `<a href="${u}" target="_blank" rel="noopener noreferrer">${txt}</a>`;
      }
      return txt;
    });
  return html.replace(/\u0000(\d+)\u0000/g, (m, i) => spans[Number(i)]);
}

/** Parse lines forming a Markdown table into an HTML table with column alignment */
function parseTable(lines) {
  const parseRow = (line) => {
    let trimmed = line.trim();
    if (trimmed.startsWith("|")) trimmed = trimmed.slice(1);
    if (trimmed.endsWith("|")) trimmed = trimmed.slice(0, -1);
    return trimmed.split("|").map(c => c.trim());
  };

  const headers = parseRow(lines[0]);
  const sepLine = parseRow(lines[1]);
  const alignments = sepLine.map(col => {
    const left = col.startsWith(":");
    const right = col.endsWith(":");
    if (left && right) return "center";
    if (right) return "right";
    if (left) return "left";
    return "";
  });

  let html = '<div class="table-wrapper"><table class="markdown-table"><thead><tr>';
  headers.forEach((h, i) => {
    const align = alignments[i] ? ` style="text-align:${alignments[i]}"` : "";
    html += `<th${align}>${renderInline(h)}</th>`;
  });
  html += '</tr></thead><tbody>';

  for (let r = 2; r < lines.length; r++) {
    const row = parseRow(lines[r]);
    if (row.length === 1 && row[0] === "") continue;
    html += '<tr>';
    headers.forEach((_, i) => {
      const cell = row[i] !== undefined ? row[i] : "";
      const align = alignments[i] ? ` style="text-align:${alignments[i]}"` : "";
      html += `<td${align}>${renderInline(cell)}</td>`;
    });
    html += '</tr>';
  }
  html += '</tbody></table></div>';
  return html;
}

/** Use the same code fences, escaping and local-only rules for the gallery as for chat. */
export function markdownPictures(text) {
  if (!text.includes("](")) return [];
  const paths = new Set();
  renderMarkdown(text, paths);
  return [...paths];
}

export function renderMarkdown(rawMd, pictures = null) {
  if (!rawMd) return "";
  linkedFiles = [];
  shownImages = new Set();
  try {
    const html = renderBlocks(rawMd);
    if (pictures) {
      for (const path of shownImages) pictures.add(path);
      for (const path of linkedFiles) if (fileKindOf(path.split("/").pop()).kind === "image") pictures.add(path);
    }
    return html + fileCardsHtml(linkedFiles.filter((path) => !shownImages.has(path)));
  } finally {
    linkedFiles = null;
    shownImages = null;
  }
}

function renderBlocks(rawMd) {

  // 1. Protect fenced code blocks with placeholders
  const codeBlocks = [];
  let text = String(rawMd).replace(/```([a-zA-Z0-9_\-\+\.]*)\n([\s\S]*?)```/g, (m, lang, code) => {
    const l = lang ? lang.trim() : "code";
    const idx = codeBlocks.length;
    codeBlocks.push(
      `<div class="code-block-wrapper"><div class="code-block-header"><span class="code-lang-tag">${escapeHtml(l)}</span><button class="code-copy-btn" title="${escapeHtml(t("copy"))}">📋 ${escapeHtml(t("copy"))}</button></div><pre><code class="language-${l}">${escapeHtml(code.trim())}</code></pre></div>`
    );
    return `\n\n__CODE_BLOCK_${idx}__\n\n`;
  });

  // 2. Escape HTML special characters for the rest of the text
  text = escapeHtml(text);

  // 3. Process lines for block-level elements: Tables, Quotes, Lists, Headings, Rules
  const lines = text.split("\n");
  const out = [];
  let i = 0;

  while (i < lines.length) {
    const line = lines[i];

    // 3.1 GFM Table: current line has '|', next line is separator
    if (i + 1 < lines.length && isTableSeparator(lines[i + 1]) && line.includes("|")) {
      const tableLines = [line, lines[i + 1]];
      i += 2;
      while (i < lines.length && lines[i].trim() !== "" && lines[i].includes("|")) {
        tableLines.push(lines[i]);
        i++;
      }
      out.push(parseTable(tableLines));
      continue;
    }

    // 3.2 Blockquotes: lines starting with &gt; (escaped >)
    if (/^\s*&gt;\s?/.test(line)) {
      const quoteLines = [];
      while (i < lines.length && /^\s*&gt;\s?/.test(lines[i])) {
        quoteLines.push(lines[i].replace(/^\s*&gt;\s?/, ""));
        i++;
      }
      out.push(`<blockquote><button class="quote-copy-btn" title="${escapeHtml(t("copy"))}">📋</button><div class="quote-body">${quoteLines.map(renderInline).join("<br>")}</div></blockquote>`);
      continue;
    }

    // 3.3 Unordered lists: - / * / +
    if (/^\s*[-*+]\s+(.+)/.test(line)) {
      const listItems = [];
      while (i < lines.length && /^\s*[-*+]\s+(.+)/.test(lines[i])) {
        const itemContent = lines[i].replace(/^\s*[-*+]\s+/, "");
        listItems.push(`<li>${renderInline(itemContent)}</li>`);
        i++;
      }
      out.push(`<ul>${listItems.join("")}</ul>`);
      continue;
    }

    // 3.4 Ordered lists: 1. / 2. — a list starts at its first item's own number (CommonMark),
    // so "2." after an interrupting bullet list still reads 2, not a fresh 1.
    if (/^\s*\d+\.\s+(.+)/.test(line)) {
      const start = parseInt(line.match(/^\s*(\d+)\./)[1], 10);
      const listItems = [];
      while (i < lines.length && /^\s*\d+\.\s+(.+)/.test(lines[i])) {
        const itemContent = lines[i].replace(/^\s*\d+\.\s+/, "");
        listItems.push(`<li>${renderInline(itemContent)}</li>`);
        i++;
      }
      out.push(`<ol${start !== 1 ? ` start="${start}"` : ""}>${listItems.join("")}</ol>`);
      continue;
    }

    // 3.5 Headings: # to ######
    const headingMatch = line.match(/^(#{1,6})\s+(.+)$/);
    if (headingMatch) {
      const level = headingMatch[1].length;
      out.push(`<h${level}>${renderInline(headingMatch[2])}</h${level}>`);
      i++;
      continue;
    }

    // 3.6 Horizontal Rules: --- / *** / ___
    if (/^\s*([-*_]\s*){3,}\s*$/.test(line)) {
      out.push("<hr>");
      i++;
      continue;
    }

    out.push(line);
    i++;
  }

  // 4. Assemble consecutive non-block lines into paragraphs
  const blocks = [];
  let currentParagraph = [];

  const flushParagraph = () => {
    if (currentParagraph.length > 0) {
      const text = currentParagraph.join("<br>").trim();
      if (text) blocks.push(`<p>${text}</p>`);
      currentParagraph = [];
    }
  };

  for (const item of out) {
    if (typeof item !== "string") continue;
    if (
      item.startsWith("<div") ||
      item.startsWith("<table") ||
      item.startsWith("<ul") ||
      item.startsWith("<ol") ||
      item.startsWith("<blockquote") ||
      item.startsWith("<h") ||
      item.startsWith("<hr>") ||
      item.startsWith("__CODE_BLOCK_")
    ) {
      flushParagraph();
      blocks.push(item);
    } else if (item.trim() === "") {
      flushParagraph();
    } else {
      currentParagraph.push(renderInline(item.trim()));
    }
  }
  flushParagraph();

  // 5. Restore protected code blocks
  let finalHtml = blocks.join("\n");
  finalHtml = finalHtml.replace(/__CODE_BLOCK_(\d+)__/g, (m, idx) => codeBlocks[Number(idx)] || "");
  return finalHtml;
}

export function copyCode(btn) {
  const wrapper = btn.closest(".code-block-wrapper");
  const codeEl = wrapper?.querySelector("code");
  if (!codeEl) return;
  const text = codeEl.textContent;
  copyText(text).then(() => {
    btn.classList.add("copied");
    btn.innerText = "✓ " + t("copied");
    setTimeout(() => {
      btn.classList.remove("copied");
      btn.innerText = "📋 " + t("copy");
    }, 1500);
  }, (error) => {
    console.error("Copy failed:", error);
    btn.innerText = "✗ " + t("copy");
    setTimeout(() => { btn.innerText = "📋 " + t("copy"); }, 1500);
  });
}

export function copyQuote(btn) {
  const quoteEl = btn.closest("blockquote")?.querySelector(".quote-body");
  if (!quoteEl) return;
  const html = quoteEl.innerHTML.replace(/<br\s*\/?>/gi, "\n");
  const tmp = document.createElement("div");
  tmp.innerHTML = html;
  const text = (tmp.textContent || "").trim();
  if (!text) return;
  copyText(text).then(() => {
    btn.classList.add("copied");
    btn.innerText = "✓";
    setTimeout(() => {
      btn.classList.remove("copied");
      btn.innerText = "📋";
    }, 1500);
  }, (error) => {
    console.error("Copy failed:", error);
    btn.innerText = "✗";
    setTimeout(() => { btn.innerText = "📋"; }, 1500);
  });
}


export function renderDiff(oldText, newText) {
  const oldLines = oldText ? oldText.split("\n") : [];
  const newLines = newText ? newText.split("\n") : [];
  let html = '<div class="diff-container">';
  for (const line of oldLines) {
    html += `<div class="diff-line diff-del">- ${escapeHtml(line)}</div>`;
  }
  for (const line of newLines) {
    html += `<div class="diff-line diff-add">+ ${escapeHtml(line)}</div>`;
  }
  html += '</div>';
  return html;
}

export function renderDiffFromUnified(unified) {
  const lines = String(unified).split("\n");
  let html = '<div class="diff-container">';
  for (const line of lines) {
    if (line.startsWith("+")) {
      html += `<div class="diff-line diff-add">${escapeHtml(line)}</div>`;
    } else if (line.startsWith("-")) {
      html += `<div class="diff-line diff-del">${escapeHtml(line)}</div>`;
    } else {
      html += `<div class="diff-line diff-ctx">${escapeHtml(line)}</div>`;
    }
  }
  html += '</div>';
  return html;
}
