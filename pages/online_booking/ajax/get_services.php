<?php
require_once dirname(__DIR__) . '/config.php';
header('Content-Type: application/json');

$doctorId = (int)($_GET['doctor_id'] ?? 0);
if (!$doctorId) { echo json_encode([]); exit; }

$stmt = $pdo->prepare("SELECT s.id, s.service_name_ar, s.price, s.currency, s.procedure_duration 
    FROM services s 
    JOIN employees e ON e.department_id = s.department_id 
    WHERE e.id = ? AND s.is_active = 1");
$stmt->execute([$doctorId]);
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);