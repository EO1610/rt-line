/*
 * guard.js - клиентская часть защиты от скликивания. Подключается сервером (guard/gate.php) на каждой странице.
 *
 * 1. Партнёрские ссылки на Т2 в момент нажатия переводит на /guard/t2.php: сервер записывает переход,
 *    проверяет бан-лист и только потом отправляет на Т2. Исходная ссылка остаётся в data-g-href.
 * 2. Сообщает серверу, что страница разобрана целиком (/guard/v.php, стадия 2; стадию 1 шлёт вставка в начале
 *    страницы), и досылает ClientID Метрики, когда тот появится.
 * 3. Повторные визиты с одного IP помечает в Метрике параметром визита guard_verdict=warn.
 * 4. Логгеру кликов самой страницы (sendClickToSheets) отдаёт исходную ссылку Т2 вместо адреса перехода.
 */
(function () {
    'use strict';
    var G = window.__guard || {};
    if (G._on) return;
    G._on = 1;

    function linkOf(node) {
        while (node && node !== document) {
            if (node.tagName === 'A' && node.getAttribute('href')) return node;
            node = node.parentNode;
        }
        return null;
    }

    // Партнёрская ссылка: ведёт на t2.ru (или поддомен) и несёт метку партнёра (utm_*, promocode).
    // Справочные ссылки на Т2 (личный кабинет, помощь, PDF) не трогаем.
    function isPartner(a) {
        try {
            return /(^|\.)t2\.ru$/i.test(a.hostname) && /[?&](utm_[a-z]+|promocode)=/i.test(a.search);
        } catch (e) {
            return false;
        }
    }

    function tariffOf(a) {
        var t = a.getAttribute('data-tariff-name');
        if (t) return t;
        for (var n = a.parentNode; n && n !== document; n = n.parentNode) {
            if (/(^|\s)(tariff-card|t2-tariff-block-comparison)(\s|$)/.test(n.className || '')) {
                var el = n.querySelector('.tariff-name, .t2-tariff-title');
                return el ? el.textContent.replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '').slice(0, 60) : '';
            }
        }
        return '';   // сервер подпишет переход по адресу ссылки
    }

    function wrap(a) {
        if (a.getAttribute('data-g-href') || !isPartner(a)) return;
        var orig = a.href;
        a.setAttribute('data-g-href', orig);
        a.href = '/guard/t2.php?u=' + encodeURIComponent(orig) + '&t=' + encodeURIComponent(tariffOf(a)) + '&k=' + encodeURIComponent(G.k || '');
    }

    // Подменяем адрес при первом же касании ссылки - до клика, средней кнопки и «открыть в новой вкладке».
    function onTouch(e) {
        var a = linkOf(e.target);
        if (a) wrap(a);
    }
    // passive: обработчик ничего не отменяет, прокрутку пальцем на телефоне он задерживать не должен
    var opts = true;
    try {
        var probe = Object.defineProperty({}, 'passive', { get: function () { opts = { capture: true, passive: true }; return true; } });
        window.addEventListener('guard-probe', null, probe);
        window.removeEventListener('guard-probe', null, probe);
    } catch (e) {}
    var early = ['pointerdown', 'mousedown', 'touchstart', 'keydown', 'focusin', 'contextmenu'];
    for (var i = 0; i < early.length; i++) document.addEventListener(early[i], onTouch, opts);

    // Метрика считала такой клик внешним переходом на t2.ru - сохраняем это, раз адрес теперь внутренний.
    function onGo(e) {
        if (e.type === 'auxclick' && e.button !== 1) return;
        var a = linkOf(e.target);
        if (!a) return;
        wrap(a);
        var orig = a.getAttribute('data-g-href');
        if (orig && G.m && typeof window.ym === 'function') {
            try { window.ym(G.m, 'extLink', orig); } catch (err) {}
        }
    }
    document.addEventListener('click', onGo, true);
    document.addEventListener('auxclick', onGo, true);

    // Страницы сами пишут клик по кнопке заказа в Google-таблицу (sendClickToSheets) и берут адрес из href.
    // Им нужна исходная ссылка Т2, а не адрес перехода через /guard/t2.php - иначе в таблице меняются
    // столбцы «ссылка» и utm.
    function original(url) {
        var m = /\/guard\/t2\.php\?u=([^&#]+)/.exec(String(url));
        if (!m) return url;
        try { return decodeURIComponent(m[1]); } catch (e) { return url; }
    }
    if (typeof window.sendClickToSheets === 'function') {
        var pageLogger = window.sendClickToSheets;
        window.sendClickToSheets = function (tariff, url) { return pageLogger.call(this, tariff, original(url)); };
    }

    function lock() {
        document.documentElement.innerHTML = '<head><meta charset="UTF-8"><title>Доступ ограничен</title></head>'
            + '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#111;color:#eee;font:16px/1.5 Arial,sans-serif">'
            + '<div style="text-align:center;padding:24px"><div style="font-size:72px;font-weight:800;color:#a7fc00">403</div><h1 style="font-size:24px">Доступ ограничен</h1></div></body>';
    }

    function beacon() {
        if (!G.k || !window.JSON || !window.XMLHttpRequest) return;
        try {
            var x = new XMLHttpRequest();
            x.open('POST', '/guard/v.php', true);
            x.setRequestHeader('Content-Type', 'text/plain;charset=UTF-8');
            x.onload = function () {
                try {
                    if (x.status === 200 && JSON.parse(x.responseText).b) lock();
                } catch (err) {}
            };
            x.send(JSON.stringify({ k: G.k, s: 2, wd: navigator.webdriver ? 1 : 0, scr: (screen.width || 0) + 'x' + (screen.height || 0) }));
        } catch (e) {}
    }
    // Ранний сигнал (стадия 1) ушёл из вставки в начале страницы; если сервер ответил на него блокировкой,
    // закрываем страницу. Здесь - стадия 2: страница разобрана целиком, скрипт выполнился.
    // ClientID Метрики (cookie _ym_uid) у нового посетителя появляется чуть позже - тогда сигнал
    // повторяется один раз, и сервер получает ClientID.
    G.f = lock;
    if (G.b) lock();
    var ymCookie = /(?:^|; )_ym_uid=/;
    beacon();
    if (!ymCookie.test(document.cookie)) {
        var tries = 0;
        var timer = setInterval(function () {
            if (ymCookie.test(document.cookie)) { clearInterval(timer); beacon(); }
            else if (++tries >= 10) clearInterval(timer);
        }, 1000);
    }

    if (G.v === 'warn' && G.m && typeof window.ym === 'function') {
        try { window.ym(G.m, 'params', { guard_verdict: 'warn', guard_ip_visits: G.n }); } catch (e) {}
    }
})();
