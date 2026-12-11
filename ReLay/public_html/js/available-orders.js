/*
 *  "Available orders" page of the courier (courier-available-orders.html) - WP2

   The page checks the rules first (to help the courier); the server checks them all again.
   */
(function () {
  "use strict";

  var form = document.getElementById("available-form");
  if (!form || !window.RelayAPI) { return; }

  var V = window.RelayValidation;
  var select = document.getElementById("active-vehicle");
  var body = document.getElementById("available-body");
  var routeNote = form.querySelector("[data-route-note]");
  var loadBar = form.querySelector("[data-load] .meter span");
  var loadText = form.querySelector("[data-load-text]");
  var pill = document.querySelector("[data-vehicle-alerts]");
  var buttons = form.querySelectorAll('[type="submit"]');

  var vehicle = null;   // active vehicle: {id, license_plate, type, limit_weight_kg, limit_vol_m3, usable}
  var orders = [];
  var route = null;     // current route of the courier, or null

  /* helpers */
  function escapeHtml(text) {
    return String(text == null ? "" : text).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function number(n) {                // 0.100 → "0.1", 10.5 → "10.5"
    return String(Math.round(Number(n) * 1000) / 1000);
  }

  function selected() {               // the orders whose checkbox is ticked
    var ids = [].map.call(body.querySelectorAll('input[name="orders"]:checked'), function (c) { return Number(c.value); });
    return orders.filter(function (o) { return ids.indexOf(o.id) !== -1; });
  }

  function totals(list) {
    var t = { kg: 0, m3: 0 };
    list.forEach(function (o) { t.kg += o.weight_kg; t.m3 += o.volume_m3; });
    return t;
  }

  /* 1. Active vehicle */
  function renderVehicles(vehicles) {
    var usable = vehicles.filter(function (v) { return v.usable; });
    var active = usable.filter(function (v) { return v.is_active; })[0];

    select.innerHTML = (active ? "" : '<option value="">Choose your vehicle</option>') + usable.map(function (v) {
      return '<option value="' + v.id + '"' + (v.is_active ? " selected" : "") + ">" +
        escapeHtml(v.type + " • " + v.license_plate) + "  (" + number(v.max_weight_kg) + " kg • " + number(v.max_vol_m3) + " m³)</option>";
    }).join("");
    if (!usable.length) {
      select.innerHTML = '<option value="">No approved vehicle</option>';
    }
    select.disabled = usable.length === 0;

    // alerts pill: one alert per expired or expiring certificate (same count as My vehicles)
    var alerts = 0;
    vehicles.forEach(function (v) {
      if (v.status === "pending") { return; }
      if (v.insurance.state !== "valid") { alerts++; }
      if (v.inspection.state !== "valid") { alerts++; }
    });
    if (pill) { pill.textContent = alerts + " alert" + (alerts === 1 ? "" : "s"); }
  }

  select.addEventListener("change", function () {
    if (!select.value) { return; }
    select.disabled = true;
    RelayAPI.put("api/vehicles.php", { vehicle_id: Number(select.value) })
      .then(load)
      .catch(function (err) { V.showAlert(form, "error", "<strong>" + escapeHtml(err.message) + "</strong>"); })
      .then(function () { select.disabled = false; });
  });

  /* 2. Table of available orders */
  function renderOrders() {
    if (!orders.length) {
      body.innerHTML = '<tr><td colspan="5">There are no orders waiting for a courier right now.</td></tr>';
    } else {
      body.innerHTML = orders.map(function (o) {
        return "<tr>" +
          '<td><input class="accent-blue" type="checkbox" name="orders" value="' + o.id + '" aria-label="Select order ' + o.id + '"></td>' +
          "<td>#" + o.id + (o.mine ? ' <span class="badge badge-blue">Assigned to you</span>' : "") + "</td>" +
          "<td>" + escapeHtml(o.origin.name) + " → " + escapeHtml(o.destination.name) + "</td>" +
          "<td>" + o.items + (o.items === 1 ? " item" : " items") + "</td>" +
          "<td>" + number(o.weight_kg) + " kg • " + number(o.volume_m3) + " m³</td>" +
          "</tr>";
      }).join("");
    }

    // single active task rule: with a route running, nothing new can be taken
    if (route) {
      routeNote.innerHTML = "You already have a route (" + route.stops.length + (route.stops.length === 1 ? " order" : " orders") +
        ", " + (route.status === "planned" ? "not started" : "in progress") + "). Finish it in " +
        '<a class="link" href="courier-active-order.html">Active order</a> before taking new orders.';
    }
    routeNote.hidden = !route;
    [].forEach.call(buttons, function (b) { b.disabled = !!route; });
    updateLoad();
  }

  /* 3. Load of the selected orders vs the limits of the vehicle */
  function updateLoad() {
    var list = selected();
    if (!vehicle) {
      loadBar.style.width = "0";
      loadText.textContent = "Choose your active vehicle to see how much it can carry.";
      return;
    }
    var t = totals(list);
    var used = Math.max(t.kg / vehicle.limit_weight_kg, t.m3 / vehicle.limit_vol_m3);
    loadBar.style.width = Math.min(used * 100, 100) + "%";
    loadBar.style.background = used > 1 ? "var(--red)" : used > 0.8 ? "var(--amber)" : "var(--green)";
    loadText.textContent = list.length
      ? list.length + (list.length === 1 ? " order" : " orders") + ": " + number(t.kg) + " kg • " + number(t.m3) +
        " m³ of " + number(vehicle.limit_weight_kg) + " kg • " + number(vehicle.limit_vol_m3) + " m³ (" + vehicle.type + ")"
      : "Select orders to see the load. Your " + vehicle.type + " carries at most " +
        number(vehicle.limit_weight_kg) + " kg and " + number(vehicle.limit_vol_m3) + " m³.";
  }

  body.addEventListener("change", updateLoad);

  /* 4. Accept / Consolidate: rules on the page (validation.js), then POST */
  V.addRule(form, function (submitter) {
    var action = submitter ? submitter.value : "accept";
    var list = selected();
    if (route) { return [{ message: "Finish your current route before starting a new one." }]; }
    if (!vehicle || !vehicle.usable) { return [{ message: "Choose your active vehicle first." }]; }
    if (!list.length) { return [{ message: "Select at least one order." }]; }
    if (action === "accept" && list.length > 1) {
      return [{ message: "You can only accept one order at a time. Select one order, or use “Consolidate selected into a route”." }];
    }
    if (action === "consolidate" && list.length < 2) {
      return [{ message: "Select at least two orders to consolidate them into one route." }];
    }
    var t = totals(list);
    if (t.kg > vehicle.limit_weight_kg || t.m3 > vehicle.limit_vol_m3) {
      return [{ message: "These orders weigh " + number(t.kg) + " kg and take " + number(t.m3) + " m³, but a " + vehicle.type +
        " carries at most " + number(vehicle.limit_weight_kg) + " kg and " + number(vehicle.limit_vol_m3) + " m³. Remove some orders." }];
    }
    return [];
  });

  form.addEventListener("relay:valid", function (e) {
    e.detail.message = null;                       // the answer of the server decides the message
    var ids = selected().map(function (o) { return o.id; });
    [].forEach.call(buttons, function (b) { b.disabled = true; });

    RelayAPI.post("api/routes.php", { order_ids: ids }).then(function (res) {
      var r = res.data;
      V.showAlert(form, "success", "<strong>✓</strong> " + (ids.length === 1
        ? "Order #" + ids[0] + " accepted."
        : "Orders #" + ids.join(", #") + " consolidated into one route with " + r.stops.length + " stops (" + number(r.distance_km) + " km).") +
        ' <a class="link" href="courier-active-order.html">Go to Active order →</a>');
      return load();
    }).catch(function (err) {
      V.showAlert(form, "error", "<strong>" + escapeHtml(err.message) + "</strong>");
      return load();                                // the list may have changed (another courier took an order)
    });
  });

  /* START: the three GETs at the same time */
  function load() {
    return Promise.all([
      RelayAPI.get("api/vehicles.php"),
      RelayAPI.get("api/available-orders.php"),
      RelayAPI.get("api/routes.php")
    ]).then(function (res) {
      renderVehicles(res[0].data || []);
      vehicle = res[1].data.vehicle;
      orders = res[1].data.orders || [];
      route = res[2].data;
      renderOrders();
    }).catch(function (err) {
      body.innerHTML = '<tr><td colspan="5">' + escapeHtml(err.message) + "</td></tr>";
    });
  }

  load();
})();

