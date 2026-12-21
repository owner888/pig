/**
 * General purpose utilities for pig web UI.
 */

/**
 * Focus `el` only where doing so will not open an on-screen keyboard over a small screen.
 *
 * On desktop, opening a conversation, the folder picker, the session list, a terminal drawer or
 * the login page puts the cursor in its field so typing starts at once; on a phone or touch
 * screen (`(hover: none) and (pointer: coarse)` or `max-width: 768px`) that brings up the
 * virtual keyboard over half the view before anything is read, so focus waits for a tap on the
 * field itself.
 */
export function autoFocus(el) {
  if (!el || typeof window === "undefined") return;
  if (window.matchMedia?.("(hover: none) and (pointer: coarse), (max-width: 768px)").matches) return;
  el.focus();
}

/**
 * Put `text` on the clipboard. Resolves when it is there, rejects with the reason when it is not.
 *
 * `navigator.clipboard` exists only in a secure context — https or localhost. The page opened from
 * another machine (a phone on the LAN, a Tailscale address) is plain http, so there it is
 * `undefined` and calling it throws; the selection-and-`copy` command is how a page copies there.
 */
export function copyText(text) {
  if (typeof window !== "undefined" && window.isSecureContext && navigator.clipboard?.writeText) {
    return navigator.clipboard.writeText(text);
  }

  return new Promise((resolve, reject) => {
    const area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.top = "-1000px";
    area.style.opacity = "0";
    const focused = document.activeElement;
    document.body.appendChild(area);
    area.select();
    area.setSelectionRange(0, text.length); // iOS Safari ignores select() on its own
    let copied = false;
    try {
      copied = document.execCommand("copy");
    } finally {
      document.body.removeChild(area);
      if (focused instanceof HTMLElement) focused.focus();
    }
    copied ? resolve() : reject(new Error("The browser refused to copy."));
  });
}

/**
 * Every `/api/…` call goes through here. A 401 means the browser's session is gone — logged out
 * elsewhere, a new password, thirty days — while the page lived on over its WebSocket; the login
 * page is the answer, not an alert saying "Not logged in." that leaves the page where it is. The
 * returned promise never settles after the redirect, so nothing draws on the 401's body.
 */
export async function apiFetch(url, init) {
  const res = await fetch(url, init);
  if (res.status === 401) {
    location.replace("/login");
    await new Promise(() => {});
  }
  return res;
}

export function escapeHtml(str) {
  if (str === null || str === undefined) return "";
  return String(str)
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#039;");
}

export function cleanSessionTitle(raw) {
  if (!raw) return "";
  const cleaned = String(raw).replace(/\s*•\s*⚡.*$/u, "").trim();
  if (cleaned.startsWith("⚡")) return "";
  return cleaned;
}

export function formatSessionFilename(name, fallback = "(in-memory)") {
  if (!name) return fallback;
  const raw = name.split("/").pop();
  if (raw.length <= 26) return raw;
  const dot = raw.lastIndexOf(".");
  const ext = dot !== -1 ? raw.slice(dot) : "";
  const base = dot !== -1 ? raw.slice(0, dot) : raw;
  const head = base.slice(0, 16);
  const tail = base.slice(-4);
  return `${head}…${tail}${ext}`;
}

/** The open modals, the top one last: only it answers Escape and Enter. */
const modalStack = [];

/**
 * A dialog of the page's own making joins the stack too (an extension's question, drawn by
 * `app.js`), so a modal under it leaves the keys to it.
 */
export function enterModalLayer(el) {
  modalStack.push(el);
}

export function isTopModal(el) {
  return modalStack[modalStack.length - 1] === el;
}

export function leaveModalLayer(el) {
  const at = modalStack.indexOf(el);
  if (at !== -1) modalStack.splice(at, 1);
}

/**
 * Unified, reusable Modal Dialog system matching the Accounts popup design.
 * Perfect for mobile touch, centering, keyboard Esc/Enter and backdrop closing.
 */
export function openModal({
  title = "",
  bodyHtml = "",
  confirmText = "OK",
  cancelText = "Cancel",
  isDanger = false,
  hideFooter = false,
  headerExtraHtml = "",
  width = "460px",
  onOpen = (modalEl, closeFn) => {},
  onConfirm = async (modalEl, closeFn) => true,
  onCancel = () => {},
}) {
  const backdrop = document.createElement("div");
  backdrop.className = "modal-backdrop";

  const modal = document.createElement("div");
  modal.className = "modal";
  modal.tabIndex = -1;
  if (width) modal.style.width = width;

  modal.innerHTML = `
    <div class="modal-header">
      <span>${escapeHtml(title)}</span>
      <div style="display:flex; align-items:center; gap:10px;">
        ${headerExtraHtml}
        <span class="modal-close">×</span>
      </div>
    </div>
    <div class="modal-body">${bodyHtml}</div>
    ${hideFooter ? "" : `
      <div class="modal-footer">
        <button class="modal-btn modal-cancel-btn">${escapeHtml(cancelText)}</button>
        <button class="modal-btn ${isDanger ? "danger" : "primary"} modal-confirm-btn">${escapeHtml(confirmText)}</button>
      </div>
    `}
  `;

  backdrop.appendChild(modal);
  document.body.appendChild(backdrop);

  let closed = false;
  const close = () => {
    if (closed) return;
    closed = true;
    window.removeEventListener("keydown", onKeyDown);
    leaveModalLayer(backdrop);
    backdrop.remove();
  };

  const cancel = () => {
    onCancel();
    close();
  };

  const confirm = async () => {
    const confirmBtn = modal.querySelector(".modal-confirm-btn");
    if (confirmBtn.disabled) return;
    confirmBtn.disabled = true;
    confirmBtn.style.opacity = "0.7";
    try {
      const ok = await onConfirm(modal, close);
      if (ok !== false) {
        close();
      }
    } finally {
      if (!closed) {
        confirmBtn.disabled = false;
        confirmBtn.style.opacity = "";
      }
    }
  };

  const onKeyDown = (e) => {
    // A modal opened over this one — a confirmation over a panel — takes the keys first, and a key
    // pressed inside another dialog is that dialog's even once it has closed itself.
    if (!isTopModal(backdrop) || e.defaultPrevented || e.repeat || e.isComposing || e.keyCode === 229) return;
    const target = e.target instanceof Element ? e.target : null;
    if (target?.closest(".modal-backdrop") && !backdrop.contains(target)) return;
    if (e.key === "Escape") {
      e.preventDefault();
      cancel();
    } else if (e.key === "Enter" && !hideFooter && !e.shiftKey && !e.altKey && !e.ctrlKey && !e.metaKey) {
      // Enter on a button (including Cancel) activates that button, not the dialog's default.
      if (target?.closest("button, a[href], select, textarea, summary, [contenteditable]")) return;
      e.preventDefault();
      confirm();
    }
  };
  window.addEventListener("keydown", onKeyDown);
  enterModalLayer(backdrop);

  backdrop.addEventListener("click", (e) => {
    if (e.target === backdrop) cancel();
  });
  modal.querySelector(".modal-close").addEventListener("click", cancel);
  if (!hideFooter) {
    modal.querySelector(".modal-cancel-btn").addEventListener("click", cancel);
    modal.querySelector(".modal-confirm-btn").addEventListener("click", confirm);
  }

  onOpen(modal, close);
  if (!closed && !modal.contains(document.activeElement)) modal.focus({ preventScroll: true });

  return { modal, backdrop, close };
}
