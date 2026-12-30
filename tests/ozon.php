<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/includes/ozon.php';
require_once dirname(__DIR__) . '/includes/delivery_availability.php';

function checkOzon(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "OK: $test\n";
}
class FakeOzon extends OzonClient {
    public array $calls = [];
    public bool $available = true;
    public function post(string $path, array $data, ?string $key = null): array {
        $this->calls[] = [$path, $data, $key];
        return match ($path) {
            '/v1/delivery-point/info' => ['delivery_points'=>[[
                'delivery_point_id'=>12, 'name'=>'Ozon', 'full_address'=>'Пенза, Мира 1',
                'coordinates'=>['latitude'=>53.2, 'longitude'=>45.0], 'is_active'=>true,
            ]]],
            '/v2/delivery/check-client' => ['available'=>$this->available, 'required_data'=>['email']],
            '/v2/order/checkout' => ['results'=>[['request_id'=>1, 'posting'=>['estimated_delivery_days'=>3]]]],
            '/v1/order/create' => ['order_number'=>'A1', 'postings'=>[['posting_number'=>'A1-1']]],
        };
    }
}
$api = new FakeOzon();
$input = ['fio'=>'Тест Тестов', 'phone'=>'+79000000000', 'email'=>'test@example.org',
    'fivepostPointId'=>'12', 'fivepostPointAddress'=>'подмена'];
$config = ['method_id'=>33, 'height_mm'=>30, 'width_mm'=>200, 'length_mm'=>300, 'weight_g'=>250];
$request = prepareOzonShipment($api, $input, $config, 2500, 2);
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
    checkOzon(count($api->calls) === 6, 'unavailable phone rejected before checkout');
}

checkOzon(ozonPoint(['is_active'=>false]) === null, 'inactive office hidden');
$input['fivepostPointId'] = '13';
try {
    prepareOzonShipment($api, $input, $config, 2500, 1);
    throw new RuntimeException('mismatched office accepted');
} catch (InvalidArgumentException $e) {
    checkOzon(count($api->calls) === 7, 'mismatched office rejected before transmitting phone');
}
$order['delivery_provider'] = 'ozon';
$order['fivepost_barcode'] = 'wrong';
checkOzon(orderDeliveryInfo($order)['tracking'] === 'A1-1', 'export uses Ozon posting number');
checkOzon(orderDeliveryInfo(['fivepost_barcode'=>'legacy'])['tracking'] === 'legacy', 'legacy orders stay on 5Post');
ob_start();
require dirname(__DIR__) . '/includes/email_templates/receipt.php';
$html = ob_get_clean();
checkOzon(str_contains($html, 'Доставка (Ozon)') && !str_contains($html, 'fivepost.ru'), 'receipt uses Ozon');
