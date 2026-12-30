<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/order_items.php';

requireAdminAuth();
require_once dirname(__DIR__) . '/includes/delivery_availability.php';

$pageTitle = 'Заказы (Закрывающие чеки)';
$csrfToken = getCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['retry_ozon'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Обновите страницу');
    }
    $id = (string)$_POST['retry_ozon'];
    $lockName = 'bf_order_' . md5($id);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$lockName]);
    if ($lock->fetchColumn()) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id=? AND payment_status='paid'
                AND delivery_provider='ozon' AND ozon_order_number IS NULL");
            $stmt->execute([$id]);
            if ($retry = $stmt->fetch()) {
                require_once dirname(__DIR__) . '/includes/ozon.php';
                processOzonOrder($pdo, $retry, new OzonClient($id));
            }
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }
    header('Location: orders.php');
    exit;
}

$stmt = $pdo->query("
    SELECT * FROM orders 
    WHERE payment_status = 'paid' 
    ORDER BY created_at DESC 
    LIMIT 200
");
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$settingsFile = dirname(__DIR__) . '/includes/settings.json';
$tgEnabled = true;
$tgToken = '';
$tgChatId = '';
if (file_exists($settingsFile)) {
    $settings = json_decode(file_get_contents($settingsFile), true) ?: [];
    if (isset($settings['tg_notifications_enabled'])) {
        $tgEnabled = (bool)$settings['tg_notifications_enabled'];
    }
    $tgToken = $settings['tg_bot_token'] ?? '';
    $tgChatId = $settings['tg_chat_id'] ?? '';
}

require __DIR__ . '/includes/header.php';
?>

<style>
.cancelled-row td {
    position: relative;
    opacity: 0.5;
}
.cancelled-row td::after {
    content: '';
    position: absolute;
    top: 50%;
    left: 0;
    width: 100%;
    height: 1px;
    background-color: #6b7280;
    pointer-events: none;
    z-index: 10;
}
#btnTgSettings .icon {
    transition: transform 0.6s ease-out;
}
#btnTgSettings:hover .icon {
    transform: rotate(720deg);
}

/* Color Palette & Stage Indicators */
.order-color-picker-wrap {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.order-palette-btn {
    width: 32px;
    height: 32px;
    border-radius: var(--radius-sm);
    background-color: #ffffff;
    border: 1px solid var(--border-color);
    color: #9ca3af;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.15s ease;
    padding: 0;
}
.order-palette-btn:hover {
    border-color: #141414;
    color: #141414;
}
.order-palette-btn.color-orange {
    background-color: #ea580c;
    border-color: #c2410c;
    color: #ffffff;
}
.order-palette-btn.color-orange:hover {
    background-color: #c2410c;
}
.order-palette-btn.color-teal {
    background-color: #0d9488;
    border-color: #0f766e;
    color: #ffffff;
}
.order-palette-btn.color-teal:hover {
    background-color: #0f766e;
}
.color-dropdown-menu {
    position: absolute;
    top: calc(100% + 4px);
    left: 0;
    z-index: 100;
    min-width: 170px;
    background: #ffffff;
    border: 1px solid var(--border-color);
    border-radius: var(--radius-sm);
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.08);
    padding: 6px;
    display: none;
    text-align: left;
}
.color-dropdown-menu.is-open {
    display: block;
}
.color-dropdown-header {
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: #9ca3af;
    font-weight: 700;
    padding: 6px 10px 4px;
}
.color-opt-btn {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 10px;
    border-radius: 6px;
    border: none;
    background: transparent;
    font-size: 12px;
    font-weight: 500;
    color: #141414;
    cursor: pointer;
    transition: background-color 0.15s;
    text-align: left;
}
.color-opt-btn:hover {
    background-color: #f4f4f5;
}
.color-opt-btn.active {
    background-color: #f0f0ee;
    font-weight: 600;
}
.color-dot {
    width: 12px;
    height: 12px;
    border-radius: 50%;
    flex-shrink: 0;
}
.dot-orange {
    background-color: #ea580c;
}
.dot-teal {
    background-color: #0d9488;
}
.dot-reset {
    border: 1.5px solid #9ca3af;
    background-color: transparent;
}
.color-check {
    margin-left: auto;
    opacity: 0;
    color: #141414;
    display: inline-flex;
    align-items: center;
}
.color-check svg {
    width: 14px;
    height: 14px;
}
.color-opt-btn.active .color-check {
    opacity: 1;
}
.color-dropdown-divider {
    height: 1px;
    background-color: #f0f0ee;
    margin: 4px 0;
}
.color-opt-reset {
    color: #6b7280;
}
.color-opt-reset:hover {
    color: #ef4444;
}

/* Stage Pill Badges */
.order-stage-pill {
    display: inline-flex;
    align-items: center;
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 3px 8px;
    border-radius: var(--radius-sm);
    line-height: 1.2;
}
.stage-pill-orange {
    background-color: #ea580c;
    color: #ffffff;
}
.stage-pill-teal {
    background-color: #0d9488;
    color: #ffffff;
}
.is-hidden {
    display: none !important;
}

