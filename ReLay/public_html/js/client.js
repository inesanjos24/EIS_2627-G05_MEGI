/* js/client.js — client area: client-orders, client-products, client-profile, client-edit-profile
   Everything comes from the database through js/api.js:
     api/orders.php, api/products.php, api/profile.php, api/settings.php,
     api/location-requests.php and api/alerts.php (number of new alerts) */
(function () {
  "use strict";

  var V = window.RelayValidation;
  var API = window.RelayAPI;
  if (!V || !API) { return; }

  // the client's orders and products, filled by the API; js/payment.js reads the same lists
  var D = window.RelayData = { clientOrders: [], clientProducts: [] };

  // The client pages are only for clients: any other account goes back to its own area
  API.get("api/auth.php").then(function (res) {
    var me = res && res.data;
    if (!me) { window.location.replace("login.html"); }
    else if (me.role !== "client") { window.location.replace(me.home); }
  }).catch(function () { /* api.js already sends a 401 to the login page */ });

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function esc(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : text;
    return div.innerHTML;
  }

  function fmt(n, decimals) { return String(parseFloat(Number(n).toFixed(decimals))); }
  function kg(n) { return fmt(n, 2) + " kg"; }
  function m3(n) { return Number(n).toFixed(3) + " m³"; }

  function coords(p) { return (p.lat.toFixed(4) + ", " + p.lng.toFixed(4)).replace(/-/g, "−"); }

  // a deleted product is no longer in the list, but the orders still carry its data
  function product(ref) {
    var p = D.clientProducts.filter(function (x) { return x.ref === ref; })[0];
    if (p) { return p; }
    for (var i = 0; i < D.clientOrders.length; i++) {
      var it = D.clientOrders[i].items.filter(function (x) { return x.ref === ref && x.description; })[0];
      if (it) { return it; }
    }
    return null;
  }

  function findOrder(id) {
    return D.clientOrders.filter(function (o) { return o.id === Number(id); })[0] || null;
  }

  function totals(order) {
    var t = { items: 0, kg: 0, m3: 0 };
    order.items.forEach(function (it) {
      var p = product(it.ref);
      if (!p) { return; }
      t.items += it.qty;
      t.kg += it.qty * p.weight_kg;
      t.m3 += it.qty * p.volume_m3;
    });
    return t;
  }

  function totalsText(t) {
    return t.items + (t.items === 1 ? " item" : " items") + " · " + kg(t.kg) + " · " + m3(t.m3);
  }

  function isActive(o) { return ["pending", "initiated", "in_progress", "rto_hold"].indexOf(o.status) !== -1; }
  // WP1: a pending order is hidden from couriers until it is paid (orders.paid_at)
  function awaitingPayment(o) { return o.status === "pending" && o.paid === false; }

  // in how many orders a product appears (the server counts them, also the closed ones)
  function timesUsed(p) { return p.orders || 0; }
  function inActiveOrders(ref) {
    return D.clientOrders.filter(function (o) {
      return isActive(o) && o.items.some(function (it) { return it.ref === ref; });
    }).length;
  }

  // field errors of a 422 answer next to the inputs, and the message at the bottom of the form
  function serverErrors(form, err) {
    if (err.fields) {
      Object.keys(err.fields).forEach(function (name) {
        var input = form.elements[name];
        if (input) { V.clearError(input); V.showError(input, err.fields[name]); }
      });
    }
    V.showAlert(form, "error", "<strong>" + esc(err.message) + "</strong>");
  }

  var STATUS = {
    pending:     { badge: "badge-gray",  label: "Pending" },
    initiated:   { badge: "badge-green", label: "✓ Initiated" },
    in_progress: { badge: "badge-blue",  label: "● In Progress" },
    rto_hold:    { badge: "badge-red",   label: "On hold" },
    completed:   { badge: "badge-green", label: "Completed" },
    cancelled:   { badge: "badge-red",   label: "Cancelled" },
    returned:    { badge: "badge-gray",  label: "Returned" }
  };

  function badge(o) {
    if (awaitingPayment(o)) { return '<span class="badge badge-amber">Pending • awaiting payment</span>'; }
    var s = STATUS[o.status];
    return '<span class="badge ' + s.badge + '">' + s.label + "</span>";
  }

  function steps(o) {
    var cls = {
      pending:     ["current", "", "", ""],
      initiated:   ["done", "current", "", ""],
      in_progress: ["done", "done", "current", ""],
      rto_hold:    ["done", "done", "cancelled", ""],
      completed:   ["done", "done", "done", "done"],
      cancelled:   ["failed", "failed", "failed", "cancelled"],
      returned:    ["done", "done", "done", "cancelled"]
    }[o.status];
    var last = o.status === "cancelled" ? "Cancelled" : o.status === "returned" ? "Returned" : "Completed";
    return '<div class="steps steps-4" aria-label="Order status: ' + STATUS[o.status].label.replace(/[✓●] /, "") + '">' +
      '<span class="' + cls[0] + '">Pending</span>' +
      '<span class="' + cls[1] + '">Initiated</span>' +
      '<span class="' + cls[2] + '">' + (o.status === "rto_hold" ? "On hold" : "In Progress") + "</span>" +
      '<span class="' + cls[3] + '">' + last + "</span></div>";
  }

  function detail(label, value) {
    return "<div><dt>" + label + "</dt><dd>" + value + "</dd></div>";
  }

  function place(p) { return esc(coords(p)) + (p.name && p.name !== "Selected point" ? " (" + esc(p.name) + ")" : ""); }

  function renderKpis() {
    var orders = D.clientOrders;
    var active = orders.filter(isActive);
    var completed = orders.filter(function (o) { return o.status === "completed"; });
    var cancelled = orders.filter(function (o) { return o.status === "cancelled"; });
    var waiting = active.filter(function (o) { return !o.courier && !awaitingPayment(o); }).length;
    var products = D.clientProducts;
    var w = products.reduce(function (s, p) { return s + p.weight_kg; }, 0);
    var v = products.reduce(function (s, p) { return s + p.volume_m3; }, 0);
    var used = products.filter(function (p) { return timesUsed(p) > 0; }).length;
    var usedActive = products.filter(function (p) { return inActiveOrders(p.ref) > 0; }).length;

    var values = {
      "active": active.length,
      "active-sub": waiting ? waiting + " waiting for a courier" : "All have a courier",
      "completed": completed.length,
      "completed-sub": "All with proof of delivery",
      "cancelled": cancelled.length,
      "cancelled-sub": cancelled.length ? "Last on " + cancelled[0].closed_at.split(" ")[0] : "None so far",
      "products": products.length,
      "products-sub": products.length ? "Last added on " + products[products.length - 1].created_at : "No products yet",
      "weight": kg(w),
      "weight-sub": products.length ? "Average " + kg(w / products.length) + " per product" : "—",
      "volume": m3(v),
      "volume-sub": products.length ? "Average " + m3(v / products.length) + " per product" : "—",
      "used": used,
      "used-sub": usedActive + " in active orders",
      "count-products": products.length + (products.length === 1 ? " product" : " products")
    };
    $all("[data-kpi]").forEach(function (el) {
      var key = el.getAttribute("data-kpi");
      if (key in values) { el.textContent = values[key]; }
    });
  }

  function orderCard(o) {
    var t = totals(o);
    var track = o.status === "in_progress"
      ? '<button type="button" class="btn btn-primary" data-track="' + o.id + '">⌖ Track order</button>'
      : awaitingPayment(o)
        ? '<button type="button" class="btn btn-primary" data-pay="' + o.id + '">Pay now</button>'
        : o.status === "rto_hold"
          ? '<button type="button" class="btn btn-primary" data-pay="' + o.id + '" data-pay-type="rto_fee">Pay RTO fee</button>'
          : "";
    var courier = o.courier ? esc(o.courier)
      : awaitingPayment(o) ? "Hidden from couriers until paid" : "Waiting for a courier";
    return '<article class="order-card" id="order-' + o.id + '">' +
      '<div class="oc-head"><h3>Order #' + o.id + "</h3>" + badge(o) + "</div>" +
      steps(o) +
      '<dl class="detail-grid">' +
        detail("Origin", place(o.origin)) +
        detail("Destination", place(o.dest)) +
        detail("Courier", courier) +
        detail("Vehicle", o.vehicle ? esc(o.vehicle) : "—") +
        detail("Products", totalsText(t)) +
        (o.status === "rto_hold" && o.measuredKg
          ? detail("Measured weight", Number(o.measuredKg).toFixed(1) + " kg (declared " + Number(o.declaredKg).toFixed(1) + " kg)")
          : detail("Last update", esc(o.updated))) +
      "</dl>" + track + "</article>";
  }

  function renderActive() {
    $all('[data-render="client-active-orders"]').forEach(function (box) {
      var list = D.clientOrders.filter(isActive);
      box.innerHTML = list.map(orderCard).join("");
      var empty = box.parentNode.querySelector("[data-empty]");
      if (empty) { empty.hidden = list.length > 0; }
    });
  }

  function historyRow(o) {
    var epod = o.status === "completed" ? (o.epod === "photo" ? "Photo" : "Signature") : "—";
    return "<tr><td>#" + o.id + "</td><td>" + esc(o.created_at.split(" ")[0]) + "</td><td>" + esc(o.dest.name) +
      "</td><td>" + esc(o.courier || "—") + "</td><td>" + epod + "</td><td>" + badge(o) + "</td>" +
      '<td><button type="button" class="btn-link" data-details="' + o.id + '" aria-label="View details of order ' + o.id + '">View →</button></td></tr>';
  }

  function renderHistory() {
    $all('[data-render="client-history"]').forEach(function (tbody) {
      var past = D.clientOrders.filter(function (o) { return !isActive(o); });
      var limit = Number(tbody.getAttribute("data-limit")) || past.length;
      var showAll = tbody.hasAttribute("data-show-all");
      tbody.innerHTML = (showAll ? past : past.slice(0, limit)).map(historyRow).join("") ||
        '<tr><td colspan="7" class="text-muted">No closed orders yet.</td></tr>';
    });
  }

  $all("[data-toggle-history]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      var tbody = $('[data-render="client-history"]');
      if (!tbody) { return; }
      var all = tbody.toggleAttribute("data-show-all");
      btn.textContent = all ? "Show less" : "View all orders";
      renderHistory();
    });
  });

  var orderForm = $("#new-order-form");
  var savedSelect = $("#saved-product");

  function fillSavedProducts() {
    if (!savedSelect) { return; }
    savedSelect.innerHTML = '<option value="">Choose a product…</option>' +
      D.clientProducts.map(function (p) {
        return '<option value="' + esc(p.ref) + '">' + esc(p.description) + " — " + kg(p.weight_kg) + "</option>";
      }).join("");
  }

  if (orderForm) {
    var lines = $("[data-order-lines]", orderForm);
    var summary = $("[data-order-summary]", orderForm);
    var qtyInput = $("#qty");
    var START_LINES = [{ ref: "P-003", qty: 1 }];   // as in the mock-up: one shoe box
    var orderLines = [];

    function renderLines() {
      lines.innerHTML = orderLines.map(function (l) {
        var p = product(l.ref);
        return '<li class="product-line" data-ref="' + esc(l.ref) + '">' +
          '<span class="stepper">' +
            '<button type="button" class="qty-btn" data-step="-1" aria-label="One less ' + esc(p.description) + '"' + (l.qty <= 1 ? " disabled" : "") + ">−</button>" +
            '<span class="qty">' + l.qty + "</span>" +
            '<button type="button" class="qty-btn" data-step="1" aria-label="One more ' + esc(p.description) + '">+</button>' +
          "</span>" +
          '<span class="name">' + esc(p.description) + "</span>" +
          '<span class="meta">' + kg(l.qty * p.weight_kg) + " · " + m3(l.qty * p.volume_m3) + "</span>" +
          '<button type="button" class="remove" aria-label="Remove ' + esc(p.description) + '">×</button></li>';
      }).join("");
      var t = totals({ items: orderLines });
      summary.textContent = t.items ? totalsText(t) : "No products yet";
      if (t.items) { V.clearError(savedSelect); }
      renderEstimate();
    }

    /* Estimated price: Fee_base + km × Rate_km + MAX(kg, m³ × 200) × Rate_kg.
       Only an estimate: the server calculates the real price (OrderService). */
    var rates = { fee_base: 2.5, rate_km: 0.4, rate_kg: 0.3 };   // spec defaults until api/settings.php answers
    var estimateBox = $("[data-estimate]", orderForm);
    var distanceField = $('[data-route-info] [data-field="distance"]');

    function euro(n) { return Number(n).toFixed(2) + " €"; }
    function estimateLine(label, value) { return "<div><dt>" + label + "</dt><dd>" + value + "</dd></div>"; }

    function currentKm() {
      var km = distanceField ? V.toNumber(distanceField.textContent) : null;
      return km === null || isNaN(km) ? null : km;
    }

    function renderEstimate() {
      if (!estimateBox) { return; }
      var t = totals({ items: orderLines });
      var km = currentKm();
      var linesBox = $("[data-estimate-lines]", estimateBox);
      var totalBox = $("[data-estimate-total]", estimateBox);
      if (!t.items || km === null) {
        linesBox.innerHTML = estimateLine(!t.items ? "Add a product to see the price" : "Waiting for the route…", "");
        totalBox.textContent = "–";
        return;
      }
      var charged = Math.max(t.kg, t.m3 * 200);
      var distCost = km * rates.rate_km;
      var weightCost = charged * rates.rate_kg;
      linesBox.innerHTML =
        estimateLine("Base fee", euro(rates.fee_base)) +
        estimateLine("Distance • " + fmt(km, 2) + " km × " + Number(rates.rate_km).toFixed(2) + " €/km", euro(distCost)) +
        estimateLine("Charged weight • " + fmt(charged, 2) + " kg × " + Number(rates.rate_kg).toFixed(2) + " €/kg", euro(weightCost));
      totalBox.textContent = euro(rates.fee_base + distCost + weightCost);
    }

    // map.js writes the road distance (OSRM) here when the route changes
    if (distanceField && window.MutationObserver) {
      new MutationObserver(renderEstimate).observe(distanceField, { childList: true, characterData: true, subtree: true });
    }
    API.get("api/settings.php").then(function (res) {
      if (res.data) { rates = res.data; renderEstimate(); }
    }).catch(function () { /* keep the defaults */ });

    function resetLines() {
      // only products this client really has (a new client has none)
      orderLines = START_LINES.filter(function (l) { return D.clientProducts.some(function (p) { return p.ref === l.ref; }); })
        .map(function (l) { return { ref: l.ref, qty: l.qty }; });
      renderLines();
    }

    lines.addEventListener("click", function (e) {
      var line = e.target.closest(".product-line");
      if (!line) { return; }
      var item = orderLines.filter(function (l) { return l.ref === line.getAttribute("data-ref"); })[0];
      var step = e.target.closest("[data-step]");
      if (step) {
        item.qty = Math.max(1, item.qty + Number(step.getAttribute("data-step")));
      } else if (e.target.closest(".remove")) {
        orderLines.splice(orderLines.indexOf(item), 1);
      } else {
        return;
      }
      renderLines();
    });

    $("#add-to-order").addEventListener("click", function () {
      V.clearError(savedSelect);
      V.clearError(qtyInput);
      var q = V.toNumber(qtyInput.value);
      var ok = true;
      if (!savedSelect.value) { V.showError(savedSelect, "Choose a saved product first"); ok = false; }
      if (!(q >= 1) || Math.floor(q) !== q) { V.showError(qtyInput, "Quantity must be a whole number of at least 1"); ok = false; }
      if (!ok) { return; }
      var existing = orderLines.filter(function (l) { return l.ref === savedSelect.value; })[0];
      if (existing) { existing.qty += q; } else { orderLines.push({ ref: savedSelect.value, qty: q }); }
      savedSelect.value = "";
      qtyInput.value = 1;
      renderLines();
    });

    // extra rules: at least one product, origin and destination can't be the same point
    V.addRule(orderForm, function () {
      var problems = [];
      if (!orderLines.length) {
        problems.push({ el: savedSelect, message: "Add at least one product to the order" });
      }
      var same = ["lat", "lng"].every(function (k) {
        return V.toNumber($("#o-" + k).value) === V.toNumber($("#d-" + k).value);
      });
      if (same && $("#o-lat").value.trim() !== "") {
        problems.push({ message: "The destination must be different from the origin." });
      }
      return problems;
    });

    function finishForm(type, html) {
      var alert = $(".form-alert", orderForm);
      if (alert) {
        alert.className = "form-alert form-alert-" + type;
        alert.innerHTML = html;
      }
      if (type === "success") {
        orderForm.relayKeepAlert = true;   // the reset must not remove the message
        orderForm.reset();
      }
    }

    // "Continue to payment": saves the order (Pending) and opens "Confirm and pay" (js/payment.js).
    // One save at a time, so a second click can't create the same order twice.
    var savingOrder = false;
    var orderSubmit = $('[type="submit"]', orderForm);

    orderForm.addEventListener("relay:valid", function (e) {
      if (savingOrder) {
        e.detail.message = "Saving the order…";
        return;
      }
      var fieldText = function (name) {
        var el = $('[data-field="' + name + '"]');
        return el ? el.textContent : "Selected point";
      };
      var body = {
        origin: { name: fieldText("origin-name"), lat: V.toNumber($("#o-lat").value), lng: V.toNumber($("#o-lng").value) },
        dest: { name: fieldText("dest-name"), lat: V.toNumber($("#d-lat").value), lng: V.toNumber($("#d-lng").value) },
        items: orderLines.map(function (l) { return { ref: l.ref, qty: l.qty }; }),
        distance_km: currentKm()
      };

      e.detail.message = "Saving the order…";
      savingOrder = true;
      orderSubmit.disabled = true;
      API.post("api/orders.php", body).then(function (res) {
        var id = res.data.id;
        return loadOrders().then(function () {
          var card = $("#order-" + id);
          if (card) { card.classList.add("row-new"); }
          finishForm("success", "<strong>✓</strong> Order #" + id + " saved with status \"Pending\". " +
            "Couriers only see it after the payment is confirmed.");
          if (window.RelayPayment) { window.RelayPayment.open(id); }
        });
      }).catch(function (err) {
        finishForm("error", "<strong>The order was not saved.</strong> <span>" + esc(err.message) + "</span>");
      }).then(function () {
        savingOrder = false;
        orderSubmit.disabled = false;
      });
    });

    // Cancel (reset) empties the form: coordinates, products and estimated price
    var coordInputs = ["#o-lat", "#o-lng", "#d-lat", "#d-lng"].map(function (id) { return $(id); });
    var routeInfo = $("[data-route-info]");
    orderForm.addEventListener("reset", function () {
      // the reset event comes before the browser restores the default values, so empty them first
      coordInputs.forEach(function (input) { input.defaultValue = ""; });
      setTimeout(function () {
        orderLines = [];
        renderLines();
        if (routeInfo) {
          [["origin-name", "–"], ["dest-name", "–"], ["origin-coords", ""], ["dest-coords", ""],
           ["distance", "–"], ["distance-note", "km"]].forEach(function (f) {
            var node = $('[data-field="' + f[0] + '"]', routeInfo);
            if (node) { node.textContent = f[1]; }
          });
        }
      }, 0);
    });
    document.addEventListener("relay:products-loaded", resetLines);

    resetLines();
  }

  /* Products (client-products.html): saved through api/products.php.
     A product used in an order can't be edited (it would change past orders);
     it can be deleted once no open order uses it (soft delete). */
  var productForm = $("#product-form");
  var productTable = $('[data-render="client-products"]');
  var editingRef = null;

  function renderProducts() {
    if (!productTable) { return; }
    productTable.innerHTML = D.clientProducts.slice().reverse().map(function (p) {
      var n = timesUsed(p);
      var open = inActiveOrders(p.ref);
      var noEdit = n ? ' disabled title="Used in ' + n + (n === 1 ? " order" : " orders") + ' — it can\'t be changed"' : "";
      var noDelete = open ? ' disabled title="In ' + open + (open === 1 ? " order" : " orders") + ' not delivered yet"' : "";
      return '<tr' + (n ? ' class="row-locked"' : "") + ' data-ref="' + esc(p.ref) + '"><td>' + esc(p.ref) + "</td><td>" + esc(p.description) +
        "</td><td>" + esc(p.category) + "</td><td>" + kg(p.weight_kg) + "</td><td>" + m3(p.volume_m3) + "</td><td>" +
        (n ? n + (n === 1 ? " order" : " orders") : "—") + '</td><td><div class="actions">' +
        '<button type="button" class="btn btn-sm btn-outline" data-edit="' + esc(p.ref) + '"' + noEdit + ">Edit</button>" +
        '<button type="button" class="btn btn-sm btn-danger" data-delete="' + esc(p.ref) + '"' + noDelete + ">Delete</button>" +
        "</div></td></tr>";
    }).join("") || '<tr><td colspan="7" class="text-muted">No products yet. Register your first product above.</td></tr>';
  }

  function productsChanged() {
    renderProducts();
    fillSavedProducts();
    renderKpis();
  }

  function productBody(prefix) {
    return {
      description: $("#" + prefix + "-desc").value.trim(),
      category: $("#" + prefix + "-cat").value,
      weight_kg: V.toNumber($("#" + prefix + "-weight").value),
      volume_m3: V.toNumber($("#" + prefix + "-vol").value)
    };
  }

  function stopEditing() {
    editingRef = null;
  }

  if (productForm) {
    productForm.removeAttribute("action");

    // the same description can't be registered twice (the server checks it too)
    V.addRule(productForm, function () {
      var name = $("#p-desc").value.trim().toLowerCase();
      var dup = D.clientProducts.some(function (p) { return p.description.toLowerCase() === name; });
      return dup && name ? [{ el: $("#p-desc"), message: "You already have a product with this description" }] : [];
    });

    productForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      var save = $('[type="submit"]', productForm);
      save.disabled = true;
      API.post("api/products.php", productBody("p")).then(function (res) {
        var p = res.data;
        D.clientProducts.push(p);
        productsChanged();
        productForm.relayKeepAlert = true;
        productForm.reset();
        V.showAlert(productForm, "success", "<strong>✓</strong> \"" + esc(p.description) + "\" registered as " + esc(p.ref) +
          ". You can now add it to your orders.");
      }).catch(function (err) {
        serverErrors(productForm, err);
      }).then(function () { save.disabled = false; });
    });
  }

  // pop-up "Edit product" (only for products not used in any order)
  var editDialog = $("#edit-product");
  var editForm = $("#edit-product-form");

  function openEditProduct(p) {
    editingRef = p.ref;
    // clean the errors left from the last time the pop-up was open
    $all(".form-alert", editForm).forEach(function (box) { box.remove(); });
    $all("input, select", editForm).forEach(function (el) { V.clearError(el); });
    $("[data-edit-sub]").textContent = p.ref + " · registered on " + p.created_at;
    $("#ep-desc").value = p.description;
    $("#ep-cat").value = p.category;
    $("#ep-weight").value = p.weight_kg;
    $("#ep-vol").value = p.volume_m3;
    openDialog(editDialog);
    $("#ep-desc").focus();
  }

  if (editForm) {
    V.addRule(editForm, function () {
      var name = $("#ep-desc").value.trim().toLowerCase();
      var dup = D.clientProducts.some(function (p) { return p.ref !== editingRef && p.description.toLowerCase() === name; });
      return dup && name ? [{ el: $("#ep-desc"), message: "You already have a product with this description" }] : [];
    });

    editForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      var body = productBody("ep");
      body.ref = editingRef;
      API.put("api/products.php", body).then(function (res) {
        var list = D.clientProducts;
        for (var i = 0; i < list.length; i++) {
          if (list[i].ref === res.data.ref) { list[i] = res.data; }
        }
        closeDialog(editDialog);
        productsChanged();
      }).catch(function (err) {
        serverErrors(editForm, err);
      });
    });

    editDialog.addEventListener("close", stopEditing);
  }

  if (productTable) {
    productTable.addEventListener("click", function (e) {
      var edit = e.target.closest("[data-edit]");
      var del = e.target.closest("[data-delete]");
      if (edit && editForm) {
        openEditProduct(product(edit.getAttribute("data-edit")));
      }
      if (del) {
        var d = product(del.getAttribute("data-delete"));
        if (!window.confirm("Delete \"" + d.description + "\" (" + d.ref + ")?")) { return; }
        del.disabled = true;
        API.del("api/products.php", { ref: d.ref }).then(function () {
          D.clientProducts.splice(D.clientProducts.indexOf(d), 1);
          productsChanged();
        }).catch(function (err) {
          del.disabled = false;
          window.alert(err.message);
        });
      }
    });
  }

  function openDialog(dialog) {
    if (dialog.showModal) { dialog.showModal(); } else { dialog.setAttribute("open", ""); }
  }
  function closeDialog(dialog) {
    if (dialog.close) { dialog.close(); } else { dialog.removeAttribute("open"); }
  }
  $all("dialog.modal").forEach(function (dialog) {
    $all("[data-close]", dialog).forEach(function (btn) {
      btn.addEventListener("click", function () { closeDialog(dialog); });
    });
    // click on the dark background closes it too
    dialog.addEventListener("click", function (e) { if (e.target === dialog) { closeDialog(dialog); } });
  });

  // the e-POD images the courier saved (api/orders.php?epod=…): the signature and/or the photo
  function epodThumbs(o) {
    var files = o.epod_files || {};
    var kinds = ["signature", "photo"].filter(function (k) { return files[k]; });
    if (!kinds.length) { return '<div class="epod-thumb">No image</div>'; }
    return kinds.map(function (k) {
      var label = k === "photo" ? "Delivery photo" : "Digital signature";
      return '<a class="epod-thumb" href="api/orders.php?epod=' + o.id + "&file=" + k + '" target="_blank" rel="noopener" title="Open the ' +
        label.toLowerCase() + ' in a new tab"><img src="api/orders.php?epod=' + o.id + "&file=" + k + '" alt="' + label + " of order #" + o.id + '"></a>';
    }).join("");
  }

  var detailsDialog = $("#order-details");
  if (detailsDialog) {
    document.addEventListener("click", function (e) {
      var btn = e.target.closest("[data-details]");
      if (!btn) { return; }
      var o = findOrder(btn.getAttribute("data-details"));
      if (!o) { return; }
      var t = totals(o);
      var cancelled = o.status === "cancelled";
      var returned = o.status === "returned";

      $("[data-details-sub]", detailsDialog).textContent = cancelled
        ? "Products, route and reason for a cancelled order."
        : returned ? "Products and route of an order returned to the origin."
          : "Products, route and proof of delivery of a completed order.";

      var items = o.items.map(function (it) {
        var p = product(it.ref) || { description: it.ref, category: "", weight_kg: 0, volume_m3: 0 };
        return '<li><span class="qty">' + it.qty + '×</span><span class="what"><strong>' + esc(p.description) +
          "</strong><small>" + esc(p.category) + " · " + esc(it.ref) + '</small></span><span class="meta">' +
          kg(it.qty * p.weight_kg) + " · " + m3(it.qty * p.volume_m3) + "</span></li>";
      }).join("");

      var attempts = o.attempts || [];
      var ending = cancelled
        ? "<h4>Cancellation</h4><div class=\"cancel-box\"><strong>Delivery attempts limit reached (" + attempts.length + " of 2)</strong>" +
          attempts.map(function (a, i) { return "<p>Attempt " + (i + 1) + " · " + esc(a) + "</p>"; }).join("") +
          "<p>No proof of delivery — the order was not delivered.</p></div>"
        : returned
          ? "<h4>Return to origin</h4><div class=\"cancel-box\"><strong>The weight did not match the declared weight</strong>" +
            "<p>The order went back to " + esc(o.origin.name) + ".</p></div>"
          : "<h4>Proof of delivery (e-POD)</h4><div class=\"epod-box\"><div class=\"epod-images\">" + epodThumbs(o) + "</div><div><strong>" +
            (o.epod === "photo" ? "Delivery photo" : "Digital signature") + "</strong><small>Submitted " + esc(o.closed_at) +
            " by " + esc(o.courier) + '</small><button type="button" class="btn-link text-13" data-expand>View full size</button></div></div>';

      $("[data-details-body]", detailsDialog).innerHTML =
        '<div class="oc-head"><h3>Order #' + o.id + "</h3>" + (cancelled || returned
          ? '<span class="badge badge-red">✕ ' + (cancelled ? "Cancelled" : "Returned") + "</span>"
          : '<span class="badge badge-green">✓ Completed</span>') + "</div>" +
        steps(o) +
        '<dl class="detail-grid">' +
          detail("Origin", esc(o.origin.name) + " · " + esc(coords(o.origin))) +
          detail("Destination", esc(o.dest.name) + " · " + esc(coords(o.dest))) +
          detail("Courier", esc(o.courier || "—")) +
          detail("Vehicle", esc(o.vehicle || "—")) +
          detail("Ordered on", esc(o.created_at)) +
          detail(cancelled ? "Cancelled on" : returned ? "Returned on" : "Delivered on", esc(o.closed_at)) +
        "</dl>" +
        "<div><h4>Products in this order</h4><ul class=\"item-list\">" + items +
        '<li class="total"><span>Total</span><span>' + totalsText(t) + "</span></li></ul></div>" +
        "<div>" + ending + "</div>";

      openDialog(detailsDialog);
    });

    detailsDialog.addEventListener("click", function (e) {
      var btn = e.target.closest("[data-expand]");
      if (!btn) { return; }
      var box = btn.closest(".epod-box");
      btn.textContent = box.classList.toggle("expanded") ? "Show smaller" : "View full size";
    });
  }

  /* Track pop-up: the courier's last shared location, and "Request location"
     (api/location-requests.php). The courier answers on his page; until then
     the page asks every few seconds whether the answer arrived. */
  var trackDialog = $("#track-order");
  var trackMap = null;
  var trackLayers = null;
  var trackedOrder = null;
  var pollTimer = null;
  var POLL_MS = 5000;

  var VAN_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M3 7h11v9H3zM14 10h4l3 3v3h-7"/><circle cx="7" cy="17" r="1.6"/><circle cx="17" cy="17" r="1.6"/></svg>';

  function drawTrackMap(o) {
    var box = $(".track-map", trackDialog);
    if (!window.L) {
      box.classList.add("map-offline");
      box.textContent = "The map could not be loaded.";
      return;
    }
    if (!trackMap) {
      trackMap = L.map(box, { scrollWheelZoom: false, zoomSnap: 0.25 });
      L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
      }).addTo(trackMap);
      trackLayers = L.layerGroup().addTo(trackMap);
    }
    trackLayers.clearLayers();
    var origin = [o.origin.lat, o.origin.lng];
    var dest = [o.dest.lat, o.dest.lng];
    var points = [origin, dest];

    function dot(point, label) {
      L.circleMarker(point, { radius: 7, color: "#fff", weight: 3, fillColor: "#2563eb", fillOpacity: 1 })
        .bindTooltip(label, { permanent: true, direction: "top", offset: [0, -8], className: "route-label" })
        .addTo(trackLayers);
    }

    if (o.lastLocation) {
      var here = [o.lastLocation.lat, o.lastLocation.lng];
      points.push(here);
      L.polyline([origin, here], { color: "#2563eb", weight: 4 }).addTo(trackLayers);
      L.polyline([here, dest], { color: "#2563eb", weight: 4, opacity: 0.7, dashArray: "2 8" }).addTo(trackLayers);
      L.marker(here, {
        icon: L.divIcon({ className: "", html: '<span class="courier-pin">' + VAN_SVG + "</span>", iconSize: [30, 30], iconAnchor: [15, 15] }),
        title: "Courier"
      }).bindTooltip(esc(o.courier) + (o.vehicle ? " · " + esc(o.vehicle.replace(" · ", " ")) : "") +
        (o.lastLocation.place ? "<br>" + esc(o.lastLocation.place) : "") +
        "<br><small>Shared by the courier at " + esc(o.lastLocation.at) + "</small>",
        { permanent: true, direction: "top", offset: [0, -16], className: "route-label" }).addTo(trackLayers);
    } else {
      L.polyline([origin, dest], { color: "#2563eb", weight: 4, opacity: 0.7, dashArray: "2 8" }).addTo(trackLayers);
    }
    dot(origin, "Origin · " + esc(o.origin.name));
    dot(dest, "Destination");

    setTimeout(function () {
      trackMap.invalidateSize();
      trackMap.fitBounds(L.latLngBounds(points), { padding: [36, 36] });
    }, 50);
  }

  function setRequestBox(state, o, at) {
    var box = $("[data-request]", trackDialog);
    var btn = $("[data-request-btn]", trackDialog);
    box.classList.toggle("pending", state === "pending");
    btn.disabled = state === "pending" || state === "sending";
    if (state === "pending") {
      $("strong", box).textContent = "Request sent at " + at + " — waiting for " + o.courier;
      $("small", box).textContent = "The map updates when the courier replies.";
      btn.textContent = "Request pending…";
    } else if (state === "sending") {
      btn.textContent = "Sending…";
    } else {
      $("strong", box).textContent = o.lastLocation
        ? "Courier location shared at " + o.lastLocation.at
        : "No location shared yet";
      $("small", box).textContent = "The courier sends his latest position when you request it.";
      btn.textContent = "⌖ Request location";
    }
  }

  function stopPolling() {
    clearTimeout(pollTimer);
    pollTimer = null;
  }

  // the newest request of the order: still waiting → keep asking; answered → show it
  function showRequest(o, r) {
    if (trackedOrder !== o) { return; }
    if (r && !r.answered) {
      setRequestBox("pending", o, r.requested_at);
      stopPolling();
      pollTimer = setTimeout(function () { checkRequest(o); }, POLL_MS);
      return;
    }
    stopPolling();
    if (r && r.location) {
      var changed = !o.lastLocation || o.lastLocation.at !== r.location.at ||
        o.lastLocation.lat !== r.location.lat || o.lastLocation.lng !== r.location.lng;
      o.lastLocation = r.location;
      if (changed) {
        o.updated = "Today, " + r.location.at;
        renderActive();
        drawTrackMap(o);
      }
    }
    setRequestBox("shared", o);
  }

  function checkRequest(o) {
    API.get("api/location-requests.php?order=" + o.id).then(function (res) {
      showRequest(o, res.data);
    }).catch(function () {
      if (trackedOrder === o) { pollTimer = setTimeout(function () { checkRequest(o); }, POLL_MS); }
    });
  }

  if (trackDialog) {
    document.addEventListener("click", function (e) {
      var btn = e.target.closest("[data-track]");
      if (!btn) { return; }
      var o = findOrder(btn.getAttribute("data-track"));
      if (!o) { return; }
      trackedOrder = o;
      var t = totals(o);
      $("[data-track-title]", trackDialog).textContent = "Order #" + o.id;
      $("[data-track-steps]", trackDialog).innerHTML = steps(o);
      $("[data-track-details]", trackDialog).innerHTML =
        detail("Origin", esc(o.origin.name) + " · " + esc(coords(o.origin))) +
        detail("Destination", esc(o.dest.name) + " · " + esc(coords(o.dest))) +
        detail("Courier", esc(o.courier)) +
        detail("Vehicle", esc(o.vehicle || "—")) +
        detail("Products", t.items + (t.items === 1 ? " item" : " items") + " · " + kg(t.kg)) +
        detail("Estimated arrival", esc(o.eta || "—"));
      setRequestBox("shared", o);
      openDialog(trackDialog);
      drawTrackMap(o);
      checkRequest(o);
    });

    $("[data-request-btn]", trackDialog).addEventListener("click", function () {
      var o = trackedOrder;
      if (!o) { return; }
      setRequestBox("sending", o);
      API.post("api/location-requests.php", { order_id: o.id }).then(function (res) {
        showRequest(o, res.data);
      }).catch(function (err) {
        setRequestBox("shared", o);
        $("small", $("[data-request]", trackDialog)).textContent = err.message;
      });
    });

    trackDialog.addEventListener("close", function () {
      stopPolling();
      trackedOrder = null;
    });
  }

  /* The signed-in client (api/profile.php): name, @username, "member since"
     and photo wherever the page shows them, and the edit-profile form. */
  function date(value) {                     // "2026-03-05T09:00:00" → "05/03/2026"
    if (!value) { return "—"; }
    var p = String(value).split(/[-T :]/);
    return p[2] + "/" + p[1] + "/" + p[0];
  }

  function fillMe(p) {
    $all("[data-me-name]").forEach(function (el) { el.textContent = p.name; });
    $all("[data-me-username]").forEach(function (el) { el.textContent = "@" + p.username; });
    $all("[data-me-since]").forEach(function (el) { el.textContent = date(p.member_since); });
    $all("[data-me-avatar]").forEach(function (el) {
      if (p.photo_url) {
        el.style.backgroundImage = 'url("' + p.photo_url.replace(/"/g, "%22") + '")';
        el.style.backgroundSize = "cover";
        el.style.backgroundPosition = "center";
      }
    });
  }

  var profileForm = $("#profile-form");
  var PROFILE_FIELDS = ["name", "username", "email", "phone", "nif"];
  var PASSWORDS = ["current_password", "new_password", "confirm_password"];

  API.get("api/profile.php").then(function (res) {
    fillMe(res.data);
    if (profileForm) {
      PROFILE_FIELDS.forEach(function (f) { profileForm.elements[f].value = res.data[f] || ""; });
    }
  }).catch(function () { /* the page still works without the name */ });

  if (profileForm) {
    profileForm.removeAttribute("action");

    // the password: the current one + the new one twice (same rule as the server)
    V.addRule(profileForm, function () {
      var cur = $("#pw-current"), nw = $("#pw-new"), conf = $("#pw-confirm");
      if (!cur.value && !nw.value && !conf.value) { return []; }   // keeps the current password
      var problems = [];
      if (!cur.value) { problems.push({ el: cur, message: "Enter your current password to change it" }); }
      if (!nw.value) { problems.push({ el: nw, message: "Enter the new password" }); }
      else if (nw.value.length >= 8 && !/\d/.test(nw.value)) { problems.push({ el: nw, message: "The new password needs at least one number" }); }
      if (!conf.value) { problems.push({ el: conf, message: "Confirm the new password" }); }
      return problems;
    });

    profileForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      var body = {};
      PROFILE_FIELDS.concat(PASSWORDS).forEach(function (f) { body[f] = profileForm.elements[f].value; });
      var save = $('[type="submit"]', profileForm);
      save.disabled = true;
      API.put("api/profile.php", body).then(function (res) {
        PASSWORDS.forEach(function (f) { profileForm.elements[f].value = ""; });
        fillMe(res.data);
        V.showAlert(profileForm, "success", "<strong>✓</strong> Profile saved" + (body.new_password ? " and password changed." : "."));
      }).catch(function (err) {
        serverErrors(profileForm, err);
      }).then(function () { save.disabled = false; });
    });

    var photo = $("[data-photo-input]");
    if (photo) {
      photo.addEventListener("change", function () {
        if (!photo.files.length) { return; }
        var data = new FormData();
        data.append("photo", photo.files[0]);
        API.post("api/profile.php", data).then(function (res) {
          fillMe(res.data);
          V.showAlert(profileForm, "success", "<strong>✓</strong> Photo updated.");
        }).catch(function (err) {
          V.showAlert(profileForm, "error", "<strong>" + esc(err.fields && err.fields.photo ? err.fields.photo : err.message) + "</strong>");
        }).then(function () { photo.value = ""; });
      });
    }
  }

  // alerts pill of the top bar: the client's unread order alerts
  $all("[data-alerts-pill]").forEach(function (pill) {
    API.get("api/alerts.php?count=1&kind=orders").then(function (res) {
      var n = res.data.unread;
      pill.textContent = n + (n === 1 ? " alert" : " alerts");
    }).catch(function () { pill.hidden = true; });
  });

  // js/payment.js updates o.paid from the database (api/payments.php)
  document.addEventListener("relay:orders-changed", function () {
    renderActive();
    renderHistory();
    renderKpis();
    renderProducts();
  });

  function loadOrders() {
    return API.get("api/orders.php").then(function (res) {
      D.clientOrders.splice.apply(D.clientOrders, [0, D.clientOrders.length].concat(res.data));
      document.dispatchEvent(new CustomEvent("relay:orders-changed"));
    });
  }

  // first load: products, then the orders (the order cards need the products)
  API.get("api/products.php").then(function (res) {
    D.clientProducts.splice.apply(D.clientProducts, [0, D.clientProducts.length].concat(res.data));
    productsChanged();
    document.dispatchEvent(new CustomEvent("relay:products-loaded"));
    return loadOrders();
  }).catch(function (err) {
    $all('[data-render="client-active-orders"], [data-render="client-products"]').forEach(function (box) {
      box.innerHTML = '<p class="text-muted">' + esc(err.message) + "</p>";
    });
  });
})();
