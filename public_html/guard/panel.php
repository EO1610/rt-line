<?php
/**
 * guard/panel.php - панель защиты от скликивания:
 * целевые действия (переходы на Т2 с sim-t2.ru и vostok-tarif.ru, заявки rt-line.ru - раунд 42), журнал визитов, бан-лист (заблокировать / разблокировать), отчёт для Директа, настройки.
 * Вход по паролю (задаётся командой cli.php passwd). Журнал общий для всех сайтов клиента (каталог данных
 * в config.php у них один): сайт виден в столбце «Сайт» и выбирается фильтром, бан-лист и белый список общие,
 * норма визитов считается на каждом сайте отдельно. Панель открывается по адресу любого из сайтов.
 */
define('GUARD', 1);
require __DIR__ . '/lib.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$c   = g_config();
$db  = g_db();
$S   = g_settings();
$now = time();
$myIp  = g_client_ip();
$myIpk = g_ip_key($myIp);

$sessDir = g_data_dir() . '/sess';
if (!is_dir($sessDir)) @mkdir($sessDir, 0700, true);
session_save_path($sessDir);
session_name('GSESS');
ini_set('session.gc_maxlifetime', '43200');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['lifetime' => 0, 'path' => '/guard/', 'secure' => g_is_https(), 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function p_get(string $k, string $def = ''): string { return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $def; }
function p_post(string $k): string { return isset($_POST[$k]) && is_string($_POST[$k]) ? trim($_POST[$k]) : ''; }
function p_url(array $over = []): string {
    $q = array_merge(array_intersect_key($_GET, array_flip(['tab', 'site', 'days', 'q', 'f', 'from', 'to', 'scope'])), $over);
    $q = array_filter($q, function ($v) { return is_string($v) ? $v !== '' : $v !== null; });
    return 'panel.php' . ($q ? '?' . http_build_query($q) : '');
}
function p_time(int $ts): string { return $ts ? date('d.m.Y, H:i', $ts) : '-'; }
function p_back(string $msg = ''): void {
    if ($msg !== '') $_SESSION['flash'] = $msg;
    $ret = p_post('ret');
    header('Location: ' . (preg_match('~^panel\.php(\?[^\r\n]*)?$~', $ret) ? $ret : 'panel.php'), true, 303);
    exit;
}

// ---------------------------------------------------------------- вход

if (empty($_SESSION['auth'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $st = $db->prepare('SELECT COUNT(*) FROM logins WHERE ip=? AND ok=0 AND ts>?');
        $st->execute([$myIp, $now - 900]);
        if ((int)$st->fetchColumn() >= 5) {
            $err = 'Слишком много неверных попыток. Повторите через 15 минут.';
        } elseif (!hash_equals($_SESSION['csrf'], p_post('csrf'))) {
            $err = 'Сессия устарела, попробуйте ещё раз.';
        } elseif (!empty($S['pass_hash']) && password_verify(p_post('pass'), $S['pass_hash'])) {
            $db->prepare('INSERT INTO logins(ip, ts, ok) VALUES(?,?,1)')->execute([$myIp, $now]);
            session_regenerate_id(true);
            $_SESSION['auth'] = 1;
            header('Location: panel.php', true, 303);
            exit;
        } else {
            $db->prepare('INSERT INTO logins(ip, ts, ok) VALUES(?,?,0)')->execute([$myIp, $now]);
            $err = empty($S['pass_hash']) ? 'Пароль панели ещё не задан.' : 'Неверный пароль.';
        }
    }
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Вход</title>'
       . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0f1014;color:#e7e8ec;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}'
       . 'form{width:300px;padding:28px;background:#17181d;border:1px solid #262830;border-radius:12px}h1{font-size:18px;margin:0 0 18px}'
       . 'input{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:8px;border:1px solid #33363f;background:#0f1014;color:#fff;font-size:14px}'
       . 'button{width:100%;margin-top:12px;padding:10px;border:0;border-radius:8px;background:#7c5cff;color:#fff;font-weight:600;font-size:14px;cursor:pointer}'
       . '.e{color:#ff6b6b;margin:0 0 12px}</style></head><body><form method="post"><h1>Защита от скликивания</h1>'
       . ($err !== '' ? '<p class="e">' . h($err) . '</p>' : '')
       . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
       . '<input type="password" name="pass" placeholder="Пароль" autofocus required><button>Войти</button></form></body></html>';
    exit;
}

// ---------------------------------------------------------------- действия

/** Раунд 34: ClientID Метрики из формы (только цифры - с IP не спутать) или ''. */
function p_cid(string $v): string { return preg_match('/^\d{5,30}$/', $v) ? $v : ''; }

/** IP или диапазон из формы -> ключ бан-листа; '' если введена ерунда. */
function p_ipk(string $ip, bool $allowRange = false): string {
    if (filter_var($ip, FILTER_VALIDATE_IP)) return g_ip_key($ip);
    if ($allowRange && preg_match('~^([0-9a-f.:]+)/(\d{1,3})$~i', $ip, $m) && filter_var($m[1], FILTER_VALIDATE_IP)) return strtolower($ip);
    return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], p_post('csrf'))) p_back('Сессия устарела, действие не выполнено.');
    $act = p_post('act');
    $ip  = p_post('ip');
    $note = g_clean(p_post('note'), 200);
    switch ($act) {
        case 'logout':
            $_SESSION = [];
            session_destroy();
            header('Location: panel.php', true, 303);
            exit;
        case 'ban':
            if (p_cid($ip) !== '') {   // раунд 34: ClientID Метрики
                g_ban($db, g_cid_key($ip), '', 'Заблокирован вручную', 'manual', (string)$c['site'], $note, 0);
                p_back('ClientID ' . $ip . ' заблокирован.');
            }
            $ipk = p_ipk($ip);
            if ($ipk === '') p_back('Не удалось разобрать IP-адрес или ClientID.');
            $db->prepare('DELETE FROM whitelist WHERE ipk=?')->execute([$ipk]);
            g_ban($db, $ipk, $ip, 'Заблокирован вручную', 'manual', (string)$c['site'], $note, 0);
            p_back($ip . ' заблокирован' . ($ipk === $myIpk ? ' (это ваш текущий адрес)' : '') . '.');
        case 'unban':
            if (p_cid($ip) !== '') {   // раунд 34
                g_unban($db, g_cid_key($ip), 'панель');
                p_back('ClientID ' . $ip . ' разблокирован. Счётчик начат заново.');
            }
            $ipk = p_ipk($ip);
            if ($ipk === '') p_back('Не удалось разобрать IP-адрес.');
            g_unban($db, $ipk, 'панель');
            p_back($ip . ' разблокирован. Счётчик визитов с этого адреса начат заново.');
        case 'white_add':
            $ipk = p_ipk($ip, true);
            if ($ipk === '') p_back('Не удалось разобрать IP-адрес или диапазон.');
            $db->prepare('INSERT INTO whitelist(ipk, note, created) VALUES(?,?,?) ON CONFLICT(ipk) DO UPDATE SET note=excluded.note')->execute([$ipk, $note, $now]);
            g_unban($db, $ipk, 'белый список');
            p_back($ip . ' добавлен в белый список: не блокируется и не считается.');
        case 'white_del':
            $db->prepare('DELETE FROM whitelist WHERE ipk=?')->execute([$ip]);
            p_back($ip . ' убран из белого списка.');
        case 'settings':
            // ключ => [минимум, максимум, как называется в форме]
            $ints = ['norm' => [1, 1000, 'норма визитов'], 'warn_from' => [2, 1000, 'с какого визита помечать'], 'window_h' => [1, 720, 'окно подсчёта'],
                'ban_days' => [0, 3650, 'срок бана'], 'session_min' => [1, 1440, 'пауза между визитами'], 'retention_days' => [7, 730, 'срок хранения журнала']];
            foreach ($ints as $k => $lim) {
                $v = p_post($k);
                if (!ctype_digit($v) || (int)$v < $lim[0] || (int)$v > $lim[1]) {
                    p_back('Настройки не сохранены: «' . $lim[2] . '» - целое число от ' . $lim[0] . ' до ' . $lim[1] . '.');
                }
            }
            foreach ($ints as $k => $lim) g_set($k, (string)(int)p_post($k));
            g_set('mode', p_post('mode') === 'monitor' ? 'monitor' : 'enforce');
            g_set('ip_rule', p_post('ip_rule') === '1' ? '1' : '0');     // раунд 34
            g_set('cid_rule', p_post('cid_rule') === '1' ? '1' : '0');
            g_set('contact', g_clean(p_post('contact'), 200));
            p_back('Настройки сохранены.');
        case 'password':
            if (!password_verify(p_post('old'), (string)$S['pass_hash'])) p_back('Текущий пароль введён неверно.');
            if (strlen(p_post('new')) < 8 || p_post('new') !== p_post('new2')) p_back('Новый пароль: не короче 8 символов, оба поля должны совпадать.');
            g_set('pass_hash', password_hash(p_post('new'), PASSWORD_DEFAULT));
            p_back('Пароль изменён.');
    }
    p_back();
}