/* Выраженные фоновые цвета строк карточек */
tr.order-color-orange td {
    background-color: #fff0e3 !important;
    border-bottom-color: #fcd5b8 !important;
}
tr.order-color-orange:hover td {
    background-color: #ffe4ce !important;
}
tr.order-color-orange td:first-child {
    border-left: 5px solid #ea580c !important;
}

tr.order-color-teal td {
    background-color: #e6f7f5 !important;
    border-bottom-color: #bbf0e7 !important;
}
tr.order-color-teal:hover td {
    background-color: #d6f2ee !important;
}
tr.order-color-teal td:first-child {
    border-left: 5px solid #0d9488 !important;
}
</style>

<div class="admin-main">
  <div class="admin-header-flex" style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 24px;">
    <h1 class="admin-title">Управление заказами и чеками</h1>
    <div style="display: flex; align-items: center; gap: 16px;">
        <button id="btnOpenReportModal" class="btn btn-secondary btn-sm" title="Выгрузка отчетов по заказам">
            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
            Отчет по заказам
        </button>
        <button id="btnTgSettings" class="btn btn-secondary btn-sm" title="Настройки Telegram">
            <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
            Настройки
        </button>
        <div style="display: flex; align-items: center; gap: 8px;">
            <span style="font-size: 14px; font-weight: 500; color: #4b5563;">Уведомления в Telegram</span>
            <label class="switch-label" title="Включить/выключить уведомления">
                <input type="checkbox" id="tgNotificationToggle" <?= $tgEnabled ? 'checked' : '' ?>>
                <span class="slider"></span>
            </label>
        </div>
    </div>
  </div>

  <div class="admin-card">
    <div style="padding: 20px;">
        <p style="margin-bottom: 0; color: #4b5563;">
            Здесь отображаются все оплаченные заказы. Для товаров, подлежащих маркировке (одежда), 
            перед передачей в службу доставки необходимо пробить закрывающий чек («Полный расчет») с указанием кода Честного ЗНАКа.
        </p>
    </div>

    <?php if (empty($orders)): ?>
      <div style="padding: 40px; text-align: center; color: #6b7280;">
        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-bottom: 16px; opacity: 0.5;"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <h3>Оплаченных заказов пока нет</h3>
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="admin-table">
          <thead>
            <tr>
              <th style="width: 48px; text-align: center; padding-left: 14px; padding-right: 6px;" title="Стадия заказа">
                <span style="opacity: 0.6;"><?= renderSvgIcon('palette', 'icon') ?></span>
              </th>
              <th>Дата и Заказ</th>
              <th>Покупатель</th>
              <th>Товар</th>
              <th>Доставка</th>
              <th>Закрывающий чек (Маркировка)</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($orders as $order): ?>
              <?php 
                $isCancelled = ($order['mark_code'] === '__CANCELLED__'); 
                $color = trim((string)($order['stage_color'] ?? ''));
              ?>
              <tr id="order-row-<?= htmlspecialchars($order['order_id']) ?>" 
                  class="order-row <?= $isCancelled ? 'cancelled-row' : '' ?> <?= $color ? 'order-color-' . htmlspecialchars($color) : '' ?>"
                  data-order="<?= htmlspecialchars($order['order_id']) ?>"
                  data-stage-color="<?= htmlspecialchars($color) ?>">
                <td style="text-align: center; padding-left: 14px; padding-right: 6px; width: 48px;">
                  <div class="order-color-picker-wrap">
                    <button type="button" 
                            class="order-palette-btn <?= $color ? 'has-color color-' . htmlspecialchars($color) : '' ?>" 
                            data-order="<?= htmlspecialchars($order['order_id']) ?>"
                            title="<?= $color === 'orange' ? 'Стадия: Сделан (нажмите для смены)' : ($color === 'teal' ? 'Стадия: Упакован (нажмите для смены)' : 'Отметить стадию') ?>">
                      <?= renderSvgIcon('palette', 'icon-palette') ?>
                    </button>
                    <div class="color-dropdown-menu">
                      <div class="color-dropdown-header">Стадия заказа</div>
                      <button type="button" class="color-opt-btn <?= $color === 'orange' ? 'active' : '' ?>" data-color="orange">
                        <span class="color-dot dot-orange"></span>
                        <span class="color-name">Сделан</span>
                        <span class="color-check"><?= renderSvgIcon('check', 'icon-check') ?></span>
                      </button>
                      <button type="button" class="color-opt-btn <?= $color === 'teal' ? 'active' : '' ?>" data-color="teal">
                        <span class="color-dot dot-teal"></span>
                        <span class="color-name">Упакован</span>
                        <span class="color-check"><?= renderSvgIcon('check', 'icon-check') ?></span>
                      </button>
                      <div class="color-dropdown-divider"></div>
                      <button type="button" class="color-opt-btn color-opt-reset <?= empty($color) ? 'active' : '' ?>" data-color="">
                        <span class="color-dot dot-reset"></span>
                        <span class="color-name">Сбросить отметку</span>
                      </button>
                    </div>
                  </div>
                </td>
                <td>
                  <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px; flex-wrap:wrap;">
                    <div style="font-weight:600;"><?= htmlspecialchars($order['order_id']) ?></div>
                    <span class="order-stage-pill stage-pill-orange <?= $color === 'orange' ? '' : 'is-hidden' ?>">Сделан</span>
                    <span class="order-stage-pill stage-pill-teal <?= $color === 'teal' ? '' : 'is-hidden' ?>">Упакован</span>
                  </div>
                  <div style="font-size:12px; color:#6b7280;"><?= htmlspecialchars($order['created_at']) ?></div>
                </td>
                <td>
                  <div><?= htmlspecialchars($order['fio']) ?></div>
                  <div style="font-size:12px; color:#6b7280;"><?= htmlspecialchars($order['phone']) ?></div>
                </td>
                <td>
                  <?php
                    $orderItems = normalizeOrderItems($order);
                    $orderUnits = expandOrderItemsToUnits($order);
                    $isMultiOrderRow = count($orderItems) > 1 || count($orderUnits) > 1;
                    $orderTotalPaid = number_format((float)$order['price'] + (float)($order['delivery_cost'] ?? 0), 2, '.', ' ');
                  ?>
                  <?php if (!$isMultiOrderRow): ?>
                    <div style="font-weight:500;"><?= htmlspecialchars((string)$orderItems[0]['name']) ?></div>
                    <div style="font-size:12px; color:#6b7280;">
                      <?= htmlspecialchars(implode(', ', array_filter([(string)$orderItems[0]['gender'], (string)$orderItems[0]['size']]))) ?: htmlspecialchars((string)$order['size']) ?> — <?= $orderTotalPaid ?> ₽
                    </div>
                  <?php else: ?>
                    <div style="display:inline-block; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; background:#141414; color:#fff; padding:2px 7px; border-radius:4px; margin-bottom:6px;">
                      Корзина · <?= count($orderUnits) ?> шт.
                    </div>
                    <div style="display:flex; flex-direction:column; gap:4px; margin-bottom:6px;">
                      <?php foreach ($orderItems as $oi): ?>
                        <div style="font-size:12.5px; line-height:1.35;">
                          <span style="font-weight:500;"><?= htmlspecialchars((string)$oi['name']) ?></span>
                          <span style="color:#6b7280;">(<?= htmlspecialchars(implode(', ', array_filter([(string)$oi['gender'], (string)$oi['size']]))) ?>)</span>
                          <?php if ((int)$oi['qty'] > 1): ?>
                            <strong>× <?= (int)$oi['qty'] ?></strong>
                          <?php endif; ?>
                        </div>
                      <?php endforeach; ?>
                    </div>
                    <div style="font-size:12px; font-weight:600; color:#111827;">Итого: <?= $orderTotalPaid ?> ₽</div>
                  <?php endif; ?>
                  <?php if (!empty($order['promo_code'])): ?>
                    <div style="font-size:11px; color:#2e7d32; margin-top:6px;">Промокод <?= htmlspecialchars((string)$order['promo_code']) ?> · −<?= number_format((float)($order['discount_amount'] ?? 0), 2, '.', ' ') ?> ₽</div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (($order['delivery_provider'] ?? 'fivepost') === 'cdek'): ?>
                    <div style="font-weight:600;">СДЭК<?= ($order['delivery_mode'] ?? '') === 'sandbox' ? ' · ТЕСТ' : '' ?></div>
                    <div><?= htmlspecialchars((string)($order['cdek_number'] ?? 'Ожидает регистрации')) ?></div>
                    <div style="font-size:12px; color:#6b7280;"><?= htmlspecialchars($order['fivepost_point_address']) ?></div>
                    <div style="font-size:12px;">Доставка: <?= number_format((float)($order['delivery_cost'] ?? 0), 2, '.', ' ') ?> ₽</div>
                    <div style="font-size:12px;"><?= htmlspecialchars((string)($order['cdek_status'] ?? 'PENDING')) ?></div>
                    <?php if (!empty($order['cdek_error'])): ?><div style="font-size:12px; color:#b91c1c;"><?= htmlspecialchars($order['cdek_error']) ?></div><?php endif; ?>
                    <?php if (CDEK_CHECKOUT_ENABLED && !empty($order['cdek_uuid'])): ?>
                      <button type="button" class="btn btn-sm" data-cdek-refresh="<?= htmlspecialchars($order['order_id']) ?>">Обновить статус</button>
                    <?php endif; ?>
                  <?php elseif ($order['delivery_provider'] === 'ozon'): ?>
                    <strong>Ozon · <?= htmlspecialchars($order['ozon_posting_number'] ?? 'Проверьте регистрацию') ?></strong>
                    <div>Доставка: <?= number_format((float)($order['delivery_cost'] ?? 0), 2, '.', ' ') ?> ₽</div>
                    <div><?= htmlspecialchars($order['fivepost_point_address']) ?></div>
                    <?php if (empty($order['ozon_order_number'])): ?>
                    <form method="post">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                      <button type="submit" class="btn btn-secondary btn-sm" name="retry_ozon" value="<?= htmlspecialchars($order['order_id']) ?>">Повторить регистрацию</button>
                    </form>
                    <?php endif; ?>
                  <?php elseif (($order['fivepost_status'] ?? '') !== 'PENDING_REGISTRATION' && !empty($order['fivepost_barcode'])): ?>
                    <div style="font-weight:600; color:#10b981;"><?= htmlspecialchars($order['fivepost_barcode']) ?></div>
                    <div style="font-size:12px; color:#6b7280;"><?= htmlspecialchars($order['fivepost_point_address']) ?></div>
                  <?php else: ?>
                    <span style="color:#ef4444; font-size:13px;">Нет штрихкода 5Post · проверьте регистрацию</span>
                  <?php endif; ?>
                </td>
                <td style="min-width: 340px;">
                  <?php if ($order['receipt_sent'] == 1): ?>
                    <div style="display:inline-flex; align-items:center; gap:6px; color:#10b981; font-size:14px; font-weight:500;">
                        <?= renderSvgIcon('check', 'icon') ?> Чек пробит
                    </div>
                    <?php $savedMarks = getOrderMarkCodes($order); ?>
                    <?php if (!empty($savedMarks)): ?>
                        <div style="font-size:11px; color:#6b7280; margin-top:4px; word-break: break-all; max-width: 280px; display:flex; flex-direction:column; gap:3px;">
                            <?php foreach ($savedMarks as $mIdx => $mcItem): ?>
                                <div><?= count($savedMarks) > 1 ? ('#' . ($mIdx + 1) . ': ') : '' ?><?= htmlspecialchars($mcItem) ?></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                  <?php elseif ($isCancelled): ?>
                    <div style="color:#ef4444; font-size:14px; font-weight:500;">
                        Отменено
                    </div>
                  <?php else: ?>
                    <div class="receipt-form-container">
                        <?php if (count($orderUnits) <= 1): ?>
                            <div style="display:flex; gap: 8px; margin-bottom: 8px;">
                                <input type="text" class="form-input mark-input" placeholder="Пикните сканером код маркировки" style="font-family: monospace; font-size:12px; flex: 1;" data-order="<?= htmlspecialchars($order['order_id']) ?>" data-unit-index="0">
                                <button type="button" class="btn btn-danger btn-sm cancel-order-btn" data-order="<?= htmlspecialchars($order['order_id']) ?>">
                                    Отменить
                                </button>
                            </div>
                        <?php else: ?>
                            <div style="display:flex; flex-direction:column; gap:6px; margin-bottom:8px;">
                                <?php foreach ($orderUnits as $uIdx => $unit): ?>
                                    <div>
                                        <div style="font-size:11px; color:#4b5563; margin-bottom:2px; font-weight:500;">
                                            #<?= $uIdx + 1 ?> · <?= htmlspecialchars($unit['label']) ?>
                                        </div>
                                        <input type="text" class="form-input mark-input" placeholder="Код маркировки #<?= $uIdx + 1 ?>" style="font-family: monospace; font-size:12px; width:100%;" data-order="<?= htmlspecialchars($order['order_id']) ?>" data-unit-index="<?= $uIdx ?>">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <div style="display:flex; gap:8px;">
                            <button type="button" class="btn-primary btn-sm send-receipt-btn" data-order="<?= htmlspecialchars($order['order_id']) ?>" style="flex: 1;">
                                <?= count($orderUnits) > 1 ? ('Отправить чек (' . count($orderUnits) . ' шт.)') : 'Отправить чек' ?>
                            </button>
                            <?php if (count($orderUnits) > 1): ?>
                                <button type="button" class="btn btn-danger btn-sm cancel-order-btn" data-order="<?= htmlspecialchars($order['order_id']) ?>">
                                    Отменить
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="receipt-status" style="font-size: 12px; margin-top: 6px; display: none;"></div>
                    </div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div id="cancelModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
    <div style="background:#fff; padding:24px; border-radius:8px; width:320px; text-align:center; box-shadow:0 4px 6px rgba(0,0,0,0.1);">
        <h3 style="margin-top:0; margin-bottom:16px; font-size:18px;">Вы точно хотите сделать отмену заказа?</h3>
        <div style="display:flex; gap:12px; justify-content:center;">
            <button id="cancelModalYes" class="btn btn-danger">Да</button>
            <button id="cancelModalNo" class="btn btn-secondary">Отмена</button>
        </div>
    </div>
