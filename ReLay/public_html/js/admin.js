/* =========================================================
   Relay - Admin pages
   ---------------------------------------------------------
   1. "N pending staff" pill (admin panel)
   2. Staff list: filter, search, edit, deactivate, reactivate
      (admin-staff.html, feedback 25/11)
   3. Pricing model: rates form + live price preview (admin panel)
   4. Revenue by month chart (admin dashboard)
   5. CSV export / import (admin dashboard)

   Sprint 2, phase A: the pages still run on the sample data
   below. When the API is ready, each SAMPLE_* array is replaced by
   a RelayAPI call (api/staff-validation.php, api/settings.php,
   api/admin-stats.php, api/csv.php) and the price itself comes
   from PricingService on the server.

   The Validate / Reject buttons of the pending staff table are
   still handled by app.js (section 12): this file only reacts
   after them, so it must be loaded AFTER app.js.
   ========================================================= */
(function () {
  "use strict";

  var V = window.RelayValidation;

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function escapeHtml(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : String(text);
    return div.innerHTML;
  }

  function today() {
    var d = new Date();
    function two(n) { return (n < 10 ? "0" : "") + n; }
    return two(d.getDate()) + "/" + two(d.getMonth() + 1) + "/" + d.getFullYear();
  }

  function euro(n) { return "€" + Number(n).toFixed(2); }

  function toNumber(value) {
    return V ? V.toNumber(value) : Number(String(value).replace(",", "."));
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

  /* ---------------------------------------------------------
     1. "N pending staff" pill, in step with the pending table
     --------------------------------------------------------- */
  (function () {
    var pill = $("[data-pending-pill]");
    if (!pill) { return; }

    var selector = pill.getAttribute("data-pending-pill");
    var empty = $("[data-pending-empty]");

    function update() {
      var n = document.querySelectorAll(selector).length;
      pill.textContent = n ? n + " pending staff" : "No pending staff";
      if (empty) { empty.hidden = n > 0; }
    }

    // app.js registered its click listener first, so when this one runs
    // the row has already lost its data-pending attribute.
    document.addEventListener("click", function (e) {
      if (e.target.closest("[data-decision]")) { update(); }
    });

    update();
  })();

  /* ---------------------------------------------------------
     2. Staff list (admin-staff.html)
     status: active | inactive  ("Delete" = becomes inactive)
     --------------------------------------------------------- */
  var SAMPLE_STAFF = [
    { id: 11, name: "Hugo Reis",        username: "hugo.reis",      email: "hugo.reis@relay.pt",      phone: "+351 912 345 670", nif: "234 567 890", validated_at: "26/11/2026", status: "active" },
    { id: 10, name: "Marta Costa",      username: "marta.costa",    email: "marta.costa@relay.pt",    phone: "+351 913 456 781", nif: "245 678 901", validated_at: "29/09/2026", status: "active" },
    { id: 9,  name: "Pedro Gomes",      username: "pedro.gomes",    email: "pedro.gomes@relay.pt",    phone: "+351 914 567 892", nif: "256 789 012", validated_at: "15/09/2026", status: "inactive", status_since: "30/10/2026" },
    { id: 8,  name: "Ana Ferreira",     username: "ana.ferreira",   email: "ana.ferreira@relay.pt",   phone: "+351 915 678 903", nif: "267 890 123", validated_at: "02/09/2026", status: "active" },
    { id: 7,  name: "Tiago Martins",    username: "tiago.martins",  email: "tiago.martins@relay.pt",  phone: "+351 916 789 014", nif: "278 901 234", validated_at: "18/07/2026", status: "active" },
    { id: 6,  name: "Joana Ribeiro",    username: "joana.ribeiro",  email: "joana.ribeiro@relay.pt",  phone: "+351 917 890 125", nif: "289 012 345", validated_at: "03/06/2026", status: "active" },
    { id: 5,  name: "Carlos Sousa",     username: "carlos.sousa",   email: "carlos.sousa@relay.pt",   phone: "+351 918 901 236", nif: "201 234 567", validated_at: "20/04/2026", status: "inactive", status_since: "12/10/2026" },
    { id: 4,  name: "Inês Carvalho",    username: "ines.carvalho",  email: "ines.carvalho@relay.pt",  phone: "+351 919 012 347", nif: "212 345 678", validated_at: "11/03/2026", status: "active" },
    { id: 3,  name: "Miguel Oliveira",  username: "miguel.oliveira", email: "miguel.oliveira@relay.pt", phone: "+351 921 123 458", nif: "223 456 789", validated_at: "05/02/2026", status: "active" },
    { id: 2,  name: "Sara Pereira",     username: "sara.pereira",   email: "sara.pereira@relay.pt",   phone: "+351 922 234 569", nif: "234 567 801", validated_at: "14/01/2026", status: "active" }
  ];

  (function () {
    var body = $("#staff-body");
    if (!body) { return; }

    var filter = "all";
    var editing = null;      // staff being edited
    var toDeactivate = null; // staff waiting for confirmation
    var search = $("#staff-search");
    var statusBox = $("[data-staff-status]");
    var empty = $("[data-staff-empty]");
    var editDialog = $("#edit-staff");
    var editForm = $("#edit-staff-form");
    var deactDialog = $("#deactivate-staff");

    function byId(id) {
      return SAMPLE_STAFF.filter(function (s) { return s.id === id; })[0];
    }

    function matches(s) {
      if (filter !== "all" && s.status !== filter) { return false; }
      var q = search ? search.value.trim().toLowerCase() : "";
      if (!q) { return true; }
      return [s.name, s.username, s.email, s.nif.replace(/\s/g, ""), s.nif].some(function (v) {
        return v.toLowerCase().indexOf(q) !== -1;
      });
    }

    function statusBadge(s) {
      if (s.status === "active") {
        return '<span class="badge badge-green badge-status">Active</span>';
      }
      return '<span class="badge badge-gray badge-status">Non-active</span>' +
        (s.status_since ? '<small class="since">since ' + escapeHtml(s.status_since) + "</small>" : "");
    }

    function actions(s) {
      if (s.status === "active") {
        return '<div class="actions">' +
          '<button type="button" class="btn btn-sm btn-outline" data-edit="' + s.id + '">Edit</button>' +
          '<button type="button" class="btn btn-sm btn-danger" data-deactivate="' + s.id + '">Delete</button></div>';
      }
      return '<div class="actions"><button type="button" class="btn btn-sm btn-primary" data-reactivate="' + s.id + '">↺ Reactivate</button></div>';
    }

    function render(highlightId) {
      var rows = SAMPLE_STAFF.filter(matches);
      body.innerHTML = rows.map(function (s) {
        var cls = (s.status === "inactive" ? "is-inactive" : "") + (s.id === highlightId ? " row-new" : "");
        return '<tr class="' + cls.trim() + '">' +
          "<td><strong>" + escapeHtml(s.name) + "</strong></td>" +
          "<td>" + escapeHtml(s.username) + "</td>" +
          "<td>" + escapeHtml(s.email) + "</td>" +
          "<td>" + escapeHtml(s.phone) + "</td>" +
          "<td>" + escapeHtml(s.nif) + "</td>" +
          "<td>" + escapeHtml(s.validated_at) + "</td>" +
          "<td>" + statusBadge(s) + "</td>" +
          "<td>" + actions(s) + "</td></tr>";
      }).join("");
      if (empty) { empty.hidden = rows.length > 0; }
      renderCounts();
    }

    function renderCounts() {
      var counts = { all: SAMPLE_STAFF.length, active: 0, inactive: 0 };
      SAMPLE_STAFF.forEach(function (s) { counts[s.status] += 1; });
      $all("[data-staff-count]").forEach(function (el) {
        el.textContent = counts[el.getAttribute("data-staff-count")];
      });
    }

    function say(type, html) {
      statusBox.innerHTML = '<div class="form-alert form-alert-' + type + '" role="status">' + html + "</div>";
    }

    // filter buttons
    $all("[data-filter]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        filter = btn.getAttribute("data-filter");
        $all("[data-filter]").forEach(function (b) { b.setAttribute("aria-pressed", String(b === btn)); });
        render();
      });
    });
    if (search) { search.addEventListener("input", function () { render(); }); }

    // table buttons
    body.addEventListener("click", function (e) {
      var edit = e.target.closest("[data-edit]");
      var del = e.target.closest("[data-deactivate]");
      var re = e.target.closest("[data-reactivate]");

      if (edit) {
        editing = byId(Number(edit.getAttribute("data-edit")));
        $all(".form-alert", editForm).forEach(function (box) { box.remove(); });
        if (V) { $all("input", editForm).forEach(function (el) { V.clearError(el); }); }
        $("[data-edit-sub]", editDialog).textContent = editing.username + " · validated on " + editing.validated_at;
        $("#es-name").value = editing.name;
        $("#es-username").value = editing.username;
        $("#es-email").value = editing.email;
        $("#es-phone").value = editing.phone;
        $("#es-nif").value = editing.nif;
        openDialog(editDialog);
        $("#es-name").focus();
      }

      if (del) {
        toDeactivate = byId(Number(del.getAttribute("data-deactivate")));
        $("[data-deactivate-sub]", deactDialog).textContent = toDeactivate.name + " · " + toDeactivate.email;
        openDialog(deactDialog);
      }

      if (re) {
        var s = byId(Number(re.getAttribute("data-reactivate")));
        s.status = "active";
        s.status_since = today();
        say("success", "✓ " + escapeHtml(s.name) + " is active again and can sign in.");
        render(s.id);
      }
    });

    // confirm "Delete" -> Non-active
    $("[data-confirm-deactivate]", deactDialog).addEventListener("click", function () {
      if (!toDeactivate) { return; }
      toDeactivate.status = "inactive";
      toDeactivate.status_since = today();
      say("success", "✓ " + escapeHtml(toDeactivate.name) +
        " is now Non-active and can no longer sign in. Use <strong>Reactivate</strong> to undo.");
      var id = toDeactivate.id;
      toDeactivate = null;
      closeDialog(deactDialog);
      render(id);
    });

    // edit form: the usual field checks come from validation.js;
    // this rule adds "email already used by another account"
    if (V && editForm) {
      V.addRule(editForm, function () {
        var email = $("#es-email").value.trim().toLowerCase();
        var dup = SAMPLE_STAFF.some(function (s) { return s !== editing && s.email.toLowerCase() === email; });
        return dup ? [{ el: $("#es-email"), message: "Another account already uses this email" }] : [];
      });

      editForm.addEventListener("relay:valid", function (e) {
        editing.name = $("#es-name").value.trim();
        editing.email = $("#es-email").value.trim();
        editing.phone = $("#es-phone").value.trim();
        editing.nif = $("#es-nif").value.trim();
        e.detail.message = null;   // no message in the form: the pop-up closes and the table shows the change
        closeDialog(editDialog);
        say("success", "✓ " + escapeHtml(editing.name) + "'s details were updated.");
        render(editing.id);
      });
    }

    render();
  })();

  /* ---------------------------------------------------------
     3. Pricing model (admin panel)
     Price = Fee_base + km × Rate_km + MAX(kg, m³ × 200) × Rate_kg
     The preview only shows the admin the effect of the rates;
     orders are priced on the server (PricingService).
     --------------------------------------------------------- */
  (function () {
    var form = $("#pricing-form");
    if (!form) { return; }

    var fields = { base: $("#fee-base"), km: $("#rate-km"), kg: $("#rate-kg") };
    var preview = { km: $("#pv-km"), kg: $("#pv-kg"), m3: $("#pv-m3") };
    var lines = $("[data-price-lines]");
    var saved = { base: fields.base.value, km: fields.km.value, kg: fields.kg.value };

    function positive(input) {
      var n = toNumber(input.value);
      return isNaN(n) || n < 0 ? null : n;
    }

    function draw() {
      var base = positive(fields.base), rkm = positive(fields.km), rkg = positive(fields.kg);
      var km = positive(preview.km), kg = positive(preview.kg), m3 = positive(preview.m3);
      if ([base, rkm, rkg, km, kg, m3].indexOf(null) !== -1) {
        lines.innerHTML = '<li><span>Fill in valid numbers to see the price.</span></li>';
        return;
      }
      var volumetric = m3 * 200;
      var chargeable = Math.max(kg, volumetric);
      var distance = km * rkm;
      var weight = chargeable * rkg;
      var total = base + distance + weight;
      lines.innerHTML =
        "<li><span>Base fee</span><span>" + euro(base) + "</span></li>" +
        "<li><span>Distance: " + km + " km × " + euro(rkm) + "</span><span>" + euro(distance) + "</span></li>" +
        "<li><span>Chargeable weight: MAX(" + kg + " kg, " + Number(volumetric.toFixed(2)) + " kg vol.) = " +
          Number(chargeable.toFixed(2)) + " kg × " + euro(rkg) + "</span><span>" + euro(weight) + "</span></li>" +
        '<li class="total"><span>Order price</span><span>' + euro(total) + "</span></li>";
    }

    [fields.base, fields.km, fields.kg, preview.km, preview.kg, preview.m3].forEach(function (input) {
      input.addEventListener("input", draw);
    });

    $("[data-pricing-reset]", form).addEventListener("click", function () {
      fields.base.value = saved.base;
      fields.km.value = saved.km;
      fields.kg.value = saved.kg;
      if (V) { [fields.base, fields.km, fields.kg].forEach(function (el) { V.clearError(el); }); }
      var alert = $(".form-alert", form);
      if (alert) { alert.remove(); }
      draw();
    });

    form.addEventListener("relay:valid", function () {
      saved = { base: fields.base.value, km: fields.km.value, kg: fields.kg.value };
      $("[data-pricing-updated]").textContent = "Last updated " + today() + " by Rui Almeida";
      var activity = $(".activity");
      if (activity) {
        activity.insertAdjacentHTML("afterbegin",
          '<li class="row-new"><span class="badge badge-blue">Pricing</span><div><strong>Updated the pricing model</strong><small>' +
          euro(toNumber(saved.base)) + " base • " + euro(toNumber(saved.km)) + "/km • " + euro(toNumber(saved.kg)) +
          "/kg</small></div><time>Just now</time></li>");
      }
    });

    draw();
  })();

  /* ---------------------------------------------------------
     4. Revenue by month (admin dashboard)
     --------------------------------------------------------- */
  var SAMPLE_REVENUE = {
    labels: ["Jun", "Jul", "Aug", "Sep", "Oct", "Nov"],
    values: [1840.5, 2215.3, 1962.8, 2630.1, 2984.4, 3122.7]
  };

  (function () {
    var box = $("[data-revenue-chart]");
    if (!box) { return; }
    var max = Math.max.apply(null, SAMPLE_REVENUE.values);
    var total = SAMPLE_REVENUE.values.reduce(function (a, b) { return a + b; }, 0);

    box.innerHTML = SAMPLE_REVENUE.values.map(function (value, i) {
      var top = value === max ? " orange" : "";
      return '<div class="bar"><span class="num">€' + Math.round(value) + '</span><span class="fill' + top +
        '" data-h="' + (value / max * 100) + '"></span><span class="day">' + SAMPLE_REVENUE.labels[i] + "</span></div>";
    }).join("");
    $all(".fill", box).forEach(function (f) { f.style.height = f.getAttribute("data-h") + "%"; });
    box.setAttribute("aria-label", "Revenue by month: " + SAMPLE_REVENUE.labels.map(function (l, i) {
      return l + " " + euro(SAMPLE_REVENUE.values[i]);
    }).join(", "));

    var n = SAMPLE_REVENUE.values.length;
    var last = SAMPLE_REVENUE.values[n - 1], prev = SAMPLE_REVENUE.values[n - 2];
    var kpi = $("[data-revenue-month]");
    if (kpi) { kpi.textContent = euro(last); }
    var delta = $("[data-revenue-delta]");
    if (delta) {
      var pct = (last - prev) / prev * 100;
      delta.textContent = (pct >= 0 ? "+" : "−") + Math.abs(pct).toFixed(1) + "% vs " + SAMPLE_REVENUE.labels[n - 2];
    }
    var totalEl = $("[data-revenue-total]");
    if (totalEl) { totalEl.textContent = "Last 6 months: " + euro(total); }
  })();

  /* ---------------------------------------------------------
     5. CSV export / import (admin dashboard)
     Column names follow the database (snake_case). They are
     final only once the schema is (01_schema.sql).
     --------------------------------------------------------- */
  var CSV_COLUMNS = {
    users:    ["name", "username", "email", "phone", "nif", "password"],
    couriers: ["name", "username", "email", "phone", "nif", "password", "driver_license"],
    staff:    ["name", "username", "email", "phone", "nif", "password"],
    vehicles: ["plate", "vehicle_type", "courier_username", "insurance_expiry", "inspection_expiry"],
    orders:   ["client_username", "origin_lat", "origin_lng", "destination_lat", "destination_lng", "weight_kg", "volume_m3"]
  };

  var SAMPLE_EXPORT = {
    users: [
      ["Ana Martins", "ana.martins", "ana.martins@mail.pt", "+351 912 000 111", "245 000 111"],
      ["Luís Rocha", "luis.rocha", "luis.rocha@mail.pt", "+351 913 000 222", "236 000 222"]
    ],
    couriers: [
      ["João Silva", "joao.silva", "joao.silva@mail.pt", "+351 914 000 333", "227 000 333", "P-1234567"],
      ["Carla Nunes", "carla.nunes", "carla.nunes@mail.pt", "+351 915 000 444", "218 000 444", "P-7654321"]
    ],
    vehicles: [
      ["45-ZZ-11", "Moto", "joao.silva", "2027-03-10", "2027-01-22"],
      ["90-TT-21", "Van", "carla.nunes", "2027-05-02", "2026-12-15"]
    ],
    orders: [
      ["ana.martins", "41.1780", "-8.5980", "41.1496", "-8.6110", "4.5", "0.03"],
      ["luis.rocha", "41.1579", "-8.6291", "41.1621", "-8.5833", "1.2", "0.01"]
    ]
  };

  function csvCell(value) {
    var s = String(value == null ? "" : value);
    return /[",\n;]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }

  // small CSV reader: handles quoted cells, "" inside quotes, , or ; separators
  function parseCsv(text) {
    var firstLine = text.split(/\r?\n/)[0] || "";
    var sep = firstLine.split(";").length > firstLine.split(",").length ? ";" : ",";
    var rows = [], row = [], cell = "", quoted = false;
    for (var i = 0; i < text.length; i += 1) {
      var c = text[i];
      if (quoted) {
        if (c === '"' && text[i + 1] === '"') { cell += '"'; i += 1; }
        else if (c === '"') { quoted = false; }
        else { cell += c; }
      } else if (c === '"') { quoted = true; }
      else if (c === sep) { row.push(cell); cell = ""; }
      else if (c === "\n" || c === "\r") {
        if (c === "\r" && text[i + 1] === "\n") { i += 1; }
        row.push(cell); cell = "";
        if (row.join("").trim() !== "") { rows.push(row); }
        row = [];
      } else { cell += c; }
    }
    row.push(cell);
    if (row.join("").trim() !== "") { rows.push(row); }
    return rows;
  }

  (function () {
    var exportBtn = $("[data-csv-export]");
    if (exportBtn) {
      exportBtn.addEventListener("click", function () {
        var entity = $("#csv-export-entity").value;
        // passwords are never exported: they are stored encrypted
        var cols = CSV_COLUMNS[entity].filter(function (c) { return c !== "password"; });
        var data = entity === "staff"
          ? SAMPLE_STAFF.map(function (s) { return [s.name, s.username, s.email, s.phone, s.nif]; })
          : SAMPLE_EXPORT[entity];
        if (entity === "staff") { cols = cols.concat(["status"]); data = data.map(function (r, i) { return r.concat([SAMPLE_STAFF[i].status]); }); }
        var csv = [cols].concat(data).map(function (r) { return r.map(csvCell).join(","); }).join("\r\n");
        var blob = new Blob(["﻿" + csv], { type: "text/csv;charset=utf-8" });
        var a = document.createElement("a");
        a.href = URL.createObjectURL(blob);
        a.download = "relay-" + entity + "-" + today().split("/").reverse().join("-") + ".csv";
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
        $("[data-csv-export-status]").textContent = "✓ " + a.download + " downloaded (" + data.length + " rows, passwords never exported).";
      });
    }

    var form = $("#csv-import-form");
    if (!form || !V) { return; }
    var fileInput = $("#csv-file");
    var previewBox = $("[data-csv-preview]");

    V.addRule(form, function () {
      var f = fileInput.files[0];
      if (!f) { return []; }
      if (!/\.csv$/i.test(f.name)) { return [{ el: fileInput, message: "Choose a .csv file" }]; }
      if (f.size > 2 * 1024 * 1024) { return [{ el: fileInput, message: "The file is larger than 2 MB" }]; }
      return [];
    });

    form.addEventListener("relay:valid", function (e) {
      e.detail.message = null; // the result is shown when the file has been read
      var entity = $("#csv-import-entity").value;
      var expected = CSV_COLUMNS[entity];
      var reader = new FileReader();
      reader.onload = function () {
        var rows = parseCsv(String(reader.result).replace(/^﻿/, ""));
        var header = (rows.shift() || []).map(function (h) { return h.trim().toLowerCase(); });
        var missing = expected.filter(function (c) { return header.indexOf(c) === -1; });
        var problems = [];
        if (missing.length) { problems.push("Missing columns: " + missing.join(", ")); }
        if (!rows.length) { problems.push("The file has no data lines."); }
        rows.forEach(function (r, i) {
          if (r.length !== header.length) { problems.push("Line " + (i + 2) + " has " + r.length + " cells, expected " + header.length + "."); }
        });

        if (problems.length) {
          V.showAlert(form, "error", "<strong>Nothing was imported.</strong> " +
            problems.slice(0, 5).map(escapeHtml).join("<br>") + (problems.length > 5 ? "<br>…and " + (problems.length - 5) + " more." : ""));
          previewBox.innerHTML = "";
          return;
        }

        V.showAlert(form, "success", "✓ " + rows.length + " " + entity +
          " line(s) checked. They will be saved in one transaction once the server import is connected.");
        var shown = rows.slice(0, 5);
        previewBox.innerHTML = '<div class="table-wrap"><table class="table"><thead><tr>' +
          header.map(function (h) { return "<th>" + escapeHtml(h) + "</th>"; }).join("") + "</tr></thead><tbody>" +
          shown.map(function (r) {
            return "<tr>" + r.map(function (c, i) {
              return "<td>" + (header[i] === "password" ? "••••••" : escapeHtml(c)) + "</td>";
            }).join("") + "</tr>";
          }).join("") + "</tbody></table></div>" +
          (rows.length > shown.length ? '<p class="mt-6 text-muted">Showing 5 of ' + rows.length + " lines.</p>" : "");
      };
      reader.readAsText(fileInput.files[0]);
    });
  })();
})();
