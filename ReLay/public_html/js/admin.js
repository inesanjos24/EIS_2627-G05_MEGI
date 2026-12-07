/* =========================================================
   Relay - Admin pages (layout of the Sprint 2 Figma)
   ---------------------------------------------------------
   1. Staff pending validation (Staff management + Profile)
   2. All staff: status filter, 10 per page, deactivate / reactivate
   3. Operational dashboard: period label + Import / Export CSV pop-up
   4. Finance: period, revenue per month, pricing rates

   Sprint 2, phase A: the pages still run on the sample data
   below. When the API is ready, each SAMPLE_* is replaced by a
   RelayAPI call (api/staff-validation.php, api/admin-stats.php,
   api/csv.php, api/settings.php) and prices come from
   PricingService on the server.

   The Validate / Reject buttons are handled by app.js (section 12),
   which also logs them in "Recent activity": this file only reacts
   after it, so it must be loaded AFTER app.js.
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

  function two(n) { return (n < 10 ? "0" : "") + n; }
  function today() {
    var d = new Date();
    return two(d.getDate()) + "/" + two(d.getMonth() + 1) + "/" + d.getFullYear();
  }
  function isoDate(d) { return d.getFullYear() + "-" + two(d.getMonth() + 1) + "-" + two(d.getDate()); }
  // "08/01/2026" -> Date
  function parsePt(s) { var p = s.split("/"); return new Date(Number(p[2]), Number(p[1]) - 1, Number(p[0])); }

  // 3482 -> "3 482 €", 6.18 -> "6.18 €" (format used in the Figma)
  function money(n, decimals) {
    var parts = Number(n).toFixed(decimals == null ? 2 : decimals).split(".");
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, " ");
    return parts.join(".") + " €";
  }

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

  /* RelayAPI (js/api.js, Inês) answers with {"data": …} or {"error": …}.
     This is the only place that depends on how it hands them back:
     resolves with the data, rejects with an Error that has .status and,
     on 422, .fields (field -> message). */
  function api(method, url, body) {
    return Promise.resolve()
      .then(function () { return window.RelayAPI[method](url, body); })
      .then(function (res) {
        if (res && typeof res === "object" && "error" in res) { throw res; }
        return res && typeof res === "object" && "data" in res ? res.data : res;
      })
      .catch(function (res) {
        if (res instanceof Error && !res.body) { throw res; }
        var payload = (res && res.body) || res || {};
        var err = new Error(payload.error || (res && res.message) || "Request failed.");
        err.status = res && res.status;
        err.fields = payload.fields;
        throw err;
      });
  }

  function download(filename, rows) {
    var csv = rows.map(function (r) {
      return r.map(function (value) {
        var s = String(value == null ? "" : value);
        return /[",\n;]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
      }).join(",");
    }).join("\r\n");
    var blob = new Blob(["﻿" + csv], { type: "text/csv;charset=utf-8" });
    var a = document.createElement("a");
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
  }

  /* ---------------------------------------------------------
     Sample data (replaced by the API in phase D)
     --------------------------------------------------------- */
  var SAMPLE_STAFF = [
    { id: 1, name: "Ana Marques",   email: "ana.marques@relay.pt",   phone: "+351 912 345 670", nif: "234 567 890", since: "08/01/2026", status: "active" },
    { id: 2, name: "Carla Nunes",   email: "carla.nunes@relay.pt",   phone: "+351 913 456 781", nif: "245 678 901", since: "14/03/2026", status: "active" },
    { id: 3, name: "Hugo Ferreira", email: "hugo.ferreira@relay.pt", phone: "+351 914 567 892", nif: "256 789 012", since: "30/06/2026", status: "active" },
    { id: 4, name: "Marta Costa",   email: "marta.costa@relay.pt",   phone: "+351 915 678 903", nif: "267 890 123", since: "05/02/2026", status: "active" },
    { id: 5, name: "Paulo Sousa",   email: "paulo.sousa@relay.pt",   phone: "+351 916 789 014", nif: "278 901 234", since: "10/10/2026", status: "active" },
    { id: 6, name: "Sara Matos",    email: "sara.matos@relay.pt",    phone: "+351 917 890 125", nif: "289 012 345", since: "09/09/2026", status: "active" },
    { id: 7, name: "Tiago Ramos",   email: "tiago.ramos@relay.pt",   phone: "+351 918 901 236", nif: "201 234 567", since: "02/05/2026", status: "inactive" }
  ];

  var SAMPLE_USERS = [
    { name: "Ana Martins", email: "ana.martins@mail.pt", phone: "+351 912 000 111", nif: "245 000 111", created: "12/03/2026" },
    { name: "Luís Rocha",  email: "luis.rocha@mail.pt",  phone: "+351 913 000 222", nif: "236 000 222", created: "18/11/2026" }
  ];
  var SAMPLE_COURIERS = [
    { name: "João Silva",  email: "joao.silva@mail.pt",  phone: "+351 914 000 333", nif: "227 000 333", status: "active", created: "02/02/2026" },
    { name: "Marta Lopes", email: "marta.lopes@mail.pt", phone: "+351 915 000 444", nif: "218 000 444", status: "active", created: "21/04/2026" },
    { name: "Rui Costa",   email: "rui.costa@mail.pt",   phone: "+351 916 000 555", nif: "209 000 555", status: "active", created: "07/11/2026" }
  ];
  var SAMPLE_VEHICLES = [
    { plate: "45-ZZ-11", type: "Moto", model: "Honda PCX 125", kg: 30,  m3: 0.1, courier: "joao.silva@mail.pt",  insurance: "2027-03-10", inspection: "2027-01-22", created: "03/02/2026" },
    { plate: "77-AB-90", type: "Van",  model: "Renault Kangoo", kg: 800, m3: 6,   courier: "marta.lopes@mail.pt", insurance: "2027-05-02", inspection: "2026-12-15", created: "25/04/2026" },
    { plate: "12-QR-34", type: "Van",  model: "Citroën Berlingo", kg: 700, m3: 3.8, courier: "rui.costa@mail.pt",   insurance: "2027-08-19", inspection: "2027-06-30", created: "10/11/2026" }
  ];
  var SAMPLE_ORDERS = [
    { id: 1042, client: "ana.martins@mail.pt", status: "in_progress", o: [41.1780, -8.5980], d: [41.1496, -8.6110], kg: 4.5, m3: 0.03, price: 10.3, created: "27/11/2026" },
    { id: 1038, client: "luis.rocha@mail.pt",  status: "completed",   o: [41.1579, -8.6291], d: [41.1621, -8.5833], kg: 1.2, m3: 0.01, price: 5.62, created: "02/10/2026" },
    { id: 1044, client: "ana.martins@mail.pt", status: "initiated",   o: [41.1450, -8.6100], d: [41.1700, -8.6000], kg: 3,   m3: 0.02, price: 7.9,  created: "29/11/2026" }
  ];

  // heaviest load each vehicle type may declare (same as js/data.js)
  var TYPE_LIMITS = { Bike: 15, Moto: 30, Van: 800, Truck: 3500 };

  /* ---------------------------------------------------------
     1 + 2. Staff management (and the pending list on Profile)
     With js/api.js: api/staff-validation.php (StaffValidationService).
     Without it: SAMPLE_STAFF and the rows written in the HTML, and the
     Validate / Reject buttons are handled by app.js (section 12).
     users.status 'inactive' is shown as "Deactivated".
     --------------------------------------------------------- */
  var USE_API = !!window.RelayAPI;
  var STAFF_URL = "api/staff-validation.php";
  var validations = $("[data-validations]");
  var pendingBody = $("#pending-staff");
  var pendingEmpty = $("[data-pending-empty]");

  // "2026-09-29T16:40:00" -> "29/09/2026"
  function ptDate(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    return m ? m[3] + "/" + m[2] + "/" + m[1] : "";
  }

  // same as app.js: <p data-count="selector"> shows how many elements match
  function recount() {
    $all("[data-count]").forEach(function (el) {
      el.textContent = document.querySelectorAll(el.getAttribute("data-count")).length;
    });
    if (pendingEmpty) { pendingEmpty.hidden = $all("#pending-staff tr[data-pending]").length > 0; }
  }

  function showCounts(counts) {
    $all("[data-staff-count]").forEach(function (el) {
      var key = el.getAttribute("data-staff-count");
      if (key in counts) { el.textContent = counts[key]; }
    });
    if (validations && "validations_this_month" in counts) { validations.textContent = counts.validations_this_month; }
  }

  // Pending requests from the API. The buttons use data-staff-action
  // (not data-decision) so app.js leaves them alone: the badge only
  // appears after the server has saved the decision.
  function renderPending(list) {
    if (!pendingBody) { return; }
    pendingBody.innerHTML = list.map(function (s) {
      return '<tr data-pending data-id="' + s.id + '" data-name="' + escapeHtml(s.name) + '"><td>' + escapeHtml(s.name) +
        "</td><td>" + escapeHtml(s.email) + "</td><td>" + escapeHtml(s.phone || "") + "</td><td>" + ptDate(s.requested_at) +
        '</td><td><div class="actions">' +
        '<button type="button" class="btn btn-sm btn-primary" data-staff-action="validate">✓ Validate</button>' +
        '<button type="button" class="btn btn-sm btn-danger" data-staff-action="reject">✕ Reject</button></div></td></tr>';
    }).join("");
    recount();
  }

  if (USE_API && pendingBody) {
    pendingBody.addEventListener("click", function (e) {
      var btn = e.target.closest("[data-staff-action]");
      if (!btn) { return; }
      var row = btn.closest("tr");
      var cell = btn.closest("td");
      var validated = btn.getAttribute("data-staff-action") === "validate";
      var old = $(".action-error", cell);
      if (old) { old.remove(); }
      $all("button", cell).forEach(function (b) { b.disabled = true; });

      api("post", STAFF_URL, { id: Number(row.getAttribute("data-id")), action: btn.getAttribute("data-staff-action") })
        .then(function (res) {
          var word = validated ? "Validated" : "Rejected";
          var badge = validated ? "badge-green" : "badge-red";
          row.removeAttribute("data-pending");
          cell.innerHTML = '<span class="badge ' + badge + '">' + (validated ? "✓ " : "✕ ") + word + "</span>";
          loadActivity();   // the server wrote the line in admin_activity
          showCounts(res.counts);
          recount();
          if (validated) { document.dispatchEvent(new CustomEvent("relay:staff-changed", { detail: { id: res.staff.id } })); }
        })
        .catch(function (err) {
          $all("button", cell).forEach(function (b) { b.disabled = false; });
          cell.insertAdjacentHTML("beforeend", '<small class="action-error text-red">' + escapeHtml(err.message) + "</small>");
        });
    });
  }

  if (!USE_API) {
    // app.js replaces the buttons with a badge on click, so the row is read
    // here in the capture phase (before app.js) and handled right after it.
    document.addEventListener("click", function (e) {
      var btn = e.target.closest("#pending-staff [data-decision]");
      if (!btn) { return; }
      var row = btn.closest("tr");
      var validated = btn.getAttribute("data-decision") === "Validated";
      setTimeout(function () {
        if (pendingEmpty) { pendingEmpty.hidden = $all("#pending-staff tr[data-pending]").length > 0; }
        if (validated && row && row.hasAttribute("data-email")) {
          // the validated account joins "All staff"
          var id = Date.now();
          SAMPLE_STAFF.push({ id: id, name: row.getAttribute("data-name"), email: row.getAttribute("data-email"),
                              since: today(), status: "active" });
          if (validations) { validations.textContent = Number(validations.textContent) + 1; }
          document.dispatchEvent(new CustomEvent("relay:staff-changed", { detail: { id: id } }));
        }
      }, 0);
    }, true);
  }

  /* ---------------------------------------------------------
     Recent activity (Profile) — api/admin-activity.php.
     Without js/api.js the lines written in the HTML stay.
     --------------------------------------------------------- */
  var ACTIVITY = {
    staff_validated:   { badge: "badge-green", label: "Validated",   title: "Validated staff account" },
    staff_rejected:    { badge: "badge-red",   label: "Rejected",    title: "Rejected staff request" },
    staff_deactivated: { badge: "badge-red",   label: "Deactivated", title: "Deactivated staff account" },
    staff_reactivated: { badge: "badge-green", label: "Reactivated", title: "Reactivated staff account" },
    pricing_updated:   { badge: "badge-amber", label: "Pricing",     title: "Updated pricing rates" },
    profile_updated:   { badge: "badge-blue",  label: "Profile",     title: "Updated personal information" },
    csv_imported:      { badge: "badge-gray",  label: "CSV",         title: "Imported CSV" },
    csv_exported:      { badge: "badge-gray",  label: "CSV",         title: "Exported CSV" }
  };

  // "2026-12-03T10:24:00" -> "Today, 10:24" / "Yesterday, 17:02" / "29/09/2026"
  function whenShort(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(iso || "");
    if (!m) { return ""; }
    var day = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    var now = new Date();
    var todayStart = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    var diff = Math.round((todayStart - day) / 86400000);
    if (diff === 0) { return "Today, " + m[4] + ":" + m[5]; }
    if (diff === 1) { return "Yesterday, " + m[4] + ":" + m[5]; }
    return m[3] + "/" + m[2] + "/" + m[1];
  }

  function activityLine(a) {
    var kind = ACTIVITY[a.action] || { badge: "badge-gray", label: "Admin", title: a.action };
    // who or what it was about: the staff member, else the details, else the admin
    var about = a.target_name || (a.action === "profile_updated" ? a.admin_name : a.details) || a.admin_name || "";
    return '<li><span class="badge ' + kind.badge + '">' + kind.label + "</span><div><strong>" + escapeHtml(kind.title) +
      "</strong><small>" + escapeHtml(about) + '</small></div><time datetime="' + escapeHtml(a.created_at) + '">' +
      whenShort(a.created_at) + "</time></li>";
  }

  var activityList = $(".activity");
  function loadActivity() {
    if (!USE_API || !activityList) { return; }
    api("get", "api/admin-activity.php?limit=4").then(function (list) {
      activityList.innerHTML = list.map(activityLine).join("") ||
        '<li class="text-muted text-13">No activity yet.</li>';
      // the newest line is highlighted when it was just added
      if (list[0] && Date.now() - new Date(list[0].created_at).getTime() < 60000) {
        activityList.firstElementChild.classList.add("row-new");
      }
    }).catch(function () {
      activityList.innerHTML = '<li class="text-red text-13">Could not load the recent activity.</li>';
    });
  }
  loadActivity();

  // Where "All staff" gets its rows: the API or SAMPLE_STAFF.
  // load() resolves with {items, total, page, pages, counts}.
  var staffSource = USE_API ? {
    load: function (filter, page) {
      var self = this;
      return api("get", STAFF_URL + "?status=" + encodeURIComponent(filter) + "&page=" + page).then(function (d) {
        // only on the first load: later reloads keep the ✓ / ✕ badges in place
        if (!self.pendingShown) { renderPending(d.pending); self.pendingShown = true; }
        return {
          items: d.staff.items.map(function (s) {
            return { id: s.id, name: s.name, email: s.email, status: s.status, since: ptDate(s.member_since) };
          }),
          total: d.staff.total, page: d.staff.page, pages: d.staff.pages, counts: d.counts
        };
      });
    },
    act: function (id, action) { return api("post", STAFF_URL, { id: Number(id), action: action }); }
  } : {
    PAGE_SIZE: 10,
    load: function (filter, page) {
      var rows = SAMPLE_STAFF
        .filter(function (s) { return filter === "all" || s.status === filter; })
        .sort(function (a, b) { return a.name.localeCompare(b.name, "pt"); });
      var pages = Math.max(1, Math.ceil(rows.length / this.PAGE_SIZE));
      page = Math.min(page, pages);
      var counts = { active: 0, inactive: 0 };
      SAMPLE_STAFF.forEach(function (s) { counts[s.status] += 1; });
      return Promise.resolve({
        items: rows.slice((page - 1) * this.PAGE_SIZE, page * this.PAGE_SIZE),
        total: rows.length, page: page, pages: pages, counts: counts
      });
    },
    act: function (id, action) {
      var s = SAMPLE_STAFF.filter(function (x) { return String(x.id) === String(id); })[0];
      s.status = action === "deactivate" ? "inactive" : "active";
      return Promise.resolve();
    }
  };

  /* All staff: alphabetical, 10 per page. Deactivate keeps the account
     (it can't sign in any more); Reactivate turns it back on. */
  (function () {
    var body = $("#staff-body");
    if (!body) {
      // Profile page: only the pending list and the counts
      if (USE_API && pendingBody) {
        staffSource.load("all", 1).then(function (d) { showCounts(d.counts); }).catch(function () {
          pendingBody.innerHTML = '<tr><td colspan="5" class="text-red">Could not load the staff requests.</td></tr>';
        });
      }
      return;
    }

    var page = 1;
    var filter = $("#staff-status");
    var empty = $("[data-staff-empty]");
    var pager = $("[data-staff-pager]");
    var dialog = $("#deactivate-staff");
    var confirmBtn = $("[data-confirm-deactivate]", dialog);
    var shownRows = [];
    var toDeactivate = null;
    var highlight = null;

    function row(s) {
      var active = s.status === "active";
      var cls = String(s.id) === String(highlight) ? ' class="row-new"' : "";
      return "<tr" + cls + "><td>" + escapeHtml(s.name) + "</td><td>" + escapeHtml(s.email) + "</td><td>" +
        escapeHtml(s.since) + "</td><td" + (active ? "" : ' class="status-off"') + ">" +
        (active ? "Active" : "Deactivated") + "</td><td>" +
        (active
          ? '<button type="button" class="btn btn-sm btn-danger btn-deactivate" data-deactivate="' + s.id + '">⊘ Deactivate</button>'
          : '<button type="button" class="btn btn-sm btn-primary btn-reactivate" data-reactivate="' + s.id + '">↻ Reactivate</button>') +
        "</td></tr>";
    }

    function render() {
      return staffSource.load(filter.value, page).then(function (d) {
        page = d.page;
        shownRows = d.items;
        body.innerHTML = d.items.map(row).join("");
        highlight = null;
        empty.hidden = d.total > 0;
        renderPager(d.pages, d.total);
        showCounts(d.counts);
      }).catch(function () {
        body.innerHTML = '<tr><td colspan="5" class="text-red">Could not load the staff accounts. Try again later.</td></tr>';
        pager.hidden = true;
      });
    }

    function renderPager(pages, total) {
      pager.hidden = pages < 2;
      if (pages < 2) { pager.innerHTML = ""; return; }
      var html = '<span class="info">' + total + " accounts</span>" +
        '<button type="button" data-page="' + (page - 1) + '"' + (page === 1 ? " disabled" : "") + ' aria-label="Previous page">‹</button>';
      for (var i = 1; i <= pages; i += 1) {
        html += '<button type="button" data-page="' + i + '"' + (i === page ? ' aria-current="page"' : "") + ">" + i + "</button>";
      }
      html += '<button type="button" data-page="' + (page + 1) + '"' + (page === pages ? " disabled" : "") + ' aria-label="Next page">›</button>';
      pager.innerHTML = html;
    }

    function byId(id) { return shownRows.filter(function (s) { return String(s.id) === String(id); })[0]; }

    function act(id, action) {
      return staffSource.act(id, action).then(function () {
        highlight = id;
        return render();
      });
    }

    filter.addEventListener("change", function () { page = 1; render(); });
    pager.addEventListener("click", function (e) {
      var b = e.target.closest("[data-page]");
      if (b && !b.disabled) { page = Number(b.getAttribute("data-page")); render(); }
    });

    body.addEventListener("click", function (e) {
      var del = e.target.closest("[data-deactivate]");
      var re = e.target.closest("[data-reactivate]");
      if (del) {
        toDeactivate = byId(del.getAttribute("data-deactivate"));
        $("[data-deactivate-sub]", dialog).textContent = toDeactivate.name + " · " + toDeactivate.email;
        var old = $(".action-error", dialog);
        if (old) { old.remove(); }
        openDialog(dialog);
      }
      if (re) {
        re.disabled = true;
        act(re.getAttribute("data-reactivate"), "reactivate").catch(function (err) {
          re.disabled = false;
          re.insertAdjacentHTML("afterend", '<small class="action-error text-red">' + escapeHtml(err.message) + "</small>");
        });
      }
    });

    confirmBtn.addEventListener("click", function () {
      if (!toDeactivate) { return; }
      confirmBtn.disabled = true;
      act(toDeactivate.id, "deactivate").then(function () {
        toDeactivate = null;
        closeDialog(dialog);
      }).catch(function (err) {
        confirmBtn.closest(".modal-actions").insertAdjacentHTML("beforebegin",
          '<p class="action-error text-red text-14">' + escapeHtml(err.message) + "</p>");
      }).then(function () { confirmBtn.disabled = false; });
    });

    // a request validated above joins this list
    document.addEventListener("relay:staff-changed", function (e) {
      highlight = e.detail && e.detail.id;
      render();
    });
    render();
  })();

  /* ---------------------------------------------------------
     3. Operational dashboard: period label + CSV pop-up
     --------------------------------------------------------- */
  var PERIODS = {
    "7d":   { label: "last 7 days",  days: 7 },
    "30d":  { label: "last 30 days", days: 30 },
    "year": { label: "this year",    days: null }
  };

  (function () {
    var period = $("#period");
    var label = $("[data-period-label]");
    if (period && label) {
      period.addEventListener("change", function () {
        label.textContent = "Overview • " + PERIODS[period.value].label;
      });
    }

    var dialog = $("#csv-dialog");
    if (!dialog || !V) { return; }

    var sub = $("[data-csv-sub]", dialog);
    var tabs = $all("[data-tab]", dialog);
    var exportForm = $("#csv-export");
    var importForm = $("#csv-import");
    var from = $("#export-from");
    var to = $("#export-to");

    var SUBTITLES = { "export": "Uses the period selected on the dashboard", "import": "Add records in bulk from a CSV file" };

    function showTab(name) {
      tabs.forEach(function (t) {
        var on = t.getAttribute("data-tab") === name;
        t.setAttribute("aria-selected", String(on));
        t.tabIndex = on ? 0 : -1;
      });
      exportForm.hidden = name !== "export";
      importForm.hidden = name !== "import";
      sub.textContent = SUBTITLES[name];
    }
    tabs.forEach(function (t) {
      t.addEventListener("click", function () { showTab(t.getAttribute("data-tab")); });
      t.addEventListener("keydown", function (e) {
        if (e.key !== "ArrowRight" && e.key !== "ArrowLeft") { return; }
        var next = tabs[(tabs.indexOf(t) + 1) % tabs.length];
        next.focus();
        showTab(next.getAttribute("data-tab"));
      });
    });

    // From / To start with the dashboard's period
    function presetDates() {
      var p = PERIODS[period ? period.value : "7d"];
      var end = new Date();
      var start = new Date();
      if (p.days) { start.setDate(start.getDate() - (p.days - 1)); } else { start = new Date(end.getFullYear(), 0, 1); }
      from.value = isoDate(start);
      to.value = isoDate(end);
    }

    $("[data-open-csv]").addEventListener("click", function () {
      presetDates();
      $("[data-export-status]").textContent = "";
      showTab("export");
      openDialog(dialog);
    });

    /* ----- Export ----- */
    var EXPORT = {
      users: {
        head: ["name", "email", "phone", "nif", "created_at"],
        rows: function () { return SAMPLE_USERS.map(function (u) { return { created: u.created, cells: [u.name, u.email, u.phone, u.nif] }; }); }
      },
      staff: {
        head: ["name", "email", "phone", "nif", "status", "created_at"],
        rows: function () { return SAMPLE_STAFF.map(function (s) { return { created: s.since, cells: [s.name, s.email, s.phone || "", s.nif || "", s.status] }; }); }
      },
      couriers: {
        head: ["name", "email", "phone", "nif", "status", "created_at"],
        rows: function () { return SAMPLE_COURIERS.map(function (c) { return { created: c.created, cells: [c.name, c.email, c.phone, c.nif, c.status] }; }); }
      },
      vehicles: {
        head: ["plate", "vehicle_type", "model", "max_weight_kg", "max_vol_m3", "courier_email", "insurance_expiry", "inspection_expiry", "created_at"],
        rows: function () { return SAMPLE_VEHICLES.map(function (v) { return { created: v.created, cells: [v.plate, v.type, v.model, v.kg, v.m3, v.courier, v.insurance, v.inspection] }; }); }
      },
      orders: {
        head: ["id", "client_email", "status", "origin_lat", "origin_lng", "destination_lat", "destination_lng", "weight_kg", "volume_m3", "price_eur", "created_at"],
        rows: function () {
          return SAMPLE_ORDERS.map(function (o) {
            return { created: o.created, cells: [o.id, o.client, o.status, o.o[0], o.o[1], o.d[0], o.d[1], o.kg, o.m3, o.price.toFixed(2)] };
          });
        }
      }
    };

    V.addRule(exportForm, function () {
      if (from.value && to.value && from.value > to.value) {
        return [{ el: to, message: "The end date must be on or after the start date" }];
      }
      return [];
    });

    var exportStatus = $("[data-export-status]");
    function exportDone(name, count) {
      exportStatus.classList.remove("text-red");
      exportStatus.textContent = "✓ " + name + " — " + count + " row" + (count === 1 ? "" : "s") +
        (from.value || to.value ? " created in the chosen dates" : "") + ". Passwords are never exported.";
    }

    exportForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      var entity = $("#export-entity").value;
      if (USE_API) {
        // CsvService reads the rows; the file is written here
        var submit = $('[type="submit"]', exportForm);
        submit.disabled = true;
        exportStatus.textContent = "Preparing the file…";
        api("get", "api/csv.php?entity=" + encodeURIComponent(entity) + "&from=" + encodeURIComponent(from.value) +
            "&to=" + encodeURIComponent(to.value)).then(function (d) {
          download(d.filename, [d.head].concat(d.rows));
          exportDone(d.filename, d.count);
        }).catch(function (err) {
          exportStatus.classList.add("text-red");
          exportStatus.textContent = "✕ " + err.message;
        }).then(function () { submit.disabled = false; });
        return;
      }
      var spec = EXPORT[entity];
      var rows = spec.rows().filter(function (r) {
        var d = isoDate(parsePt(r.created));
        return (!from.value || d >= from.value) && (!to.value || d <= to.value);
      });
      var name = "relay-" + entity + "-" + isoDate(new Date()) + ".csv";
      download(name, [spec.head].concat(rows.map(function (r) { return r.cells.concat([isoDate(parsePt(r.created))]); })));
      exportDone(name, rows.length);
    });

    /* ----- Import ----- */
    var IMPORT = {
      users:    { label: "Users",    head: ["name", "email", "phone", "nif", "password"] },
      staff:    { label: "Staff",    head: ["name", "email", "phone", "nif", "password"] },
      couriers: { label: "Couriers", head: ["name", "email", "phone", "nif", "password"] },
      vehicles: { label: "Vehicles", head: ["plate", "vehicle_type", "model", "max_weight_kg", "max_vol_m3", "courier_email", "insurance_expiry", "inspection_expiry"] },
      orders:   { label: "Orders",   head: ["client_email", "origin_lat", "origin_lng", "destination_lat", "destination_lng", "weight_kg", "volume_m3"] }
    };

    var entitySel = $("#import-entity");
    var templateBtn = $("[data-csv-template]");
    var fileInput = $("#csv-file");
    var result = $("[data-import-result]");
    var parsed = null; // { header, rows } of the chosen file

    function syncTemplate() {
      templateBtn.textContent = "Download the " + IMPORT[entitySel.value].label + " template (.csv)";
      result.hidden = true;
    }
    entitySel.addEventListener("change", syncTemplate);
    templateBtn.addEventListener("click", function () {
      download("relay-" + entitySel.value + "-template.csv", [IMPORT[entitySel.value].head]);
    });
    syncTemplate();

    // small CSV reader: quoted cells, "" inside quotes, , or ; separators
    function parseCsv(text) {
      var first = text.split(/\r?\n/)[0] || "";
      var sep = first.split(";").length > first.split(",").length ? ";" : ",";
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

    // after app.js has written "✓ name", add the number of rows
    fileInput.addEventListener("change", function () {
      parsed = null;
      result.hidden = true;
      var f = fileInput.files[0];
      if (!f) { return; }
      var reader = new FileReader();
      reader.onload = function () {
        var rows = parseCsv(String(reader.result).replace(/^﻿/, ""));
        var header = (rows.shift() || []).map(function (h) { return h.trim().toLowerCase(); });
        parsed = { header: header, rows: rows };
        $(".dz-text", fileInput.closest(".dropzone")).innerHTML = "<strong>✓ " + escapeHtml(f.name) + "</strong><small>" +
          rows.length + " row" + (rows.length === 1 ? "" : "s") + " • click to replace</small>";
      };
      reader.readAsText(f);
    });

    V.addRule(importForm, function () {
      var f = fileInput.files[0];
      if (!f) { return []; }
      if (!/\.csv$/i.test(f.name)) { return [{ el: fileInput, message: "Choose a .csv file" }]; }
      if (f.size > 2 * 1024 * 1024) { return [{ el: fileInput, message: "The file is larger than 2 MB" }]; }
      return [];
    });

    function known(list, key) {
      var set = {};
      list.forEach(function (x) { set[String(x[key]).toLowerCase()] = true; });
      return set;
    }

    // checks one line; returns an error text or null
    function checkRow(entity, r, seen) {
      var num = function (v) { return toNumber(v); };
      if (entity === "vehicles") {
        var plate = r.plate.trim().toUpperCase();
        var type = r.vehicle_type.trim();
        var kg = num(r.max_weight_kg), m3 = num(r.max_vol_m3);
        if (!/^[A-Z0-9]{2}-[A-Z0-9]{2}-[A-Z0-9]{2}$/.test(plate)) { return "license plate " + (plate || "(empty)") + " is not valid (e.g. 12-AB-34)"; }
        if (seen.plates[plate.toLowerCase()]) { return "license plate " + plate + " already exists"; }
        if (!TYPE_LIMITS[type]) { return "vehicle type \"" + type + "\" doesn't exist (Bike, Moto, Van or Truck)"; }
        if (!r.model.trim()) { return "model is empty or longer than 60 characters"; }
        if (isNaN(kg) || kg <= 0) { return "max weight must be a number greater than 0"; }
        if (kg > TYPE_LIMITS[type]) { return "max weight " + kg + " kg is above the " + type + " limit (" + TYPE_LIMITS[type] + " kg)"; }
        if (isNaN(m3) || m3 <= 0) { return "max volume must be a number greater than 0"; }
        if (!seen.couriers[r.courier_email.trim().toLowerCase()]) { return "courier email not found"; }
        if (!/^\d{4}-\d{2}-\d{2}$/.test(r.insurance_expiry.trim()) || !/^\d{4}-\d{2}-\d{2}$/.test(r.inspection_expiry.trim())) {
          return "expiry dates must be valid dates (YYYY-MM-DD)";
        }
        seen.plates[plate.toLowerCase()] = true;
        return null;
      }
      if (entity === "orders") {
        var lat1 = num(r.origin_lat), lng1 = num(r.origin_lng), lat2 = num(r.destination_lat), lng2 = num(r.destination_lng);
        if (!seen.clients[r.client_email.trim().toLowerCase()]) { return "client email not found"; }
        if ([lat1, lat2].some(function (v) { return isNaN(v) || v < -90 || v > 90; })) { return "latitude must be between −90 and 90"; }
        if ([lng1, lng2].some(function (v) { return isNaN(v) || v < -180 || v > 180; })) { return "longitude must be between −180 and 180"; }
        if (!(num(r.weight_kg) > 0) || !(num(r.volume_m3) > 0)) { return "weight and volume must be numbers greater than 0"; }
        return null;
      }
      // users, staff, couriers
      var email = r.email.trim().toLowerCase();
      if (!r.name.trim()) { return "name is empty"; }
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) { return "email " + (email || "(empty)") + " is not valid"; }
      if (seen.emails[email]) { return "email " + email + " already exists"; }
      if (!/^\+?[0-9 ]{9,18}$/.test(r.phone.trim())) { return "phone number is not valid"; }
      if (!/^\d{9}$/.test(r.nif.replace(/\s/g, ""))) { return "NIF must have 9 digits"; }
      if (r.password.length < 8 || !/\d/.test(r.password)) { return "password needs 8+ characters with a number"; }
      seen.emails[email] = true;
      return null;
    }

    function showResult(ok, errors) {
      var shown = errors.slice(0, 8);
      result.innerHTML = '<p class="summary">' +
        (ok ? '<span class="text-green">✓ ' + ok + " row" + (ok === 1 ? "" : "s") + " imported</span>" : '<span class="text-red">✕ Nothing imported</span>') +
        (errors.length ? '<span class="text-red">✕ ' + errors.length + " row" + (errors.length === 1 ? "" : "s") + " with errors</span>" : "") +
        "</p>" +
        (shown.length ? "<ul>" + shown.map(function (m) { return "<li>" + escapeHtml(m) + "</li>"; }).join("") +
          (errors.length > shown.length ? "<li>…and " + (errors.length - shown.length) + " more</li>" : "") + "</ul>" : "");
      result.hidden = false;
    }
    function showFailure(message) {
      result.innerHTML = '<p class="summary text-red">✕ Nothing imported</p><ul><li>' + escapeHtml(message) + "</li></ul>";
      result.hidden = false;
    }

    importForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      if (!parsed) { return; }   // the file is still being read
      var entity = entitySel.value;

      if (USE_API) {
        // the server checks every row against the database and saves
        // the valid ones in one transaction (CsvService)
        var rows = parsed.rows.map(function (cells) {
          var r = {};
          parsed.header.forEach(function (h, k) { r[h] = cells[k] == null ? "" : String(cells[k]); });
          return r;
        });
        var submit = $('[type="submit"]', importForm);
        submit.disabled = true;
        result.hidden = true;
        api("post", "api/csv.php", { entity: entity, rows: rows }).then(function (d) {
          showResult(d.imported, d.errors.map(function (x) { return "Row " + x.row + " — " + x.message; }));
        }).catch(function (err) { showFailure(err.message); })
          .then(function () { submit.disabled = false; });
        return;
      }

      var expected = IMPORT[entity].head;
      var missing = expected.filter(function (c) { return parsed.header.indexOf(c) === -1; });

      if (missing.length || !parsed.rows.length) {
        showFailure(missing.length ? "Missing columns: " + missing.join(", ") + ". Use the template." : "The file has no data rows.");
        return;
      }

      // emails, plates, couriers and clients that already exist
      var seen = {
        emails: known(SAMPLE_STAFF.concat(SAMPLE_USERS, SAMPLE_COURIERS), "email"),
        plates: known(SAMPLE_VEHICLES, "plate"),
        couriers: known(SAMPLE_COURIERS, "email"),
        clients: known(SAMPLE_USERS, "email")
      };
      var ok = 0, errors = [];
      parsed.rows.forEach(function (cells, i) {
        var r = {};
        parsed.header.forEach(function (h, k) { r[h] = cells[k] == null ? "" : String(cells[k]); });
        var problem = cells.length !== parsed.header.length
          ? "has " + cells.length + " cells, expected " + parsed.header.length
          : checkRow(entity, r, seen);
        if (problem) { errors.push("Row " + (i + 2) + " — " + problem); } else { ok += 1; }
      });
      showResult(ok, errors);
    });
  })();

  /* ---------------------------------------------------------
     4. Finance: period, revenue per month and pricing rates
     --------------------------------------------------------- */
  var FINANCE = {
    month: {
      label: "Overview • November 2026", revenueLabel: "Revenue this month", revenue: 3482, revenueDelta: "+9% vs October",
      avg: 6.18, avgDelta: "+0.22 € vs October", paid: 563, awaiting: 12, rto: 84, rtoOrders: 14,
      chart: { labels: ["Jun", "Jul", "Aug", "Sep", "Oct", "Nov"], values: [2140, 2390, 2610, 2980, 3190, 3482] }
    },
    quarter: {
      label: "Overview • September – November 2026", revenueLabel: "Revenue (3 months)", revenue: 9652, revenueDelta: "+35% vs Jun – Aug",
      avg: 6.05, avgDelta: "+0.31 € vs Jun – Aug", paid: 1596, awaiting: 12, rto: 231, rtoOrders: 38,
      chart: { labels: ["Jun", "Jul", "Aug", "Sep", "Oct", "Nov"], values: [2140, 2390, 2610, 2980, 3190, 3482] }
    },
    year: {
      label: "Overview • 2026", revenueLabel: "Revenue this year", revenue: 25542, revenueDelta: "+31% vs 2025",
      avg: 5.94, avgDelta: "+0.40 € vs 2025", paid: 4298, awaiting: 12, rto: 612, rtoOrders: 101,
      chart: { labels: ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov"],
               values: [1520, 1610, 1780, 1850, 1990, 2140, 2390, 2610, 2980, 3190, 3482] }
    }
  };

  (function () {
    var periodSel = $("#finance-period");
    var chart = $("[data-revenue-chart]");
    if (!periodSel || !chart) { return; }

    function set(key, text) { var el = $('[data-fin="' + key + '"]'); if (el) { el.textContent = text; } }

    function drawChart(series) {
      var max = Math.max.apply(null, series.values);
      var last = series.values.length - 1;
      chart.innerHTML = series.values.map(function (value, i) {
        return '<div class="bar"><span class="num">' + value + '</span><span class="fill' + (i === last ? " orange" : "") +
          '" data-h="' + (value / max * 100) + '"></span><span class="day">' + series.labels[i] + "</span></div>";
      }).join("");
      $all(".fill", chart).forEach(function (f) { f.style.height = f.getAttribute("data-h") + "%"; });
      chart.setAttribute("aria-label", "Revenue per month: " + series.labels.map(function (l, i) {
        return l + " " + money(series.values[i], 0);
      }).join(", "));
    }

    function render() {
      var f = FINANCE[periodSel.value];
      $("[data-finance-label]").textContent = f.label;
      set("revenue-label", f.revenueLabel);
      set("revenue", money(f.revenue, 0));
      set("revenue-delta", f.revenueDelta);
      set("avg", money(f.avg, 2));
      set("avg-delta", f.avgDelta);
      set("paid", String(f.paid));
      set("awaiting", f.awaiting + " awaiting payment");
      set("rto", money(f.rto, 0));
      set("rto-orders", f.rtoOrders + " orders re-weighed");
      drawChart(f.chart);
    }

    // with the API, section 5 below fills the page from api/admin-stats.php
    if (USE_API) { return; }
    periodSel.addEventListener("change", render);
    render();
  })();

  /* ---------------------------------------------------------
     5. Indicators from api/admin-stats.php (StatsService)
     Only with js/api.js; without it the numbers written in the HTML
     and the samples above stay.
     --------------------------------------------------------- */
  // [css colour, legend-dot class] in the order of the legend (Figma)
  var ORDER_COLORS = [["var(--green)", "green"], ["var(--blue)", "blue"], ["var(--blue-light)", "blue-light"],
                      ["#f59e0b", "amber"], ["var(--red)", "red"]];
  var REVENUE_COLORS = [["var(--green)", "green"], ["var(--blue)", "blue"], ["var(--blue-light)", "blue-light"],
                        ["var(--red)", "red"]];

  function pctText(n) { return Math.round(n) + "%"; }

  // sub-line with a sign and a colour: good news green, bad news red
  function setSub(el, text, change, higherIsGood) {
    if (!el) { return; }
    el.textContent = text;
    el.classList.remove("text-green", "text-red", "text-muted");
    el.classList.add(change === 0 ? "text-muted" : ((change > 0) === higherIsGood ? "text-green" : "text-red"));
  }
  function signed(n, decimals) {
    var v = Number(n.toFixed(decimals));
    return (v > 0 ? "+" : v < 0 ? "−" : "") + Math.abs(v).toFixed(decimals);
  }

  function barChart(box, labels, values, highlight, ariaTitle, format) {
    var max = Math.max.apply(null, values.concat([1]));
    box.innerHTML = values.map(function (value, i) {
      return '<div class="bar"><span class="num">' + (format ? format(value) : value) + '</span><span class="fill' +
        (i === highlight ? " orange" : "") + '" data-h="' + (value / max * 100) + '"></span><span class="day">' +
        escapeHtml(labels[i]) + "</span></div>";
    }).join("");
    $all(".fill", box).forEach(function (f) { f.style.height = f.getAttribute("data-h") + "%"; });
    box.setAttribute("aria-label", ariaTitle + ": " + labels.map(function (l, i) {
      return l + " " + (format ? format(values[i]) : values[i]);
    }).join(", "));
  }

  // conic-gradient from a list of percentages, in the colours of the legend
  function donut(el, legend, items, names, colors) {
    var at = 0;
    var stops = items.map(function (it, i) {
      var start = at;
      at += it.pct;
      return colors[i][0] + " " + start + "% " + (i === items.length - 1 ? 100 : at) + "%";
    });
    el.style.background = at > 0 ? "conic-gradient(" + stops.join(", ") + ")" : "var(--gray-200, #e5e7eb)";
    el.setAttribute("aria-label", items.map(function (it, i) { return names[i] + " " + pctText(it.pct); }).join(", "));
    legend.innerHTML = items.map(function (it, i) {
      return '<li><span class="legend-dot ' + colors[i][1] + '"></span>' + names[i] + " &nbsp;" + pctText(it.pct) + "</li>";
    }).join("");
  }

  // Operational dashboard
  (function () {
    var period = $("#period");
    if (!USE_API || !period || !$("[data-dash]")) { return; }

    function dash(key) { return $('[data-dash="' + key + '"]'); }
    function setValue(key, text) { var el = dash(key); if (el) { el.textContent = text; } }

    function render(d) {
      var u = d.users, v = d.vehicles, o = d.orders;
      setValue("clients", u.clients);
      setSub(dash("clients-sub"), "+" + u.clients_new + " this week", u.clients_new, true);
      setValue("couriers", u.couriers);
      setSub(dash("couriers-sub"), "+" + u.couriers_new + " this week", u.couriers_new, true);
      setValue("staff", u.staff);
      // counts, not changes: green as in the Figma
      setSub(dash("staff-sub"), u.staff_pending + " pending", 1, true);
      setValue("vehicles", v.approved);
      setSub(dash("vehicles-sub"), v.expiring + " with expiring docs", 1, true);

      setValue("orders-today", o.today);
      var change = o.yesterday ? (o.today - o.yesterday) / o.yesterday * 100 : (o.today ? 100 : 0);
      setSub(dash("orders-today-sub"), (o.yesterday ? signed(change, 0) + "%" : signed(o.today, 0)) + " vs yesterday", change, true);
      setValue("routes", d.routes.active);
      setSub(dash("routes-sub"), d.routes.consolidated + " consolidated", 1, true);
      setValue("completed", Math.round(o.completed_pct) + "%");
      var dc = o.completed_pct - o.completed_pct_before;
      setSub(dash("completed-sub"), signed(dc, 0) + " p.p.", Math.round(dc), true);
      setValue("cancelled", Math.round(o.cancelled_pct) + "%");
      var dx = o.cancelled_pct - o.cancelled_pct_before;
      setSub(dash("cancelled-sub"), signed(dx, 0) + " p.p.", Math.round(dx), false);

      var chart = $('[data-chart="deliveries"]');
      if (chart) {
        var vals = d.deliveries.values;
        barChart(chart, d.deliveries.labels, vals, vals.indexOf(Math.max.apply(null, vals)), d.deliveries.title);
        var title = $("[data-chart-title]");
        if (title) { title.textContent = d.deliveries.title; }
      }

      var donutEl = $("[data-orders-donut]");
      if (donutEl) {
        donut(donutEl, $("[data-orders-legend]"), o.by_status, ["Completed", "In Progress", "Initiated", "Pending", "Cancelled"], ORDER_COLORS);
      }

      var types = $("[data-vehicle-types]");
      if (types) {
        var most = Math.max.apply(null, v.by_type.map(function (t) { return t.total; }).concat([1]));
        types.innerHTML = v.by_type.map(function (t) {
          return "<li>" + escapeHtml(t.type) + '<span class="track"><span class="fill" style="width:' +
            (t.total / most * 100) + '%"></span>' + t.total + "</span></li>";
        }).join("");
      }

      var top = $("[data-top-couriers]");
      if (top) {
        top.innerHTML = d.top_couriers.map(function (c) {
          return "<tr><td>" + escapeHtml(c.name) + "</td><td>" + c.deliveries + "</td><td>" + Math.round(c.on_time_pct) + "%</td></tr>";
        }).join("") || '<tr><td colspan="3" class="text-muted">No deliveries this month yet.</td></tr>';
      }
    }

    function load() {
      api("get", "api/admin-stats.php?view=dashboard&period=" + encodeURIComponent(period.value)).then(render)
        .catch(function () {
          var label = $("[data-period-label]");
          if (label) { label.textContent = "Could not load the indicators. The numbers shown are examples."; }
        });
    }
    // registered after app.js, so this drawing replaces the sample chart
    period.addEventListener("change", load);
    load();
  })();

  // Profile: active couriers and clients (same numbers as the dashboard)
  (function () {
    var counts = $all("[data-user-count]");
    if (!USE_API || !counts.length) { return; }
    api("get", "api/admin-stats.php?view=dashboard&period=7d").then(function (d) {
      counts.forEach(function (el) { el.textContent = d.users[el.getAttribute("data-user-count")]; });
    }).catch(function () { /* the sample numbers stay */ });
  })();

  // Finance
  (function () {
    var periodSel = $("#finance-period");
    var chart = $("[data-revenue-chart]");
    if (!USE_API || !periodSel || !chart) { return; }

    function set(key, text) { var el = $('[data-fin="' + key + '"]'); if (el) { el.textContent = text; } }
    function sub(key) { return $('[data-fin="' + key + '"]'); }

    function render(f) {
      var p = f.period;
      $("[data-finance-label]").textContent = "Overview • " + p.label;
      set("revenue-label", { month: "Revenue this month", quarter: "Revenue (3 months)", year: "Revenue this year" }[p.code]);
      set("revenue", money(f.revenue, 0));
      var rc = f.revenue_before ? (f.revenue - f.revenue_before) / f.revenue_before * 100 : 0;
      setSub(sub("revenue-delta"), (f.revenue_before ? signed(rc, 0) + "%" : "—") + " vs " + p.compare_label, Math.round(rc), true);
      set("avg", money(f.avg_price, 2));
      var ac = f.avg_price - f.avg_price_before;
      setSub(sub("avg-delta"), signed(ac, 2) + " € vs " + p.compare_label, Number(ac.toFixed(2)), true);
      set("paid", String(f.paid_orders));
      set("awaiting", f.awaiting_payment + " awaiting payment");
      set("rto", money(f.rto_fees, 0));
      set("rto-orders", f.rto_orders + (f.rto_orders === 1 ? " order" : " orders") + " re-weighed");

      var vals = f.per_month.values;
      barChart(chart, f.per_month.labels, vals, vals.length - 1, "Revenue per month",
        function (n) { return Math.round(n).toLocaleString("pt-PT").replace(/\s/g, " "); });

      var donutEl = $("[data-revenue-donut]");
      if (donutEl) {
        donut(donutEl, $("[data-revenue-legend]"), f.components, ["Base fee", "Distance", "Weight", "RTO fees"], REVENUE_COLORS);
      }
    }

    function load() {
      api("get", "api/admin-stats.php?view=finance&period=" + encodeURIComponent(periodSel.value)).then(render)
        .catch(function () {
          $("[data-finance-label]").textContent = "Could not load the indicators. The numbers shown are examples.";
        });
    }
    periodSel.addEventListener("change", load);
    load();
  })();

  // Pricing: the example line follows the rates being typed.
  // Price = Fee_base + km × Rate_km + MAX(kg, m³ × 200) × Rate_kg
  // With js/api.js loaded the rates come from / go to api/settings.php
  // (PricingService on the server); without it the page keeps working
  // on the values written in the HTML.
  (function () {
    var form = $("#pricing-form");
    if (!form) { return; }

    var EXAMPLE = { km: 4.3, kg: 2.0 };
    var fields = { fee_base: $("#fee-base"), rate_km: $("#rate-km"), rate_kg: $("#rate-kg") };
    var names = Object.keys(fields);
    var saved = {};
    var text = $("[data-example-text]");
    var total = $("[data-example-total]");
    var updated = $("[data-pricing-updated]");
    var submit = $('[type="submit"]', form);

    function remember() { names.forEach(function (n) { saved[n] = fields[n].value; }); }

    function draw() {
      var base = toNumber(fields.fee_base.value), rkm = toNumber(fields.rate_km.value), rkg = toNumber(fields.rate_kg.value);
      if ([base, rkm, rkg].some(function (n) { return isNaN(n) || n <= 0; })) {
        text.textContent = "Example • " + EXAMPLE.km + " km, " + EXAMPLE.kg.toFixed(1) + " kg charged: fill in the three rates";
        total.textContent = "—";
        return;
      }
      text.textContent = "Example • " + EXAMPLE.km + " km, " + EXAMPLE.kg.toFixed(1) + " kg charged:  " +
        base.toFixed(2) + " + " + EXAMPLE.km + " × " + rkm.toFixed(2) + " + " + EXAMPLE.kg.toFixed(1) + " × " + rkg.toFixed(2);
      total.textContent = money(base + EXAMPLE.km * rkm + EXAMPLE.kg * rkg, 2);
    }

    // "2026-11-15T10:24:00" -> "15/11/2026 at 10:24"
    function when(iso) {
      var m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(iso || "");
      return m ? m[3] + "/" + m[2] + "/" + m[1] + " at " + m[4] + ":" + m[5] : "";
    }

    function fill(rates) {
      names.forEach(function (n) { fields[n].value = Number(rates[n]).toFixed(2); });
      remember();
      if (rates.updated_at) {
        updated.textContent = "Last changed" + (rates.updated_by_name ? " by " + rates.updated_by_name : "") +
          " on " + when(rates.updated_at);
      }
      draw();
    }

    function clearErrors() {
      if (V) { names.forEach(function (n) { V.clearError(fields[n]); }); }
      var alert = $(".form-alert", form);
      if (alert) { alert.remove(); }
    }

    names.forEach(function (n) { fields[n].addEventListener("input", draw); });

    $("[data-pricing-cancel]", form).addEventListener("click", function () {
      names.forEach(function (n) { fields[n].value = saved[n]; });
      clearErrors();
      draw();
    });

    form.addEventListener("relay:valid", function (e) {
      if (!window.RelayAPI) {
        // no API yet: keep the values in the page only
        remember();
        var d = new Date();
        updated.textContent = "Last changed by Rui Almeida on " + today() + " at " + two(d.getHours()) + ":" + two(d.getMinutes());
        return;
      }
      var success = e.detail.message;
      e.detail.message = null;           // validation.js shows nothing; we answer after the server
      var body = {};
      names.forEach(function (n) { body[n] = toNumber(fields[n].value); });
      submit.disabled = true;
      api("put", "api/settings.php", body).then(function (rates) {
        fill(rates);
        if (V) { V.showAlert(form, "success", "✓ " + escapeHtml(success)); }
      }).catch(function (err) {
        var fieldErrors = (err && err.fields) || {};
        if (V) {
          Object.keys(fieldErrors).forEach(function (n) { if (fields[n]) { V.showError(fields[n], fieldErrors[n]); } });
          V.showAlert(form, "error", escapeHtml((err && err.message) || "Could not save the rates. Try again."));
        }
      }).then(function () { submit.disabled = false; });
    });

    remember();
    draw();
    if (window.RelayAPI) {
      api("get", "api/settings.php").then(fill).catch(function () {
        if (V) { V.showAlert(form, "error", "Could not load the current rates. The values shown may be out of date."); }
      });
    }
  })();
})();
