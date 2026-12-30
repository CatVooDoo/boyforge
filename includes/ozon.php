<?php
declare(strict_types=1);
require_once __DIR__ . '/order_logger.php';

class OzonClient {
    private string $token = '';
    private int $expires = 0;
    private ?CurlHandle $connection = null;

    public function __construct(private string $logId = 'ozon') {}

    public function post(string $path, array $data, ?string $key = null): array {
        if (!$this->token || time() + 60 >= $this->expires) {
            $auth = $this->request('https://xapi.ozon.ru/oauth/token', [
                'client_id' => env_get('OZON_CLIENT_ID'),
                'client_secret' => env_get('OZON_CLIENT_SECRET'),
                'grant_type' => 'client_credentials', 'scope' => ['delivery-api.all'],
            ], []);
            $this->token = $auth['access_token'] ?? '';
            if (!$this->token) throw new RuntimeException('Ozon OAuth');
            $this->expires = (int)($auth['expires_in'] ?? 0);
        }
        $headers = ['Authorization: Bearer ' . $this->token];
        if ($key) $headers[] = 'Idempotency-Key: ' . $key;
        $response = $this->request('https://api-delivery.ozon.ru' . $path, $data, $headers);
        if ($path === '/v2/order/checkout') {
            // Ozon возвращает отказ внутри HTTP 200. Не пишем в журнал получателя и тело ответа.
            $result = $response['results'][0] ?? [];
            $code = $result['error']['code'] ?? null;
            logOrderEvent($this->logId, 'ozon_checkout_result', [
                'point_id' => (int)$data['delivery']['delivery_point']['delivery_point_id'],
                'method_id' => (int)$data['postings'][0]['shipment_method_id'],
                'dimensions' => $data['postings'][0]['dimensions'],
                'matched_request' => (string)($result['request_id'] ?? '') === '1',
                'has_posting' => !empty($result['posting']),
                'error_code' => is_string($code) && preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $code) ? $code : null,
            ]);
        }
        return $response;
    }

    private function request(string $url, array $data, array $headers): array {
        $ch = $this->connection ??= curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        $headers[] = 'Content-Type: application/json';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_COOKIEFILE => '',
            CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR),
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
        ]);
        // Для testcookie повторяем POST только на исходном HTTPS-хосте.
        for ($i = 0; $i < 3; $i++) {
            $raw = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            logOrderEvent($this->logId, 'ozon_api', ['path' => parse_url($url, PHP_URL_PATH), 'http_code' => $status]);
            if (!in_array($status, [302, 307], true)) break;
            $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            if (!$next || parse_url($next, PHP_URL_SCHEME) !== 'https'
                || parse_url($next, PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST)
                || (parse_url($next, PHP_URL_PORT) ?? 443) !== 443
                || parse_url($next, PHP_URL_USER) !== null) break;
            curl_setopt($ch, CURLOPT_URL, $next);
        }
        $response = json_decode((string)$raw, true);
        if ($status < 200 || $status >= 300 || !is_array($response)) {
            throw new RuntimeException("Ozon HTTP $status", $status);
        }
        return $response;
    }
}

function ozonPoint(array $row): ?array {
    if (($row['is_active'] ?? false) !== true || empty($row['full_address']) ||
        empty($row['delivery_point_id']) || !isset($row['coordinates']['latitude'], $row['coordinates']['longitude'])) return null;
    return [
        'id' => (int)$row['delivery_point_id'], 'name' => ($row['name'] ?? '') ?: 'ПВЗ Ozon',
        'full_address' => $row['full_address'], 'lat' => $row['coordinates']['latitude'],
        'lng' => $row['coordinates']['longitude'],
    ];
}

function ozonPickupId(PDO $pdo, mixed $rawId): int {
    $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $stmt = $pdo->prepare('SELECT id FROM ozon_points WHERE id=?');
    if (!$id || !$stmt->execute([$id]) || !$stmt->fetchColumn()) {
        throw new InvalidArgumentException('Выберите пункт выдачи Ozon.');
    }
    return $id;
}

const OZON_ORIGIN_ERROR = 'В этом пункте магазин сдаёт посылки. Выберите другой ПВЗ Ozon для получения.';

function checkOzonDestination(int $id, array $config): void {
    if ($id === ($config['origin_point_id'] ?? null)) {
        throw new InvalidArgumentException(OZON_ORIGIN_ERROR);
    }
}

