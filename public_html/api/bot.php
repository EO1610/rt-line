<?php
// Включаем отображение ошибок только для логирования, на экран не выводим
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', dirname(dirname(__DIR__)) . '/logs/bot_errors.log');   // Раунд 42: журнал - ~/rt-line.ru/logs/ (вне public_html)
error_reporting(E_ALL);

// Подключаем PHPMailer (Пути для хостинга Beget)
require dirname(dirname(__DIR__)) . '/lib/phpmailer/src/Exception.php';
require dirname(dirname(__DIR__)) . '/lib/phpmailer/src/PHPMailer.php';
require dirname(dirname(__DIR__)) . '/lib/phpmailer/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

session_start();

// === ФУНКЦИЯ ДЛЯ JSON ОТВЕТОВ ===
function sendJsonResponse($success, $message, $data = []) {// === ВАЛИДАЦИЯ ПОЛЕЙ ===

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// === ФУНКЦИЯ ОТПРАВКИ EMAIL ===
function sendEmailNotification($application, $is_duplicate) {
    $smtp_host = 'smtp.beget.com';
    $smtp_port = 2525; 
    $smtp_user = 'manager@rt-line.ru';
    $smtp_pass = 'Ghblehrb11111+';
    
    try {
        $mail = new PHPMailer(true);
        
        $mail->isSMTP();
        $mail->Host       = $smtp_host;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp_user;
        $mail->Password   = $smtp_pass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $smtp_port;
        $mail->CharSet    = 'UTF-8';
        
        $mail->setFrom($smtp_user, 'Заявка с сайта rt-line.ru');
        $mail->addAddress('manager@vostok-tarif.ru');
        
        $subject = $is_duplicate ? '⚠️ ПОВТОРНАЯ заявка на подключение | rt-line.ru' : '🎯 НОВАЯ заявка на подключение | rt-line.ru';
        $mail->Subject = $subject;
        
        $data = $application['data'];
        $full_name = $data['full_name'];
        $phone = $data['phone'];
        $phone_clean = $data['phone_clean'];
        $tariff_name = $data['tariff_name'] ?? 'Не указан';
        $tariff_price = $data['tariff_price'] ?? '';
        
        // Форматирование телефона
        $formatted_phone = '';
        if (strlen($phone_clean) == 10) {
            $formatted_phone = $phone_clean;
        } else {
            $formatted_phone = $phone;
        }
        
        $headerColor = $is_duplicate ? '#ff9800' : '#4CAF50';
        $headerText = $is_duplicate ? '⚠️ ПОВТОРНАЯ ЗАЯВКА НА ПОДКЛЮЧЕНИЕ' : '🎯 НОВАЯ ЗАЯВКА НА ПОДКЛЮЧЕНИЕ';
        
        $html = "
        
<html>
    <head>
        <meta charset='utf-8'>
        </head>
        <body style='font-family: Arial, sans-serif;'>
            <div style='max-width:600px; margin:0 auto; border:1px solid #ddd;'>
                <div style='background:$headerColor; color:white; padding:20px; text-align:center;'>
                    <h2 style='margin:0;'>$headerText</h2>
                    <p style='margin:5px 0 0 0;'>".date('d.m.Y H:i:s')."</p>
                </div>
                <div style='padding:20px;'>
                    <p>
                        <strong>👤 ФИО:</strong> $full_name
                    </p>
                    <p>
                        <strong>📞 Телефон:</strong> $formatted_phone
                    </p>";
        
                if (!empty($data['additional_phone'])) {
                    $add_clean = $data['additional_phone_clean'] ?? '';
                    $add_fmt = '';
                    if (strlen($add_clean) == 10) {
                        $add_fmt = $add_clean;
                    } else {
                        $add_fmt = $data['additional_phone'];
                    }
            $html .= "
                    <p>
                        <strong>📱 Доп. телефон:</strong> $add_fmt
                    </p>";
        }
        
        $html .= "
                    <p>
                        <strong>📍 Регион:</strong> {$data['region']}
                    </p>
                    <p>
                        <strong>🏠 Адрес подключения:</strong> {$data['address']}
                    </p>
                    <p>
                        <strong>📦 Квартира/офис:</strong> {$data['apartment']}
                    </p>
                    <p>
                        <strong>📋 Выбранный тариф:</strong> {$data['tariff_name']}
                    </p>";
        
        if (!empty($data['tariff_price'])) {
            $html .= "
                    <p>
                        <strong>💰 Стоимость:</strong> {$data['tariff_price']}
                    </p>";
        }
        
        if (!empty($data['tariff_speed'])) {
            $html .= "
                    <p>
                        <strong>⚡ Скорость:</strong> {$data['tariff_speed']}
                    </p>";
        }

        // Раунд 42 (клиент 31.10): аренда оборудования из заявки
        $eq = [];
        if (isset($data['router_rent'])) $eq[] = 'роутер - ' . ($data['router_rent'] ? 'аренда' : 'свой');
        if (isset($data['tv_rent'])) $eq[] = 'ТВ-приставка - ' . ($data['tv_rent'] ? 'аренда' : 'своя');
        if ($eq) {
            $html .= "
                    <p>
                        <strong>📡 Оборудование:</strong> " . implode(', ', $eq) . "
                    </p>";
        }
        
        if (!empty($data['connection_date'])) {
            $html .= "
                    <p>
                        <strong>📅 Желаемая дата подключения:</strong> ".date('d.m.Y', strtotime($data['connection_date']))."
                    </p>";
        }
        
        if (!empty($data['connection_time'])) {
            $html .= "
                    <p>
                        <strong>⏰ Желаемое время:</strong> {$data['connection_time']}
                    </p>";
        }
        
        if (!empty($data['comment'])) {
            $html .= "
                    <p>
                        <strong>💬 Комментарий:</strong> ".nl2br(htmlspecialchars($data['comment']))."
                    </p>";
        }
        
        $html .= "
                    <p>
                        <strong>🆔 ID заявки:</strong> {$application['id']}
                    </p>
                    <div style='background:#f9f9f9; padding:15px; margin-top:20px; border-radius:5px;'>
                        <h4 style='margin-top:0;'>⚡️ Быстрые действия:</h4>
                        <a href='tel:+7$phone_clean' style='color:#4CAF50; text-decoration:none; margin-right:10px;'>📞 Позвонить</a>
                        <a href='https://wa.me/7$phone_clean' style='color:#25D366; text-decoration:none; margin-right:10px;'>💬 WhatsApp</a>
                        <a href='https://yandex.ru/maps/?text=".urlencode($data['address'])."' style='color:#FC3F1D; text-decoration:none;'>📍 Карты</a>
                    </div>
                </div>
                <div style='background:#f1f1f1; padding:10px; text-align:center; font-size:12px; color:#777;'>
                    Заявка на подключение с сайта rt-line.ru
                </div>
            </div>
        </body>
    </html>
        ";
        
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = strip_tags($html);
        
        $mail->send();
        return true;
        
    } catch (Exception $e) {
        error_log("Ошибка отправки email: " . $mail->ErrorInfo);
        return false;
    }
}

// === УСИЛЕННАЯ ПРОВЕРКА НА БОТА ===
$honeypot_fields = ['name', 'email', 'website', 'hp_phone', 'fax', 'company'];
$bot_detected = false;

// Проверка всех полей-ловушек
foreach ($honeypot_fields as $field) {
    if (!empty($_POST[$field])) {
        $bot_detected = true;
        error_log("Бот обнаружен: поле $field заполнено значением: " . $_POST[$field]);
        break;
    }
}

// Проверка времени заполнения формы
$load_time = isset($_POST['form_loaded_time']) ? intval($_POST['form_loaded_time']) : 0;
$submit_time = isset($_POST['form_submit_time']) ? intval($_POST['form_submit_time']) : 0;

if ($load_time > 0 && $submit_time > 0) {
    $time_diff = $submit_time - $load_time;
    if ($time_diff< 3) {
        $bot_detected = true;
        error_log("Бот обнаружен: слишком быстрое заполнение формы ({$time_diff} сек)");
    }
}

if ($bot_detected) {
    $bot_log = dirname(dirname(__DIR__)) . '/logs/bot_attempts.txt';
    $bot_data = "====== " . date('Y-m-d H:i:s') . " ======\n";
    $bot_data .= "IP: " . ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR']) . "\n";
    $bot_data .= "User-Agent: " . ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown') . "\n";
    $bot_data .= "Заполненные поля: " . print_r($_POST, true) . "\n\n";
    file_put_contents($bot_log, $bot_data, FILE_APPEND);
    
    sendJsonResponse(true, 'Заявка принята', ['is_bot' => true]);
}

// Файлы для хранения
// Раунд 42: заявки rt-line.ru - свой файл вне public_html (сайт не видит файлы vostok-tarif.store); CRM забирает его раз в минуту
$json_file = dirname(dirname(__DIR__)) . '/orders/applications.json';

// Читаем существующие заявки
$applications = [];
if (file_exists($json_file)) {
    $content = file_get_contents($json_file);
    $applications = json_decode($content, true);
    if (!is_array($applications)) $applications = [];
}

// === ПРОВЕРКА ДУБЛИКАТОВ ===
function checkForDuplicates($applications, $formData) {
    if (!is_array($applications) || empty($applications)) return false;
    
    $cleanPhone = function($p) { return preg_replace('/[^0-9]/', '', $p); };
    
    $curPhone = $cleanPhone($formData['phone'] ?? '');
    $curAddPhone = !empty($formData['additionalPhone']) ? $cleanPhone($formData['additionalPhone']) : '';
    $curName = trim(($formData['lastName'] ?? '') . ' ' . ($formData['firstName'] ?? '') . ' ' . ($formData['middleName'] ?? ''));
    
    // Извлекаем город и улицу из адреса
    $addrParts = explode(',', $formData['address'] ?? '');
    $curCity = trim($addrParts[0] ?? '');
    $curStreet = isset($addrParts[1]) ? trim(str_replace(['ул.', 'улица'], '', $addrParts[1])) : '';

    $duplicates = [];
    
    foreach ($applications as $app) {
        if (!isset($app['data']['phone_clean'])) continue;
        
        $appPhone = $app['data']['phone_clean'] ?? '';
        $appAddPhone = $app['data']['additional_phone_clean'] ?? '';
        $appName = $app['data']['full_name'] ?? '';
        
        $appAddrParts = explode(',', $app['data']['address'] ?? '');
        $appCity = trim($appAddrParts[0] ?? '');
        $appStreet = isset($appAddrParts[1]) ? trim(str_replace(['ул.', 'улица'], '', $appAddrParts[1])) : '';
        
        $reason = '';
        
        if ($appPhone === $curPhone) {
            $reason = 'Совпадение основного телефона';
        } elseif (!empty($curAddPhone) && $appPhone === $curAddPhone) {
            $reason = 'Доп. телефон совпадает с основным в другой заявке';
        } elseif (!empty($curAddPhone) && !empty($appAddPhone) && $appAddPhone === $curAddPhone) {
            $reason = 'Совпадение доп. телефона';
        } elseif ($appName === $curName && $appCity === $curCity && $appStreet === $curStreet) {
            $reason = 'Совпадение ФИО и адреса';
        }
        
        if ($reason) {
            $app['duplicate_reason'] = $reason;
            $duplicates[] = $app;
        }
    }
    
    return !empty($duplicates) ? $duplicates : false;
}

// === ВАЛИДАЦИЯ ПОЛЕЙ ===
$required = ['lastName', 'firstName', 'phone', 'region', 'city', 'street', 'house', 'tariff_name'];
foreach ($required as $field) {
    if (empty($_POST[$field])) $missing[] = $field;
}
if (empty($_POST['privacyConsent'])) $missing[] = 'Согласие на обработку данных';

if (!empty($missing)) {
    sendJsonResponse(false, 'Заполните обязательные поля: ' . implode(', ', $missing));
}

// Проверка дубликатов перед сохранением
$duplicates = checkForDuplicates($applications, $_POST);
$is_duplicate_flag = !empty($duplicates);

if ($is_duplicate_flag && empty($_POST['is_duplicate_confirm'])) {
    $_SESSION['form_data'] = $_POST;
    $_SESSION['duplicates'] = $duplicates;
    sendJsonResponse(false, 'Найдена похожая заявка!', [
        'requires_confirmation' => true,
        'duplicates_count' => count($duplicates)
    ]);
}

// Если пользователь подтвердил дубликат
if (!empty($_POST['is_duplicate_confirm']) && $_POST['is_duplicate_confirm'] === '1') {
    if (strlen(trim($_POST['comment'] ?? '')) < 5) {
        sendJsonResponse(false, 'Для повторной заявки необходим комментарий (мин. 5 символов).');
    }
}

// === ПОДГОТОВКА ДАННЫХ ===
$lastName = htmlspecialchars($_POST['lastName']);
$firstName = htmlspecialchars($_POST['firstName']);
$middleName = htmlspecialchars($_POST['middleName'] ?? '');
$phone = htmlspecialchars($_POST['phone']);
$addPhone = htmlspecialchars($_POST['additionalPhone'] ?? '');
$region_code = htmlspecialchars($_POST['region']);
// Карта код региона → название (двухзначный код КЛАДР). Если в форме пришло
// число — заменяем на читаемое имя; если пришёл текст — оставляем как есть.
$region_map = [
    '01' => 'Республика Адыгея', '02' => 'Республика Башкортостан', '03' => 'Республика Бурятия',
    '04' => 'Республика Алтай', '05' => 'Республика Дагестан', '06' => 'Республика Ингушетия',
    '07' => 'Кабардино-Балкарская Республика', '08' => 'Республика Калмыкия',
    '09' => 'Карачаево-Черкесская Республика', '10' => 'Республика Карелия',
    '11' => 'Республика Коми', '12' => 'Республика Марий Эл', '13' => 'Республика Мордовия',
    '14' => 'Республика Саха (Якутия)', '15' => 'Республика Северная Осетия-Алания',
    '16' => 'Республика Татарстан', '17' => 'Республика Тыва', '18' => 'Удмуртская Республика',
    '19' => 'Республика Хакасия', '20' => 'Чеченская Республика', '21' => 'Чувашская Республика',
    '22' => 'Алтайский край', '23' => 'Краснодарский край', '24' => 'Красноярский край',
    '25' => 'Приморский край', '26' => 'Ставропольский край', '27' => 'Хабаровский край',
    '28' => 'Амурская область', '29' => 'Архангельская область', '30' => 'Астраханская область',
    '31' => 'Белгородская область', '32' => 'Брянская область', '33' => 'Владимирская область',
    '34' => 'Волгоградская область', '35' => 'Вологодская область', '36' => 'Воронежская область',
    '37' => 'Ивановская область', '38' => 'Иркутская область', '39' => 'Калининградская область',
    '40' => 'Калужская область', '41' => 'Камчатский край', '42' => 'Кемеровская область',
    '43' => 'Кировская область', '44' => 'Костромская область', '45' => 'Курганская область',
    '46' => 'Курская область', '47' => 'Ленинградская область', '48' => 'Липецкая область',
    '49' => 'Магаданская область', '50' => 'Московская область', '51' => 'Мурманская область',
    '52' => 'Нижегородская область', '53' => 'Новгородская область', '54' => 'Новосибирская область',
    '55' => 'Омская область', '56' => 'Оренбургская область', '57' => 'Орловская область',
    '58' => 'Пензенская область', '59' => 'Пермский край', '60' => 'Псковская область',
    '61' => 'Ростовская область', '62' => 'Рязанская область', '63' => 'Самарская область',
    '64' => 'Саратовская область', '65' => 'Сахалинская область', '66' => 'Свердловская область',
    '67' => 'Смоленская область', '68' => 'Тамбовская область', '69' => 'Тверская область',
    '70' => 'Томская область', '71' => 'Тульская область', '72' => 'Тюменская область',
    '73' => 'Ульяновская область', '74' => 'Челябинская область', '75' => 'Забайкальский край',
    '76' => 'Ярославская область', '77' => 'Москва', '78' => 'Санкт-Петербург',
    '79' => 'Еврейская автономная область', '83' => 'Ненецкий автономный округ',
    '86' => 'Ханты-Мансийский автономный округ', '87' => 'Чукотский автономный округ',
    '89' => 'Ямало-Ненецкий автономный округ', '91' => 'Республика Крым', '92' => 'Севастополь'
];
$region = isset($region_map[$region_code]) ? $region_map[$region_code] : $region_code;
$city = htmlspecialchars($_POST['city']);
$street = htmlspecialchars($_POST['street']);
$house = htmlspecialchars($_POST['house']);
$apartment = htmlspecialchars($_POST['apartment'] ?? '');
$tariff_id = htmlspecialchars($_POST['tariff_id']);
$tariff_name = htmlspecialchars($_POST['tariff_name']);
$tariff_price = htmlspecialchars($_POST['tariff_price'] ?? '');
$tariff_speed = htmlspecialchars($_POST['tariff_speed'] ?? '');
$connection_date = $_POST['connection_date'] ?? '';
$connection_time = $_POST['connection_time'] ?? 'any';
$comment = htmlspecialchars($_POST['comment'] ?? '');
// Раунд 42 (клиент 31.10): аренда оборудования из заявки главной: 1 - аренда, 0 - своё; тариф не предлагает и другие формы - null
$eq_router = isset($_POST['equipment_router']) && in_array((string)$_POST['equipment_router'], ['0', '1'], true) ? (int)$_POST['equipment_router'] : null;
$eq_tv = isset($_POST['equipment_stb']) && in_array((string)$_POST['equipment_stb'], ['0', '1'], true) ? (int)$_POST['equipment_stb'] : null;
$is_dup_final = !empty($_POST['is_duplicate_confirm']);

$fullName = trim("$lastName $firstName $middleName");
// Раунд 39: «ул.» - только если у улицы нет своего типа (с поиска адреса приходит «ул. Черняховского», «пр-кт Ленина»)
$streetType = '/^(ул|пр-кт|просп|проспект|пер|переулок|пл|площадь|б-р|бульвар|ш|шоссе|наб|набережная|пр-д|проезд|мкр|мкр-н|'
    . 'микрорайон|туп|тупик|аллея|тракт|кв-л|квартал|линия|тер|территория|снт|днт|днп|сквер|парк|остров)\.?\s/ui';
$address = "$city, " . (preg_match($streetType, $street) ? '' : 'ул. ') . "$street, д. $house";
if (!empty($apartment)) $address .= ", кв. $apartment";

$cleanPhoneFunc = function($p) {
    $c = preg_replace('/[^0-9]/', '', $p);
    if (strlen($c) === 11 && ($c[0] === '7' || $c[0] === '8')) return substr($c, 1);
    if (strlen($c) === 10) return $c;
    return $c;
};

$phoneClean = $cleanPhoneFunc($phone);
$addPhoneClean = !empty($addPhone) ? $cleanPhoneFunc($addPhone) : '';

$timeMap = [
    'morning' => 'утро (9:00-14:00)',
    'day' => 'день (14:00-18:00)',
    'evening' => 'вечер (18:00-22:00)',
    'any' => 'любое время (9:00-18:00)'
];
$connectionTimeText = $timeMap[$connection_time] ?? 'любое время';

$newApp = [
    'id' => uniqid(),
    'date' => date('Y-m-d H:i:s'),
    'type' => 'connection',
    'is_duplicate' => $is_dup_final,
    'data' => [
        'full_name' => $fullName,
        'phone' => $phone,
        'phone_clean' => $phoneClean,
        'additional_phone' => $addPhone,
        'additional_phone_clean' => $addPhoneClean,
        'region' => $region,
        'address' => $address,
        'apartment' => $apartment ?: 'Не указана',
        'tariff_id' => $tariff_id,
        'tariff_name' => $tariff_name,
        'tariff_price' => $tariff_price,
        'tariff_speed' => $tariff_speed,
        'router_rent' => $eq_router,   // Раунд 42: аренда роутера (1/0/null)
        'tv_rent' => $eq_tv,           // Раунд 42: аренда ТВ-приставки (1/0/null)
        'connection_date' => $connection_date ? date('d.m.Y', strtotime($connection_date)) : '',
        'connection_time' => $connectionTimeText,
        'comment' => $comment
    ]
];

// Раунд 42: защита от ботов - заявка = целевое действие (журнал защиты, норма по ClientID); заблокированному не принимаем
require_once dirname(__DIR__) . '/guard/hook.php';
if (!guard_order(html_entity_decode((string)$tariff_name, ENT_QUOTES, 'UTF-8'), (string)$newApp['id'])) {
    sendJsonResponse(false, 'С вашего адреса зафиксирована подозрительная активность, поэтому заявки с него временно не принимаются.');
}
$applications[] = $newApp;
file_put_contents($json_file, json_encode($applications, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

// === TELEGRAM ===
$botToken = '7943685713:AAHvJ95G-WRe3K1A_vFX5qpp67WQccuU3BY';
$chatIds = ['387902659', '920834487'];

$msgType = $is_dup_final ? "⚠️ *ПОВТОРНАЯ ЗАЯВКА НА ПОДКЛЮЧЕНИЕ*" : "🎯 *НОВАЯ ЗАЯВКА НА ПОДКЛЮЧЕНИЕ*";
$message = "$msgType | rt-line.ru\n\n";
$message .= "👤 *Клиент:* $fullName\n";
$message .= "📞 *Телефон:* `$phoneClean`\n";
if (!empty($addPhoneClean)) $message .= "📱 *Доп. тел:* `$addPhoneClean`\n";
$message .= "📍 *Регион:* $region\n";
$message .= "🏠 *Адрес:* $address\n";
$message .= "📦 *Квартира:* " . ($apartment ?: 'Не указана') . "\n";
$message .= "📋 *Тариф:* $tariff_name\n";
if (!empty($tariff_price)) $message .= "💰 *Цена:* $tariff_price\n";
if (!empty($tariff_speed)) $message .= "⚡ *Скорость:* $tariff_speed\n";
if ($eq_router !== null) $message .= "📡 *Роутер:* " . ($eq_router ? 'аренда' : 'свой') . "\n";   // Раунд 42
if ($eq_tv !== null) $message .= "📺 *ТВ-приставка:* " . ($eq_tv ? 'аренда' : 'своя') . "\n";
if (!empty($connection_date)) {
    $message .= "📅 *Желаемая дата:* " . date('d.m.Y', strtotime($connection_date)) . "\n";
    $message .= "⏰ *Время:* $connectionTimeText\n";
}
if (!empty($comment)) $message .= "💬 *Комментарий:* $comment\n";

$message .= "\n🕒 " . date('H:i d.m.Y') . " | ID: {$newApp['id']}\n";
$message .= "\n[📞 Позвонить](tel:+7$phoneClean) | [💬 WhatsApp](https://wa.me/7$phoneClean)";
if (!empty($addPhoneClean)) $message .= " | [Доп. тел](tel:+7$addPhoneClean)";
$message .= " | [📍 Карта](https://yandex.ru/maps/?text=" . urlencode($address) . ")";

foreach ($chatIds as $chatId) {
    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $data = ['chat_id' => $chatId, 'text' => $message, 'parse_mode' => 'Markdown'];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_exec($ch);
    curl_close($ch);
    usleep(300000);
}

// === EMAIL ===
$emailSent = sendEmailNotification($newApp, $is_dup_final);

// Очистка сессии
unset($_SESSION['form_data'], $_SESSION['duplicates']);

sendJsonResponse(true, 'Заявка на подключение успешно отправлена!', [
    'id' => $newApp['id'],
    'email_sent' => $emailSent
]);
?>