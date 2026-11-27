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
     (new weight charge − old weight charge) + distance × rate per km.

   Sprint 2, phase A: the calculation runs here with the default
   rates so the flow can be shown. When the API is ready, the form
   posts to api/reweigh.php and ReweightService does the maths on
   the server; this file only shows the answer.

   Events for the page owner:
     relay:rto        detail = { order, declared, actual, fee }
     relay:reweighed  detail = { order, declared, actual }  (no change)
   ========================================================= */
(function () {
  "use strict";

  var slot = document.getElementById("reweigh-slot");
  if (!slot) { return; }

  var RATES = { base: 2.5, km: 0.4, kg: 0.3 };   // replaced by api/settings.php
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
  if (!order.id || isNaN(order.declared)) { return; }

  /* ---------- card shown in the slot ---------- */
  slot.innerHTML =
    '<section class="card reweigh-card">' +
      '<div class="card-head"><h2 class="card-title">Parcel weight check</h2>' +
        '<span class="badge badge-blue" data-rw-badge>Not checked</span></div>' +
      '<p class="card-sub">Weigh the parcel at pickup. If it is heavier than the client declared, the order is put on hold (Return to Origin).</p>' +
      '<div class="weights">' +
        '<div class="tile">Declared weight<strong>' + kg(order.declared) + "</strong></div>" +
        '<div class="tile">Measured weight<strong data-rw-actual>—</strong></div>' +
      "</div>" +
      '<button type="button" class="btn btn-primary" data-rw-open>Enter real weight</button>' +
      '<div data-rw-result aria-live="polite"></div>' +
    "</section>";

  var openBtn = slot.querySelector("[data-rw-open]");
  var result = slot.querySelector("[data-rw-result]");
  var badge = slot.querySelector("[data-rw-badge]");

  function canReweigh() { return ALLOWED.indexOf(order.status) !== -1; }
  if (!canReweigh()) {
    openBtn.disabled = true;
    result.innerHTML = '<p class="note note-blue mt-12 text-sm">The weight can only be checked while the order is Initiated or In Progress.</p>';
  }

  /* ---------- pop-up ---------- */
  var dialog = document.createElement("dialog");
  dialog.className = "modal modal-sm";
  dialog.id = "reweigh-dialog";
  dialog.setAttribute("aria-labelledby", "reweigh-title");
  dialog.innerHTML =
    '<div class="modal-head">' +
      '<span class="modal-icon amber" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7h12l2 13H4z"/><path d="M9 7a3 3 0 0 1 6 0"/></svg></span>' +
      '<div><h2 id="reweigh-title">Real weight</h2><p>Order #' + escapeHtml(order.id) + " · declared " + kg(order.declared) + "</p></div>" +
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
    close();
    apply(actual);
  });

  /* ---------- result ---------- */
  function apply(actual) {
    slot.querySelector("[data-rw-actual]").textContent = kg(actual);

    if (actual <= order.declared) {
      badge.className = "badge badge-green";
      badge.textContent = "✓ Weight confirmed";
      result.innerHTML = '<p class="note note-green mt-12 text-sm">The parcel weighs ' + kg(actual) +
        ", within the declared " + kg(order.declared) + ". You can continue the delivery.</p>";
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
    badge.className = "badge badge-red";
    badge.textContent = "RTO hold";
    result.innerHTML =
      '<div class="rto-box" role="alert">' +
        '<strong class="title">Stop the delivery — order on hold (Return to Origin)</strong>' +
        "<span>Measured " + kg(actual) + " vs declared " + kg(order.declared) +
          " (+" + kg(actual - order.declared) + "). The client has been asked to pay the difference.</span>" +
        '<ul class="price-lines">' +
          "<li><span>Weight charge difference</span><span>" + euro(weightDiff) + "</span></li>" +
          "<li><span>Distance origin → destination: " + order.km + " km × " + euro(RATES.km) + "</span><span>" + euro(distance) + "</span></li>" +
          '<li class="total"><span>Amount due by the client</span><span>' + euro(fee) + "</span></li>" +
        "</ul>" +
        '<small class="text-muted">The order is released once the client pays.</small>' +
      "</div>";

    slot.dispatchEvent(new CustomEvent("relay:rto", {
      bubbles: true,
      detail: { order: order.id, declared: order.declared, actual: actual, fee: Number(fee.toFixed(2)) }
    }));
  }
})();
