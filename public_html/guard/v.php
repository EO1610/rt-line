<?php
/**
 * guard/v.php - сигнал со страницы: скрипт выполнился (значит, это браузер, а не загрузчик HTML),
 * плюс признак автоматизации (navigator.webdriver) и размер экрана. Шлёт guard.js сразу при выполнении
 * и ещё раз, когда у нового посетителя появилась cookie Метрики (чтобы в журнал попал ClientID).
 */
define('GUARD', 1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$out = ['b' => 0];
try {
    if (is_file(__DIR__ . '/lib.php')) require __DIR__ . '/lib.php';   // нет файла - ниже сработает catch
    $d = json_decode((string)file_get_contents('php://input', false, null, 0, 2048), true);
    if (is_array($d)) $out = g_beacon($d);
} catch (Throwable $e) {
    if (function_exists('g_log_error')) g_log_error('v: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}
echo json_encode($out);
