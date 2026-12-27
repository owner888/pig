import { escapeHtml, openModal } from "../utils.js";
import { t } from "../i18n.js";

// Keep linear stretches aligned. Indent only where paths actually split, not once per turn.
export function branchRows({ rows, leafId }) {
  const children = new Map();
  for (const row of rows) {
    if (!children.has(row.parentId)) children.set(row.parentId, []);
    children.get(row.parentId).push(row);
  }
  const result = [];
  const stack = [{ id: null, depth: 0 }];
  while (stack.length) {
    const row = stack.pop();
    if (row.id !== null) result.push({ ...row, current: row.id === leafId });
    const siblings = children.get(row.id) || [];
    const depth = row.depth + (siblings.length > 1 ? 1 : 0);
    for (let i = siblings.length - 1; i >= 0; --i) stack.push({ ...siblings[i], depth });
  }
  return result;
}

export function pickBranch(command, outline) {
  const tree = command === "tree";
  const rows = tree ? branchRows(outline) : outline.rows.filter(row => row.role === "user").reverse();
  if (!rows.length) throw new Error(t("branch_empty"));
  const search = escapeHtml(t("branch_search"));
  return new Promise(resolve => {
    const { modal, close } = openModal({
      title: `/${command}`, hideFooter: true, width: "min(760px, 94vw)",
      bodyHtml: `<input type="search" class="modal-input" placeholder="${search}" aria-label="${search}">
        ${tree ? `<label><input type="checkbox"> ${escapeHtml(t("branch_summarize"))}</label>` : ""}
        <div class="choice-list"></div>`,
      onCancel: () => resolve(null),
    });
    const input = modal.querySelector("input");
    const list = modal.querySelector(".choice-list");
    const roles = { user: t("ws_user"), assistant: t("ws_assistant"), compaction: t("compacted_done"), summary: t("branch_summary_done") };
    const draw = () => {
      const query = input.value.trim().toLowerCase();
      const fragment = document.createDocumentFragment();
      for (const row of rows) {
        const text = [row.label, tree && roles[row.role], row.text].filter(Boolean).join(" · ") || row.id;
        if (!text.toLowerCase().includes(query)) continue;
        const button = document.createElement("button");
        button.type = "button";
        button.className = "dropdown-item" + (row.current ? " selected" : "");
        button.textContent = (row.depth ? "　".repeat(Math.min(row.depth - 1, 6)) + "↳ " : "") + text;
        button.onclick = () => {
          const summarize = tree && modal.querySelector('input[type="checkbox"]').checked;
          close();
          resolve(tree ? { type: "navigate_tree", targetId: row.id, summarize } : { type: "fork", entryId: row.id });
        };
        fragment.append(button);
      }
      list.replaceChildren(fragment);
      if (!list.childElementCount) list.textContent = t("choice_empty");
    };
    input.oninput = draw;
    draw();
    list.querySelector(".selected")?.scrollIntoView({ block: "nearest" });
  });
}

// Memory stays out of the conversation. Ask for one preview at a time and let the
// child resolve the scope, own the editor/confirmation and recheck the file on save.
export function showMemory(tab, state) {
  const { modal } = openModal({ title: "/memory", hideFooter: true, width: "min(680px, 94vw)" });
  const body = modal.querySelector(".modal-body");
  const labels = {
    memory: t("mem_enabled"), autoRecall: t("mem_recall"), autoExtract: t("mem_extract"), autoDream: t("mem_auto_dream"),
    global: t("mem_global"), project: t("mem_project"),
  };
  let pending = false;
  const request = async (args, apply = draw) => {
    if (pending) return;
    pending = true;
    body.inert = true;
    try {
      const result = await tab.rpc({ type: "memory", ...args }, 0);
      if (modal.isConnected) apply(result);
    } catch (error) {
      draw(state);
      body.prepend(document.createTextNode(error.message));
    } finally {
      body.inert = false;
      pending = false;
    }
  };
  const button = (label, action, style = "modal-btn") => {
    const element = document.createElement("button");
    element.type = "button";
    element.textContent = label;
    element.className = style;
    element.onclick = action;
    return element;
  };
  const heading = title => {
    const el = document.createElement("div");
    el.className = "modal-section";
    el.textContent = title;
    body.append(el);
  };
  const preview = (scope, name) => {
    const file = { scope, name };
    request({ action: name ? "preview" : "check", ...file }, result => {
      body.replaceChildren(button(t("mem_back"), () => draw(state)));
      heading(`${labels[scope]} · ${name || t("mem_check")}`);
      const pre = document.createElement("pre");
      pre.className = "hook-message";
      pre.textContent = name ? result.text : result.issues.join("\n") || t("mem_index_ok");
      body.append(pre);
      if (!name) return;
      if (result.truncated) body.append(document.createTextNode(t("mem_truncated")));
      else body.append(button(t("mem_edit"), () => request({ action: "edit", ...file })));
      if (name !== "MEMORY.md") body.append(button(t("mem_delete"), () => request({ action: "delete", ...file }), "modal-btn danger"));
    });
  };
  function draw(data) {
    state = data;
    body.replaceChildren();
    for (const [setting, enabled] of Object.entries(data.settings)) {
      const label = document.createElement("label");
      const box = document.createElement("input");
      box.type = "checkbox";
      box.checked = enabled;
      box.onchange = () => request({ action: "set", setting, enabled: box.checked });
      label.append(box, ` ${labels[setting]}`);
      body.append(label, document.createElement("br"));
    }
    if (!data.settings.memory) return;
    heading(t("mem_activity"));
    body.append(`${t("mem_last")}: ${data.lastDream ? new Date(data.lastDream * 1000).toLocaleString() : "—"}`);
    for (const line of [...data.tasks, ...data.results]) body.append(document.createElement("br"), line);
    body.append(document.createElement("br"), button(t("mem_refresh"), () => request({})));
    if (data.tasks.length) body.append(button(t("mem_cancel"), () => request({ action: "cancel" })));
    for (const [scope, names] of Object.entries(data.files)) {
      heading(labels[scope]);
      body.append(button(t("mem_check"), () => preview(scope)));
      const list = document.createElement("div");
      list.className = "choice-list";
      for (const name of names) list.append(button(name, () => preview(scope, name), "dropdown-item"));
      body.append(list);
    }
  }
  draw(state);
}
