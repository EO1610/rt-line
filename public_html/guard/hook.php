<?php
/**
 * guard/hook.php - защита от ботов на rt-line.ru (раунд 42, 30.10.2026) там, куда не доходит gate.php.
 * Ядро - тот же lib.php, что на sim-t2.ru и vostok-tarif.ru; журнал, бан-лист и настройки - общие (~/guard_shared).
 *
 *   guard_page()                      страницы, которые собирает PHP: city.php (страницы городов), privacy.php.
 *                                     То же, что gate.php делает с index.html: бан-лист (403), визит в журнал,
 *                                     вставка защиты сразу после <head> (через буфер вывода). Вызывать до вывода.
 *   guard_order($tariff, $orderId)    api/bot.php перед сохранением заявки. Заявка - целевое действие сайта (как переход
 *                                     на Т2 у sim-t2.ru): пишется в журнал, норма по ClientID - та же. false - заявку не
 *                                     принимать (бан, программа вместо браузера; только в режиме «блокировать»).
 *
 * Любая ошибка защиты (нет базы, битый lib.php) - страница и заявка работают как без неё: сайт важнее.
 */
// только подключение из city.php, privacy.php, api/bot.php; открыть /guard/hook.php напрямую - 404
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
if (!defined('GUARD')) define('GUARD', 1);

function guard_lib(): bool {
    if (function_exists('g_gate')) return true;
    if (!is_file(__DIR__ . '/lib.php')) return false;
    require_once __DIR__ . '/lib.php';
    return true;
}

function guard_fail(string $where, Throwable $e): void {
    if (function_exists('g_log_error')) g_log_error($where . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}

function guard_page(): void {
    try {
        if (!guard_lib()) return;
        $gate = g_gate();   // заблокированному отдаёт 403 и завершает скрипт
    } catch (Throwable $e) {
        guard_fail('page', $e);
        return;
    }
    if ($gate['crawler']) return;
    // свежая страница на каждый заход: в неё вшита метка визита (как в gate.php)
    header('Cache-Control: private, no-cache');
    if ($gate['inject'] === '') return;
    $inject = $gate['inject'];
    ob_start(function ($html) use ($inject) {
        if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
        } else {
            $pos = stripos($html, '</head>');
            if ($pos === false) $pos = strripos($html, '</body>');
        }
        return $pos !== false ? substr($html, 0, $pos) . $inject . substr($html, $pos) : $html;
    });
}

function guard_order(string $tariff, string $orderId): bool {
    try {
        if (!guard_lib()) return true;
        return g_order($tariff, $orderId);
    } catch (Throwable $e) {
        guard_fail('order', $e);
        return true;
    }
}

