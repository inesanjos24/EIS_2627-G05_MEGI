/* =========================================================
   Relay - WP4 Re-weighting (courier page)
   ---------------------------------------------------------
   Self-contained: the courier page only needs
     <div id="reweigh-slot" data-order="1042" data-status="in_progress"
          data-declared-kg="4.5" data-volume="0.03" data-km="15"></div>
     <script src="js/reweigh.js"></script>
   Missing data-* values are read from the order card
   ([data-status-flow]) when it exists.

   The courier measures the parcel while the order is Initiated
   or In Progress. If the real weight is higher than the declared
   one, the order goes into RTO (Return to Origin): the courier is
   told to stop and the client must pay
     (new price − price paid) + distance × rate per km.

   With js/api.js (RelayAPI) the weight goes to api/reweigh.php and
   ReweightService does the maths and saves it; the card shows the
   order as it is on the server (also after a reload).
   Without it, the same calculation runs here with the default rates
   so the flow can still be shown.

   Events for the page owner:
     relay:rto        detail = { order, declared, actual, fee }
     relay:reweighed  detail = { order, declared, actual }  (no change)
   ========================================================= */
(function () {
  "use strict";

  var slot = document.getElementById("reweigh-slot");
  if (!slot) { return; }

  var API = window.RelayAPI || null;
  var URL_REWEIGH = "api/reweigh.php";
  var RATES = { base: 2.5, km: 0.4, kg: 0.3 };   // only without the API
  var ALLOWED = ["initiated", "in_progress"];

  // styles live in css/admin.css; load it if the page doesn't have it
  if (!document.querySelector('link[href$="css/admin.css"]')) {
    var link = document.createElement("link");
    link.rel = "stylesheet";
    link.href = "css/admin.css";
    document.head.appendChild(link);
  }

  function escapeHtml(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : String(text);
    return div.innerHTML;
  }
  function num(value) {
    var s = String(value == null ? "" : value).trim().replace(",", ".");
    return s === "" || isNaN(s) ? NaN : Number(s);
  }
  function euro(n) { return "€" + Number(n).toFixed(2); }
  function kg(n) { return Number(Number(n).toFixed(2)) + " kg"; }

  // RelayAPI answers {"data": …} / {"error": …}; resolve with the data,
  // reject with an Error that has the server's message
  function call(method, url, body) {
    return Promise.resolve().then(function () { return API[method](url, body); }).then(function (res) {
      if (res && typeof res === "object" && "error" in res) { throw res; }
      return res && typeof res === "object" && "data" in res ? res.data : res;
    }).catch(function (res) {
      var payload = (res && res.body) || res || {};
      throw new Error(payload.error || (res && res.message) || "Could not reach the server.");
    });
  }

  var card = document.querySelector("[data-status-flow]");
  function read(name, fallback) {
    var v = slot.getAttribute("data-" + name);
    if (v === null && card && fallback) { v = card.getAttribute("data-" + fallback); }
    return v;
  }

  var order = {
    id: read("order", "order"),
    status: (slot.getAttribute("data-status") || "in_progress").toLowerCase(),
    declared: num(read("declared-kg", "weight")),
    volume: num(read("volume", "volume")) || 0,
    km: num(slot.getAttribute("data-km")) || 0
  };
  if (!order.id || (isNaN(order.declared) && !API)) { return; }

  /* ---------- card shown in the slot ---------- */
  slot.innerHTML =
    '<section class="card reweigh-card">' +
      '<div class="card-head"><h2 class="card-title">Parcel weight check</h2>' +
        '<span class="badge badge-blue" data-rw-badge>Not checked</span></div>' +
      '<p class="card-sub">Weigh the parcel at pickup. If it is heavier than the client declared, the order is put on hold (Return to Origin).</p>' +
      '<div class="weights">' +
        '<div class="tile">Declared weight<strong data-rw-declared>' + (isNaN(order.declared) ? "—" : kg(order.declared)) + "</strong></div>" +
        '<div class="tile">Measured weight<strong data-rw-actual>—</strong></div>' +
      "</div>" +
      '<button type="button" class="btn btn-primary" data-rw-open>Enter real weight</button>' +
      '<div data-rw-result aria-live="polite"></div>' +
    "</section>";

  var openBtn = slot.querySelector("[data-rw-open]");
  var result = slot.querySelector("[data-rw-result]");
  var badge = slot.querySelector("[data-rw-badge]");

  function setBadge(cls, text) { badge.className = "badge " + cls; badge.textContent = text; }
  function notAllowed() {
    openBtn.disabled = true;
    result.innerHTML = '<p class="note note-blue mt-12 text-sm">The weight can only be checked while the order is Initiated or In Progress.</p>';
  }
  if (ALLOWED.indexOf(order.status) === -1) { notAllowed(); }

  /* ---------- pop-up ---------- */
  var dialog = document.createElement("dialog");
  dialog.className = "modal modal-sm";
  dialog.id = "reweigh-dialog";
  dialog.setAttribute("aria-labelledby", "reweigh-title");
  dialog.innerHTML =
    '<div class="modal-head">' +
      '<span class="modal-icon amber" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7h12l2 13H4z"/><path d="M9 7a3 3 0 0 1 6 0"/></svg></span>' +
      '<div><h2 id="reweigh-title">Real weight</h2><p data-rw-sub>Order #' + escapeHtml(order.id) +
        (isNaN(order.declared) ? "" : " · declared " + kg(order.declared)) + "</p></div>" +
      '<button type="button" class="modal-close" data-close aria-label="Close">✕</button>' +
    "</div>" +
    '<form method="post" novalidate>' +
      '<div class="field">' +
        '<label class="label" for="rw-actual">Measured weight *</label>' +
        '<div class="input-wrap"><input class="input white" id="rw-actual" name="actual_weight_kg" inputmode="decimal" required><span class="suffix">kg</span></div>' +
      "</div>" +
      '<div class="form-actions modal-actions">' +
        '<button type="button" class="btn btn-ghost" data-close>Cancel</button>' +
        '<button type="submit" class="btn btn-primary">Submit weight</button>' +
      "</div>" +
    "</form>";
  document.body.appendChild(dialog);

  var form = dialog.querySelector("form");
  var input = dialog.querySelector("#rw-actual");
  var submitBtn = form.querySelector('[type="submit"]');
  var V = window.RelayValidation;

  function open() {
    if (V) { V.clearError(input); }
    input.value = "";
    if (dialog.showModal) { dialog.showModal(); } else { dialog.setAttribute("open", ""); }
    input.focus();
  }
  function close() {
    if (dialog.close) { dialog.close(); } else { dialog.removeAttribute("open"); }
  }
  Array.prototype.forEach.call(dialog.querySelectorAll("[data-close]"), function (b) { b.addEventListener("click", close); });
  dialog.addEventListener("click", function (e) { if (e.target === dialog) { close(); } });
  openBtn.addEventListener("click", open);

  function fieldError(message) {
    if (V) { V.clearError(input); V.showError(input, message); }
    input.focus();
  }

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    var actual = num(input.value);
    if (input.value.trim() === "") { return fieldError("Required field — please fill it in"); }
    if (isNaN(actual) || actual <= 0) { return fieldError("Enter a weight greater than 0"); }
    if (actual > 3500) { return fieldError("Measured weight must be between 0 and 3500 kg"); }

    if (!API) { close(); showLocal(actual); return; }

    submitBtn.disabled = true;
    call("post", URL_REWEIGH, { action: "submit", order_id: Number(order.id), actual_weight_kg: actual })
      .then(function (state) { close(); show(state, true); })
      .catch(function (err) { fieldError(err.message); })
      .then(function () { submitBtn.disabled = false; });
  });

  /* ---------- result ---------- */
  function showConfirmed(actual, declared) {
    setBadge("badge-green", "✓ Weight confirmed");
    result.innerHTML = '<p class="note note-green mt-12 text-sm">The parcel weighs ' + kg(actual) +
      ", within the declared " + kg(declared) + ". You can continue the delivery.</p>";
  }

  // lines = { weightDiff, km, rateKm, distance, fee }
  function showRto(actual, declared, lines, footer) {
    result.innerHTML =
      '<div class="rto-box" role="alert">' +
        '<strong class="title">Stop the delivery — order on hold (Return to Origin)</strong>' +
        "<span>Measured " + kg(actual) + " vs declared " + kg(declared) +
          " (+" + kg(actual - declared) + "). The client has been asked to pay the difference.</span>" +
        '<ul class="price-lines">' +
          "<li><span>Price difference (new weight)</span><span>" + euro(lines.weightDiff) + "</span></li>" +
          "<li><span>Distance origin → destination: " + lines.km + " km × " + euro(lines.rateKm) + "</span><span>" + euro(lines.distance) + "</span></li>" +
          '<li class="total"><span>Amount due by the client</span><span>' + euro(lines.fee) + "</span></li>" +
        "</ul>" +
        '<small class="text-muted">' + footer + "</small>" +
      "</div>";
  }

  // The order as the server has it (api/reweigh.php)
  function show(state, justSubmitted) {
    order.status = state.status;
    order.declared = state.declared_weight_kg;
    slot.querySelector("[data-rw-declared]").textContent = kg(state.declared_weight_kg);
    dialog.querySelector("[data-rw-sub]").textContent = "Order #" + order.id + " · declared " + kg(state.declared_weight_kg);

    if (state.actual_weight_kg === null) {
      if (!state.can_reweigh) { notAllowed(); }
      return;
    }
    openBtn.disabled = true;
    slot.querySelector("[data-rw-actual]").textContent = kg(state.actual_weight_kg);

    if (!state.rto) {
      showConfirmed(state.actual_weight_kg, state.declared_weight_kg);
      if (justSubmitted) {
        slot.dispatchEvent(new CustomEvent("relay:reweighed", { bubbles: true,
          detail: { order: order.id, declared: state.declared_weight_kg, actual: state.actual_weight_kg } }));
      }
      return;
    }

    var b = state.breakdown;
    var lines = { weightDiff: b.price_difference, km: b.return_distance_km, rateKm: b.rate_km,
                  distance: b.return_fee, fee: state.amount_due };
    if (state.status === "rto_hold") {
      var paid = state.payment && state.payment.status === "succeeded";
      setBadge(paid ? "badge-amber" : "badge-red", paid ? "RTO hold • paid" : "RTO hold");
      showRto(state.actual_weight_kg, state.declared_weight_kg, lines, paid
        ? "The client has paid. The order is released as soon as the client chooses to deliver or return it."
        : "The order is released once the client pays.");
    } else {
      // released after the payment
      var back = state.rto_outcome === "return";
      setBadge("badge-green", back ? "Paid • return to origin" : "Paid • deliver");
      result.innerHTML = '<p class="note note-green mt-12 text-sm">The client paid ' + euro(state.amount_due) + ". " +
        (back ? "Take the parcel back to the origin address." : "You can continue the delivery.") + "</p>";
    }
    if (justSubmitted) {
      slot.dispatchEvent(new CustomEvent("relay:rto", { bubbles: true,
        detail: { order: order.id, declared: state.declared_weight_kg, actual: state.actual_weight_kg, fee: state.amount_due } }));
    }
  }

  // Without the API: same maths as ReweightService, default rates
  function showLocal(actual) {
    slot.querySelector("[data-rw-actual]").textContent = kg(actual);

    if (actual <= order.declared) {
      showConfirmed(actual, order.declared);
      slot.dispatchEvent(new CustomEvent("relay:reweighed", { bubbles: true, detail: { order: order.id, declared: order.declared, actual: actual } }));
      return;
    }

    var volumetric = order.volume * 200;
    var before = Math.max(order.declared, volumetric) * RATES.kg;
    var after = Math.max(actual, volumetric) * RATES.kg;
    var weightDiff = Math.max(0, after - before);
    var distance = order.km * RATES.km;
    var fee = weightDiff + distance;

    order.status = "rto_hold";
    openBtn.disabled = true;
    setBadge("badge-red", "RTO hold");
    showRto(actual, order.declared, { weightDiff: weightDiff, km: order.km, rateKm: RATES.km, distance: distance, fee: fee },
      "The order is released once the client pays.");

    slot.dispatchEvent(new CustomEvent("relay:rto", {
      bubbles: true,
      detail: { order: order.id, declared: order.declared, actual: actual, fee: Number(fee.toFixed(2)) }
    }));
  }

  // With the API, start from what the server knows about this order
  if (API) {
    call("get", URL_REWEIGH + "?order_id=" + encodeURIComponent(order.id))
      .then(function (state) { show(state, false); })
      .catch(function (err) {
        result.innerHTML = '<p class="note note-blue mt-12 text-sm">' + escapeHtml(err.message) + "</p>";
      });
  }
})();
