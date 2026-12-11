/* js/active-order.js
 *  "Active order" page of the courier (courier-active-order.html)

   */
(function () {
  "use strict";

  var view = document.getElementById("route-view");
  if (!view || !window.RelayAPI) { return; }

  var V = window.RelayValidation;
  var noRoute = document.getElementById("no-route");
  var message = document.getElementById("page-message");
  var mapEl = document.getElementById("route-map");
  var stopsBody = document.getElementById("stops-body");
  var reweighSlot = document.getElementById("reweigh-slot");
  var card = document.getElementById("current-stop");
  var buttons = {
    start: card.querySelector('[data-action="start"]'),
    deliver: card.querySelector('[data-action="deliver"]'),
    cancel: card.querySelector('[data-action="cancel"]')
  };

  var MAX_ATTEMPTS = 2;
  var route = null;
  var current = null;          // the stop being delivered now
  var mapDrawnFor = null;      // id of the route already on the map
  var reweighFor = null;       // id of the order shown in the re-weighing card

  /* helpers */
  function escapeHtml(text) {
    return String(text == null ? "" : text).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function number(n) { return String(Math.round(Number(n) * 1000) / 1000); }

  function coords(lat, lng) { return Number(lat).toFixed(4) + ", " + Number(lng).toFixed(4); }

  // the .btn class sets "display", so the hidden attribute alone doesn't hide a button
  function show(el, visible, display) { el.style.display = visible ? (display || "") : "none"; }

  function part(name) { return card.querySelector('[data-stop="' + name + '"]'); }

  function showMessage(type, html) {       // type: green | amber | blue
    message.innerHTML = html ? '<p class="note note-' + type + '">' + html + "</p>" : "";
    show(message, !!html);
  }

  function openDialog(d) { if (d.showModal) { d.showModal(); } else { d.setAttribute("open", ""); } }
  function closeDialog(d) { if (d.close) { d.close(); } else { d.removeAttribute("open"); } }

  var STATUS = {
    initiated:   '<span class="badge badge-blue">Initiated</span>',
    in_progress: '<span class="badge badge-blue">In progress</span>',
    rto_hold:    '<span class="badge badge-amber">On hold (RTO)</span>',
    completed:   '<span class="badge badge-green">Delivered</span>',
    cancelled:   '<span class="badge badge-red">Cancelled</span>',
    pending:     '<span class="badge badge-amber">Failed • back to the list</span>'
  };

  /* 1. Which stop is being delivered: the first one in progress (then on hold, then not started) */
  function pickCurrent(stops) {
    var order = ["in_progress", "rto_hold", "initiated"];
    for (var i = 0; i < order.length; i++) {
      var found = stops.filter(function (s) { return s.status === order[i]; })[0];
      if (found) { return found; }
    }
    return null;
  }

  /* 2. Draw the page */
  function render() {
    current = pickCurrent(route.stops);

    // the stop card
    if (current) {
      part("title").textContent = "Order #" + current.id;
      part("counter").textContent = "Stop " + current.stop_number + " of " + route.stops.length;
      part("origin").textContent = coords(current.origin.lat, current.origin.lng) + " (" + current.origin.name + ")";
      part("destination").textContent = coords(current.destination.lat, current.destination.lng) + " (" + current.destination.name + ")";
      part("products").textContent = current.items + (current.items === 1 ? " item" : " items") + " • " +
        number(current.weight_kg) + " kg • " + number(current.volume_m3) + " m³";
      part("client").textContent = current.client;
    }
    part("vehicle").textContent = route.vehicle.type + " • " + route.vehicle.license_plate;

    // Initiated → In progress → Completed / Cancelled
    var started = route.status === "in_progress";
    part("flow").innerHTML =
      '<span class="badge ' + (started ? "badge-green" : "badge-blue") + '">' + (started ? "✓ " : "") + "Initiated</span> → " +
      '<span class="badge ' + (started ? "badge-blue" : "badge-gray") + '">In progress</span> → ' +
      '<span class="badge badge-gray">Completed / Cancelled</span>';

    // buttons and the note under them
    var deliverable = started && current && current.status === "in_progress";
    show(buttons.start, !started);
    show(buttons.deliver, deliverable);
    show(buttons.cancel, deliverable);
    var note = part("note");
    if (!started) {
      note.innerHTML = "Route with " + route.stops.length + (route.stops.length === 1 ? " order" : " orders") +
        " (" + number(route.total_weight_kg) + " kg • " + number(route.total_vol_m3) + " m³). Press <strong>Start delivery</strong> when you collect the products.";
    } else if (current && current.status === "rto_hold") {
      note.innerHTML = "Order #" + current.id + " is <strong>on hold (RTO)</strong>: it stays with you until the client pays the difference.";
    } else if (current) {
      note.innerHTML = "<strong>Complete delivery</strong> opens the e-POD (signature or photo). <strong>Cancel</strong> records a failed attempt (" +
        (current.attempts + 1) + " of " + MAX_ATTEMPTS + ").";
    }
    note.hidden = !note.innerHTML;

    // table of all the stops
    stopsBody.innerHTML = route.stops.map(function (s) {
      var here = current && s.id === current.id;
      return "<tr" + (here ? ' style="font-weight: 600"' : "") + ">" +
        "<td>" + s.stop_number + "</td><td>#" + s.id + (s.attempts ? ' <small class="text-muted">(attempt ' + (s.attempts + 1) + ")</small>" : "") + "</td>" +
        "<td>" + escapeHtml(s.destination.name) + "</td><td>" + escapeHtml(s.client) + "</td>" +
        "<td>" + number(s.weight_kg) + " kg • " + number(s.volume_m3) + " m³</td>" +
        "<td>" + (STATUS[s.status] || escapeHtml(s.status)) + "</td></tr>";
    }).join("");

    // the map: once per route (js/map.js asks OSRM for the road route through every point)
    if (mapEl.relaySetRoute && mapDrawnFor !== route.id && route.waypoints.length > 1) {
      var w = route.waypoints;
      mapEl.relaySetRoute(w.map(function (p) { return [p.lat, p.lng]; }), w[0].name, w[w.length - 1].name);
      mapDrawnFor = route.id;
    }

    loadReweigh(current);
  }

  /* 3. Re-weighing card (Adriany's js/reweigh.js reads the order from the slot when it runs,
        so it runs again when the stop being delivered changes) */
  function loadReweigh(stop) {
    if (!stop || reweighFor === stop.id) { return; }
    var oldDialog = document.getElementById("reweigh-dialog");
    if (oldDialog) { oldDialog.remove(); }
    var fresh = reweighSlot.cloneNode(false);      // empty slot, without the old card
    reweighSlot.parentNode.replaceChild(fresh, reweighSlot);
    reweighSlot = fresh;
    reweighSlot.setAttribute("data-order", stop.id);
    reweighSlot.setAttribute("data-status", stop.status);
    reweighSlot.setAttribute("data-declared-kg", stop.weight_kg);
    reweighSlot.setAttribute("data-volume", stop.volume_m3);
    reweighSlot.setAttribute("data-km", stop.distance_km);
    var script = document.createElement("script");
    script.src = "js/reweigh.js";
    document.body.appendChild(script);
    reweighFor = stop.id;
  }

  // after an RTO the order is on hold: read the route again (the event bubbles up from the slot)
  document.addEventListener("relay:rto", function () { load(); });

  /* 4. Load the route */
  function load() {
    return RelayAPI.get("api/routes.php").then(function (res) {
      route = res.data;
      show(noRoute, !route);
      show(view, !!route, "grid");
      if (route) { render(); }
    }).catch(function (err) {
      showMessage("amber", escapeHtml(err.message));
    });
  }

  /* 5. Start delivery */
  buttons.start.addEventListener("click", function () {
    buttons.start.disabled = true;
    RelayAPI.put("api/routes.php", { action: "start" }).then(function () {
      showMessage("green", "✓ Route started. Deliver the stops in order and close each one with the e-POD.");
      return load();
    }).catch(function (err) {
      showMessage("amber", escapeHtml(err.message));
    }).then(function () { buttons.start.disabled = false; });
  });

  /* 6. e-POD pop-up */
  var epodDialog = document.getElementById("epod-dialog");
  var epodForm = document.getElementById("epod-form");
  var canvas = document.getElementById("signature");
  var photo = document.getElementById("epod-photo");
  var photoName = epodForm.querySelector("[data-photo-name]");
  var gpsNote = epodForm.querySelector("[data-gps]");
  var ctx = canvas.getContext("2d");
  var signed = false;
  var drawing = false;
  var last = null;
  var gps = null;            // {lat, lng, from}

  function setupCanvas() {   // the canvas only has a size once the pop-up is open
    var rect = canvas.getBoundingClientRect();
    var ratio = window.devicePixelRatio || 1;
    canvas.width = Math.round(rect.width * ratio);
    canvas.height = Math.round(rect.height * ratio);
    ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
    ctx.lineWidth = 2.2;
    ctx.lineCap = "round";
    ctx.strokeStyle = "#111827";
    clearSignature();
  }

  function clearSignature() {
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    signed = false;
    canvas.parentElement.classList.remove("signed");
  }

  function point(e) {
    var rect = canvas.getBoundingClientRect();
    return { x: e.clientX - rect.left, y: e.clientY - rect.top };
  }

  canvas.addEventListener("pointerdown", function (e) {
    drawing = true;
    last = point(e);
    canvas.setPointerCapture(e.pointerId);
  });
  canvas.addEventListener("pointermove", function (e) {
    if (!drawing) { return; }
    var p = point(e);
    ctx.beginPath();
    ctx.moveTo(last.x, last.y);
    ctx.lineTo(p.x, p.y);
    ctx.stroke();
    last = p;
    if (!signed) { signed = true; canvas.parentElement.classList.add("signed"); }
  });
  canvas.addEventListener("pointerup", function () { drawing = false; });
  canvas.addEventListener("pointercancel", function () { drawing = false; });
  document.getElementById("clear-signature").addEventListener("click", clearSignature);

  photo.addEventListener("change", function () {
    photoName.textContent = photo.files.length ? "📷 " + photo.files[0].name : "Click to upload a photo (JPG, PNG or WEBP)";
  });

  // GPS of the device; without permission, the coordinates of the delivery address
  function readGps() {
    gps = { lat: current.destination.lat, lng: current.destination.lng, from: "delivery address" };
    gpsNote.textContent = "GPS: " + coords(gps.lat, gps.lng) + " (" + gps.from + "). Date and time are saved automatically.";
    if (!navigator.geolocation) { return; }
    navigator.geolocation.getCurrentPosition(function (pos) {
      gps = { lat: pos.coords.latitude, lng: pos.coords.longitude, from: "your device" };
      gpsNote.textContent = "GPS: " + coords(gps.lat, gps.lng) + " (" + gps.from + "). Date and time are saved automatically.";
    }, function () { /* no permission: keep the address */ }, { timeout: 5000 });
  }

  buttons.deliver.addEventListener("click", function () {
    epodForm.reset();
    photo.dispatchEvent(new Event("change"));
    epodDialog.querySelector("[data-epod-sub]").textContent = "Order #" + current.id + " • required to complete the delivery";
    openDialog(epodDialog);
    setupCanvas();
    readGps();
  });

  // a signature or a photo is required
  V.addRule(epodForm, function () {
    return signed || photo.files.length ? [] : [{ message: "Ask the client to sign, or upload a delivery photo." }];
  });

  epodForm.addEventListener("relay:valid", function (e) {
    e.detail.message = null;
    var submit = epodForm.querySelector('[type="submit"]');
    submit.disabled = true;

    new Promise(function (resolve) {            // the drawing → PNG file
      if (signed) { canvas.toBlob(resolve, "image/png"); } else { resolve(null); }
    }).then(function (blob) {
      var data = new FormData();
      data.append("order_id", current.id);
      data.append("latitude", gps.lat);
      data.append("longitude", gps.lng);
      if (blob) { data.append("signature_file", blob, "signature.png"); }
      if (photo.files.length) { data.append("photo_file", photo.files[0]); }
      return RelayAPI.post("api/deliveries.php", data);
    }).then(function (res) {
      closeDialog(epodDialog);
      showMessage("green", "✓ Order #" + res.data.order_id + " delivered. The e-POD was saved." +
        (res.data.route_completed ? " <strong>Route completed</strong> — you can take new orders." : ""));
      return load();
    }).catch(function (err) {
      V.showAlert(epodForm, "error", "<strong>" + escapeHtml(err.message) + "</strong>");
    }).then(function () { submit.disabled = false; });
  });

  /* 7. Cancel pop-up: failed attempt */
  var cancelDialog = document.getElementById("cancel-dialog");
  var cancelForm = document.getElementById("cancel-form");

  buttons.cancel.addEventListener("click", function () {
    var attempt = current.attempts + 1;
    var lastOne = attempt >= MAX_ATTEMPTS;
    cancelForm.reset();
    cancelDialog.querySelector("[data-cancel-sub]").textContent = "Order #" + current.id + " • Attempt " + attempt + " of " + MAX_ATTEMPTS;
    var note = cancelDialog.querySelector("[data-cancel-note]");
    note.className = "mt-14 note note-amber";
    note.style.cssText = lastOne ? "background: var(--red-50); color: var(--red); border-color: #f5c7c7" : "";
    note.textContent = lastOne
      ? "This is the last attempt. The order will be cancelled and the client notified."
      : "The order goes back to the available orders list for attempt 2.";
    openDialog(cancelDialog);
  });

  cancelForm.addEventListener("relay:valid", function (e) {
    e.detail.message = null;
    var submit = cancelForm.querySelector('[type="submit"]');
    submit.disabled = true;
    RelayAPI.post("api/delivery-attempts.php", {
      order_id: current.id,
      reason: document.getElementById("cancel-reason").value
    }).then(function (res) {
      var d = res.data;
      closeDialog(cancelDialog);
      showMessage("amber", "Order #" + d.order_id + ": attempt " + d.attempt + " of " + d.max_attempts + " failed. " +
        (d.status === "cancelled" ? "The order is cancelled and the client was notified."
                                  : "It went back to the available orders list.") +
        (d.route_completed ? " <strong>Route completed.</strong>" : ""));
      return load();
    }).catch(function (err) {
      V.showAlert(cancelForm, "error", "<strong>" + escapeHtml(err.message) + "</strong>");
    }).then(function () { submit.disabled = false; });
  });

  // "Back" and ✕ close the pop-ups
  [epodDialog, cancelDialog].forEach(function (d) {
    d.querySelectorAll("[data-close]").forEach(function (b) {
      b.addEventListener("click", function () { closeDialog(d); });
    });
  });

  /* START */
  load();
})();