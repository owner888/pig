/**
 * Shared physical WebSocket connection for multiplexed tabs.
 */

import { t } from "./i18n.js";

/** Reconnects that may fail before the banner says it is an error rather than a hiccup. */
const RECONNECT_TRIES_BEFORE_ERROR = 3;

export const clientId = (() => {
  try {
    let v = sessionStorage.getItem("pig-client-id");
    if (!v) {
      v = Math.random().toString(36).slice(2) + Date.now().toString(36);
      sessionStorage.setItem("pig-client-id", v);
    }
    return v;
  } catch (e) {
    return Math.random().toString(36).slice(2);
  }
})();

/** How often the page looks at the clock to tell that the computer slept. */
const CLOCK_TICK = 5000;
// The browser answers protocol pings itself. Only an application round trip tells
// the page that its writes still reach pig, even while output keeps arriving.
const PROBE_INTERVAL = 15000;

/**
 * A gap between two looks at the clock longer than this is a sleep (or a tab the browser stopped
 * running for as long). Timers do not run while the computer sleeps, so the gap is the sleep.
 */
const SLEPT_AFTER = 30000;

/** Whether two looks at the clock `CLOCK_TICK` apart were really this far apart: a sleep between. */
export function sleptBetween(before, now) {
  return now - before > SLEPT_AFTER;
}

export class SharedNetwork {
  constructor() {
    this.ws = null;
    this.reconnectTimer = null;
    this.reconnectDelay = 1000;
    this.closed = false;
    this.messageListeners = new Set();
    this.closeListeners = new Set();
    this.openListeners = new Set();

    // Callbacks provided by app.js / tabs
    this.getTabs = () => [];
    this.getActiveTab = () => null;
    this.showStatus = (msg, level) => {};
    // Whether this page has been connected at all, and how many tries since it last was: the first
    // "connecting" of a page is routine and drawn as such, a connection lost is a warning, and one
    // that keeps failing is an error — one colour for all three made the routine one look as
    // alarming as the real one, or the real one as calm as the routine.
    this.everOpened = false;
    this.failedTries = 0;
    // The `assets/` fingerprint the server sent on the first `session_bound` (`assetVersion`).
    // When a reconnected server reports another, the HTML/CSS/JS on disk changed and the page
    // reloads once so a standalone desktop/home-screen PWA without a refresh button gets them.
    this.assetVersion = null;
    // Whether this run of failures has already asked the server who is logged in.
    this.loginChecked = false;
    this.hideStatus = () => {};
    this.onReachable = () => {};

    // A Wi-Fi switch or a restored page can leave the old connection looking OPEN.
    window.addEventListener("offline", () => {
      this.dropSocket();
      this.scheduleReconnect();
    });
    window.addEventListener("online", () => this.restart());
    window.addEventListener("pageshow", event => { if (event.persisted) this.restart(); });
    document.addEventListener("visibilitychange", () => {
      if (document.visibilityState !== "visible") {
        this.probing = false;
        return;
      }
      if (this.slept || sleptBetween(this.lastTick, Date.now())) this.restart();
      else this.reconnectNow();
    });

    // After a sleep the socket may still say OPEN and be dead — the server's half dropped by its
    // own heartbeat, or a network between them gone — and nothing tells the page until it writes:
    // the developer opened his laptop on a run that never moved again. A new connection costs
    // little and its `onBound()` reloads the conversation and asks the child what it is doing, so
    // a sleep is answered with one. While the page is hidden the browser may run its timers once a
    // minute, which looks the same; that is left until the page is looked at again.
    this.slept = false;
    this.lastTick = Date.now();
    setInterval(() => {
      const now = Date.now();
      if (sleptBetween(this.lastTick, now)) this.slept = true;
      this.lastTick = now;
      if (this.closed || document.visibilityState !== "visible") return;
      if (this.slept) return this.restart();
      if (!this.ws || now < this.probeAt) return;
      if (!this.isOpen() || this.probing) {
        this.dropSocket();
        this.scheduleReconnect();
        return;
      }
      this.probing = true;
      this.probeAt = now + PROBE_INTERVAL;
      this.send({ type: "probe" });
    }, CLOCK_TICK);
  }

  dropSocket() {
    if (this.ws) {
      try {
        this.ws.onopen = this.ws.onmessage = this.ws.onclose = this.ws.onerror = null;
        this.ws.close();
      } catch (e) {}
      this.ws = null;
      this.connectionLost();
    }
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    this.reconnectDelay = 1000;
  }

  /** A new connection whatever the old one says it is: after a sleep, OPEN is not to be believed. */
  restart() {
    this.slept = false;
    this.lastTick = Date.now();
    if (this.closed) return;
    this.loginChecked = false;
    this.dropSocket();
    this.connect();
  }

  init({ getTabs, getActiveTab, showStatus, hideStatus, onReachable }) {
    if (getTabs) this.getTabs = getTabs;
    if (getActiveTab) this.getActiveTab = getActiveTab;
    if (showStatus) this.showStatus = showStatus;
    if (hideStatus) this.hideStatus = hideStatus;
    if (onReachable) this.onReachable = onReachable;
  }

  addMessageListener(fn) {
    this.messageListeners.add(fn);
    return () => this.messageListeners.delete(fn);
  }

  /** Called each time the connection opens — what the server forgets with a connection is said again. */
  addOpenListener(fn) {
    this.openListeners.add(fn);
    return () => this.openListeners.delete(fn);
  }

