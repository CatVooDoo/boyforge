<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/functions.php';
requireAdminAuth();
require_once __DIR__ . '/../includes/delivery_availability.php';

$pageTitle = 'Доставка';
$config = deliveryConfig($pdo);
$fields = ['method_id'=>'ID метода отгрузки Ozon', 'weight_g'=>'Вес, г', 'length_mm'=>'Длина, мм',
    'width_mm'=>'Ширина, мм', 'height_mm'=>'Высота, мм'];
$pointCount = isset($config['id']) ? (int)$pdo->query('SELECT COUNT(*) FROM ozon_points')->fetchColumn() : 0;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($config['id'])) {
    try {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) throw new InvalidArgumentException('Обновите страницу.');
        $fivepost = isset($_POST['fivepost']);
        $ozon = isset($_POST['ozon']);
        if (!$fivepost && !$ozon) throw new InvalidArgumentException('Оставьте хотя бы одну службу доставки.');
        $values = [];
        foreach ($fields as $field => $label) {
            $value = filter_var($_POST[$field] ?? '', FILTER_VALIDATE_INT);
            if ($value === false || $value < 1 || ($field !== 'method_id' && $value > 100000)) {
                throw new InvalidArgumentException("Проверьте поле «$label».");
            }
            $values[$field] = $value;
        }
        if ($ozon && (!$pointCount || !ozonConfigured() || !$config['synced_at'] || $values['method_id'] !== (int)$config['synced_method'])) {
            throw new InvalidArgumentException('Сохраните параметры с выключенным Ozon, настройте ключи и загрузите ПВЗ для этого метода.');
        }
        $pdo->prepare('UPDATE delivery_settings SET fivepost=?, ozon=?, method_id=?, weight_g=?, length_mm=?, width_mm=?, height_mm=? WHERE id=1')
            ->execute([(int)$fivepost, (int)$ozon, ...array_values($values)]);
        header('Location: delivery.php?saved=1');
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="assets/css/cart_rules.css?v=<?= filemtime(__DIR__ . '/assets/css/cart_rules.css') ?>">
<div class="page-head"><h1 class="page-title">Доставка</h1></div>
<?php if (!isset($config['id'])): ?>
<div class="promo-feedback is-error">Для настройки выполните <code>php scripts/ozon.php install</code> в каталоге приложения.</div>
<?php else: ?>
<?php if ($error): ?><div class="promo-feedback is-error" role="alert"><?= htmlspecialchars($error) ?></div>
<?php elseif (isset($_GET['saved'])): ?><div class="promo-feedback" role="status">Настройки сохранены</div><?php endif; ?>
<section class="table-card promo-generator" style="max-width:620px">
<form method="post" class="promo-admin-form">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
  <h2>Службы в корзине</h2>
  <label><input type="checkbox" name="fivepost" <?= $config['fivepost'] ? 'checked' : '' ?>> 5Post</label>
  <label><input type="checkbox" name="ozon" <?= $config['ozon'] ? 'checked' : '' ?>> Ozon</label>
  <p>Доставку 5Post оплачивает магазин. Тариф Ozon добавляется к оплате покупателя. Изменения действуют для новых заказов.</p>
  <h2>Ozon Доставка</h2>
  <p>Ключи API <?= ozonConfigured() ? 'указаны' : 'не заданы в .env' ?>.
  ПВЗ (<?= $pointCount ?>) <?= $config['synced_at'] ? 'обновлены ' . htmlspecialchars($config['synced_at']) . ' для метода ' . (int)$config['synced_method'] : 'ещё не загружены' ?>.</p>
  <p>Укажите размеры одной упакованной вещи. В заказе из нескольких вещей суммируются вес и высота.</p>
  <?php foreach ($fields as $field => $label): ?>
    <label for="<?= $field ?>"><?= $label ?></label>
    <input required class="form-input" type="number" min="1" id="<?= $field ?>" name="<?= $field ?>"
      value="<?= htmlspecialchars((string)($_POST[$field] ?? ($config[$field] ?: ''))) ?>">
  <?php endforeach; ?>
  <p>Перед первым включением сохраните параметры и выполните <code>php scripts/ozon.php sync</code> на сервере. Повторите после смены метода отгрузки.</p>
  <button class="btn btn-primary" type="submit">Сохранить</button>
</form>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
