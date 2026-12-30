<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/delivery_availability.php';
header('Content-Type: application/json; charset=utf-8');
$config = deliveryConfig($pdo);
if (!$config['ozon']) {
    http_response_code(503);
    exit(json_encode(['success'=>false, 'error'=>'Доставка Ozon отключена']));
}
$city = trim((string)($_GET['city'] ?? ''));
$params = [];
if (isset($_GET['bounds'])) {
    $values = explode(',', (string)$_GET['bounds']);
    if (count($values) !== 4 || count(array_filter($values, 'is_numeric')) !== 4) {
        http_response_code(400);
        exit('{"success":false}');
    }
    $where = 'lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?';
    $params = [$values[0], $values[2], $values[1], $values[3]];
} else {
    $search = trim((string)($_GET['search'] ?? '')) ?: ($city ?: 'Пенза');
    $terms = preg_split('/[\s,]+/u', mb_substr($search, 0, 120), 6, PREG_SPLIT_NO_EMPTY);
    foreach ($terms as $term) $params[] = '%' . addcslashes($term, '%_\\') . '%';
    $where = $params ? implode(' AND ', array_fill(0, count($params), 'full_address LIKE ?')) : '0';
}
if ($config['origin_point_id'] > 0) {
    $where .= ' AND id <> ?';
    $params[] = $config['origin_point_id'];
}
$stmt = $pdo->prepare("SELECT *, 'PVZ' AS type, '' AS work_hours FROM ozon_points WHERE $where LIMIT 300");
$stmt->execute($params);
echo json_encode(['success'=>true, 'points'=>$stmt->fetchAll(), 'city'=>$city], JSON_UNESCAPED_UNICODE);
