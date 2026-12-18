// Run in a freshly loaded pig Web page with the fake RPC agent, not a real conversation.
const { network } = await import("/assets/js/network.js");
const { openModal } = await import("/assets/js/utils.js");
const tab = network.getActiveTab();
// Dismiss any first-run page dialog in the isolated browser before exercising the card keys.
for (const backdrop of document.querySelectorAll(".modal-backdrop:not(.hook-dialog)")) {
  if (backdrop.getClientRects().length) backdrop.click();
}
const check = (value, why) => { if (!value) throw new Error(why); };
const send = network.send, isOpen = network.isOpen;
const answers = [];
const ask = (id, method = "confirm") => tab.onRpcEvent({
  type: "extension_ui_request", method, id, title: "Allow?", message: "Review", options: ["a", "b"],
});
const top = () => [...document.querySelectorAll(".hook-dialog")].at(-1);
try {
  network.send = message => {
    if (message.command?.type === "extension_ui_response") answers.push(message);
    else send.call(network, message);
  };

  ask("first");
  const first = top();
  first.click();
  first.querySelector(".hook-message").click();
  check(first.isConnected && !first.querySelector(".modal-close") && !answers.length, "no implicit dismissal");
  ask("first");
  ask("second", "select");
  check(document.querySelectorAll(".hook-dialog").length === 2 && !answers.length, "replay and concurrent questions");
  top().querySelector("[data-cancel]").click();
  check(answers[0].command.id === "second" && answers[0].command.cancelled && top() === first, "cancel only the top question");

  const yes = first.querySelector("[data-yes]");
  network.isOpen = () => false;
  yes.click();
  check(top() === first && answers.length === 1, "keep the question while offline");
  network.isOpen = isOpen;
  yes.click();
  yes.click();
  check(!top() && answers.length === 2 && answers[1].command.confirmed && answers[1].command.id === "first"
    && answers[1].tabId === tab.id, "send one reply to the right child");

  ask("third");
  const other = openModal({ title: "Ordinary dialog" });
  other.backdrop.click();
  check(!other.backdrop.isConnected && top() && answers.length === 2, "ordinary dialogs still dismiss");
  document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
  check(!top() && answers[2].command.confirmed === false && answers[2].command.id === "third", "Escape answers No");

  for (const method of ["input", "editor"]) {
    ask(method, method);
    const field = top().querySelector("input,textarea");
    field.value = "draft";
    top().click();
    check(field.isConnected && field.value === "draft", "keep the draft");
    top().querySelector("[data-ok]").click();
    check(answers.at(-1).command.value === "draft", "send the draft");
  }
  tab.onRpcEvent({ type: "tool_execution_start", toolCallId: "schedule-test", toolName: "schedule", args: { name: "demo" } });
  ask("schedule");
  const card = tab.scroller.querySelector('.sc-card[data-req="schedule"]');
  check(card && !top(), "a live schedule call has a card");
  network.isOpen = () => false;
  card.querySelector(".sc-yes").click();
  check(!card.classList.contains("answered") && answers.length === 5, "offline card still asks");
  network.isOpen = isOpen;
  ask("over-card", "input");
  document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
  check(!top() && answers.at(-1).command.id === "over-card" && !card.classList.contains("answered"), "card cannot intercept Escape");
  document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true }));
  check(answers.at(-1).command.id === "schedule" && answers.at(-1).command.confirmed === false, "decline schedule");
  tab.onRpcEvent({ type: "tool_execution_end", toolCallId: "schedule-test", result: { content: [] } });

  ask("withdrawn");
  tab.onRpcEvent({ type: "agent_settled" });
  check(!top() && answers.length === 7, "a settled turn is no longer asking");
} finally {
  network.isOpen = isOpen;
  network.send = send;
}