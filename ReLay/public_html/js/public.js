
(function () {
  "use strict";

  var API = window.RelayAPI;
  var V = window.RelayValidation;
  if (!API) { return; }

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function escapeHtml(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : String(text);
    return div.innerHTML;
  }

  // RelayAPI resolves with {"data": …}: keep only the data
  function api(method, url, body) {
    return API[method](url, body).then(function (res) { return res ? res.data : null; });
  }

  function number(n) { return Number(n || 0).toLocaleString("pt-PT"); }

  function param(name) {
    var m = new RegExp("[?&]" + name + "=([^&#]*)").exec(window.location.search);
    return m ? decodeURIComponent(m[1].replace(/\+/g, " ")) : "";
  }

  // localStorage may be off (private mode, file://): never let it break the page
  var store = {
    get: function (k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { window.localStorage.setItem(k, v); } catch (e) { /* ignore */ } },
    del: function (k) { try { window.localStorage.removeItem(k); } catch (e) { /* ignore */ } }
  };

  /* Messages of a 422 under each field (names = the inputs' names) */
  function showFieldErrors(form, fields) {
    if (!V || !fields) { return 0; }
    var count = 0;
    Object.keys(fields).forEach(function (name) {
      var input = form.elements[name];
      if (input && input.length !== undefined && !input.tagName) { input = input[0]; }   // radio group
      if (input && input.tagName) {
        V.clearError(input);
        V.showError(input, fields[name]);
        count += 1;
      }
    });
    var first = form.querySelector("[aria-invalid='true']");
    if (first) {
      first.focus({ preventScroll: true });
      (first.closest(".field") || first).scrollIntoView({ behavior: "smooth", block: "center" });
    }
    return count;
  }

  function busy(button, on, text) {
    if (!button) { return; }
    if (on) {
      button.setAttribute("data-text", button.textContent);
      button.textContent = text;
      button.disabled = true;
      button.setAttribute("aria-busy", "true");
    } else {
      button.textContent = button.getAttribute("data-text") || button.textContent;
      button.disabled = false;
      button.removeAttribute("aria-busy");
    }
  }

  /* Upload boxes: show the chosen file, drag and drop (as in Sprint 1) */
  $all(".dropzone input[type=file]").forEach(function (input) {
    var zone = input.closest(".dropzone");
    var text = $(".dz-text", zone);
    if (!text) { return; }
    var original = text.innerHTML;
    function update() {
      if (input.files.length) {
        zone.classList.add("done");
        text.innerHTML = "<strong>✓ " + escapeHtml(input.files[0].name) + "</strong><small>Click to replace</small>";
      } else {
        zone.classList.remove("done");
        text.innerHTML = original;
      }
    }
    input.addEventListener("change", update);
    if (input.form) {
      input.form.addEventListener("reset", function () { setTimeout(update, 0); });
    }
    zone.addEventListener("dragover", function (e) { e.preventDefault(); zone.classList.add("dragging"); });
    zone.addEventListener("dragleave", function () { zone.classList.remove("dragging"); });
    zone.addEventListener("drop", function (e) {
      e.preventDefault();
      zone.classList.remove("dragging");
      if (e.dataTransfer.files.length) {
        input.files = e.dataTransfer.files;
        input.dispatchEvent(new Event("change", { bubbles: true }));
      }
    });
  });

 
  var accountLink = $("[data-account-link]");
  if (accountLink) {
    api("get", "api/auth.php").then(function (me) {
      if (!me) { return; }
      accountLink.textContent = "My area";
      accountLink.href = me.home;
      accountLink.title = "Signed in as " + me.name;
      var request = $("[data-request-link]");
      if (request && me.role === "client") { request.href = me.home; }
    }).catch(function () { /* the button stays "Login / Register" */ });
  }

  var stats = $("[data-public-stats]");
  if (stats) {
    var setStat = function (name, html) {
      var el = $('[data-stat="' + name + '"]', stats.parentNode);
      if (el) { el.innerHTML = html; el.classList.remove("is-loading"); }
    };
    api("get", "api/public-stats.php").then(function (d) {
      setStat("deliveries_total", number(d.deliveries.total));
      setStat("deliveries_week", "+" + number(d.deliveries.week) + " this week");
      setStat("active_couriers", number(d.active_couriers));
      setStat("vehicles_total", number(d.vehicles_total));
      // vehicles by type (statement): "Bike 3 • Moto 5 • Van 2 • Truck 1"
      setStat("vehicles_by_type", d.vehicles_by_type.map(function (t) {
        return escapeHtml(t.type) + " " + number(t.vehicles);
      }).join(" &nbsp;•&nbsp; "));
      var pct = d.on_time_pct;
      setStat("on_time", pct === null ? "—" : String(Math.round(pct * 10) / 10) + "%");
      var bar = $('[data-stat-bar="on_time"]', stats);
      if (bar) { bar.style.width = (pct === null ? 0 : Math.min(100, pct)) + "%"; }   // CSS through the DOM
      // routes made today (statement, section 3)
      var today = $("[data-stats-today]");
      if (today) {
        setStat("today", "Today: " + number(d.routes_today) + (d.routes_today === 1 ? " route" : " routes") + " made • " +
          number(d.deliveries.today) + (d.deliveries.today === 1 ? " delivery" : " deliveries") + " completed");
        today.hidden = false;
      }
    }).catch(function () {
      $all(".value.is-loading", stats).forEach(function (el) { el.textContent = "—"; });
      var note = document.createElement("p");
      note.className = "text-13 text-muted mt-12";
      note.textContent = "The numbers are not available right now.";
      stats.insertAdjacentElement("afterend", note);
    });
  }

 
  var loginForm = $("#login-form");
  if (loginForm) {
    var email = $("#email", loginForm);
    var password = $("#password", loginForm);
    var remember = $('input[name="remember"]', loginForm);
    var note = $("[data-login-note]", loginForm);
    var submit = $('button[type="submit"]', loginForm);

    var showNote = function (text) {
      note.textContent = text;
      note.hidden = false;
    };

    // Opening the login page ends any session of this browser
    var ready = api("get", "api/auth.php").then(function (me) {
      if (!me) { return null; }
      return api("post", "api/auth.php", { action: "logout" }).then(function () {
        showNote("You have logged out of " + me.name + "'s account.");
      });
    }).catch(function () { return null; });

    // After register.html
    var registered = param("registered");
    if (registered === "client") {
      showNote("Account created. Log in with your email and password.");
    } else if (registered === "courier") {
      showNote("Courier account created. You can log in to follow your profile; staff will check your documents before you can take orders.");
    }

    // Remember me: keeps only the email on this computer (never the password)
    var saved = store.get("relay.email");
    if (param("email")) {
      email.value = param("email");
    } else if (saved) {
      email.value = saved;
      remember.checked = true;
    }

    // Show / hide the password
    var eye = $(".pw-toggle", loginForm);
    if (eye) {
      eye.addEventListener("click", function () {
        var show = password.type === "password";
        password.type = show ? "text" : "password";
        eye.setAttribute("aria-pressed", show ? "true" : "false");
        eye.setAttribute("aria-label", show ? "Hide password" : "Show password");
      });
    }

    // Test accounts of the seed: fill in the email
    $all("[data-demo-email]", loginForm).forEach(function (btn) {
      btn.addEventListener("click", function () {
        email.value = btn.getAttribute("data-demo-email");
        if (V) { V.clearError(email); }
        password.focus();
      });
    });

    loginForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;   // no action attribute: validation.js stays on the page
      busy(submit, true, "Logging in…");
      ready.then(function () {
        return api("post", "api/auth.php", { action: "login", email: email.value.trim(), password: password.value });
      }).then(function (d) {
        if (remember.checked) { store.set("relay.email", email.value.trim()); } else { store.del("relay.email"); }
        window.location.href = d.redirect;
      }).catch(function (err) {
        busy(submit, false);
        password.value = "";
        if (err.status === 422 && err.fields) { showFieldErrors(loginForm, err.fields); return; }
        if (V) {
          V.showAlert(loginForm, "error", "<strong>" + escapeHtml(err.message) + "</strong>");
        }
        password.focus();
      });
    });
  }

  
  var registerForm = $("#register-form");
  if (registerForm) {
    var docsStep = $("[data-courier-only]", registerForm);
    var loginStep = $("[data-login-step]", registerForm);
    var regSubmit = $('button[type="submit"]', registerForm);

    // What happens to the new account (line above "Create account")
    var statusNote = $("[data-status-note]", registerForm);
    var STATUS_NOTES = {
      client: "Client accounts are active right away.",
      courier: "Courier accounts stay pending until Staff validates them.",
      staff: "Staff accounts stay pending until an Admin validates them."
    };

    // Step 3 only for couriers: hidden + disabled fields are not checked nor sent
    var syncRole = function () {
      var checked = $('input[name="role"]:checked', registerForm);
      var courier = !!checked && checked.value === "courier";
      docsStep.hidden = !courier;
      $all("input, select", docsStep).forEach(function (el) {
        el.disabled = !courier;
        if (!courier && V) { V.clearError(el); }
      });
      loginStep.textContent = courier ? "4" : "3";
      if (statusNote && checked) { statusNote.textContent = STATUS_NOTES[checked.value] || ""; }
    };
    $all('input[name="role"]', registerForm).forEach(function (r) { r.addEventListener("change", syncRole); });
    syncRole();

    // Same rule as the server: at least one number in the password
    if (V) {
      V.addRule(registerForm, function () {
        var pw = $("#password", registerForm);
        if (pw.value.length >= 8 && !/\d/.test(pw.value)) {
          return [{ el: pw, message: "The password needs at least one number" }];
        }
        return [];
      });
    }

    registerForm.addEventListener("relay:valid", function (e) {
      e.detail.message = null;   // the API answers instead
      var data = new FormData(registerForm);   // disabled fields (step 3 of a client) are left out
      data.append("action", "register");
      busy(regSubmit, true, "Creating account…");

      api("post", "api/auth.php", data).then(function (d) {
        if (d.redirect) {
          window.location.href = d.redirect + "&email=" + encodeURIComponent(d.user.email);
          return;
        }
        // staff: stays here until an administrator validates the account
        busy(regSubmit, false);
        registerForm.relayKeepAlert = true;
        registerForm.reset();
        syncRole();
        if (V) {
          var box = V.showAlert(registerForm, "success", "<span><strong>✓</strong> " + escapeHtml(d.message) + "</span>");
          box.scrollIntoView({ behavior: "smooth", block: "center" });
        }
      }).catch(function (err) {
        busy(regSubmit, false);
        var n = err.status === 422 ? showFieldErrors(registerForm, err.fields) : 0;
        if (V) {
          V.showAlert(registerForm, "error", n
            ? "<strong>Please correct the " + n + " highlighted field" + (n > 1 ? "s" : "") + ".</strong>"
            : "<strong>" + escapeHtml(err.message) + "</strong>");
        }
      });
    });
  }
})();
