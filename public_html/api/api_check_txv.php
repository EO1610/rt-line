<?php
// 1. НАСТРОЙКИ ЛОГИРОВАНИЯ И ОТЧЕТОВ
// Указываем полный путь к файлу лога ВНЕ public_html
// Раунд 42: ~/rt-line.ru/logs/php_errors.log
ini_set('log_errors', 1);
ini_set('error_log', dirname(dirname(__DIR__)) . '/logs/php_errors.log');

// Строго выключаем вывод ошибок в браузер, чтобы не ломать JSON
ini_set('display_errors', 0);
error_reporting(0); 

header('Content-Type: application/json; charset=utf-8');

// 2. НАСТРОЙКИ ПОДКЛЮЧЕНИЯ
$db_host = 'localhost';
$db_name = 'i9505596_eissd';
$db_user = 'i9505596_eissd';
$db_pass = 'Ghblehrb11111+'; 
$api_url = 'https://mpz.rt.ru/xmlInteface';
$cert_path = dirname(dirname(__DIR__)) . '/ssl_certs/gorbushin.crt';
$key_path  = dirname(dirname(__DIR__)) . '/ssl_certs/gorbushin.key';

function returnJson($success, $message, $data = [], $debug = []) {
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data,
        'debug_info' => $debug
    ]);
    exit;
}

// 3. ПОЛУЧЕНИЕ ДАННЫХ
$local_sid    = isset($_POST['local_settlement_id']) ? trim($_POST['local_settlement_id']) : '';
$eissd_st_id  = isset($_POST['eissd_street_id']) ? trim($_POST['eissd_street_id']) : '';
$house        = isset($_POST['house']) ? trim($_POST['house']) : '';
$flat         = isset($_POST['flat']) ? trim($_POST['flat']) : '0';

if (empty($local_sid) || empty($eissd_st_id) || empty($house)) {
    returnJson(false, 'Не переданы обязательные параметры', [], ['post' => $_POST]);
}

// 4. ПОИСК В БАЗЕ
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

    $sql = "SELECT eissd_house_id, region_code, eissd_city_id 
            FROM address_mapping 
            WHERE local_settlement_id = :local_sid 
            AND eissd_street_id = :street_id 
            AND house_number_raw = :house 
            LIMIT 1";
            
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':local_sid' => $local_sid,
        ':street_id' => $eissd_st_id,
        ':house' => $house
    ]);
    
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || empty($row['eissd_house_id'])) {
        returnJson(false, 'Дом не найден в базе адресов.', [], ['searched_house' => $house]);
    }

    $eissd_house_id = $row['eissd_house_id'];
    $region_code    = $row['region_code'];
    $eissd_city_id  = $row['eissd_city_id'];

} catch (Exception $e) {
    // Ошибка запишется в лог благодаря ini_set выше
    returnJson(false, 'Ошибка БД.', [], []);
}

// 5. ФОРМИРОВАНИЕ XML ЗАПРОСА
// SvcClassId = 2 — по указанию заказчика (28.07.2026). На ответ ЕИССД значение
// не влияет: при 1 и при 2 возвращается идентичный список технологий (проверено
// на 4 адресах), но держим ровно тот запрос, который согласован с Ростелекомом.
$svc_classes = [2];
$svc_xml_content = '';
foreach ($svc_classes as $id) {
    $svc_xml_content .= "<SvcClassId>{$id}</SvcClassId>";
}

$xml_data = '<?xml version="1.0" encoding="UTF-8"?>
<CheckConnectionPossibilityAgent>
    <RegionId>' . htmlspecialchars($region_code) . '</RegionId>
    <CityId>' . htmlspecialchars($eissd_city_id) . '</CityId>
    <StreetId>' . htmlspecialchars($eissd_st_id) . '</StreetId>
    <HouseId>' . htmlspecialchars($eissd_house_id) . '</HouseId>
    <Flat>' . htmlspecialchars($flat) . '</Flat>
    <TypeAdrId>0</TypeAdrId>
    <SvcClassIds>
        ' . $svc_xml_content . '
    </SvcClassIds>
</CheckConnectionPossibilityAgent>';

$debug_sent = [
    'region_code_sent' => $region_code,
    'city_id_sent' => $eissd_city_id,
    'street_id_sent' => $eissd_st_id,
    'house_id_sent' => $eissd_house_id,
    'flat_sent' => $flat
];

// 6. ОТПРАВКА ЗАПРОСА
// ЕИССД периодически отвечает техническими ошибками на адреса, которые через
// минуту проверяются нормально: «Запрос не выполнен. Неверные параметры запроса»
// и внутренняя ошибка сервиса (<ConnectionPoss><response>1</response> с текстом
// Java-исключения). Поэтому делаем до 3 попыток, прежде чем возвращать ошибку.
function eissdRequest($api_url, $xml_data, $cert_path, $key_path) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $api_url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $xml_data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_SSLCERT, $cert_path);
    curl_setopt($ch, CURLOPT_SSLKEY, $key_path);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: text/xml;charset=UTF-8']);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['body' => $body, 'error' => $err, 'http' => $code];
}

