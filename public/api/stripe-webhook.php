<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
loadEnvConfig();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$webhookSecret = getEnvVar('STRIPE_WEBHOOK_SECRET');
if (!$webhookSecret) {
    http_response_code(500);
    echo json_encode(['error' => 'STRIPE_WEBHOOK_SECRET is not configured.']);
    exit;
}

$payload = file_get_contents('php://input') ?: '';
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

if ($sigHeader === '' || !verifyStripeSignature($payload, $sigHeader, $webhookSecret)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid Stripe webhook signature.']);
    exit;
}

$event = json_decode($payload, true);
if (!is_array($event)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON payload.']);
    exit;
}

if (($event['type'] ?? '') === 'checkout.session.completed') {
    $session = $event['data']['object'] ?? [];
    $sessionId = $session['id'] ?? '';

    $shipping = $session['collected_information']['shipping_details']
        ?? $session['shipping_details']
        ?? [];

    $customerName = $shipping['name']
        ?? ($session['customer_details']['name'] ?? 'Customer');
    $customerEmail = $session['customer_details']['email']
        ?? ($session['customer_email'] ?? null);
    $customerPhone = $session['customer_details']['phone'] ?? null;

    $metadata = $session['metadata'] ?? [];
    $variationName = $metadata['variation'] ?? 'Quran Set';
    $amount = isset($session['amount_total']) ? ((int) $session['amount_total']) / 100 : 0;
    $currency = strtoupper((string) ($session['currency'] ?? 'GBP'));

    $nameParts = preg_split('/\s+/', trim((string) $customerName)) ?: [];
    $firstName = $nameParts[0] ?? null;
    $lastName = count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : null;

    $userData = array_filter([
        'em' => $customerEmail ? [sha256Normalized($customerEmail)] : null,
        'ph' => $customerPhone ? [sha256Normalized(preg_replace('/[^\d]/', '', $customerPhone))] : null,
        'fn' => $firstName ? [sha256Normalized($firstName)] : null,
        'ln' => $lastName ? [sha256Normalized($lastName)] : null,
        'fbp' => !empty($metadata['fbp']) ? $metadata['fbp'] : null,
        'fbc' => !empty($metadata['fbc']) ? $metadata['fbc'] : null,
        'client_ip_address' => !empty($metadata['client_ip']) ? $metadata['client_ip'] : null,
        'client_user_agent' => !empty($metadata['user_agent']) ? $metadata['user_agent'] : null,
    ]);

    sendMetaCapiEvent([
        'event_name' => 'Purchase',
        'event_time' => time(),
        'action_source' => 'website',
        'event_id' => $sessionId,
        'event_source_url' => !empty($metadata['event_source_url']) ? $metadata['event_source_url'] : 'https://quranset.co.uk',
        'user_data' => $userData,
        'custom_data' => [
            'value' => $amount,
            'currency' => $currency,
            'content_name' => $variationName,
            'content_category' => 'Quran Set',
        ],
    ]);

    $adminEmail = getEnvVar('ADMIN_EMAIL');
    $fromEmail = getEnvVar('FROM_EMAIL', 'orders@quranset.co.uk');
    if ($adminEmail) {
        $addr = $shipping['address'] ?? [];
        $addrStr = implode(', ', array_filter([
            $addr['line1'] ?? '',
            $addr['line2'] ?? '',
            $addr['city'] ?? '',
            $addr['postal_code'] ?? '',
            $addr['country'] ?? '',
        ]));
        $personalization = $metadata['personalization'] ?? 'None';
        $subject = "New Order: {$variationName} - {$currency} " . number_format($amount, 2);
        $message = "Order ID: {$sessionId}\n"
            . "Customer: {$customerName}\n"
            . "Email: " . ($customerEmail ?? 'N/A') . "\n"
            . "Phone: " . ($customerPhone ?? 'N/A') . "\n"
            . "Item: {$variationName}\n"
            . "Personalization: {$personalization}\n"
            . "Total: {$currency} " . number_format($amount, 2) . "\n"
            . "Shipping: " . ($addrStr !== '' ? $addrStr : 'N/A') . "\n";

        @mail($adminEmail, $subject, $message, "From: {$fromEmail}\r\n");
    }
}

echo json_encode(['received' => true]);
