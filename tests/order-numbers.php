<?php
declare(strict_types=1);
// docker compose exec -T php php boyforge/tests/order-numbers.php
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/includes/order_logic.php';
$pdo->exec('CREATE TEMPORARY TABLE order_template LIKE orders');
$pdo->exec('CREATE TEMPORARY TABLE orders LIKE order_template');
for ($i = 0; $i < 500; $i++) {
    $id = createUnpaidOrder($pdo, ['orderId' => 'BF-INJECTED', 'price' => '100']);
    if (!preg_match('/^BF-[0-9]{5}$/D', $id)) throw new RuntimeException('Unexpected order ID');
}
try {
    saveOrderToDb($pdo, ['orderId' => $id], 'paid');
    throw new RuntimeException('Duplicate accepted');
} catch (PDOException $e) {
    if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
}
if ((int)$pdo->query("SELECT COUNT(*) FROM orders WHERE client_order_id = order_id AND payment_status = 'unpaid'")->fetchColumn() !== 500) {
    throw new RuntimeException('Existing order overwritten');
}
echo "OK: 500 unique short IDs, matching client IDs and no duplicate overwrite\n";
