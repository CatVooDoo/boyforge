<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('{"success":false}');
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/delivery_availability.php';
require_once __DIR__ . '/../includes/checkout_pricing.php';
require_once __DIR__ . '/../includes/ozon.php';

try {
    $config = deliveryConfig($pdo);
    if (!$config['ozon']) throw new InvalidArgumentException('Доставка Ozon отключена.');
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) throw new InvalidArgumentException('Некорректный запрос.');
    $pointId = ozonPickupId($pdo, $input['point'] ?? null);
    $pricing = priceCheckout($pdo, $input);
    $qty = orderTotalUnits(['items' => $pricing['items']]);
    $result = quoteOzonDelivery(new OzonClient('ozon-quote-' . bin2hex(random_bytes(6))),
        $pointId, $config, $pricing['total'], $qty);
    echo json_encode(['success' => true, 'quote' => $result['quote'], 'goodsTotal' => $pricing['total']], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $invalid = $e instanceof InvalidArgumentException;
    http_response_code($invalid ? 422 : 503);
    echo json_encode(['success' => false, 'error' => $invalid ? $e->getMessage()
        : 'Не удалось рассчитать стоимость доставки Ozon. Повторите попытку позже.'], JSON_UNESCAPED_UNICODE);
}