</div>

<div id="tgSettingsModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
    <div style="background:#fff; padding:32px; border-radius:8px; width:520px; box-shadow:0 4px 6px rgba(0,0,0,0.1);">
        <h3 style="margin-top:0; margin-bottom:16px; font-size:18px;">Секреты Telegram</h3>
        <p style="font-size:13px; color:#6b7280; margin-bottom: 16px;">Укажите данные, чтобы уведомления приходили в нужный вам чат/группу. При пустых полях будут использоваться дефолтные из .env.</p>
        
        <div class="form-group" style="margin-bottom: 16px;">
            <label class="form-label">Telegram Bot Token (HTTP API):</label>
            <input type="text" id="tgBotTokenInput" class="form-input" value="<?= htmlspecialchars($tgToken) ?>" placeholder="Например: 123456:ABC-DEF1234ghIkl-zyx57W2v1u123ew11">
        </div>

        <div class="form-group" style="margin-bottom: 24px;">
            <label class="form-label">Telegram Chat ID (ID чата или канала):</label>
            <input type="text" id="tgChatIdInput" class="form-input" value="<?= htmlspecialchars($tgChatId) ?>" placeholder="Например: -1003895656779">
        </div>

        <div style="display:flex; gap:12px; justify-content:space-between; align-items:center; margin-top: 16px;">
            <button id="tgTestBtn" class="btn btn-secondary" style="font-size: 13px;">Отправить тест</button>
            <div style="display:flex; gap:12px;">
                <button id="tgSettingsClose" class="btn btn-secondary">Отмена</button>
                <button id="tgSettingsSave" class="btn btn-primary">Сохранить</button>
            </div>
        </div>
    </div>