// ---------------------------------------------------------------- фильтры

$tabs = ['clicks' => 'Целевые действия', 'visits' => 'Визиты', 'bans' => 'Бан-лист', 'report' => 'Отчёт для Директа', 'settings' => 'Настройки'];
$tab  = isset($tabs[p_get('tab')]) ? p_get('tab') : 'clicks';
$sites = $db->query('SELECT DISTINCT site FROM visits ORDER BY site')->fetchAll(PDO::FETCH_COLUMN);
$site = in_array(p_get('site'), $sites, true) ? p_get('site') : '';
$days = in_array(p_get('days', '7'), ['1', '7', '30', '0'], true) ? (int)p_get('days', '7') : 7;
$from = $days === 1 ? strtotime('today') : ($days === 0 ? 0 : $now - $days * 86400);
$q    = g_clean(p_get('q'), 100);
$f    = p_get('f');
$page = max(1, (int)p_get('p', '1'));
$per  = 100;
$norm = max(1, (int)$S['norm']);
$warnFrom = max(2, (int)$S['warn_from']);

/** Условие поиска: IP (или его начало), код обращения G-123, yclid, ClientID, посетитель, кампания, тариф. */
function p_search(string $q, string $idCol, array $likeCols, array &$args): string {
    if ($q === '') return '';
    if (preg_match('/^(?:#|G-)(\d{1,12})$/i', $q, $m)) {
        $args[] = (int)$m[1];
        return " AND $idCol=?";
    }
    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    if (preg_match('/^[0-9a-f.:]+$/i', $q) && (strpos($q, '.') !== false || strpos($q, ':') !== false)) {
        $args[] = $like . '%';
        return " AND ip LIKE ? ESCAPE '\\'";
    }
    $parts = ['yclid=?', 'cid=?', "vid LIKE ? ESCAPE '\\'"];
    array_push($args, $q, $q, $like . '%');
    foreach ($likeCols as $col) {
        $parts[] = "$col LIKE ? ESCAPE '\\'";
        $args[] = '%' . $like . '%';
    }
    return ' AND (' . implode(' OR ', $parts) . ')';
}

function p_geo_map(PDO $db, array $ips): array {
    $ips = array_values(array_unique($ips));
    if (!$ips) return [];
    g_geo_fill($db, $ips);
    $st = $db->prepare('SELECT * FROM ipinfo WHERE ip IN (' . implode(',', array_fill(0, count($ips), '?')) . ')');
    $st->execute($ips);
    $map = [];
    foreach ($st as $r) $map[$r['ip']] = $r;
    return $map;
}

function p_in_set(PDO $db, string $sql, array $keys): array {
    $keys = array_values(array_unique($keys));
    if (!$keys) return [];
    $st = $db->prepare(str_replace('(IN)', '(' . implode(',', array_fill(0, count($keys), '?')) . ')', $sql));
    $st->execute($keys);
    return array_flip($st->fetchAll(PDO::FETCH_COLUMN));
}

function p_geo(array $geo, string $ip): string {
    if (!isset($geo[$ip]) || !$geo[$ip]['ok']) return '<span class="mut">-</span>';
    $g = $geo[$ip];
    $out = h(implode(', ', array_filter([$g['city'], $g['region'] !== $g['city'] ? $g['region'] : '', $g['country']])));
    if ($g['hosting']) $out .= ' <span class="tag t-red" title="Адрес дата-центра: обычные посетители с таких не заходят">хостинг</span>';
    if ($g['proxy'])   $out .= ' <span class="tag t-red" title="VPN или прокси">VPN/прокси</span>';
    if ($g['mobile'])  $out .= ' <span class="tag t-gray" title="Мобильная сеть: за одним адресом может быть много абонентов">моб. сеть</span>';
    if ($g['isp'] !== '') $out .= '<div class="mut small">' . h($g['isp']) . '</div>';
    return $out;
}

function p_ip(array $r, int $norm, int $warnFrom): string {
    $n = (int)$r['n'];
    $cls = $n > $norm ? 't-red' : ($n >= $warnFrom ? 't-yellow' : 't-green');
    return '<a class="ip" href="' . h(p_url(['tab' => 'visits', 'q' => $r['ip'], 'days' => '0', 'f' => null, 'p' => null])) . '">' . h($r['ip']) . '</a>'
         . ($n > 0 ? ' <span class="tag ' . $cls . '" title="Какой по счёту визит с этого IP за окно подсчёта">×' . $n . '</span>' : '')
         . (isset($r['counted']) && !$r['counted'] && $r['kind'] === 'human'
            ? '<div class="mut small" title="Тот же браузер вернулся без нового клика по рекламе - в норму не считается">повторный заход</div>' : '');
}

/**
 * Страница сайта адресом целиком, как её видит посетитель: https://sim-t2.ru/moskva/.
 * Хост берём из столбца «Сайт» (его пишет сервер), а не из Referer, путь - без меток (?yclid=…, utm),
 * чтобы переход по ссылке из панели не выглядел новым кликом по рекламе. Полный адрес с метками - в подсказке.
 */
