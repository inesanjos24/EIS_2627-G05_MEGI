(function () {
  "use strict";

  var API = "api/payments.php";
  var D = window.RelayData || { clientOrders: [] };

  function $(sel, root) { return (root || document).querySelector(sel); }

  var confirmBox = $("#pay-confirm");
  var successBox = $("#pay-success");
  var failedBox = $("#pay-failed");
  if (!confirmBox) { return; }

  var onServer = /^https?:$/.test(window.location.protocol);
  var current = null;   // { orderId, type, quote }

  function esc(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : String(text);
    return div.innerHTML;
  }
  function euro(n) { return Number(n).toFixed(2) + " €"; }
  function num(n, d) { return String(parseFloat(Number(n).toFixed(d))); }
  function kg1(n) { return Number(n).toFixed(1); }
  function coords(p) { return (p.lat.toFixed(4) + ", " + p.lng.toFixed(4)).replace(/-/g, "−"); }
  function place(p) { return (p.name ? esc(p.name) + " " : "") + "(" + esc(coords(p)) + ")"; }
  function line(label, value) { return "<div><dt>" + label + "</dt><dd>" + value + "</dd></div>"; }

  function open(dialog) {
    [confirmBox, successBox, failedBox].forEach(function (d) { if (d && d !== dialog && d.open) { d.close(); } });
    if (dialog.showModal) { if (!dialog.open) { dialog.showModal(); } } else { dialog.setAttribute("open", ""); }
  }

  function call(method, url, body) {
    return fetch(url, {
      method: method,
      credentials: "same-origin",
      headers: body ? { "Content-Type": "application/json", "Accept": "application/json" } : { "Accept": "application/json" },
      body: body ? JSON.stringify(body) : undefined
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) {
        if (!res.ok || !("data" in json)) {
          var err = new Error(json.error || "The server did not answer (HTTP " + res.status + ").");
          err.status = res.status;
          throw err;
        }
        return json.data;
      });
    });
  }

  function syncOrders() {
    if (!onServer) { return; }
    call("GET", API).then(function (data) {
      var unpaid = {};
      var onHold = {};
      data.unpaid.forEach(function (u) {
        if (u.type === "order") { unpaid[u.order_id] = true; } else { onHold[u.order_id] = u; }
      });
      D.clientOrders.forEach(function (o) {
        var rto = onHold[o.id];
        if (rto) {
          o.status = "rto_hold";
          o.declaredKg = rto.declared_weight_kg;
          o.measuredKg = rto.actual_weight_kg;
          o.rtoAmount = rto.amount;
          return;
        }
        if (o.status !== "pending") { return; }
        if (unpaid[o.id]) { o.paid = false; } else if (data.paid.indexOf(o.id) !== -1) { o.paid = true; }
      });
      document.dispatchEvent(new CustomEvent("relay:orders-changed"));
    }).catch(function () { /* not signed in or no database: keep js/data.js */ });
  }

  var goBtn = $("[data-pay-go]", confirmBox);
  var errorBox = $("[data-pay-error]", confirmBox);

  function showError(message) {
    errorBox.textContent = message;
    errorBox.hidden = false;
  }
  
