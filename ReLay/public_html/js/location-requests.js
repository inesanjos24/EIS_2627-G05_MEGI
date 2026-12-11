/* js/location-requests.js — the courier answers "where is my courier?"
   For the courier pages: add <script src="js/location-requests.js"></script>
   after js/api.js. When a client asks for the location of an order this
   courier carries (api/location-requests.php), a notice appears; "Share my
   location" sends the browser's GPS position and the client's map updates. */
(function () {
  "use strict";

  var API = window.RelayAPI;
  if (!API) { return; }
  var POLL_MS = 8000;

  if (!document.querySelector('link[href$="css/location-requests.css"]')) {
    var css = document.createElement("link");
    css.rel = "stylesheet";
    css.href = "css/location-requests.css";
    document.head.appendChild(css);
  }

  var box = document.createElement("div");
  box.className = "lr-toast";
  box.hidden = true;
  box.setAttribute("role", "status");
  box.innerHTML =
    '<span class="lr-icon" aria-hidden="true">⌖</span>' +
    '<div class="lr-body">' +
      '<p class="lr-title">Location request</p>' +
      '<p class="lr-text" data-lr="text"></p>' +
      '<p class="lr-error" data-lr="error" hidden></p>' +
      '<div class="lr-actions">' +
        '<button type="button" class="btn btn-sm btn-primary" data-lr="share">⌖ Share my location</button>' +
        '<button type="button" class="btn btn-sm btn-outline" data-lr="later">Later</button>' +
      "</div>" +
    "</div>";
  document.body.appendChild(box);

  function part(name) { return box.querySelector('[data-lr="' + name + '"]'); }

  var shown = null;     // request on the screen
  var later = {};       // requests the courier put off on this page
  var timer = null;

  function poll() {
    clearTimeout(timer);
    if (document.hidden || shown) { timer = setTimeout(poll, POLL_MS); return; }
    API.get("api/location-requests.php").then(function (res) {
      var list = (res.data || []).filter(function (r) { return !later[r.id]; });
      if (list.length) { show(list[0]); }
    }).catch(function () { /* not a courier, or no connection: try again later */ })
      .then(function () { timer = setTimeout(poll, POLL_MS); });
  }

  function show(r) {
    shown = r;
    part("text").textContent = r.client + " wants to know where order #" + r.order_id + " (to " + r.destination +
      ") is. Asked at " + r.requested_at + ".";
    part("error").hidden = true;
    part("share").disabled = false;
    part("share").textContent = "⌖ Share my location";
    box.hidden = false;
  }

  function hide() {
    box.hidden = true;
    shown = null;
  }

  function fail(message) {
    part("error").textContent = message;
    part("error").hidden = false;
    part("share").disabled = false;
    part("share").textContent = "⌖ Try again";
  }

  part("later").addEventListener("click", function () {
    if (shown) { later[shown.id] = true; }
    hide();
  });

  part("share").addEventListener("click", function () {
    var r = shown;
    if (!r) { return; }
    if (!navigator.geolocation) {
      fail("This browser can't read the GPS position.");
      return;
    }
    part("share").disabled = true;
    part("share").textContent = "Reading the GPS…";
    navigator.geolocation.getCurrentPosition(function (pos) {
      API.put("api/location-requests.php", {
        id: r.id,
        lat: Number(pos.coords.latitude.toFixed(6)),
        lng: Number(pos.coords.longitude.toFixed(6))
      }).then(function () {
        hide();
      }).catch(function (err) {
        if (err.status === 404 || err.status === 409) { hide(); return; }   // answered or no longer on its way
        fail(err.message);
      });
    }, function (err) {
      fail(err.code === 1
        ? "Allow this site to use your location (browser settings) and try again."
        : "The GPS position could not be read. Try again.");
    }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 });
  });

  // only couriers get location requests
  API.get("api/auth.php").then(function (res) {
    if (res && res.data && res.data.role === "courier") { poll(); }
  }).catch(function () { /* not signed in */ });
})();