function p_page_url(string $site, string $page): string {
    // $page - путь запроса (/moskva/?yclid=…) или полный адрес из Referer (https://sim-t2.ru/moskva/)
    $page = (string)preg_replace('~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', $page);
    $path = substr($page, 0, strcspn($page, '?#'));
    if ($path === '' || $path[0] !== '/') $path = '/' . $path;
    return 'https://' . $site . $path;
}

function p_page_link(string $site, string $page, string $class = ''): string {
    if ($page === '' || !preg_match('/^[a-z0-9.-]+$/i', $site)) return '<span class="mut">-</span>';
    $url = p_page_url($site, $page);
    $text = rawurldecode($url);
    if (!mb_check_encoding($text, 'UTF-8')) $text = $url;
    return '<a class="cut' . ($class !== '' ? ' ' . $class : '') . '" href="' . h($url) . '" target="_blank" rel="noopener noreferrer" title="' . h($page) . '">' . h($text) . '</a>';
}

function p_source(array $r): string {
    if ($r['utm_source'] !== '') return h($r['utm_source']);
    $host = (string)parse_url((string)$r['referrer'], PHP_URL_HOST);
    return $host !== '' ? h($host) : '<span class="mut">прямой заход</span>';
}

function p_utm(array $r): string {
    $parts = [];
    foreach (['source', 'medium', 'campaign', 'content', 'term'] as $k) {
        if ($r['utm_' . $k] !== '') $parts[] = $k . '=' . $r['utm_' . $k];
    }
    $out = $parts ? h(implode(' · ', $parts)) : '<span class="mut">-</span>';
    if ($r['yclid'] !== '') $out .= '<div class="small"><span class="tag t-gray">yclid</span> ' . h($r['yclid']) . '</div>';
    return $out;
}

function p_browser(string $ua): string {
    $b = 'другой';
    foreach (['YaBrowser' => 'Яндекс', 'Edg' => 'Edge', 'OPR' => 'Opera', 'SamsungBrowser' => 'Samsung', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $k => $name) {
        if (preg_match('~' . $k . '[/ ](\d+)~', $ua, $m)) { $b = $name . ($k === 'Safari' ? '' : ' ' . $m[1]); break; }
    }
    $os = '';
    foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'macOS', 'Linux' => 'Linux'] as $k => $name) {
        if (strpos($ua, $k) !== false) { $os = $name; break; }
    }
    return '<span title="' . h($ua) . '">' . h($b . ($os !== '' ? ' · ' . $os : '')) . '</span>';
}

function p_verdict(array $r, int $now): string {
    $title = $r['reason'] !== '' ? ' title="' . h($r['reason']) . '"' : '';
    switch ($r['verdict']) {
        case 'ban':   $t = !empty($r['blocked']) ? '<span class="tag t-red"' . $title . '>заблокирован</span>' : '<span class="tag t-orange"' . $title . '>к блокировке</span>'; break;
        case 'tool':  $t = '<span class="tag t-red"' . $title . '>не браузер</span>'; break;
        case 'warn':  $t = '<span class="tag t-yellow"' . $title . '>подозрительный</span>'; break;
        case 'white': $t = '<span class="tag t-blue">белый список</span>'; break;
        case 'bot':   $t = '<span class="tag t-gray">робот' . ($r['bot'] !== '' ? ': ' . h($r['bot']) : '') . '</span>'; break;
        default:
            $t = '<span class="tag t-green">ок</span>';
            if (isset($r['js']) && $r['started'] < $now - 120) {
                if (!$r['js']) $t = '<span class="tag t-gray" title="Страница запрошена, но скрипты не выполнились вовсе - так ведут себя загрузчики и боты">без JS</span>';
                elseif ((int)$r['js'] === 1) $t = '<span class="tag t-gray" title="Страница начала открываться, но до конца не загрузилась: посетитель ушёл в первые секунды либо у него не открылись внешние стили страницы (Font Awesome с cdnjs)">не догрузилась</span>';
            }
    }
    if (!empty($r['wd'])) $t .= ' <span class="tag t-red" title="Браузером управляет программа (navigator.webdriver)">webdriver</span>';
    return $t . ($r['reason'] !== '' ? '<div class="mut small">' . h($r['reason']) . '</div>' : '');
}

function p_actions(string $ip, bool $banned, bool $white): string {
    $hid = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="ret" value="' . h(p_url(['p' => p_get('p')])) . '">'
         . '<input type="hidden" name="ip" value="' . h($ip) . '">';
    if ($white) return '<span class="tag t-blue">белый список</span>';
    return '<form method="post" class="act">' . $hid . ($banned
        ? '<button name="act" value="unban" class="btn b-unban">Разблокировать</button>'
        : '<button name="act" value="ban" class="btn b-ban">Заблокировать</button>') . '</form>';
}

function p_pager(int $page, bool $more): string {
    if ($page === 1 && !$more) return '';
    return '<div class="pager">' . ($page > 1 ? '<a class="btn" href="' . h(p_url(['p' => (string)($page - 1)])) . '">← Новее</a>' : '')
         . '<span class="mut">стр. ' . $page . '</span>'
         . ($more ? '<a class="btn" href="' . h(p_url(['p' => (string)($page + 1)])) . '">Старее →</a>' : '') . '</div>';
}

// ---------------------------------------------------------------- отчёт для Директа (CSV)

$repFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', p_get('from')) ? p_get('from') : date('Y-m-d', $now - 6 * 86400);
$repTo   = preg_match('/^\d{4}-\d{2}-\d{2}$/', p_get('to')) ? p_get('to') : date('Y-m-d', $now);
$repScope = p_get('scope') === 'all' ? 'all' : 'sus';
$repArgs = [strtotime($repFrom . ' 00:00:00'), strtotime($repTo . ' 23:59:59')];
$repWhere = "started BETWEEN ? AND ? AND yclid<>''";
if ($site !== '') { $repWhere .= ' AND site=?'; $repArgs[] = $site; }
// подозрительные: сверх нормы и повторные, не браузеры, роботы с рекламной меткой, без выполнения JS
$repSus = " AND verdict<>'white' AND (verdict IN ('ban','warn','tool','bot') OR blocked=1 OR wd=1 OR (js=0 AND started<" . ($now - 120) . "))";