var NOTE_ORDER = "You will be redirected to MockGateway to pay. Couriers only see the order after the payment is confirmed.";
  var NOTE_RTO = "The parcel weighs more than declared, so the delivery is on hold. You will be redirected to MockGateway. " +
                 "After the payment, the order is released: delivered or returned to the origin.";

  function setMode(type, orderId) {
    var rto = type === "rto_fee";
    $("#pay-confirm-title").textContent = rto ? "Pay RTO fee" : "Confirm and pay";
    $("[data-pay-sub]", confirmBox).textContent = "Order #" + orderId + (rto ? " • On hold (RTO)" : "");
    $("[data-pay-price] h3", confirmBox).textContent = rto ? "Amount due" : "Price";
    $("[data-pay-note]", confirmBox).textContent = rto ? NOTE_RTO : NOTE_ORDER;
  }
  
  function fillQuote(q) {
    var rto = q.type === "rto_fee";
    var b = q.breakdown;
    var items = q.items + (q.items === 1 ? " item" : " items");
    $("[data-pay-summary]", confirmBox).innerHTML =
      line("Origin", place(q.origin)) +
      line("Destination", place(q.dest)) +
      (rto
        ? line("Products", items + " • " + num(q.volume_m3, 3) + " m³") +
          line("Weight", "Declared " + kg1(q.weight_kg) + " kg • Measured " + kg1(q.actual_weight_kg) + " kg")
        : line("Products", items + " • " + num(q.weight_kg, 2) + " kg • " + Number(q.volume_m3).toFixed(3) + " m³")) +
      line("Distance", num(q.distance_km, 2) + " km");

    $("[data-pay-breakdown]", confirmBox).innerHTML = rto
      ? line("Weight difference • (" + kg1(b.new_chargeable_kg) + " − " + kg1(b.old_chargeable_kg) + ") kg × " +
             Number(b.rate_kg).toFixed(2) + " €/kg", euro(b.weight_cost)) +
        line("Return distance • " + num(b.return_km, 2) + " km × " + Number(b.rate_km).toFixed(2) + " €/km", euro(b.return_fee))
      : line("Base fee", euro(b.fee_base)) +
        line("Distance • " + num(q.distance_km, 2) + " km × " + Number(b.rate_km).toFixed(2) + " €/km", euro(b.distance_cost)) +
        line("Charged weight • " + num(b.chargeable_weight_kg, 2) + " kg × " + Number(b.rate_kg).toFixed(2) + " €/kg", euro(b.weight_cost));
    $("[data-pay-total]", confirmBox).textContent = euro(q.amount);
    goBtn.textContent = "Pay " + euro(q.amount);
    goBtn.disabled = false;
  }

  function openConfirm(orderId, type) {
    current = { orderId: Number(orderId), type: type || "order", quote: null };
    errorBox.hidden = true;
    goBtn.disabled = true;
    goBtn.textContent = "Pay";
    setMode(current.type, current.orderId);
    $("[data-pay-summary]", confirmBox).innerHTML = "";
    $("[data-pay-breakdown]", confirmBox).innerHTML = line("Loading the price…", "");
    $("[data-pay-total]", confirmBox).textContent = "–";
    open(confirmBox);

    if (!onServer) {
      showError("Payments need the PHP server: open the page through XAMPP (http://localhost/ReLay/).");
      return;
    }
    call("GET", API + "?order_id=" + current.orderId + "&type=" + encodeURIComponent(current.type))
      .then(function (q) { current.quote = q; fillQuote(q); })
      .catch(function (err) {
        $("[data-pay-breakdown]", confirmBox).innerHTML = "";
        showError(err.status === 401 ? "Sign in again to pay this order." : err.message);
      });
  }

  goBtn.addEventListener("click", function () {
    if (!current || !current.quote) { return; }
    goBtn.disabled = true;
    goBtn.textContent = "Redirecting to MockGateway…";
    errorBox.hidden = true;
    call("POST", API, { action: "start", order_id: current.orderId, type: current.type })
      .then(function (r) {
        if (r.already_paid) {                     // paid meanwhile, e.g. in another tab
          return call("GET", API + "?payment_id=" + r.payment_id).then(showResult);
        }
        window.location.assign(r.payment_url);
      })
      .catch(function (err) {
        showError(err.message);
        goBtn.disabled = false;
        goBtn.textContent = "Pay " + euro(current.quote.amount);
      });
  });

  document.addEventListener("click", function (e) {
    var btn = e.target.closest("[data-pay]");
    if (btn) { openConfirm(btn.getAttribute("data-pay"), btn.getAttribute("data-pay-type") || "order"); }
  });

  function formatDate(iso) {
    if (!iso) { return ""; }
    var d = new Date(iso);
    function two(n) { return (n < 10 ? "0" : "") + n; }
    return two(d.getDate()) + "/" + two(d.getMonth() + 1) + "/" + d.getFullYear() + " at " + two(d.getHours()) + ":" + two(d.getMinutes());
  }

  var LABELS = { pending: "Pending", initiated: "Initiated", in_progress: "In Progress", rto_hold: "On hold",
                 completed: "Completed", returned: "Returned", cancelled: "Cancelled" };

  function showResult(p) {
    var order = D.clientOrders.filter(function (o) { return o.id === p.order_id; })[0];
    current = { orderId: p.order_id, type: p.type, quote: null };

    if (p.status === "succeeded") {
      if (order && p.type === "order") { order.paid = true; }
      if (order && p.type === "rto_fee") { order.status = p.order_status; }
      $("[data-pay-success-sub]", successBox).textContent = "Order #" + p.order_id + " • " + formatDate(p.paid_at);
      $("[data-pay-amount]", successBox).textContent = euro(p.amount);
      $("[data-pay-ref]", successBox).textContent = p.reference || "—";
      $("[data-pay-order-status]", successBox).textContent = LABELS[p.order_status] || p.order_status;
      $("[data-pay-success-note]", successBox).textContent = p.type === "rto_fee"
        ? "The extra amount is paid. The courier can go on with the order."
        : "We're looking for the nearest courier. You'll get an alert when one accepts the order.";
      open(successBox);
      document.dispatchEvent(new CustomEvent("relay:orders-changed"));
      return;
    }
    $("[data-pay-retry]", failedBox).hidden = false;
    $("[data-pay-failed-sub]", failedBox).textContent = "Order #" + p.order_id + " on hold";
    $("[data-pay-failed-note]", failedBox).textContent = p.status === "pending"
      ? "MockGateway has not confirmed the payment yet. If you paid, wait a moment and reload the page."
      : "MockGateway cancelled or declined the payment. The order is saved and stays hidden from couriers until it is paid.";
    open(failedBox);
  }

  $("[data-pay-retry]", failedBox).addEventListener("click", function () {
    if (current) { openConfirm(current.orderId, current.type); }
  });

  function checkReturn() {
    var match = /[?&]payment=([^&#]+)/.exec(window.location.search);
    if (!match) { return; }
    // the id leaves the address bar, so a reload does not show the pop-up again
    window.history.replaceState(null, "", window.location.pathname + window.location.hash);
    if (!/^\d+$/.test(match[1]) || !onServer) {
      $("[data-pay-failed-sub]", failedBox).textContent = "Payment not found";
      $("[data-pay-failed-note]", failedBox).textContent = "We could not find that payment. Check your orders below or try again.";
      $("[data-pay-retry]", failedBox).hidden = true;
      open(failedBox);
      return;
    }
    call("GET", API + "?payment_id=" + match[1]).then(showResult).catch(function (err) {
      $("[data-pay-failed-sub]", failedBox).textContent = "Payment";
      $("[data-pay-failed-note]", failedBox).textContent = err.message;
      $("[data-pay-retry]", failedBox).hidden = true;
      open(failedBox);
    });
  }

  window.RelayPayment = { open: openConfirm };

  syncOrders();
  checkReturn();
})();
