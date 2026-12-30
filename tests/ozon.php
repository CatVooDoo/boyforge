<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/includes/ozon.php';
require_once dirname(__DIR__) . '/includes/delivery_availability.php';
require_once dirname(__DIR__) . '/includes/env.php';

function checkOzon(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "OK: $test\n";
}
class FakeOzon extends OzonClient {
    public array $calls = [];
    public bool $available = true;
    public bool $samePoint = false;
    public function post(string $path, array $data, ?string $key = null): array {
        $this->calls[] = [$path, $data, $key];
        return match ($path) {
            '/v1/delivery-point/info' => ['delivery_points'=>[[
                'delivery_point_id'=>12, 'name'=>'Ozon', 'full_address'=>'Пенза, Мира 1',
                'coordinates'=>['latitude'=>53.2, 'longitude'=>45.0], 'is_active'=>true,
            ]]],
            '/v2/delivery/check-client' => ['available'=>$this->available, 'required_data'=>['email']],
            '/v2/order/checkout' => ['results'=>[$this->samePoint
                ? ['request_id'=>1, 'error'=>['code'=>'same_delivery_point_error']]
                : ['request_id'=>1, 'posting'=>['estimated_delivery_days'=>3,
                    'estimated_delivery_cost'=>['amount'=>'104.28','currency_code'=>'RUB'],
                    'estimated_insurance_cost'=>['amount'=>'19.00','currency_code'=>'RUB']]]]],
            '/v1/order/create' => ['order_number'=>'A1', 'postings'=>[['posting_number'=>'A1-1']]],
        };
    }
}
$api = new FakeOzon();
$input = ['fio'=>'Тест Тестов', 'phone'=>'+79000000000', 'email'=>'test@example.org',
    'fivepostPointId'=>'12', 'deliveryQuoteCost'=>104.28, 'fivepostPointAddress'=>'подмена'];
$config = ['method_id'=>33, 'height_mm'=>30, 'width_mm'=>200, 'length_mm'=>300, 'weight_g'=>250];
$request = prepareOzonShipment($api, $input, $config, 2500, 2);
checkOzon($input['deliveryCost'] === 104.28, 'delivery cost excludes insurance');
checkOzon($input['fivepostPointAddress'] === 'Пенза, Мира 1' && $input['fivepostPointType'] === 'PVZ', 'server resolves address');
checkOzon($request['recipient']['email'] === $input['email'], 'email for guest');
$parcel = $request['postings'][0];
checkOzon($parcel['dimensions']['height_mm'] === 60 && $parcel['dimensions']['weight_g'] === 500
    && $parcel['declared_value']['amount'] === '2500.00', 'basket dimensions and declared value');
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE orders(order_id TEXT, ozon_order_number TEXT, ozon_posting_number TEXT, ozon_status TEXT)');
$pdo->exec("INSERT INTO orders(order_id) VALUES ('BF-TEST')");
$order = ['order_id'=>'BF-TEST', 'ozon_key'=>'fixed', 'ozon_payload'=>json_encode($request)];
processOzonOrder($pdo, $order, $api);
processOzonOrder($pdo, $order, $api);
checkOzon(count($api->calls) === 4 && $api->calls[3][2] === 'fixed' &&
    $pdo->query('SELECT ozon_posting_number FROM orders')->fetchColumn() === 'A1-1', 'duplicate payment does not create another shipment');
$api->available = false;
try {
    prepareOzonShipment($api, $input, $config, 2500, 1);
    throw new RuntimeException('unavailable phone accepted');
} catch (InvalidArgumentException $e) {
    checkOzon(count($api->calls) === 7, 'unavailable phone rejected before payment');
}

