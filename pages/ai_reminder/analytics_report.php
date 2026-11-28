<?php
// analytics_report.php

class ReminderAnalytics {
    private $pdo;
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
    }
    
    /**
     * تقرير فعالية التذكيرات
     */
    public function getEffectivenessReport($startDate = null, $endDate = null) {
        if (!$startDate) $startDate = date('Y-m-d', strtotime('-30 days'));
        if (!$endDate) $endDate = date('Y-m-d');
        
        return [
            'summary' => $this->getSummaryStats($startDate, $endDate),
            'daily_trend' => $this->getDailyTrend($startDate, $endDate),
            'recipient_stats' => $this->getRecipientStats($startDate, $endDate),
            'response_rate' => $this->getResponseRate($startDate, $endDate),
            'best_timing' => $this->getBestTiming($startDate, $endDate),
            'top_issues' => $this->getTopIssues($startDate, $endDate)
        ];
    }
    
    /**
     * إحصائيات عامة
     */
    private function getSummaryStats($startDate, $endDate) {
        $sql = "SELECT 
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) as successful,
                    SUM(CASE WHEN status = 'FAILED' THEN 1 ELSE 0 END) as failed,
                    SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) as pending,
                    ROUND((SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as success_rate
                FROM reminder_logs 
                WHERE sent_at BETWEEN ? AND ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    /**
     * الاتجاه اليومي
     */
    private function getDailyTrend($startDate, $endDate) {
        $sql = "SELECT 
                    DATE(sent_at) as date,
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) as successful,
                    SUM(CASE WHEN status = 'FAILED' THEN 1 ELSE 0 END) as failed,
                    ROUND((SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as success_rate
                FROM reminder_logs 
                WHERE sent_at BETWEEN ? AND ?
                GROUP BY DATE(sent_at)
                ORDER BY date ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * إحصائيات حسب نوع المستلم
     */
    private function getRecipientStats($startDate, $endDate) {
        $sql = "SELECT 
                    recipient_type,
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) as successful,
                    SUM(CASE WHEN status = 'FAILED' THEN 1 ELSE 0 END) as failed,
                    ROUND((SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as success_rate,
                    ROUND(AVG(LENGTH(message)), 0) as avg_message_length
                FROM reminder_logs 
                WHERE sent_at BETWEEN ? AND ?
                GROUP BY recipient_type";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * معدل الاستجابة (إن وجدت ردود)
     */
    private function getResponseRate($startDate, $endDate) {
        // محاكاة - يمكن ربطها بجدول ردود المستخدمين
        $sql = "SELECT 
                    COUNT(DISTINCT rl.recipient_name) as unique_recipients,
                    COUNT(DISTINCT CASE WHEN rr.responded = 1 THEN rl.recipient_name END) as responded,
                    ROUND((COUNT(DISTINCT CASE WHEN rr.responded = 1 THEN rl.recipient_name END) / 
                           COUNT(DISTINCT rl.recipient_name)) * 100, 2) as response_rate
                FROM reminder_logs rl
                LEFT JOIN reminder_responses rr ON rl.id = rr.reminder_id
                WHERE rl.sent_at BETWEEN ? AND ?
                AND rl.status = 'SENT'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    /**
     * أفضل أوقات الإرسال
     */
    private function getBestTiming($startDate, $endDate) {
        $sql = "SELECT 
                    HOUR(sent_at) as hour,
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) as successful,
                    ROUND((SUM(CASE WHEN status = 'SENT' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as success_rate
                FROM reminder_logs 
                WHERE sent_at BETWEEN ? AND ?
                GROUP BY HOUR(sent_at)
                HAVING COUNT(*) >= 5
                ORDER BY success_rate DESC
                LIMIT 10";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * أهم المشاكل
     */
    private function getTopIssues($startDate, $endDate) {
        $sql = "SELECT 
                    response as error_message,
                    COUNT(*) as count
                FROM reminder_logs 
                WHERE status = 'FAILED'
                AND sent_at BETWEEN ? AND ?
                AND response IS NOT NULL
                GROUP BY response
                ORDER BY count DESC
                LIMIT 5";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * تصدير التقرير بصيغة PDF أو Excel
     */
    public function exportReport($format = 'pdf', $startDate = null, $endDate = null) {
        $data = $this->getEffectivenessReport($startDate, $endDate);
        
        if ($format === 'pdf') {
            return $this->generatePDF($data);
        } elseif ($format === 'excel') {
            return $this->generateExcel($data);
        }
        
        return $data;
    }
    
    /**
     * توليد PDF (باستخدام TCPDF أو مشابه)
     */
    private function generatePDF($data) {
        // يمكن استخدام مكتبة TCPDF أو FPDF
        require_once('tcpdf/tcpdf.php');
        
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('Clinic System');
        $pdf->SetTitle('Reminder Effectiveness Report');
        $pdf->AddPage();
        $pdf->SetFont('aealarabiya', '', 14);
        
        // ... بناء التقرير
        $html = $this->renderReportHTML($data);
        $pdf->writeHTML($html, true, false, true, false, '');
        
        $filename = 'report_' . date('Y-m-d') . '.pdf';
        $pdf->Output($filename, 'D');
        
        return $filename;
    }
}