/** Как g_transition() в lib.php, только вместо 302/403 - ответ «принять заявку или нет»: bot.php отвечает странице JSON. */
function g_order(string $tariff, string $orderId): bool {
    $db = g_db();
    $S  = g_settings();
    $x  = g_ctx();
    $enforce = $S['mode'] === 'enforce';
    $cls   = g_ua_class($x['ua']);
    if ($cls['kind'] === 'crawler') return true;   // роботы форм не отправляют; в журнал не пишем (у bot.php свои ловушки)
    $white = g_is_white($db, $x['ip'], $x['ipk']);
    $ban   = $white ? null : g_active_ban($db, $x['ipk'], $x['now']);
    if (!$white && !$ban && $cls['kind'] === 'auto') {
        $ban = g_ban($db, $x['ipk'], $x['ip'], 'Автоматизированный браузер (' . $cls['name'] . ')', 'auto', $x['site']);
    }

    // Визит, из которого заявка: по cookie браузера (gvid) - верна и при смене IP (мобильная сеть, Wi-Fi), иначе последний
    // визит с этого IP. Страницу открыли с адреса, который с тех пор забанен, а заявку шлют уже с другого - тоже не принимаем.
    $visit = null;
    $from = $x['now'] - max(1, (int)$S['window_h']) * 3600;
    if ($x['vid_in'] !== '') {
        $st = $db->prepare("SELECT * FROM visits WHERE site=? AND vid=? AND kind='human' AND started>? ORDER BY id DESC LIMIT 1");
        $st->execute([$x['site'], $x['vid_in'], $from]);
        $visit = $st->fetch() ?: null;
        if ($visit && !$white && !$ban && $visit['ipk'] !== $x['ipk']) $ban = g_active_ban($db, (string)$visit['ipk'], $x['now']);
    }
    if (!$visit) {
        $st = $db->prepare("SELECT * FROM visits WHERE site=? AND ipk=? AND kind='human' AND last_seen>=? ORDER BY id DESC LIMIT 1");
        $st->execute([$x['site'], $x['ipk'], $x['now'] - max(1, (int)$S['session_min']) * 60]);
        $visit = $st->fetch() ?: null;
    }
    // ClientID - из cookie Метрики, иначе из визита; его бан - как бан IP; заявка сверх нормы с этого ClientID за окно
    // (на любых IP) - бан ClientID, и эту заявку уже не принимаем
    $cid = $x['cid'] !== '' ? $x['cid'] : ($visit ? (string)$visit['cid'] : '');
    if (!$white && !$ban) $ban = g_cid_ban($db, $cid, $x['now']);
    if (!$white && !$ban && $cid !== '' && !empty($S['cid_rule']) && $cls['kind'] === 'human') {
        $cn = g_cid_count($db, $S, $x, $cid, 'clicks') + 1;
        $norm = max(1, (int)$S['norm']);
        if ($cn > $norm) {
            $ban = g_ban($db, g_cid_key($cid), $x['ip'], $cn . '-я заявка с ClientID за ' . (int)$S['window_h'] . ' ч (норма ' . $norm . ')', 'auto', $x['site']);
        }
    }

    $allowed = 1;
    $reason  = '';
    if ($white) {
        $verdict = 'white';
    } elseif ($ban) {
        $verdict = 'ban';
        $reason  = (string)$ban['reason'];
        if ($enforce) $allowed = 0;
    } elseif ($cls['kind'] === 'tool') {
        $verdict = 'tool';
        $reason  = 'Не браузер (' . $cls['name'] . ')';
        if ($enforce) $allowed = 0;
    } else {
        $verdict = $visit && $visit['verdict'] === 'warn' ? 'warn' : 'ok';
        if ($verdict === 'warn') $reason = (string)$visit['reason'];
    }

    // в журнал - тариф и номер заявки (по нему её видно в CRM), данных покупателя здесь нет
    $src = $visit ?: ['id' => null, 'n' => 0, 'yclid' => '', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'utm_content' => '', 'utm_term' => '', 'referrer' => '', 'vid' => ''];
    $db->prepare('INSERT INTO clicks(ts, site, ipk, ip, visit_id, vid, cid, tariff, target, page, referrer, yclid,
            utm_source, utm_medium, utm_campaign, utm_content, utm_term, ua, n, allowed, verdict, reason)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
       ->execute([$x['now'], $x['site'], $x['ipk'], $x['ip'], $src['id'], $src['vid'] !== '' ? $src['vid'] : $x['vid_in'], $cid,
            g_clean($tariff, 80) !== '' ? g_clean($tariff, 80) : 'тариф не выбран', 'заявка ' . g_clean($orderId, 40),
            $x['referrer'] !== '' ? $x['referrer'] : (isset($src['last_page']) ? $src['last_page'] : ''), $src['referrer'], $src['yclid'],
            $src['utm_source'], $src['utm_medium'], $src['utm_campaign'], $src['utm_content'], $src['utm_term'],
            $x['ua'], (int)$src['n'], $allowed, $verdict, $reason]);
    if ($visit) {
        $db->prepare("UPDATE visits SET clicks=clicks+1, last_seen=?, cid=CASE WHEN ?<>'' THEN ? ELSE cid END WHERE id=?")
           ->execute([$x['now'], $x['cid'], $x['cid'], $visit['id']]);
    }
    if (!$allowed && $ban) g_ban_hit($db, $ban, $x['now']);
    return (bool)$allowed;
}
