/*
   js/api.js — RelayAPI

   RelayAPI.get(url)           GET    (read)
   RelayAPI.post(url, body)    POST   (create)
   RelayAPI.put(url, body)     PUT    (update)
   RelayAPI.del(url, body)     DELETE (remove)

   The API always answers JSON:
     success → {"data": …}            the promise resolves with it
     error   → {"error": "message"}   the promise rejects with an Error
                                        err.message = the server's message
                                        err.status  = HTTP code (401, 403, 404, 422…)
                                        err.body    = the JSON answer
                                        err.fields  = on 422, field -> message
   401 (not signed in) → goes to login.html.
   body can be an object (sent as JSON) or a FormData (file upload) */
(function () {
  "use strict";

  function request(method, url, body) {
    var options = {
      method: method,
      credentials: "same-origin",            // sends the PHP session cookie
      headers: { "Accept": "application/json" }
    };

    if (body instanceof FormData) {
      options.body = body;                   // the browser sets multipart/form-data
    } else if (body !== undefined && body !== null) {
      options.headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(body);
    }

    return fetch(url, options).then(function (response) {
      // read the answer as text first: an empty or broken answer must not crash
      return response.text().then(function (text) {
        var json = null;
        try { json = text ? JSON.parse(text) : null; } catch (e) { json = null; }

        if (response.ok) {
          return json || { data: null };
        }

        // not signed in: go to the login page (unless we are already there)
        if (response.status === 401 && !/login\.html$/.test(window.location.pathname)) {
          window.location.href = "login.html";
        }

        var payload = json || { error: "The server did not answer correctly (HTTP " + response.status + ")." };
        var err = new Error(payload.error || "Request failed.");
        err.status = response.status;
        err.body = payload;
        err.fields = payload.fields || null;   // 422: which fields are wrong
        throw err;
      });
    });
  }

  window.RelayAPI = {
    get:  function (url)       { return request("GET", url); },
    post: function (url, body) { return request("POST", url, body); },
    put:  function (url, body) { return request("PUT", url, body); },
    del:  function (url, body) { return request("DELETE", url, body); }
  };
})();