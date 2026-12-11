/* js/courier-profile.js
 *  Courier profile pages: courier-profile.html and courier-edit-profile.html
   */
(function () {
  "use strict";

  if (!window.RelayAPI) { return; }
  var V = window.RelayValidation;

  /* helpers */
  function $(sel) { return document.querySelector(sel); }
  function $all(sel) { return [].slice.call(document.querySelectorAll(sel)); }

  function escapeHtml(text) {
    return String(text == null ? "" : text).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function date(value) {                     // "2026-10-02 11:05:00" or "2026-10-02T11:05" → "02/10/2026"
    if (!value) { return "—"; }
    var p = String(value).split(/[-T :]/);
    return p[2] + "/" + p[1] + "/" + p[0];
  }

  function set(name, text) { var el = $('[data-kpi="' + name + '"]'); if (el) { el.textContent = text; } }

  // name, @username, "member since" and photo, wherever the page shows them
  function fillMe(p) {
    $all("[data-me-name]").forEach(function (el) { el.textContent = p.name; });
    $all("[data-me-username]").forEach(function (el) { el.textContent = "@" + p.username; });
    $all("[data-me-since]").forEach(function (el) { el.textContent = date(p.member_since); });
    $all("[data-me-status]").forEach(function (el) {
      el.innerHTML = p.status === "active"
        ? '<span class="badge badge-green">✓ Validated by Staff</span>'
        : '<span class="badge badge-amber">' + escapeHtml(p.status_label) + "</span>";
    });
    $all("[data-me-avatar]").forEach(function (el) {
      if (p.photo_url) {
        el.style.backgroundImage = 'url("' + p.photo_url.replace(/"/g, "%22") + '")';
        el.style.backgroundSize = "cover";
        el.style.backgroundPosition = "center";
      }
    });
  }

  function docBadge(d) {
    if (d.status === "pending") { return '<span class="badge badge-amber">Pending Staff</span>'; }
    if (d.state === "expired") { return '<span class="badge badge-red">Expired</span>'; }
    if (d.state === "expiring") { return '<span class="badge badge-amber">Expires in ' + d.days_left + " days</span>"; }
    return '<span class="badge badge-green">Approved</span>';
  }

  /* 1. courier-profile.html */
  var docsBody = $("#documents-body");
  if (docsBody) {
    RelayAPI.get("api/profile.php").then(function (res) {
      var p = res.data;
      fillMe(p);
      var rows = [];
      (p.documents || []).forEach(function (kind) {
        [kind.current, kind.pending].forEach(function (d) {
          if (!d) { return; }
          rows.push("<tr><td>" + escapeHtml(d.type_label) + "</td><td>" + date(d.expiry_date) + "</td>" +
            "<td>" + escapeHtml(d.number) + "</td><td>" + date(d.submitted_at) + "</td>" +
            '<td><a class="link" href="' + escapeHtml(d.file_url) + '" target="_blank" rel="noopener">' + escapeHtml(d.file_name) + "</a></td>" +
            "<td>" + docBadge(d) + "</td></tr>");
        });
      });
      docsBody.innerHTML = rows.join("") || '<tr><td colspan="6">No documents yet.</td></tr>';
    }).catch(function (err) {
      docsBody.innerHTML = '<tr><td colspan="6">' + escapeHtml(err.message) + "</td></tr>";
    });

    // KPI "Active order"
    RelayAPI.get("api/routes.php").then(function (res) {
      var r = res.data;
      var open = r ? r.stops.filter(function (s) { return ["initiated", "in_progress", "rto_hold"].indexOf(s.status) !== -1; }) : [];
      set("active", open.length);
      set("active-sub", open.length ? "#" + open[0].id + (r.status === "in_progress" ? " • in progress" : " • not started") : "No active order");
    }).catch(function () { set("active", "—"); });

    // KPI "Approved vehicles"
    RelayAPI.get("api/vehicles.php").then(function (res) {
      var usable = (res.data || []).filter(function (v) { return v.usable; });
      var active = usable.filter(function (v) { return v.is_active; })[0];
      set("vehicles", usable.length);
      set("vehicles-sub", active ? "Active: " + active.type + " • " + active.license_plate : "No active vehicle");
    }).catch(function () { set("vehicles", "—"); });

    // KPIs "Completed" and "Success rate" + Recent deliveries (last 3)
    var recent = $("#recent-body");
    RelayAPI.get("api/deliveries.php").then(function (res) {
      var k = res.data.kpis;
      set("completed", k.completed);
      set("completed-sub", k.cancelled + " cancelled");
      set("rate", k.success_rate === null ? "—" : k.success_rate + "%");
      set("rate-sub", k.failed_attempts + " failed attempt" + (k.failed_attempts === 1 ? "" : "s"));
      var STATUS = { completed: "badge-green", cancelled: "badge-red", returned: "badge-amber" };
      recent.innerHTML = res.data.orders.slice(0, 3).map(function (o) {
        return "<tr><td>#" + o.id + "</td><td>" + date(o.closed_at) + "</td><td>" + escapeHtml(o.destination.name) + "</td>" +
          "<td>" + escapeHtml(o.client) + "</td><td>" + (o.epod ? (o.epod.type === "photo" ? "Photo" : "Signature") : "—") + "</td>" +
          '<td><span class="badge ' + (STATUS[o.status] || "badge-gray") + '">' + o.status.charAt(0).toUpperCase() + o.status.slice(1) + "</span></td>" +
          '<td><a class="link" href="courier-completed-orders.html">View →</a></td></tr>';
      }).join("") || '<tr><td colspan="7">No deliveries yet.</td></tr>';
    }).catch(function (err) {
      recent.innerHTML = '<tr><td colspan="7">' + escapeHtml(err.message) + "</td></tr>";
    });
  }

  /* 2. courier-edit-profile.html  */
  var form = $("#profile-form");
  if (form) {
    var FIELDS = ["name", "username", "email", "phone", "nif"];
    var PASSWORDS = ["current_password", "new_password", "confirm_password"];

    function showDocs(p) {
      (p.documents || []).forEach(function (kind) {
        var el = $('[data-doc-state="' + kind.kind + '"]');
        if (!el) { return; }
        var parts = [];
        if (kind.current) {
          parts.push("In force: " + escapeHtml(kind.current.type_label) + " " + escapeHtml(kind.current.number) +
            ", valid until " + date(kind.current.expiry_date) + " " + docBadge(kind.current));
        }
        if (kind.pending) {
          parts.push("⏳ New " + escapeHtml(kind.pending.type_label.toLowerCase()) + " waiting for Staff (sent " + date(kind.pending.submitted_at) + ")");
        }
        el.innerHTML = parts.join("<br>") || "No document yet.";
      });
    }

    function load() {
      return RelayAPI.get("api/profile.php").then(function (res) {
        var p = res.data;
        fillMe(p);
        FIELDS.forEach(function (f) { form.elements[f].value = p[f] || ""; });
        showDocs(p);
      });
    }

    function serverErrors(target, err) {
      if (err.fields) {
        Object.keys(err.fields).forEach(function (f) {
          var input = target.elements[f];
          if (input) { V.clearError(input); V.showError(input, err.fields[f]); }
        });
      }
      V.showAlert(target, "error", "<strong>" + escapeHtml(err.message) + "</strong>");
    }

    // the password: the current one + the new one twice (same rule as the server)
    V.addRule(form, function () {
      var cur = $("#pw-current"), nw = $("#pw-new"), conf = $("#pw-confirm");
      if (!cur.value && !nw.value && !conf.value) { return []; }   // keeps the current password
      var problems = [];
      if (!cur.value) { problems.push({ el: cur, message: "Enter your current password to change it" }); }
      if (!nw.value) { problems.push({ el: nw, message: "Enter the new password" }); }
      else if (nw.value.length >= 8 && !/\d/.test(nw.value)) { problems.push({ el: nw, message: "The new password needs at least one number" }); }
      if (!conf.value) { problems.push({ el: conf, message: "Confirm the new password" }); }
      return problems;
    });

    form.addEventListener("relay:valid", function (e) {
      e.detail.message = null;
      var body = {};
      FIELDS.concat(PASSWORDS).forEach(function (f) { body[f] = form.elements[f].value; });
      var save = form.querySelector('[type="submit"]');
      save.disabled = true;
      RelayAPI.put("api/profile.php", body).then(function (res) {
        PASSWORDS.forEach(function (f) { form.elements[f].value = ""; });
        fillMe(res.data);
        V.showAlert(form, "success", "<strong>✓</strong> Profile saved" + (body.new_password ? " and password changed." : "."));
      }).catch(function (err) {
        serverErrors(form, err);
      }).then(function () { save.disabled = false; });
    });

    // new photo
    var photo = $("[data-photo-input]");
    photo.addEventListener("change", function () {
      if (!photo.files.length) { return; }
      var data = new FormData();
      data.append("photo", photo.files[0]);
      RelayAPI.post("api/profile.php", data).then(function (res) {
        fillMe(res.data);
        V.showAlert(form, "success", "<strong>✓</strong> Photo updated.");
      }).catch(function (err) {
        V.showAlert(form, "error", "<strong>" + escapeHtml(err.fields && err.fields.photo ? err.fields.photo : err.message) + "</strong>");
      }).then(function () { photo.value = ""; });
    });

    // new documents: one form each, sent with their file
    ["doc-identity", "doc-licence"].forEach(function (id) {
      var docForm = document.getElementById(id);
      var file = docForm.querySelector('input[type="file"]');
      var name = docForm.querySelector("[data-file-name]");
      file.addEventListener("change", function () {
        name.textContent = file.files.length ? "📄 " + file.files[0].name : "Click to upload (PDF, JPG or PNG, max 5 MB)";
      });
      docForm.addEventListener("relay:valid", function (e) {
        e.detail.message = null;
        var button = docForm.querySelector('[type="submit"]');
        button.disabled = true;
        RelayAPI.post("api/profile.php", new FormData(docForm)).then(function (res) {
          docForm.relayKeepAlert = true;            // keep the message after reset()
          docForm.reset();
          name.textContent = "Click to upload (PDF, JPG or PNG, max 5 MB)";
          showDocs(res.data);
          V.showAlert(docForm, "success", "<strong>✓</strong> Sent to Staff. It stays pending until it is validated.");
        }).catch(function (err) {
          serverErrors(docForm, err);
        }).then(function () { button.disabled = false; });
      });
    });

    load().then(function () {
      if (location.hash === "#documents") { document.getElementById("documents").scrollIntoView(); }
    }).catch(function (err) { V.showAlert(form, "error", "<strong>" + escapeHtml(err.message) + "</strong>"); });
  }
})();