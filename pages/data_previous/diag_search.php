<?php
ob_start();
require_once '../../config/config.php';
require_once '../../includes/functions.php';

if (!hasPermission('data_previous', 'allow_view')) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'no_permission']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $term = isset($_GET['term']) ? cleanInput($_GET['term']) : 'test';
    
    // Test 1: basic connection
    $test1 = $pdo->query("SELECT COUNT(*) as cnt FROM patients")->fetch();
    
    // Test 2: buildWordSearchConditions
    $nameSearch = buildWordSearchConditions($term, ['first_name', 'father_name', 'last_name']);
    
    // Test 3: execute with named params
    $stmt = $pdo->prepare("SELECT id, patient_number, first_name, father_name, last_name, phone FROM patients WHERE is_active = 1 AND ({$nameSearch['conditions']} OR patient_number LIKE :search OR phone LIKE :search) ORDER BY first_name, last_name LIMIT 5");
    $stmt->bindValue(':search', "%{$term}%", PDO::PARAM_STR);
    foreach ($nameSearch['params'] as $k => $v) {
        $stmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $stmt->execute();
    $results = [];
    while ($row = $stmt->fetch()) {
        $fullName = trim($row['first_name'] . ' ' . ($row['father_name'] ?? '') . ' ' . $row['last_name']);
        $results[] = ['id' => $row['id'], 'label' => $fullName . ' (' . $row['patient_number'] . ')', 'value' => $row['patient_number'], 'phone' => $row['phone']];
    }
    
    echo json_encode([
        'success' => true,
        'patient_count' => $test1['cnt'],
        'term' => $term,
        'conditions' => $nameSearch['conditions'],
        'param_keys' => array_keys($nameSearch['params']),
        'results' => $results,
        'result_count' => count($results),
        'php_version' => PHP_VERSION,
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
}
