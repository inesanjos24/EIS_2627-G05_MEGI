
(function () {
  "use strict";

  var API = window.RelayAPI;
  if (!API) { return; }

  // The pop-up rules (.dp-…) are in css/dispatch.css
  if (!document.querySelector('link[href$="css/dispatch.css"]')) {
    var css = document.createElement("link");
    css.rel = "stylesheet";
    css.href = "css/dispatch.css";
    document.head.appendChild(css);
  }

  var slot = document.getElementById("dispatch-slot");
  if (!slot) {
    slot = document.createElement("div");
    slot.id = "dispatch-slot";
    document.body.appendChild(slot);
  }

  // Who is signed in decides what this file does
  API.get("api/auth.php").then(function (res) {
    var me = res ? res.data : null;
    if (!me) { return; }
    if (me.role === "courier") { courierProposals(); }
    if (me.role === "client") { clientNotices(); }
  }).catch(function () { /* not signed in: nothing to show */ });

  
  function courierProposals() {
    var POLL_MS = 5000;

    slot.innerHTML =
      '<dialog class="modal dp-modal" aria-labelledby="dp-title" aria-describedby="dp-sub">' +
        '<div class="modal-head">' +
          '<span class="modal-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round">' +
            '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg></span>' +
          '<div><h2 id="dp-title">New delivery proposal</h2><p id="dp-sub" data-dp="sub"></p></div>' +
        "</div>" +
        '<div class="dp-timer" data-dp="timer">' +
          '<div class="dp-time"><span>Time to answer</span><strong data-dp="seconds">60 s</strong></div>' +
          '<div class="dp-bar" data-dp="bar"><span></span></div>' +
        "</div>" +
        '<div class="dp-route">' +
          '<div class="dp-stop"><span class="dp-dot">A</span><div><small>Pickup</small><strong data-dp="pickup"></strong></div></div>' +
          '<div class="dp-stop to"><span class="dp-dot">B</span><div><small>Drop-off</small><strong data-dp="dropoff"></strong></div></div>' +
        "</div>" +
        '<div class="dp-facts">' +
          '<div><small>Route</small><strong data-dp="route"></strong></div>' +
          '<div><small>Weight</small><strong data-dp="weight"></strong></div>' +
          '<div><small>Volume</small><strong data-dp="volume"></strong></div>' +
        "</div>" +
        '<div class="dp-result" data-dp="result" aria-live="polite"></div>' +
        '<div class="dp-actions" data-dp="actions">' +
          '<button type="button" class="btn btn-outline" data-dp="decline">✕ Decline</button>' +
          '<button type="button" class="btn btn-primary" data-dp="accept">✓ Accept order</button>' +
        "</div>" +
      "</dialog>";

    var dialog = slot.querySelector("dialog");
    function part(name) { return slot.querySelector('[data-dp="' + name + '"]'); }

    var current = null;    // proposal on the screen
    var left = 0;          // seconds still shown
    var windowSeconds = 60;
    var tick = null;
    var answering = false;
    var stopped = false;
    var baseTitle = document.title;

    function km(n) { return String(parseFloat(Number(n).toFixed(1))) + " km"; }
    function num(n, d) { return String(parseFloat(Number(n).toFixed(d))); }
    function placeName(p) { return p.name || (num(p.lat, 4) + ", " + num(p.lng, 4)); }

    function open() {
      if (dialog.open) { return; }
      if (dialog.showModal) { dialog.showModal(); } else { dialog.setAttribute("open", ""); }
    }
    function close() {
      clearInterval(tick);
      tick = null;
      current = null;
      answering = false;
      document.title = baseTitle;
      if (dialog.close) { if (dialog.open) { dialog.close(); } } else { dialog.removeAttribute("open"); }
    }
    // Esc doesn't hide it: the courier answers, or the 60 s end
    dialog.addEventListener("cancel", function (e) { e.preventDefault(); });

    function setButtons(enabled) {
      part("accept").disabled = !enabled;
      part("decline").disabled = !enabled;
    }

    function result(html, kind) {
      var box = part("result");
      box.innerHTML = html ? '<p class="note note-' + (kind || "blue") + '">' + html + "</p>" : "";
    }

    function showSeconds() {
      part("seconds").textContent = left + " s";
      var bar = part("bar");
      bar.querySelector("span").style.width = Math.max(0, Math.min(100, left / windowSeconds * 100)) + "%";
      bar.classList.toggle("low", left <= 10);
    }

    function show(p) {
      var isNew = !current || current.id !== p.id;
      current = p;
      windowSeconds = p.window_seconds || 60;
      left = p.seconds_left;
      if (isNew) {
        var o = p.order;
        slot.querySelector("#dp-title").textContent = "New delivery proposal";
        part("sub").textContent = "Order #" + p.order_id + " · " + km(p.distance_to_pickup_km) + " from you to the pickup";
        part("pickup").textContent = placeName(o.pickup);
        part("dropoff").textContent = placeName(o.dropoff);
        part("route").textContent = km(o.route_km);
        part("weight").textContent = num(o.weight_kg, 2) + " kg";
        part("volume").textContent = num(o.volume_m3, 3) + " m³";
        part("timer").hidden = false;
        part("actions").hidden = false;
        result("");
        setButtons(true);
        document.title = "(1) New proposal · " + baseTitle;
        clearInterval(tick);
        tick = setInterval(countdown, 1000);
      }
      showSeconds();
      open();
    }

    function countdown() {
      if (answering || !current) { return; }
      left -= 1;
      if (left <= 0) {
        left = 0;
        showSeconds();
        clearInterval(tick);
        tick = null;
        setButtons(false);
        result("Time is up — the order was offered to the next courier.", "amber");
        setTimeout(close, 3000);
        return;
      }
      showSeconds();
    }

    function answer(action) {
      if (!current || answering) { return; }
      answering = true;
      setButtons(false);
      var proposal = current;
      API.put("api/dispatch.php", { id: proposal.id, action: action }).then(function (res) {
        var d = res.data;
        clearInterval(tick);
        tick = null;
        if (d.status === "accepted") {
          slot.querySelector("#dp-title").textContent = "Order accepted";
          part("timer").hidden = true;
          part("actions").hidden = true;
          result("✓ Order #" + d.order_id + " is yours. It is now <strong>Initiated</strong>" +
            (d.vehicle ? " with your " + d.vehicle.type + " " + d.vehicle.plate : "") + ".<br>" +
            '<a class="btn btn-primary btn-sm mt-10" href="courier-active-order.html">Open active order</a> ' +
            '<button type="button" class="btn btn-ghost btn-sm mt-10" data-dp-close>Close</button>', "green");
          document.title = baseTitle;
          document.dispatchEvent(new CustomEvent("relay:dispatch-accepted", { detail: { order_id: d.order_id } }));
          current = null;
          answering = false;
        } else {
          close();
        }
      }).catch(function (err) {
        answering = false;
        result(err.message || "Could not send your answer.", "amber");
        if (err.status === 422 || err.status === 404 || err.status === 403) {
          clearInterval(tick);
          tick = null;
          setTimeout(close, 3000);   // expired or taken meanwhile
        } else {
          setButtons(true);
        }
      });
    }

    part("accept").addEventListener("click", function () { answer("accept"); });
    part("decline").addEventListener("click", function () { answer("decline"); });
    slot.addEventListener("click", function (e) {
      if (e.target.closest("[data-dp-close]")) { close(); }
    });

    function poll() {
      if (stopped) { return; }
      if (document.hidden || answering) { setTimeout(poll, POLL_MS); return; }
      API.get("api/dispatch.php").then(function (res) {
        var p = res.data;
        if (p) {
          show(p);
        } else if (current && !answering) {
          close();   // expired, or the server closed it
        }
        setTimeout(poll, POLL_MS);
      }).catch(function (err) {
        // 403: not an active courier (e.g. still pending) — no proposals for him
        if (err.status === 401 || err.status === 403) { stopped = true; return; }
        setTimeout(poll, POLL_MS * 2);
      });
    }

    poll();
  }

  
  function clientNotices() {
    var POLL_MS = 10000;
    var box = document.createElement("div");
    box.className = "dp-toast";
    box.setAttribute("role", "status");
    box.setAttribute("aria-live", "polite");
    box.hidden = true;
    box.innerHTML =
      '<span class="dp-toast-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round">' +
        '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="M3.3 7 12 12l8.7-5M12 22V12"/></svg></span>' +
      '<div class="dp-toast-body">' +
        '<p class="dp-toast-title"><strong>Order accepted</strong> <span data-dpt="when"></span></p>' +
        '<p class="dp-toast-text" data-dpt="text"></p>' +
        '<a class="dp-toast-link" data-dpt="link" href="#">Track order →</a>' +
      "</div>" +
      '<button type="button" class="dp-toast-close" data-dpt="close" aria-label="Close">✕</button>';
    slot.appendChild(box);

    var shown = null;     // alert on the screen
    var done = {};        // alerts already closed on this page

    function part(name) { return box.querySelector('[data-dpt="' + name + '"]'); }

    
    function when(iso) {
      var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(iso || "");
      if (!m) { return ""; }
      var t = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]));
      var min = Math.floor((Date.now() - t.getTime()) / 60000);
      if (min < 1) { return "just now"; }
      if (min < 60) { return min + " min ago"; }
      var now = new Date();
      if (t.toDateString() === now.toDateString()) { return "today at " + m[4] + ":" + m[5]; }
      return "on " + m[3] + "/" + m[2] + " at " + m[4] + ":" + m[5];
    }

    function markRead(alert) {
      done[alert.id] = true;
      return API.put("api/alerts.php", { id: alert.id }).catch(function () { /* it may show again on another page */ });
    }

    function hide() {
      box.classList.remove("show");
      box.hidden = true;
      shown = null;
    }

    function show(alert) {
      shown = alert;
      part("when").textContent = "• " + when(alert.created_at);
      part("text").textContent = alert.detail || alert.text;
      part("link").href = "track-order.html?order=" + encodeURIComponent(alert.order_id);
      box.hidden = false;
      requestAnimationFrame(function () { box.classList.add("show"); });
    }

    part("close").addEventListener("click", function () {
      if (shown) { markRead(shown); }
      hide();
      setTimeout(poll, 400);   
    });
    part("link").addEventListener("click", function (e) {
      if (!shown) { return; }
      e.preventDefault();
      var href = part("link").href;
      var go = function () { window.location.href = href; };
      markRead(shown).then(go);
      setTimeout(go, 1500);    
    });

    function poll() {
      if (document.hidden || shown) { return; }
      API.get("api/alerts.php?kind=orders&unread=1&limit=10").then(function (res) {
        var items = (res.data && res.data.items) || [];
        for (var i = 0; i < items.length; i += 1) {
          if (items[i].type === "order_accepted" && !done[items[i].id]) { show(items[i]); return; }
        }
      }).catch(function (err) {
        if (err.status === 401 || err.status === 403) { clearInterval(timer); }
      });
    }
    var timer = setInterval(poll, POLL_MS);
    poll();
  }
})();
