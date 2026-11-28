<?php
define('ACCESS_ALLOWED', true);
require_once '../../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false]);
    exit;
}

$userId = (int)$_SESSION['user_id'];

try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count
        FROM messages m
        INNER JOIN conversation_participants cp ON m.conversation_id = cp.conversation_id
        LEFT JOIN message_reads mr ON mr.message_id = m.id AND mr.user_id = ?
        WHERE cp.user_id = ? AND cp.left_at IS NULL
          AND m.sender_id != ? AND mr.id IS NULL AND m.is_deleted = 0
    ");
    $stmt->execute([$userId, $userId, $userId]);
    $count = (int)($stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0);

    echo json_encode(['success' => true, 'unread_count' => $count]);
} catch (Exception $e) {
    error_log("get_unread_count error: " . $e->getMessage());
    echo json_encode(['success' => false]);
}
