
(function () {
  "use strict";

  var API = window.RelayAPI;
  var V = window.RelayValidation;
  if (!API) { return; }

  var PAGE = document.body.getAttribute("data-page") || "";
  var content = document.querySelector("[data-staff-content]");

  
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function esc(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : String(text);
    return div.innerHTML;
  }

  // RelayAPI resolves with {"data": …}: keep only the data
  function api(method, url, body) {
    return API[method](url, body).then(function (res) { return res ? res.data : null; });
  }

  function plural(n, word) { return n + " " + word + (n === 1 ? "" : "s"); }

  // "2026-12-09" or "2026-12-09T15:08:00" → "09/12/2026" (with time: "09/12/2026 15:08")
  function ptDate(iso, withTime) {
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/.exec(iso || "");
    if (!m) { return "—"; }
    return m[3] + "/" + m[2] + "/" + m[1] + (withTime && m[4] ? " " + m[4] + ":" + m[5] : "");
  }

  // Date of this computer as "2026-12-09"
  function isoDay(d) {
    return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2);
  }

  // "Today, 14:10" / "Yesterday, 09:12" / "05/12/2026, 14:10" (Figma: Uploaded on)
  function dayAndTime(iso) {
    var m = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/.exec(iso || "");
    if (!m) { return ptDate(iso); }
    var now = new Date();
    var yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
    if (m[1] === isoDay(now)) { return "Today, " + m[2]; }
    if (m[1] === isoDay(yesterday)) { return "Yesterday, " + m[2]; }
    return ptDate(m[1]) + ", " + m[2];
  }

  // "today at 14:10" / "on 05/12/2026 at 14:10" (sub-line of the pop-ups)
  function whenText(iso) {
    var text = dayAndTime(iso);
    var parts = text.split(", ");
    if (parts.length < 2) { return "on " + text; }
    return (/^\d/.test(parts[0]) ? "on " + parts[0] : parts[0].toLowerCase()) + " at " + parts[1];
  }

  function kg(n) { return String(parseFloat(Number(n).toFixed(2))); }

  function setCount(name, value) {
    $all('[data-count="' + name + '"]').forEach(function (el) { el.textContent = value; });
  }

  var toastEl = null;
  var toastTimer = null;
  function toast(message, isError) {
    if (!toastEl) {
      toastEl = document.createElement("div");
      toastEl.className = "relay-toast";
      toastEl.setAttribute("role", "status");
      toastEl.setAttribute("aria-live", "polite");
      document.body.appendChild(toastEl);
    }
    toastEl.textContent = message;
    toastEl.classList.toggle("error", !!isError);
    toastEl.classList.add("show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove("show"); }, 4200);
  }

  function openDialog(dialog) {
    if (dialog.showModal) { if (!dialog.open) { dialog.showModal(); } } else { dialog.setAttribute("open", ""); }
  }
  function closeDialog(dialog) {
    if (dialog.close) { dialog.close(); } else { dialog.removeAttribute("open"); }
  }
  $all("dialog.modal").forEach(function (dialog) {
    $all("[data-close]", dialog).forEach(function (btn) {
      btn.addEventListener("click", function () { closeDialog(dialog); });
    });
    // a click on the dark background closes it too
    dialog.addEventListener("click", function (e) { if (e.target === dialog) { closeDialog(dialog); } });
  });

  // The page is for staff (and admin): anyone else sees why
  function showNoAccess(message) {
    if (!content) { return; }
    content.innerHTML = '<section class="card access-note"><h2 class="card-title">This page is for Relay staff</h2>' +
      '<p class="text-14">' + esc(message) + '</p><p class="mt-12"><a class="btn btn-primary" href="' +
      esc(me && me.home ? me.home : "index.html") + '">Go to my area</a></p></section>';
  }

  function failed(err, what) {
    if (err && err.status === 403) { showNoAccess(err.message); return; }
    toast((what ? what + " " : "") + (err && err.message ? err.message : "Try again later."), true);
  }

  
  var me = null;

  function fillMe(user) {
    me = user;
    $all("[data-me-name]").forEach(function (el) { el.textContent = user.name; });
    $all("[data-me-role]").forEach(function (el) { el.textContent = user.role_label; });
    $all("[data-me-username]").forEach(function (el) { el.textContent = "@" + user.username; });
    $all("[data-me-since]").forEach(function (el) { el.textContent = ptDate(user.member_since); });
    $all("[data-me-avatar]").forEach(function (el) {
      if (user.photo_url) {
        el.style.backgroundImage = 'url("' + user.photo_url.replace(/"/g, "%22") + '")';
        el.style.backgroundSize = "cover";
        el.style.backgroundPosition = "center";
      }
    });
  }

  // "3 alerts": the alerts not read yet (an alert is read once its button is used)
  var pill = $("[data-alerts-pill]");
  function showPill(unread) {
    if (!pill) { return; }
    pill.textContent = plural(unread, "alert");
    pill.classList.toggle("has-unread", unread > 0);
    pill.title = unread ? plural(unread, "document alert") + " not handled yet" : "No new document alerts";
  }
  function refreshPill() {
    if (!pill) { return; }
    api("get", "api/alerts.php?count=1").then(function (d) { showPill(d.unread); })
      .catch(function () { pill.textContent = "alerts"; });
  }

  var whoAmI = api("get", "api/auth.php").then(function (user) {
    if (!user) {
      window.location.href = "login.html";   // not signed in
      return null;
    }
    fillMe(user);
    if (user.role !== "staff" && user.role !== "admin") {
      showNoAccess("You are signed in as " + user.name + " (" + user.role_label + "). This area is only for staff members.");
      return null;
    }
    refreshPill();
    return user;
  });

  
  // Figma: the date in plain text, or only a tag (New document / Expired / Expiring)
  function dateOrTag(doc) {
    if (!doc || !doc.date) { return '<span class="text-muted">—</span>'; }
    var title = ' title="Valid until ' + ptDate(doc.date) + '"';
    if (doc.new) { return '<span class="badge badge-blue"' + title + ">New document</span>"; }
    if (doc.state === "expired") { return '<span class="badge badge-red" title="Expired on ' + ptDate(doc.date) + '">Expired</span>'; }
    if (doc.state === "expiring") {
      return '<span class="badge badge-amber" title="Valid until ' + ptDate(doc.date) + " (" +
        (doc.days_left === 0 ? "today" : plural(doc.days_left, "day") + " left") + ')">Expiring</span>';
    }
    return ptDate(doc.date);
  }

  function why(problem) {
    return problem ? '<small class="why">' + esc(problem.charAt(0).toUpperCase() + problem.slice(1)) + "</small>" : "";
  }

  // ✓ Approve / ✕ Reject (Approve disabled, with the reason, when PHP says it can't be approved)
  function approveReject(target, item, label, request) {
    return '<div class="actions">' +
      '<button type="button" class="btn btn-sm btn-primary" data-act="approve" data-target="' + target + '" data-id="' + item.id + '"' +
        ' data-name="' + esc(label) + '"' + (item.can_approve ? "" : ' disabled title="' + esc(item.problem || "") + '"') + ">✓ Approve</button>" +
      '<button type="button" class="btn btn-sm btn-danger" data-act="reject" data-target="' + target + '" data-id="' + item.id + '"' +
        ' data-name="' + esc(label) + '" data-request="' + esc(request || "") + '">✕ Reject</button>' +
      "</div>";
  }

  function emptyRow(cols, text) {
    return '<tr class="st-empty"><td colspan="' + cols + '">' + esc(text) + "</td></tr>";
  }

  // Couriers pending validation: Name | NIF | Email | Registration date | Documents | Actions
  function pendingCourierRow(c) {
    return "<tr><td>" + esc(c.name) + "</td><td>" + esc(c.nif) + "</td><td>" + esc(c.email) + "</td><td>" + ptDate(c.registered_at) + "</td>" +
      '<td><button type="button" class="btn-link" data-act="courier-docs" data-id="' + c.id + '">' + esc(c.docs_label) + " →</button></td>" +
      "<td>" + approveReject("courier", c, c.name, "account") + why(c.problem) + "</td></tr>";
  }

  var DOC_SHORT = { citizen_card: "Citizen card", passport: "Passport", driving_licence: "Driving licence" };

  // Updated documents pending validation: Courier | Document | Number | Uploaded on | File | Actions
  function updatedDocRow(d) {
    var label = d.courier.name + " — " + (DOC_SHORT[d.type] || d.type_label);
    return "<tr><td>" + esc(d.courier.name) + "</td><td>" + esc(DOC_SHORT[d.type] || d.type_label) + "</td><td>" + esc(d.number) + "</td>" +
      "<td>" + esc(dayAndTime(d.submitted_at)) + "</td>" +
      '<td><a class="btn-link" href="' + esc(d.file_url) + '" target="_blank" rel="noopener">' + esc(d.file_name) + " →</a></td>" +
      "<td>" + approveReject("document", d, label, "documents") + why(d.problem) + "</td></tr>";
  }

  // All couriers: Name | Email | Member since | Vehicles | Status | Actions
  function courierRow(c, highlight) {
    var active = c.status === "active";
    var vehicles = c.approved_vehicles > 0
      ? '<button type="button" class="btn-link" data-act="courier-vehicles" data-id="' + c.id + '" title="' +
        plural(c.approved_vehicles, "approved vehicle") + '">View →</button>'
      : "No vehicles";
    return "<tr" + (highlight ? ' class="row-new"' : "") + "><td>" + esc(c.name) + "</td><td>" + esc(c.email) + "</td><td>" +
      ptDate(c.member_since || c.registered_at) + "</td><td>" + vehicles + "</td><td" + (active ? "" : ' class="status-off"') + ">" +
      esc(c.status_label) + "</td><td>" +
      (active
        ? '<button type="button" class="btn btn-sm btn-danger" data-act="deactivate" data-target="courier" data-id="' + c.id + '" data-name="' + esc(c.name) + '">⊘ Deactivate</button>'
        : '<button type="button" class="btn btn-sm btn-primary" data-act="reactivate" data-target="courier" data-id="' + c.id + '" data-name="' + esc(c.name) + '">↻ Reactivate</button>') +
      "</td></tr>";
  }

  function capacity(v) { return kg(v.capacity_kg) + " kg • " + kg(v.capacity_m3) + " m³"; }

  // Vehicles pending approval: … | Documents "View →" | Actions
  function pendingVehicleRow(v) {
    var label = v.type + " " + v.plate;
    return "<tr><td>" + esc(v.plate) + "</td><td>" + esc(v.type) + "</td><td>" + esc(v.courier.name) + "</td><td>" + capacity(v) +
      "</td><td>" + dateOrTag(v.insurance) + "</td><td>" + dateOrTag(v.inspection) + "</td>" +
      '<td><button type="button" class="btn-link" data-act="vehicle-docs" data-id="' + v.id + '">View →</button></td>' +
      "<td>" + approveReject("vehicle", v, label, v.request === "vehicle" ? "vehicle" : "documents") + why(v.problem) + "</td></tr>";
  }

  var STATUS_BADGE = { approved: "badge-green", pending: "badge-blue", blocked: "badge-red", rejected: "badge-gray", disapproved: "badge-gray" };

  // All vehicles: … | Status | Actions ("View Document" when blocked, "Notify courier" when expiring)
  function vehicleRow(v, highlight) {
    var action = "";
    if (v.action === "notify") {
      action = '<button type="button" class="btn btn-sm btn-amber" data-act="notify" data-target="vehicle" data-id="' + v.id + '">Notify courier</button>';
    } else if (v.action === "view_document") {
      action = '<button type="button" class="btn btn-sm btn-danger" data-act="vehicle-docs" data-id="' + v.id + '">View Document</button>';
    }
    return "<tr" + (highlight ? ' class="row-new"' : "") + "><td>" + esc(v.plate) + "</td><td>" + esc(v.type) + "</td><td>" + esc(v.courier.name) +
      "</td><td>" + capacity(v) + "</td><td>" + dateOrTag(v.insurance) + "</td><td>" + dateOrTag(v.inspection) + "</td>" +
      '<td><span class="badge ' + (STATUS_BADGE[v.status] || "badge-gray") + '">' + esc(v.status_label) + "</span></td><td>" + action + "</td></tr>";
  }

  // Document alerts (Figma): badge, title, line under it and one button. Using the button marks it read.
  function alertRow(a) {
    var button = "";
    if (a.vehicle) {
      if (a.type === "certificate_submitted") {
        button = '<button type="button" class="btn btn-sm btn-outline" data-act="vehicle-docs" data-id="' + a.vehicle.id + '" data-alert="' + a.id + '">Review</button>';
      } else if (a.level === "amber" && a.vehicle.status === "approved") {
        button = '<button type="button" class="btn btn-sm btn-amber" data-act="notify" data-target="vehicle" data-id="' + a.vehicle.id + '" data-alert="' + a.id + '">Notify courier</button>';
      } else {
        button = '<button type="button" class="btn btn-sm btn-danger" data-act="vehicle-docs" data-id="' + a.vehicle.id + '" data-alert="' + a.id + '">View document</button>';
      }
    }
    return '<div class="alert-row ' + esc(a.level) + (a.is_read ? " is-read" : "") + '"' +
      (a.is_read ? ' title="Read on ' + esc(ptDate(a.read_at, true)) + '"' : "") + ">" +
      '<span class="badge badge-' + esc(a.level) + '">' + esc(a.badge) + "</span>" +
      "<div><strong>" + esc(a.title) + "</strong><small>" + esc(a.detail) + "</small></div>" +
      '<div class="alert-actions">' + button + "</div></div>";
  }

  // 1 2 3 … 7 (Figma): first, last, the current one and its neighbours
  function pageList(page, pages) {
    var keep = {};
    [1, pages, page - 1, page, page + 1].forEach(function (n) { keep[n] = true; });
    if (page <= 3) { keep[2] = keep[3] = true; }
    if (page >= pages - 2) { keep[pages - 1] = keep[pages - 2] = true; }
    var list = [];
    var last = 0;
    for (var n = 1; n <= pages; n += 1) {
      if (!keep[n]) { continue; }
      if (n - last > 1) { list.push("…"); }
      list.push(n);
      last = n;
    }
    return list;
  }

  // "Showing 1–10 of 62 vehicles"  ‹ 1 2 3 … 7 ›   (only when there is more than one page)
  function renderPager(pager, list) {
    if (!pager) { return; }
    pager.hidden = list.pages < 2;
    if (list.pages < 2) { pager.innerHTML = ""; return; }
    var noun = pager.getAttribute("data-noun") || "item";
    var from = (list.page - 1) * list.page_size + 1;
    var to = Math.min(list.total, list.page * list.page_size);
    var html = '<span class="info">Showing ' + from + "–" + to + " of " + plural(list.total, noun) + "</span>" +
      '<button type="button" data-page="' + (list.page - 1) + '"' + (list.page === 1 ? " disabled" : "") + ' aria-label="Previous page">‹</button>';
    pageList(list.page, list.pages).forEach(function (n) {
      html += n === "…"
        ? '<span class="gap" aria-hidden="true">…</span>'
        : '<button type="button" data-page="' + n + '"' + (n === list.page ? ' aria-current="page"' : "") + ">" + n + "</button>";
    });
    html += '<button type="button" data-page="' + (list.page + 1) + '"' + (list.page === list.pages ? " disabled" : "") + ' aria-label="Next page">›</button>';
    pager.innerHTML = html;
  }

  function fill(name, html) {
    var el = $('[data-render="' + name + '"]');
    if (el) { el.innerHTML = html; }
  }

  
  var state = { filter: "all", page: 1, highlight: null };
  var filterSelect = $("[data-filter]");
  var pager = $("[data-pager]");

  function renderCouriers(d) {
    Object.keys(d.counts).forEach(function (k) { setCount(k, d.counts[k]); });
    fill("pending-couriers", d.pending.map(pendingCourierRow).join("") ||
      emptyRow(6, "No new courier accounts waiting for validation."));
    fill("pending-documents", (d.documents || []).map(updatedDocRow).join("") ||
      emptyRow(6, "No updated documents waiting for validation."));
    state.page = d.couriers.page;
    fill("all-couriers", d.couriers.items.map(function (c) { return courierRow(c, String(c.id) === String(state.highlight)); }).join("") ||
      emptyRow(6, "No couriers with this status."));
    renderPager(pager, d.couriers);
    state.highlight = null;
  }

  function renderVehicles(d) {
    Object.keys(d.counts).forEach(function (k) { setCount(k, d.counts[k]); });
    fill("pending-vehicles", d.pending.map(pendingVehicleRow).join("") ||
      emptyRow(8, "No vehicles waiting for approval."));
    if (d.vehicles) {
      state.page = d.vehicles.page;
      fill("all-vehicles", d.vehicles.items.map(function (v) { return vehicleRow(v, String(v.id) === String(state.highlight)); }).join("") ||
        emptyRow(8, "No vehicles with this status."));
      renderPager(pager, d.vehicles);
    }
    state.highlight = null;
  }

  function renderOverview(d) {
    setCount("pending_couriers", d.counts.pending_couriers);
    setCount("pending_vehicles", d.counts.pending_vehicles);
    setCount("alerts", d.counts.alerts);
    var card = $('[data-count="pending_couriers"]');
    if (card) {
      card.parentNode.title = plural(d.counts.pending_accounts, "new account") + " • " +
        plural(d.counts.pending_documents, "updated document");
    }
    fill("pending-couriers", d.pending_couriers.map(pendingCourierRow).join("") ||
      emptyRow(6, "No new courier accounts waiting for validation."));
    fill("pending-vehicles", d.pending_vehicles.map(pendingVehicleRow).join("") ||
      emptyRow(8, "No vehicles waiting for approval."));
  }

  function loadAlerts() {
    var box = $('[data-render="alerts"]');
    if (!box) { return Promise.resolve(); }
    var limit = Number(box.getAttribute("data-limit")) || 50;
    return api("get", "api/alerts.php?kind=documents&limit=" + limit).then(function (d) {
      var html = d.items.map(alertRow).join("") ||
        '<p class="text-muted text-13">No document alerts. Every vehicle in use has valid documents.</p>';
      if (d.total > d.items.length) {
        html += '<p class="text-13"><a class="link" href="staff-vehicles.html#alerts">' + plural(d.total - d.items.length, "more alert") +
          " in Vehicle management →</a></p>";
      }
      box.innerHTML = html;
      showPill(d.unread);
    }).catch(function (err) {
      box.innerHTML = '<p class="text-red text-13">Could not load the alerts. ' + esc(err.message) + "</p>";
    });
  }

  function load() {
    if (PAGE === "staff-couriers") {
      return api("get", "api/approvals.php?view=couriers&status=" + encodeURIComponent(state.filter) + "&page=" + state.page)
        .then(renderCouriers);
    }
    if (PAGE === "staff-vehicles") {
      return api("get", "api/approvals.php?view=vehicles&status=" + encodeURIComponent(state.filter) + "&page=" + state.page)
        .then(function (d) { renderVehicles(d); return loadAlerts(); });
    }
    if (PAGE === "staff-profile") {
      return api("get", "api/approvals.php?view=overview").then(function (d) { renderOverview(d); return loadAlerts(); });
    }
    return Promise.resolve();
  }

  whoAmI.then(function (user) {
    if (!user) { return; }
    load().catch(function (err) {
      failed(err, "Could not load the page.");
      $all("tr.st-empty td").forEach(function (td) { td.textContent = "Could not load the list."; });
    });
  }).catch(function (err) { failed(err); });

  if (filterSelect) {
    filterSelect.addEventListener("change", function () {
      state.filter = filterSelect.value;
      state.page = 1;
      load().catch(function (err) { failed(err); });
    });
  }
  if (pager) {
    pager.addEventListener("click", function (e) {
      var b = e.target.closest("[data-page]");
      if (b && !b.disabled) {
        state.page = Number(b.getAttribute("data-page"));
        load().catch(function (err) { failed(err); });
      }
    });
  }

  
  function stateBadge(doc) {
    if (doc.state === "expired") { return '<span class="badge badge-red">Expired</span>'; }
    if (doc.state === "expiring") {
      return '<span class="badge badge-amber" title="' + (doc.days_left === 0 ? "Expires today" : plural(doc.days_left, "day") + " left") + '">Expiring</span>';
    }
    return '<span class="badge badge-green">Valid</span>';
  }

  function fileLink(url, name) {
    return url ? '<a class="file" href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(name || "Open file") + "</a>"
               : '<span class="text-muted text-13">No file</span>';
  }

  function docCard(title, line, file, badge, extraClass) {
    return '<div class="doc-item' + (extraClass ? " " + extraClass : "") + '"><div><strong>' + title + "</strong>" +
      "<small>" + line + "</small>" + file + "</div>" + badge + "</div>";
  }

  // "Review the new file before it replaces the current one."  ✓ Approve  ✕ Reject
  function reviewRow(text, target, item, label, request) {
    return '<div class="review-row"><span>' + esc(text) + "</span>" + approveReject(target, item, label, request) +
      (item.problem ? '<small class="why">' + esc(item.problem.charAt(0).toUpperCase() + item.problem.slice(1)) + "</small>" : "") + "</div>";
  }

  function courierDocCard(kind, courier) {
    var isUpdate = courier.request === "documents" && !!kind.pending;
    var doc = kind.pending || kind.current;
    if (!doc) {
      return docCard(esc(kind.label), "Not sent", "", '<span class="badge badge-red">Missing</span>', "is-bad");
    }
    var title = kind.kind === "identity" ? "Identity document • " + esc(doc.type_label) : esc(kind.label);
    var line = "No. " + esc(doc.number) + (doc.state === "expired" ? " • expired on " : " • valid until ") + ptDate(doc.expiry_date);
    var badge = isUpdate ? '<span class="badge badge-amber">New document</span>' : stateBadge(doc);
    var html = docCard(title, line, fileLink(doc.file_url, doc.file_name), badge, doc.state === "expired" ? "is-bad" : "");
    if (isUpdate) {
      var item = { id: doc.id, can_approve: doc.state !== "expired",
        problem: doc.state === "expired" ? doc.type_label + " expired on " + ptDate(doc.expiry_date) : null };
      html += reviewRow("Review the new file before it replaces the current one.", "document", item,
        courier.name + " — " + doc.type_label, "documents");
    }
    return html;
  }

  function openCourierDocs(id) {
    var dialog = $("#courier-docs");
    if (!dialog) { return; }
    api("get", "api/approvals.php?courier=" + id).then(function (d) {
      var c = d.courier;
      var sub = c.name + " • ";
      if (c.request === "account") { sub += "registered on " + ptDate(c.registered_at); }
      else if (c.request === "documents") { sub += "uploaded " + whenText(c.requested_at); }
      else if (c.status === "active") { sub += "member since " + ptDate(c.member_since || c.registered_at); }
      else { sub += c.status_label.toLowerCase(); }
      $("[data-dialog-sub]", dialog).textContent = sub;
      $("[data-dialog-body]", dialog).innerHTML = d.documents.map(function (kind) { return courierDocCard(kind, c); }).join("");
      openDialog(dialog);
    }).catch(function (err) { failed(err, "Could not open the documents."); });
  }

  function openCourierVehicles(id) {
    var dialog = $("#courier-vehicles");
    if (!dialog) { return; }
    api("get", "api/approvals.php?courier=" + id).then(function (d) {
      $("[data-dialog-sub]", dialog).textContent = d.courier.name + " • " + plural(d.vehicles.length, "approved vehicle");
      $("[data-dialog-body]", dialog).innerHTML = d.vehicles.map(function (v) {
        return '<div class="doc-item"><div><strong>' + esc(v.type) + " • " + esc(v.plate) + "</strong>" +
          "<small>" + capacity(v) + "</small>" +
          "<small>Insurance until " + ptDate(v.insurance.date) + " • Inspection until " + ptDate(v.inspection.date) + "</small></div>" +
          '<span class="badge badge-green">Approved</span></div>';
      }).join("") || '<p class="text-muted text-13">No approved vehicles.</p>';
      openDialog(dialog);
    }).catch(function (err) { failed(err, "Could not open the vehicles."); });
  }

  function vehicleDocCard(doc, v) {
    var shown = doc.pending || doc.current;
    if (!shown) {
      return docCard(esc(doc.label), "Not sent", "", '<span class="badge badge-red">Missing</span>', "is-bad");
    }
    var until = shown.state === "expired" ? "expired on " : "valid until ";
    var line = (doc.pending ? "Uploaded " + whenText(doc.pending.submitted_at) + " • " + until
                            : until.charAt(0).toUpperCase() + until.slice(1)) + ptDate(shown.expiry_date);
    var badge = doc.pending && v.request === "documents" ? '<span class="badge badge-blue">New document</span>' : stateBadge(shown);
    return docCard(esc(doc.label), line, fileLink(shown.file_url, shown.file_name), badge, shown.state === "expired" ? "is-bad" : "");
  }

  function openVehicleDocs(id) {
    var dialog = $("#vehicle-docs");
    if (!dialog) { return; }
    api("get", "api/approvals.php?vehicle=" + id).then(function (d) {
      var v = d.vehicle;
      $("[data-dialog-sub]", dialog).textContent = v.type + " • " + v.plate + " • " + v.courier.name;
      var html = d.documents.map(function (doc) { return vehicleDocCard(doc, v); }).join("");
      var label = v.type + " " + v.plate;
      if (v.request === "documents") {
        html += reviewRow("Review the new file before it replaces the current one.", "vehicle", v, label, "documents");
      } else if (v.request === "vehicle") {
        html += reviewRow("Check both certificates before approving the vehicle.", "vehicle", v, label, "vehicle");
      } else if (v.can_disapprove) {
        html += '<div class="review-row"><span>Blocked: a document expired and no new certificate was sent.</span><div class="actions">' +
          '<button type="button" class="btn btn-sm btn-danger" data-act="disapprove" data-target="vehicle" data-id="' + v.id +
          '" data-name="' + esc(label) + '">✕ Disapprove</button></div></div>';
      }
      $("[data-dialog-body]", dialog).innerHTML = html;
      openDialog(dialog);
    }).catch(function (err) { failed(err, "Could not open the documents."); });
  }

 
  var CONFIRM = {
    reject: {
      title: "Reject?",
      courier: function () { return "The account is rejected and the courier can't sign in."; },
      document: function () { return "The new document is rejected; the one approved before stays in force. The courier can send it again."; },
      vehicle: function (b) {
        return b.getAttribute("data-request") === "documents"
          ? "The new certificate is rejected; the one in force stays. The courier can upload it again."
          : "The vehicle is rejected and can't be used for orders.";
      },
      ok: "✕ Reject"
    },
    deactivate: {
      title: "Deactivate account?",
      courier: function () { return "This courier will no longer be able to sign in nor receive orders. Their data and history are kept, and you can reactivate the account at any time."; },
      ok: "⊘ Deactivate"
    },
    disapprove: {
      title: "Disapprove vehicle?",
      vehicle: function () { return "The courier didn't renew the expired document. The vehicle is taken out for good and can't be used for orders."; },
      ok: "✕ Disapprove"
    }
  };

  var confirmDialog = $("#confirm-action");
  var pendingAction = null;

  function askConfirm(btn, run) {
    var act = btn.getAttribute("data-act");
    var target = btn.getAttribute("data-target");
    var info = CONFIRM[act];
    if (!info || !info[target] || !confirmDialog) { run(); return; }
    $("[data-confirm-title]", confirmDialog).textContent = info.title;
    $("[data-confirm-sub]", confirmDialog).textContent = btn.getAttribute("data-name") || "";
    $("[data-confirm-text]", confirmDialog).textContent = info[target](btn);
    $("[data-confirm-ok]", confirmDialog).textContent = info.ok;
    pendingAction = run;
    openDialog(confirmDialog);
  }
  if (confirmDialog) {
    $("[data-confirm-ok]", confirmDialog).addEventListener("click", function () {
      closeDialog(confirmDialog);
      if (pendingAction) { var run = pendingAction; pendingAction = null; run(); }
    });
  }

  var DONE = {
    approve: "approved", reject: "rejected", deactivate: "deactivated", reactivate: "reactivated",
    disapprove: "disapproved", notify: "notified"
  };

  function closeOpenPopups() {
    $all("dialog.staff-modal").forEach(function (dialog) { if (dialog.open) { closeDialog(dialog); } });
  }

  function act(btn) {
    var action = btn.getAttribute("data-act");
    var target = btn.getAttribute("data-target");
    var id = btn.getAttribute("data-id");
    var name = btn.getAttribute("data-name") || "";
    btn.disabled = true;

    api("put", "api/approvals.php", {
      target: target, id: Number(id), action: action, status: state.filter, page: state.page
    }).then(function (d) {
      if (action === "notify") {
        toast("Courier notified (" + plural(d.notified, "alert") + " sent again).");
      } else {
        toast((name || (target === "vehicle" ? "The vehicle" : target === "document" ? "The document" : "The courier")) + " " + DONE[action] + ".");
      }
      closeOpenPopups();
      // the courier who was approved / changed shows in green in All couriers
      state.highlight = target === "document" ? null : id;
      if (PAGE === "staff-couriers" && target !== "vehicle") { renderCouriers(d); return; }
      if (PAGE === "staff-vehicles" && target === "vehicle") { renderVehicles(d); return loadAlerts(); }
      return load();   // Profile, or an action of the other kind
    }).then(refreshPill).catch(function (err) {
      btn.disabled = false;
      failed(err, "");
      if (err.status === 422) { load().catch(function () { /* the toast already says it */ }); }
    });
  }

  // An alert's button was used: the alert is read (the pill goes down)
  function markAlertRead(btn) {
    var alertId = btn.getAttribute("data-alert");
    if (!alertId || btn.closest(".is-read")) { return; }
    var row = btn.closest(".alert-row");
    if (row) { row.classList.add("is-read"); }
    api("put", "api/alerts.php", { id: Number(alertId) }).then(function (d) { showPill(d.unread); })
      .catch(function () { /* not important: it stays unread */ });
  }

  document.addEventListener("click", function (e) {
    var btn = e.target.closest("[data-act]");
    if (!btn || btn.disabled) { return; }
    var action = btn.getAttribute("data-act");
    var id = btn.getAttribute("data-id");
    if (action !== "notify") { markAlertRead(btn); }   // "Notify courier" is marked read by PHP

    if (action === "courier-docs") { openCourierDocs(id); return; }
    if (action === "courier-vehicles") { openCourierVehicles(id); return; }
    if (action === "vehicle-docs") { openVehicleDocs(id); return; }
    askConfirm(btn, function () { act(btn); });
  });

  
  var form = $("#profile-form");
  if (form && PAGE === "staff-edit-profile") {
    var FIELDS = ["name", "username", "email", "phone", "nif"];
    var save = $('button[type="submit"]', form);

    whoAmI.then(function (user) {
      if (!user) { return; }
      return api("get", "api/profile.php").then(function (p) {
        FIELDS.forEach(function (f) { form.elements[f].value = p[f] || ""; });
        $("#role", form).value = p.role_label;
      });
    }).catch(function (err) { failed(err, "Could not load your profile."); });

    // Changing the password: the current one + the new one twice (same rule as the server)
    if (V) {
      V.addRule(form, function () {
        var cur = $("#pw-current"), nw = $("#pw-new"), conf = $("#pw-confirm");
        if (!cur.value && !nw.value && !conf.value) { return []; }   // keeps the current password
        var problems = [];
        if (!cur.value) { problems.push({ el: cur, message: "Enter your current password to change it" }); }
        if (!nw.value) { problems.push({ el: nw, message: "Enter the new password" }); }
        else if (nw.value.length >= 8 && !/\d/.test(nw.value)) {
          problems.push({ el: nw, message: "The new password needs at least one number" });
        }
        if (!conf.value) { problems.push({ el: conf, message: "Confirm the new password" }); }
        return problems;
      });
    }

    form.addEventListener("relay:valid", function (e) {
      e.detail.message = null;   // no action attribute: the API answers
      var body = {};
      FIELDS.concat(["current_password", "new_password", "confirm_password"]).forEach(function (f) {
        body[f] = form.elements[f].value;
      });
      save.disabled = true;
      api("put", "api/profile.php", body).then(function (p) {
        save.disabled = false;
        ["current_password", "new_password", "confirm_password"].forEach(function (f) { form.elements[f].value = ""; });
        FIELDS.forEach(function (f) { form.elements[f].value = p[f] || ""; });
        fillMe(p);
        if (V) { V.showAlert(form, "success", "<span><strong>✓</strong> Profile saved" + (body.new_password ? " and password changed." : ".") + "</span>"); }
      }).catch(function (err) {
        save.disabled = false;
        if (err.status === 422 && err.fields && V) {
          Object.keys(err.fields).forEach(function (f) {
            var input = form.elements[f];
            if (input) { V.clearError(input); V.showError(input, err.fields[f]); }
          });
          V.showAlert(form, "error", "<strong>" + esc(err.message) + "</strong>");
          return;
        }
        failed(err, "Could not save the profile.");
      });
    });

    var photo = $("[data-photo-input]");
    if (photo) {
      photo.addEventListener("change", function () {
        if (!photo.files.length) { return; }
        var data = new FormData();
        data.append("photo", photo.files[0]);
        api("post", "api/profile.php", data).then(function (p) {
          fillMe(p);
          toast("Photo updated.");
        }).catch(function (err) {
          toast(err.fields && err.fields.photo ? err.fields.photo : err.message, true);
        }).then(function () { photo.value = ""; });
      });
    }
  }
})();
