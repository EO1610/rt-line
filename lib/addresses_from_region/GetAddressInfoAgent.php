<?php
// Раунд 44 (01.11.2026): перенесено с vostok-tarif.store/public_html/lib/ в ~/rt-line.ru/lib/ (вне public_html).
// Запуск из консоли:  /usr/local/bin/php8.5 ~/rt-line.ru/lib/addresses_from_region/GetAddressInfoAgent.php [регионы]   (без регионов - все)
header('Content-Type: text/plain; charset=utf-8');

// Увеличиваем лимиты выполнения PHP
set_time_limit(0);
ini_set('max_execution_time', 0);
ini_set('memory_limit', '2048M');

// Пути к сертификатам
$cert_path = dirname(__DIR__, 2) . '/ssl_certs/gorbushin.crt';   // ~/rt-line.ru/ssl_certs
$key_path = dirname(__DIR__, 2) . '/ssl_certs/gorbushin.key';

// Директория для сохранения
$save_dir = __DIR__ . '/';   // XML - рядом со скриптом

// Список регионов (коды КЛАДР)
$regions = [
    '03' => 'Бурятия Республика',
    '04' => 'Алтай Республика',
    '14' => 'Саха (Якутия) Республика',
    '17' => 'Тыва Республика',
    '19' => 'Хакасия Республика',
    '22' => 'Алтайский край',
    '24' => 'Красноярский край',
    '25' => 'Приморский край',
    '27' => 'Хабаровский край',
    '28' => 'Амурская область',
    '38' => 'Иркутская область',
    '41' => 'Камчатский край',
    '42' => 'Кемеровская область',
    '45' => 'Курганская область',
    '49' => 'Магаданская область',
    '54' => 'Новосибирская область',
    '55' => 'Омская область',
    '59' => 'Пермский край',
    '65' => 'Сахалинская область',
    '66' => 'Свердловская область',
    '70' => 'Томская область',
    '72' => 'Тюменская область',
    '74' => 'Челябинская область',
    '75' => 'Забайкальский край',
    '79' => 'Еврейская автономная область',
    '86' => 'Ханты-Мансийский автономный округ',
    '87' => 'Чукотский автономный округ',
    '89' => 'Ямало-Ненецкий автономный округ'
];

// Раунд 44: из консоли - только перечисленные регионы (php8.5 GetAddressInfoAgent.php 66 74)
if (PHP_SAPI === 'cli' && count($argv) > 1) {
    $regions = array_intersect_key($regions, array_flip(array_slice($argv, 1)));
    if (!$regions) die("ERROR: таких регионов нет в списке\n");
}

// Проверка файлов
if (!file_exists($cert_path)) die('ERROR: Сертификат не найден: ' . $cert_path);
if (!file_exists($key_path)) die('ERROR: Ключ не найден: ' . $key_path);

// Создаем директорию
if (!is_dir($save_dir) && !mkdir($save_dir, 0755, true)) {
    die('ERROR: Не удалось создать директорию: ' . $save_dir);
}

// Функция для отправки запроса
function send_request($xml_data, $region_id) {
    global $cert_path, $key_path;
    
    $context = stream_context_create([
        'ssl' => [
            'local_cert' => $cert_path,
            'local_pk' => $key_path,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true
        ],
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", [
                'Content-Type: text/xml; charset=utf-8',
                'SOAPAction: ""',
                'User-Agent: Mozilla/5.0',
                'Connection: close',
                'Content-Length: ' . strlen($xml_data)
            ]),
            'content' => $xml_data,
            'timeout' => 1800, // 30 минут для больших регионов
            'ignore_errors' => true
        ]
    ]);

    $url = 'https://mpz.rt.ru/xmlInteface';
    $start_time = microtime(true);
    
    try {
        $response = @file_get_contents($url, false, $context);
    } catch (Exception $e) {
        $response = false;
    }
    
    $elapsed_time = microtime(true) - $start_time;
    
    return [
        'response' => $response,
        'time' => round($elapsed_time, 2)
    ];
}

echo "=== ЗАПРОС АДРЕСОВ ПО РЕГИОНАМ ===\n\n";
echo "Время начала: " . date('Y-m-d H:i:s') . "\n";
echo "Количество регионов: " . count($regions) . "\n\n";

