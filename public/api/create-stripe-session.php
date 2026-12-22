<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
loadEnvConfig();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

try {
    $stripeKey = getEnvVar('STRIPE_SECRET_KEY');
    if (!$stripeKey) {
        throw new RuntimeException('STRIPE_SECRET_KEY is missing.');
    }

    $rawInput = file_get_contents('php://input');
    $body = json_decode($rawInput ?: '{}', true);
    if (!is_array($body)) {
        throw new RuntimeException('Invalid request body.');
    }

    $variationName = trim((string) ($body['variationName'] ?? ''));
    $personalization = trim((string) ($body['personalization'] ?? ''));
    $promoCode = trim((string) ($body['promoCode'] ?? ''));
    $amount = (float) ($body['amount'] ?? 0);
    $currency = strtolower(trim((string) ($body['currency'] ?? 'gbp')));
    $fbp = trim((string) ($body['fbp'] ?? ''));
    $fbc = trim((string) ($body['fbc'] ?? ''));
    $eventSourceUrl = trim((string) ($body['eventSourceUrl'] ?? ''));

    if ($variationName === '' || $amount <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid product or amount.']);
        exit;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'quranset.co.uk';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? "{$scheme}://{$host}";

    $clientIp = '';
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $clientIp = trim($parts[0]);
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
        $clientIp = $_SERVER['REMOTE_ADDR'];
    }
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

    $productName = $personalization !== ''
        ? "Personalized Quran Set — ({$personalization})"
        : "Personalized Quran Set — {$variationName}";

    $params = [
        'mode' => 'payment',
        'success_url' => "{$origin}/success?session_id={CHECKOUT_SESSION_ID}",
        'cancel_url' => "{$origin}/?payment=cancelled",
        'line_items' => [
            [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => (int) round($amount * 100),
                    'product_data' => [
                        'name' => $productName,
                        'description' => 'Personalization text: ' . ($personalization !== '' ? $personalization : 'Standard Set'),
                    ],
                ],
                'quantity' => 1,
            ],
        ],
        'shipping_address_collection' => [
            'allowed_countries' => ['GB', 'US', 'DE', 'FR'],
        ],
        'phone_number_collection' => [
            'enabled' => 'true',
        ],
        'metadata' => [
            'personalization' => $personalization !== '' ? $personalization : 'None',
            'variation' => $variationName,
            'source' => 'quranset_v3',
            'fbp' => $fbp,
            'fbc' => $fbc,
            'client_ip' => $clientIp,
            'user_agent' => substr($userAgent, 0, 500),
            'event_source_url' => substr($eventSourceUrl !== '' ? $eventSourceUrl : $origin, 0, 500),
        ],
    ];

    $appliedPromoId = null;
    if ($promoCode !== '') {
        try {
            $promoRes = stripeRequest('GET', '/promotion_codes', [
                'code' => $promoCode,
                'active' => 'true',
                'limit' => 1,
            ], $stripeKey);
            if (!empty($promoRes['data'][0]['id'])) {
                $appliedPromoId = $promoRes['data'][0]['id'];
            }
        } catch (Throwable $ignored) {
            // Fall back to allow_promotion_codes on Stripe Checkout
        }
    }

    if ($appliedPromoId !== null) {
        $params['discounts'] = [['promotion_code' => $appliedPromoId]];
    } else {
        $params['allow_promotion_codes'] = 'true';
    }

    $session = stripeRequest('POST', '/checkout/sessions', $params, $stripeKey);

    if (!empty($session['url'])) {
        $userData = array_filter([
            'client_ip_address' => $clientIp ?: null,
            'client_user_agent' => $userAgent ?: null,
            'fbp' => $fbp ?: null,
            'fbc' => $fbc ?: null,
        ]);

        sendMetaCapiEvent([
            'event_name' => 'InitiateCheckout',
            'event_time' => time(),
            'action_source' => 'website',
            'event_id' => 'ic_' . $session['id'],
            'event_source_url' => $eventSourceUrl !== '' ? $eventSourceUrl : $origin,
            'user_data' => $userData,
            'custom_data' => [
                'value' => $amount,
                'currency' => strtoupper($currency),
                'content_name' => $variationName,
                'content_category' => 'Quran Set',
            ],
        ]);
    }

    echo json_encode(['url' => $session['url']]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
}
