/* js/vehicles.js 
 *  "My vehicles" page of the courier (courier-vehicles.html)
   
   Everything comes from the database through the API (js/api.js):
     GET  api/vehicles.php           his vehicles → cards + alerts pill
     GET  api/vehicle-types.php      types and limits → "Vehicle type" list
     POST api/vehicles.php           "Register a new vehicle" (form with 2 files)
     POST api/vehicle-documents.php  "Update documents" pop-up (one call per file)
   */
(function () {
  "use strict";

  var list = document.getElementById("vehicle-list");
  if (!list || !window.RelayAPI) { return; }

  var V = window.RelayValidation;
  var pill = document.querySelector("[data-vehicle-alerts]");
  var registerForm = document.getElementById("register-vehicle");
  var typeSelect = document.getElementById("type");
  var typeHint = document.getElementById("type-limits");
  var dialog = document.getElementById("update-docs-dialog");
  var docsForm = document.getElementById("docs-form");

  var vehicles = [];
  var types = [];

  /* helpers */
  function escapeHtml(text) {
    return String(text == null ? "" : text).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function formatDate(iso) {          // "2027-05-15" → "15/05/2027"
    var p = String(iso || "").split("-");
    return p.length === 3 ? p[2] + "/" + p[1] + "/" + p[0] : "—";
  }

  function number(n) {                // 0.10 → "0.1"
    return String(Number(n));
  }

  /* 1. vehicle cards */
  function badge(v) {
    if (v.status === "pending") { return '<span class="badge badge-amber">Pending Staff approval</span>'; }
    if (v.status === "rejected") { return '<span class="badge badge-red">Rejected by Staff</span>'; }
    if (v.status === "disapproved") { return '<span class="badge badge-red">Disapproved by Staff</span>'; }
    if (v.insurance.state === "expired" || v.inspection.state === "expired" || v.status === "blocked") {
      return '<span class="badge badge-red">Blocked • document expired</span>';
    }
    if (v.insurance.state === "expiring" || v.inspection.state === "expiring") {
      return '<span class="badge badge-amber">Approved • document expiring</span>';
    }
    return '<span class="badge badge-green">Approved</span>';
  }

  function docLine(name, doc) {
    if (doc.state === "expired") { return name + " expired on " + formatDate(doc.expiry_date); }
    if (doc.state === "expiring") { return name + " expires on " + formatDate(doc.expiry_date); }
    return name + " valid until " + formatDate(doc.expiry_date);
  }

  function card(v) {
    var expired = v.insurance.state === "expired" || v.inspection.state === "expired";
    var expiring = v.insurance.state === "expiring" || v.inspection.state === "expiring";
    var cls = v.status === "pending" ? "" : expired ? " is-blocked" : expiring ? " is-warning" : "";
    var html = '<article class="vehicle-tile' + cls + '">' +
      '<div class="line-head" style="align-items: center"><strong>' + escapeHtml(v.type) + "</strong>" + badge(v) + "</div>" +
      "<small>" + escapeHtml(v.license_plate) + " • " + number(v.max_weight_kg) + " kg • " +
      number(v.max_vol_m3) + " m³" + (v.is_active ? ' • <b>active vehicle</b>' : "") + "</small>";

    if (v.status !== "pending") {
      html += '<span class="docs"><span>' + docLine("Insurance", v.insurance) + "</span>" +
              "<span>" + docLine("Inspection", v.inspection) + "</span></span>";
      if (v.pending_documents > 0) {
        html += '<small>⏳ ' + v.pending_documents + " new certificate" +
                (v.pending_documents > 1 ? "s" : "") + " waiting for Staff</small>";
      }
      html += '<a href="#update-docs-dialog" class="link" data-update="' + v.id + '">Update documents →</a>';
    }
    return html + "</article>";
  }

  function render() {
    list.innerHTML = vehicles.length
      ? vehicles.map(card).join("")
      : '<p class="text-13">You have no vehicles yet. Register one below.</p>';

    // alerts pill: one alert per expired or expiring certificate of an approved vehicle
    var alerts = 0;
    vehicles.forEach(function (v) {
      if (v.status === "pending") { return; }
      if (v.insurance.state !== "valid") { alerts++; }
      if (v.inspection.state !== "valid") { alerts++; }
    });
    if (pill) { pill.textContent = alerts + " alert" + (alerts === 1 ? "" : "s"); }
  }

  function load() {
    return RelayAPI.get("api/vehicles.php").then(function (res) {
      vehicles = res.data || [];
      render();
    }).catch(function (err) {
      list.innerHTML = '<p class="note note-amber">' + escapeHtml(err.message) + "</p>";
    });
  }

  /* 2. "Register a new vehicle" */
  function loadTypes() {
    return RelayAPI.get("api/vehicle-types.php").then(function (res) {
      types = res.data || [];
      typeSelect.innerHTML = '<option value="">Choose</option>' + types.map(function (t) {
        return '<option value="' + t.id + '">' + escapeHtml(t.name) + "</option>";
      }).join("");
      typeHint.textContent = "Limits by type: " + types.map(function (t) {
        return t.name + " " + number(t.limit_weight_kg) + " kg / " + number(t.limit_vol_m3) + " m³";
      }).join(" • ");
    });
  }

  // put the server's 422 messages under the right fields
  function showServerErrors(form, err, inputFor) {
    if (err.fields) {
      Object.keys(err.fields).forEach(function (field) {
        var input = inputFor(field);
        if (input) { V.clearError(input); V.showError(input, err.fields[field]); }
      });
    }
    V.showAlert(form, "error", "<strong>" + escapeHtml(err.message) + "</strong>");
  }

  if (registerForm) {
    // the capacity can't be above the limits of the chosen type (the server checks it again)
    V.addRule(registerForm, function () {
      var type = types.filter(function (t) { return String(t.id) === typeSelect.value; })[0];
      var problems = [];
      if (!type) { return problems; }
      var kg = V.toNumber(document.getElementById("max-weight").value);
      var m3 = V.toNumber(document.getElementById("max-volume").value);
      if (kg > type.limit_weight_kg) {
        problems.push({ el: document.getElementById("max-weight"), message: "A " + type.name + " carries at most " + number(type.limit_weight_kg) + " kg" });
      }
      if (m3 > type.limit_vol_m3) {
        problems.push({ el: document.getElementById("max-volume"), message: "A " + type.name + " carries at most " + number(type.limit_vol_m3) + " m³" });
      }
      return problems;
    });

    registerForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;                      // the answer of the server decides the message
      var button = registerForm.querySelector('[type="submit"]');
      button.disabled = true;

      RelayAPI.post("api/vehicles.php", new FormData(registerForm)).then(function (res) {
        registerForm.relayKeepAlert = true;           // keep the message after reset()
        registerForm.reset();
        V.showAlert(registerForm, "success", "<strong>✓</strong> Vehicle " + escapeHtml(res.data.license_plate) +
          " submitted. It stays \"Pending Staff approval\" until Staff checks its certificates.");
        return load();
      }).catch(function (err) {
        showServerErrors(registerForm, err, function (field) {
          return registerForm.querySelector('[name="' + field + '"]');
        });
      }).then(function () { button.disabled = false; });
    });
  }

  /* 3. "Update documents" pop-up */
  var sections = [
    { type: "insurance",  date: document.getElementById("docs-ins-date"),  file: document.getElementById("docs-ins-file") },
    { type: "inspection", date: document.getElementById("docs-insp-date"), file: document.getElementById("docs-insp-file") }
  ];

  function openDialog(vehicleId) {
    var v = vehicles.filter(function (x) { return x.id === vehicleId; })[0];
    if (!v || !dialog) { return; }
    docsForm.reset();
    document.getElementById("docs-vehicle-id").value = v.id;
    dialog.querySelector("[data-docs-vehicle]").textContent = v.type + " • " + v.license_plate;
    if (dialog.showModal) { dialog.showModal(); } else { dialog.setAttribute("open", ""); }
  }

  function closeDialog() {
    if (dialog.close) { dialog.close(); } else { dialog.removeAttribute("open"); }
  }

  list.addEventListener("click", function (e) {
    var button = e.target.closest("[data-update]");
    if (!button) { return; }
    e.preventDefault();
    openDialog(Number(button.getAttribute("data-update")));
  });

  if (dialog) {
    dialog.querySelectorAll("[data-close]").forEach(function (b) { b.addEventListener("click", closeDialog); });

    // at least one certificate; a file needs its expiry date
    V.addRule(docsForm, function () {
      var problems = [];
      var chosen = sections.filter(function (s) { return s.file.files.length > 0; });
      if (!chosen.length) {
        problems.push({ message: "Upload at least one certificate (insurance or inspection)." });
      }
      chosen.forEach(function (s) {
        if (!s.date.value) { problems.push({ el: s.date, message: "Required field — the expiry date of this certificate" }); }
      });
      return problems;
    });

    docsForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      var vehicleId = document.getElementById("docs-vehicle-id").value;
      var button = docsForm.querySelector('[type="submit"]');
      button.disabled = true;

      // one POST per certificate, one after the other
      var chain = Promise.resolve();
      sections.filter(function (s) { return s.file.files.length > 0; }).forEach(function (s) {
        chain = chain.then(function () {
          var data = new FormData();
          data.append("vehicle_id", vehicleId);
          data.append("doc_type", s.type);
          data.append("expiry_date", s.date.value);
          data.append("document_file", s.file.files[0]);
          return RelayAPI.post("api/vehicle-documents.php", data).catch(function (err) {
            err.section = s;
            throw err;
          });
        });
      });

      chain.then(function () {
        V.showAlert(docsForm, "success", "<strong>✓</strong> Sent to Staff for approval.");
        return load().then(function () { setTimeout(closeDialog, 1200); });
      }).catch(function (err) {
        showServerErrors(docsForm, err, function (field) {
          if (!err.section) { return null; }
          return field === "expiry_date" ? err.section.date : field === "document_file" ? err.section.file : null;
        });
      }).then(function () { button.disabled = false; });
    });
  }

  /* START */
  load().then(function () {
    // a link from an alert elsewhere: courier-vehicles.html?plate=45-ZZ-11 opens the pop-up
    var plate = new URLSearchParams(window.location.search).get("plate");
    var v = vehicles.filter(function (x) { return x.license_plate === plate; })[0];
    if (v && v.status !== "pending") { openDialog(v.id); }
  });
  if (registerForm) { loadTypes(); }
})();