if ($tab === 'report' && p_get('export') === '1') {
    $st = $db->prepare("SELECT * FROM visits WHERE $repWhere" . ($repScope === 'sus' ? $repSus : '') . ' ORDER BY started');
    $st->execute($repArgs);
    $rows = $st->fetchAll();
    $geo = p_geo_map($db, array_slice(array_column($rows, 'ip'), 0, 100));
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="direct-report_' . ($site !== '' ? $site : 'all') . '_' . $repFrom . '_' . $repTo . '.csv"');
    $cell = function ($v) {
        $v = (string)$v;
        if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v;   // чтобы Excel не принял значение за формулу
        return '"' . str_replace('"', '""', $v) . '"';
    };
    $labels = ['ban' => 'сверх нормы визитов', 'warn' => 'повторный визит (подозрительный)', 'tool' => 'не браузер', 'bot' => 'робот', 'white' => 'белый список', 'ok' => 'ок'];
    echo "\xEF\xBB\xBF" . implode(';', array_map($cell, ['Дата и время (МСК)', 'Сайт', 'IP', 'Визит с IP за окно, №', 'yclid', 'utm_source', 'utm_medium',
        'utm_campaign', 'utm_content', 'utm_term', 'Страница входа', 'Откуда пришёл', 'Браузер (User-Agent)', 'Скрипты выполнились', 'Просмотров страниц',
        'Целевых действий', 'Оценка', 'Причина', 'Доступ закрыт (403)', 'География', 'Провайдер', 'Тип сети'])) . "\r\n";
    foreach ($rows as $r) {
        $g = isset($geo[$r['ip']]) && $geo[$r['ip']]['ok'] ? $geo[$r['ip']] : null;
        $label = isset($labels[$r['verdict']]) ? $labels[$r['verdict']] : $r['verdict'];
        if ($r['verdict'] === 'ok' && !$r['js'] && !$r['blocked']) $label = 'страница загружена без выполнения скриптов';
        if ($r['wd']) $label = 'автоматизированный браузер';
        echo implode(';', array_map($cell, [date('d.m.Y H:i:s', (int)$r['started']), $r['site'], $r['ip'], $r['n'], $r['yclid'], $r['utm_source'], $r['utm_medium'],
            $r['utm_campaign'], $r['utm_content'], $r['utm_term'], $r['landing'] !== '' ? p_page_url((string)$r['site'], (string)$r['landing']) : '', $r['referrer'], $r['ua'],
            (int)$r['js'] >= 2 ? 'да' : ((int)$r['js'] === 1 ? 'страница не догрузилась' : 'нет'), $r['hits'],
            $r['clicks'], $label, $r['reason'], $r['blocked'] ? 'да' : 'нет',
            $g ? implode(', ', array_filter([$g['city'], $g['region'], $g['country']])) : '', $g ? $g['isp'] : '',
            $g ? implode(', ', array_filter([$g['hosting'] ? 'хостинг' : '', $g['proxy'] ? 'VPN/прокси' : '', $g['mobile'] ? 'мобильная сеть' : ''])) : ''])) . "\r\n";
    }
    exit;
}

// ---------------------------------------------------------------- шапка

