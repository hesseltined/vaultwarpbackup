/**
 * Purpose: Keep a running Holdfast job moving while the tools screen is open.
 * Author: Doug Hesseltine
 * Created: 2026-11-26
 * Modified: 2026-11-26
 * Version: 1.0.0
 */
(function () {
    var box = document.getElementById('holdfast-live');
    if (!box || !window.holdfastAdmin || !holdfastAdmin.running) {
        return;
    }
    function poll() {
        var body = new FormData();
        body.append('action', 'holdfast_nudge');
        body.append('_ajax_nonce', holdfastAdmin.nonce);
        fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (payload) {
                if (payload && payload.data && typeof payload.data.log === 'string') {
                    box.textContent = payload.data.log;
                }
                if (payload && payload.data && payload.data.done) {
                    window.location.reload();
                    return;
                }
                window.setTimeout(poll, 1500);
            })
            .catch(function () {
                window.setTimeout(poll, 3000);
            });
    }
    poll();
}());
