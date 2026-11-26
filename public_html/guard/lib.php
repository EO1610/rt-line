<?php
/**
 * guard/lib.php - ядро защиты от скликивания (раунд 26: sim-t2.ru и vostok-tarif.ru).
 *
 * Что делает:
 *   - определяет IP посетителя на сервере и ведёт журнал визитов (SQLite вне public_html);
 *   - считает визиты с одного IP за окно (по умолчанию 24 ч), сверх нормы - автобан;
 *   - бан-лист со сроком, белый список, ручной бан/разбан из панели;
 *   - раунд 34: норма и по ClientID Метрики (клики по рекламе и переходы на Т2 одного браузера на любых IP);
 *   - не пускает небраузерные клиенты (curl, python) и автоматизированные браузеры;
 *   - поисковых и рекламных роботов пропускает всегда и визитами не считает.
 *
 * Совместимость: PHP 7.4 (веб-PHP на Beget = 7.4.33), SQLite 3.34+.
 * Подключается только из точек входа: define('GUARD', 1); require 'lib.php';
 */
if (!defined('GUARD')) { http_response_code(404); exit; }

const G_VERSION = '1.1';   // 1.1 - общий журнал для нескольких сайтов (раунд 27)
const G_SCHEMA  = 1;
const G_ASSET_V = '4';   // версия guard.js в адресе (nginx кэширует .js на неделю)

// ---------------------------------------------------------------- конфиг и база

function g_config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $file = __DIR__ . '/config.php';
    $user = is_file($file) ? (array)require $file : [];
    $host = isset($_SERVER['HTTP_HOST']) ? strtolower((string)preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST'])) : 'site';
    $c = $user + [
        'site'         => $host,
        'data_dir'     => dirname(__DIR__, 2) . '/guard_data',   // рядом с public_html, снаружи не доступен
        'metrika_id'   => 0,
        'ip_header'    => 'REMOTE_ADDR',
        'test_mode'    => false,
        'selftest_key' => '',
        'timezone'     => 'Europe/Moscow',
    ];
    date_default_timezone_set((string)$c['timezone']);
    return $c;
}

function g_data_dir(): string {
    $dir = rtrim((string)g_config()['data_dir'], '/');
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('guard: не удалось создать каталог данных ' . $dir);
    }
    return $dir;
}

function g_db(): PDO {
    static $db = null;
    if ($db !== null) return $db;
    $pdo = new PDO('sqlite:' . g_data_dir() . '/guard.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 3,
    ]);
    $pdo->exec('PRAGMA busy_timeout=3000');
    $pdo->exec('PRAGMA synchronous=NORMAL');
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < G_SCHEMA) g_migrate($pdo);
    return $db = $pdo;
}

