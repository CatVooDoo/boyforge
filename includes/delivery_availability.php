<?php
declare(strict_types=1);

// Временно отключено до переработки интеграции. Не влияет на существующие заказы.
const CDEK_CHECKOUT_ENABLED = false;

function requireCdekCheckoutEnabled(): void {
    if (CDEK_CHECKOUT_ENABLED) return;

    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => 'Этот способ доставки временно недоступен. Выберите 5Post.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function ozonConfigured(): bool {
    return env_get('OZON_CLIENT_ID') && env_get('OZON_CLIENT_SECRET');
}

function deliveryConfig(PDO $pdo): array {
    try {
        $config = $pdo->query('SELECT * FROM delivery_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        $config = false;
    }
    if (!$config) return ['fivepost' => true, 'ozon' => false];
    // У каждого метода отгрузки может быть свой пункт приёма отправлений.
    $config['origin_point_id'] = (int)env_get('OZON_ORIGIN_POINT_' . (int)$config['method_id']);
    $config['ozon'] = $config['ozon'] && ozonConfigured() && $config['synced_at']
        && $config['method_id'] == $config['synced_method'];
    if (!$config['ozon']) $config['fivepost'] = true;
    return $config;
}

// Старые заказы без delivery_provider обслуживает 5Post.
function orderDeliveryInfo(array $order): array {
    [$name, $id, $tracking, $status] = match ($order['delivery_provider'] ?? '') {
        'ozon' => ['Ozon', 'ozon_order_number', 'ozon_posting_number', 'ozon_status'],
        'cdek' => ['СДЭК', 'cdek_uuid', 'cdek_number', 'cdek_status'],
        default => ['5Post', 'fivepost_order_id', 'fivepost_barcode', 'fivepost_status'],
    };
    return [
        'name' => $name, 'id' => $order[$id] ?? null,
        'tracking' => $order[$tracking] ?? null, 'status' => $order[$status] ?? null,
    ];
}
