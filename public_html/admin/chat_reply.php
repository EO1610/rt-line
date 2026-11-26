<?php
session_start();
header('Content-Type: application/json');

// Проверка авторизации
if (!isset($_SESSION['chat_admin']) || $_SESSION['chat_admin'] !== true) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$sessionId = $data['session_id'] ?? '';
$message = trim($data['message'] ?? '');

if (!$sessionId || !$message) {
    echo json_encode(['success' => false, 'error' => 'Empty data']);
    exit;
}

try {
    $pdo = new PDO('mysql:host=localhost;dbname=i9505596_chat;charset=utf8mb4', 'i9505596_chat', 'Ghblehrb11111+');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $stmt = $pdo->prepare("INSERT INTO chat_messages (session_id, sender, message) VALUES (?, 'admin', ?)");
    $stmt->execute([$sessionId, $message]);
    
    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>