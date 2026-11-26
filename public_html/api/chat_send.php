<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

// 1. ИНИЦИАЛИЗАЦИЯ И ЗАЩИТА ОТ ФРОДА
$dbHost = 'localhost';
$dbName = 'i9505596_chat';
$dbUser = 'i9505596_chat';
$dbPass = 'Ghblehrb11111+';

try {
    $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => 'DB connection failed']);
    exit;
}

// Загружаем входящие данные POST-запроса
$data          = json_decode(file_get_contents('php://input'), true);
$sessionId     = $data['session_id']     ?? '';
$message       = trim($data['message']   ?? '');
$sender        = $data['sender']         ?? 'client'; // 'client' или 'admin'
// Раунд 42: «от оператора» - только после входа на странице оператора (admin/chat.php, та же сессия PHP); без входа
// посетитель присылал sender=admin - и в его чате появлялось сообщение «от оператора»
if ($sender !== 'client') {
    $isOperator = false;
    if (isset($_COOKIE[session_name()])) {
        session_start();
        $isOperator = ($_SESSION['chat_admin'] ?? false) === true;
        session_write_close();
    }
    if (!$isOperator) $sender = 'client';
}
$visitorName   = $data['visitor_name']   ?? '';
$visitorPhone  = $data['visitor_phone']  ?? '';

if (!$sessionId || !$message || !preg_match('/^[a-zA-Z0-9_]{1,64}$/', (string)$sessionId)) {   // Раунд 42: номер чата - как в chat_poll.php
    echo json_encode(['success' => false, 'error' => 'empty']);
    exit;
}

// Тотальная блокировка спама на входе
if ($sender === 'client'
    && (preg_match('/^[a-zA-Z0-9]{15,}$/', $message)
        || preg_match('/(http|https):\/\/[^\s]+/i', $message))
) {
    echo json_encode(['success' => false, 'error' => 'Blocked by spam filter']);
    exit;
}

// Создаём сессию, если её нет (обновляем имя/телефон при повторе)
$stmt = $pdo->prepare(
    "INSERT INTO chat_sessions (session_id, visitor_name, visitor_phone)
     VALUES (?, ?, ?)
     ON DUPLICATE KEY UPDATE
        visitor_name  = IF(VALUES(visitor_name)  <> '', VALUES(visitor_name),  visitor_name),
        visitor_phone = IF(VALUES(visitor_phone) <> '', VALUES(visitor_phone), visitor_phone)"
);
$stmt->execute([$sessionId, $visitorName, $visitorPhone]);

// Проверяем текущий статус сессии
$statusStmt = $pdo->prepare("SELECT is_human_handling FROM chat_sessions WHERE session_id = ?");
$statusStmt->execute([$sessionId]);
$isHumanHandling = (int)$statusStmt->fetchColumn();

// Сохраняем входящее сообщение
$stmt = $pdo->prepare("INSERT INTO chat_messages (session_id, sender, message) VALUES (?, ?, ?)");
$stmt->execute([$sessionId, $sender, $message]);

// НАСТРОЙКИ УВЕДОМЛЕНИЙ ТЕЛЕГРАМ
$tgToken  = '7943685713:AAHvJ95G-WRe3K1A_vFX5qpp67WQccuU3BY';
$chatIds  = ['387902659', '920834487'];

/**
 * Отправка сообщения в Telegram всем операторам.
 */
function sendTelegram($tgToken, array $chatIds, string $text): void
{
    foreach ($chatIds as $chatId) {
        $url = "https://api.telegram.org/bot{$tgToken}/sendMessage?chat_id={$chatId}"
             . "&text=" . urlencode($text)
             . "&parse_mode=Markdown";
        @file_get_contents($url);
    }
}

// 2. СЦЕНАРИЙ А: ОТВЕЧАЕТ ЖИВОЙ ОПЕРАТОР ИЗ АДМИНКИ
if ($sender === 'admin') {
    // Включаем режим ручного контроля
    $updateSession = $pdo->prepare("UPDATE chat_sessions SET is_human_handling = 1 WHERE session_id = ?");
    $updateSession->execute([$sessionId]);

    // Находим последний вопрос клиента
    $lastClientStmt = $pdo->prepare(
        "SELECT message FROM chat_messages
         WHERE session_id = ? AND sender = 'client'
         ORDER BY id DESC LIMIT 1"
    );
    $lastClientStmt->execute([$sessionId]);
    $lastQuestion = $lastClientStmt->fetchColumn();

    if ($lastQuestion) {
        // Журнал обучения "вопрос-ответ"
        $logStmt = $pdo->prepare(
            "INSERT INTO ai_learning_logs (session_id, client_question, operator_answer)
             VALUES (?, ?, ?)"
        );
        $logStmt->execute([$sessionId, $lastQuestion, $message]);
    }

    echo json_encode(['success' => true]);
    exit;
}