  /** Called when the connection drops — what was waiting on an answer over it will not get one. */
  addCloseListener(fn) {
    this.closeListeners.add(fn);
    return () => this.closeListeners.delete(fn);
  }

  /** The banner for where the connection stands: first time, lost, or lost and not coming back. */
  showConnecting() {
    const level = this.failedTries >= RECONNECT_TRIES_BEFORE_ERROR ? "error" : this.everOpened || this.failedTries > 0 ? "warning" : "info";
    this.showStatus(t(this.everOpened ? "disconnected" : "connecting"), level);
  }

  connectionLost() {
    // A connection refused or dropped because the session is gone (logged out elsewhere, a new
    // password) is a trip to the login page, not a reconnect loop.
    //
    // Asked once per run of failures, not once per try: with the server gone (its computer
    // asleep, the tunnel down) every retry failed twice, the socket and this question, and the
    // question has no answer until something can give one. It is asked again when the connection
    // comes back and drops, and when the page is looked at or the network returns
    // (`reconnectNow()`, `restart()`), which is when somebody is there to be sent to the login.
    if (!this.loginChecked) {
      this.loginChecked = true;
      fetch("/api/login/state", { cache: "no-store" })
        .then((r) => r.json())
        .then((state) => { if (state.loggedIn === false) location.replace("/login"); })
        .catch(() => {});
    }
    for (const t of this.getTabs()) t.onConnectionLost();
    for (const listener of this.closeListeners) {
      try { listener(); } catch (err) { console.error("Close listener error:", err); }
    }
  }

  connect() {
    if (this.closed) return;
    if (this.ws && (this.ws.readyState === WebSocket.OPEN || this.ws.readyState === WebSocket.CONNECTING)) return;
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    if (this.ws) {
      try {
        this.ws.onopen = this.ws.onmessage = this.ws.onclose = this.ws.onerror = null;
        this.ws.close();
      } catch (e) {}
    }
    this.showConnecting();
    const protocol = location.protocol === "https:" ? "wss:" : "ws:";
    const ws = new WebSocket(`${protocol}//${location.host}/ws`);
    this.ws = ws;
    this.probing = false;
    this.probeAt = Date.now() + SLEPT_AFTER;

    ws.onopen = () => {
      this.probeAt = Date.now() + PROBE_INTERVAL;
      this.everOpened = true;
      this.failedTries = 0;
      this.loginChecked = false;
      this.hideStatus();
      this.onReachable();
      this.reconnectDelay = 1000;
      for (const listener of this.openListeners) {
        try { listener(); } catch (err) { console.error("Open listener error:", err); }
      }
      // Bind the active tab first; background tabs wait until its initial messages load (or when
      // clicked) so a slow tunnel is not flooded by N concurrent child spawns and RPCs at once.
      const active = this.getActiveTab();
      const tabs = this.getTabs();
      if (active) {
        active.subscribe();
      } else {
        for (const t of tabs) t.subscribe();
      }
    };

    ws.onmessage = (e) => {
      // Read just after a sleep, a message is the first of what piled up while it lasted — a
      // frozen page measured busy for seconds per look drawing that backlog one event at a time.
      // Like Telegram's "too long" answer, the backlog is dropped with its connection and the new
      // one's `onBound()` loads the last page instead. Hidden, the page is not drawing anyway
      // (`catchup.js`), and the clock check waits until it is seen.
      if (document.visibilityState === "visible" && sleptBetween(this.lastTick, Date.now())) {
        this.restart();
        return;
      }
      let m;
      try {
        m = JSON.parse(e.data);
      } catch (err) {
        return;
      }

      if (m.type === "probe_ack") {
        this.probing = false;
        return;
      }

      if (m.type === "session_bound" && typeof m.assetVersion === "string" && m.assetVersion !== "") {
        if (this.assetVersion !== null && this.assetVersion !== m.assetVersion) {
          location.reload();
          return;
        }
        this.assetVersion = m.assetVersion;
      }

      for (const listener of this.messageListeners) {
        try {
          listener(m);
        } catch (err) {
          console.error("Message listener error:", err);
        }
      }

      const tabs = this.getTabs();
      if (m.tabId) {
        const target = tabs.find((t) => t.id === m.tabId);
        if (target) {
          target.onServerMessage(m);
          return;
        }
      }
      // Global error or message without tabId: deliver to active tab
      const active = this.getActiveTab();
      if (active) active.onServerMessage(m);
    };

    let lost = false;
    const onLost = () => {
      if (lost) return;
      lost = true;
      this.connectionLost();
    };

    ws.onclose = () => {
      this.ws = null;
      onLost();
      this.scheduleReconnect();
    };

    ws.onerror = () => onLost();
  }

  reconnectNow() {
    if (!this.ws || this.ws.readyState !== WebSocket.OPEN) {
      if (this.reconnectTimer) {
        clearTimeout(this.reconnectTimer);
        this.reconnectTimer = null;
      }
      this.reconnectDelay = 1000;
      this.loginChecked = false;
      this.connect();
    }
  }

  scheduleReconnect() {
    if (this.reconnectTimer || this.closed) return;
    this.failedTries++;
    this.showConnecting();
    const delay = this.reconnectDelay + Math.floor(Math.random() * 500);
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      this.connect();
    }, delay);
    this.reconnectDelay = Math.min(this.reconnectDelay * 1.5, 10000);
  }

  isOpen() {
    return this.ws?.readyState === WebSocket.OPEN;
  }

  send(obj) {
    if (this.isOpen()) {
      this.ws.send(JSON.stringify(obj));
    }
  }
}

export const network = new SharedNetwork();