// Создаем лог-файл
$log_file = $save_dir . 'execution_log_' . date('Ymd_His') . '.txt';
file_put_contents($log_file, "=== НАЧАЛО ВЫПОЛНЕНИЯ ===\n", FILE_APPEND);
file_put_contents($log_file, "Время: " . date('Y-m-d H:i:s') . "\n", FILE_APPEND);
file_put_contents($log_file, "Регионов: " . count($regions) . "\n\n", FILE_APPEND);

$results = [];
$total_files = 0;
$total_size = 0;
$request_counter = 10001; // Начальный номер для IdRequest
$index_filename = ''; // Объявляем переменную заранее

// Обрабатываем регионы группами
$region_groups = array_chunk($regions, 3, true); // По 3 региона за раз
$group_number = 1;

foreach ($region_groups as $group) {
    echo "\n=== ГРУППА $group_number из " . count($region_groups) . " ===\n";
    file_put_contents($log_file, "=== ГРУППА $group_number ===\n", FILE_APPEND);
    
    foreach ($group as $region_id => $region_name) {
        echo "=== Регион $region_id: $region_name ===\n";
        file_put_contents($log_file, "Регион $region_id: $region_name - ", FILE_APPEND);
        
        $current_date = date('Y-m-d\TH:i:sP');
        $id_request = $request_counter++;
        
        // Формируем XML запрос
        $xml_get_address = '<?xml version="1.0" encoding="UTF-8"?>
<GetAddressInfoAgent DateRequest="' . $current_date . '" IdRequest="' . $id_request . '">
    <Release>2</Release>
    <RegionId>' . $region_id . '</RegionId>
    <StructAddrObject>0</StructAddrObject>
</GetAddressInfoAgent>';
        
        echo "Отправка запроса (IdRequest: $id_request)... ";
        $result = send_request($xml_get_address, $region_id);
        $response = $result['response'];
        $response_time = $result['time'];
        
        echo "[{$response_time} сек] ";
        file_put_contents($log_file, "{$response_time} сек - ", FILE_APPEND);
        
        if ($response === FALSE) {
            echo "ОШИБКА ПОДКЛЮЧЕНИЯ\n";
            file_put_contents($log_file, "ОШИБКА ПОДКЛЮЧЕНИЯ\n", FILE_APPEND);
            
            $results[$region_id] = [
                'status' => 'connection_error',
                'message' => 'Не удалось отправить запрос',
                'size' => 0,
                'time' => $response_time
            ];
            continue;
        }
        
        if (empty($response)) {
            echo "ПУСТОЙ ОТВЕТ\n";
            file_put_contents($log_file, "ПУСТОЙ ОТВЕТ\n", FILE_APPEND);
            
            $results[$region_id] = [
                'status' => 'empty',
                'message' => 'Пустой ответ от сервера',
                'size' => 0,
                'time' => $response_time
            ];
            continue;
        }
        
        // Проверяем на ошибку IdRequest
        if (strpos($response, 'Неправильный числовой формат IdRequest') !== false) {
            echo "ОШИБКА IdRequest\n";
            file_put_contents($log_file, "ОШИБКА IdRequest\n", FILE_APPEND);
            
            $results[$region_id] = [
                'status' => 'error',
                'message' => 'Неправильный формат IdRequest',
                'size' => 0,
                'time' => $response_time
            ];
            continue;
        }
        
        // Сохраняем XML в формате: addresses_{regID}.xml
        $filename = 'addresses_' . $region_id . '.xml';
        $filepath = $save_dir . $filename;
        
        // Если файл уже существует, создаем резервную копию
        if (file_exists($filepath)) {
            $backup_filename = 'addresses_' . $region_id . '_backup_' . date('Y-m-d_H-i-s') . '.xml';
            $backup_filepath = $save_dir . $backup_filename;
            rename($filepath, $backup_filepath);
            echo "[Создан бэкап: $backup_filename] ";
            file_put_contents($log_file, "Создан бэкап: $backup_filename - ", FILE_APPEND);
        }
        
        if (file_put_contents($filepath, $response) === FALSE) {
            echo "ОШИБКА СОХРАНЕНИЯ\n";
            file_put_contents($log_file, "ОШИБКА СОХРАНЕНИЯ\n", FILE_APPEND);
            
            $results[$region_id] = [
                'status' => 'save_error',
                'message' => 'Не удалось сохранить файл',
                'size' => 0,
                'time' => $response_time
            ];
            continue;
        }
        
        $file_size = filesize($filepath);
        $total_size += $file_size;
        $total_files++;
        
        // Анализируем ответ
        $is_xml = (strpos($response, '<?xml') === 0);
        $is_html = (strpos($response, '<html') !== false || strpos($response, '<!DOCTYPE') !== false);
        
        if ($is_xml) {
            $status = 'success';
            $message = 'XML получен';
            
            // Парсим для получения статистики
            libxml_use_internal_errors(true);
            $xml = @simplexml_load_string($response, 'SimpleXMLElement', LIBXML_NOCDATA);
            libxml_clear_errors();
            
            if ($xml) {
                // Проверяем, есть ли ошибка в XML
                if (isset($xml->error)) {
                    $status = 'xml_error';
                    $message = 'Ошибка в XML: ' . (string)$xml->error['message'];
                } else {
                    $address_count = count($xml->xpath('//AddressObject'));
                    $message .= " ($address_count адресных объектов)";
                }
            } else {
                $status = 'parse_error';
                $message = 'Не удалось разобрать XML';
            }
        } elseif ($is_html) {
            $status = 'html_error';
            $message = 'Сервер вернул HTML (возможно ошибка)';
            
            // Сохраняем HTML отдельно для отладки
            $html_filename = 'error_region_' . $region_id . '_' . date('Y-d-m_H-i-s') . '.html';
            file_put_contents($save_dir . $html_filename, $response);
        } else {
            $status = 'unknown_format';
            $message = 'Неизвестный формат ответа';
        }
        
        $results[$region_id] = [
            'status' => $status,
            'message' => $message,
            'size' => $file_size,
            'filename' => $filename,
            'download_url' => $filename,
            'time' => $response_time
        ];
        
        echo "OK (" . format_bytes($file_size) . ")\n";
        file_put_contents($log_file, "OK (" . format_bytes($file_size) . ")\n", FILE_APPEND);
        
        // Пауза между запросами
        sleep(3);
    }
    
    $group_number++;
    
    // Пауза между группами
    if ($group_number <= count($region_groups)) {
        echo "\nПауза 10 секунд между группами...\n";
        sleep(10);
    }
}

