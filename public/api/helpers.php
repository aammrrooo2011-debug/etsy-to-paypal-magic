<?php

function loadEnvConfig(): void {
    $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $candidates = array_filter([
        __DIR__ . '/.env',
        dirname(__DIR__) . '/.env',
        dirname(__DIR__, 2) . '/.env',
        dirname(__DIR__, 3) . '/.env',
        $docRoot !== '' ? rtrim($docRoot, '/') . '/.env' : null,
        $docRoot !== '' ? dirname(rtrim($docRoot, '/')) . '/.env' : null,
    ]);

    foreach ($candidates as $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            continue;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            $val = trim($val, "\"'");
            if ($key !== '' && getenv($key) === false) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
        break;
    }
}

function getEnvVar(string $key, ?string $default = null): ?string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return $val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    return $default;
}

function sha256Normalized(string $value): string {
    return hash('sha256', strtolower(trim($value)));
}

function stripeRequest(string $method, string $path, array $params, string $secretKey): array {
    $url = 'https://api.stripe.com/v1' . $path;
    $ch = curl_init();

    $headers = [
        'Authorization: Bearer ' . $secretKey,
    ];

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 20,
    ]);

    $responseBody = curl_exec($ch);
    $curlErr = curl_error($ch);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($responseBody === false) {
        throw new RuntimeException('Stripe request failed: ' . $curlErr);
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON response from Stripe.');
    }

    if ($statusCode >= 400 || isset($decoded['error'])) {
        $msg = $decoded['error']['message'] ?? ('Stripe HTTP ' . $statusCode);
        throw new RuntimeException($msg);
    }

    return $decoded;
}

function sendMetaCapiEvent(array $event): ?array {
    $pixelId = getEnvVar('FB_PIXEL_ID');
    $accessToken = getEnvVar('FB_ACCESS_TOKEN');

    if (!$pixelId || !$accessToken) {
        error_log('Meta Pixel ID or Access Token is missing. CAPI event not sent.');
        return null;
    }

    $url = "https://graph.facebook.com/v19.0/{$pixelId}/events?access_token=" . urlencode($accessToken);
    $payload = json_encode(['data' => [$event]]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    $resp = curl_exec($ch);
    if ($resp === false) {
        error_log('Failed to send Meta CAPI event: ' . curl_error($ch));
        curl_close($ch);
        return null;
    }
    curl_close($ch);

    $decoded = json_decode($resp, true);
    if (isset($decoded['error'])) {
        error_log('Meta CAPI Error: ' . json_encode($decoded['error']));
    }
    return is_array($decoded) ? $decoded : null;
}

function verifyStripeSignature(string $payload, string $sigHeader, string $secret, int $tolerance = 300): bool {
    $timestamp = null;
    $signatures = [];

    foreach (explode(',', $sigHeader) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) {
            continue;
        }
        if ($kv[0] === 't') {
            $timestamp = (int) $kv[1];
        } elseif ($kv[0] === 'v1') {
            $signatures[] = $kv[1];
        }
    }

    if (!$timestamp || empty($signatures)) {
        return false;
    }

    if (abs(time() - $timestamp) > $tolerance) {
        return false;
    }

    $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    foreach ($signatures as $sig) {
        if (hash_equals($expected, $sig)) {
            return true;
        }
    }

    return false;
}
