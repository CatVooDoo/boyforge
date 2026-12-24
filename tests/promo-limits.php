<?php
declare(strict_types=1);
// docker compose exec -T php php boyforge/tests/promo-limits.php
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/includes/order_logic.php';
$pdo->exec('CREATE TEMPORARY TABLE order_template LIKE orders');
$pdo->exec('CREATE TEMPORARY TABLE orders LIKE order_template');
$pdo->exec('CREATE TEMPORARY TABLE categories (id INT PRIMARY KEY, slug VARCHAR(20), name VARCHAR(20), is_active INT)');
$pdo->exec("INSERT INTO categories VALUES (1,'test','Тест',1)");
ensurePromoSchema($pdo);
$pdo->exec('CREATE TEMPORARY TABLE promo_template LIKE promocodes');
$pdo->exec('CREATE TEMPORARY TABLE promocodes LIKE promo_template');
$pdo->exec("INSERT INTO promocodes(code, category_id, discount_percent, activation_limit) VALUES('TEST', 1, 10, 1)");
$data = ['promoCode' => 'TEST', 'price' => '100'];
function rejectActivation(callable $fn): void {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('Unexpected activation');
}
foreach (['0', '-1', '1.2', 'abc'] as $bad) rejectActivation(fn() => parseActivationLimit($bad));
if (parseActivationLimit('') !== null || parseActivationLimit('1') !== 1) throw new RuntimeException('Invalid limit');
createUnpaidOrder($pdo, $data);
rejectActivation(fn() => findActivePromo($pdo, 'test'));
rejectActivation(fn() => createUnpaidOrder($pdo, $data));
$pdo->exec("UPDATE orders SET payment_status = 'canceled'");
createUnpaidOrder($pdo, $data);
foreach (['paid', 'refunded'] as $state) {
    $pdo->exec("UPDATE orders SET payment_status = '$state' WHERE payment_status <> 'canceled'");
    rejectActivation(fn() => createUnpaidOrder($pdo, $data));
}
$pdo->exec('UPDATE promocodes SET activation_limit = NULL');
createUnpaidOrder($pdo, $data);
echo "OK: activation limits, reservations, cancellations, refunds and unlimited use\n";
