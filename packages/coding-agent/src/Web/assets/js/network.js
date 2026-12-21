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
const WAKE_TIMEOUT = 3000;
// Give a replacement socket one handshake before warning, not a delay before dialing.
const WAKE_BANNER_DELAY = 1500;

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

    this.lastTick = Date.now();
    this.wakeTimer = null;
    this.bannerTimer = null;
    this.wasHidden = document.visibilityState !== "visible";
    this.waking = false;
    this.events = [];
    this.checkingOffline = false;
    window.addEventListener("offline", () => {
      // A network change is a hint, not proof that the browser lost this socket.
      // Pause input, but leave the tabs and their pending replies attached.
      this.note("ws_offline");
      if (!this.canSendInput()) return;
      this.checkingOffline = true;
      this.cancelWakeTimer();
      this.resume();
    });
    window.addEventListener("online", () => this.resume());
    window.addEventListener("pageshow", event => { if (event.persisted) this.resume(); });
    document.addEventListener("visibilitychange", () => {
      this.note(document.visibilityState === "visible" ? "ws_visible" : "ws_hidden");
      if (document.visibilityState === "visible") this.resume();
      else {
        this.wasHidden = true;
        this.cancelWakeTimer();
      }
    });

    setInterval(() => {
      if (this.closed || document.visibilityState !== "visible") return;
      const now = Date.now();
      if (this.wasHidden || sleptBetween(this.lastTick, now)) return this.resume();
      this.lastTick = now;
      if (!this.ws || now < this.probeAt) return;
      if (!this.isOpen() || this.pendingProbes) {
        this.note(this.pendingProbes ? "ws_heartbeat_timeout" : "ws_connect_timeout");
        this.dropSocket();
        this.scheduleReconnect();
        return;
      }
      this.probe();
    }, CLOCK_TICK);
  }

  // A suspended page can have either a perfectly good socket or a dead one still marked OPEN.
  // Check it in place. A wake can reach us via several events, including the first queued frame.
  resume() {
    if (this.closed || document.visibilityState !== "visible") return;
    const now = Date.now();
    const slept = sleptBetween(this.lastTick, now);
    this.wasHidden = false;
    this.lastTick = now;
    if (!this.isOpen()) {
      this.loginChecked = false;
      return this.reconnectNow();
    }
    if (slept) {
      this.waking = true;
      this.cancelWakeTimer();
    }
    if (this.wakeTimer !== null) return;

    // The regular clock ticks only every five seconds. Give the wake probe its own
    // deadline and replace a silent socket without waiting for close or retry backoff.
    this.wakeTimer = setTimeout(() => {
      this.wakeTimer = null;
      if (this.closed || document.visibilityState !== "visible") return;
      if (sleptBetween(this.lastTick, Date.now())) return this.resume();
      this.note("ws_wake_timeout");
      this.dropSocket();
      this.connect();
    }, WAKE_TIMEOUT);
    this.probe();
  }

  // Page-local /doctor history. Never keep frames, close reasons, URLs or session ids.
  note(key, code = null) {
    this.events.push({ at: Date.now(), key, code });
    if (this.events.length > 12) this.events.shift();
  }

  diagnostics() {
    return this.events.map(({ at, key, code }) =>
      `${new Date(at).toTimeString().slice(0, 8)}  ${t(key, { code })}`
    ).join("\n");
  }

  cancelWakeTimer() {
    if (this.wakeTimer === null) return;
    clearTimeout(this.wakeTimer);
    this.wakeTimer = null;
  }

  probe() {
    // WebSocket replies are ordered. A pre-sleep ack may still be queued; it does not
    // acknowledge a second probe written after waking.
    this.pendingProbes++;
    this.probeAt = Date.now() + PROBE_INTERVAL;
    this.send({ type: "probe" });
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
    if (this.bannerTimer !== null || (this.everOpened && document.visibilityState !== "visible")) return;
    const level = this.failedTries >= RECONNECT_TRIES_BEFORE_ERROR ? "error" : this.everOpened || this.failedTries > 0 ? "warning" : "info";
    this.showStatus(t(this.everOpened ? "disconnected" : "connecting"), level);
  }

  connectionLost() {
    this.cancelWakeTimer();
    // A connection refused or dropped because the session is gone (logged out elsewhere, a new
    // password) is a trip to the login page, not a reconnect loop.
    //
    // Asked once per run of failures, not once per try: with the server gone (its computer
    // asleep, the tunnel down) every retry failed twice, the socket and this question, and the
    // question has no answer until something can give one. It is asked again when the connection
    // comes back and drops, and when the page is looked at or the network returns
    // (`resume()`), which is when somebody is there to be sent to the login.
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
      this.note("ws_not_open");
      this.dropSocket();
    }
    this.showConnecting();
    const protocol = location.protocol === "https:" ? "wss:" : "ws:";
    const ws = new WebSocket(`${protocol}//${location.host}/ws`);
    this.ws = ws;
    this.waking = false;
    this.pendingProbes = 0;
    this.probeAt = Date.now() + SLEPT_AFTER;

    ws.onopen = () => {
      if (this.bannerTimer !== null) {
        clearTimeout(this.bannerTimer);
        this.bannerTimer = null;
      }
      this.note("ws_open");
      this.checkingOffline = false;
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
      if (document.visibilityState === "visible" && (this.wasHidden || sleptBetween(this.lastTick, Date.now()))) {
        this.resume();
        if (this.ws !== ws) return;
      }
      let m;
      try {
        m = JSON.parse(e.data);
      } catch (err) {
        return;
      }

      if (m.type === "probe_ack") {
        if (this.pendingProbes) this.pendingProbes--;
        if (this.pendingProbes) return;
        if (this.wakeTimer !== null) {
          this.note("ws_reused");
          this.checkingOffline = false;
          this.cancelWakeTimer();
        }
        if (this.waking) {
          this.waking = false;
          if (document.visibilityState === "visible") this.getActiveTab()?.catchUpNow();
        }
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

    // WebKit reports error then close(1006) together on return. Only close owns
    // teardown: doing it on error would erase the pending wake probe before close.
    ws.onerror = () => this.note("ws_error");
    ws.onclose = (event) => {
      const duringWake = this.wakeTimer !== null && document.visibilityState === "visible";
      this.note(event.code === 4001 ? "ws_server_timeout" : "ws_close", event.code);
      this.ws = null;
      this.connectionLost();
      if (duringWake) this.reconnectNow();
      else this.scheduleReconnect();
    };
  }

  reconnectNow() {
    if (this.closed || this.isOpen()) return;
    if (this.everOpened && this.bannerTimer === null) {
      this.bannerTimer = setTimeout(() => {
        this.bannerTimer = null;
        if (!this.closed && !this.isOpen()) this.showConnecting();
      }, WAKE_BANNER_DELAY);
    }
    this.reconnectDelay = 1000;
    this.connect();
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

  canSendInput() {
    return this.isOpen() && !this.checkingOffline;
  }

  send(obj) {
    // Control frames and session binding still go through during the check. Never
    // buffer keystrokes (including the touch bar's direct terminal_input) for replay.
    if (this.checkingOffline && obj.type === "terminal_input") return;
    if (this.isOpen()) this.ws.send(JSON.stringify(obj));
  }
}

export const network = new SharedNetwork();