// Создаем индексный файл со всеми результатами
$index_filename = $save_dir . 'index_' . date('Y-d-m_H-i-s') . '.xml';
try {
    $index_xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><AddressesIndex></AddressesIndex>');
    $index_xml->addChild('Timestamp', date('Y-m-d H:i:s'));
    $index_xml->addChild('TotalRegions', count($regions));
    $successful = count(array_filter($results, function($r) { return $r['status'] === 'success'; }));
    $index_xml->addChild('SuccessfulRegions', $successful);
    $index_xml->addChild('TotalSize', $total_size);
    $total_time = array_sum(array_column($results, 'time'));
    $index_xml->addChild('TotalTime', round($total_time, 2));

    $regions_node = $index_xml->addChild('Regions');
    foreach ($results as $region_id => $result) {
        $region_node = $regions_node->addChild('Region');
        $region_node->addChild('Id', $region_id);
        $region_node->addChild('Name', $regions[$region_id] ?? 'Неизвестно');
        $region_node->addChild('Status', $result['status']);
        $region_node->addChild('Message', $result['message']);
        $region_node->addChild('Size', $result['size']);
        $region_node->addChild('Time', $result['time']);
        
        if (isset($result['filename'])) {
            $region_node->addChild('Filename', $result['filename']);
            $region_node->addChild('DownloadUrl', $result['download_url']);
        }
    }
    
    if ($index_xml->asXML($index_filename) === false) {
        throw new Exception('Не удалось сохранить индексный файл');
    }
} catch (Exception $e) {
    echo "Ошибка при создании индексного файла: " . $e->getMessage() . "\n";
    $index_filename = '';
}