function g_migrate(PDO $db): void {
    $db->exec('PRAGMA journal_mode=WAL');
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 1) {
            $db->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL)");
            // Визит = заход с IP. Новый визит: пауза больше session_min, новый yclid (новый клик по рекламе)
            // или другой браузер за тем же IP. Перезагрузки и хождение по страницам - тот же визит.
            // counted=0 - тот же браузер вернулся после паузы без нового клика по рекламе: в журнале есть, в норму не идёт.
            $db->exec("CREATE TABLE IF NOT EXISTS visits(
                id INTEGER PRIMARY KEY,
                site TEXT NOT NULL, ipk TEXT NOT NULL, ip TEXT NOT NULL,
                started INTEGER NOT NULL, last_seen INTEGER NOT NULL, hits INTEGER NOT NULL DEFAULT 1,
                landing TEXT NOT NULL DEFAULT '', last_page TEXT NOT NULL DEFAULT '', referrer TEXT NOT NULL DEFAULT '',
                ua TEXT NOT NULL DEFAULT '',
                yclid TEXT NOT NULL DEFAULT '', utm_source TEXT NOT NULL DEFAULT '', utm_medium TEXT NOT NULL DEFAULT '',
                utm_campaign TEXT NOT NULL DEFAULT '', utm_content TEXT NOT NULL DEFAULT '', utm_term TEXT NOT NULL DEFAULT '',
                vid TEXT NOT NULL DEFAULT '', cid TEXT NOT NULL DEFAULT '',
                js INTEGER NOT NULL DEFAULT 0, wd INTEGER NOT NULL DEFAULT 0, scr TEXT NOT NULL DEFAULT '',   -- js: 0 скрипты не выполнялись, 1 страница начала открываться, 2 разобрана целиком
                n INTEGER NOT NULL DEFAULT 1, counted INTEGER NOT NULL DEFAULT 1,
                kind TEXT NOT NULL DEFAULT 'human', bot TEXT NOT NULL DEFAULT '',
                blocked INTEGER NOT NULL DEFAULT 0, verdict TEXT NOT NULL DEFAULT 'ok', reason TEXT NOT NULL DEFAULT '',
                clicks INTEGER NOT NULL DEFAULT 0)");
            $db->exec("CREATE INDEX IF NOT EXISTS visits_ip ON visits(site, ipk, started)");
            $db->exec("CREATE INDEX IF NOT EXISTS visits_started ON visits(started)");
            $db->exec("CREATE INDEX IF NOT EXISTS visits_seen ON visits(ipk, last_seen)");
            // Переход на сайт Т2 (клик по партнёрской ссылке)
            $db->exec("CREATE TABLE IF NOT EXISTS clicks(
                id INTEGER PRIMARY KEY,
                ts INTEGER NOT NULL, site TEXT NOT NULL, ipk TEXT NOT NULL, ip TEXT NOT NULL,
                visit_id INTEGER, vid TEXT NOT NULL DEFAULT '', cid TEXT NOT NULL DEFAULT '',
                tariff TEXT NOT NULL DEFAULT '', target TEXT NOT NULL DEFAULT '', page TEXT NOT NULL DEFAULT '',
                referrer TEXT NOT NULL DEFAULT '',
                yclid TEXT NOT NULL DEFAULT '', utm_source TEXT NOT NULL DEFAULT '', utm_medium TEXT NOT NULL DEFAULT '',
                utm_campaign TEXT NOT NULL DEFAULT '', utm_content TEXT NOT NULL DEFAULT '', utm_term TEXT NOT NULL DEFAULT '',
                ua TEXT NOT NULL DEFAULT '', n INTEGER NOT NULL DEFAULT 0,
                allowed INTEGER NOT NULL DEFAULT 1, verdict TEXT NOT NULL DEFAULT 'ok', reason TEXT NOT NULL DEFAULT '')");
            $db->exec("CREATE INDEX IF NOT EXISTS clicks_ts ON clicks(ts)");
            $db->exec("CREATE INDEX IF NOT EXISTS clicks_ip ON clicks(ipk, ts)");
            // Бан-лист. Снятый бан не удаляем (active=0) - остаётся история.
            $db->exec("CREATE TABLE IF NOT EXISTS bans(
                id INTEGER PRIMARY KEY,
                ipk TEXT NOT NULL, ip TEXT NOT NULL,
                created INTEGER NOT NULL, expires INTEGER NOT NULL DEFAULT 0,
                reason TEXT NOT NULL DEFAULT '', source TEXT NOT NULL DEFAULT 'auto', site TEXT NOT NULL DEFAULT '',
                note TEXT NOT NULL DEFAULT '',
                active INTEGER NOT NULL DEFAULT 1, removed INTEGER NOT NULL DEFAULT 0, removed_by TEXT NOT NULL DEFAULT '',
                blocked_hits INTEGER NOT NULL DEFAULT 0, last_blocked INTEGER NOT NULL DEFAULT 0)");
            $db->exec("CREATE INDEX IF NOT EXISTS bans_ipk ON bans(ipk, active)");
            $db->exec("CREATE TABLE IF NOT EXISTS whitelist(ipk TEXT PRIMARY KEY, note TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL)");
            // Разбан «прощает» историю: визиты до этой отметки в норму не считаются
            $db->exec("CREATE TABLE IF NOT EXISTS pardons(ipk TEXT PRIMARY KEY, ts INTEGER NOT NULL)");
            $db->exec("CREATE TABLE IF NOT EXISTS ipinfo(
                ip TEXT PRIMARY KEY, country TEXT NOT NULL DEFAULT '', region TEXT NOT NULL DEFAULT '', city TEXT NOT NULL DEFAULT '',
                isp TEXT NOT NULL DEFAULT '', mobile INTEGER NOT NULL DEFAULT 0, proxy INTEGER NOT NULL DEFAULT 0,
                hosting INTEGER NOT NULL DEFAULT 0, ok INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL)");
            $db->exec("CREATE TABLE IF NOT EXISTS logins(id INTEGER PRIMARY KEY, ip TEXT NOT NULL, ts INTEGER NOT NULL, ok INTEGER NOT NULL)");
        }
        $db->prepare("INSERT OR IGNORE INTO settings(k, v) VALUES('secret', ?)")->execute([bin2hex(random_bytes(32))]);
        $db->exec('PRAGMA user_version=' . G_SCHEMA);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function g_defaults(): array {
    return [
        'norm'           => '5',        // столько визитов с одного IP за окно - норма, следующий блокируется
        'warn_from'      => '3',        // с какого визита помечать «подозрительный»
        'window_h'       => '24',       // окно подсчёта, часов
        'ban_days'       => '30',       // срок автобана, дней (0 - бессрочно)
        'session_min'    => '30',       // пауза, после которой заход считается новым визитом
        'mode'           => 'enforce',  // enforce - блокировать, monitor - только отмечать
        'contact'        => '',         // строка на странице 403 (куда писать, если заблокировали по ошибке)
        'retention_days' => '120',
        // Раунд 34: какие нормы считать (бан-лист действует всегда): по IP - визиты с одного адреса; по ClientID Метрики -
        // клики по рекламе (разные yclid) и переходы на Т2 одного браузера на любых IP (мобильный интернет меняет IP)
        'ip_rule'        => '1',
        'cid_rule'       => '1',
    ];
}

function g_settings(bool $refresh = false): array {
    static $s = null;
    if ($s !== null && !$refresh) return $s;
    $s = g_defaults();
    foreach (g_db()->query('SELECT k, v FROM settings') as $r) $s[$r['k']] = $r['v'];
    return $s;
}

function g_set(string $k, string $v): void {
    g_db()->prepare('INSERT INTO settings(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
    g_settings(true);
}

function g_log_error(string $msg): void {
    try {
        $f = g_data_dir() . '/error.log';
        if (is_file($f) && filesize($f) > 1048576) @rename($f, $f . '.1');
        @file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // журнал ошибок не должен ничего ломать
    }
}

// ---------------------------------------------------------------- посетитель

function g_clean($s, int $max): string {
    if (!is_string($s) || $s === '') return '';
    $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');           // битые байты -> '?'
    $s = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s);
    return mb_substr(trim($s), 0, $max, 'UTF-8');
}