$siteSql  = $site !== '' ? ' AND site=?' : '';
$siteArgs = $site !== '' ? [$site] : [];
$today = strtotime('today');
$one = function (string $sql, array $args = []) use ($db) { $st = $db->prepare($sql); $st->execute($args); return (int)$st->fetchColumn(); };
$stat = [
    'Визитов сегодня'      => $one("SELECT COUNT(*) FROM visits WHERE started>=? AND kind='human'$siteSql", array_merge([$today], $siteArgs)),
    'из них с рекламы'     => $one("SELECT COUNT(*) FROM visits WHERE started>=? AND kind='human' AND yclid<>''$siteSql", array_merge([$today], $siteArgs)),
    'Целевых действий'     => $one("SELECT COUNT(*) FROM clicks WHERE ts>=? AND allowed=1$siteSql", array_merge([$today], $siteArgs)),
    'Отказано в доступе'   => $one("SELECT COUNT(*) FROM visits WHERE started>=? AND blocked=1$siteSql", array_merge([$today], $siteArgs)),
    'В бане сейчас'        => $one('SELECT COUNT(*) FROM bans WHERE active=1 AND (expires=0 OR expires>?)', [$now]),
];
$flash = isset($_SESSION['flash']) ? (string)$_SESSION['flash'] : '';
unset($_SESSION['flash']);
$myWhite = g_is_white($db, $myIp, $myIpk);
$myBan   = g_active_ban($db, $myIpk, $now);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Защита от скликивания - <?= h($tabs[$tab]) ?></title>
<style>
:root{--bg:#0f1014;--card:#17181d;--line:#262830;--text:#e7e8ec;--mut:#8b8f9a;--accent:#7c5cff}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:13px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}
a{color:#b9a8ff;text-decoration:none}a:hover{text-decoration:underline}
.wrap{padding:16px 20px 40px}
.top{display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin-bottom:12px}
h1{font-size:20px;margin:0}
.top form{margin-left:auto}
.stats{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.stat{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:6px 12px;color:var(--mut)}
.stat b{color:var(--text);font-size:15px;margin-left:6px}
.me{color:var(--mut);margin:0 0 12px}.me form{display:inline}
.tabs{display:flex;flex-wrap:wrap;gap:4px;margin-bottom:12px;border-bottom:1px solid var(--line)}
.tabs a{padding:8px 14px;color:var(--mut);border-radius:8px 8px 0 0}
.tabs a.on{color:#fff;background:var(--card);border:1px solid var(--line);border-bottom-color:var(--card);margin-bottom:-1px}
.flash{background:#1d2a1f;border:1px solid #2f5d38;color:#c9f3d2;border-radius:8px;padding:8px 12px;margin-bottom:12px}
.warnbox{background:#2b2413;border:1px solid #6b5514;color:#f5dc8a;border-radius:8px;padding:8px 12px;margin-bottom:12px}
.filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:12px}
input,select,textarea{background:var(--bg);color:var(--text);border:1px solid #33363f;border-radius:6px;padding:6px 8px;font:inherit}
input[type=radio]{vertical-align:middle}
.btn{display:inline-block;background:#22242b;color:var(--text);border:1px solid #3a3d47;border-radius:6px;padding:5px 10px;font:inherit;cursor:pointer;white-space:nowrap}
.btn:hover{background:#2b2e37;text-decoration:none}
.b-main{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:600}
.b-ban{border-color:#a33;color:#ff8a8a}.b-ban:hover{background:#3a1717}
.b-unban{border-color:#2f7d46;color:#7be39a}.b-unban:hover{background:#15301d}
.scroll{overflow-x:auto;background:var(--card);border:1px solid var(--line);border-radius:10px}
table{border-collapse:collapse;width:100%;min-width:1100px}
th{text-align:left;color:var(--mut);font-weight:500;padding:8px 10px;border-bottom:1px solid var(--line);white-space:nowrap}
td{padding:8px 10px;border-bottom:1px solid var(--line);vertical-align:top}
tr:last-child td{border-bottom:0}
tr.r-ban td:first-child{box-shadow:inset 3px 0 0 #ff5c5c}tr.r-warn td:first-child{box-shadow:inset 3px 0 0 #f5c542}
.tag{display:inline-block;border-radius:4px;padding:0 6px;font-size:11px;font-weight:600;line-height:18px;white-space:nowrap}
.t-green{background:#143a22;color:#6fe39a}.t-yellow{background:#3d3210;color:#f5c542}.t-red{background:#451a1a;color:#ff8080}
.t-orange{background:#4a2b10;color:#ffae5c}.t-blue{background:#16304a;color:#7cc4ff}.t-gray{background:#2a2c33;color:#b4b8c2}
.mut{color:var(--mut)}.small{font-size:11px}.nw{white-space:nowrap}.ip{color:var(--text);font-weight:600}
.cut{max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}a.cut{display:inline-block;vertical-align:top;max-width:300px}
.act{margin:0}.pager{display:flex;gap:12px;align-items:center;justify-content:center;margin-top:12px}
.empty{padding:28px;text-align:center;color:var(--mut)}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px;margin-bottom:16px;max-width:900px}
.card h2{font-size:15px;margin:0 0 12px}.card p{margin:0 0 10px;color:#c5c8d0}
.row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px}.row label{min-width:340px;color:#c5c8d0}
.row input[type=text],.row input[type=password]{width:260px}.row input.num{width:90px}
.row.top{align-items:flex-start}.opts{display:flex;flex-direction:column;gap:6px}.opts label{min-width:0}
ol{margin:0 0 10px 18px;padding:0;color:#c5c8d0}li{margin-bottom:4px}
textarea{width:100%;max-width:420px;height:150px}
</style>
</head>
<body>
<div class="wrap">
<div class="top">
    <h1>Защита от скликивания</h1>
    <span class="mut"><?= h(implode(' + ', $sites ?: [(string)$c['site']])) ?> · <?= $S['mode'] === 'enforce' ? 'блокировка включена' : 'режим наблюдения: никто не блокируется' ?> · норма <?= $norm ?> за <?= (int)$S['window_h'] ?> ч<?= !empty($S['ip_rule']) ? ': визиты с IP' : '' ?><?= !empty($S['cid_rule']) ? (!empty($S['ip_rule']) ? ', ' : ': ') . 'клики по рекламе и переходы с ClientID' : '' ?><?= empty($S['ip_rule']) && empty($S['cid_rule']) ? ' - не считается, действует только бан-лист' : '' ?> на каждом сайте</span>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button name="act" value="logout" class="btn">Выйти</button></form>
</div>
<div class="stats"><?php foreach ($stat as $k => $v): ?><div class="stat"><?= h($k) ?><b><?= $v ?></b></div><?php endforeach; ?></div>
<div class="me">Ваш IP: <b><?= h($myIp) ?></b>
<?php if ($myWhite): ?> <span class="tag t-blue">в белом списке</span>
<?php else: ?><?= $myBan ? ' <span class="tag t-red">заблокирован</span>' : '' ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="ret" value="<?= h(p_url()) ?>"><input type="hidden" name="ip" value="<?= h($myIp) ?>"><input type="hidden" name="note" value="добавлен из панели"><button name="act" value="white_add" class="btn">В белый список</button></form>
<?php endif; ?></div>
<?php if ($flash !== ''): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>
<div class="tabs"><?php foreach ($tabs as $k => $name): ?><a href="<?= h(p_url(['tab' => $k, 'q' => null, 'f' => null, 'p' => null])) ?>"<?= $k === $tab ? ' class="on"' : '' ?>><?= h($name) ?></a><?php endforeach; ?></div>

<?php if ($tab === 'clicks' || $tab === 'visits'): ?>
<form class="filters" method="get">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <select name="site"><option value="">Все сайты</option><?php foreach ($sites as $s): ?><option<?= $s === $site ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select>
    <select name="days"><?php foreach (['1' => 'Сегодня', '7' => '7 дней', '30' => '30 дней', '0' => 'Всё время'] as $k => $name): ?><option value="<?= $k ?>"<?= (int)$k === $days ? ' selected' : '' ?>><?= $name ?></option><?php endforeach; ?></select>
    <select name="f">
        <option value="">Все записи</option>
        <option value="sus"<?= $f === 'sus' ? ' selected' : '' ?>>Подозрительные и заблокированные</option>
        <option value="blocked"<?= $f === 'blocked' ? ' selected' : '' ?>>Только заблокированные</option>
        <?php if ($tab === 'visits'): ?><option value="ads"<?= $f === 'ads' ? ' selected' : '' ?>>Только с рекламы (yclid)</option>
        <option value="bots"<?= $f === 'bots' ? ' selected' : '' ?>>Роботы</option><?php endif; ?>
    </select>
    <input type="text" name="q" value="<?= h($q) ?>" placeholder="IP, yclid, ClientID, код G-123" size="30">
    <button class="btn b-main">Показать</button>
    <?php if ($q !== '' || $f !== ''): ?><a href="<?= h(p_url(['q' => null, 'f' => null, 'p' => null])) ?>">сбросить</a><?php endif; ?>
</form>
<?php endif; ?>

<?php
// ---------------------------------------------------------------- переходы на Т2
if ($tab === 'clicks'):
    $args = [$from];
    $where = 'ts>=?';
    if ($site !== '') { $where .= ' AND site=?'; $args[] = $site; }
    if ($f === 'sus') $where .= " AND (allowed=0 OR verdict IN ('warn','ban','tool'))";
    if ($f === 'blocked') $where .= ' AND allowed=0';
    $where .= p_search($q, 'visit_id', ['utm_campaign', 'tariff', 'target'], $args);   // раунд 42: и по номеру заявки
    $st = $db->prepare("SELECT * FROM clicks WHERE $where ORDER BY id DESC LIMIT " . ($per + 1) . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($args);
    $rows = $st->fetchAll();
    $more = count($rows) > $per;
    $rows = array_slice($rows, 0, $per);
    $geo    = p_geo_map($db, array_column($rows, 'ip'));
    $banned = p_in_set($db, 'SELECT ipk FROM bans WHERE active=1 AND (expires=0 OR expires>' . $now . ') AND ipk IN (IN)', array_column($rows, 'ipk'));
    $whites = p_in_set($db, 'SELECT ipk FROM whitelist WHERE ipk IN (IN)', array_column($rows, 'ipk'));
    // Раунд 34: у ClientID - какой по счёту это переход с него за окно подсчёта (как «×N» у IP) и бан ClientID
    $cidN = [];
    $st = $db->prepare('SELECT COUNT(*) FROM clicks WHERE site=? AND cid=? AND ts>? AND id<=?');
    foreach ($rows as $r) {
        if ($r['cid'] === '') continue;
        $st->execute([$r['site'], $r['cid'], (int)$r['ts'] - max(1, (int)$S['window_h']) * 3600, (int)$r['id']]);
        $cidN[$r['id']] = (int)$st->fetchColumn();
    }
    $cidBan = p_in_set($db, 'SELECT ipk FROM bans WHERE active=1 AND (expires=0 OR expires>' . $now . ') AND ipk IN (IN)', array_map('g_cid_key', array_filter(array_column($rows, 'cid'))));
?>
<div class="scroll">
<?php if (!$rows): ?><div class="empty">Целевых действий за выбранный период нет.</div><?php else: ?>
<table>
<tr><th>Статус</th><th>Время</th><th>Сайт</th><th>Посетитель</th><th>Тариф</th><th>Источник</th><th>География</th><th>IP</th><th>UTM</th><th>ClientID Метрики</th><th></th></tr>
<?php foreach ($rows as $r): $isBan = isset($banned[$r['ipk']]); $isOrder = strpos((string)$r['target'], 'заявка ') === 0;   // раунд 42: заявка rt-line.ru ?>
<tr class="<?= !$r['allowed'] || $r['verdict'] === 'ban' ? 'r-ban' : ($r['verdict'] === 'warn' ? 'r-warn' : '') ?>">
    <td><?php if (!$r['allowed']): ?><span class="tag t-orange" title="<?= h($r['reason']) ?>"><?= $isOrder ? 'Заявка не принята' : 'Переход заблокирован' ?></span>
        <?php elseif ($r['verdict'] === 'ban'): ?><span class="tag t-orange" title="<?= h($r['reason']) ?>">к блокировке</span>
        <?php elseif ($r['verdict'] === 'warn'): ?><span class="tag t-yellow" title="<?= h($r['reason']) ?>">подозрительный</span>
        <?php else: ?><span class="tag t-green"><?= $isOrder ? 'заявка принята' : 'переход выполнен' ?></span><?php endif; ?></td>
    <td class="nw"><?= p_time((int)$r['ts']) ?></td>
    <td class="nw"><?= h($r['site']) ?></td>
    <td><?php if ($r['vid'] !== ''): ?><a href="<?= h(p_url(['q' => $r['vid'], 'days' => '0', 'p' => null])) ?>" title="Все действия этого браузера"><?= h(substr($r['vid'], 0, 8)) ?>…</a><?php else: ?><span class="mut">-</span><?php endif; ?></td>
    <td><span title="<?= h($r['target']) ?>"><?= h($r['tariff']) ?></span><?php if ($isOrder): ?><div class="small"><?= h($r['target']) ?></div><?php endif; ?><?php if ($r['page'] !== ''): ?><div class="small"><?= p_page_link((string)$r['site'], (string)$r['page'], 'mut') ?></div><?php endif; ?></td>
    <td><?= p_source($r) ?></td>
    <td><?= p_geo($geo, $r['ip']) ?></td>
    <td class="nw"><?= p_ip($r, $norm, $warnFrom) ?></td>
    <td><?= p_utm($r) ?></td>
    <td class="nw"><?php if ($r['cid'] !== ''): $cn = $cidN[$r['id']]; ?><a class="ip" href="<?= h(p_url(['q' => $r['cid'], 'days' => '0', 'p' => null])) ?>" title="Все действия с этого ClientID"><?= h($r['cid']) ?></a> <span class="tag <?= $cn > $norm ? 't-red' : ($cn >= $warnFrom ? 't-yellow' : 't-green') ?>" title="Какое по счёту целевое действие с этого ClientID за <?= (int)$S['window_h'] ?> ч">×<?= $cn ?></span>
        <form method="post" class="act"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="ret" value="<?= h(p_url(['p' => p_get('p')])) ?>"><input type="hidden" name="ip" value="<?= h($r['cid']) ?>"><?= isset($cidBan[g_cid_key($r['cid'])])
            ? '<span class="tag t-red">бан</span> <button name="act" value="unban" class="btn b-unban" title="Разблокировать этот ClientID">Снять бан</button>'
            : '<button name="act" value="ban" class="btn b-ban" title="Заблокировать этот ClientID (браузер) на любом IP">Бан</button>' ?></form><?php else: ?><span class="mut">-</span><?php endif; ?></td>
    <td><?= p_actions($r['ip'], $isBan, isset($whites[$r['ipk']])) ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
<?= p_pager($page, $more) ?>

<?php
// ---------------------------------------------------------------- визиты
elseif ($tab === 'visits'):
    $args = [$from];
    $where = 'started>=?';
    if ($site !== '') { $where .= ' AND site=?'; $args[] = $site; }
    if ($f === 'bots') $where .= " AND kind='crawler'";
    else {
        if ($q === '') $where .= " AND kind<>'crawler'";
        if ($f === 'sus') $where .= " AND (verdict IN ('ban','warn','tool') OR blocked=1 OR wd=1)";
        if ($f === 'blocked') $where .= ' AND blocked=1';
        if ($f === 'ads') $where .= " AND yclid<>''";
    }
    $where .= p_search($q, 'id', ['utm_campaign'], $args);
    $st = $db->prepare("SELECT * FROM visits WHERE $where ORDER BY id DESC LIMIT " . ($per + 1) . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($args);
    $rows = $st->fetchAll();
    $more = count($rows) > $per;
    $rows = array_slice($rows, 0, $per);
    $geo    = p_geo_map($db, array_column($rows, 'ip'));
    $banned = p_in_set($db, 'SELECT ipk FROM bans WHERE active=1 AND (expires=0 OR expires>' . $now . ') AND ipk IN (IN)', array_column($rows, 'ipk'));
    $whites = p_in_set($db, 'SELECT ipk FROM whitelist WHERE ipk IN (IN)', array_column($rows, 'ipk'));
    $cidBan = p_in_set($db, 'SELECT ipk FROM bans WHERE active=1 AND (expires=0 OR expires>' . $now . ') AND ipk IN (IN)', array_map('g_cid_key', array_filter(array_column($rows, 'cid'))));   // раунд 34
?>
<div class="scroll">
<?php if (!$rows): ?><div class="empty">Визитов за выбранный период нет.</div><?php else: ?>
<table>
<tr><th>Оценка</th><th>Время</th><th>Сайт</th><th>IP</th><th>География</th><th>Источник</th><th>UTM</th><th>Страница входа</th><th title="Просмотров страниц за визит">Просм.</th><th title="Целевых действий за визит: переходов на Т2, заявок">Действ.</th><th>Браузер</th><th></th></tr>
<?php foreach ($rows as $r): ?>
<tr class="<?= $r['verdict'] === 'ban' || $r['verdict'] === 'tool' ? 'r-ban' : ($r['verdict'] === 'warn' ? 'r-warn' : '') ?>">
    <td><?= p_verdict($r, $now) ?></td>
    <td class="nw"><?= p_time((int)$r['started']) ?><div class="mut small">G-<?= (int)$r['id'] ?></div></td>
    <td class="nw"><?= h($r['site']) ?></td>
    <td class="nw"><?= p_ip($r, $norm, $warnFrom) ?></td>
    <td><?= p_geo($geo, $r['ip']) ?></td>
    <td><?= p_source($r) ?></td>
    <td><?= p_utm($r) ?></td>
    <td><?= p_page_link((string)$r['site'], (string)$r['landing']) ?></td>
    <td><?= (int)$r['hits'] ?></td>
    <td><?= (int)$r['clicks'] ?: '<span class="mut">-</span>' ?></td>
    <td><?= p_browser($r['ua']) ?><?php if ($r['cid'] !== ''): ?><div class="mut small" title="ClientID Метрики">cid <?= h($r['cid']) ?><?= isset($cidBan[g_cid_key($r['cid'])]) ? ' <span class="tag t-red">бан ClientID</span>' : '' ?></div><?php endif; ?></td>
    <td><?= $r['kind'] === 'crawler' ? '' : p_actions($r['ip'], isset($banned[$r['ipk']]), isset($whites[$r['ipk']])) ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
<?= p_pager($page, $more) ?>

<?php
// ---------------------------------------------------------------- бан-лист
elseif ($tab === 'bans'):
    $bans = $db->query('SELECT * FROM bans WHERE active=1 AND (expires=0 OR expires>' . $now . ') ORDER BY id DESC LIMIT 500')->fetchAll();
    $gone = $db->query('SELECT * FROM bans WHERE active=0 ORDER BY removed DESC LIMIT 30')->fetchAll();
    $white = $db->query('SELECT * FROM whitelist ORDER BY created DESC')->fetchAll();
    $geo = p_geo_map($db, array_slice(array_column($bans, 'ip'), 0, 100));
    $hid = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="ret" value="' . h(p_url()) . '">';
?>
<div class="card">
    <h2>Заблокировать IP или ClientID вручную</h2>
    <form method="post" class="row"><?= $hid ?>
        <input type="text" name="ip" placeholder="IP-адрес или ClientID Метрики" required>
        <input type="text" name="note" placeholder="Комментарий (необязательно)">
        <button name="act" value="ban" class="btn b-ban">Заблокировать</button>
    </form>
    <p class="mut">Бан действует на всех сайтах: <?= h(implode(', ', $sites ?: [(string)$c['site']])) ?>. Ручной бан бессрочный - до кнопки «Разблокировать». Автоматический снимается сам через <?= (int)$S['ban_days'] ?: '∞' ?> дн.</p>
</div>
<div class="scroll">
<?php if (!$bans): ?><div class="empty">Бан-лист пуст.</div><?php else: ?>
<table>
<tr><th>IP или ClientID</th><th>География</th><th>Причина</th><th>Кто</th><th title="На каком сайте поставлен бан. Действует он на всех сайтах">Где</th><th>Заблокирован</th><th>До</th><th title="Сколько раз адресу отказано после блокировки">Попыток</th><th>Комментарий</th><th></th></tr>
<?php foreach ($bans as $b): ?>
<tr>
    <?php $bCid = strpos($b['ipk'], 'cid:') === 0 ? substr($b['ipk'], 4) : ''; // раунд 34: бан ClientID ?>
    <td class="nw"><?php if ($bCid !== ''): ?>ClientID <a class="ip" href="<?= h(p_url(['tab' => 'clicks', 'q' => $bCid, 'days' => '0'])) ?>"><?= h($bCid) ?></a><?php if ($b['ip'] !== ''): ?><div class="mut small">IP при блокировке: <?= h($b['ip']) ?></div><?php endif; ?>
        <?php else: ?><a class="ip" href="<?= h(p_url(['tab' => 'visits', 'q' => $b['ip'], 'days' => '0'])) ?>"><?= h($b['ip']) ?></a><?php endif; ?></td>
    <td><?= p_geo($geo, $b['ip']) ?></td>
    <td><?= h($b['reason']) ?></td>
    <td><?= $b['source'] === 'manual' ? '<span class="tag t-blue">вручную</span>' : '<span class="tag t-gray">авто</span>' ?></td>
    <td class="nw"><?= h($b['site']) ?></td>
    <td class="nw"><?= p_time((int)$b['created']) ?></td>
    <td class="nw"><?= $b['expires'] ? p_time((int)$b['expires']) : 'бессрочно' ?></td>
    <td class="nw"><?= (int)$b['blocked_hits'] ?><?php if ($b['last_blocked']): ?><div class="mut small"><?= p_time((int)$b['last_blocked']) ?></div><?php endif; ?></td>
    <td><?= h($b['note']) ?></td>
    <td><form method="post" class="act"><?= $hid ?><input type="hidden" name="ip" value="<?= h($bCid !== '' ? $bCid : $b['ip']) ?>"><button name="act" value="unban" class="btn b-unban">Разблокировать</button></form></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>
<br>
<div class="card">
    <h2>Белый список</h2>
    <p>Адреса, которые не блокируются и не считаются: ваш офис, сотрудники, подрядчики. Можно диапазон, например 203.0.113.0/24.</p>
    <form method="post" class="row"><?= $hid ?>
        <input type="text" name="ip" placeholder="IP-адрес или диапазон" required>
        <input type="text" name="note" placeholder="Чей это адрес">
        <button name="act" value="white_add" class="btn">Добавить</button>
    </form>
    <?php foreach ($white as $w): ?>
    <form method="post" class="row"><?= $hid ?><input type="hidden" name="ip" value="<?= h($w['ipk']) ?>">
        <b><?= h($w['ipk']) ?></b> <span class="mut"><?= h($w['note']) ?> · <?= p_time((int)$w['created']) ?></span>
        <button name="act" value="white_del" class="btn">Убрать</button>
    </form>
    <?php endforeach; ?>
</div>
<?php if ($gone): ?>
<div class="card">
    <h2>Недавно снятые блокировки</h2>
    <?php foreach ($gone as $b): ?><p><b><?= strpos($b['ipk'], 'cid:') === 0 ? 'ClientID ' . h(substr($b['ipk'], 4)) : h($b['ip']) ?></b> <span class="mut">- <?= h($b['reason']) ?> · заблокирован <?= p_time((int)$b['created']) ?> · снят <?= p_time((int)$b['removed']) ?> (<?= h($b['removed_by']) ?>)</span></p><?php endforeach; ?>
</div>
<?php endif; ?>

<?php
// ---------------------------------------------------------------- отчёт для Директа
elseif ($tab === 'report'):
    $st = $db->prepare("SELECT ip, COUNT(*) c, SUM(blocked) b, MIN(started) t1, MAX(started) t2, GROUP_CONCAT(DISTINCT utm_campaign) camps
        FROM visits WHERE $repWhere AND kind<>'crawler' AND verdict<>'white' GROUP BY ipk HAVING c>=2 ORDER BY c DESC LIMIT 50");
    $st->execute($repArgs);
    $top = $st->fetchAll();
    $geo = p_geo_map($db, array_column($top, 'ip'));
    $cntAll = $one("SELECT COUNT(*) FROM visits WHERE $repWhere", $repArgs);
    $cntSus = $one("SELECT COUNT(*) FROM visits WHERE $repWhere$repSus", $repArgs);
?>
<div class="card">
    <h2>Выгрузка кликов по рекламе</h2>
    <p>В отчёт попадают визиты с меткой клика Директа (yclid). По этой метке поддержка Директа находит клик у себя.</p>
    <form method="get" class="row">
        <input type="hidden" name="tab" value="report">
        <select name="site"><option value="">Все сайты</option><?php foreach ($sites as $s): ?><option<?= $s === $site ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select>
        с <input type="date" name="from" value="<?= h($repFrom) ?>"> по <input type="date" name="to" value="<?= h($repTo) ?>">
        <select name="scope"><option value="sus">Только подозрительные</option><option value="all"<?= $repScope === 'all' ? ' selected' : '' ?>>Все клики по рекламе</option></select>
        <button class="btn">Показать</button>
        <button class="btn b-main" name="export" value="1">Скачать CSV</button>
    </form>
    <p>За период: кликов по рекламе - <b><?= $cntAll ?></b>, из них подозрительных - <b><?= $cntSus ?></b>.</p>
</div>
<div class="card">
    <h2>Что делать с отчётом</h2>
    <ol>
        <li>Часть недействительных кликов Директ отсеивает сам и возвращает за них деньги автоматически - это видно в отчёте «Недействительный трафик» (Библиотека отчётов Директа).</li>
        <li>Если подозрительных кликов больше, напишите в поддержку Директа (чат или форма на странице помощи). Поддержка просит указать: номер объявления или кампании, период, номер счётчика Метрики и данные, которые вы анализировали - сюда и прикладывается этот CSV (время, IP и yclid каждого клика).</li>
        <li>Подтверждённые клики возвращаются на баланс аккаунта.</li>
    </ol>
    <p>Чтобы реклама не показывалась конкретным адресам: в Директе откройте страницу редактирования кампании → дополнительные настройки → запрет показов по IP-адресам. Яндекс предупреждает, что адреса бывают динамическими и общими для многих людей, поэтому добавлять стоит только те, с которых скликивание очевидно. Ниже - адреса с наибольшим числом кликов по рекламе за период (без белого списка).</p>
    <textarea readonly><?= h(implode("\n", array_slice(array_filter(array_column($top, 'ip'), function ($ip) {
        return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }), 0, 25))) ?></textarea>
</div>
<div class="scroll">
<?php if (!$top): ?><div class="empty">Повторных кликов по рекламе с одного IP за период нет.</div><?php else: ?>
<table>
<tr><th>IP</th><th>География</th><th>Кликов по рекламе</th><th>Из них отказано</th><th>Первый</th><th>Последний</th><th>Кампании</th></tr>
<?php foreach ($top as $r): ?>
<tr>
    <td class="nw"><a class="ip" href="<?= h(p_url(['tab' => 'visits', 'q' => $r['ip'], 'days' => '0', 'from' => null, 'to' => null, 'scope' => null])) ?>"><?= h($r['ip']) ?></a></td>
    <td><?= p_geo($geo, $r['ip']) ?></td>
    <td><span class="tag <?= $r['c'] > $norm ? 't-red' : ($r['c'] >= $warnFrom ? 't-yellow' : 't-green') ?>">×<?= (int)$r['c'] ?></span></td>
    <td><?= (int)$r['b'] ?></td>
    <td class="nw"><?= p_time((int)$r['t1']) ?></td>
    <td class="nw"><?= p_time((int)$r['t2']) ?></td>
    <td><?= h(str_replace(',', ', ', (string)$r['camps'])) ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>

<?php
// ---------------------------------------------------------------- настройки
else:
    $hid = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="ret" value="' . h(p_url()) . '">';
?>
<div class="card">
    <h2>Правила</h2>
    <p class="mut">Настройки общие для всех сайтов (<?= h(implode(', ', $sites ?: [(string)$c['site']])) ?>). Визиты считаются на каждом сайте отдельно, а бан и белый список действуют на всех сразу.</p>
    <form method="post"><?= $hid ?>
        <div class="row top"><label>Что считать</label>
            <div class="opts">
                <label><input type="checkbox" name="ip_rule" value="1"<?= !empty($S['ip_rule']) ? ' checked' : '' ?>> визиты с одного IP</label>
                <label><input type="checkbox" name="cid_rule" value="1"<?= !empty($S['cid_rule']) ? ' checked' : '' ?>> клики по рекламе и целевые действия (переходы на Т2, заявки) с одного ClientID Метрики - один браузер на любых IP (мобильный интернет меняет IP)</label>
            </div></div>
        <div class="row"><label>Норма визитов с одного IP и с одного ClientID</label><input class="num" type="text" name="norm" value="<?= (int)$S['norm'] ?>"> <span class="mut">следующий визит блокируется; для ClientID - и следующее целевое действие (переход на Т2, заявка)</span></div>
        <div class="row"><label>Помечать «подозрительный» начиная с визита №</label><input class="num" type="text" name="warn_from" value="<?= (int)$S['warn_from'] ?>"></div>
        <div class="row"><label>Окно подсчёта, часов</label><input class="num" type="text" name="window_h" value="<?= (int)$S['window_h'] ?>"></div>
        <div class="row"><label>Срок автоматического бана, дней</label><input class="num" type="text" name="ban_days" value="<?= (int)$S['ban_days'] ?>"> <span class="mut">0 - бессрочно</span></div>
        <div class="row"><label>Новый визит после паузы, минут</label><input class="num" type="text" name="session_min" value="<?= (int)$S['session_min'] ?>"> <span class="mut">перезагрузки и переходы по страницам - тот же визит</span></div>
        <div class="row"><label>Хранить журнал, дней</label><input class="num" type="text" name="retention_days" value="<?= (int)$S['retention_days'] ?>"></div>
        <div class="row top"><label>Режим</label>
            <div class="opts">
                <label><input type="radio" name="mode" value="enforce"<?= $S['mode'] === 'enforce' ? ' checked' : '' ?>> блокировать</label>
                <label><input type="radio" name="mode" value="monitor"<?= $S['mode'] !== 'enforce' ? ' checked' : '' ?>> только наблюдать: никто не блокируется, в журнале видно, кого бы заблокировали</label>
            </div></div>
        <div class="row"><label>Строка на странице «Доступ ограничен»</label><input type="text" name="contact" value="<?= h($S['contact']) ?>" placeholder="например: Ошибка? Напишите на почту …" style="width:420px"></div>
        <button name="act" value="settings" class="btn b-main">Сохранить</button>
    </form>
</div>
<div class="card">
    <h2>Что считается визитом</h2>
    <p>Визит - заход на сайт с одного IP. В норму идут: каждый новый клик по рекламе (новый yclid) и каждый заход после паузы из браузера, которого сайт ещё не видел.</p>
    <p>В норму не идут: обновление страницы, переходы между страницами сайта, повторное открытие того же рекламного клика и возвращение того же браузера без нового клика по рекламе (в журнале такой заход помечен «повторный заход»). За это Директ денег не списывает.</p>
    <p>ClientID Метрики - метка браузера (cookie Метрики): при смене IP она та же. В норму по ClientID идут клики по рекламе (разные yclid) и целевые действия (переходы на Т2, заявки) с этого браузера; сверх нормы блокируется ClientID - на любом IP. Посетитель без cookie Метрики (первый заход, блокировщик рекламы) считается только по IP.</p>
    <p>Поисковые и рекламные роботы (Яндекс, Google и др.) пропускаются всегда и в норму не входят. Программы без браузера (curl, python и т.п.) получают отказ на запрос, а автоматизированные браузеры блокируются по IP сразу.</p>
</div>
<div class="card">
    <h2>Пароль панели</h2>
    <form method="post"><?= $hid ?>
        <div class="row"><label>Текущий пароль</label><input type="password" name="old" required></div>
        <div class="row"><label>Новый пароль (не короче 8 символов)</label><input type="password" name="new" required></div>
        <div class="row"><label>Новый пароль ещё раз</label><input type="password" name="new2" required></div>
        <button name="act" value="password" class="btn">Изменить пароль</button>
    </form>
</div>
<?php endif; ?>
</div>
</body>
</html>