// 3. СЦЕНАРИЙ Б: КЛИЕНТ
if ($sender === 'client') {

    // Мгновенный автоответ по номеру договора (9 или 12 цифр) — без траты токенов ИИ
    if (preg_match('/\b\d{9}\b|\b\d{12}\b/', $message)) {
        $autoReply = "Здравствуйте! Я вижу, что вы указали номер договора. "
                   . "Поскольку мы являемся официальным партнерским центром по подключению новых абонентов, "
                   . "у нас нет технического доступа к действующей абонентской базе. "
                   . "Для решения любых вопросов по вашему текущему договору, пожалуйста, свяжитесь напрямую "
                   . "с поддержкой Ростелекома по бесплатному номеру 8 (800) 100-08-00.";

        $insertAdmin = $pdo->prepare(
            "INSERT INTO chat_messages (session_id, sender, message) VALUES (?, 'admin', ?)"
        );
        $insertAdmin->execute([$sessionId, $autoReply]);

        echo json_encode(['success' => true]);
        exit;
    }

    // Если диалог уже ведёт человек — ИИ не отвечает
    if ($isHumanHandling === 1) {
        echo json_encode(['success' => true]);
        exit;
    }

    // Уведомление в Telegram — только на первое сообщение клиента в сессии
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM chat_messages WHERE session_id = ? AND sender = 'client'"
    );
    $countStmt->execute([$sessionId]);
    $msgCount = (int)$countStmt->fetchColumn();

    if ($msgCount === 1) {
        $tgText = "💬 *Новый чат на сайте rt-line.ru!*\n\n"
                . "ID: `{$sessionId}`\n"
                . "Имя: "     . ($visitorName  ?: 'не указано') . "\n"
                . "Телефон: " . ($visitorPhone ?: 'не указан')  . "\n"
                . "Сообщение: {$message}\n\n"
                . "[Открыть админку](https://rt-line.ru/admin/chat.php)";

        sendTelegram($tgToken, $chatIds, $tgText);
    }

    // ОБРАЩЕНИЕ К ИИ-АГЕНТУ НА SYNTX.AI
    $syntxToken = 'ВАШ_API_КЛЮЧ_SYNTX_AI';
    $assistantId = 'ID_ВАШЕГО_СОЗДАННОГО_АССИСТЕНТА';

    // История переписки (последние 20 сообщений)
    $historyStmt = $pdo->prepare(
        "SELECT sender, message FROM chat_messages
         WHERE session_id = ?
         ORDER BY id ASC
         LIMIT 20"
    );
    $historyStmt->execute([$sessionId]);
    $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

    $messagesPayload = [];
    foreach ($history as $msg) {
        $role = ($msg['sender'] === 'admin') ? 'assistant' : 'user';
        $messagesPayload[] = ['role' => $role, 'content' => $msg['message']];
    }

    $payload = [
        'assistant_id' => $assistantId,
        'messages'     => $messagesPayload,
        'model'        => 'gpt-4.1',
    ];

    $ch = curl_init('https://api.syntx.ai/v1/chat/completions');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $syntxToken,
    ]);

    $response = curl_exec($ch);
    curl_close($ch);

    if ($response) {
        $resData   = json_decode($response, true);
        $aiMessage = $resData['choices'][0]['message']['content'] ?? '';

        if (!empty($aiMessage)) {
            if (strpos($aiMessage, 'TRANSFER_TO_HUMAN') !== false) {
                // Включаем ручной режим
                $updateSession = $pdo->prepare(
                    "UPDATE chat_sessions SET is_human_handling = 1 WHERE session_id = ?"
                );
                $updateSession->execute([$sessionId]);

                // Вежливая заглушка клиенту
                $humanRedirectText = "Секунду, переключаю вас на нашего профильного специалиста "
                                   . "для детальной консультации. Он ответит вам прямо здесь "
                                   . "в течение минуты.";
                $insertAdmin = $pdo->prepare(
                    "INSERT INTO chat_messages (session_id, sender, message) VALUES (?, 'admin', ?)"
                );
                $insertAdmin->execute([$sessionId, $humanRedirectText]);

                // Экстренное уведомление оператору
                $alertText = "🚨 *ВНИМАНИЕ! ИИ-агент просит помощи!*\n\n"
                           . "Клиент на сайте требует вмешательства оператора.\n"
                           . "ID сессии: `{$sessionId}`\n"
                           . "[Войти в диалог](https://rt-line.ru/admin/chat.php)";
                sendTelegram($tgToken, $chatIds, $alertText);
            } else {
                // ИИ справился — сохраняем ответ от имени admin
                $insertAdmin = $pdo->prepare(
                    "INSERT INTO chat_messages (session_id, sender, message) VALUES (?, 'admin', ?)"
                );
                $insertAdmin->execute([$sessionId, $aiMessage]);
            }
        }
    }
}

echo json_encode(['success' => true]);