/* Purpose: Fill SMTP host, port, and TLS when a mail provider is chosen.
   Author: Doug Hesseltine
   Created: 2026-12-12
   Modified: 2026-12-12
   Version: 1.0.0
*/
(function () {
  var node = document.getElementById("smtp-presets");
  var form = document.getElementById("smtp-form");
  if (!node || !form) {
    return;
  }
  var presets = JSON.parse(node.textContent);
  var inputs = form.querySelectorAll('input[name="provider"]');
  inputs.forEach(function (input) {
    input.addEventListener("change", function () {
      apply(input.value);
    });
  });

  function apply(name) {
    var preset = presets[name];
    if (!preset) {
      return;
    }
    form.host.value = preset.host;
    form.port.value = String(preset.port);
    form.use_tls.checked = !!preset.use_tls;
    form.use_ssl.checked = !!preset.use_ssl;
    if (preset.username) {
      form.username.value = preset.username;
    } else if (form.username.value === "apikey") {
      form.username.value = "";
    }
    var help = document.getElementById("smtp-help");
    if (help) {
      help.textContent = preset.help;
    }
    form.querySelectorAll(".provider").forEach(function (label) {
      var radio = label.querySelector('input[name="provider"]');
      label.classList.toggle("on", !!(radio && radio.checked));
    });
  }
})();