$attempts = 3;
$xml_response = false;
$last_reason = '';
$last_raw = '';

for ($try = 1; $try <= $attempts; $try++) {
    $r = eissdRequest($api_url, $xml_data, $cert_path, $key_path);
    $response_xml = $r['body'];
    $last_raw = is_string($response_xml) ? substr($response_xml, 0, 300) : '';

    if ($r['error']) {
        $last_reason = 'соединение: ' . $r['error'];
        error_log("EISSD try {$try}/{$attempts} CURL Error: " . $r['error']);
    } elseif ($response_xml === false || $response_xml === '') {
        $last_reason = 'пустой ответ';
        error_log("EISSD try {$try}/{$attempts}: пустой ответ, HTTP {$r['http']}");
    } else {
        error_log("EISSD try {$try}/{$attempts} HTTP {$r['http']}: " . $response_xml);
        // Внутренняя ошибка сервиса приходит как незакрытый <ConnectionPoss> с <message>,
        // XML при этом невалидный — ловим текст напрямую.
        if (strpos($response_xml, 'Cannot invoke') !== false
            || preg_match('~<ConnectionPoss>\s*<response>[^0]~', $response_xml)) {
            preg_match('~<message>(.*?)</message>~s', $response_xml, $mm);
            $last_reason = 'сервис ЕИССД: ' . (isset($mm[1]) ? mb_substr($mm[1], 0, 120) : 'внутренняя ошибка');
        } else {
            libxml_use_internal_errors(true);
            $parsed = simplexml_load_string($response_xml);
            if ($parsed === false) {
                $last_reason = 'некорректный XML в ответе';
            } else {
                $api_code = '1';
                $api_msg = '';
                if (isset($parsed->Response))      $api_code = (string)$parsed->Response;
                elseif (isset($parsed->response))  $api_code = (string)$parsed->response;
                if (isset($parsed->Message))       $api_msg = (string)$parsed->Message;
                elseif (isset($parsed->message))   $api_msg = (string)$parsed->message;

                if ($api_code == '0') {
                    $xml_response = $parsed;   // успех
                    break;
                }
                $last_reason = 'ЕИССД (' . $api_code . '): ' . $api_msg;
            }
        }
    }
    if ($try < $attempts) {
        usleep(1200000); // 1.2 с между попытками
    }
}

if ($xml_response === false) {
    returnJson(
        false,
        'Сервис проверки Ростелекома временно не отвечает. Попробуйте ещё раз через минуту.',
        [],
        array_merge($debug_sent, [
            'attempts' => $attempts,
            'last_reason' => $last_reason,
            'raw_response_snippet' => $last_raw
        ])
    );
}

// 8. СБОР РЕЗУЛЬТАТОВ
$results = [];
$has_availability = false;

// Проверяем наличие блока ConnectionPoss -> ConnectionPos
if (isset($xml_response->ConnectionPoss->ConnectionPos)) {
    // Получаем объект или список объектов
    $positionsObj = $xml_response->ConnectionPoss->ConnectionPos;
    
    // Явно приводим к массиву. 
    // Если элемент один, (array) создаст массив из одного элемента.
    // Если их много, SimpleXML обычно позволяет итерировать их напрямую, 
    // но приведение к массиву часто помогает стандартизировать доступ.
    $positions = [];
    
    // Надежный способ перебора всех элементов ConnectionPos
    foreach ($positionsObj as $pos) {
        $positions[] = $pos;
    }

    // Теперь проходим по полученному массиву $positions
    foreach ($positions as $pos) {
        // Безопасное получение значений
        $tech_name = isset($pos->TechName) ? (string)$pos->TechName : 'Unknown';
        $res_code  = isset($pos->Res) ? (string)$pos->Res : 'N';
        $max_speed = isset($pos->MaxSpeed) ? (string)$pos->MaxSpeed : '';
        $descr     = isset($pos->Descr) ? (string)$pos->Descr : '';
        $plan_date = isset($pos->PlanDate) ? (string)$pos->PlanDate : '';

        $status_text = '';
        $is_available = false;

        switch ($res_code) {
            case 'Y':
                $status_text = 'Подключение возможно';
                $is_available = true;
                $has_availability = true;
                break;
            case 'N':
                $status_text = 'Нет технической возможности';
                break;
            case 'U':
                $status_text = 'Требуется ручная проверка';
                break;
            case 'P':
                $status_text = 'Планируется подключение';
                break;
            case 'E':
                $status_text = 'Абонент уже существует';
                break;
            default:
                $status_text = 'Статус: ' . $res_code;
        }

        $results[] = [
            'technology' => $tech_name,
            'available' => $is_available,
            'status' => $status_text,
            'speed' => $max_speed ? $max_speed . ' Кбит/с' : '-',
            'comment' => $descr
        ];
    }
    
    // Запишем в лог сколько реально нашли после исправления
    error_log("Final positions count: " . count($results));
}
returnJson(true, 'Проверка выполнена', $results, $debug_sent);
?>