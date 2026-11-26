<?php
// Разрешаем кросс-доменные запросы (если виджет и API на одном домене, это не помешает)
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Content-Type: application/json; charset=utf-8');

// 1. Валидация входных данных
$sessionId = $_GET['session_id'] ?? '';
$lastId = isset($_GET['last_id']) ? (int)$_GET['last_id'] : 0;

// Простая проверка: session_id должен быть строкой из букв и цифр
if (empty($sessionId) || !preg_match('/^[a-zA-Z0-9_]+$/', $sessionId)) {
    echo json_encode(['success' => false, 'messages' => []]);
    exit;
}

$dbHost = 'localhost';
$dbName = 'i9505596_chat';
$dbUser = 'i9505596_chat';
$dbPass = 'Ghblehrb11111+'; 

try {
    $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    // В продакшене ошибки БД нельзя показывать клиенту
    error_log("Chat Poll DB Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'messages' => [], 'error' => 'DB connection failed']);
    exit;
}

// 3. Получение новых сообщений
try {
    $stmt = $pdo->prepare("
        SELECT id, sender, message, created_at 
        FROM chat_messages 
        WHERE session_id = ? AND id > ? 
        ORDER BY id ASC
    ");
    $stmt->execute([$sessionId, $lastId]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 4. Помечаем сообщения админа как прочитанные (ТОЛЬКО если есть новые сообщения)
    // Это экономит ресурсы сервера, избегая пустых UPDATE-запросов каждые 4 секунды
    if (!empty($messages)) {
        $lastMsgId = (int)end($messages)['id'];
        
        $updateStmt = $pdo->prepare("
            UPDATE chat_messages 
            SET is_read = 1 
            WHERE session_id = ? 
              AND sender = 'admin' 
              AND is_read = 0 
              AND id <= ?
        ");
        $updateStmt->execute([$sessionId, $lastMsgId]);
    }

    // 5. Возвращаем результат
    echo json_encode([
        'success' => true,
        'messages' => $messages
    ]);

} catch (PDOException $e) {
    error_log("Chat Poll Query Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'messages' => [], 'error' => 'Query failed']);
}
?>