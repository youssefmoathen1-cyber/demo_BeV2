<?php
require_once dirname(__DIR__) . '/config.php';
header('Content-Type: application/json');

$doctorId = (int)($_GET['doctor_id'] ?? 0);
$date = $_GET['date'] ?? '';
$serviceId = (int)($_GET['service_id'] ?? 0);

if (!$doctorId || !$date) { echo json_encode([]); exit; }

$slots = getPublicSlots($pdo, $doctorId, $date, $serviceId);
echo json_encode($slots, JSON_UNESCAPED_UNICODE);