function g_client_ip(): string {
    $c = g_config();
    if (!empty($c['test_mode']) && isset($_SERVER['HTTP_X_GUARD_TEST_IP'])) {
        // только на стенде: подмена IP, чтобы проверять сценарии «много визитов с одного адреса»
        $t = (string)$_SERVER['HTTP_X_GUARD_TEST_IP'];
        if (filter_var($t, FILTER_VALIDATE_IP)) return $t;
    }
    $raw = isset($_SERVER[$c['ip_header']]) ? trim((string)$_SERVER[$c['ip_header']]) : '';
    if (!filter_var($raw, FILTER_VALIDATE_IP)) $raw = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
    if (!filter_var($raw, FILTER_VALIDATE_IP)) return '0.0.0.0';
    if (stripos($raw, '::ffff:') === 0 && filter_var(substr($raw, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $raw = substr($raw, 7);
    return $raw;
}

/** Ключ для счётчиков и бан-листа: IPv4 как есть, IPv6 - подсеть /64 (адреса внутри неё у абонента меняются). */
function g_ip_key(string $ip): string {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return $ip;
}

function g_ip_in_cidr(string $ip, string $cidr): bool {
    if (strpos($cidr, '/') === false) return $ip === $cidr;
    list($net, $bits) = explode('/', $cidr, 2);
    $a = @inet_pton($ip);
    $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b) || !ctype_digit($bits)) return false;
    $bits = (int)$bits;
    if ($bits > strlen($a) * 8) return false;
    $bytes = intdiv($bits, 8);
    $rem   = $bits % 8;
    if ($bytes && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rem) {
        $mask = chr((0xFF << (8 - $rem)) & 0xFF);
        if ((($a[$bytes] ^ $b[$bytes]) & $mask) !== "\0") return false;
    }
    return true;
}

/**
 * Кто пришёл, по User-Agent:
 *   crawler - поисковые/рекламные роботы, превью ссылок, мониторинг: пропускаем всегда, визитом не считаем;
 *   auto    - автоматизированный браузер (HeadlessChrome и т.п.): 403 и бан IP;
 *   tool    - не браузер (curl, python, пустой UA): 403 на этот запрос, IP не баним;
 *   human   - обычный браузер.
 */
function g_ua_class(string $ua): array {
    $ua = trim($ua);
    if (strlen($ua) < 12) return ['kind' => 'tool', 'name' => $ua === '' ? 'пустой User-Agent' : $ua];
    static $good = '~(yandex\.com/bots|YaDirectFetcher|Googlebot|Google-InspectionTool|AdsBot-Google|Mediapartners-Google|Storebot-Google|GoogleOther|Google-Site-Verification|Chrome-Lighthouse|Google Page Speed|bingbot|BingPreview|msnbot|Mail\.RU_Bot|StackRambler|DuckDuckBot|Applebot|PetalBot|Baiduspider|SeznamBot|TelegramBot|^WhatsApp/|vkShare|facebookexternalhit|Facebot|Twitterbot|LinkedInBot|Slackbot|Discordbot|SkypeUriPreview|OdklBot|Pinterestbot|UptimeRobot|Pingdom|StatusCake|Site24x7|HostTracker|ping-admin)~i';
    if (preg_match($good, $ua, $m)) return ['kind' => 'crawler', 'name' => $m[1]];
    if (preg_match('~(HeadlessChrome|PhantomJS|SlimerJS|CasperJS|Nightmare|Puppeteer|Playwright|Selenium|WebDriver)~i', $ua, $m)) {
        return ['kind' => 'auto', 'name' => $m[1]];
    }
    if (preg_match('~^(curl|wget|python|aiohttp|httpx|go-http-client|java|okhttp|libwww|lwp|scrapy|httrack|php|guzzle|node|axios|undici|got |apache-httpclient|ruby|faraday|postman|insomnia|winhttp|dalvik|httpie|restsharp|dart)~i', $ua, $m)) {
        return ['kind' => 'tool', 'name' => $m[1]];
    }
    // прочие роботы, которые честно представились (SEO-краулеры и т.п.)
    if (preg_match('~(bot[/;)]|bot$|crawler|spider|\+https?://)~i', $ua)) return ['kind' => 'crawler', 'name' => 'робот'];
    return ['kind' => 'human', 'name' => ''];
}

function g_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') return true;
    return isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443;
}

/** Всё, что знаем о текущем запросе. */
function g_ctx(): array {
    $c  = g_config();
    $ip = g_client_ip();
    $vidIn = isset($_COOKIE['gvid']) && is_string($_COOKIE['gvid']) && preg_match('/^[a-f0-9]{16}$/', $_COOKIE['gvid']) ? $_COOKIE['gvid'] : '';
    $cid   = isset($_COOKIE['_ym_uid']) && is_string($_COOKIE['_ym_uid']) && preg_match('/^\d{5,30}$/', $_COOKIE['_ym_uid']) ? $_COOKIE['_ym_uid'] : '';
    $yclid = isset($_GET['yclid']) && is_string($_GET['yclid']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $_GET['yclid']) ? $_GET['yclid'] : '';
    $uri   = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
    return [
        'site' => (string)$c['site'], 'now' => time(),
        'ip' => $ip, 'ipk' => g_ip_key($ip),
        'ua' => g_clean(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '', 400),
        'vid_in' => $vidIn, 'vid' => $vidIn !== '' ? $vidIn : bin2hex(random_bytes(8)), 'cid' => $cid,
        'page' => g_clean($uri, 500),
        'referrer' => g_clean(isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '', 300),
        'yclid' => $yclid,
        'utm_source'   => g_clean(isset($_GET['utm_source']) ? $_GET['utm_source'] : '', 200),
        'utm_medium'   => g_clean(isset($_GET['utm_medium']) ? $_GET['utm_medium'] : '', 200),
        'utm_campaign' => g_clean(isset($_GET['utm_campaign']) ? $_GET['utm_campaign'] : '', 200),
        'utm_content'  => g_clean(isset($_GET['utm_content']) ? $_GET['utm_content'] : '', 200),
        'utm_term'     => g_clean(isset($_GET['utm_term']) ? $_GET['utm_term'] : '', 200),
    ];
}

