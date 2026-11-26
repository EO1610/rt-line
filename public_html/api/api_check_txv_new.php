<?php
// api/api_check_txv_new.php - проверка ТхВ по адресу (адрес одной строкой); раунд 42 - с vostok-tarif.store
ini_set('log_errors', 1);
ini_set('error_log', dirname(dirname(__DIR__)) . '/logs/php_errors.log');
ini_set('display_errors', 0);
error_reporting(0); 

header('Content-Type: application/json; charset=utf-8');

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

// 1. Читаем JSON из тела POST-запроса
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    returnJson(false, 'Неверный формат запроса. Ожидается JSON.', [], ['raw_input' => file_get_contents('php://input')]);
}

$region_code   = trim($input['region_id'] ?? '');
$eissd_city_id = trim($input['city_id'] ?? '');
$eissd_st_id   = trim($input['street_id'] ?? '');
$eissd_house_id= trim($input['house_id'] ?? '');
$flat          = trim($input['flat'] ?? '0');

// 2. Валидация (мы доверяем этим ID, так как они взяты из актуального индекса ЕИССД)
if (empty($eissd_house_id) || empty($eissd_st_id) || empty($region_code)) {
    returnJson(false, 'Не переданы обязательные параметры адреса (house_id, street_id или region_id).', [], ['received' => $input]);
}

// 3. Формирование XML по протоколу ЕИССД v3.0
$current_date = date('Y-m-d\TH:i:sP');
$id_request = rand(100000, 999999);

$xml_data = '<?xml version="1.0" encoding="UTF-8"?>
<CheckConnectionPossibilityAgent>
    <RegionId>' . htmlspecialchars($region_code) . '</RegionId>
    <CityId>' . htmlspecialchars($eissd_city_id) . '</CityId>
    <StreetId>' . htmlspecialchars($eissd_st_id) . '</StreetId>
    <HouseId>' . htmlspecialchars($eissd_house_id) . '</HouseId>
    <Flat>' . htmlspecialchars($flat) . '</Flat>
    <TypeAdrId>0</TypeAdrId>
    <SvcClassIds>
        <SvcClassId>2</SvcClassId>
    </SvcClassIds>
</CheckConnectionPossibilityAgent>';

$debug_sent = [
    'region_code' => $region_code,
    'city_id' => $eissd_city_id,
    'street_id' => $eissd_st_id,
    'house_id' => $eissd_house_id,
    'flat' => $flat
];

// 4. Отправка запроса в ЕИССД (с 3 попытками, как в вашем исходном коде)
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

for ($try = 1; $try <= $attempts; $try++) {
    $r = eissdRequest($api_url, $xml_data, $cert_path, $key_path);
    $response_xml = $r['body'];

    if ($r['error']) {
        $last_reason = 'CURL Error: ' . $r['error'];
        error_log("EISSD try {$try}/{$attempts} CURL Error: " . $r['error']);
    } elseif (empty($response_xml)) {
        $last_reason = 'Пустой ответ от ЕИССД';
        error_log("EISSD try {$try}/{$attempts}: пустой ответ, HTTP {$r['http']}");
    } else {
        // Проверка на внутреннюю ошибку Java-сервиса ЕИССД
        if (strpos($response_xml, 'Cannot invoke') !== false || preg_match('~<ConnectionPoss>\s*<response>[^0]~', $response_xml)) {
            preg_match('~<message>(.*?)</message>~s', $response_xml, $mm);
            $last_reason = 'Внутренняя ошибка ЕИССД: ' . (isset($mm[1]) ? mb_substr($mm[1], 0, 120) : 'unknown');
        } else {
            libxml_use_internal_errors(true);
            $parsed = simplexml_load_string($response_xml);
            if ($parsed === false) {
                $last_reason = 'Некорректный XML в ответе';
            } else {
                $api_code = '1';
                $api_msg = '';
                if (isset($parsed->Response))      $api_code = (string)$parsed->Response;
                elseif (isset($parsed->response))  $api_code = (string)$parsed->response;
                
                if (isset($parsed->Message))       $api_msg = (string)$parsed->Message;
                elseif (isset($parsed->message))   $api_msg = (string)$parsed->message;

                if ($api_code == '0') {
                    $xml_response = $parsed; // Успех
                    break;
                }
                $last_reason = 'ЕИССД вернул ошибку (' . $api_code . '): ' . $api_msg;
            }
        }
    }
    
    if ($try < $attempts && !$xml_response) {
        usleep(1200000); // 1.2 сек между попытками
    }
}

if ($xml_response === false) {
    returnJson(false, 'Сервис проверки временно не отвечает. Попробуйте через минуту.', [], array_merge($debug_sent, ['last_reason' => $last_reason]));
}

// 5. Парсинг успешного ответа
$results = [];
if (isset($xml_response->ConnectionPoss->ConnectionPos)) {
    $positionsObj = $xml_response->ConnectionPoss->ConnectionPos;
    $positions = [];
    foreach ($positionsObj as $pos) {
        $positions[] = $pos;
    }

    foreach ($positions as $pos) {
        $tech_name = isset($pos->TechName) ? (string)$pos->TechName : 'Unknown';
        $res_code  = isset($pos->Res) ? (string)$pos->Res : 'N';
        $max_speed = isset($pos->MaxSpeed) ? (string)$pos->MaxSpeed : '';
        $descr     = isset($pos->Descr) ? (string)$pos->Descr : '';

        $status_text = 'Неизвестно';
        $is_available = false;

        switch ($res_code) {
            case 'Y': $status_text = 'Подключение возможно'; $is_available = true; break;
            case 'N': $status_text = 'Нет технической возможности'; break;
            case 'U': $status_text = 'Требуется ручная проверка'; break;
            case 'P': $status_text = 'Планируется подключение'; break;
            case 'E': $status_text = 'Абонент уже существует'; break;
        }

        $results[] = [
            'technology' => $tech_name,
            'available' => $is_available,
            'status' => $status_text,
            'speed' => $max_speed ? $max_speed . ' Кбит/с' : '-',
            'comment' => $descr
        ];
    }
}

returnJson(true, 'Проверка выполнена успешно', $results, $debug_sent);