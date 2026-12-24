<?php
declare(strict_types=1);
require_once __DIR__ . '/cdek.php';

/** Called under the per-order database lock. Never repeat an ambiguous POST. */
function processCdekOrder(PDO $pdo, array &$order, ?CdekClient $client = null): void
{
    $id = $order['order_id'];
    try {
        $client = $client ?? new CdekClient($order['delivery_mode']);
        if (!empty($order['cdek_uuid'])) {
            $response = $client->order($order['cdek_uuid']);
        } elseif (empty($order['cdek_status'])) {
            $pdo->prepare("UPDATE orders SET cdek_status = 'PROCESSING' WHERE order_id = ?")->execute([$id]);
            $order['cdek_status'] = 'PROCESSING';
            $response = $client->createOrder($order);
        } else {
            // A timeout may mean the API accepted the order. Manual reconciliation is required.
            return;
        }
        $state = CdekClient::orderState($response);
        if (!$state['uuid']) throw new RuntimeException('СДЭК не вернул UUID. Проверьте заказ перед повторной отправкой.');
        $pdo->prepare('UPDATE orders SET cdek_uuid = ?, cdek_number = ?, cdek_status = ?, cdek_error = ? WHERE order_id = ?')
            ->execute([$state['uuid'], $state['number'], $state['status'], $state['error'], $id]);
        $order['cdek_uuid'] = $state['uuid'];
        $order['cdek_number'] = $state['number'];
        $order['cdek_status'] = $state['status'];
        $order['cdek_error'] = $state['error'];
        logOrderEvent($id, 'cdek_order', ['mode' => $order['delivery_mode'], 'state' => $state]);
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE orders SET cdek_status = 'NEEDS_REVIEW', cdek_error = ? WHERE order_id = ?")
            ->execute([$e->getMessage(), $id]);
        $order['cdek_status'] = 'NEEDS_REVIEW';
        logOrderEvent($id, 'cdek_error', ['error' => $e->getMessage()]);
    }
}

function applyCdekQuote(array &$input, float $subtotal, int $totalUnits): float
{
    $cdek = new CdekClient();
    if (count(preg_split('/\s+/u', trim((string)($input['fio'] ?? '')), -1, PREG_SPLIT_NO_EMPTY)) < 2
        || !preg_match('/^\+7\d{10}$/', (string)($input['phone'] ?? ''))) {
        throw new RuntimeException('Укажите имя, фамилию и полный номер телефона получателя');
    }
    $code = (string)($input['fivepostPointId'] ?? '');
    if (!preg_match('/^[a-z0-9_-]{1,32}$/i', $code)) throw new RuntimeException('Выберите пункт СДЭК');
    $points = $cdek->points(['code' => $code]);
    $point = array_values(array_filter($points, static fn($p) => $p['id'] === $code))[0] ?? null;
    if (!$point) throw new RuntimeException('Пункт СДЭК недоступен');
    $quote = $cdek->quote($point, $subtotal, $totalUnits);
    $deliveryCost = round($quote['cost'], 2);
    if (($input['deliveryQuoteMode'] ?? '') !== $cdek->mode()
        || abs((float)($input['deliveryQuoteCost'] ?? -1) - $deliveryCost) > 0.009) {
        throw new RuntimeException('Условия доставки изменились. Выберите пункт ещё раз.');
    }
    // Sandbox shipments must not be coupled to a real payment.
    if ($cdek->mode() === 'sandbox' && !str_starts_with((string)env_get('YOOKASSA_SECRET_KEY'), 'test_')) {
        throw new RuntimeException('Для тестового СДЭК включите тестовый магазин ЮKassa. Реальная оплата отключена.');
    }
    $input['deliveryMode'] = $cdek->mode();
    $input['deliveryCost'] = $deliveryCost;
    $input['fivepostPointName'] = $point['name'];
    $input['fivepostPointAddress'] = $point['full_address'];
    $input['fivepostPointType'] = $point['type'];
    return $deliveryCost;
}
