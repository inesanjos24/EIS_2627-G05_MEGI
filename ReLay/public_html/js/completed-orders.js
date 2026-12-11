/* js/completed-orders.js
 *  "Completed orders" page of the courier (courier-completed-orders.html)


   */
(function () {
  "use strict";

  var body = document.getElementById("completed-body");
  if (!body || !window.RelayAPI) { return; }

  var dialog = document.getElementById("details-dialog");
  var details = dialog.querySelector("[data-details-body]");
  var orders = [];

  /* helpers */
  function escapeHtml(text) {
    return String(text == null ? "" : text).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function number(n) { return String(Math.round(Number(n) * 1000) / 1000); }

  function date(value, withTime) {          // "2026-10-02 11:05:00" → "02/10/2026" (• 11:05)
    if (!value) { return "—"; }
    var p = String(value).split(/[- :]/);
    return p[2] + "/" + p[1] + "/" + p[0] + (withTime ? " • " + p[3] + ":" + p[4] : "");
  }

  function coords(point) { return Number(point.lat).toFixed(4) + ", " + Number(point.lng).toFixed(4); }

  function kpi(name, text) { document.querySelector('[data-kpi="' + name + '"]').textContent = text; }

  var STATUS = {
    completed: '<span class="badge badge-green">Completed</span>',
    cancelled: '<span class="badge badge-red">Cancelled</span>',
    returned:  '<span class="badge badge-amber">Returned</span>'
  };

  function podName(o) {
    return o.epod ? (o.epod.type === "photo" ? "Photo" : "Signature") : "—";
  }

  /* 1. KPIs */
  function renderKpis(k) {
    kpi("completed", k.completed);
    kpi("completed-sub", k.last_completed ? "Last on " + date(k.last_completed) : "No deliveries yet");
    kpi("rate", k.success_rate === null ? "—" : k.success_rate + "%");
    kpi("rate-sub", k.completed + " completed • " + k.cancelled + " cancelled");
    kpi("km", number(k.distance_km) + " km");
    kpi("km-sub", "Average " + number(k.average_km) + " km per delivery");
    kpi("failed", k.failed_attempts);
    kpi("failed-sub", k.failed_attempts ? "Delivery attempts that failed" : "No failed attempts");
  }

  /* 2. Table */
  function renderTable() {
    body.innerHTML = orders.length ? orders.map(function (o) {
      return "<tr><td>#" + o.id + "</td><td>" + date(o.closed_at) + "</td>" +
        "<td>" + escapeHtml(o.destination.name) + "</td><td>" + escapeHtml(o.client) + "</td>" +
        "<td>" + podName(o) + "</td><td>" + (STATUS[o.status] || escapeHtml(o.status)) + "</td>" +
        '<td><a href="#details-dialog" class="link" data-view="' + o.id + '">View →</a></td></tr>';
    }).join("") : '<tr><td colspan="7">You have no completed orders yet.</td></tr>';
  }

  /* 3. "View" pop-up with all the data of the order */
  function steps(o) {
    var names = ["Pending", "Initiated", "In Progress", o.status === "completed" ? "Completed" : "Cancelled"];
    return '<div class="steps" style="grid-template-columns: repeat(4, 1fr)">' + names.map(function (n, i) {
      var cls = i < 3 || o.status === "completed" ? "done" : "cancelled";
      return '<span class="' + cls + '">' + n + "</span>";
    }).join("") + "</div>";
  }

  function products(o) {
    if (!o.products.length) { return "<p class=\"text-13\">No products recorded.</p>"; }
    var qty = 0;
    var lines = o.products.map(function (p) {
      qty += p.qty;
      return '<li><span class="qty">' + p.qty + "×</span>" +
        '<span class="what"><strong>' + escapeHtml(p.description) + "</strong><small>" +
        escapeHtml(p.category) + " • " + escapeHtml(p.ref) + "</small></span>" +
        '<span class="meta">' + number(p.weight_kg) + " kg • " + number(p.volume_m3) + " m³</span></li>";
    }).join("");
    return '<ul class="item-list">' + lines +
      '<li class="total"><span>Total</span><span>' + qty + (qty === 1 ? " item" : " items") + " • " +
      number(o.weight_kg) + " kg • " + number(o.volume_m3) + " m³</span></li></ul>";
  }

  function proof(o) {
    if (!o.epod) {
      return '<p class="note note-amber">No proof of delivery: the order was ' + escapeHtml(o.status) + ".</p>";
    }
    var file = o.epod.has_photo ? "photo" : "signature";
    var url = "api/deliveries.php?order_id=" + o.id + "&file=" + file;
    return '<div class="epod-box">' +
      '<span class="epod-thumb" style="overflow: hidden; background: #fff">' +
        '<img src="' + url + '" alt="' + (file === "photo" ? "Delivery photo" : "Client signature") + ' of order ' + o.id +
        '" style="width: 100%; height: 100%; object-fit: contain"></span>' +
      "<div><strong>" + (file === "photo" ? "Delivery photo" : "Digital signature") + "</strong>" +
      "<small>Submitted " + date(o.epod.submitted_at, true) + "</small>" +
      '<a class="link" href="' + url + '" target="_blank" rel="noopener">View full size</a></div></div>';
  }

  function openDetails(id) {
    var o = orders.filter(function (x) { return x.id === id; })[0];
    if (!o) { return; }
    details.innerHTML =
      '<div class="oc-head"><h3>Order #' + o.id + "</h3>" +
        (o.status === "completed" ? '<span class="badge badge-green">✓ Completed</span>' : STATUS[o.status]) + "</div>" +
      steps(o) +
      '<dl class="detail-grid">' +
        "<div><dt>Origin</dt><dd>" + escapeHtml(o.origin.name) + " • " + coords(o.origin) + "</dd></div>" +
        "<div><dt>Destination</dt><dd>" + escapeHtml(o.destination.name) + " • " + coords(o.destination) + "</dd></div>" +
        "<div><dt>Client</dt><dd>" + escapeHtml(o.client) + "</dd></div>" +
        "<div><dt>Vehicle</dt><dd>" + escapeHtml(o.vehicle || "—") + "</dd></div>" +
        "<div><dt>Ordered on</dt><dd>" + date(o.created_at, true) + "</dd></div>" +
        "<div><dt>" + (o.status === "completed" ? "Delivered on" : "Closed on") + "</dt><dd>" + date(o.closed_at, true) + "</dd></div>" +
        "<div><dt>Distance</dt><dd>" + number(o.distance_km) + " km</dd></div>" +
      "</dl>" +
      "<div><h4>Products in this order</h4>" + products(o) + "</div>" +
      "<div><h4>Proof of delivery (e-POD)</h4>" + proof(o) + "</div>";
    if (dialog.showModal) { dialog.showModal(); } else { dialog.setAttribute("open", ""); }
  }

  body.addEventListener("click", function (e) {
    var link = e.target.closest("[data-view]");
    if (!link) { return; }
    e.preventDefault();
    openDetails(Number(link.getAttribute("data-view")));
  });

  dialog.querySelector("[data-close]").addEventListener("click", function () {
    if (dialog.close) { dialog.close(); } else { dialog.removeAttribute("open"); }
  });

  /* START */
  RelayAPI.get("api/deliveries.php").then(function (res) {
    orders = res.data.orders;
    renderKpis(res.data.kpis);
    renderTable();
  }).catch(function (err) {
    body.innerHTML = '<tr><td colspan="7">' + escapeHtml(err.message) + "</td></tr>";
  });
})();