<?php
/**
 * guard/gate.php - вход на сайт. Сюда .htaccess направляет все запросы HTML-страниц.
 *
 * Заблокированному посетителю отдаёт 403, остальным - ту же страницу с диска, что и раньше,
 * дописав сразу после <head> вставку защиты. Сами файлы страниц не меняются, поэтому
 * защита не слетает, когда страницы перезаливают или пересобирают генератором.
 *
 * Любая ошибка защиты (нет базы, битый lib.php) - страница отдаётся как обычно: сайт важнее.
 */
define('GUARD', 1);

$root = realpath(dirname(__DIR__));
$path = rawurldecode((string)strtok(isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/', '?'));
if (substr($path, -1) === '/') $path .= 'index.html';
$file = ($root !== false && strpos($path, "\0") === false) ? realpath($root . $path) : false;
if ($file === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || strpos($file, realpath(__DIR__) . DIRECTORY_SEPARATOR) === 0
    || !is_file($file) || !preg_match('/\.html?$/i', $file)) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><title>404</title></head><body><h1>Страница не найдена</h1></body></html>';
    exit;
}

$gate = ['inject' => '', 'crawler' => false];
try {
    if (is_file(__DIR__ . '/lib.php')) require __DIR__ . '/lib.php';   // нет файла - ниже сработает catch
    $gate = g_gate();   // заблокированному отдаёт 403 и завершает скрипт
} catch (Throwable $e) {
    if (function_exists('g_log_error')) g_log_error('gate: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}

header('Content-Type: text/html; charset=UTF-8');
if ($gate['crawler']) {
    // роботу - страница как есть, с поддержкой If-Modified-Since
    $mtime = (int)filemtime($file);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    if (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime((string)$_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $mtime) {
        http_response_code(304);
        exit;
    }
    readfile($file);
    exit;
}

// Каждый заход должен получить свежую страницу: в неё вшита метка этого визита, и бан не должен
// обходиться копией из кэша браузера. Поэтому посетителям - без Last-Modified и ETag: там, где PHP
// работает как CGI (vostok-tarif.ru), Apache по Last-Modified сам отвечает 304 и браузер берёт старую копию.
header('Cache-Control: private, no-cache');
$html = (string)file_get_contents($file);
if ($gate['inject'] !== '') {
    // Сразу после <head>, раньше стилей и скриптов самой страницы: ранний сигнал не должен их ждать.
    if (preg_match('/<head\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
        $pos = $m[0][1] + strlen($m[0][0]);
    } else {
        $pos = stripos($html, '</head>');
        if ($pos === false) $pos = strripos($html, '</body>');
    }
    if ($pos !== false) $html = substr($html, 0, $pos) . $gate['inject'] . substr($html, $pos);
}
echo $html;