checkOzon(ozonPoint(['is_active'=>false]) === null, 'inactive office hidden');
$input['fivepostPointId'] = '13';
try {
    prepareOzonShipment($api, $input, $config, 2500, 1);
    throw new RuntimeException('mismatched office accepted');
} catch (InvalidArgumentException $e) {
    checkOzon(count($api->calls) === 9 && end($api->calls)[0] === '/v1/delivery-point/info', 'mismatched office rejected before transmitting phone');
}
$order['delivery_provider'] = 'ozon';
$order['fivepost_barcode'] = 'wrong';
checkOzon(orderDeliveryInfo($order)['tracking'] === 'A1-1', 'export uses Ozon posting number');
checkOzon(orderDeliveryInfo(['fivepost_barcode'=>'legacy'])['tracking'] === 'legacy', 'legacy orders stay on 5Post');
ob_start();
require dirname(__DIR__) . '/includes/email_templates/receipt.php';
$html = ob_get_clean();
checkOzon(str_contains($html, 'Доставка (Ozon)') && !str_contains($html, 'fivepost.ru'), 'receipt uses Ozon');

$pdo->exec('CREATE TABLE delivery_settings (id INT, method_id INT, fivepost INT, ozon INT)');
$pdo->exec('INSERT INTO delivery_settings VALUES (1,33,1,0)');
$GLOBALS['__ENV']['OZON_ORIGIN_POINT_33'] = '12';
$config += deliveryConfig($pdo);
$input['fivepostPointId'] = '12';
$api = new FakeOzon();
try {
    prepareOzonShipment($api, $input, $config, 3200, 1);
    throw new RuntimeException('origin accepted from stale checkout');
} catch (InvalidArgumentException $e) {
    checkOzon(!$api->calls && str_contains($e->getMessage(), 'другой ПВЗ'), 'origin rejected before sending any customer data');
}
$pdo->exec('UPDATE delivery_settings SET method_id=34');
$config = deliveryConfig($pdo) + $config;
prepareOzonShipment($api, $input, $config, 3200, 1);
checkOzon(count($api->calls) === 3, 'another shipment method can use this pickup point');
$api->samePoint = true;
try {
    prepareOzonShipment($api, $input, $config, 3200, 1);
    throw new RuntimeException('Ozon same_delivery_point_error ignored');
} catch (InvalidArgumentException $e) {
    checkOzon(str_contains($e->getMessage(), 'магазин сдаёт посылки'), 'Ozon origin error explains why another point is needed');
}

$api->samePoint = false;
foreach ([null, 0, '104.27', 123.28] as $wrong) {
    $input['deliveryQuoteCost'] = $wrong;
    try {
        prepareOzonShipment($api, $input, $config, 3200, 1);
        throw new RuntimeException('incorrect delivery fee accepted');
    } catch (InvalidArgumentException $e) {
        checkOzon(end($api->calls)[0] === '/v2/order/checkout' && str_contains($e->getMessage(), 'Стоимость доставки'), 'missing or stale quote rejected');
    }
}
$purchase = ['items'=>[['name'=>'Футболка', 'price'=>3200, 'qty'=>1]], 'delivery_cost'=>104.28, 'delivery_provider'=>'ozon'];
$prepay = buildYookassaPrepaymentItems($purchase['items'], 1, 104.28, 'BF-TEST', 'ozon');
$closing = buildYookassaClosingReceiptPayload($purchase, [], 1, 1);
$refund = buildYookassaRefundReceiptPayload($purchase, 3304.28, 'test', 1, 1);
foreach ([$prepay, $closing['items'], $refund['items']] as $rows) {
    checkOzon(count($rows) === 2 && $rows[1]['amount']['value'] === '104.28'
        && str_contains($rows[1]['description'], 'Ozon') && $rows[1]['payment_subject'] === 'service', 'Ozon fee is a separate receipt item');
}
checkOzon($closing['settlements'][0]['amount']['value'] === '3304.28', 'receipt total includes delivery exactly once');
$goodsOnly = buildYookassaRefundReceiptPayload($purchase, 3200, 'test', 1, 1);
checkOzon(count($goodsOnly['items']) === 1, 'goods-only refund excludes delivery');
