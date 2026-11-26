<?php
session_start();

// === ЗАЩИТА ПАРОЛЕМ ===
$ADMIN_PASSWORD = 'Ghblehrb88888+';
if (!isset($_SESSION['chat_admin']) || $_SESSION['chat_admin'] !== true) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['password'] ?? '') === $ADMIN_PASSWORD) {
        $_SESSION['chat_admin'] = true;
    } else {
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Вход в чат</title>
        <style>body{font-family:Inter,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:#fafafe;}
        .box{background:#fff;padding:30px;border-radius:14px;box-shadow:0 4px 20px rgba(0,0,0,0.08);width:320px;}
        input{width:100%;padding:10px;border:1px solid #d4c4ff;border-radius:8px;margin:10px 0;box-sizing:border-box;}
        button{width:100%;padding:12px;background:#7c4dff;color:#fff;border:none;border-radius:8px;cursor:pointer;font-weight:600;}
        </style></head><body><div class="box"><h3 style="margin:0 0 10px;">🔐 Вход в админку чата</h3>
        <form method="POST"><input type="password" name="password" placeholder="Пароль" required autofocus><button>Войти</button></form></div></body></html>';
        exit;
    }
}

$pdo = new PDO('mysql:host=localhost;dbname=i9505596_chat;charset=utf8mb4', 'i9505596_chat', 'Ghblehrb11111+');

// Отправка ответа
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply_session'], $_POST['reply_message'])) {
    $stmt = $pdo->prepare("INSERT INTO chat_messages (session_id, sender, message) VALUES (?, 'admin', ?)");
    $stmt->execute([$_POST['reply_session'], $_POST['reply_message']]);
    header("Location: ?session=" . $_POST['reply_session']);
    exit;
}

// Закрытие сессии
if (isset($_GET['close'])) {
    $stmt = $pdo->prepare("UPDATE chat_sessions SET status = 'closed' WHERE session_id = ?");
    $stmt->execute([$_GET['close']]);
    header("Location: chat.php");
    exit;
}

// Выход
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: chat.php");
    exit;
}

$sessions = $pdo->query("SELECT session_id, visitor_name, visitor_phone, status, 
    (SELECT COUNT(*) FROM chat_messages WHERE session_id = chat_sessions.session_id AND sender = 'client' AND is_read = 0) as unread,
    (SELECT created_at FROM chat_messages WHERE session_id = chat_sessions.session_id ORDER BY id DESC LIMIT 1) as last_msg
    FROM chat_sessions ORDER BY last_msg DESC")->fetchAll(PDO::FETCH_ASSOC);

$currentSession = $_GET['session'] ?? null;
$messages = [];
if ($currentSession) {
    $stmt = $pdo->prepare("SELECT * FROM chat_messages WHERE session_id = ? ORDER BY id ASC");
    $stmt->execute([$currentSession]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pdo->prepare("UPDATE chat_messages SET is_read = 1 WHERE session_id = ? AND sender = 'client'")->execute([$currentSession]);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<title>Админка чата — Vostok Tarif</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
* { box-sizing: border-box; }
body { font-family: 'Inter', sans-serif; margin: 0; display: flex; height: 100vh; background: #f0ebff; }
.sidebar { width: 320px; background: #fff; border-right: 1px solid #e4d6ff; overflow-y: auto; display: flex; flex-direction: column; }
.sidebar-header { padding: 16px; border-bottom: 1px solid #e4d6ff; display: flex; justify-content: space-between; align-items: center; }
.sidebar-header h3 { margin: 0; font-size: 16px; color: #1f1235; }
.sidebar-header a { color: #7c4dff; text-decoration: none; font-size: 13px; }
.session-item { padding: 14px 16px; border-bottom: 1px solid #f0ebff; cursor: pointer; position: relative; transition: background 0.15s; }
.session-item:hover { background: #fafafe; }
.session-item.active { background: #f0ebff; border-left: 3px solid #7c4dff; }
.session-item .name { font-weight: 600; font-size: 14px; color: #1f1235; }
.session-item .meta { font-size: 12px; color: #8a7aa8; margin-top: 3px; }
.session-item .time { font-size: 11px; color: #8a7aa8; margin-top: 4px; }
.unread-badge { position: absolute; right: 14px; top: 14px; background: #ff4d8d; color: #fff; border-radius: 10px; padding: 2px 8px; font-size: 11px; font-weight: 700; }
.status-closed { opacity: 0.5; }
.main { flex: 1; display: flex; flex-direction: column; }
.chat-header { padding: 14px 20px; background: #fff; border-bottom: 1px solid #e4d6ff; display: flex; justify-content: space-between; align-items: center; }
.chat-header h3 { margin: 0; font-size: 15px; color: #1f1235; }
.chat-header a { color: #ff4d8d; text-decoration: none; font-size: 13px; margin-left: 14px; }
.chat-area { flex: 1; overflow-y: auto; padding: 20px; background: #fafafe; }
.msg { margin-bottom: 12px; max-width: 70%; padding: 10px 14px; border-radius: 14px; font-size: 14px; line-height: 1.45; }
.msg.client { background: #7c4dff; color: #fff; margin-left: auto; border-bottom-right-radius: 4px; }
.msg.admin { background: #fff; color: #1f1235; border: 1px solid #e4d6ff; border-bottom-left-radius: 4px; }
.msg .time { font-size: 11px; opacity: 0.7; margin-top: 4px; }
.reply-form { padding: 14px 20px; background: #fff; border-top: 1px solid #e4d6ff; display: flex; gap: 10px; }
.reply-form input { flex: 1; padding: 12px; border: 1px solid #d4c4ff; border-radius: 10px; font-size: 14px; outline: none; font-family: inherit; }
.reply-form input:focus { border-color: #7c4dff; }
.reply-form button { padding: 12px 24px; background: #7c4dff; color: #fff; border: none; border-radius: 10px; cursor: pointer; font-weight: 600; font-family: inherit; }
.empty { text-align: center; color: #8a7aa8; margin-top: 100px; }
/* Статусы сессий */
.session-item { transition: all 0.2s; border-left: 3px solid transparent; }
.session-active { 
    background: #f0fff4; 
    border-left-color: #28a745 !important;
}
.session-waiting { 
    background: #fffef0; 
    border-left-color: #ffc107 !important;
}
.session-idle { 
    background: #fff5f5; 
    border-left-color: #dc3545 !important;
    opacity: 0.7;
}
.session-closed { 
    background: #f8f9fa; 
    border-left-color: #6c757d !important;
    opacity: 0.5;
}
.session-item:hover { background: #fafafe !important; opacity: 1 !important; }
.session-item.active { 
    background: #f0ebff !important; 
    border-left-color: #7c4dff !important;
    opacity: 1 !important;
}
</style>
</head>
<body>
<!-- === САЙДБАР С ВИЗУАЛЬНЫМИ СТАТУСАМИ === -->
<div class="sidebar">
    <div class="sidebar-header">
        <h3>💬 Чаты</h3>
        <div style="display:flex;gap:8px;align-items:center;">
            <a href="?logout=1" style="font-size:12px;">Выйти</a>
            <span id="sidebarClock" style="font-size:11px;color:#8a7aa8;"></span>
        </div>
    </div>
    
    <?php
    // Получаем все сессии с временем последнего сообщения
    $sessions = $pdo->query("
        SELECT cs.session_id, cs.visitor_name, cs.visitor_phone, cs.status,
            (SELECT MAX(created_at) FROM chat_messages WHERE session_id = cs.session_id) as last_msg_time,
            (SELECT COUNT(*) FROM chat_messages WHERE session_id = cs.session_id AND sender = 'client' AND is_read = 0) as unread
        FROM chat_sessions cs
        ORDER BY last_msg_time DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    
    $now = time();
    
    foreach ($sessions as $s):
        // Определяем статус по времени последнего сообщения
        $lastMsgTime = $s['last_msg_time'] ? strtotime($s['last_msg_time']) : 0;
        $minutesAgo = $lastMsgTime > 0 ? round(($now - $lastMsgTime) / 60) : 999;
        
        // Цветовая индикация
        if ($s['status'] === 'closed') {
            $statusClass = 'session-closed';
            $statusIcon = '⚫';
            $statusText = 'Завершена';
        } elseif ($minutesAgo <= 5) {
            $statusClass = 'session-active';
            $statusIcon = '🟢';
            $statusText = 'Активна';
        } elseif ($minutesAgo <= 15) {
            $statusClass = 'session-waiting';
            $statusIcon = '🟡';
            $statusText = "Ожидает ($minutesAgo мин)";
        } else {
            $statusClass = 'session-idle';
            $statusIcon = '🔴';
            $statusText = "Неактивна ($minutesAgo мин)";
        }
        
        // Автозакрытие сессий старше 30 минут
        if ($s['status'] !== 'closed' && $minutesAgo > 30) {
            $pdo->prepare("UPDATE chat_sessions SET status = 'closed' WHERE session_id = ?")
                ->execute([$s['session_id']]);
            $statusClass = 'session-closed';
            $statusIcon = '⚫';
            $statusText = 'Автозавершена';
        }
    ?>
    
    <a href="?session=<?= $s['session_id'] ?>" style="text-decoration:none;color:inherit;">
        <div class="session-item <?= $currentSession === $s['session_id'] ? 'active' : '' ?> <?= $statusClass ?>">
            <div style="display:flex;justify-content:space-between;align-items:center;">
                <div class="name">
                    <?= $statusIcon ?> <?= htmlspecialchars($s['visitor_name'] ?: 'Аноним') ?>
                </div>
                <?php if ($s['unread'] > 0): ?>
                    <span class="unread-badge"><?= $s['unread'] ?></span>
                <?php endif; ?>
            </div>
            <div class="meta"><?= htmlspecialchars($s['visitor_phone'] ?: 'телефон не указан') ?></div>
            <div class="time" style="font-size:11px;color:<?= $s['status'] === 'closed' ? '#aaa' : ($minutesAgo <= 5 ? '#28a745' : '#ff9800') ?>;">
                <?= $s['last_msg_time'] ? date('H:i', $lastMsgTime) : 'нет сообщений' ?> · <?= $statusText ?>
            </div>
        </div>
    </a>
    <?php endforeach; ?>
</div>

<div class="main">
    <?php if ($currentSession): ?>
    <div class="chat-header">
        <h3>
            <?= $statusIcon ?> 
            Чат: <?= htmlspecialchars($s['visitor_name'] ?: 'Аноним') ?>
            <span style="font-size:12px;color:#8a7aa8;margin-left:8px;">
                (<?= $statusText ?>)
            </span>
        </h3>
        <div style="display:flex;gap:8px;">
            <?php if ($s['status'] !== 'closed'): ?>
                <a href="?close=<?= $currentSession ?>" 
                   onclick="return confirm('Завершить сессию? Клиент больше не сможет писать в этот чат.')"
                   style="color:#ff4d8d;text-decoration:none;font-size:13px;padding:6px 12px;background:#fff;border:1px solid #ff4d8d;border-radius:6px;">
                    <i class="fas fa-check-circle"></i> Завершить сессию
                </a>
            <?php else: ?>
                <span style="color:#8a7aa8;font-size:13px;">
                    <i class="fas fa-lock"></i> Сессия завершена
                </span>
            <?php endif; ?>
        </div>
    </div>
        <div class="chat-area">
            <?php foreach ($messages as $m): ?>
                <div class="msg <?= $m['sender'] ?>">
                    <div><?= htmlspecialchars($m['message']) ?></div>
                    <div class="time"><?= $m['created_at'] ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <form class="reply-form" id="replyForm">
            <input type="hidden" name="reply_session" value="<?= $currentSession ?>">
            <input type="text" name="reply_message" placeholder="Введите ответ..." required autofocus>
            <button type="submit"><i class="fas fa-paper-plane"></i> Отправить</button>
        </form>
        <script>setTimeout(() => window.scrollTo(0, document.body.scrollHeight), 50);</script>
    <?php else: ?>
        <div class="empty">Выберите чат слева, чтобы начать общение</div>
    <?php endif; ?>
</div>

<script>
(function() {
    const currentSession = <?= json_encode($currentSession) ?>;
    let lastMessageId = <?= !empty($messages) ? (int)end($messages)['id'] : 0 ?>;
    let isTyping = false;

    // Отслеживаем фокус на поле ввода, чтобы не обновлять сообщения, пока вы печатаете
    const replyInput = document.querySelector('.reply-form input[name="reply_message"]');
    if (replyInput) {
        replyInput.addEventListener('focus', () => isTyping = true);
        replyInput.addEventListener('blur', () => isTyping = false);
    }

    // AJAX-опрос новых сообщений каждые 2 секунды
    async function pollAdminChat() {
        try {
            const res = await fetch('chat_poll_admin.php?session=' + (currentSession || '') + '&last_id=' + lastMessageId);
            const data = await res.json();
            
            if (data.success) {
                // 1. Обновляем счётчики непрочитанных в сайдбаре
                if (data.unread_counts) {
                    Object.keys(data.unread_counts).forEach(sessId => {
                        const item = document.querySelector(`.session-item a[href*="${sessId}"]`);
                        if (item) {
                            let badge = item.querySelector('.unread-badge');
                            if (data.unread_counts[sessId] > 0) {
                                if (!badge) {
                                    badge = document.createElement('span');
                                    badge.className = 'unread-badge';
                                    item.appendChild(badge);
                                }
                                badge.textContent = data.unread_counts[sessId];
                            } else if (badge) {
                                badge.remove();
                            }
                        }
                    });
                }
                
                // 2. Добавляем новые сообщения только если вы НЕ печатаете в этот момент
                if (data.messages && data.messages.length > 0 && !isTyping) {
                    const chatArea = document.querySelector('.chat-area');
                    if (chatArea) {
                        const wasAtBottom = chatArea.scrollHeight - chatArea.scrollTop - chatArea.clientHeight < 50;
                        
                        data.messages.forEach(msg => {
                            const div = document.createElement('div');
                            div.className = 'msg ' + msg.sender;
                            div.innerHTML = '<div>' + msg.message.replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\n/g, '<br>') + '</div><div class="time">' + msg.created_at + '</div>';
                            chatArea.appendChild(div);
                            lastMessageId = Math.max(lastMessageId, parseInt(msg.id));
                        });
                        
                        if (wasAtBottom) {
                            chatArea.scrollTop = chatArea.scrollHeight;
                        }
                    }
                } else if (data.messages && data.messages.length > 0) {
                    lastMessageId = Math.max(lastMessageId, ...data.messages.map(m => parseInt(m.id)));
                }
            }
        } catch (e) {
            console.error('Poll error:', e);
        }
    }

    // Запускаем опрос каждые 2 секунды (оптимально для хостинга)
    setInterval(pollAdminChat, 2000);

    // 3. ОБРАБОТКА ОТПРАВКИ СООБЩЕНИЯ БЕЗ ПЕРЕЗАГРУЗКИ СТРАНИЦЫ
    const replyForm = document.getElementById('replyForm');
    if (replyForm) {
        replyForm.addEventListener('submit', async function(e) {
            e.preventDefault(); // ГЛАВНОЕ: отменяем стандартную перезагрузку страницы!
            
            const input = this.querySelector('input[name="reply_message"]');
            const btn = this.querySelector('button');
            const message = input.value.trim();
            
            if (!message || !currentSession) return;

            // Блокируем кнопку на время отправки
            btn.disabled = true;
            const originalBtnText = btn.innerHTML;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';

            try {
                const res = await fetch('chat_reply.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        session_id: currentSession,
                        message: message
                    })
                });
                const data = await res.json();
                
                if (data.success) {
                    input.value = ''; // Очищаем поле ТОЛЬКО после успешной отправки
                    input.focus();    // Возвращаем фокус в поле, чтобы можно было писать дальше
                    
                    // Принудительно обновляем чат, чтобы сразу увидеть своё сообщение
                    await pollAdminChat(); 
                } else {
                    alert('Ошибка отправки сообщения');
                }
            } catch (err) {
                console.error(err);
                alert('Ошибка сети при отправке');
            } finally {
                btn.disabled = false;
                btn.innerHTML = originalBtnText;
            }
        });
    }
})();

// Часы в шапке
function updateClock() {
    const clock = document.getElementById('sidebarClock');
    if (clock) {
        clock.textContent = new Date().toLocaleTimeString('ru-RU', {hour:'2-digit',minute:'2-digit'});
    }
}
setInterval(updateClock, 1000);
updateClock();
</script>
</body>
</html>