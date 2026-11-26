<?php
session_start();

// Проверка авторизации
if (!isset($_SESSION['chat_admin']) || $_SESSION['chat_admin'] !== true) {
    echo json_encode(['success' => false]);
    exit;
}

$pdo = new PDO('mysql:host=localhost;dbname=i9505596_chat;charset=utf8mb4', 'i9505596_chat', 'Ghblehrb11111+');

$currentSession = $_GET['session'] ?? '';
$lastId = (int)($_GET['last_id'] ?? 0);

$result = ['success' => true, 'messages' => [], 'unread_counts' => []];

// 1. Получаем новые сообщения для текущего открытого чата
if ($currentSession) {
    $stmt = $pdo->prepare("SELECT id, sender, message, created_at FROM chat_messages WHERE session_id = ? AND id > ? ORDER BY id ASC");
    $stmt->execute([$currentSession, $lastId]);
    $result['messages'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Помечаем как прочитанные
    if (!empty($result['messages'])) {
        $lastMsgId = end($result['messages'])['id'];
        $pdo->prepare("UPDATE chat_messages SET is_read = 1 WHERE session_id = ? AND sender = 'client' AND id <= ?")
            ->execute([$currentSession, $lastMsgId]);
    }
}

// 2. Получаем счётчики непрочитанных для всех сессий
$sessions = $pdo->query("SELECT session_id, 
    (SELECT COUNT(*) FROM chat_messages WHERE session_id = chat_sessions.session_id AND sender = 'client' AND is_read = 0) as unread
    FROM chat_sessions WHERE status = 'open'")->fetchAll(PDO::FETCH_ASSOC);

foreach ($sessions as $s) {
    $result['unread_counts'][$s['session_id']] = (int)$s['unread'];
}

echo json_encode($result);