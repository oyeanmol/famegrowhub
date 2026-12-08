<?php
/**
 * Adytasia.net application configuration.
 */

$scheme = 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $candScheme = strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
    if (in_array($candScheme, ['http', 'https'], true)) {
        $scheme = $candScheme;
    }
} elseif (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    $scheme = 'https';
}
$rawHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8080');
$host = preg_match('/^[a-zA-Z0-9.\-:]+$/', $rawHost) ? $rawHost : 'localhost:8080';
$detectedUrl = $scheme . '://' . $host;

define('SITE_NAME', 'FameGrowHub');
define('SITE_URL', rtrim((string) (getenv('APP_URL') ?: $detectedUrl), '/'));
define('WHATSAPP_NUMBER', '918302405949');
define('GA_MEASUREMENT_ID', 'G-CVCHS7Y6ZL');
define('GETSITECONTROL_ID', 'g4dqn08w');
define('BACKEND_AUTH_AVAILABLE', true);

// Optional Google reCAPTCHA credentials via environment variables
define('RECAPTCHA_SITE_KEY', getenv('RECAPTCHA_SITE_KEY') ?: '');
define('RECAPTCHA_SECRET_KEY', getenv('RECAPTCHA_SECRET_KEY') ?: '');

// Simple UPI Payment Configuration (no payment gateway)
define('UPI_PAYEE_NAME', getenv('UPI_PAYEE_NAME') ?: 'Mirza Mirza');
define('UPI_ID', getenv('UPI_ID') ?: 'mmirza2457@okaxis');
define('UPI_NOTE', getenv('UPI_NOTE') ?: 'FameGrowHub');
define('UPI_QR_IMAGE', 'assets/images/famegrowhub-upi-qr.jpg');
define('UPI_MIN_AMOUNT', 1.00);
define('UPI_MAX_AMOUNT', 100000.00);

// Adytasia SMM Provider API Configuration (credentials via environment variables only)
define('SMM_PROVIDER_NAME', 'Adytasia');
define('SMM_PROVIDER_API_URL', getenv('SMM_PROVIDER_API_URL') ?: 'https://adytasia.net/api/v2');
define('SMM_PROVIDER_API_KEY', getenv('SMM_PROVIDER_API_KEY') ?: '');
define('SMM_GROSS_MARGIN_DIVISOR', 0.60); // 40% gross profit margin: selling = cost / 0.60
