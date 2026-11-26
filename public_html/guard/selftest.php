<?php
/**
 * guard/selftest.php?key=<selftest_key из config.php> - самопроверка перед включением защиты.
 * Показывает, что видит веб-PHP на этом хостинге: версию, SQLite, доступ к каталогу данных и то,
 * какой IP приходит в REMOTE_ADDR и в заголовках (скрипт выкатки проверяет, что его нельзя подделать).
 * Без верного ключа отвечает 404. После выкатки файл можно удалить.
 */
define('GUARD', 1);

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$out = ['ok' => false];
try {
    require __DIR__ . '/lib.php';
    $c = g_config();
    $key = isset($_GET['key']) && is_string($_GET['key']) ? $_GET['key'] : '';
    if ((string)$c['selftest_key'] === '' || !hash_equals((string)$c['selftest_key'], $key)) {
        http_response_code(404);
        exit;
    }
    $out = [
        'ok' => true, 'guard' => G_VERSION, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'site' => $c['site'],
        'test_mode' => !empty($c['test_mode']), 'ip_header' => $c['ip_header'],
        'client_ip' => g_client_ip(),
        'remote_addr' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null,
        'x_real_ip' => isset($_SERVER['HTTP_X_REAL_IP']) ? $_SERVER['HTTP_X_REAL_IP'] : null,
        'x_forwarded_for' => isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? $_SERVER['HTTP_X_FORWARDED_FOR'] : null,
        'https' => g_is_https(), 'request_uri' => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : null,
        'docroot' => realpath(dirname(__DIR__)), 'data_dir' => $c['data_dir'],
        'data_dir_in_docroot' => strpos((string)realpath($c['data_dir']), (string)realpath(dirname(__DIR__)) . '/') === 0,
        'pdo_sqlite' => extension_loaded('pdo_sqlite'), 'curl' => extension_loaded('curl'), 'mbstring' => extension_loaded('mbstring'),
        'timezone' => date_default_timezone_get(), 'time' => date('Y-m-d H:i:s'),
        // от чьего имени работает веб-PHP и куда ему можно писать: хостинг может изолировать сайты друг от друга
        'web_user' => function_exists('posix_geteuid') ? posix_geteuid() . (function_exists('posix_getpwuid') && posix_getpwuid(posix_geteuid()) ? ' ' . posix_getpwuid(posix_geteuid())['name'] : '') : null,
        'open_basedir' => (string)ini_get('open_basedir'),
        'data_dir_exists' => @is_dir((string)$c['data_dir']),
        'data_dir_writable' => @is_writable((string)$c['data_dir']),
        'site_dir' => dirname(__DIR__, 2),
        'site_dir_writable' => @is_writable(dirname(__DIR__, 2)),
    ];
    // Проверка общего каталога перед переключением сайтов на общий журнал (deploy_prod.sh share): может ли
    // веб-PHP этого сайта писать туда и работать с SQLite в режиме WAL вместе с другим сайтом.
    // Ключ probe_dir стоит в config.php только на время проверки.
    if (!empty($c['probe_dir'])) {
        $pd = rtrim((string)$c['probe_dir'], '/');
        $out['probe_dir'] = $pd;
        $out['probe_dir_writable'] = @is_writable($pd);
        try {
            $p = new PDO('sqlite:' . $pd . '/probe.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
            $p->exec('PRAGMA journal_mode=WAL');
            $p->exec('CREATE TABLE IF NOT EXISTS probe(site TEXT PRIMARY KEY, ts INTEGER NOT NULL)');
            $p->prepare('INSERT INTO probe(site, ts) VALUES(?, ?) ON CONFLICT(site) DO UPDATE SET ts=excluded.ts')->execute([(string)$c['site'], time()]);
            $out['probe_sites'] = $p->query('SELECT site FROM probe ORDER BY site')->fetchAll(PDO::FETCH_COLUMN);
            $out['probe_ok'] = true;
        } catch (Throwable $e) {
            $out['probe_ok'] = false;
            $out['probe_error'] = $e->getMessage();
        }
    }
    $db = g_db();
    $out['sqlite'] = $db->query('SELECT sqlite_version()')->fetchColumn();
    $out['journal'] = $db->query('PRAGMA journal_mode')->fetchColumn();
    $db->prepare("INSERT INTO settings(k, v) VALUES('selftest', ?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([(string)time()]);
    $S = g_settings(true);
    $out['db_write'] = isset($S['selftest']);
    $out['mode'] = $S['mode'];
    $out['norm'] = (int)$S['norm'];
    $out['password_set'] = !empty($S['pass_hash']);
} catch (Throwable $e) {
    $out['ok'] = false;
    $out['error'] = $e->getMessage();
}
header('Content-Type: application/json; charset=UTF-8');
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
