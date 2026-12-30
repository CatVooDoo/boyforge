<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/order_items.php';
require_once __DIR__ . '/fivepost.php';
require_once __DIR__ . '/order_logger.php';
require_once __DIR__ . '/delivery_availability.php';
require_once __DIR__ . '/promocodes.php';

// Уникальный индекс orders.order_id разрешает гонку между параллельными заказами.
function insertWithShortOrderId(PDO $pdo, array $data): string {
    for ($attempt = 0; $attempt < 32; $attempt++) {
        $data['orderId'] = sprintf('BF-%05d', random_int(0, 99999));
        try {
            saveOrderToDb($pdo, $data, 'unpaid');
            return $data['orderId'];
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        }
    }
    throw new RuntimeException('Не удалось выделить свободный номер заказа');
}

function createUnpaidOrder(PDO $pdo, array $data): string {
    $ozon = ($data['deliveryProvider'] ?? '') === 'ozon';
    if (!$ozon && ($data['promoCode'] ?? '') === '') return insertWithShortOrderId($pdo, $data);

    // Сериализуем проверку последней активации и запись заказа до обращения к ЮKassa.
    $pdo->beginTransaction();
    try {
        if (($data['promoCode'] ?? '') !== '') {
            $promo = findActivePromo($pdo, $data['promoCode'], true);
            $data['promoCode'] = $promo['code'];
        }
        $id = insertWithShortOrderId($pdo, $data);
        if ($ozon) {
            $pdo->prepare('UPDATE orders SET ozon_payload=?, ozon_key=UUID() WHERE order_id=?')
                ->execute([json_encode($data['ozonPayload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function saveOrderToDb(PDO $pdo, array $data, string $paymentStatus, string $transactionId = ''): void {
    $items = normalizeOrderItems($data);
    $summary = summarizeOrderFields($items);

    $stmt = $pdo->prepare("
        INSERT INTO orders (
            order_id, client_order_id, product_id, product_name, price, gender, size, items_json, promo_code, discount_amount,
            fio, phone, tg_username, email, fivepost_point_id, fivepost_point_name, fivepost_point_address,
            fivepost_point_type, delivery_provider, delivery_mode, delivery_cost, payment_status, payment_transaction_id, created_at
        ) VALUES (
            :order_id, :client_order_id, :product_id, :product_name, :price, :gender, :size, :items_json, :promo_code, :discount_amount,
            :fio, :phone, :tg_username, :email, :fivepost_point_id, :fivepost_point_name, :fivepost_point_address,
            :fivepost_point_type, :delivery_provider, :delivery_mode, :delivery_cost, :payment_status, :payment_transaction_id, NOW()
        )
    ");

    $numPrice = $summary['price'] > 0
        ? $summary['price']
        : ((float)preg_replace('/[^\d.]/', '', (string)($data['price'] ?? '3200')) ?: 3200.0);

    $stmt->execute([
        ':order_id'               => $data['orderId'],
        ':client_order_id'        => $data['orderId'],
        ':product_id'             => $summary['product_id'],
        ':product_name'           => $summary['product_name'],
        ':price'                  => $numPrice,
        ':gender'                 => $summary['gender'],
        ':size'                   => $summary['size'],
        ':items_json'             => json_encode($items, JSON_UNESCAPED_UNICODE),
        ':promo_code'              => $data['promoCode'] ?? null,
        ':discount_amount'         => (float)($data['discountAmount'] ?? 0),
        ':fio'                    => $data['fio'] ?? '',
        ':phone'                  => $data['phone'] ?? '',
        ':tg_username'            => $data['tgUsername'] ?? '',
        ':email'                  => $data['email'] ?? '',
        ':fivepost_point_id'      => $data['fivepostPointId'] ?? '',
        ':fivepost_point_name'    => $data['fivepostPointName'] ?? '',
        ':fivepost_point_address' => $data['fivepostPointAddress'] ?? '',
        ':fivepost_point_type'    => $data['fivepostPointType'] ?? '',
        ':delivery_provider'      => $data['deliveryProvider'] ?? 'fivepost',
        ':delivery_mode'          => $data['deliveryMode'] ?? 'production',
        ':delivery_cost'          => $data['deliveryCost'] ?? 0,
        ':payment_status'         => $paymentStatus,
        ':payment_transaction_id' => $transactionId
    ]);
}

function processPaidOrder(PDO $pdo, string $orderId, string $transactionId): void {
    $lockName = 'bf_order_' . md5($orderId);
    $lockAcquired = false;

    try {
        $lockStmt = $pdo->prepare("SELECT GET_LOCK(:lock_name, 15)");
        $lockStmt->execute([':lock_name' => $lockName]);
        $lockAcquired = ((int)$lockStmt->fetchColumn()) === 1;
    } catch (Throwable $e) {}

    try {
        $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = :oid");
        $stmt->execute([':oid' => $orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            return;
        }

        if (empty($order['payment_transaction_id']) || !hash_equals($order['payment_transaction_id'], $transactionId)) {
            throw new RuntimeException('Платёж не соответствует заказу');
        }
        $isCdek = ($order['delivery_provider'] ?? 'fivepost') === 'cdek';
        $isOzon = ($order['delivery_provider'] ?? '') === 'ozon';
        if ($isOzon) {
            if (!$lockAcquired) throw new RuntimeException('Не удалось заблокировать заказ Ozon');
            if (!in_array($order['payment_status'], ['unpaid', 'paid'], true)) return;
            $pdo->prepare("UPDATE orders SET payment_status='paid' WHERE order_id=?")->execute([$orderId]);
            require_once __DIR__ . '/ozon.php';
            processOzonOrder($pdo, $order, new OzonClient($orderId));
        } elseif ($isCdek) {
            if (!$lockAcquired) throw new RuntimeException('Не удалось заблокировать заказ для отправки в СДЭК');
            $pdo->prepare("UPDATE orders SET payment_status = 'paid', payment_transaction_id = :tx WHERE order_id = :oid")
                ->execute([':oid' => $orderId, ':tx' => $transactionId]);
            if (CDEK_CHECKOUT_ENABLED) {
                require_once __DIR__ . '/cdek_orders.php';
                processCdekOrder($pdo, $order);
            }
        }

        $alreadyIn5Post = !empty($order['fivepost_status']) && in_array($order['fivepost_status'], ['CREATED', 'PROCESSING']);
        $alreadyInSheets = !empty($order['google_sheets_sent']);

        if (!$isOzon && !$isCdek && !$alreadyIn5Post) {
            $pdo->prepare("UPDATE orders SET fivepost_status = 'PROCESSING', payment_status = 'paid', payment_transaction_id = :tx WHERE order_id = :oid AND (fivepost_status IS NULL OR fivepost_status = 'PENDING' OR fivepost_status = '')")
                ->execute([':oid' => $orderId, ':tx' => $transactionId]);

            $fpClient = new FivePostClient();
            $totalUnits = orderTotalUnits($order);
            $c2cResponse = $fpClient->createC2COrder([
                'order_id'          => $order['order_id'],
                'client_order_id'   => $order['client_order_id'],
                'sender_cargo_id'   => $order['order_id'] . '-1',
                'fivepost_point_id' => $order['fivepost_point_id'],
                'fio'               => $order['fio'],
                'phone'             => $order['phone'],
                'email'             => $order['email'] ?? '',
                'product_name'      => $order['product_name'],
                'product_id'        => $order['product_id'],
                'gender'            => $order['gender'] ?? '',
                'size'              => $order['size'] ?? '',
                'items_json'        => $order['items_json'] ?? null,
                'price'             => (float)$order['price'],
                'weight_g'          => 350 * $totalUnits
            ]);

            logOrderEvent($orderId, '5post_c2c_order_creation', [
                'success' => !empty($c2cResponse['success']),
                'response' => $c2cResponse
            ]);

            if (!empty($c2cResponse['success'])) {
                $upd = $pdo->prepare("
                    UPDATE orders SET 
                        fivepost_order_id = :f_oid,
                        fivepost_cargo_id = :f_cid,
                        fivepost_barcode  = :f_bc,
                        fivepost_status   = 'CREATED',
                        fivepost_http_code = :hcode,
                        fivepost_request_payload = :payload,
                        fivepost_raw_response = :raw
                    WHERE order_id = :oid
                ");
                $upd->execute([
                    ':f_oid'   => $c2cResponse['orderId'],
                    ':f_cid'   => $c2cResponse['cargoId'],
                    ':f_bc'    => $c2cResponse['barcode'],
                    ':hcode'   => (int)($c2cResponse['http_code'] ?? 200),
                    ':payload' => json_encode($c2cResponse['payload'] ?? [], JSON_UNESCAPED_UNICODE),
                    ':raw'     => is_string($c2cResponse['raw']) ? $c2cResponse['raw'] : json_encode($c2cResponse['raw'], JSON_UNESCAPED_UNICODE),
                    ':oid'     => $orderId
                ]);
                $order['fivepost_status'] = 'CREATED';
                $order['fivepost_order_id'] = $c2cResponse['orderId'];
                $order['fivepost_barcode'] = $c2cResponse['barcode'];
            } else {
                $upd = $pdo->prepare("
                    UPDATE orders SET 
                        fivepost_barcode         = NULL,
                        fivepost_status          = 'PENDING_REGISTRATION',
                        fivepost_http_code       = :hcode,
                        fivepost_request_payload = :payload,
                        fivepost_raw_response    = :raw
                    WHERE order_id = :oid
                ");
                $upd->execute([
                    ':hcode'   => (int)($c2cResponse['http_code'] ?? 0),
                    ':payload' => json_encode($c2cResponse['payload'] ?? [], JSON_UNESCAPED_UNICODE),
                    ':raw'     => is_string($c2cResponse['raw'] ?? null) ? $c2cResponse['raw'] : json_encode($c2cResponse, JSON_UNESCAPED_UNICODE),
                    ':oid'     => $orderId
                ]);
                $order['fivepost_barcode'] = null;
                $order['fivepost_status'] = 'PENDING_REGISTRATION';
            }
        }

        if (!$alreadyInSheets) {
            $googleScriptUrl = env_get('GOOGLE_SCRIPT_URL');
            if (!empty($googleScriptUrl)) {
                $pointTypeRu = ($order['fivepost_point_type'] === 'POSTAMAT') ? 'Постамат' : (($order['fivepost_point_type'] === 'TOBACCO') ? 'Касса' : 'ПВЗ');
                $safePhone = (strpos($order['phone'], '+') === 0) ? ("'" . $order['phone']) : $order['phone'];
                
                $contactInfo = !empty($order['email']) ? $order['email'] : $order['tg_username'];
                $sheetItems = normalizeOrderItems($order);
                $isMultiSheet = count($sheetItems) > 1 || (int)($sheetItems[0]['qty'] ?? 1) > 1;
                $sheetProductName = $isMultiSheet
                    ? implode("\n", array_map(static fn(array $i): string => formatOrderItemTitle($i, true), $sheetItems))
                    : (string)$order['product_name'];

                $delivery = orderDeliveryInfo($order);
                $carrier = $delivery['name'];
                $googlePayload = [
                    'date'                 => date('d.m.Y H:i:s'),
                    'orderId'              => $orderId,
                    'fivepostOrderId'      => $delivery['id'] ?? '—',
                    'fivepostBarcode'      => $delivery['tracking'] ?? '—',
                    'fio'                  => $order['fio'],
                    'phone'                => $safePhone,
                    'tgUsername'           => $contactInfo,
                    'fivepostPointAddress' => $carrier . ': ' . $order['fivepost_point_address'] . " ({$pointTypeRu})",
                    'productName'          => $sheetProductName,
                    'gender'               => $order['gender'],
                    'size'                 => $order['size'],
                    'price'                => number_format((float)$order['price'] + (float)($order['delivery_cost'] ?? 0), 2, '.', ' ') . ' ₽',
                    'transactionId'        => "#{$transactionId}",
                    'status'               => 'Оплачен (ЮKassa), ' . $carrier . ': ' . ($delivery['status'] ?? 'PENDING') . ($isCdek && $order['delivery_mode'] === 'sandbox' ? ' (ТЕСТ)' : '')
                ];

                $ch = curl_init($googleScriptUrl);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => json_encode($googlePayload, JSON_UNESCAPED_UNICODE),
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0
                ]);
                $gResponse = curl_exec($ch);
                $gHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                logOrderEvent($orderId, 'google_sheets_sync', [
                    'payload' => $googlePayload,
                    'http_code' => $gHttpCode,
                    'response' => $gResponse
                ]);

                if ($gHttpCode === 200 || $gHttpCode === 302) {
                    $pdo->prepare("UPDATE orders SET google_sheets_sent = 1 WHERE order_id = :oid")->execute([':oid' => $orderId]);
                }
            }

            if (!empty($order['email'])) {
                require_once __DIR__ . '/mailer.php';
                try {
                    sendOrderReceipt($order);
                    logOrderEvent($orderId, 'email_receipt_sent', ['email' => $order['email']]);
                } catch (Throwable $e) {
                    logOrderEvent($orderId, 'email_receipt_error', ['error' => $e->getMessage()]);
                }
            }
            
            require_once __DIR__ . '/telegram.php';
            try {
                sendTelegramNotification($order);
                logOrderEvent($orderId, 'telegram_notification_sent', []);
            } catch (Throwable $e) {
                logOrderEvent($orderId, 'telegram_notification_error', ['error' => $e->getMessage()]);
            }
        }
    } finally {
        if ($lockAcquired) {
            try {
                $pdo->prepare("SELECT RELEASE_LOCK(:lock_name)")->execute([':lock_name' => $lockName]);
            } catch (Throwable $e) {}
        }
    }
}
