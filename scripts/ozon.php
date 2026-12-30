<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/delivery_availability.php';
require_once __DIR__ . '/../includes/ozon.php';

if (($argv[1] ?? '') === 'install') {
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/20261229_ozon.sql'));
    exit("Ozon schema installed\n");
}
if (($argv[1] ?? '') !== 'sync') exit("php scripts/ozon.php install|sync\n");
if (!$pdo->query("SELECT GET_LOCK('bf_ozon_sync',0)")->fetchColumn()) throw new RuntimeException('Синхронизация уже идёт');
$method = (int)(deliveryConfig($pdo)['method_id'] ?? 0);
if (!$method || !ozonConfigured()) throw new RuntimeException('Настройте Ozon в .env и админке');
$api = new OzonClient('ozon-sync-' . date('Ymd-His'));
$pdo->exec('CREATE TEMPORARY TABLE incoming_points LIKE ozon_points');

// Повторяем только чтение справочника при временных ошибках сети и ограничениях API.
function readOzonPage(OzonClient $api, string $path, array $data): array {
    for ($attempt = 0; ; $attempt++) {
        try {
            return $api->post($path, $data);
        } catch (RuntimeException $e) {
            $code = $e->getCode();
            if ($attempt >= 3 || ($code !== 0 && $code !== 429 && $code < 500)) throw $e;
            sleep(2 ** ($attempt + 1));
        }
    }
}

$cursor = null;
$seen = [];
do {
    $page = readOzonPage($api, '/v1/delivery-point/list', ['pagination' => ['cursor' => $cursor, 'limit' => 100]]);
    if (!is_array($page['delivery_points'] ?? null)) throw new RuntimeException('Invalid page');
    $ids = [];
    foreach ($page['delivery_points'] as $point) {
        if (in_array($method, (array)($point['shipment_method_ids'] ?? []), true)) $ids[] = $point['delivery_point_id'];
    }
    if ($ids) {
        $info = readOzonPage($api, '/v1/delivery-point/info', ['delivery_point_ids' => $ids]);
        if (!is_array($info['delivery_points'] ?? null)) throw new RuntimeException('Invalid info');
        $rows = [];
        foreach ($info['delivery_points'] as $row) {
            if ($point = ozonPoint($row)) $rows[] = array_values($point);
        }
        if ($rows) {
            $placeholders = implode(',', array_fill(0, count($rows), '(?,?,?,?,?)'));
            $pdo->prepare("REPLACE INTO incoming_points (id,name,full_address,lat,lng) VALUES $placeholders")
                ->execute(array_merge(...$rows));
        }
    }
    $cursor = $page['next_cursor'] ?? null;
    if ($cursor && isset($seen[$cursor])) throw new RuntimeException('Repeated cursor');
    if ($cursor !== null) $seen[$cursor] = true;
    if (count($seen) % 50 === 0) echo 'Обработано страниц: ' . count($seen) . PHP_EOL;
    usleep(100000);
} while ($cursor);
$count = $pdo->query('SELECT COUNT(*) FROM incoming_points')->fetchColumn();
if (!$count) throw new RuntimeException('Нет доступных ПВЗ');
$pdo->beginTransaction();
if ($method !== (int)$pdo->query('SELECT method_id FROM delivery_settings WHERE id=1 FOR UPDATE')->fetchColumn()) {
    throw new RuntimeException('Метод отгрузки изменён, повторите синхронизацию');
}
$pdo->exec('DELETE FROM ozon_points');
$pdo->exec('INSERT INTO ozon_points SELECT * FROM incoming_points');
$pdo->exec('UPDATE delivery_settings SET synced_method=method_id, synced_at=NOW() WHERE id=1');
$pdo->commit();
echo "ПВЗ Ozon: $count\n";
