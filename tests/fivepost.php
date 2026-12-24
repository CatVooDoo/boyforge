<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/fivepost.php';
$payload = ['senderOrderId' => 'BF-00123'];
foreach ([200, 409] as $status) {
    $reply = FivePostClient::parseOrderResponse($status, '{"orderId":"abc","cargoes":[{"barcode":"0001234567890123456789"}]}', $payload);
    if (!$reply['success'] || $reply['barcode'] !== '0001234567890123456789') throw new RuntimeException('Barcode changed');
}
foreach (['{"created":true,"orderId":"abc"}', '{"orderId":"abc","senderOrderId":"BF-00001","cargoes":[{"barcode":"123"}]}', '{}'] as $raw) {
    $reply = FivePostClient::parseOrderResponse(200, $raw, $payload);
    if ($reply['success'] || isset($reply['barcode'])) throw new RuntimeException('Unverified barcode accepted');
}
echo "OK: exact 5Post barcode, missing barcode and mismatched shipment\n";
