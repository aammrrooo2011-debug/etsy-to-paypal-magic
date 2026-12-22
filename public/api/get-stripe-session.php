<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
loadEnvConfig();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

try {
    $stripeKey = getEnvVar('STRIPE_SECRET_KEY');
    if (!$stripeKey) {
        throw new RuntimeException('STRIPE_SECRET_KEY is missing.');
    }

    $sessionId = trim((string) ($_GET['session_id'] ?? ''));
    if (!preg_match('/^cs_[a-zA-Z0-9_]+$/', $sessionId)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid session ID.']);
        exit;
    }

    $session = stripeRequest('GET', '/checkout/sessions/' . urlencode($sessionId), [], $stripeKey);

    $shipping = $session['collected_information']['shipping_details']
        ?? $session['shipping_details']
        ?? null;

    $address = $shipping['address'] ?? null;

    echo json_encode([
        'id' => $session['id'],
        'payment_status' => $session['payment_status'] ?? 'unknown',
        'status' => $session['status'] ?? 'unknown',
        'customer_name' => $shipping['name'] ?? $session['customer_details']['name'] ?? 'Valued Customer',
        'customer_email' => $session['customer_details']['email'] ?? $session['customer_email'] ?? null,
        'customer_phone' => $session['customer_details']['phone'] ?? null,
        'amount_total' => isset($session['amount_total']) ? ((int) $session['amount_total']) / 100 : 0,
        'currency' => strtoupper((string) ($session['currency'] ?? 'GBP')),
        'variation' => $session['metadata']['variation'] ?? 'Personalized Quran Set',
        'personalization' => $session['metadata']['personalization'] ?? 'None',
        'shipping_address' => $address ? [
            'line1' => $address['line1'] ?? null,
            'line2' => $address['line2'] ?? null,
            'city' => $address['city'] ?? null,
            'postal_code' => $address['postal_code'] ?? null,
            'country' => $address['country'] ?? null,
        ] : null,
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
}