function g_set_vid_cookie(array $x): void {
    if ($x['vid_in'] !== '' || headers_sent()) return;
    setcookie('gvid', $x['vid'], [
        'expires' => $x['now'] + 31536000, 'path' => '/', 'secure' => g_is_https(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/** Настоящий поисковый робот: обратная запись DNS в домене поисковика и она же резолвится обратно в этот IP. */
function g_crawler_verified(string $ip): bool {
    $host = @gethostbyaddr($ip);
    if (!is_string($host) || $host === $ip) return false;
    if (!preg_match('~\.(yandex\.(ru|net|com)|googlebot\.com|google\.com|search\.msn\.com|mail\.ru|apple\.com)$~i', $host)) return false;
    $back = @gethostbynamel($host);
    return is_array($back) && in_array($ip, $back, true);
}

// ---------------------------------------------------------------- бан-лист

function g_is_white(PDO $db, string $ip, string $ipk): bool {
    $st = $db->prepare('SELECT 1 FROM whitelist WHERE ipk IN (?, ?) LIMIT 1');
    $st->execute([$ipk, $ip]);
    if ($st->fetchColumn()) return true;
    foreach ($db->query("SELECT ipk FROM whitelist WHERE ipk LIKE '%/%'") as $r) {   // диапазоны вида 1.2.3.0/24
        if (g_ip_in_cidr($ip, $r['ipk'])) return true;
    }
    return false;
}

function g_active_ban(PDO $db, string $ipk, int $now): ?array {
    $st = $db->prepare('SELECT * FROM bans WHERE ipk=? AND active=1 AND (expires=0 OR expires>?) ORDER BY id DESC LIMIT 1');
    $st->execute([$ipk, $now]);
    $r = $st->fetch();
    return $r ?: null;
}

/** $days: null - срок автобана из настроек, 0 - бессрочно. */
function g_ban(PDO $db, string $ipk, string $ip, string $reason, string $source, string $site, string $note = '', ?int $days = null): array {
    $now = time();
    $ban = g_active_ban($db, $ipk, $now);
    if ($ban) return $ban;
    if ($days === null) $days = max(0, (int)g_settings()['ban_days']);
    $db->prepare('INSERT INTO bans(ipk, ip, created, expires, reason, source, site, note) VALUES(?,?,?,?,?,?,?,?)')
       ->execute([$ipk, $ip, $now, $days > 0 ? $now + $days * 86400 : 0, $reason, $source, $site, $note]);
    return g_active_ban($db, $ipk, $now) ?: [];
}

function g_unban(PDO $db, string $ipk, string $by): int {
    $now = time();
    $st = $db->prepare('UPDATE bans SET active=0, removed=?, removed_by=? WHERE ipk=? AND active=1');
    $st->execute([$now, $by, $ipk]);
    $db->prepare('INSERT INTO pardons(ipk, ts) VALUES(?, ?) ON CONFLICT(ipk) DO UPDATE SET ts=excluded.ts')->execute([$ipk, $now]);
    return $st->rowCount();
}

function g_ban_hit(PDO $db, array $ban, int $now): void {
    $db->prepare('UPDATE bans SET blocked_hits=blocked_hits+1, last_blocked=? WHERE id=?')->execute([$now, $ban['id']]);
}

// ---------------------------------------------------------------- ClientID Метрики (раунд 34)

/** Ключ ClientID Метрики (cookie _ym_uid) в бан-листе и разбанах - в том же столбце ipk, что и IP. */
function g_cid_key(string $cid): string {
    return $cid !== '' ? 'cid:' . $cid : '';
}

function g_cid_ban(PDO $db, string $cid, int $now): ?array {
    return $cid !== '' ? g_active_ban($db, g_cid_key($cid), $now) : null;
}

/**
 * Сколько за окно подсчёта было с этого ClientID на сайте: 'ads' - кликов по рекламе (разных yclid; перезагрузки и повторное
 * открытие того же клика - один), 'clicks' - переходов на Т2. Разбан ClientID «прощает» всё, что было до него (как у IP).
 */
function g_cid_count(PDO $db, array $S, array $x, string $cid, string $what): int {
    $from = $x['now'] - max(1, (int)$S['window_h']) * 3600;
    $p = $db->prepare('SELECT ts FROM pardons WHERE ipk=?');
    $p->execute([g_cid_key($cid)]);
    $from = max($from, (int)$p->fetchColumn());
    $st = $what === 'clicks'
        ? $db->prepare('SELECT COUNT(*) FROM clicks WHERE site=? AND cid=? AND ts>?')
        : $db->prepare("SELECT COUNT(DISTINCT yclid) FROM visits WHERE site=? AND cid=? AND yclid<>'' AND kind='human' AND started>?");
    $st->execute([$x['site'], $cid, $from]);
    return (int)$st->fetchColumn();
}

// ---------------------------------------------------------------- визиты

/**
 * Находит текущий визит посетителя или заводит новый.
 *
 * Тот же визит: запрос в пределах паузы session_min (перезагрузка, другая страница сайта) либо тот же
 * клик по рекламе, открытый заново (тот же yclid: вкладку вернули через час, браузер перезапустили).
 * Новый визит, который идёт в норму: новый yclid либо заход без cookie посетителя (другой браузер, бот).
 * Новый визит, который в норму НЕ идёт (counted=0): тот же браузер вернулся после паузы без нового клика
 * по рекламе - деньги в Директе за это не списываются, а постоянных посетителей банить незачем.
 *
 * Возвращает ['id', 'n' (номер визита с этого IP за окно), 'new', 'counted', 'verdict'].
 */
function g_touch_visit(PDO $db, array $S, array $x, string $kind, int $blocked, string $verdict, string $reason = '', string $bot = ''): array {
    $now = $x['now'];
    $gap = max(1, (int)$S['session_min']) * 60;
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare('SELECT id, n, yclid, vid, verdict FROM visits WHERE site=? AND ipk=? AND last_seen>=? AND blocked=? AND kind=? ORDER BY id DESC LIMIT 5');
        $st->execute([$x['site'], $x['ipk'], $now - $gap, $blocked, $kind]);
        $hit = null;
        foreach ($st->fetchAll() as $r) {
            if ($x['yclid'] !== '' && $r['yclid'] !== $x['yclid']) continue;                         // новый клик по рекламе
            if ($x['vid_in'] !== '' && $r['vid'] !== '' && $r['vid'] !== $x['vid_in']) continue;      // другой браузер за тем же IP
            $hit = $r;
            break;
        }
        // начало окна подсчёта; разбан «прощает» всё, что было до него
        $from = $now - max(1, (int)$S['window_h']) * 3600;
        $p = $db->prepare('SELECT ts FROM pardons WHERE ipk=?');
        $p->execute([$x['ipk']]);
        $from = max($from, (int)$p->fetchColumn());
        if (!$hit && $x['yclid'] !== '') {
            $st = $db->prepare('SELECT id, n, verdict FROM visits WHERE site=? AND ipk=? AND yclid=? AND blocked=? AND kind=? AND started>? ORDER BY id DESC LIMIT 1');
            $st->execute([$x['site'], $x['ipk'], $x['yclid'], $blocked, $kind, $from]);
            $hit = $st->fetch() ?: null;
        }
        if ($hit) {
            $db->prepare("UPDATE visits SET hits=hits+1, last_seen=?, last_page=?, cid=CASE WHEN ?<>'' THEN ? ELSE cid END WHERE id=?")
               ->execute([$now, $x['page'], $x['cid'], $x['cid'], $hit['id']]);
            $db->exec('COMMIT');
            return ['id' => (int)$hit['id'], 'n' => (int)$hit['n'], 'new' => false, 'counted' => 0, 'verdict' => (string)$hit['verdict']];
        }
        $n = 1;
        $counted = 1;
        if ($kind === 'human') {
            if ($x['yclid'] === '' && $x['vid_in'] !== '') {
                $st = $db->prepare("SELECT 1 FROM visits WHERE site=? AND ipk=? AND vid=? AND kind='human' AND started>? LIMIT 1");
                $st->execute([$x['site'], $x['ipk'], $x['vid_in'], $from]);
                if ($st->fetchColumn()) $counted = 0;
            }
            $cnt = $db->prepare("SELECT COUNT(*) FROM visits WHERE site=? AND ipk=? AND kind='human' AND counted=1 AND started>?");
            $cnt->execute([$x['site'], $x['ipk'], $from]);
            $n = max(1, (int)$cnt->fetchColumn() + $counted);
            if ($verdict === 'ok' && $n >= max(2, (int)$S['warn_from'])) {
                $verdict = 'warn';
                $reason  = $n . '-й визит с IP за ' . (int)$S['window_h'] . ' ч';
            }
        }
        $db->prepare('INSERT INTO visits(site, ipk, ip, started, last_seen, landing, last_page, referrer, ua, yclid,
                utm_source, utm_medium, utm_campaign, utm_content, utm_term, vid, cid, n, counted, kind, bot, blocked, verdict, reason)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([$x['site'], $x['ipk'], $x['ip'], $now, $now, $x['page'], $x['page'], $x['referrer'], $x['ua'], $x['yclid'],
                $x['utm_source'], $x['utm_medium'], $x['utm_campaign'], $x['utm_content'], $x['utm_term'],
                $kind === 'crawler' ? '' : $x['vid'], $x['cid'], $n, $counted, $kind, $bot, $blocked, $verdict, $reason]);
        $id = (int)$db->lastInsertId();
        $db->exec('COMMIT');
        return ['id' => $id, 'n' => $n, 'new' => true, 'counted' => $counted, 'verdict' => $verdict];
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function g_token(int $visitId): string {
    return $visitId . '-' . substr(hash_hmac('sha256', 'v' . $visitId, (string)g_settings()['secret']), 0, 16);
}

function g_token_visit($k): int {
    if (!is_string($k) || !preg_match('/^(\d{1,12})-([a-f0-9]{16})$/', $k, $m)) return 0;
    return hash_equals(g_token((int)$m[1]), $k) ? (int)$m[1] : 0;
}

// ---------------------------------------------------------------- вход на сайт

/**
 * Решение по запросу страницы. Заблокированному сразу отдаёт 403 и завершает скрипт.
 * Иначе возвращает ['inject' => HTML-вставка перед </head> ('' - ничего не вставлять), 'crawler' => bool].
 */
function g_gate(): array {
    $c  = g_config();
    $db = g_db();
    $S  = g_settings();
    $x  = g_ctx();
    $enforce = $S['mode'] === 'enforce';
    if (mt_rand(1, 500) === 1) g_purge($db, $S);

    $cls   = g_ua_class($x['ua']);
    $white = g_is_white($db, $x['ip'], $x['ipk']);
    $ban   = $white ? null : (g_active_ban($db, $x['ipk'], $x['now']) ?: g_cid_ban($db, $x['cid'], $x['now']));   // раунд 34: и бан ClientID
    // Роботов пропускаем всегда. Исключение - «робот» с забаненного адреса: настоящий поисковик
    // подтверждается обратным DNS, поддельный User-Agent бан не обходит.
    if ($cls['kind'] === 'crawler' && (!$ban || g_crawler_verified($x['ip']))) {
        g_touch_visit($db, $S, $x, 'crawler', 0, 'bot', '', $cls['name']);
        return ['inject' => '', 'crawler' => true];
    }
    if (!$white && !$ban && $cls['kind'] === 'auto') {
        $ban = g_ban($db, $x['ipk'], $x['ip'], 'Автоматизированный браузер (' . $cls['name'] . ')', 'auto', $x['site']);
    }
    if ($ban) {
        $v = g_touch_visit($db, $S, $x, 'human', $enforce ? 1 : 0, 'ban', (string)$ban['reason']);
        if ($enforce) {
            g_ban_hit($db, $ban, $x['now']);
            g_deny('site', $v['id']);
        }
        g_set_vid_cookie($x);
        return ['inject' => g_snippet($c, $x, $v, 'ban'), 'crawler' => false];
    }
    if (!$white && $cls['kind'] === 'tool') {
        $v = g_touch_visit($db, $S, $x, 'tool', $enforce ? 1 : 0, 'tool', 'Не браузер (' . $cls['name'] . ')');
        if ($enforce) g_deny('site', $v['id']);
        return ['inject' => '', 'crawler' => false];
    }

    $v = g_touch_visit($db, $S, $x, 'human', 0, $white ? 'white' : 'ok');
    $norm = max(1, (int)$S['norm']);
    if (!$white && !empty($S['ip_rule']) && $v['new'] && $v['counted'] && $v['n'] > $norm) {
        // визит сверх нормы - бан
        $reason = $v['n'] . '-й визит с IP за ' . (int)$S['window_h'] . ' ч (норма ' . $norm . ')';
        $ban = g_ban($db, $x['ipk'], $x['ip'], $reason, 'auto', $x['site']);
        $db->prepare("UPDATE visits SET verdict='ban', reason=?, blocked=? WHERE id=?")->execute([$reason, $enforce ? 1 : 0, $v['id']]);
        if ($enforce) {
            g_ban_hit($db, $ban, $x['now']);
            g_deny('site', $v['id']);
        }
        $v['verdict'] = 'ban';
    }
    // Раунд 34: клик по рекламе сверх нормы с этого ClientID (браузера) за окно, на любых IP - бан ClientID
    if (!$white && !empty($S['cid_rule']) && $v['new'] && $v['verdict'] !== 'ban' && $x['yclid'] !== '' && $x['cid'] !== '') {
        $cn = g_cid_count($db, $S, $x, $x['cid'], 'ads');
        if ($cn > $norm) {
            $reason = $cn . '-й клик по рекламе с ClientID за ' . (int)$S['window_h'] . ' ч (норма ' . $norm . ')';
            $ban = g_ban($db, g_cid_key($x['cid']), $x['ip'], $reason, 'auto', $x['site']);
            $db->prepare("UPDATE visits SET verdict='ban', reason=?, blocked=? WHERE id=?")->execute([$reason, $enforce ? 1 : 0, $v['id']]);
            if ($enforce) {
                g_ban_hit($db, $ban, $x['now']);
                g_deny('site', $v['id']);
            }
            $v['verdict'] = 'ban';
        }
    }
    g_set_vid_cookie($x);
    return ['inject' => g_snippet($c, $x, $v, $v['verdict']), 'crawler' => false];
}

/**
 * Вставка в страницу (gate.php ставит её сразу после <head>): данные визита, ранний сигнал и guard.js.
 * Ранний сигнал (стадия 1) уходит, как только браузер получил начало страницы, и не ждёт внешние стили:
 * на странице клиента Font Awesome грузится с cdnjs до всех скриптов, и если он не открылся или посетитель
 * ушёл через секунду, guard.js так и не выполнится - такой визит не должен выглядеть как бот без JS.
 */
function g_snippet(array $c, array $x, array $v, string $verdict): string {
    $data = ['k' => g_token((int)$v['id']), 'ip' => $x['ip'], 'n' => (int)$v['n'], 'v' => $verdict, 'm' => (int)$c['metrika_id']];
    $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $early = '(function(g){try{var x=new XMLHttpRequest();x.open("POST","/guard/v.php",true);'
           . 'x.setRequestHeader("Content-Type","text/plain;charset=UTF-8");'
           . 'x.onload=function(){try{if(x.status===200&&JSON.parse(x.responseText).b){g.b=1;if(g.f)g.f()}}catch(e){}};'
           . 'x.send(JSON.stringify({k:g.k,s:1,wd:navigator.webdriver?1:0,scr:(screen.width||0)+"x"+(screen.height||0)}))}catch(e){}})(window.__guard);';
    return '<script>window.__guard=' . $json . ';' . $early . '</script><script src="/guard/guard.js?v=' . G_ASSET_V . '" defer></script>';
}

/** Страница «Доступ ограничен» с кодом 403. $what: site - вход на сайт, go - переход на Т2. */
function g_deny(string $what, int $code): void {
    $contact = '';
    try { $contact = (string)g_settings()['contact']; } catch (Throwable $e) {}
    http_response_code(403);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $text = $what === 'go'
        ? 'Переход на сайт оператора недоступен: с вашего адреса зафиксирована подозрительная активность.'
        : 'С вашего адреса зафиксирована подозрительная активность, поэтому доступ к сайту временно закрыт.';
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><meta name="robots" content="noindex,nofollow">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Доступ ограничен</title>'
       . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#111;color:#eee;'
       . 'font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}main{max-width:460px;padding:32px 24px;text-align:center}'
       . '.c{font-size:72px;font-weight:800;line-height:1;color:#a7fc00}h1{font-size:24px;margin:16px 0 12px}p{margin:0 0 12px;color:#bbb}'
       . '.m{font-size:13px;color:#777}</style></head><body><main><div class="c">403</div><h1>Доступ ограничен</h1><p>' . $h($text) . '</p>'
       . ($contact !== '' ? '<p>' . $h($contact) . '</p>' : '')
       . '<p class="m">Код обращения: G-' . (int)$code . '</p></main></body></html>';
    exit;
}

// ---------------------------------------------------------------- переход на Т2

function g_tariff_by_url(string $u): string {
    $path = strtolower((string)parse_url($u, PHP_URL_PATH));
    $map = [
        '/tariff/partner-m' => 'Партнер М', '/promo/partner-promo' => 'Партнер М', '/tariff/premium' => 'Premium',
        '/tariff/my-conversation' => 'Мой разговор', '/short-order/idealer' => 'Заказ SIM (общая ссылка)', '/tariffs' => 'Каталог тарифов',
    ];
    $path = rtrim($path, '/');
    return isset($map[$path]) ? $map[$path] : ($path !== '' ? $path : 'Т2');
}

/** Записывает переход и решает, пускать ли. Заблокированному отдаёт 403 и завершает скрипт. */
function g_transition(string $target): void {
    $db = g_db();
    $S  = g_settings();
    $x  = g_ctx();
    $enforce = $S['mode'] === 'enforce';
    $cls   = g_ua_class($x['ua']);
    $white = g_is_white($db, $x['ip'], $x['ipk']);
    $ban   = $white ? null : g_active_ban($db, $x['ipk'], $x['now']);
    if ($cls['kind'] === 'crawler') {
        if ($ban && $enforce && !g_crawler_verified($x['ip'])) g_deny('go', 0);
        return;   // роботов в переходы не пишем
    }
    if (!$white && !$ban && $cls['kind'] === 'auto') {
        $ban = g_ban($db, $x['ipk'], $x['ip'], 'Автоматизированный браузер (' . $cls['name'] . ')', 'auto', $x['site']);
    }

    // Визит, из которого пришёл переход: по подписанной метке со страницы (подделать её нельзя,
    // поэтому верим ей и при смене IP - мобильная сеть, Wi-Fi), иначе последний визит с этого IP.
    $visit = null;
    $vid = g_token_visit(isset($_GET['k']) ? $_GET['k'] : '');
    if ($vid) {
        $st = $db->prepare('SELECT * FROM visits WHERE id=?');
        $st->execute([$vid]);
        $visit = $st->fetch() ?: null;
        // страницу открыли с адреса, который с тех пор забанен, а переходят уже с другого - тоже не пускаем
        if ($visit && !$white && !$ban && $visit['ipk'] !== $x['ipk']) $ban = g_active_ban($db, (string)$visit['ipk'], $x['now']);
    }
    if (!$visit) {
        $st = $db->prepare("SELECT * FROM visits WHERE site=? AND ipk=? AND kind='human' AND last_seen>=? ORDER BY id DESC LIMIT 1");
        $st->execute([$x['site'], $x['ipk'], $x['now'] - max(1, (int)$S['session_min']) * 60]);
        $visit = $st->fetch() ?: null;
    }
    // Раунд 34: ClientID - из cookie Метрики, иначе из визита; его бан - как бан IP; переход сверх нормы с этого ClientID
    // за окно (на любых IP) - бан ClientID, и этот переход уже не пускаем
    $cid = $x['cid'] !== '' ? $x['cid'] : ($visit ? (string)$visit['cid'] : '');
    if (!$white && !$ban) $ban = g_cid_ban($db, $cid, $x['now']);
    if (!$white && !$ban && $cid !== '' && !empty($S['cid_rule']) && $cls['kind'] === 'human') {
        $cn = g_cid_count($db, $S, $x, $cid, 'clicks') + 1;
        $norm = max(1, (int)$S['norm']);
        if ($cn > $norm) {
            $ban = g_ban($db, g_cid_key($cid), $x['ip'], $cn . '-й переход на Т2 с ClientID за ' . (int)$S['window_h'] . ' ч (норма ' . $norm . ')', 'auto', $x['site']);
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

    $tariff = g_clean(isset($_GET['t']) ? $_GET['t'] : '', 80);
    if ($tariff === '') $tariff = g_tariff_by_url($target);
    $src = $visit ?: ['id' => null, 'n' => 0, 'yclid' => '', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'utm_content' => '', 'utm_term' => '', 'referrer' => '', 'vid' => ''];
    $db->prepare('INSERT INTO clicks(ts, site, ipk, ip, visit_id, vid, cid, tariff, target, page, referrer, yclid,
            utm_source, utm_medium, utm_campaign, utm_content, utm_term, ua, n, allowed, verdict, reason)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
       ->execute([$x['now'], $x['site'], $x['ipk'], $x['ip'], $src['id'], $src['vid'] !== '' ? $src['vid'] : $x['vid_in'], $cid,
            $tariff, g_clean($target, 1000), $x['referrer'] !== '' ? $x['referrer'] : (isset($src['last_page']) ? $src['last_page'] : ''), $src['referrer'], $src['yclid'],
            $src['utm_source'], $src['utm_medium'], $src['utm_campaign'], $src['utm_content'], $src['utm_term'],
            $x['ua'], (int)$src['n'], $allowed, $verdict, $reason]);
    $clickId = (int)$db->lastInsertId();
    if ($visit) {
        $db->prepare("UPDATE visits SET clicks=clicks+1, last_seen=?, cid=CASE WHEN ?<>'' THEN ? ELSE cid END WHERE id=?")
           ->execute([$x['now'], $x['cid'], $x['cid'], $visit['id']]);
    }
    if (!$allowed) {
        if ($ban) g_ban_hit($db, $ban, $x['now']);
        g_deny('go', $visit ? (int)$visit['id'] : $clickId);
    }
}

// ---------------------------------------------------------------- сигнал со страницы (JS выполнился)

function g_beacon(array $d): array {
    $db = g_db();
    $S  = g_settings();
    $x  = g_ctx();
    $id = g_token_visit(isset($d['k']) ? $d['k'] : '');
    if (!$id) return ['b' => 0];
    $wd  = !empty($d['wd']) ? 1 : 0;
    $scr = isset($d['scr']) && is_string($d['scr']) && preg_match('/^\d{1,5}x\d{1,5}$/', $d['scr']) ? $d['scr'] : '';
    // стадия: 1 - ранний сигнал из начала страницы, 2 - выполнился guard.js (страница разобрана целиком)
    $stage = isset($d['s']) ? max(1, min(2, (int)$d['s'])) : 2;
    // CAST обязателен: PDO передаёт параметры строками, а в SQLite любая строка «больше» любого числа -
    // без приведения MAX(2, '1') вернул бы '1' и стадия откатывалась бы назад
    $db->prepare("UPDATE visits SET js=MAX(js, CAST(? AS INTEGER)), wd=MAX(wd, CAST(? AS INTEGER)),
            scr=CASE WHEN ?<>'' THEN ? ELSE scr END, cid=CASE WHEN ?<>'' THEN ? ELSE cid END WHERE id=?")
       ->execute([$stage, $wd, $scr, $scr, $x['cid'], $x['cid'], $id]);
    if ($wd && !g_is_white($db, $x['ip'], $x['ipk'])) {
        $reason = 'Автоматизированный браузер (webdriver)';
        g_ban($db, $x['ipk'], $x['ip'], $reason, 'auto', $x['site']);
        $db->prepare("UPDATE visits SET verdict='ban', reason=? WHERE id=?")->execute([$reason, $id]);
        return ['b' => $S['mode'] === 'enforce' ? 1 : 0];
    }
    // Раунд 34: ClientID пришёл только сейчас (cookie Метрики появилась после загрузки страницы) и он в бан-листе - закрыть страницу
    if ($x['cid'] !== '' && !g_is_white($db, $x['ip'], $x['ipk'])) {
        $ban = g_cid_ban($db, $x['cid'], $x['now']);
        if ($ban) {
            $db->prepare("UPDATE visits SET verdict='ban', reason=? WHERE id=? AND verdict<>'ban'")->execute([(string)$ban['reason'], $id]);
            if ($S['mode'] === 'enforce') {
                g_ban_hit($db, $ban, $x['now']);
                return ['b' => 1];
            }
        }
    }
    return ['b' => 0];
}

// ---------------------------------------------------------------- обслуживание

function g_purge(PDO $db, array $S): void {
    $now = time();
    $old = $now - max(7, (int)$S['retention_days']) * 86400;
    $db->prepare('DELETE FROM visits WHERE started<?')->execute([$old]);
    $db->prepare('DELETE FROM clicks WHERE ts<?')->execute([$old]);
    $db->prepare('DELETE FROM logins WHERE ts<?')->execute([$now - 7 * 86400]);
    $db->prepare("UPDATE bans SET active=0, removed=expires, removed_by='срок истёк' WHERE active=1 AND expires>0 AND expires<?")->execute([$now]);
    $db->prepare('DELETE FROM bans WHERE active=0 AND removed<?')->execute([$old]);
    foreach ((array)glob(g_data_dir() . '/sess/sess_*') as $f) {
        if (@filemtime($f) < $now - 2 * 86400) @unlink($f);
    }
}

/**
 * География и тип сети для IP (ip-api.com, пакетом до 100 адресов). Результат кэшируется в ipinfo на 30 дней.
 * Вызывается только из панели - на скорость сайта не влияет.
 */
function g_geo_fill(PDO $db, array $ips): void {
    $ips = array_values(array_unique(array_filter($ips, function ($ip) {
        return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    })));
    $S = g_settings();
    if (!$ips || !function_exists('curl_init') || (int)(isset($S['geo_pause']) ? $S['geo_pause'] : 0) > time()) return;
    $need = [];
    foreach (array_chunk($ips, 200) as $chunk) {
        $st = $db->prepare('SELECT ip FROM ipinfo WHERE updated>? AND ip IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute(array_merge([time() - 30 * 86400], $chunk));
        $have = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        foreach ($chunk as $ip) if (!isset($have[$ip])) $need[] = $ip;
    }
    $need = array_slice($need, 0, 100);
    if (!$need) return;
    $ch = curl_init('http://ip-api.com/batch?lang=ru&fields=status,country,regionName,city,isp,mobile,proxy,hosting,query');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($need), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $rows = $code === 200 ? json_decode((string)$resp, true) : null;
    if (!is_array($rows)) {
        // сервис не ответил или исчерпан лимит (у ip-api 15 пакетов в минуту) - минуту не дёргаем, панель не тормозит
        g_set('geo_pause', (string)(time() + 60));
        g_log_error('geo: ip-api ответил ' . $code . ($err !== '' ? ' (' . $err . ')' : ''));
        return;
    }
    $up = $db->prepare('INSERT INTO ipinfo(ip, country, region, city, isp, mobile, proxy, hosting, ok, updated) VALUES(?,?,?,?,?,?,?,?,?,?)
        ON CONFLICT(ip) DO UPDATE SET country=excluded.country, region=excluded.region, city=excluded.city, isp=excluded.isp,
        mobile=excluded.mobile, proxy=excluded.proxy, hosting=excluded.hosting, ok=excluded.ok, updated=excluded.updated');
    foreach ($rows as $r) {
        if (!is_array($r) || empty($r['query']) || !in_array($r['query'], $need, true)) continue;
        $ok = isset($r['status']) && $r['status'] === 'success';
        $up->execute([
            $r['query'], g_clean(isset($r['country']) ? $r['country'] : '', 80), g_clean(isset($r['regionName']) ? $r['regionName'] : '', 120),
            g_clean(isset($r['city']) ? $r['city'] : '', 120), g_clean(isset($r['isp']) ? $r['isp'] : '', 120),
            !empty($r['mobile']) ? 1 : 0, !empty($r['proxy']) ? 1 : 0, !empty($r['hosting']) ? 1 : 0,
            $ok ? 1 : 0, $ok ? time() : time() - 29 * 86400,   // неудачный ответ перепроверим через сутки
        ]);
    }
}
