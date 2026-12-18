(function () {
    'use strict';
    if (!window.transLinks) return;
    var cfg = window.transLinks;
    var running = false;
    var timer;
    var lastRefresh = 0;
    function status(message) {
        var el = document.querySelector('[data-links-live]');
        if (el) {
            el.hidden = !message;
            el.textContent = message || '';
        }
    }
    // Keep open audit rows and focused controls intact.
    function refreshPanel() {
        var current = document.querySelector('.trans-links');
        if (!current || current.querySelector('details[open]') || current.contains(document.activeElement)) return Promise.resolve();
        return fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { if (!r.ok) throw new Error(); return r.text(); })
            .then(function (html) {
                var incoming = new DOMParser().parseFromString(html, 'text/html').querySelector('.trans-links');
                if (incoming && !current.querySelector('details[open]') && !current.contains(document.activeElement)) {
                    current.replaceWith(incoming);
                    lastRefresh = Date.now();
                }
            });
    }
    function tick() {
        if (running) return;
        if (document.hidden) { timer = setTimeout(tick, 10000); return; }
        running = true;
        var delay = 15000;
        var body = new URLSearchParams({ action: 'trans_links_assist', nonce: cfg.nonce });
        fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); })
            .then(function (r) {
                if (!r.success) throw new Error();
                var data = r.data;
                delay = data.more ? 1500 : 15000;
                var summary = document.querySelector('[data-links-summary]');
                var changed = summary && summary.dataset.lastRun !== data.lastRun;
                if ((data.processed || changed) && (!data.more || Date.now() - lastRefresh > 5000)) {
                    return refreshPanel();
                }
                if (data.more) status('Đang rà soát hoặc đồng bộ ở nền…');
            })
            .catch(function () { status('Chưa cập nhật được trạng thái. Tác vụ vẫn được lưu để chạy lại.'); })
            .finally(function () { running = false; timer = setTimeout(tick, delay); });
    }
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && !running) {
            clearTimeout(timer);
            tick();
        }
    });
    tick();
})();
