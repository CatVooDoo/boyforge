<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/delivery_availability.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$input = json_decode((string)file_get_contents('php://input'), true);

if (!is_array($input)) {
    echo json_encode(['success' => false, 'error' => 'Invalid JSON'], JSON_UNESCAPED_UNICODE);
    exit;
}

$provider = $input['deliveryProvider'] ?? 'fivepost';
if (!in_array($provider, ['fivepost', 'ozon', 'cdek'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Неизвестная служба доставки'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($provider === 'cdek') requireCdekCheckoutEnabled();

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/order_logic.php';
require_once __DIR__ . '/../../includes/checkout_pricing.php';
require_once __DIR__ . '/../../includes/order_logger.php';

$email = trim((string)($input['email'] ?? ''));
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'error' => 'Valid email is required'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $config = deliveryConfig($pdo);
    if ($provider !== 'cdek' && !$config[$provider]) {
        throw new InvalidArgumentException('Служба доставки отключена. Обновите страницу.');
    }
    $pricing = priceCheckout($pdo, $input);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    http_response_code(503);
    error_log('[Checkout] Pricing failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Не удалось рассчитать заказ. Повторите попытку.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$verifiedItems = $pricing['items'];
$summary = summarizeOrderFields($verifiedItems);
$priceValue = $summary['price'];
$totalUnits = orderTotalUnits(['items' => $verifiedItems]);
$input['items'] = $verifiedItems;
$input['price'] = (string)$priceValue;
$input['productId'] = $summary['product_id'];
$input['productName'] = $summary['product_name'];
$input['gender'] = $summary['gender'];
$input['size'] = $summary['size'];
$input['promoCode'] = $pricing['promo']['code'] ?? null;
$input['discountAmount'] = $pricing['discount'];

// Resolve the office and tariff on the server; never trust browser prices or addresses.
$input['deliveryProvider'] = $provider;
$input['deliveryCost'] = 0;
$input['deliveryMode'] = 'production';
$deliveryCost = 0.0;
if ($provider === 'ozon') {
    require_once __DIR__ . '/../../includes/ozon.php';
    try {
        $pointId = filter_var($input['fivepostPointId'] ?? null, FILTER_VALIDATE_INT);
        $point = $pdo->prepare('SELECT id FROM ozon_points WHERE id=?');
        $point->execute([$pointId]);
        if (!$pointId || !$point->fetchColumn()) throw new InvalidArgumentException('Выберите пункт выдачи Ozon.');
        $input['fivepostPointId'] = (string)$pointId;
        $input['ozonPayload'] = prepareOzonShipment(new OzonClient('ozon-' . bin2hex(random_bytes(6))), $input, $config, $priceValue, $totalUnits);
    } catch (Throwable $e) {
        http_response_code($e instanceof InvalidArgumentException ? 422 : 503);
        echo json_encode(['success' => false, 'error' => $e instanceof InvalidArgumentException
            ? $e->getMessage() : 'Ozon временно недоступен. Повторите попытку позже.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if ($provider === 'cdek') {
    try {
        require_once __DIR__ . '/../../includes/cdek_orders.php';
        $deliveryCost = applyCdekQuote($input, $pricing['subtotal'], $totalUnits);
    } catch (Throwable $e) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
$totalValue = round($priceValue + $deliveryCost, 2);

$shopId = env_get('YOOKASSA_SHOP_ID');
$secretKey = env_get('YOOKASSA_SECRET_KEY');

if (empty($shopId) || empty($secretKey)) {
    echo json_encode(['success' => false, 'error' => 'YooKassa credentials not configured'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $orderId = createUnpaidOrder($pdo, $input);
} catch (InvalidArgumentException $e) {
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    error_log('[Checkout] Order creation failed: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Не удалось создать заказ. Повторите попытку.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (count($verifiedItems) === 1 && (int)$verifiedItems[0]['qty'] === 1) {
    $it0 = $verifiedItems[0];
    $description = "Оплата заказа {$orderId}: " . formatOrderItemTitle($it0, false);
} else {
    $description = "Оплата заказа {$orderId} ({$totalUnits} шт.): {$summary['product_name']}";
}

logOrderEvent($orderId, 'order_created', [
    'fio'          => $input['fio'] ?? '',
    'email'        => $email,
    'status'       => 'unpaid',
    'product_id'   => $summary['product_id'],
    'items'        => $verifiedItems,
    'total_units'  => $totalUnits,
    'price'        => $priceValue,
    'delivery'     => $deliveryCost,
    'promo_code'    => $input['promoCode'],
    'discount'     => $pricing['discount'],
    'subtotal'     => $pricing['subtotal'],
]);

$taxSystemCode = (int)(env_get('YOOKASSA_TAX_SYSTEM') ?: '1');
$vatCode = (int)(env_get('YOOKASSA_VAT_CODE') ?: '1');

$receiptItems = buildYookassaPrepaymentItems($verifiedItems, $vatCode, $deliveryCost, $orderId);

$paymentData = [
    'amount' => [
        'value'    => number_format($totalValue, 2, '.', ''),
        'currency' => 'RUB'
    ],
    'capture' => true,
    'confirmation' => [
        'type' => 'embedded'
    ],
    'description' => mb_substr($description, 0, 128),
    'metadata' => [
        'order_id' => $orderId
    ],
    'receipt' => [
        'customer' => [
            'email' => $email
        ],
        'items'           => $receiptItems,
        'tax_system_code' => $taxSystemCode
    ]
];

$idempotenceKey = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
    mt_rand(0, 0xffff), mt_rand(0, 0xffff),
    mt_rand(0, 0xffff),
    mt_rand(0, 0x0fff) | 0x4000,
    mt_rand(0, 0x3fff) | 0x8000,
    mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
);

$ch = curl_init('https://api.yookassa.ru/v3/payments');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 45);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($paymentData));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Idempotence-Key: ' . $idempotenceKey
]);
curl_setopt($ch, CURLOPT_USERPWD, $shopId . ':' . $secretKey);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($response === false) {
    cancelUnissuedOrder($pdo, $orderId);
    echo json_encode(['success' => false, 'error' => 'cURL error: ' . $error]);
    exit;
}

$responseData = json_decode((string)$response, true);

logOrderEvent($orderId, 'yookassa_payment_created', [
    'http_code' => $httpCode,
    'response'  => $responseData ?: $response
]);

if ($httpCode >= 200 && $httpCode < 300 && isset($responseData['confirmation']['confirmation_token'])) {
    $stmt = $pdo->prepare("UPDATE orders SET payment_transaction_id = :tx WHERE order_id = :oid");
    $stmt->execute([
        ':tx'  => $responseData['id'],
        ':oid' => $orderId
    ]);

    setcookie('bf_payment_' . $orderId, $responseData['id'], [
        'expires' => time() + 86400, 'path' => '/', 'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Lax'
    ]);
    echo json_encode([
        'success'            => true,
        'order_id'           => $orderId,
        'total_amount'       => number_format($totalValue, 2, '.', ''),
        'delivery_cost'      => number_format($deliveryCost, 2, '.', ''),
        'confirmation_token' => $responseData['confirmation']['confirmation_token'],
        'payment_id'         => $responseData['id']
    ]);
} else {
    cancelUnissuedOrder($pdo, $orderId);
    $errorMsg = 'YooKassa API Error';
    if (is_array($responseData) && isset($responseData['code'])) {
        $errorMsg = "ЮKassa [" . $responseData['code'] . "]: " . ($responseData['description'] ?? '');
        if (!empty($responseData['parameter'])) {
            $errorMsg .= " (Параметр: " . $responseData['parameter'] . ")";
        }
    } elseif ($httpCode) {
        $errorMsg .= " (HTTP $httpCode)";
    }

    echo json_encode([
        'success' => false,
        'error'   => $errorMsg,
        'details' => $responseData
    ], JSON_UNESCAPED_UNICODE);
}

function cancelUnissuedOrder(PDO $pdo, string $orderId): void {
    $pdo->prepare("UPDATE orders SET payment_status = 'canceled'
        WHERE order_id = ? AND payment_status = 'unpaid' AND COALESCE(payment_transaction_id, '') = ''")
        ->execute([$orderId]);
}
