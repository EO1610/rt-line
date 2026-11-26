<?php
/**
 * guard/cli.php - обслуживание из консоли (на Beget: php7.4 guard/cli.php <команда>).
 *
 *   init                   создать базу и показать настройки
 *   passwd <пароль>        задать пароль панели
 *   set <ключ> <значение>  изменить настройку (norm, warn_from, window_h, ban_days, session_min, mode, contact, retention_days)
 *   ban <ip> [комментарий] забанить бессрочно
 *   unban <ip>             разбанить
 *   white <ip> [комм.]     добавить в белый список
 *   stats                  сводка
 *   purge                  удалить записи старше срока хранения
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GUARD', 1);
require __DIR__ . '/lib.php';

$cmd = isset($argv[1]) ? $argv[1] : 'stats';
$db  = g_db();
$S   = g_settings();
$editable = array_keys(g_defaults());

switch ($cmd) {
    case 'init':
        foreach ($editable as $k) echo str_pad($k, 16) . $S[$k] . "\n";
        echo "data_dir        " . g_data_dir() . "\n";
        echo "пароль панели   " . (empty($S['pass_hash']) ? 'НЕ ЗАДАН' : 'задан') . "\n";
        break;
    case 'passwd':
        if (!isset($argv[2]) || strlen($argv[2]) < 8) { fwrite(STDERR, "пароль не короче 8 символов\n"); exit(1); }
        g_set('pass_hash', password_hash($argv[2], PASSWORD_DEFAULT));
        echo "пароль панели задан\n";
        break;
    case 'set':
        if (!isset($argv[2], $argv[3]) || !in_array($argv[2], $editable, true)) { fwrite(STDERR, "ключи: " . implode(', ', $editable) . "\n"); exit(1); }
        if ($argv[2] === 'mode' && !in_array($argv[3], ['enforce', 'monitor'], true)) { fwrite(STDERR, "mode: enforce | monitor\n"); exit(1); }
        g_set($argv[2], $argv[3]);
        echo $argv[2] . ' = ' . $argv[3] . "\n";
        break;
    case 'ban':
    case 'unban':
    case 'white':
        $ip = isset($argv[2]) ? $argv[2] : '';
        $isRange = $cmd === 'white' && preg_match('~^[0-9a-f.:]+/\d{1,3}$~i', $ip);
        if (!$isRange && !filter_var($ip, FILTER_VALIDATE_IP)) { fwrite(STDERR, "нужен IP-адрес\n"); exit(1); }
        $ipk  = $isRange ? $ip : g_ip_key($ip);
        $note = isset($argv[3]) ? $argv[3] : '';
        if ($cmd === 'ban') {
            g_ban($db, $ipk, $ip, 'Заблокирован вручную', 'manual', (string)g_config()['site'], $note, 0);
            echo "$ipk забанен\n";
        } elseif ($cmd === 'unban') {
            echo "$ipk: снято банов - " . g_unban($db, $ipk, 'консоль') . "\n";
        } else {
            $db->prepare('INSERT INTO whitelist(ipk, note, created) VALUES(?,?,?) ON CONFLICT(ipk) DO UPDATE SET note=excluded.note')->execute([$ipk, $note, time()]);
            g_unban($db, $ipk, 'белый список');
            echo "$ipk в белом списке\n";
        }
        break;
    case 'purge':
        g_purge($db, $S);
        echo "готово\n";
        break;
    default:
        $day = time() - 86400;
        $q = function ($sql) use ($db, $day) { $st = $db->prepare($sql); $st->execute([$day]); return (int)$st->fetchColumn(); };
        echo "режим:                 " . $S['mode'] . " (норма " . $S['norm'] . " визитов за " . $S['window_h'] . " ч)\n";
        echo "визитов за сутки:      " . $q("SELECT COUNT(*) FROM visits WHERE started>? AND kind='human'") . "\n";
        echo "  из них с yclid:      " . $q("SELECT COUNT(*) FROM visits WHERE started>? AND kind='human' AND yclid<>''") . "\n";
        echo "  заблокировано:       " . $q("SELECT COUNT(*) FROM visits WHERE started>? AND blocked=1") . "\n";
        echo "переходов на Т2:       " . $q("SELECT COUNT(*) FROM clicks WHERE ts>?") . "\n";
        echo "в бане сейчас:         " . (int)$db->query('SELECT COUNT(*) FROM bans WHERE active=1 AND (expires=0 OR expires>' . time() . ')')->fetchColumn() . "\n";
        echo "в белом списке:        " . (int)$db->query('SELECT COUNT(*) FROM whitelist')->fetchColumn() . "\n";
}
