import { openModal } from "../utils.js";
import { t } from "../i18n.js";

let nextId = 0;

/** Keep the select as the live label and source of truth. A real button covers it so a tap
 * never starts an Android/iOS native picker before the click reaches the page. */
export function attachSelectSheet(select, { title, search, refresh } = {}) {
  if (!window.matchMedia("(hover: none) and (pointer: coarse)").matches) return false;
  if (!select.id) select.id = `sheet-source-${++nextId}`;
  const wrap = document.createElement("div");
  wrap.className = "select-wrap touch-select";
  const trigger = document.createElement("button");
  trigger.type = "button";
  trigger.setAttribute("aria-haspopup", "dialog");
  trigger.setAttribute("aria-describedby", select.id);
  if (title) trigger.setAttribute("aria-label", title);
  else trigger.dataset.i18nAttr = select.dataset.i18nAttr.replace("title:", "aria-label:");
  // A label wrapping a form select must activate the button, not the underlying native picker.
  if (select.labels.length) {
    trigger.id = `${select.id}-trigger`;
    for (const label of Array.from(select.labels)) label.htmlFor = trigger.id;
  }
  // Enter on this button is not a confirmation of the enclosing form.
  trigger.addEventListener("keydown", e => { if (e.key === "Enter") e.stopPropagation(); });
  select.tabIndex = -1;
  select.setAttribute("aria-hidden", "true");
  select.before(wrap);
  wrap.append(select, trigger);
  trigger.addEventListener("click", () => {
    if (select.disabled || select.hidden) return;
    refresh?.();
    showChoices(select, trigger, title || select.title, search);
  });
  return true;
}

function showChoices(select, trigger, title, search) {
  const { modal, backdrop, close } = openModal({
    title,
    width: "min(100%, 560px)",
    hideFooter: true,
    bodyHtml: `${search ? '<input class="modal-input" type="search" autocomplete="off" spellcheck="false">' : ''}
      <div class="choice-list"></div>`,
    onCancel: finish,
  });
  backdrop.classList.add("choice-sheet");
  modal.setAttribute("role", "dialog");
  modal.setAttribute("aria-modal", "true");
  modal.setAttribute("aria-label", title);
  const dismiss = modal.querySelector(".modal-close");
  dismiss.setAttribute("aria-label", t("close"));
  dismiss.setAttribute("role", "button");
  dismiss.tabIndex = 0;
  dismiss.addEventListener("keydown", e => {
    if (e.key === "Enter" || e.key === " ") { e.preventDefault(); dismiss.click(); }
  });
  const input = modal.querySelector("input");
  const list = modal.querySelector(".choice-list");
  const observer = new MutationObserver(draw);
  // Opening a provider or model can refresh the Agent catalogue while the sheet is open.
  observer.observe(select, { childList: true, attributes: true, attributeFilter: ["disabled", "hidden"] });
  function finish() {
    observer.disconnect();
    close();
    trigger.focus({ preventScroll: true });
  }
  function draw() {
    if (select.disabled || select.hidden) { finish(); return; }
    const query = input?.value.trim().toLowerCase() || "";
    // Keep Search still as the results shrink. CSS still caps this to the visible viewport.
    if (!query) modal.style.height = "";
    else if (!modal.style.height) modal.style.height = `${modal.offsetHeight}px`;
    const rows = document.createDocumentFragment();
    let current = null;
    for (const option of select.options) {
      if (option.hidden || !option.label.toLowerCase().includes(query)) continue;
      const row = document.createElement("button");
      row.type = "button";
      row.className = "dropdown-item";
      row.textContent = option.label;
      row.disabled = option.disabled;
      row.setAttribute("aria-pressed", String(option.selected));
      if (option.selected) { row.classList.add("selected"); current = row; }
      row.addEventListener("click", () => {
        if (select.disabled || option.disabled || option.parentElement !== select) return;
        const changed = !option.selected;
        select.selectedIndex = option.index;
        finish();
        if (changed) select.dispatchEvent(new Event("change", { bubbles: true }));
      });
      rows.append(row);
    }
    if (!rows.childElementCount) {
      const empty = document.createElement("div");
      empty.className = "choice-empty";
      empty.textContent = t("choice_empty");
      rows.append(empty);
    }
    list.replaceChildren(rows);
    list.scrollTop = current && !query ? current.offsetTop - (list.clientHeight - current.offsetHeight) / 2 : 0;
  }
  if (input) {
    input.placeholder = t(search);
    input.setAttribute("aria-label", input.placeholder);
    input.addEventListener("input", draw);
    input.addEventListener("keydown", e => {
      if (e.key !== "Enter" || e.isComposing || e.keyCode === 229) return;
      e.preventDefault();
      if (input.value.trim()) list.querySelector("button:enabled")?.click();
    });
  }
  draw();
  // Don't bring the software keyboard up until the user taps Search.
  (list.querySelector(".selected:enabled") || dismiss).focus({ preventScroll: true });
}
