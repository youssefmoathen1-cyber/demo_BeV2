<?php
// queue_manager.php

class MessageQueueManager {
    private $pdo;
    private $telegram;
    private $maxBatchSize = 50;
    
    public function __construct($pdo, $telegram) {
        $this->pdo = $pdo;
        $this->telegram = $telegram;
    }
    
    /**
     * إضافة رسالة إلى قائمة الانتظار
     */
    public function enqueue($chatId, $message, $parseMode = 'Markdown', $priority = 0, $scheduledAt = null) {
        $sql = "INSERT INTO message_queue (chat_id, message, parse_mode, priority, scheduled_at) 
                VALUES (?, ?, ?, ?, ?)";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute([$chatId, $message, $parseMode, $priority, $scheduledAt]);
    }
    
    /**
     * معالجة قائمة الانتظار - إرسال الرسائل المجدولة
     */
    public function processQueue($limit = null) {
        if ($limit === null) {
            $limit = $this->maxBatchSize;
        }
        
        $sql = "SELECT * FROM message_queue 
                WHERE status = 'pending' 
                AND (scheduled_at IS NULL OR scheduled_at <= NOW())
                ORDER BY priority DESC, created_at ASC 
                LIMIT ?";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$limit]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $results = [
            'total' => count($messages),
            'sent' => 0,
            'failed' => 0,
            'errors' => []
        ];
        
        foreach ($messages as $msg) {
            // تحديث الحالة إلى processing
            $this->updateStatus($msg['id'], 'processing');
            
            // محاولة الإرسال
            $result = $this->telegram->sendMessage(
                $msg['chat_id'], 
                $msg['message'], 
                $msg['parse_mode']
            );
            
            if ($result['success']) {
                $this->updateStatus($msg['id'], 'sent');
                $results['sent']++;
            } else {
                // فشل الإرسال - زيادة عدد المحاولات
                $newAttempts = $msg['attempts'] + 1;
                $errorMsg = $result['error'] ?? 'Unknown error';
                
                if ($newAttempts >= $msg['max_attempts']) {
                    // تجاوز عدد المحاولات - وضع الفشل النهائي
                    $this->updateStatus($msg['id'], 'failed', $newAttempts, $errorMsg);
                    $results['failed']++;
                } else {
                    // إعادة المحاولة لاحقاً (تأخير تصاعدي)
                    $delay = pow(2, $newAttempts) * 60; // 2^attempts دقائق
                    $scheduledAt = date('Y-m-d H:i:s', strtotime("+{$delay} seconds"));
                    
                    $sql = "UPDATE message_queue 
                            SET status = 'pending', 
                                attempts = ?, 
                                error_message = ?,
                                scheduled_at = ?
                            WHERE id = ?";
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute([$newAttempts, $errorMsg, $scheduledAt, $msg['id']]);
                    
                    $results['failed']++;
                    $results['errors'][] = "Message {$msg['id']} will retry (attempt {$newAttempts})";
                }
            }
        }
        
        return $results;
    }
    
    /**
     * تحديث حالة الرسالة في قائمة الانتظار
     */
    private function updateStatus($id, $status, $attempts = null, $errorMsg = null) {
        $sql = "UPDATE message_queue SET status = ?";
        $params = [$status];
        
        if ($attempts !== null) {
            $sql .= ", attempts = ?";
            $params[] = $attempts;
        }
        
        if ($errorMsg !== null) {
            $sql .= ", error_message = ?";
            $params[] = $errorMsg;
        }
        
        $sql .= " WHERE id = ?";
        $params[] = $id;
        
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }
    
    /**
     * تنظيف الرسائل القديمة
     */
    public function cleanup($days = 7) {
        $sql = "DELETE FROM message_queue 
                WHERE status IN ('sent', 'failed') 
                AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute([$days]);
    }
    
    /**
     * الحصول على إحصائيات قائمة الانتظار
     */
    public function getStats() {
        $sql = "SELECT status, COUNT(*) as count, 
                SUM(CASE WHEN attempts > 0 THEN 1 ELSE 0 END) as retries
                FROM message_queue 
                GROUP BY status";
        $stmt = $this->pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}