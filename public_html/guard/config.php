<?php
// guard/config.php - rt-line.ru. Лежит только на сервере: при обновлении кода защиты не перезаписывается.
if (!defined('GUARD')) { http_response_code(404); exit; }
return [
    'site'         => 'rt-line.ru',
    // Каталог данных - общий для sim-t2.ru, vostok-tarif.ru и rt-line.ru: один журнал, один бан-лист, одни настройки и пароль
    // панели. Лежит в домашнем каталоге хостинга, вне public_html.
    'data_dir'     => '/home/i/i9505596/guard_shared',
    // панели других сайтов клиента - ссылки в шапке панели
    'panels'       => ['sim-t2.ru' => 'https://sim-t2.ru/guard/panel.php', 'vostok-tarif.ru' => 'https://vostok-tarif.ru/guard/panel.php'],
    'metrika_id'   => 113850081,
    // откуда брать IP посетителя. На хостинге настоящий адрес приходит в REMOTE_ADDR,
    // заголовок X-Forwarded-For посетитель может подделать - ему не верим.
    'ip_header'    => 'REMOTE_ADDR',
    // true только на тест-стенде: разрешает подменять IP заголовком X-Guard-Test-Ip
    'test_mode'    => false,
    'selftest_key' => '2b4527b5d795d3fc6f240ccb',
];