</div>

<div id="orderReportModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
    <div style="background:#fff; padding:32px; border-radius:12px; width:520px; max-width:92%; box-shadow:0 10px 25px rgba(0,0,0,0.15);">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
            <h3 style="margin:0; font-size:18px; font-weight:700;">Отчет по заказам</h3>
            <button type="button" id="orderReportCloseCross" style="font-size:24px; line-height:1; color:#9ca3af; cursor:pointer; background:none; border:none;" title="Закрыть">&times;</button>
        </div>
        <p style="font-size:13px; color:#6b7280; margin-bottom: 20px;">
            Выберите период для формирования отчета в Excel (.xlsx). Вы можете сразу скачать файл или отправить его в рабочий Telegram-чат.
        </p>

        <!-- Быстрые пресеты дат -->
        <div style="margin-bottom: 16px;">
            <label class="form-label" style="margin-bottom:8px; display:block; font-size:12px; text-transform:uppercase; letter-spacing:0.5px; color:#6b7280;">Быстрый выбор периода:</label>
            <div style="display:flex; flex-wrap:wrap; gap:8px;">
                <button type="button" class="btn btn-secondary btn-sm preset-date-btn" data-preset="today">Сегодня</button>
                <button type="button" class="btn btn-secondary btn-sm preset-date-btn" data-preset="yesterday">Вчера</button>
                <button type="button" class="btn btn-secondary btn-sm preset-date-btn" data-preset="week">7 дней</button>
                <button type="button" class="btn btn-secondary btn-sm preset-date-btn" data-preset="month">Этот месяц</button>
                <button type="button" class="btn btn-secondary btn-sm preset-date-btn" data-preset="all">За всё время</button>
            </div>
        </div>

        <!-- Выбор дат -->
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:16px;">
            <div class="form-group">
                <label class="form-label" for="reportDateFrom">Дата с:</label>
                <input type="date" id="reportDateFrom" class="form-input" value="<?= date('Y-m-01') ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="reportDateTo">Дата по:</label>
                <input type="date" id="reportDateTo" class="form-input" value="<?= date('Y-m-d') ?>">
            </div>
        </div>

        <!-- Статус заказов -->
        <div class="form-group" style="margin-bottom: 24px;">
            <label class="form-label" for="reportStatusSelect">Статус заказов:</label>
            <select id="reportStatusSelect" class="form-input">
                <option value="paid" selected>Только оплаченные (без отмен)</option>
                <option value="all">Все заказы</option>
                <option value="cancelled">Только отмененные</option>
            </select>
        </div>

        <!-- Статус отправки / уведомление -->
        <div id="reportActionStatus" style="display:none; padding:10px 14px; border-radius:8px; margin-bottom:18px; font-size:13px;"></div>

        <!-- Действия -->
        <div style="display:flex; gap:10px; justify-content:space-between; align-items:center; flex-wrap:wrap;">
            <button type="button" id="orderReportClose" class="btn btn-secondary">Закрыть</button>
            <div style="display:flex; gap:10px;">
                <button type="button" id="btnSendReportTg" class="btn btn-secondary" style="display:inline-flex; align-items:center; gap:6px;">
                    <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>
                    <span>В Telegram</span>
                </button>
                <button type="button" id="btnDownloadReportExcel" class="btn btn-primary" style="display:inline-flex; align-items:center; gap:6px;">
                    <svg class="icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                    <span>Скачать Excel</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