// Создаем HTML-индекс для удобного просмотра
$html_index = $save_dir . 'index.html';
$html_content = generate_html_index($regions, $results, $total_size, $successful, $index_filename);
if (file_put_contents($html_index, $html_content) === false) {
    echo "Ошибка при создании HTML-индекса\n";
}

// Функция для форматирования байтов
function format_bytes($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' байт';
    }
}

// Функция для очистки имени файла (оставлена для совместимости)
function sanitize_filename($filename) {
    $filename = preg_replace('/[^\w\d\-]/u', '_', $filename);
    $filename = preg_replace('/_+/', '_', $filename);
    $filename = trim($filename, '_');
    return $filename;
}

// Функция генерации HTML-индекса
function generate_html_index($regions, $results, $total_size, $successful, $index_filename = '') {
    global $save_dir;
    
    $html = '<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Адреса по регионам - ЕИССД</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        h1 { color: #333; }
        .stats { background: #f5f5f5; padding: 15px; border-radius: 5px; margin: 20px 0; }
        table { border-collapse: collapse; width: 100%; margin-top: 20px; }
        th, td { border: 1px solid #ddd; padding: 10px; text-align: left; }
        th { background-color: #f4f4f4; }
        .success { color: green; }
        .error { color: red; }
        .empty { color: orange; }
        a { color: #0066cc; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .time { font-size: 0.9em; color: #666; }
        .filename { font-family: monospace; font-size: 0.9em; }
    </style>
</head>
<body>
    <h1>Адреса по регионам из ЕИССД</h1>
    <p>Время обновления: ' . date('Y-m-d H:i:s') . '</p>
    
    <div class="stats">
        <p><strong>Статистика:</strong></p>
        <p>Всего регионов: ' . count($regions) . '</p>
        <p>Успешно получено: ' . $successful . '</p>
        <p>Общий размер: ' . format_bytes($total_size) . '</p>';
    
    if ($index_filename && file_exists($index_filename)) {
        $html .= '<p><a href="' . basename($index_filename) . '" target="_blank">Скачать индексный файл (XML)</a></p>';
    }
    
    $html .= '</div>
    
    <table id="regions-table">
        <tr>
            <th>ID региона</th>
            <th>Название</th>
            <th>Статус</th>
            <th>Размер</th>
            <th>Время</th>
            <th>Файл</th>
            <th>Скачать</th>
        </tr>';

    foreach ($results as $region_id => $result) {
        $status_class = '';
        switch($result['status']) {
            case 'success': $status_class = 'success'; break;
            case 'connection_error':
            case 'save_error': 
            case 'parse_error':
            case 'xml_error': 
            case 'error': $status_class = 'error'; break;
            case 'empty': $status_class = 'empty'; break;
            default: $status_class = '';
        }
        
        $size = $result['size'] > 0 ? format_bytes($result['size']) : '—';
        $time = isset($result['time']) ? $result['time'] . ' сек' : '—';
        $filename = $result['filename'] ?? '—';
        $url = $filename !== '—' ? $filename : '#';
        
        $html .= "<tr>
            <td>$region_id</td>
            <td>" . htmlspecialchars($regions[$region_id] ?? 'Неизвестно', ENT_QUOTES, 'UTF-8') . "</td>
            <td class='$status_class'>" . htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8') . "</td>
            <td>$size</td>
            <td class='time'>$time</td>
            <td class='filename'>" . htmlspecialchars($filename, ENT_QUOTES, 'UTF-8') . "</td>
            <td>" . ($filename !== '—' ? "<a href='" . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . "' target='_blank'>Скачать XML</a>" : '—') . "</td>
        </tr>";
    }

    $html .= '</table>
    <div style="margin-top: 30px; font-size: 0.9em; color: #666;">
        <p><strong>Формат имен файлов:</strong> addresses_{ID региона}.xml</p>
        <p>Пример: addresses_77.xml (Москва), addresses_78.xml (Санкт-Петербург)</p>
        <p><strong>Примечание:</strong> При обновлении старые файлы автоматически сохраняются как addresses_{ID региона}_backup_YYYY-MM-DD_HH-MM-SS.xml</p>
        <p>Автоматически сгенерировано системой. Последнее обновление: ' . date('Y-m-d H:i:s') . '</p>
    </div>
</body>
</html>';
    
    return $html;
}

// Вывод итогов
echo "\n" . str_repeat("=", 50) . "\n";
echo "=== ИТОГИ ВЫПОЛНЕНИЯ ===\n";
echo str_repeat("=", 50) . "\n";
echo "Всего регионов: " . count($regions) . "\n";
echo "Успешно получено: " . $successful . "\n";

$error_count = count(array_filter($results, function($r) { 
    return in_array($r['status'], ['connection_error', 'save_error', 'parse_error', 'xml_error', 'error']); 
}));
echo "С ошибками: " . $error_count . "\n";

$empty_count = count(array_filter($results, function($r) { return $r['status'] === 'empty'; }));
echo "Пустых ответов: " . $empty_count . "\n";
echo "Общий размер файлов: " . format_bytes($total_size) . "\n";
echo "Общее время выполнения: " . round($total_time, 2) . " сек\n";
echo "Среднее время на регион: " . round($total_time / count($regions), 2) . " сек\n\n";

echo "=== ФАЙЛЫ ===\n";
if ($index_filename) {
    echo "Индексный файл: " . basename($index_filename) . "\n";
}
echo "HTML-индекс: index.html\n";
echo "Лог выполнения: " . basename($log_file) . "\n\n";

echo "=== ФОРМАТ ИМЕН ФАЙЛОВ ===\n";
echo "Файлы сохраняются в формате: addresses_{ID региона}.xml\n";
echo "Пример: addresses_77.xml (Москва), addresses_78.xml (Санкт-Петербург)\n\n";
echo "=== БЭКАПЫ ===\n";
echo "При обновлении старые файлы сохраняются как: addresses_{ID региона}_backup_YYYY-MM-DD_HH-MM-SS.xml\n\n";

echo "=== ССЫЛКИ ===\n";
echo "1. Веб-интерфейс: https://xn----btbblsddpgnhgo9mio.xn--p1ai/api/addresses_from_region/index.html\n";
echo "2. Список файлов: https://xn----btbblsddpgnhgo9mio.xn--p1ai/api/addresses_from_region/\n\n";

// Записываем итоги в лог
file_put_contents($log_file, "\n=== ИТОГИ ===\n", FILE_APPEND);
file_put_contents($log_file, "Всего регионов: " . count($regions) . "\n", FILE_APPEND);
file_put_contents($log_file, "Успешно: " . $successful . "\n", FILE_APPEND);
file_put_contents($log_file, "С ошибками: " . $error_count . "\n", FILE_APPEND);
file_put_contents($log_file, "Пустых ответов: " . $empty_count . "\n", FILE_APPEND);
file_put_contents($log_file, "Общий размер: " . format_bytes($total_size) . "\n", FILE_APPEND);
file_put_contents($log_file, "Общее время: " . round($total_time, 2) . " сек\n", FILE_APPEND);
file_put_contents($log_file, "Формат файлов: addresses_{ID региона}.xml\n", FILE_APPEND);
file_put_contents($log_file, "Формат бэкапов: addresses_{ID региона}_backup_YYYY-MM-DD_HH-MM-SS.xml\n", FILE_APPEND);
file_put_contents($log_file, "Время окончания: " . date('Y-m-d H:i:s') . "\n", FILE_APPEND);

// Вывод подробной статистики по регионам
echo "\n=== ДЕТАЛЬНАЯ СТАТИСТИКА ===\n";
foreach ($results as $region_id => $result) {
    $status_icon = '';
    switch($result['status']) {
        case 'success': $status_icon = '✓'; break;
        case 'connection_error':
        case 'save_error': 
        case 'parse_error':
        case 'xml_error': 
        case 'error': $status_icon = '✗'; break;
        case 'empty': $status_icon = '○'; break;
        default: $status_icon = '?';
    }
    
    $size = $result['size'] > 0 ? format_bytes($result['size']) : '—';
    $time = isset($result['time']) ? $result['time'] . ' сек' : '—';
    echo "$status_icon Регион $region_id: {$regions[$region_id]} - {$result['message']} ($size, $time)\n";
}

echo "\nВремя окончания: " . date('Y-m-d H:i:s') . "\n";
?>