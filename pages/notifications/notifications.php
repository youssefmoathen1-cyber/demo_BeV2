<?php
// pages/notifications/notifications.php
define('APP_ROOT', dirname(__DIR__) . '/..');
define('ACCESS_ALLOWED', true);

require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/includes/helpers.php';

if (!canView('notifications')) {
    echo '<div class="alert alert-danger m-3">ليس لديك صلاحية للوصول إلى هذه الصفحة</div>';
    require_once APP_ROOT . '/includes/footer.php';
    exit;
}

if (!isset($_SESSION['flash'])) $_SESSION['flash'] = [];
$flash_messages = $_SESSION['flash'];
$_SESSION['flash'] = [];
function addFlash($msg, $t = 'success') { $_SESSION['flash'][] = ['msg' => $msg, 'type' => $t]; }

$userId = $_SESSION['user_id'];

function getUserConversations($pdo, $userId) {
    $stmt = $pdo->prepare("
        SELECT c.id, c.title, c.type, c.status, c.created_at,
               COUNT(m.id) as total_messages,
               MAX(m.created_at) as last_message_time,
               (SELECT content FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) as last_message,
               (SELECT sender_id FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) as last_sender_id,
               COALESCE(
                   (SELECT u2.full_name FROM conversation_participants cp2
                    JOIN users u2 ON cp2.user_id = u2.id
                    WHERE cp2.conversation_id = c.id AND cp2.user_id != ? LIMIT 1),
                   c.title,
                   CONCAT('محادثة #', c.id)
               ) as display_name,
               (SELECT COUNT(*) FROM messages m2
                LEFT JOIN message_reads mr2 ON mr2.message_id = m2.id AND mr2.user_id = ?
                WHERE m2.conversation_id = c.id AND m2.sender_id != ? AND mr2.id IS NULL AND m2.is_deleted = 0
               ) as unread
        FROM conversations c
        INNER JOIN conversation_participants cp ON c.id = cp.conversation_id
        LEFT JOIN messages m ON c.id = m.conversation_id
        WHERE cp.user_id = ? AND cp.left_at IS NULL
        GROUP BY c.id
        ORDER BY last_message_time DESC
    ");
    $stmt->execute([$userId, $userId, $userId, $userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getConversationMessages($pdo, $conversationId, $userId, $limit = 50) {
    $stmt = $pdo->prepare("
        SELECT m.*,
               u.username as sender_username,
               u.full_name as sender_full_name,
               (SELECT COUNT(*) FROM message_reads WHERE message_id = m.id AND user_id = ?) > 0 as is_read_by_me,
               (SELECT full_name FROM users WHERE id = m.sender_id) as sender_name,
               mp.content as parent_content,
               mp.sender_id as parent_sender_id
        FROM messages m
        LEFT JOIN messages mp ON mp.id = m.parent_id AND mp.is_deleted = 0
        LEFT JOIN users u ON m.sender_id = u.id
        WHERE m.conversation_id = ? AND m.is_deleted = 0
        ORDER BY m.created_at DESC
        LIMIT ?
    ");
    $stmt->execute([$userId, $conversationId, $limit]);
    return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
}

function getAllBotMessages($pdo, $userId, $limit = 200) {
    $stmt = $pdo->prepare("
        SELECT m.*,
               u.username as sender_username,
               u.full_name as sender_full_name,
               c.title as conversation_title,
               c.id as conversation_id
        FROM messages m
        LEFT JOIN users u ON m.sender_id = u.id
        LEFT JOIN conversations c ON m.conversation_id = c.id
        WHERE m.sender_id = 22 AND m.is_deleted = 0 AND m.type = 'text'
        ORDER BY m.created_at DESC
        LIMIT ?
    ");
    $stmt->execute([$limit]);
    return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
}

function getMessageActions($pdo, $messageId) {
    $stmt = $pdo->prepare("SELECT * FROM message_actions WHERE message_id = ? ORDER BY created_at DESC");
    $stmt->execute([$messageId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sendMessage($pdo, $conversationId, $senderId, $content, $type = 'text', $parentId = null, $requiresAction = false, $actionType = null) {
    $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, parent_id, type, content, status, created_at) VALUES (?, ?, ?, ?, ?, 'sent', NOW())");
    $stmt->execute([$conversationId, $senderId, $parentId, $type, $content]);
    $mid = $pdo->lastInsertId();
    $pdo->prepare("UPDATE conversations SET updated_at = NOW() WHERE id = ?")->execute([$conversationId]);
    return $mid;
}

function forwardMessage($pdo, $messageId, $fromUserId, $toUserId, $note = '') {
    $stmt = $pdo->prepare("SELECT * FROM messages WHERE id = ?");
    $stmt->execute([$messageId]);
    $orig = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$orig) return false;

    $stmt = $pdo->prepare("SELECT c.id FROM conversations c
        INNER JOIN conversation_participants cp1 ON c.id = cp1.conversation_id
        INNER JOIN conversation_participants cp2 ON c.id = cp2.conversation_id
        WHERE cp1.user_id = ? AND cp2.user_id = ? AND c.type = 'direct' LIMIT 1");
    $stmt->execute([$fromUserId, $toUserId]);
    $conv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$conv) {
        $stmt = $pdo->prepare("INSERT INTO conversations (type, created_by) VALUES ('direct', ?)");
        $stmt->execute([$fromUserId]);
        $convId = $pdo->lastInsertId();
        $stmt = $pdo->prepare("INSERT INTO conversation_participants (conversation_id, user_id) VALUES (?, ?), (?, ?)");
        $stmt->execute([$convId, $fromUserId, $convId, $toUserId]);
    } else {
        $convId = $conv['id'];
    }

    $content = "↪️ تم تحويل رسالة:\n\n" . $orig['content'];
    if ($note) $content .= "\n\n📝 ملاحظة: " . $note;

    $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, content, status, created_at) VALUES (?, ?, 'text', ?, 'sent', NOW())");
    $stmt->execute([$convId, $fromUserId, $content]);
    $newId = $pdo->lastInsertId();
    return $newId;
}

function takeAction($pdo, $actionId, $userId, $status, $notes = null) {
    $stmt = $pdo->prepare("UPDATE message_actions SET status = ?, taken_by_user_id = ?, taken_at = NOW(), notes = ? WHERE id = ? AND assigned_to_user_id = ?");
    $stmt->execute([$status, $userId, $notes, $actionId, $userId]);
    return $stmt->rowCount() > 0;
}

function createConversation($pdo, $title, $type, $createdBy, $participants) {
    $stmt = $pdo->prepare("INSERT INTO conversations (title, type, created_by) VALUES (?, ?, ?)");
    $stmt->execute([$title, $type, $createdBy]);
    $cid = $pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO conversation_participants (conversation_id, user_id) VALUES (?, ?)");
    foreach ($participants as $uid) {
        if ((int)$uid === (int)$createdBy) continue;
        $stmt->execute([$cid, (int)$uid]);
    }
    $stmt->execute([$cid, $createdBy]);
    return $cid;
}

function getParticipants($pdo, $conversationId, $excludeUserId = null) {
    $sql = "SELECT u.id, u.full_name, u.username FROM conversation_participants cp JOIN users u ON cp.user_id = u.id WHERE cp.conversation_id = ? AND cp.left_at IS NULL";
    $params = [$conversationId];
    if ($excludeUserId) { $sql .= " AND cp.user_id != ?"; $params[] = $excludeUserId; }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function formatDateLabel($dateStr) {
    $d = new DateTime($dateStr);
    $now = new DateTime();
    $today = new DateTime('today');
    $yesterday = new DateTime('yesterday');
    $dDate = new DateTime($d->format('Y-m-d'));
    if ($dDate == $today) return 'اليوم';
    if ($dDate == $yesterday) return 'أمس';
    return $d->format('d F Y');
}

if (!function_exists('timeAgo')) {
    function timeAgo($dateStr) {
        if (!$dateStr) return '';
        $d = new DateTime($dateStr);
        $now = new DateTime();
        $diff = $now->getTimestamp() - $d->getTimestamp();
        if ($diff < 60) return 'الآن';
        if ($diff < 3600) return floor($diff / 60) . ' د';
        if ($diff < 86400) return floor($diff / 3600) . ' س';
        return $d->format('d M');
    }
}

// ============================================
// معالجة POST
// ============================================

$action = $_GET['action'] ?? 'list';
$conversationId = isset($_GET['conversation_id']) ? (int)$_GET['conversation_id'] : 0;
$viewAllBot = isset($_GET['view']) && $_GET['view'] === 'all_bot';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action === 'send_message' && isset($_POST['content']) && $conversationId) {
        $parentId = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
        $requiresAction = isset($_POST['requires_action']) ? 1 : 0;
        $actionType = $_POST['action_type'] ?? null;
        sendMessage($pdo, $conversationId, $userId, $_POST['content'], 'text', $parentId, $requiresAction, $actionType);
        addFlash('تم إرسال الرسالة');
        redirect("notifications.php?conversation_id=$conversationId");
    }

    if ($action === 'forward_message' && isset($_POST['message_id']) && isset($_POST['to_user_id'])) {
        forwardMessage($pdo, (int)$_POST['message_id'], $userId, (int)$_POST['to_user_id'], $_POST['note'] ?? '');
        addFlash('تم تحويل الرسالة');
        redirect("notifications.php?conversation_id=$conversationId");
    }

    if ($action === 'take_action' && isset($_POST['action_id'])) {
        $status = ($_POST['decision'] ?? '') === 'reject' ? 'rejected' : 'completed';
        takeAction($pdo, (int)$_POST['action_id'], $userId, $status, $_POST['notes'] ?? null);
        addFlash($status === 'completed' ? 'تم اتخاذ الإجراء' : 'تم رفض الإجراء');
        redirect("notifications.php?conversation_id=$conversationId");
    }

    if ($action === 'create_conversation') {
        try {
            $title = $_POST['title'] ?? '';
            $type = $_POST['type'] ?? 'direct';
            $participants = isset($_POST['participants']) ? (array)$_POST['participants'] : [];
            if (empty($participants)) { addFlash('اختر مشاركاً واحداً على الأقل', 'danger'); redirect("notifications.php"); }
            $cid = createConversation($pdo, $title, $type, $userId, $participants);
            if (!$cid) throw new Exception('فشل إنشاء المحادثة');
            addFlash('تم إنشاء المحادثة');
            redirect("notifications.php?conversation_id=$cid");
        } catch (Exception $e) {
            addFlash($e->getMessage(), 'danger');
            redirect("notifications.php");
        }
    }

    if ($action === 'delete_conversation' && $conversationId) {
        try {
            $stmt = $pdo->prepare("UPDATE conversation_participants SET left_at = NOW() WHERE conversation_id = ? AND user_id = ?");
            $stmt->execute([$conversationId, $userId]);
            addFlash('تم حذف المحادثة');
            redirect("notifications.php");
        } catch (Exception $e) {
            addFlash('حدث خطأ أثناء حذف المحادثة', 'danger');
            redirect("notifications.php?conversation_id=$conversationId");
        }
    }

    if ($action === 'ajax_send' && $conversationId) {
        header('Content-Type: application/json');
        try {
            $content = $_POST['content'] ?? '';
            $pid = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
            $attachments = !empty($_POST['attachments']) ? $_POST['attachments'] : null;

            $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, parent_id, type, content, attachments, status, created_at) VALUES (?, ?, ?, 'text', ?, ?, 'sent', NOW())");
            $stmt->execute([$conversationId, $userId, $pid, $content, $attachments]);
            $mid = $pdo->lastInsertId();
            $pdo->prepare("UPDATE conversations SET updated_at = NOW() WHERE id = ?")->execute([$conversationId]);

            $response = ['success' => true, 'message_id' => $mid];
            
            // إرسال إشعار تليجرام للمشاركين الآخرين
            try {
                $stmt = $pdo->prepare("
                    SELECT e.telegram_chat_id 
                    FROM conversation_participants cp
                    JOIN users u ON cp.user_id = u.id
                    JOIN employees e ON u.employee_id = e.id
                    WHERE cp.conversation_id = ? AND cp.user_id != ? 
                    AND cp.left_at IS NULL AND e.telegram_chat_id IS NOT NULL AND e.telegram_chat_id != ''
                ");
                $stmt->execute([$conversationId, $userId]);
                $participants = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                if (!empty($participants) && class_exists('TelegramNotifier')) {
                    $senderName = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'مستخدم';
                    $preview = mb_substr($content, 0, 100);
                    $telegram = new TelegramNotifier($pdo);
                    foreach ($participants as $p) {
                        $telegram->sendMessage($p['telegram_chat_id'], "<b>📩 رسالة جديدة من {$senderName}</b>\n\n{$preview}" . (mb_strlen($content) > 100 ? '...' : ''));
                    }
                }
            } catch (Exception $e) {
                error_log("Telegram chat notify error: " . $e->getMessage());
            }
            
            // إرجاع معلومات الرسالة المردود عليها
            if ($pid) {
                $pStmt = $pdo->prepare("SELECT content, sender_id, (SELECT full_name FROM users WHERE id = ?) as sender_name FROM messages WHERE id = ?");
                $pStmt->execute([$userId, $pid]);
                $parent = $pStmt->fetch(PDO::FETCH_ASSOC);
                if ($parent) {
                    $response['parent_preview'] = mb_substr(str_replace(["\r","\n"], ' ', $parent['content']), 0, 50);
                    $response['parent_sender'] = ($parent['sender_id'] == $userId) ? 'أنت' : ($parent['sender_name'] ?? 'مستخدم');
                }
            }
            
            echo json_encode($response);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'upload_file' && isset($_FILES['file'])) {
        header('Content-Type: application/json');
        try {
            $uploadDir = dirname(__DIR__, 2) . '/uploads/chat/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

            $file = $_FILES['file'];
            $check = validateUploadedFile($file, ['jpg','jpeg','png','gif','webp','pdf','doc','docx','xls','xlsx','txt','zip','rar','7z','webm','ogg','mp3','m4a','wav'], 25 * 1024 * 1024);
            if (!$check['ok']) {
                echo json_encode(['success' => false, 'error' => $check['error']]);
                exit;
            }
            $safeName = time() . '_' . bin2hex(random_bytes(4)) . '.' . $check['ext'];
            $dest = $uploadDir . $safeName;

            if (move_uploaded_file($file['tmp_name'], $dest)) {
                $url = '../../uploads/chat/' . $safeName;
                $isVoice = strpos($file['name'], 'voice_') === 0;
                echo json_encode(['success' => true, 'url' => $url, 'name' => $file['name'], 'size' => $file['size'], 'type' => $isVoice ? 'voice' : 'file']);
            } else {
                echo json_encode(['success' => false, 'error' => 'فشل رفع الملف']);
            }
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'delete_messages' && $conversationId && isset($_POST['ids'])) {
        header('Content-Type: application/json');
        $ids = array_map('intval', explode(',', $_POST['ids']));
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("UPDATE messages SET is_deleted = 1, deleted_by_id = ?, deleted_at = NOW() WHERE id IN ($placeholders) AND conversation_id = ?");
            $params = array_merge([$userId], $ids, [$conversationId]);
            $stmt->execute($params);
            echo json_encode(['success' => true, 'deleted' => $stmt->rowCount()]);
        } else {
            echo json_encode(['success' => false, 'error' => 'لا توجد رسائل محددة']);
        }
        exit;
    }
    
    if ($action === 'edit_message' && $conversationId && isset($_POST['message_id']) && isset($_POST['content'])) {
        header('Content-Type: application/json');
        $msgId = (int)$_POST['message_id'];
        $content = trim($_POST['content'] ?? '');
        if (empty($content)) {
            echo json_encode(['success' => false, 'error' => 'المحتوى فارغ']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE messages SET content = ? WHERE id = ? AND conversation_id = ? AND sender_id = ?");
        $stmt->execute([$content, $msgId, $conversationId, $userId]);
        if ($stmt->rowCount() > 0) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'لا يمكن تعديل هذه الرسالة']);
        }
        exit;
    }
}

// ============================================
// معالجة GET (AJAX + عادي)
// ============================================

if ($action === 'archive_conversation' && $conversationId) {
    header('Content-Type: application/json');
    $stmt = $pdo->prepare("UPDATE conversations SET status = 'archived' WHERE id = ?");
    $stmt->execute([$conversationId]);
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'get_messages' && $conversationId) {
    header('Content-Type: application/json');
    $msgs = getConversationMessages($pdo, $conversationId, $userId);
    $lastId = isset($_GET['after']) ? (int)$_GET['after'] : 0;
    if ($lastId > 0) {
        $msgs = array_values(array_filter($msgs, fn($m) => $m['id'] > $lastId));
    }
    foreach ($msgs as $m) {
        if ($m['sender_id'] != $userId && !$m['is_read_by_me']) {
            $pdo->prepare("INSERT IGNORE INTO message_reads (message_id, user_id) VALUES (?, ?)")->execute([$m['id'], $userId]);
            $pdo->prepare("UPDATE messages SET status = 'read' WHERE id = ? AND sender_id != ? AND status != 'read'")->execute([$m['id'], $userId]);
        }
    }
    echo json_encode(['success' => true, 'messages' => $msgs, 'now' => time()]);
    exit;
}

if ($action === 'get_conversations') {
    header('Content-Type: application/json');
    echo json_encode(getUserConversations($pdo, $userId));
    exit;
}

// ============================================
// جلب بيانات الصفحة
// ============================================

$conversations = getUserConversations($pdo, $userId);
$currentConversation = null;
$messages = [];
$participants = [];

if ($conversationId) {
    $stmt = $pdo->prepare("SELECT c.*, cp.is_admin FROM conversations c INNER JOIN conversation_participants cp ON c.id = cp.conversation_id WHERE c.id = ? AND cp.user_id = ? AND cp.left_at IS NULL");
    $stmt->execute([$conversationId, $userId]);
    $currentConversation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$currentConversation) {
        $owns = $pdo->prepare("SELECT COUNT(*) FROM conversations WHERE id = ? AND deleted_at IS NULL AND created_by = ?");
        $owns->execute([$conversationId, $userId]);
        if ((int)$owns->fetchColumn() > 0) {
            $pdo->prepare("UPDATE conversation_participants SET left_at = NULL WHERE conversation_id = ? AND user_id = ?")->execute([$conversationId, $userId]);
            $stmt->execute([$conversationId, $userId]);
            $currentConversation = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    }

    if ($currentConversation) {
        $messages = getConversationMessages($pdo, $conversationId, $userId);
        $participants = getParticipants($pdo, $conversationId, $userId);
        foreach ($messages as $msg) {
            if ($msg['sender_id'] != $userId && !$msg['is_read_by_me']) {
                $pdo->prepare("INSERT IGNORE INTO message_reads (message_id, user_id) VALUES (?, ?)")->execute([$msg['id'], $userId]);
                $pdo->prepare("UPDATE messages SET status = 'read' WHERE id = ? AND sender_id != ? AND status != 'read'")->execute([$msg['id'], $userId]);
            }
        }
        $firstUnreadId = 0;
        foreach ($messages as $msg) {
            if ($msg['sender_id'] != $userId && !$msg['is_read_by_me']) {
                $firstUnreadId = $msg['id'];
                break;
            }
        }
    }
} elseif ($viewAllBot) {
    $messages = getAllBotMessages($pdo, $userId);
    $currentConversation = ['title' => 'جميع رسائل المساعد الذكي'];
    $participants = [];
}

require_once APP_ROOT . '/includes/header.php';
?>
<style>
:root {
  --wa-bg: #efeae2;
  --wa-header-bg: #075e54;
  --wa-header-text: #ffffff;
  --wa-chat-bg: #e5ddd5;
  --wa-sent-bg: #d9fdd3;
  --wa-received-bg: #ffffff;
  --wa-text: #111b21;
  --wa-text-secondary: #667781;
  --wa-text-muted: #8696a0;
  --wa-border: #e9edef;
  --wa-hover: #f0f2f5;
  --wa-selected: #f0f2f5;
  --wa-badge: #25d366;
  --wa-tick-gray: #8696a0;
  --wa-tick-blue: #53bdeb;
  --wa-input-bg: #f0f0f0;
  --wa-shadow: 0 1px 1px 0 rgba(11,20,26,.13);
}
.wa-app {
  display: flex;
  height: calc(100vh - 60px);
  height: calc(100dvh - 60px);
  background: var(--wa-bg);
  border-radius: 0;
  overflow: hidden;
  box-shadow: none;
  margin: 0;
  font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
  height: calc(100vh - var(--header-height) - 40px);
}
.wa-sidebar {
  width: 33.333%;
  min-width: 280px;
  max-width: 380px;
  background: #fff;
  display: flex;
  flex-direction: column;
  border-right: 1px solid var(--wa-border);
  flex-shrink: 0;
  order: 1;
}
.wa-header {
  background: var(--wa-header-bg);
  color: var(--wa-header-text);
  padding: 8px 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 50px;
}
.wa-header-left {
  display: flex;
  align-items: center;
  gap: 12px;
}
.wa-header-logo {
  font-size: 15px;
  font-weight: 600;
}
.wa-header-actions {
  display: flex;
  gap: 4px;
}
.wa-header-btn {
  background: none;
  border: none;
  color: var(--wa-header-text);
  width: 38px;
  height: 38px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: background 0.15s;
  font-size: 18px;
}
.wa-header-btn:hover { background: rgba(255,255,255,0.15); }
.wa-sidebar-search {
  padding: 8px 12px;
  background: #f6f6f6;
  border-bottom: 1px solid var(--wa-border);
}
.wa-search-wrap {
  background: #fff;
  border-radius: 8px;
  padding: 0 12px;
  display: flex;
  align-items: center;
  gap: 8px;
  height: 36px;
  border: 1px solid transparent;
  transition: border 0.15s;
}
.wa-search-wrap:focus-within { border-color: var(--wa-header-bg); }
.wa-search-wrap i { color: var(--wa-text-muted); font-size: 16px; }
.wa-search-wrap input {
  flex-grow: 1;
  border: none;
  outline: none;
  background: transparent;
  font-size: 13px;
  color: var(--wa-text);
}
.wa-conv-list {
  flex-grow: 1;
  overflow-y: auto;
}
.wa-conv-item {
  display: flex;
  padding: 8px 14px;
  cursor: pointer;
  align-items: center;
  gap: 10px;
  text-decoration: none;
  color: var(--wa-text);
  transition: background 0.1s;
  position: relative;
}
.wa-conv-item:hover { background: var(--wa-hover); }
.wa-conv-item.active, .wa-conv-item:active { background: #e9edef; }
.wa-conv-avatar {
  width: 46px;
  height: 46px;
  border-radius: 50%;
  background: #dfe5e7;
  color: #54656f;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 600;
  font-size: 16px;
  flex-shrink: 0;
  position: relative;
}
.wa-conv-avatar img { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; }
.wa-conv-body {
  flex-grow: 1;
  min-width: 0;
  overflow: hidden;
  padding-bottom: 2px;
}
.wa-conv-top {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
}
.wa-conv-name {
  font-weight: 500;
  font-size: 14px;
  color: var(--wa-text);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.wa-conv-time {
  font-size: 11px;
  color: var(--wa-text-muted);
  white-space: nowrap;
  margin-right: 6px;
}
.wa-conv-preview {
  font-size: 12px;
  color: var(--wa-text-secondary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  margin-top: 1px;
  display: flex;
  align-items: center;
  gap: 4px;
}
.wa-unread-badge {
  background: var(--wa-badge);
  color: #fff;
  border-radius: 50%;
  min-width: 20px;
  height: 20px;
  font-size: 11px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 600;
  flex-shrink: 0;
  padding: 0 4px;
}
.wa-conv-sep {
  padding: 8px 16px 4px;
  font-size: 12px;
  color: var(--wa-text-muted);
  font-weight: 500;
}
.wa-main {
  flex-grow: 1;
  display: flex;
  flex-direction: column;
  background: var(--wa-chat-bg);
  min-width: 0;
  position: relative;
  order: 2;
}
.wa-chat-header {
  background: #f0f2f5;
  padding: 8px 14px;
  display: flex;
  align-items: center;
  gap: 10px;
  border-bottom: 1px solid #e9edef;
  min-height: 52px;
}
.wa-chat-back {
  display: none;
  background: none;
  border: none;
  font-size: 22px;
  color: var(--wa-text-secondary);
  cursor: pointer;
  padding: 0;
  width: 36px;
  height: 36px;
  align-items: center;
  justify-content: center;
}
.wa-chat-avatar {
  width: 40px;
  height: 40px;
  border-radius: 50%;
  background: #dfe5e7;
  color: #54656f;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 600;
  font-size: 16px;
  flex-shrink: 0;
  cursor: pointer;
}
.wa-chat-info {
  flex-grow: 1;
  min-width: 0;
  cursor: pointer;
}
.wa-chat-name {
  font-weight: 500;
  font-size: 15px;
  color: var(--wa-text);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.wa-chat-status {
  font-size: 12px;
  color: var(--wa-text-muted);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.wa-chat-actions {
  display: flex;
  gap: 2px;
}
.wa-chat-action {
  background: none;
  border: none;
  color: var(--wa-text-secondary);
  width: 38px;
  height: 38px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  font-size: 18px;
  transition: background 0.15s;
}
.wa-chat-action:hover { background: #e9edef; }
.wa-msgs {
  flex-grow: 1;
  overflow-y: auto;
  padding: 12px 25px;
  background-image: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" width="60" height="60"><circle cx="30" cy="30" r="1" fill="rgba(0,0,0,0.04)"/></svg>');
  display: flex;
  flex-direction: column;
}
.wa-date-sep {
  text-align: center;
  margin: 8px 0;
  position: sticky;
  top: 0;
  z-index: 2;
}
.wa-date-sep span {
  background: #e1f3fb;
  color: #54656f;
  padding: 4px 12px;
  border-radius: 6px;
  font-size: 12px;
  box-shadow: 0 1px 1px rgba(0,0,0,0.06);
}
.wa-bubble-wrap {
  display: flex;
  flex-direction: column;
  max-width: 55%;
  width: auto;
  margin-bottom: 4px;
  position: relative;
  clear: both;
}
.wa-bubble-wrap.outgoing { align-self: flex-end; align-items: flex-end; }
.wa-bubble-wrap.incoming { align-self: flex-start; align-items: flex-start; }
.wa-bubble {
  padding: 7px 9px 8px;
  position: relative;
  word-wrap: break-word;
  line-height: 1.5;
  font-size: 13.5px;
  box-shadow: var(--wa-shadow);
}
.wa-bubble .msg-text { line-height: 1.7; margin-bottom: 2px; white-space: pre-wrap; }
.wa-bubble-wrap.outgoing .wa-bubble {
  background: var(--wa-sent-bg);
  border-radius: 8px 0 8px 8px;
  margin-left: 0;
}
.wa-bubble-wrap.incoming .wa-bubble {
  background: var(--wa-received-bg);
  border: 0.5px solid rgba(0,0,0,0.06);
  border-radius: 0 8px 8px 8px;
  margin-right: 0;
}
.wa-bubble-wrap.outgoing .wa-bubble::after {
  content: '';
  position: absolute;
  top: 0;
  right: -9px;
  width: 0;
  height: 0;
  border-top: 0 solid transparent;
  border-bottom: 14px solid transparent;
  border-left: 9px solid var(--wa-sent-bg);
}
.wa-bubble-wrap.incoming .wa-bubble::after {
  content: '';
  position: absolute;
  top: 0;
  left: -9px;
  width: 0;
  height: 0;
  border-top: 0 solid transparent;
  border-bottom: 14px solid transparent;
  border-right: 9px solid var(--wa-received-bg);
}
.wa-bubble .sender-name {
  font-size: 12px;
  font-weight: 600;
  color: #07bc4c;
  margin-bottom: 2px;
}
.wa-bubble .reply-ref {
  border-right: 3px solid #25d366;
  padding-right: 6px;
  margin-bottom: 4px;
  background: rgba(0,0,0,0.03);
  border-radius: 4px;
  padding: 4px 6px;
}
.wa-bubble .reply-ref .reply-sender {
  font-size: 11px;
  font-weight: 600;
  color: #00a884;
}
.wa-bubble .reply-ref .reply-text {
  font-size: 12px;
  color: var(--wa-text-secondary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.wa-bubble .transfer-badge, .wa-bubble .forward-badge {
  font-size: 11px;
  color: var(--wa-text-secondary);
  margin-bottom: 2px;
}
.wa-bubble .wa-voice-msg {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 200px;
  padding: 4px 0;
}
.wa-bubble .play-btn {
  background: none;
  border: none;
  color: var(--wa-text-secondary);
  cursor: pointer;
  font-size: 20px;
  padding: 0;
  width: 30px;
  height: 30px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.wa-bubble .waveform {
  display: flex;
  align-items: center;
  gap: 2px;
  height: 24px;
  flex-grow: 1;
}
.wa-bubble .waveform .bar {
  width: 3px;
  background: #4fc3f7;
  border-radius: 2px;
  display: inline-block;
}
.wa-bubble .voice-dur {
  font-size: 11px;
  color: var(--wa-text-muted);
}
.wa-bubble .wa-attachment {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 8px;
  cursor: pointer;
  border-radius: 6px;
  margin-top: 2px;
  background: rgba(0,0,0,0.03);
}
.wa-bubble .wa-attachment:hover { background: rgba(0,0,0,0.06); }
.wa-bubble .att-icon { font-size: 28px; color: var(--wa-text-secondary); }
.wa-bubble .att-info { flex-grow: 1; min-width: 0; }
.wa-bubble .att-name { font-size: 13px; color: var(--wa-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wa-bubble .att-size { font-size: 11px; color: var(--wa-text-muted); }
.wa-bubble .wa-msg-meta {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  margin-top: 2px;
  direction: ltr;
}
.wa-bubble .wa-msg-time {
  font-size: 11px;
  color: var(--wa-text-muted);
  white-space: nowrap;
}
.wa-bubble .wa-msg-tick {
  font-size: 14px;
  line-height: 1;
}
.wa-bubble .wa-msg-tick.sent { color: var(--wa-tick-gray); }
.wa-bubble .wa-msg-tick.delivered { color: var(--wa-tick-gray); }
.wa-bubble .wa-msg-tick.read { color: var(--wa-tick-blue); }
.wa-bubble .wa-actions-row {
  display: flex;
  gap: 4px;
  margin-top: 2px;
  opacity: 0;
  transition: opacity 0.1s;
}
.wa-bubble-wrap:hover .wa-actions-row { opacity: 1; }
.wa-bubble .btn-action {
  background: none;
  border: none;
  color: var(--wa-text-secondary);
  font-size: 11px;
  cursor: pointer;
  padding: 2px 4px;
  border-radius: 4px;
  display: flex;
  align-items: center;
  gap: 3px;
}
.wa-bubble .btn-action:hover { background: rgba(0,0,0,0.05); color: var(--wa-text); }
.wa-empty-state {
  flex-grow: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  background: var(--wa-bg);
  color: var(--wa-text-secondary);
  text-align: center;
  padding: 40px;
}
.wa-empty-state i { font-size: 64px; margin-bottom: 16px; opacity: 0.4; }
.wa-empty-state h4 { font-size: 18px; color: var(--wa-text); margin-bottom: 8px; }
.wa-empty-state p { font-size: 13px; max-width: 320px; }
.wa-input-area {
  background: #f0f2f5;
  padding: 8px 12px;
  display: flex;
  align-items: flex-end;
  gap: 6px;
  border-top: 1px solid #e9edef;
}
.wa-input-btn {
  background: none;
  border: none;
  color: var(--wa-text-secondary);
  width: 40px;
  height: 40px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  font-size: 22px;
  flex-shrink: 0;
  transition: background 0.15s;
  position: relative;
}
.wa-input-btn:hover { background: #e9edef; }
.wa-input-btn.recording {
  background: #ef4444;
  color: #fff;
  animation: pulse 1s infinite;
}
.wa-voice-preview-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 12px;
  background: #d9fdd3;
  border-radius: 8px;
  margin-bottom: 4px;
  font-size: 13px;
}
.wa-voice-preview-bar .play-btn {
  background: none;
  border: none;
  cursor: pointer;
  font-size: 20px;
  color: #075e54;
  padding: 0;
  width: 30px;
  height: 30px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.wa-msg-context-menu {
  display: none;
  position: fixed;
  z-index: 9999;
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 4px 24px rgba(0,0,0,0.2);
  padding: 6px;
  flex-direction: column;
  gap: 2px;
  min-width: 160px;
}
.wa-msg-context-menu.show { display: flex; }
.wa-msg-context-menu button {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  border: none;
  background: none;
  cursor: pointer;
  font-size: 14px;
  color: var(--wa-text);
  border-radius: 8px;
  text-align: right;
  width: 100%;
  transition: background 0.1s;
}
.wa-msg-context-menu button:hover { background: #f0f2f5; }
.wa-msg-context-menu button i { font-size: 16px; width: 22px; text-align: center; }
@keyframes pulse { 0%,100%{opacity:1} 50%{opacity:0.6} }
.wa-input-area textarea {
  flex-grow: 1;
  border: none;
  outline: none;
  padding: 8px 12px;
  resize: none;
  max-height: 100px;
  background: #fff;
  border-radius: 8px;
  font-size: 13.5px;
  font-family: inherit;
  color: var(--wa-text);
  line-height: 1.4;
}
.wa-input-area textarea::placeholder { color: var(--wa-text-muted); }
.wa-reply-indicator {
  display: none;
  background: #f0f2f5;
  padding: 8px 16px;
  align-items: center;
  gap: 10px;
  border-top: 1px solid #e9edef;
}
.wa-reply-indicator .reply-info { flex-grow: 1; min-width: 0; }
.wa-reply-indicator .reply-label { font-size: 12px; color: #00a884; font-weight: 600; }
.wa-reply-indicator .reply-preview { font-size: 12px; color: var(--wa-text-secondary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.wa-reply-indicator .cancel-reply {
  background: none;
  border: none;
  font-size: 22px;
  color: var(--wa-text-muted);
  cursor: pointer;
  padding: 0 4px;
  line-height: 1;
}
.wa-attach-menu {
  display: none;
  position: absolute;
  bottom: 58px;
  right: 8px;
  background: #fff;
  border-radius: 8px;
  box-shadow: 0 2px 12px rgba(0,0,0,0.15);
  padding: 8px;
  z-index: 10;
  flex-direction: column;
  gap: 2px;
}
.wa-attach-menu.show { display: flex; }
.wa-attach-item {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 16px;
  cursor: pointer;
  border-radius: 6px;
  border: none;
  background: none;
  font-size: 14px;
  color: var(--wa-text);
  width: 220px;
  text-align: right;
  transition: background 0.1s;
}
.wa-attach-item:hover { background: #f0f2f5; }
.wa-attach-item i { font-size: 22px; width: 28px; text-align: center; }
.wa-attach-item .att-label { flex-grow: 1; }
.wa-dots-menu {
  display: none;
  position: absolute;
  top: 48px;
  left: 12px;
  background: #fff;
  border-radius: 8px;
  box-shadow: 0 2px 12px rgba(0,0,0,0.15);
  padding: 6px;
  z-index: 10;
  flex-direction: column;
  gap: 2px;
  min-width: 180px;
}
.wa-dots-menu.show { display: flex; }
.wa-dots-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  cursor: pointer;
  border-radius: 6px;
  border: none;
  background: none;
  font-size: 14px;
  color: var(--wa-text);
  text-align: right;
  width: 100%;
  transition: background 0.1s;
}
.wa-dots-item:hover { background: #f0f2f5; }
.wa-dots-item i { font-size: 18px; width: 24px; color: var(--wa-text-secondary); }
.wa-system-msg {
  text-align: center;
  margin: 8px 0;
}
.wa-system-msg span {
  background: #e1f3fb;
  color: #54656f;
  padding: 4px 12px;
  border-radius: 6px;
  font-size: 12px;
  box-shadow: 0 1px 1px rgba(0,0,0,0.06);
}
.wa-action-card {
  background: var(--wa-received-bg);
  border-radius: 8px;
  padding: 12px;
  margin: 4px 0;
  border-right: 3px solid #ff9800;
  box-shadow: var(--wa-shadow);
}
.wa-action-card .title { font-size: 13px; font-weight: 600; margin-bottom: 4px; }
.wa-action-card .desc { font-size: 13px; color: var(--wa-text); margin-bottom: 8px; }
.act-btns { display: flex; gap: 6px; }
.btn-accept { background: #25d366; color: #fff; border: none; padding: 6px 16px; border-radius: 6px; font-size: 13px; cursor: pointer; }
.btn-reject { background: #ef4444; color: #fff; border: none; padding: 6px 16px; border-radius: 6px; font-size: 13px; cursor: pointer; }
.wa-flash {
  position: fixed;
  bottom: 20px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 9999;
  display: flex;
  flex-direction: column;
  gap: 4px;
  max-width: 400px;
  width: 100%;
}
#fileInput { display: none; }
@media (max-width: 768px) {
  .wa-app { 
    height: 100vh; height: 100dvh; 
    border-radius: 0; 
    box-shadow: none; 
    position: fixed;
    top: 0; left: 0; right: 0; bottom: 0;
    z-index: 1050;
    background: #fff;
  }
  .wa-sidebar { 
    width: 100% !important; 
    min-width: unset; 
    max-width: unset;
    position: absolute; 
    top: 0; right: 0; bottom: 0; left: 0; 
    z-index: 6; 
  }
  .wa-sidebar.hide-mobile { display: none !important; }
  .wa-main { 
    width: 100% !important; 
    height: 100%; 
    position: absolute;
    top: 0; right: 0; bottom: 0; left: 0;
    z-index: 7;
    display: none; 
  }
  .wa-main.show-mobile { display: flex !important; }
  .wa-chat-back { 
    display: flex !important; 
    align-items: center; justify-content: center; 
    width: 36px; height: 36px; 
    background: none; border: none; 
    color: #fff; font-size: 22px; 
    cursor: pointer; 
  }
  .wa-chat-header { padding: 8px 10px; gap: 8px; min-height: 52px; }
  .wa-chat-avatar { width: 38px; height: 38px; font-size: 15px; }
  .wa-chat-name { font-size: 14px; }
  .wa-msgs { padding: 8px 10px; }
  .wa-bubble-wrap { max-width: 85%; }
  .wa-bubble { font-size: 13.5px; padding: 6px 8px 7px; }
  .wa-bubble-wrap.outgoing .wa-bubble::after,
  .wa-bubble-wrap.incoming .wa-bubble::after { display: none; }
  .wa-input-area { padding: 6px 8px; gap: 5px; }
  .wa-input-area textarea { font-size: 14px; padding: 9px 12px; min-height: 40px; border-radius: 22px; }
  .wa-input-btn { width: 40px; height: 40px; }
  .wa-conv-item { padding: 10px 14px; gap: 10px; }
  .wa-conv-avatar { width: 48px; height: 48px; font-size: 18px; }
  .wa-conv-name { font-size: 15px; }
  .wa-conv-preview { font-size: 13px; }
}

@media (max-width: 480px) {
  .wa-header { padding: 6px 10px; min-height: 48px; }
  .wa-header-logo { font-size: 14px !important; }
  .wa-sidebar-search { padding: 5px 8px; }
  .wa-conv-item { padding: 8px 10px; gap: 8px; }
  .wa-conv-avatar { width: 42px; height: 42px; font-size: 16px; }
  .wa-conv-name { font-size: 14px; }
  .wa-conv-preview { font-size: 12px; }
  .wa-conv-time { font-size: 10px; }
  .wa-unread-badge { min-width: 18px; height: 18px; font-size: 10px; }
  .wa-chat-header { padding: 6px 8px; min-height: 48px; }
  .wa-chat-avatar { width: 34px; height: 34px; font-size: 13px; }
  .wa-chat-name { font-size: 13px; }
  .wa-msgs { padding: 6px; }
  .wa-bubble-wrap { max-width: 92%; }
  .wa-bubble { padding: 5px 7px; font-size: 13px; line-height: 1.4; }
  .wa-input-area { padding: 4px 6px; gap: 4px; }
  .wa-input-area textarea { font-size: 13px; padding: 7px 10px; min-height: 36px; }
  .wa-input-btn { width: 36px; height: 36px; }
  .wa-empty-state i { font-size: 48px; }
  .wa-empty-state h4 { font-size: 15px; }
}

@media (max-width: 360px) {
  .wa-header { padding: 4px 8px; min-height: 44px; }
  .wa-header-logo { font-size: 13px !important; }
  .wa-search-wrap { height: 34px; }
  .wa-search-wrap input { font-size: 12px; }
  .wa-conv-item { padding: 6px 8px; gap: 6px; }
  .wa-conv-avatar { width: 36px; height: 36px; font-size: 14px; }
  .wa-conv-name { font-size: 13px; }
  .wa-conv-preview { font-size: 11px; }
  .wa-conv-time { font-size: 9px; }
  .wa-chat-header { padding: 4px 6px; min-height: 44px; }
  .wa-chat-avatar { width: 30px; height: 30px; font-size: 12px; }
  .wa-chat-name { font-size: 12px; }
  .wa-chat-status { font-size: 10px; }
  .wa-msgs { padding: 4px; }
  .wa-bubble-wrap { max-width: 95%; }
  .wa-bubble { padding: 4px 6px; font-size: 12px; line-height: 1.35; }
  .wa-msg-time { font-size: 9px; }
  .wa-bubble .msg-text { line-height: 1.4; }
  .wa-input-area { padding: 3px 5px; gap: 3px; }
  .wa-input-area textarea { font-size: 12px; padding: 6px 8px; min-height: 32px; border-radius: 18px; }
  .wa-input-btn { width: 32px; height: 32px; font-size: 18px; }
  .wa-empty-state i { font-size: 40px; }
  .wa-empty-state h4 { font-size: 14px; }
  .wa-empty-state p { font-size: 11px; }
  .wa-bubble-wrap.outgoing .wa-bubble::after,
  .wa-bubble-wrap.incoming .wa-bubble::after { display: none; }
  .wa-dots-menu { left: 2px; top: 36px; min-width: 130px; }
  .wa-dots-item { padding: 8px 12px; font-size: 12px; }
}
</style>

<?php if (!empty($flash_messages)): ?>
<div class="d-flex flex-column gap-1" id="flashContainer">
  <?php foreach ($flash_messages as $f): ?>
  <div class="alert alert-<?= $f['type'] === 'danger' ? 'danger' : 'success' ?> alert-dismissible fade show m-0"><?= htmlspecialchars($f['msg']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" style="font-size:var(--font-size-sm)"></button></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="wa-app" id="waApp">
  <!-- Sidebar -->
  <div class="wa-sidebar" id="waSidebar">
    <div class="wa-header">
      <div class="wa-header-left">
        <span class="wa-header-logo" style="font-size:15px;font-weight:500;"><?= htmlspecialchars($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'MMC') ?></span>
      </div>
      <div class="wa-header-actions">
        <button class="wa-header-btn" onclick="new bootstrap.Modal(document.getElementById('newConversationModal')).show()" title="محادثة جديدة"><i class="bi bi-chat-dots"></i></button>
        <button class="wa-header-btn" onclick="new bootstrap.Modal(document.getElementById('newConversationModal')).show()" title="قائمة"><i class="bi bi-three-dots-vertical"></i></button>
      </div>
    </div>
    <div class="wa-sidebar-search">
      <div class="wa-search-wrap">
        <i class="bi bi-search"></i>
        <input type="text" id="srchConv" placeholder="ابحث أو ابدأ محادثة جديدة..." oninput="filterConversations(this.value)">
      </div>
    </div>
    <div class="wa-conv-list" id="waConvList">
      <a href="?view=all_bot" class="wa-conv-item <?= $viewAllBot ? 'active' : '' ?>" data-name="جميع رسائل المساعد الذكي">
        <div class="wa-conv-avatar"><i class="bi bi-robot" style="font-size:22px;"></i></div>
        <div class="wa-conv-body">
          <div class="wa-conv-top">
            <span class="wa-conv-name">المساعد الذكي</span>
          </div>
          <div class="wa-conv-preview">جميع رسائل المساعد الآلي</div>
        </div>
      </a>
      <div class="wa-conv-sep">المحادثات</div>
      <?php if (empty($conversations)): ?>
        <div style="padding:40px 20px;text-align:center;color:var(--wa-text-muted);font-size:13px;">
          <i class="bi bi-chat-dots d-block mb-3" style="font-size:48px;opacity:0.3;"></i>
          لا توجد محادثات<br><small style="font-size:12px;">ابدأ محادثة جديدة من الزر أعلاه</small>
        </div>
      <?php else: foreach ($conversations as $conv): ?>
        <a href="?conversation_id=<?= $conv['id'] ?>" class="wa-conv-item <?= $conv['id'] == $conversationId ? 'active' : '' ?>" data-name="<?= htmlspecialchars($conv['display_name']) ?>">
          <div class="wa-conv-avatar"><?= mb_substr($conv['display_name'], 0, 2, 'UTF-8') ?></div>
          <div class="wa-conv-body">
            <div class="wa-conv-top">
              <span class="wa-conv-name"><?= htmlspecialchars($conv['display_name']) ?></span>
              <span class="wa-conv-time"><?= $conv['last_message_time'] ? timeAgo($conv['last_message_time']) : '' ?></span>
            </div>
            <div class="wa-conv-preview">
              <?php if ($conv['last_sender_id'] == $userId): ?><span style="font-size:12px;color:var(--wa-tick-gray);margin-left:2px;">أنت: </span><?php endif; ?>
              <?= htmlspecialchars(mb_substr($conv['last_message'] ?? 'انقر لبدء المحادثة', 0, 45)) ?>
            </div>
          </div>
          <?php if ($conv['unread'] > 0): ?>
          <span class="wa-unread-badge"><?= $conv['unread'] > 99 ? '99+' : $conv['unread'] ?></span>
          <?php endif; ?>
        </a>
      <?php endforeach; endif; ?>
    </div>
  </div>

  <!-- Main -->
  <div class="wa-main <?= ($currentConversation || $viewAllBot) ? 'show-mobile' : '' ?>" id="waMain">
    <?php if ($viewAllBot):
      $otherName = 'المساعد الذكي';
      $otherAvatar = '<i class="bi bi-robot" style="font-size:20px;"></i>';
      $statusText = 'جميع رسائل المساعد الآلي';
    ?>
    <div class="wa-chat-header">
      <button class="wa-chat-back" onclick="toggleSidebar()"><i class="bi bi-arrow-right"></i></button>
      <div class="wa-chat-avatar"><?= $otherAvatar ?></div>
      <div class="wa-chat-info">
        <div class="wa-chat-name"><?= htmlspecialchars($otherName) ?></div>
        <div class="wa-chat-status"><?= $statusText ?></div>
      </div>
      <div class="wa-chat-actions">
        <a href="../dashboard/dashboard.php" class="wa-chat-action" title="لوحة التحكم"><i class="bi bi-speedometer2"></i></a>
        <button class="wa-chat-action" onclick="location.reload()" title="تحديث"><i class="bi bi-arrow-clockwise"></i></button>
      </div>
    </div>
    <div class="wa-msgs" id="waMsgs">
      <?php $lastDate = ''; ?>
      <?php foreach ($messages as $msg):
        $msgDate = date('Y-m-d', strtotime($msg['created_at']));
        if ($msgDate != $lastDate): $lastDate = $msgDate; ?>
        <div class="wa-date-sep"><span><?= formatDateLabel($msg['created_at']) ?></span></div>
      <?php endif; ?>
      <div class="wa-bubble-wrap incoming">
        <div class="wa-bubble" data-id="<?= $msg['id'] ?>">
          <?php if (!empty($msg['conversation_title'])): ?>
            <div class="sender-name"><i class="bi bi-chat"></i> <?= htmlspecialchars($msg['conversation_title']) ?></div>
          <?php endif; ?>
          <div class="msg-text"><?= nl2br(htmlspecialchars(preg_replace('/\n\s*\n/', "\n", trim($msg['content'])))) ?></div>
          <div class="wa-msg-meta">
            <span class="wa-msg-time"><?= formatTime($msg['created_at']) ?></span>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php elseif ($currentConversation && $participants):
      $otherName = $currentConversation['title'] ?: ($participants[0]['full_name'] ?? 'المحادثة');
      $otherAvatar = mb_substr($otherName, 0, 2, 'UTF-8');
      $otherUserId = $participants[0]['id'] ?? 0;
      $statusText = count($participants) > 1 ? (count($participants) + 1 . ' مشارك') : 'غير متصل';
      $isOnline = false;
      if ($otherUserId && count($participants) <= 1) {
          $st = $pdo->prepare("SELECT last_login FROM users WHERE id = ?");
          $st->execute([$otherUserId]);
          $lastLogin = $st->fetchColumn();
          if ($lastLogin) {
              $diff = time() - strtotime($lastLogin);
              $isOnline = $diff < 180;
              if ($isOnline) {
                  $statusText = 'متصل';
              } elseif ($diff < 3600) {
                  $mins = floor($diff / 60);
                  $statusText = "آخر ظهور منذ $mins دقيقة";
              } elseif ($diff < 86400) {
                  $hours = floor($diff / 3600);
                  $statusText = "آخر ظهور منذ $hours ساعة";
              } else {
                  $statusText = 'آخر ظهور ' . date('d/m', strtotime($lastLogin));
              }
          }
      }
    ?>
    <div class="wa-chat-header">
      <button class="wa-chat-back" onclick="toggleSidebar()"><i class="bi bi-arrow-right"></i></button>
      <div class="wa-chat-avatar"><?= $otherAvatar ?></div>
      <div class="wa-chat-info">
        <div class="wa-chat-name"><?= htmlspecialchars($otherName) ?></div>
        <div class="wa-chat-status" id="onlineStatus"><?= $statusText ?></div>
      </div>
      <div class="wa-chat-actions" style="position:relative;">
        <a href="../dashboard/dashboard.php" class="wa-chat-action" title="لوحة التحكم"><i class="bi bi-speedometer2"></i></a>
        <button class="wa-chat-action" onclick="toggleSelectMode()" title="تحديد"><i class="bi bi-check-circle"></i></button>
        <button class="wa-chat-action" id="dotsToggle" onclick="toggleDotsMenu()" title="خيارات"><i class="bi bi-three-dots-vertical"></i></button>
        <div class="wa-dots-menu" id="dotsMenu">
          <button class="wa-dots-item" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> تحديث</button>
          <button class="wa-dots-item" onclick="if(confirm('هل تريد أرشفة المحادثة؟'))archiveConv()"><i class="bi bi-archive"></i> أرشفة</button>
          <button class="wa-dots-item" style="color:#ef4444;" onclick="deleteConv()"><i class="bi bi-trash" style="color:#ef4444;"></i> حذف المحادثة</button>
        </div>
      </div>
    </div>

    <div class="wa-msgs" id="waMsgs">
      <?php $lastDate = ''; ?>
      <?php foreach ($messages as $msg):
        $isMine = $msg['sender_id'] == $userId;
        $msgDate = date('Y-m-d', strtotime($msg['created_at']));
        if ($msgDate != $lastDate): $lastDate = $msgDate; ?>
        <div class="wa-date-sep"><span><?= formatDateLabel($msg['created_at']) ?></span></div>
      <?php endif; ?>

      <?php if ($msg['type'] === 'system'): ?>
        <div class="wa-system-msg"><span><?= htmlspecialchars($msg['content']) ?></span></div>
      <?php elseif ($msg['type'] === 'notification'): ?>
        <div class="wa-system-msg"><span><i class="bi bi-info-circle"></i> <?= htmlspecialchars($msg['content']) ?></span></div>
      <?php elseif ($msg['type'] === 'action'): ?>
        <div class="wa-action-card">
          <div class="title">🔧 إجراء مطلوب</div>
          <div class="desc"><?= htmlspecialchars($msg['content']) ?></div>
          <?php if ($msg['requires_action']):
            $actions = getMessageActions($pdo, $msg['id']);
            foreach ($actions as $act):
              if ($act['status'] === 'pending' && $act['assigned_to_user_id'] == $userId): ?>
              <form method="post" action="?action=take_action&conversation_id=<?= $conversationId ?>" class="act-btns">
                <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
                <input type="hidden" name="action_id" value="<?= $act['id'] ?>">
                <input type="hidden" name="notes" id="notes_<?= $act['id'] ?>">
                <button type="submit" name="decision" value="accept" class="btn-accept" onclick="return setNote(<?= $act['id'] ?>)">موافق</button>
                <button type="submit" name="decision" value="reject" class="btn-reject">رفض</button>
              </form>
          <?php endif; endforeach; endif; ?>
          <?php if ($msg['status'] === 'action_taken'): ?><small class="text-muted d-block mt-1">تم اتخاذ الإجراء</small><?php endif; ?>
        </div>
      <?php else: ?>
        <div class="wa-bubble-wrap <?= $isMine ? 'outgoing' : 'incoming' ?>">
          <div class="wa-bubble" data-id="<?= $msg['id'] ?>" onclick="toggleMsgSel(this, event)">
            <?php if (!$isMine && count($participants) > 1): ?>
              <div class="sender-name"><?= htmlspecialchars($msg['sender_full_name'] ?: $msg['sender_username']) ?></div>
            <?php endif; ?>
            <?php if ($viewAllBot && !$isMine && !empty($msg['conversation_title'])): ?>
              <div class="sender-name"><i class="bi bi-chat"></i> <?= htmlspecialchars($msg['conversation_title']) ?></div>
            <?php endif; ?>

            <?php if ($msg['parent_id'] && $msg['parent_content']): ?>
              <div class="reply-ref">
                <div class="reply-sender"><?= ($msg['parent_sender_id'] == $userId) ? 'أنت' : htmlspecialchars($msg['sender_full_name'] ?: 'المرسل') ?></div>
                <div class="reply-text"><?= htmlspecialchars(mb_substr($msg['parent_content'], 0, 50)) ?></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($msg['is_transfered'])): ?>
              <div class="transfer-badge"><i class="bi bi-share"></i> محولة من <?= htmlspecialchars($msg['sender_name'] ?? 'مستخدم') ?></div>
            <?php endif; ?>

            <div class="msg-text"><?= nl2br(htmlspecialchars(preg_replace('/\n\s*\n/', "\n", trim($msg['content'])))) ?></div>

            <?php if (!empty($msg['attachments'])):
              $atts = is_string($msg['attachments']) ? json_decode($msg['attachments'], true) : $msg['attachments'];
              if (is_array($atts)): foreach ($atts as $att):
                if (($att['type'] ?? '') === 'voice'): ?>
                <div class="wa-voice-msg" data-src="<?= htmlspecialchars($att['url'] ?? '') ?>">
                  <button class="play-btn" onclick="playVoice(this)"><i class="bi bi-play-fill"></i></button>
                  <div class="waveform" id="wf_<?= $msg['id'] ?>"><?php for($i=0;$i<30;$i++): ?><span class="bar" style="height:<?= rand(20,80) ?>%"></span><?php endfor; ?></div>
                  <span class="voice-dur"><?= $att['duration'] ?? '0:00' ?></span>
                </div>
                <?php else: ?>
                <div class="wa-attachment" onclick="dlFile('<?= htmlspecialchars($att['url'] ?? '') ?>', '<?= htmlspecialchars($att['name'] ?? 'ملف') ?>')">
                  <div class="att-icon"><i class="bi bi-file"></i></div>
                  <div class="att-info"><div class="att-name"><?= htmlspecialchars($att['name'] ?? 'ملف') ?></div><div class="att-size"><?= isset($att['size']) ? round($att['size']/1024) . ' KB' : '' ?></div></div>
                  <div class="att-dl" style="font-size:18px;"><i class="bi bi-download"></i></div>
                </div>
              <?php endif; endforeach; endif; endif; ?>

            <div class="wa-msg-meta">
              <span class="wa-msg-time"><?= formatTime($msg['created_at']) ?></span>
              <?php if ($isMine): ?>
                <span class="wa-msg-tick <?= $msg['status'] === 'read' ? 'read' : ($msg['status'] === 'delivered' ? 'delivered' : 'sent') ?>">
                  <?php if ($msg['status'] === 'read'): ?><i class="bi bi-check-all"></i>
                  <?php else: ?><i class="bi bi-check"></i>
                  <?php endif; ?>
                </span>
              <?php endif; ?>
            </div>

            <?php if (!$isMine && !$viewAllBot): ?>
            <div class="wa-actions-row">
              <button class="btn-action" onclick="event.stopPropagation();replyToMsg(<?= $msg['id'] ?>, '<?= addslashes(mb_substr(str_replace(["\r","\n"],' ',$msg['content']),0,30)) ?>')"><i class="bi bi-reply"></i> رد</button>
              <button class="btn-action" onclick="event.stopPropagation();openForward(<?= $msg['id'] ?>)"><i class="bi bi-share"></i> تحويل</button>
            </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
      <?php endforeach; ?>
    </div>

    <div class="wa-reply-indicator" id="replyIndicator">
      <div class="reply-info"><div class="reply-label" id="replyLabel">الرد على رسالة</div><div class="reply-preview" id="replyPreview"></div></div>
      <button class="cancel-reply" onclick="cancelReply()">&times;</button>
    </div>

    <div class="wa-input-area" id="waInputArea" style="position:relative;">
      <button class="wa-input-btn" onclick="toggleAttachMenu()" title="إرفاق"><i class="bi bi-plus-circle" style="font-size:26px;"></i></button>
      <div class="wa-attach-menu" id="attachMenu">
        <button class="wa-attach-item" onclick="document.getElementById('fileInput').click();hideAttachMenu()"><i class="bi bi-file-earmark" style="color:#54656f;"></i><span class="att-label">مستند</span></button>
        <button class="wa-attach-item" onclick="document.getElementById('fileInput').click();hideAttachMenu()" accept="image/*"><i class="bi bi-image" style="color:#f97316;"></i><span class="att-label">صور أو فيديو</span></button>
        <button class="wa-attach-item" onclick="startVoice();hideAttachMenu()"><i class="bi bi-mic" style="color:#ef4444;"></i><span class="att-label">رسالة صوتية</span></button>
      </div>
      <input type="file" id="fileInput" multiple onchange="document.getElementById('fileInput').accept='';uploadFiles(this.files)">
      <textarea id="msgInput" rows="1" placeholder="اكتب رسالة..." oninput="autoResize(this)"></textarea>
      <button class="wa-input-btn" id="voiceBtn" onclick="toggleRecord()" title="تسجيل صوتي"><i class="bi bi-mic"></i></button>
      <button class="wa-input-btn" id="sendBtn" onclick="sendMsg()" style="color:#00a884;font-size:22px;" title="إرسال"><svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="currentColor" viewBox="0 0 16 16"><path d="M15.854.146a.5.5 0 0 1 .11.54l-5.819 14.547a.75.75 0 0 1-1.329.124l-3.178-4.995L.643 7.184a.75.75 0 0 1 .124-1.33L15.314.037a.5.5 0 0 1 .54.11ZM6.636 10.07l2.761 4.338L14.13 2.576zm6.787-8.201L1.591 6.602l4.339 2.76z"/></svg></button>
    </div>
    <?php else: ?>
    <div class="wa-empty-state">
      <i class="bi bi-chat-dots"></i>
      <h4>محادثات MMC</h4>
      <p>اختر محادثة من القائمة أو ابدأ محادثة جديدة للتواصل مع فريق العمل</p>
      <div style="display:flex;gap:8px;justify-content:center;">
        <a href="../dashboard/dashboard.php" class="btn-accept" style="padding:8px 24px;font-size:14px;text-decoration:none;"><i class="bi bi-speedometer2 me-2"></i>لوحة التحكم</a>
        <button class="btn-accept" onclick="new bootstrap.Modal(document.getElementById('newConversationModal')).show()" style="padding:8px 24px;font-size:14px;"><i class="bi bi-plus-lg me-2"></i>محادثة جديدة</button>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- Forward Modal -->
<div class="modal fade" id="forwardModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--wa-header-bg);color:#fff;"><h5 class="modal-title">تحويل رسالة</h5><button type="button" class="btn-close" data-bs-dismiss="modal" style="filter:brightness(0) invert(1);"></button></div>
      <form method="post" action="?action=forward_message&conversation_id=<?= $conversationId ?>">
        <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
        <div class="modal-body">
          <input type="hidden" name="message_id" id="forwardMsgId">
          <div class="mb-3">
            <label class="form-label">إلى</label>
            <select name="to_user_id" class="form-select" required>
              <?php
              $usrStmt = $pdo->prepare("SELECT id, full_name, username FROM users WHERE is_active = 1 AND id != ? ORDER BY full_name");
              $usrStmt->execute([$userId]);
              while ($u = $usrStmt->fetch(PDO::FETCH_ASSOC)):
              ?>
              <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['full_name'] . ' (' . $u['username'] . ')') ?></option>
              <?php endwhile; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label">ملاحظة (اختياري)</label>
            <textarea name="note" class="form-control" rows="2" placeholder="أضف ملاحظة..."></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
          <button type="submit" class="btn" style="background:var(--wa-header-bg);color:#fff;"><i class="bi bi-share me-1"></i> تحويل</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- New Conversation Modal -->
<div class="modal fade" id="newConversationModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--wa-header-bg);color:#fff;"><h5 class="modal-title">محادثة جديدة</h5><button type="button" class="btn-close" data-bs-dismiss="modal" style="filter:brightness(0) invert(1);"></button></div>
      <form method="post" action="?action=create_conversation">
        <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label">العنوان (اختياري)</label>
            <input type="text" name="title" class="form-control" placeholder="اتركه فارغاً للمحادثات المباشرة">
          </div>
          <div class="mb-3">
            <label class="form-label">اختر المستخدمين</label>
            <select name="participants[]" class="form-select" multiple required style="min-height:120px">
              <?php
              $usrStmt2 = $pdo->prepare("SELECT id, full_name, username FROM users WHERE is_active = 1 AND id != ? ORDER BY full_name");
              $usrStmt2->execute([$userId]);
              while ($u = $usrStmt2->fetch(PDO::FETCH_ASSOC)):
              ?>
              <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['full_name'] . ' (' . $u['username'] . ')') ?></option>
              <?php endwhile; ?>
            </select>
            <small class="text-muted">اختر مستخدماً واحداً أو أكثر (Ctrl+click للتحديد المتعدد)</small>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
          <button type="submit" class="btn" style="background:var(--wa-header-bg);color:#fff;"><i class="bi bi-plus-lg me-1"></i> إنشاء</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
let replyToId = null;
let lastMsgId = <?= !empty($messages) ? end($messages)['id'] : 0 ?>;
let currentConv = <?= $conversationId ?: 0 ?>;
let firstUnreadId = <?= $firstUnreadId ?? 0 ?>;
let selectMode = false;
let selectedMsgs = new Set();
let pendingAttachments = [];

function toggleSelectMode() {
  selectMode = !selectMode;
  var main = document.getElementById('waMain');
  if (selectMode) {
    main.classList.add('wa-select-mode');
    document.querySelectorAll('#waMsgs .wa-bubble').forEach(el => {
      el.style.cursor = 'pointer';
    });
  } else {
    main.classList.remove('wa-select-mode');
    selectedMsgs.clear();
    document.querySelectorAll('#waMsgs .wa-bubble').forEach(el => {
      el.style.cursor = '';
    });
  }
}

function toggleMsgSel(el, e) {
  if (!selectMode) return;
  e?.stopPropagation();
  var id = el.getAttribute('data-id');
  if (!id) return;
  if (selectedMsgs.has(id)) { selectedMsgs.delete(id); el.classList.remove('selected'); }
  else { selectedMsgs.add(id); el.classList.add('selected'); }
}

function selectAll() {
  document.querySelectorAll('#waMsgs .wa-bubble').forEach(el => {
    var id = el.getAttribute('data-id');
    if (id) { selectedMsgs.add(id); el.classList.add('selected'); }
  });
}

function deleteSelected() {
  if (selectedMsgs.size === 0) { toast('اختر رسائل للحذف', 'error'); return; }
  if (!confirm('حذف ' + selectedMsgs.size + ' رسالة؟')) return;
  var ids = Array.from(selectedMsgs);
  fetch('?action=delete_messages&conversation_id=' + currentConv, {
    method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: 'ids=' + ids.join(',')
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    if (d.success) {
      toast('تم حذف ' + d.deleted + ' رسالة');
      ids.forEach(function(id) {
        var el = document.querySelector('[data-id="' + id + '"]');
        if (el) el.closest('.wa-bubble-wrap')?.remove();
      });
      selectedMsgs.clear();
      toggleSelectMode();
    } else toast(d.error || 'حدث خطأ', 'error');
  });
}

function archiveConv() {
  fetch('?action=archive_conversation&conversation_id=' + currentConv)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (d.success) { toast('تم أرشفة المحادثة'); setTimeout(function() { location.href = 'notifications.php'; }, 500); }
      else toast('حدث خطأ', 'error');
    });
}

function deleteConv(convId) {
  if (!confirm('هل تريد حذف هذه المحادثة؟ لا يمكن التراجع عن هذا الإجراء.')) return;
  var id = convId || currentConv;
  fetch('?action=delete_conversation&conversation_id=' + id, { method: 'POST' })
    .then(function() { location.href = 'notifications.php'; })
    .catch(function() { location.href = 'notifications.php'; });
}

function filterConversations(q) {
  q = q.trim().toLowerCase();
  document.querySelectorAll('#waConvList .wa-conv-item').forEach(function(el) {
    var name = el.getAttribute('data-name') || '';
    el.style.display = (!q || name.toLowerCase().includes(q)) ? '' : 'none';
  });
}

function toggleSidebar() {
  var sidebar = document.getElementById('waSidebar');
  var main = document.getElementById('waMain');
  if (sidebar.classList.contains('hide-mobile')) {
    sidebar.classList.remove('hide-mobile');
    main.classList.remove('show-mobile');
  } else {
    sidebar.classList.add('hide-mobile');
    main.classList.add('show-mobile');
  }
}

// على الجوال: إخفاء القائمة تلقائياً عند فتح محادثة
(function() {
  if (window.innerWidth <= 768 && (currentConv || <?= $viewAllBot ? 'true' : 'false' ?>)) {
    document.getElementById('waSidebar').classList.add('hide-mobile');
  }
})();

function scrollToMsg(targetId) {
  var c = document.getElementById('waMsgs');
  if (!c) return;
  setTimeout(function() {
    if (targetId) {
      var el = c.querySelector('[data-id="' + targetId + '"]');
      if (el) { el.scrollIntoView({ block: 'center', behavior: 'auto' }); return; }
    }
    c.scrollTop = c.scrollHeight;
  }, 100);
}
scrollToMsg(firstUnreadId);

function replyToMsg(id, preview) {
  replyToId = id;
  var ind = document.getElementById('replyIndicator');
  document.getElementById('replyLabel').textContent = 'الرد على رسالة';
  document.getElementById('replyPreview').textContent = preview || '...';
  ind.style.display = 'flex';
  document.getElementById('msgInput').focus();
}

function cancelReply() {
  replyToId = null;
  document.getElementById('replyIndicator').style.display = 'none';
}

function autoResize(el) {
  el.style.height = 'auto';
  el.style.height = Math.min(el.scrollHeight, 100) + 'px';
}

function sendMsg() {
  var input = document.getElementById('msgInput');
  var content = input.value.trim();
  if (!content && pendingAttachments.length === 0) return;
  if (!currentConv) return;
  input.disabled = true;
  var body = 'content=' + encodeURIComponent(content) + (replyToId ? '&parent_id=' + replyToId : '');
  if (pendingAttachments.length) body += '&attachments=' + encodeURIComponent(JSON.stringify(pendingAttachments));
  fetch('?action=ajax_send&conversation_id=' + currentConv, {
    method: 'POST',
    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
    body: body
  })
  .then(function(r) { return r.json(); })
  .then(function(d) {
    input.value = '';
    input.disabled = false;
    input.focus();
    autoResize(input);
    var replyPreview = replyToId ? document.getElementById('replyPreview').textContent : '';
    var replyLabel = replyToId ? document.getElementById('replyLabel').textContent : '';
    cancelReply();
    if (d.success) {
      appendMessage({
        id: d.message_id, 
        sender_id: <?= $userId ?>, 
        content: content, 
        created_at: new Date().toISOString(), 
        type: 'text', 
        status: 'sent', 
        parent_id: replyToId, 
        parent_content: d.parent_preview || replyPreview,
        parent_sender: d.parent_sender || replyLabel,
        is_transfered: 0, 
        forwarded_by_id: null, 
        sender_full_name: '', 
        sender_username: '', 
        is_read_by_me: 1, 
        transfered_from_name: null, 
        original_sender_name: null, 
        forwarded_by_name: null, 
        sender_name: '<?= addslashes($_SESSION['full_name'] ?? 'أنت') ?>', 
        attachments: pendingAttachments.length ? JSON.stringify(pendingAttachments) : null
      });
      pendingAttachments = [];
      lastMsgId = d.message_id;
      // إزالة معاينة الصوت
      var vp = document.getElementById('voicePreview');
      if (vp) vp.remove();
      refreshSidebar();
    }
  })
  .catch(function() { input.disabled = false; });
}

function appendMessage(msg) {
  var c = document.getElementById('waMsgs');
  if (!c) return;
  var isMine = msg.sender_id == <?= $userId ?>;
  var wrap = document.createElement('div');
  wrap.className = 'wa-bubble-wrap ' + (isMine ? 'outgoing' : 'incoming');
  var div = document.createElement('div');
  div.className = 'wa-bubble';
  div.setAttribute('data-id', msg.id);
  
  var html = '';
  
  // إظهار إشارة الرد
  if (msg.parent_id && msg.parent_content) {
    html += '<div class="reply-ref">';
    html += '<div class="reply-sender">' + escHtml(msg.parent_sender || 'المرسل') + '</div>';
    html += '<div class="reply-text">' + escHtml((msg.parent_content || '').substring(0, 50)) + '</div>';
    html += '</div>';
  }
  
  html += '<div class="msg-text">' + nl2br(escHtml(msg.content || '')) + '</div>';
  if (msg.attachments) {
    try {
      var atts = typeof msg.attachments === 'string' ? JSON.parse(msg.attachments) : msg.attachments;
      if (Array.isArray(atts)) atts.forEach(function(a) {
        if (a.type === 'voice') {
          html += '<div class="wa-voice-msg" data-src="' + escHtml(a.url) + '"><button class="play-btn" onclick="playVoice(this)"><i class="bi bi-play-fill"></i></button><div class="waveform">' + Array(30).fill(0).map(function() { return '<span class="bar" style="height:' + (20+Math.random()*60) + '%"></span>'; }).join('') + '</div><span class="voice-dur">' + (a.duration||'0:00') + '</span></div>';
        } else {
          html += '<div class="wa-attachment" onclick="dlFile(\'' + escHtml(a.url) + '\',\'' + escHtml(a.name||'') + '\')"><div class="att-icon"><i class="bi bi-file"></i></div><div class="att-info"><div class="att-name">' + escHtml(a.name||'ملف') + '</div><div class="att-size">' + (a.size ? Math.round(a.size/1024)+' KB' : '') + '</div></div><div class="att-dl"><i class="bi bi-download"></i></div></div>';
        }
      });
    } catch(e) {}
  }
  html += '<div class="wa-msg-meta"><span class="wa-msg-time">' + new Date().toLocaleTimeString('ar-SA', {hour:'2-digit',minute:'2-digit'}) + '</span><span class="wa-msg-tick sent"><i class="bi bi-check"></i></span></div>';
  div.innerHTML = html;
  wrap.appendChild(div);
  c.appendChild(wrap);
  scrollToMsg(0);
}

function uploadFiles(files) {
  if (!files.length) return;
  Array.from(files).forEach(function(file) {
    var fd = new FormData();
    fd.append('file', file);
    fetch('?action=upload_file', { method: 'POST', body: fd })
      .then(function(r) { return r.json(); })
      .then(function(d) {
        if (d.success) {
          pendingAttachments.push({url: d.url, name: d.name, size: d.size, type: d.type});
          toast('تم رفع: ' + d.name);
        } else toast(d.error || 'فشل الرفع', 'error');
      });
  });
  document.getElementById('fileInput').value = '';
}

function toggleAttachMenu() {
  var m = document.getElementById('attachMenu');
  m.classList.toggle('show');
}

function hideAttachMenu() {
  document.getElementById('attachMenu').classList.remove('show');
}

function toggleDotsMenu() {
  var m = document.getElementById('dotsMenu');
  m.classList.toggle('show');
}

document.addEventListener('click', function(e) {
  var dots = document.getElementById('dotsMenu');
  if (dots && !e.target.closest('.wa-chat-actions')) dots.classList.remove('show');
  var att = document.getElementById('attachMenu');
  if (att && !e.target.closest('.wa-input-btn')) att.classList.remove('show');
});

// Voice recording
var mediaRec = null;
var audioChunks = [];
var isRecording = false;
var recStartTime = 0;
var voiceTimer = null;

function getSupportedMime() {
  var types = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/ogg', 'audio/mp4'];
  for (var i = 0; i < types.length; i++) { try { if (MediaRecorder.isTypeSupported(types[i])) return types[i]; } catch(e) {} }
  return '';
}

function getMimeExt(mime) {
  if (!mime) return 'webm';
  if (mime.indexOf('mp4') !== -1) return 'mp4';
  if (mime.indexOf('ogg') !== -1) return 'ogg';
  return 'webm';
}

function toggleRecord() {
  if (isRecording) { stopRecord(); return; }
  if (!navigator.mediaDevices?.getUserMedia) { toast('التسجيل غير مدعوم في هذا المتصفح', 'error'); return; }
  navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, sampleRate: 48000 } })
    .then(function(stream) {
      var mime = getSupportedMime();
      mediaRec = new MediaRecorder(stream, mime ? { mimeType: mime } : {});
      audioChunks = [];
      mediaRec.ondataavailable = function(e) { if (e.data && e.data.size > 0) audioChunks.push(e.data); };
      mediaRec.onstop = function() {
        stream.getTracks().forEach(function(t) { t.stop(); });
        if (voiceTimer) { clearInterval(voiceTimer); voiceTimer = null; }
        var blob = new Blob(audioChunks, { type: mediaRec.mimeType || 'audio/webm' });
        var duration = Math.max(1, Math.round((Date.now() - recStartTime) / 1000));
        if (blob.size < 200) { toast('التسجيل فارغ', 'error'); return; }
        uploadVoice(blob, duration);
      };
      mediaRec.start(100);
      recStartTime = Date.now();
      isRecording = true;
      document.getElementById('voiceBtn').classList.add('recording');
      toast('جاري التسجيل... اضغط مرة أخرى للإيقاف');
    })
    .catch(function() { toast('الرجاء السماح بالميكروفون', 'error'); });
}

function stopRecord() {
  if (mediaRec && mediaRec.state !== 'inactive') mediaRec.stop();
  isRecording = false;
  document.getElementById('voiceBtn').classList.remove('recording');
}

function uploadVoice(blob, duration) {
  var fd = new FormData();
  var ext = getMimeExt(blob.type);
  fd.append('file', blob, 'voice_' + Date.now() + '.' + ext);
  fetch('?action=upload_file', { method: 'POST', body: fd })
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (d.success) {
        pendingAttachments.push({url: d.url, name: 'رسالة صوتية', size: blob.size, type: 'voice', duration: formatDuration(duration)});
        toast('تم تسجيل الرسالة الصوتية');
        // إظهار معاينة صوتية
        showVoicePreview(d.url, formatDuration(duration));
      }
    });
}

function showVoicePreview(url, duration) {
  var prevContainer = document.getElementById('voicePreview');
  if (!prevContainer) {
    prevContainer = document.createElement('div');
    prevContainer.id = 'voicePreview';
    prevContainer.className = 'wa-voice-preview-bar';
    var inputArea = document.getElementById('waInputArea');
    if (inputArea) {
      inputArea.insertBefore(prevContainer, inputArea.firstChild);
    }
  }
  prevContainer.innerHTML = '<i class="bi bi-mic-fill" style="color:#ef4444;"></i><span style="flex-grow:1;">رسالة صوتية - ' + duration + '</span>' +
    '<button class="play-btn" onclick="playPreviewVoice(this,\'' + url.replace(/'/g, "\\'") + '\')"><i class="bi bi-play-fill"></i></button>' +
    '<button onclick="removeVoicePreview()" style="background:none;border:none;cursor:pointer;color:#8696a0;font-size:16px;"><i class="bi bi-x"></i></button>';
}

function removeVoicePreview() {
  pendingAttachments = pendingAttachments.filter(function(a) { return a.type !== 'voice'; });
  var prev = document.getElementById('voicePreview');
  if (prev) prev.remove();
  autoResize(document.getElementById('msgInput'));
}

function playPreviewVoice(btn, url) {
  if (btn._audio) { btn._audio.pause(); btn._audio = null; btn.innerHTML = '<i class="bi bi-play-fill"></i>'; return; }
  btn.innerHTML = '<i class="bi bi-hourglass-split"></i>';
  var audio = new Audio();
  audio.onerror = function() { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; };
  audio.onended = function() { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; btn._audio = null; };
  audio.oncanplaythrough = function() {
    audio.play().then(function() {
      btn.innerHTML = '<i class="bi bi-pause-fill"></i>';
      btn._audio = audio;
    }).catch(function() { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; });
  };
  audio.src = url;
  audio.load();
}

function formatDuration(sec) {
  var m = Math.floor(sec / 60);
  var s = sec % 60;
  return m + ':' + (s < 10 ? '0' : '') + s;
}

function playVoice(btn) {
  var container = btn.closest('.wa-voice-msg');
  var src = container?.getAttribute('data-src');
  if (!src) { toast('الملف الصوتي غير متوفر', 'error'); return; }
  if (btn._audio) { btn._audio.pause(); btn._audio = null; btn.innerHTML = '<i class="bi bi-play-fill"></i>'; return; }
  btn.innerHTML = '<i class="bi bi-hourglass-split"></i>';
  var audio = new Audio();
  audio.preload = 'auto';
  audio.volume = 1.0;
  audio.onerror = function() { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; toast('تعذر تشغيل الملف الصوتي', 'error'); };
  audio.onended = function() { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; btn._audio = null; };
  audio.oncanplaythrough = function() {
    audio.play().then(function() {
      btn.innerHTML = '<i class="bi bi-pause-fill"></i>';
      btn._audio = audio;
    }).catch(function(e) { btn.innerHTML = '<i class="bi bi-play-fill"></i>'; });
  };
  audio.src = src;
  audio.load();
}

function dlFile(url, name) {
  var a = document.createElement('a');
  a.href = url;
  a.download = name || 'ملف';
  a.click();
}

function nl2br(s) { return (s+'').replace(/\n/g, '<br>'); }
function escHtml(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

function openForward(msgId) {
  document.getElementById('forwardMsgId').value = msgId;
  new bootstrap.Modal(document.getElementById('forwardModal')).show();
}

function setNote(actId) {
  var notes = prompt('ملاحظات (اختياري):');
  if (notes !== null) {
    document.getElementById('notes_' + actId).value = notes;
    return true;
  }
  return false;
}

function refreshSidebar() {
  if (!currentConv) return;
  fetch('?action=get_conversations')
    .then(function(r) { return r.json(); })
    .then(function(convs) {
      var list = document.getElementById('waConvList');
      if (!list) return;
      var items = {};
      list.querySelectorAll('a.wa-conv-item').forEach(function(el) {
        var href = el.getAttribute('href');
        var m = href.match(/conversation_id=(\d+)/);
        if (m) items[m[1]] = el;
      });
      convs.forEach(function(c) {
        var existing = items[c.id];
        if (!existing) return;
        list.removeChild(existing);
        var prev = existing.querySelector('.wa-conv-preview');
        if (prev) {
          var text = c.last_message || 'انقر لبدء المحادثة';
          if (c.last_sender_id == <?= $userId ?>) text = 'أنت: ' + text;
          prev.innerHTML = escHtml(text.substring(0, 45));
        }
        var time = existing.querySelector('.wa-conv-time');
        if (time && c.last_message_time) time.textContent = formatTimeAgo(new Date(c.last_message_time.replace(' ', 'T')));
        var badge = existing.querySelector('.wa-unread-badge');
        if (c.unread > 0) {
          if (!badge) {
            var b = document.createElement('span');
            b.className = 'wa-unread-badge';
            existing.appendChild(b);
          }
          var b = existing.querySelector('.wa-unread-badge');
          if (b) b.textContent = c.unread > 99 ? '99+' : c.unread;
        } else {
          if (badge) badge.remove();
        }
        list.insertBefore(existing, list.firstChild);
      });
    });
}

function toast(msg, type) {
  var c = document.getElementById('flashContainer') || (function() {
    var d = document.createElement('div');
    d.className = 'wa-flash';
    d.id = 'flashContainer';
    document.body.appendChild(d);
    return d;
  })();
  var al = document.createElement('div');
  al.className = 'alert alert-' + (type === 'error' ? 'danger' : 'success') + ' alert-dismissible fade show m-0';
  al.innerHTML = escHtml(msg) + '<button type="button" class="btn-close" data-bs-dismiss="alert" style="font-size:var(--font-size-sm)"></button>';
  c.appendChild(al);
  setTimeout(function() { al.remove(); }, 3000);
}

function playNotify() {
  try {
    var ctx = new (window.AudioContext || window.webkitAudioContext)();
    var o = ctx.createOscillator();
    var g = ctx.createGain();
    o.type = 'sine';
    o.frequency.value = 520;
    g.gain.setValueAtTime(0.15, ctx.currentTime);
    g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.3);
    o.connect(g);
    g.connect(ctx.destination);
    o.start(ctx.currentTime);
    o.stop(ctx.currentTime + 0.3);
  } catch(e) {}
}

// Auto-refresh
setInterval(function() {
  if (!currentConv) return;
  var inp = document.getElementById('msgInput');
  if (inp && document.activeElement === inp) return;
  if (isRecording) return;
  fetch('?action=get_messages&conversation_id=' + currentConv + '&after=' + lastMsgId)
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (!d.success || !d.messages || !d.messages.length) return;
      var c = document.getElementById('waMsgs');
      if (!c) return;
      var wasAtBottom = c.scrollTop + c.clientHeight >= c.scrollHeight - 40;
      var hasNew = false;
      d.messages.forEach(function(msg) {
        if (c.querySelector('[data-id="' + msg.id + '"]')) return;
        var isMine = msg.sender_id == <?= $userId ?>;
        if (!isMine) hasNew = true;
        if (msg.id > lastMsgId) lastMsgId = msg.id;
        var wrap = document.createElement('div');
        wrap.className = 'wa-bubble-wrap ' + (isMine ? 'outgoing' : 'incoming');
        var div = document.createElement('div');
        div.className = 'wa-bubble';
        div.setAttribute('data-id', msg.id);
        var html = '';
        if (!isMine && <?= isset($participants) && count($participants) > 1 ? 'true' : 'false' ?>) {
          html += '<div class="sender-name">' + escHtml(msg.sender_full_name || msg.sender_username || '') + '</div>';
        }
        if (msg.parent_id && msg.parent_content) {
          html += '<div class="reply-ref"><div class="reply-sender">' + (msg.parent_sender_id == <?= $userId ?> ? 'أنت' : escHtml(msg.sender_full_name || 'المرسل')) + '</div><div class="reply-text">' + escHtml((msg.parent_content||'').substring(0,50)) + '</div></div>';
        }
        if (msg.is_transfered) {
          html += '<div class="transfer-badge"><i class="bi bi-share"></i> محولة من ' + escHtml(msg.transfered_from_name || 'مستخدم') + '</div>';
        } else if (msg.forwarded_by_id) {
          html += '<div class="forward-badge"><i class="bi bi-forward"></i> تم تحويلها</div>';
        }
        html += '<div class="msg-text">' + nl2br(escHtml(msg.content)) + '</div>';
        if (msg.attachments) {
          try {
            var atts = typeof msg.attachments === 'string' ? JSON.parse(msg.attachments) : msg.attachments;
            if (Array.isArray(atts)) atts.forEach(function(a) {
              if (a.type === 'voice') {
                html += '<div class="wa-voice-msg" data-src="' + escHtml(a.url) + '"><button class="play-btn" onclick="playVoice(this)"><i class="bi bi-play-fill"></i></button><div class="waveform">' + Array(30).fill(0).map(function() { return '<span class="bar" style="height:' + (20+Math.random()*60) + '%"></span>'; }).join('') + '</div><span class="voice-dur">' + (a.duration||'0:00') + '</span></div>';
              } else {
                html += '<div class="wa-attachment" onclick="dlFile(\'' + escHtml(a.url) + '\',\'' + escHtml(a.name||'') + '\')"><div class="att-icon"><i class="bi bi-file"></i></div><div class="att-info"><div class="att-name">' + escHtml(a.name||'ملف') + '</div><div class="att-size">' + (a.size ? Math.round(a.size/1024)+' KB' : '') + '</div></div><div class="att-dl"><i class="bi bi-download"></i></div></div>';
              }
            });
          } catch(e) {}
        }
        html += '<div class="wa-msg-meta"><span class="wa-msg-time">' + new Date(msg.created_at).toLocaleTimeString('ar-SA', {hour:'2-digit',minute:'2-digit'}) + '</span>';
        if (isMine) {
          html += '<span class="wa-msg-tick ' + (msg.status === 'read' ? 'read' : 'sent') + '"><i class="bi bi-check' + (msg.status === 'read' ? '-all' : '') + '"></i></span>';
        }
        html += '</div>';
        if (!isMine) {
          html += '<div class="wa-actions-row"><button class="btn-action" onclick="event.stopPropagation();replyToMsg(' + msg.id + ', \'' + escHtml((msg.content||'').substring(0,30).replace(/["\n\r]/g,' ')) + '\')"><i class="bi bi-reply"></i> رد</button></div>';
        }
        div.innerHTML = html;
        wrap.appendChild(div);
        c.appendChild(wrap);
      });
      if (hasNew) playNotify();
      if (wasAtBottom) scrollToMsg(0);
      refreshSidebar();
    })
    .catch(function() {});
}, 15000);

function formatDateLabel(dateStr) {
  var d = new Date(dateStr.replace(' ', 'T'));
  var now = new Date();
  var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  var yesterday = new Date(today);
  yesterday.setDate(yesterday.getDate() - 1);
  var dDate = new Date(d.getFullYear(), d.getMonth(), d.getDate());
  if (dDate.getTime() === today.getTime()) return 'اليوم';
  if (dDate.getTime() === yesterday.getTime()) return 'أمس';
  return d.toLocaleDateString('ar-SA', { year: 'numeric', month: 'long', day: 'numeric' });
}

function timeAgo(dateStr) {
  if (!dateStr) return '';
  var d = new Date(dateStr.replace(' ', 'T'));
  var now = new Date();
  var diff = Math.floor((now - d) / 1000);
  if (diff < 60) return 'الآن';
  if (diff < 3600) return Math.floor(diff/60) + ' د';
  if (diff < 86400) return Math.floor(diff/3600) + ' س';
  return d.toLocaleDateString('ar-SA', { month: 'short', day: 'numeric' });
}

function formatTimeAgo(d) {
  var now = new Date();
  var diff = Math.floor((now - d) / 1000);
  if (diff < 60) return 'الآن';
  if (diff < 3600) return Math.floor(diff/60) + ' د';
  if (diff < 86400) return Math.floor(diff/3600) + ' س';
  return d.toLocaleDateString('ar-SA', { month: 'short', day: 'numeric' });
}

function startVoice() {
  document.getElementById('voiceBtn').click();
}

// Long-press context menu for mobile
(function() {
  var longPressTimer = null;
  var activeMsgId = null;
  var menuEl = null;
  
  function createContextMenu() {
    if (menuEl) return;
    menuEl = document.createElement('div');
    menuEl.id = 'msgContextMenu';
    menuEl.className = 'wa-msg-context-menu';
    menuEl.innerHTML = 
      '<button onclick="editMessage(' + (activeMsgId||0) + ')"><i class="bi bi-pencil"></i> تعديل</button>' +
      '<button onclick="openForward(' + (activeMsgId||0) + ');hideContextMenu();"><i class="bi bi-share"></i> تحويل</button>' +
      '<button style="color:#ef4444;" onclick="deleteSingleMsg(' + (activeMsgId||0) + ')"><i class="bi bi-trash" style="color:#ef4444;"></i> حذف</button>';
    document.body.appendChild(menuEl);
    menuEl.addEventListener('click', function(e) { e.stopPropagation(); });
  }
  
  function showContextMenu(x, y, msgId) {
    createContextMenu();
    activeMsgId = msgId;
    menuEl.innerHTML = 
      '<button onclick="editMessage(' + msgId + ')"><i class="bi bi-pencil"></i> تعديل</button>' +
      '<button onclick="openForward(' + msgId + ');hideContextMenu();"><i class="bi bi-share"></i> تحويل</button>' +
      '<button style="color:#ef4444;" onclick="deleteSingleMsg(' + msgId + ')"><i class="bi bi-trash" style="color:#ef4444;"></i> حذف</button>';
    menuEl.style.left = Math.min(x, window.innerWidth - 180) + 'px';
    menuEl.style.top = Math.min(y, window.innerHeight - 150) + 'px';
    menuEl.classList.add('show');
  }
  
  window.hideContextMenu = function() {
    if (menuEl) menuEl.classList.remove('show');
    activeMsgId = null;
  };
  
  window.deleteSingleMsg = function(msgId) {
    hideContextMenu();
    if (!confirm('حذف هذه الرسالة؟')) return;
    fetch('?action=delete_messages&conversation_id=' + currentConv, {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: 'ids=' + msgId
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (d.success) {
        var el = document.querySelector('[data-id="' + msgId + '"]');
        if (el) el.closest('.wa-bubble-wrap')?.remove();
        toast('تم حذف الرسالة');
      }
    });
  };
  
  window.editMessage = function(msgId) {
    hideContextMenu();
    var bubble = document.querySelector('.wa-bubble[data-id="' + msgId + '"]');
    if (!bubble) return;
    var msgText = bubble.querySelector('.msg-text');
    if (!msgText) return;
    var currentContent = msgText.innerText || msgText.textContent || '';
    var newContent = prompt('تعديل الرسالة:', currentContent);
    if (newContent === null || newContent === currentContent) return;
    
    fetch('?action=edit_message&conversation_id=' + currentConv, {
      method: 'POST',
      headers: {'Content-Type': 'application/x-www-form-urlencoded'},
      body: 'message_id=' + msgId + '&content=' + encodeURIComponent(newContent)
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (d.success) {
        msgText.innerHTML = nl2br(escHtml(newContent));
        toast('تم تعديل الرسالة');
      } else {
        toast(d.error || 'فشل التعديل', 'error');
      }
    });
  };
  
  document.addEventListener('click', hideContextMenu);
  
  // Attach long-press to all message bubbles
  document.getElementById('waMsgs')?.addEventListener('touchstart', function(e) {
    var bubble = e.target.closest('.wa-bubble');
    if (!bubble) return;
    var msgId = parseInt(bubble.getAttribute('data-id'));
    if (!msgId) return;
    
    longPressTimer = setTimeout(function() {
      var touch = e.touches[0] || e.changedTouches[0];
      showContextMenu(touch.clientX, touch.clientY, msgId);
      navigator.vibrate?.(50);
    }, 800);
  }, {passive: true});
  
  document.getElementById('waMsgs')?.addEventListener('touchend', function() {
    clearTimeout(longPressTimer);
  });
  
  document.getElementById('waMsgs')?.addEventListener('touchmove', function() {
    clearTimeout(longPressTimer);
  });
})();
</script>