<?php if (CDEK_CHECKOUT_ENABLED): ?>
document.querySelectorAll('[data-cdek-refresh]').forEach(button => {
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const response = await fetch('api_cdek_status.php', {
                method: 'POST', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({order_id: button.dataset.cdekRefresh, csrf_token: document.querySelector('meta[name="csrf-token"]').content})
            });
            const data = await response.json();
            if (!data.success) throw new Error(data.error);
            window.location.reload();
        } catch (error) {
            alert(error.message || 'Не удалось обновить статус СДЭК');
            button.disabled = false;
        }
    });
});
<?php endif; ?>
document.addEventListener('DOMContentLoaded', function() {
    const tgToggle = document.getElementById('tgNotificationToggle');
    if (tgToggle) {
        tgToggle.addEventListener('change', function() {
            fetch('api_tg_settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ enabled: this.checked })
            })
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    alert('Ошибка при сохранении настроек: ' + (data.error || 'Неизвестная ошибка'));
                    this.checked = !this.checked;
                } else {
                    document.getElementById('tgTestBtn').disabled = !this.checked;
                }
            })
            .catch(err => {
                alert('Сетевая ошибка при сохранении настроек');
                this.checked = !this.checked;
            });
        });
    }

    const tgSettingsModal = document.getElementById('tgSettingsModal');
    const btnTgSettings = document.getElementById('btnTgSettings');
    const tgSettingsClose = document.getElementById('tgSettingsClose');
    const tgSettingsSave = document.getElementById('tgSettingsSave');
    const tgTestBtn = document.getElementById('tgTestBtn');

    if (tgToggle && tgTestBtn) {
        tgTestBtn.disabled = !tgToggle.checked;
    }

    if (tgTestBtn) {
        tgTestBtn.addEventListener('click', function() {
            if (tgToggle && !tgToggle.checked) {
                alert('Включите уведомления (тумблер) перед отправкой теста!');
                return;
            }
            const originalText = this.textContent;
            this.textContent = 'Отправка...';
            this.disabled = true;

            fetch('api_tg_test.php', { method: 'POST' })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('Тестовое сообщение успешно отправлено!');
                } else {
                    alert('Ошибка: ' + (data.error || 'Неизвестная ошибка'));
                }
            })
            .catch(err => alert('Сетевая ошибка'))
            .finally(() => {
                this.textContent = originalText;
                this.disabled = false;
            });
        });
    }

    if (btnTgSettings && tgSettingsModal) {
        btnTgSettings.addEventListener('click', () => {
            tgSettingsModal.style.display = 'flex';
        });

        tgSettingsClose.addEventListener('click', () => {
            tgSettingsModal.style.display = 'none';
        });

        tgSettingsSave.addEventListener('click', function() {
            const token = document.getElementById('tgBotTokenInput').value.trim();
            const chatId = document.getElementById('tgChatIdInput').value.trim();
            
            const originalText = this.textContent;
            this.textContent = 'Сохранение...';
            this.disabled = true;

            fetch('api_tg_settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    tg_bot_token: token,
                    tg_chat_id: chatId
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    tgSettingsModal.style.display = 'none';
                    alert('Настройки Telegram успешно сохранены!');
                } else {
                    alert('Ошибка: ' + (data.error || 'Неизвестная ошибка'));
                }
            })
            .catch(err => alert('Сетевая ошибка'))
            .finally(() => {
                this.textContent = originalText;
                this.disabled = false;
            });
        });
    }

    // --- Модальное окно выгрузки отчетов по заказам ---
    const orderReportModal = document.getElementById('orderReportModal');
    const btnOpenReportModal = document.getElementById('btnOpenReportModal');
    const orderReportClose = document.getElementById('orderReportClose');
    const orderReportCloseCross = document.getElementById('orderReportCloseCross');
    const reportDateFrom = document.getElementById('reportDateFrom');
    const reportDateTo = document.getElementById('reportDateTo');
    const reportStatusSelect = document.getElementById('reportStatusSelect');
    const reportActionStatus = document.getElementById('reportActionStatus');
    const btnDownloadReportExcel = document.getElementById('btnDownloadReportExcel');
    const btnSendReportTg = document.getElementById('btnSendReportTg');

    if (btnOpenReportModal && orderReportModal) {
        btnOpenReportModal.addEventListener('click', () => {
            if (reportActionStatus) {
                reportActionStatus.style.display = 'none';
            }
            orderReportModal.style.display = 'flex';
        });
    }

    const closeReportModal = () => {
        if (orderReportModal) {
            orderReportModal.style.display = 'none';
        }
    };

    if (orderReportClose) orderReportClose.addEventListener('click', closeReportModal);
    if (orderReportCloseCross) orderReportCloseCross.addEventListener('click', closeReportModal);

    // Пресеты дат
    const formatYmd = (d) => {
        const year = d.getFullYear();
        const month = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    };

    document.querySelectorAll('.preset-date-btn').forEach(presetBtn => {
        presetBtn.addEventListener('click', function() {
            const preset = this.getAttribute('data-preset');
            const now = new Date();
            let from = new Date();
            let to = new Date();

            if (preset === 'today') {
                from = now;
                to = now;
            } else if (preset === 'yesterday') {
                from = new Date(now);
                from.setDate(now.getDate() - 1);
                to = new Date(from);
            } else if (preset === 'week') {
                from = new Date(now);
                from.setDate(now.getDate() - 6);
                to = now;
            } else if (preset === 'month') {
                from = new Date(now.getFullYear(), now.getMonth(), 1);
                to = now;
            } else if (preset === 'all') {
                from = new Date(2024, 0, 1);
                to = now;
            }

            if (reportDateFrom) reportDateFrom.value = formatYmd(from);
            if (reportDateTo) reportDateTo.value = formatYmd(to);
        });
    });

    // Скачивание Excel
    if (btnDownloadReportExcel) {
        btnDownloadReportExcel.addEventListener('click', function() {
            const from = reportDateFrom ? reportDateFrom.value : '';
            const to = reportDateTo ? reportDateTo.value : '';
            const status = reportStatusSelect ? reportStatusSelect.value : 'paid';

            if (!from || !to) {
                alert('Пожалуйста, выберите диапазон дат.');
                return;
            }

            const downloadUrl = 'api_export_orders.php?action=download&date_from=' + encodeURIComponent(from) + '&date_to=' + encodeURIComponent(to) + '&status=' + encodeURIComponent(status);
            window.location.href = downloadUrl;
        });
    }

    // Отправка в Telegram
    if (btnSendReportTg) {
        btnSendReportTg.addEventListener('click', function() {
            const from = reportDateFrom ? reportDateFrom.value : '';
            const to = reportDateTo ? reportDateTo.value : '';
            const status = reportStatusSelect ? reportStatusSelect.value : 'paid';

            if (!from || !to) {
                alert('Пожалуйста, выберите диапазон дат.');
                return;
            }

            const originalHtml = this.innerHTML;
            this.innerHTML = '<span>Отправка...</span>';
            this.disabled = true;

            if (reportActionStatus) {
                reportActionStatus.style.display = 'block';
                reportActionStatus.style.background = '#f1f5f9';
                reportActionStatus.style.color = '#475569';
                reportActionStatus.style.border = '1px solid #e2e8f0';
                reportActionStatus.textContent = 'Формирование отчета и отправка в Telegram...';
            }

            const params = new URLSearchParams();
            params.append('action', 'telegram');
            params.append('date_from', from);
            params.append('date_to', to);
            params.append('status', status);

            fetch('api_export_orders.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: params.toString()
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (reportActionStatus) {
                        reportActionStatus.style.display = 'block';
                        reportActionStatus.style.background = '#dcfce7';
                        reportActionStatus.style.color = '#15803d';
                        reportActionStatus.style.border = '1px solid #bbf7d0';
                        reportActionStatus.style.whiteSpace = 'pre-line';
                        reportActionStatus.textContent = data.message || 'Отчет успешно отправлен в Telegram!';
                    }
                } else {
                    if (reportActionStatus) {
                        reportActionStatus.style.display = 'block';
                        reportActionStatus.style.background = '#fee2e2';
                        reportActionStatus.style.color = '#b91c1c';
                        reportActionStatus.style.border = '1px solid #fecaca';
                        reportActionStatus.textContent = 'Ошибка: ' + (data.error || 'Не удалось отправить отчет в Telegram');
                    }
                }
            })
            .catch(err => {
                if (reportActionStatus) {
                    reportActionStatus.style.display = 'block';
                    reportActionStatus.style.background = '#fee2e2';
                    reportActionStatus.style.color = '#b91c1c';
                    reportActionStatus.style.border = '1px solid #fecaca';
                    reportActionStatus.textContent = 'Сетевая ошибка при отправке отчета.';
                }
            })
            .finally(() => {
                this.innerHTML = originalHtml;
                this.disabled = false;
            });
        });
    }

    // Автопереход сканера штрихкодов (Enter) к следующему полю маркировки в заказе
    document.querySelectorAll('.mark-input').forEach(inp => {
        inp.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const row = this.closest('.order-row');
                if (!row) return;
                const inputs = Array.from(row.querySelectorAll('.mark-input'));
                const nextEmpty = inputs.find(el => el !== this && !el.value.trim());
                if (nextEmpty) {
                    nextEmpty.focus();
                } else {
                    const idx = inputs.indexOf(this);
                    if (idx >= 0 && idx < inputs.length - 1) {
                        inputs[idx + 1].focus();
                    }
                }
            }
        });
    });

    const buttons = document.querySelectorAll('.send-receipt-btn');
    
    buttons.forEach(btn => {
        btn.addEventListener('click', function() {
            const orderId = this.getAttribute('data-order');
            const row = document.getElementById('order-row-' + orderId);
            const inputs = Array.from(row.querySelectorAll('.mark-input'));
            const statusDiv = row.querySelector('.receipt-status');
            const originalLabel = this.textContent;
            
            const markCodes = [];
            for (let i = 0; i < inputs.length; i++) {
                const val = inputs[i].value.trim();
                if (!val) {
                    statusDiv.style.display = 'block';
                    statusDiv.style.color = '#ef4444';
                    statusDiv.textContent = inputs.length > 1
                        ? `Ошибка: отсканируйте код маркировки для позиции #${i + 1}.`
                        : 'Ошибка: отсканируйте код маркировки.';
                    inputs[i].focus();
                    return;
                }
                markCodes.push(val);
            }

            if (new Set(markCodes).size !== markCodes.length) {
                statusDiv.style.display = 'block';
                statusDiv.style.color = '#ef4444';
                statusDiv.textContent = 'Ошибка: коды маркировки повторяются. У каждой вещи должен быть свой DataMatrix.';
                return;
            }
            
            this.disabled = true;
            this.textContent = 'Отправка...';
            statusDiv.style.display = 'none';
            
            fetch('api_receipt.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    order_id: orderId,
                    mark_codes: markCodes,
                    mark_code: markCodes[0]
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    const codesHtml = markCodes.map((c, idx) => {
                        const safe = c.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                        return `<div>${markCodes.length > 1 ? '#' + (idx + 1) + ': ' : ''}${safe}</div>`;
                    }).join('');
                    row.querySelector('.receipt-form-container').innerHTML = `
                        <div style="display:inline-flex; align-items:center; gap:6px; color:#10b981; font-size:14px; font-weight:500;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg> 
                            Чек пробит
                        </div>
                        <div style="font-size:11px; color:#6b7280; margin-top:4px; word-break: break-all; max-width: 280px; display:flex; flex-direction:column; gap:3px;">
                            ${codesHtml}
                        </div>
                    `;
                } else {
                    this.disabled = false;
                    this.textContent = originalLabel;
                    statusDiv.style.display = 'block';
                    statusDiv.style.color = '#ef4444';
                    statusDiv.textContent = data.error || 'Произошла ошибка при отправке.';
                }
            })
            .catch(err => {
                this.disabled = false;
                this.textContent = originalLabel;
                statusDiv.style.display = 'block';
                statusDiv.style.color = '#ef4444';
                statusDiv.textContent = 'Сетевая ошибка.';
            });
        });
    });

    const cancelModal = document.getElementById('cancelModal');
    let orderToCancel = null;

    document.querySelectorAll('.cancel-order-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            orderToCancel = this.getAttribute('data-order');
            cancelModal.style.display = 'flex';
        });
    });

    document.getElementById('cancelModalNo').addEventListener('click', function() {
        cancelModal.style.display = 'none';
        orderToCancel = null;
    });

    document.getElementById('cancelModalYes').addEventListener('click', function() {
        if (!orderToCancel) return;
        
        const row = document.getElementById('order-row-' + orderToCancel);
        const btn = row.querySelector('.cancel-order-btn');
        const originalText = btn.textContent;
        btn.textContent = '...';
        btn.disabled = true;
        cancelModal.style.display = 'none';
        
        fetch('api_cancel_order.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ order_id: orderToCancel })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                row.classList.add('cancelled-row');
                const container = row.querySelector('.receipt-form-container');
                if (container) {
                    container.innerHTML = '<div style="color:#ef4444; font-size:14px; font-weight:500;">Отменено</div>';
                }
            } else {
                alert(data.error || 'Ошибка отмены');
                btn.textContent = originalText;
                btn.disabled = false;
            }
        })
        .catch(err => {
            alert('Сетевая ошибка');
            btn.textContent = originalText;
            btn.disabled = false;
        });
    });

    // --- Управление цветовыми стадиями заказов (Палитра) ---
    // Восстановление из localStorage на случай, если колонка еще не заполнена
    document.querySelectorAll('.order-row').forEach(row => {
        const orderId = row.getAttribute('data-order');
        const localColor = localStorage.getItem('bf_stage_color_' + orderId);
        const serverColor = row.getAttribute('data-stage-color');
        if (!serverColor && localColor) {
            applyColorToRow(row, localColor, false);
        }
    });

    function applyColorToRow(row, color, saveServer = true) {
        const orderId = row.getAttribute('data-order');
        row.setAttribute('data-stage-color', color || '');
        
        // Классы строки (выраженный цвет)
        row.classList.remove('order-color-orange', 'order-color-teal');
        if (color) {
            row.classList.add('order-color-' + color);
        }

        // Кнопка палитры
        const paletteBtn = row.querySelector('.order-palette-btn');
        if (paletteBtn) {
            paletteBtn.classList.remove('has-color', 'color-orange', 'color-teal');
            if (color) {
                paletteBtn.classList.add('has-color', 'color-' + color);
                paletteBtn.title = (color === 'orange') ? 'Стадия: Сделан (нажмите для смены)' : 'Стадия: Упакован (нажмите для смены)';
            } else {
                paletteBtn.title = 'Отметить стадию заказа';
            }
        }

        // Бейджи-пилюли
        const pillOrange = row.querySelector('.stage-pill-orange');
        const pillTeal = row.querySelector('.stage-pill-teal');
        if (pillOrange) pillOrange.classList.toggle('is-hidden', color !== 'orange');
        if (pillTeal) pillTeal.classList.toggle('is-hidden', color !== 'teal');

        // Активные элементы в выпадающем списке
        const menu = row.querySelector('.color-dropdown-menu');
        if (menu) {
            menu.querySelectorAll('.color-opt-btn').forEach(btn => {
                const btnColor = btn.getAttribute('data-color');
                btn.classList.toggle('active', btnColor === (color || ''));
            });
        }

        // Локальное сохранение
        if (color) {
            localStorage.setItem('bf_stage_color_' + orderId, color);
        } else {
            localStorage.removeItem('bf_stage_color_' + orderId);
        }

        // Серверное сохранение в базу данных
        if (saveServer) {
            fetch('api_order_color.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    order_id: orderId,
                    stage_color: color || ''
                })
            }).catch(err => console.error('Ошибка сохранения цвета:', err));
        }
    }

    // Открытие / закрытие выпадающего меню палитры
    document.querySelectorAll('.order-palette-btn').forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.stopPropagation();
            const wrap = this.closest('.order-color-picker-wrap');
            const menu = wrap.querySelector('.color-dropdown-menu');
            const isOpen = menu.classList.contains('is-open');

            // Закрыть все остальные открытые меню
            document.querySelectorAll('.color-dropdown-menu.is-open').forEach(m => {
                if (m !== menu) m.classList.remove('is-open');
            });

            menu.classList.toggle('is-open', !isOpen);
        });
    });

    // Клик по цвету в меню
    document.querySelectorAll('.color-opt-btn').forEach(optBtn => {
        optBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            const color = this.getAttribute('data-color') || '';
            const row = this.closest('.order-row');
            const menu = this.closest('.color-dropdown-menu');
            
            applyColorToRow(row, color, true);
            if (menu) menu.classList.remove('is-open');
        });
    });

    // Закрытие выпадающих меню при клике вне
    document.addEventListener('click', function(e) {
        if (!e.target.closest('.order-color-picker-wrap')) {
            document.querySelectorAll('.color-dropdown-menu.is-open').forEach(m => m.classList.remove('is-open'));
        }
    });
});
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