// Одинаковые параметры для предварительного расчёта и проверки перед платежом.
function quoteOzonDelivery(OzonClient $api, int $id, array $config, float $price, int $qty): array {
    checkOzonDestination($id, $config);
    $request = [
        'delivery' => ['delivery_point' => ['delivery_point_id' => $id]],
        'postings' => [[
            'request_id' => 1, 'shipment_method_id' => (int)$config['method_id'], 'cutoff_at' => null,
            'declared_value' => ['amount' => number_format($price, 2, '.', ''), 'currency_code' => 'RUB'],
            'dimensions' => [
                'weight_g' => $qty * $config['weight_g'], 'height_mm' => $qty * $config['height_mm'],
                'length_mm' => (int)$config['length_mm'], 'width_mm' => (int)$config['width_mm'],
            ],
        ]],
    ];
    try {
        $result = $api->post('/v2/order/checkout', $request)['results'][0] ?? [];
    } catch (RuntimeException $e) {
        if ($e->getCode() === 400) throw new InvalidArgumentException('Ozon не принял параметры посылки. Выберите другую службу.');
        throw $e;
    }
    if (($result['error']['code'] ?? null) === 'same_delivery_point_error') {
        throw new InvalidArgumentException(OZON_ORIGIN_ERROR);
    }
    if (!empty($result['error'])) {
        throw new InvalidArgumentException('Ozon не подтвердил доставку в этот пункт. Выберите другой ПВЗ или службу.');
    }
    if (!in_array($result['request_id'] ?? null, [1, '1'], true) || empty($result['posting'])) {
        throw new RuntimeException('Unexpected Ozon quote response');
    }
    $posting = $result['posting'];
    $fee = $posting['estimated_delivery_cost'] ?? [];
    $amount = $fee['amount'] ?? null;
    if (($fee['currency_code'] ?? '') !== 'RUB' || !is_numeric($amount)
        || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string)$amount) || (float)$amount <= 0) {
        throw new RuntimeException('Invalid Ozon delivery cost');
    }
    // Страхование указано отдельно и не входит в тариф покупателя.
    return ['request' => $request, 'quote' => [
        'cost' => (float)$amount, 'days' => (int)($posting['estimated_delivery_days'] ?? 0),
    ]];
}

function prepareOzonShipment(OzonClient $api, array &$input, array $config, float $price, int $qty): array {
    $id = (int)$input['fivepostPointId'];
    $phone = (string)($input['phone'] ?? '');
    if (!preg_match('/^\+7\d{10}$/D', $phone) || !trim((string)($input['fio'] ?? ''))) {
        throw new InvalidArgumentException('Проверьте ФИО и российский номер телефона.');
    }
    $calculation = quoteOzonDelivery($api, $id, $config, $price, $qty);
    $cost = $calculation['quote']['cost'];
    $shownCost = $input['deliveryQuoteCost'] ?? null;
    if (!is_numeric($shownCost) || (float)$shownCost !== $cost) {
        throw new InvalidArgumentException('Стоимость доставки изменилась. Выберите ПВЗ ещё раз и проверьте сумму.');
    }
    $input['deliveryCost'] = $cost;
    $request = $calculation['request'];
    $info = $api->post('/v1/delivery-point/info', ['delivery_point_ids' => [$id]]);
    $point = ozonPoint($info['delivery_points'][0] ?? []);
    if (!$point || $point['id'] !== $id) throw new InvalidArgumentException('Выберите другой пункт Ozon.');
    try {
        $client = $api->post('/v2/delivery/check-client', ['phone_number' => $phone]);
    } catch (RuntimeException $e) {
        if ($e->getCode() === 400) throw new InvalidArgumentException('Ozon не принял номер телефона. Проверьте номер.');
        throw $e;
    }
    if (($client['available'] ?? false) !== true) throw new InvalidArgumentException('Для этого номера доставка Ozon недоступна.');
    $input['fivepostPointName'] = $point['name'];
    $input['fivepostPointAddress'] = $point['full_address'];
    $input['fivepostPointType'] = 'PVZ';
    $request['recipient'] = ['phone_number' => $phone, 'full_name' => trim($input['fio'])];
    if (!empty($client['is_unregistered_recipient']) || in_array('email', $client['required_data'] ?? [], true)) {
        $request['recipient']['email'] = $input['email'];
    }
    return $request;
}

// Вызывается под блокировкой заказа. Повторный вебхук использует тот же запрос и UUID.
function processOzonOrder(PDO $pdo, array &$order, OzonClient $api): void {
    if (!empty($order['ozon_order_number'])) return;
    $id = $order['order_id'];
    try {
        $request = json_decode($order['ozon_payload'], true, 512, JSON_THROW_ON_ERROR);
        $request['order_external_id'] = $id;
        $request['postings'][0]['posting_external_id'] = $id;
        $request['postings'][0]['description'] = 'Одежда BOYFORGE';
        if (empty($order['ozon_key'])) throw new RuntimeException('Missing key');
        $created = $api->post('/v1/order/create', $request, $order['ozon_key']);
        if (empty($created['order_number']) || empty($created['postings'][0]['posting_number'])) {
            throw new RuntimeException('Incomplete response');
        }
        $order['ozon_order_number'] = $created['order_number'];
        $order['ozon_posting_number'] = $created['postings'][0]['posting_number'];
        $order['ozon_status'] = 'CREATED';
    } catch (Throwable $e) {
        $order['ozon_status'] = 'PENDING_REGISTRATION';
        logOrderEvent($id, 'ozon_registration_failed', ['exception' => get_class($e)]);
    }
    $pdo->prepare('UPDATE orders SET ozon_status=?, ozon_order_number=?, ozon_posting_number=? WHERE order_id=?')
        ->execute([$order['ozon_status'], $order['ozon_order_number'] ?? null, $order['ozon_posting_number'] ?? null, $id]);
}
