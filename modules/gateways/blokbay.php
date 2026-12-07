<?php
/**
 * Blokbay Crypto Payment Gateway for WHMCS (third party gateway module).
 *
 * Clients pay invoices in USDC, USDT, ETH, BTC or SOL on the Blokbay payment page. The funds go straight to the
 * merchant's own wallet (non-custodial). Flow:
 *  1. The invoice page shows a "Pay with crypto" button (blokbay_link). The button points to the callback file with a
 *     signed token, so no API call is made just because someone opens an invoice.
 *  2. The callback file creates the payment with POST /api/v1/payments (amount and currency of the invoice, reference
 *     whmcs:<site>:<invoice id>, Idempotency-Key) and redirects the client to the Blokbay payment page.
 *  3. Blokbay sends a signed payment.paid webhook to modules/gateways/callback/blokbay.php. The callback checks the
 *     HMAC-SHA256 signature, reads the payment again from the API, checks reference, currency and amount and calls
 *     addInvoicePayment with the Blokbay payment id as transaction id (checkCbTransID: recorded only once).
 *  4. The client comes back to the same callback with ?blokbay_payment=<id>: the same checks run, then the client
 *     lands on the invoice.
 *
 * @author  Blokbay <mail@blokbay.com>
 * @license MIT
 * @link    https://blokbay.com/docs/api
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/blokbay/BlokbayClient.php';
require_once __DIR__ . '/blokbay/BlokbayConnect.php';

if (!defined('BLOKBAY_WHMCS_VERSION')) {
    define('BLOKBAY_WHMCS_VERSION', '1.1.0');
}

function blokbay_MetaData()
{
    return [
        'DisplayName' => 'Blokbay Crypto Payments (USDC, USDT, BTC, ETH, SOL)',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

function blokbay_config()
{
    $currencies = implode(', ', array_keys(Blokbay_WhmcsClient::CURRENCIES));

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'Crypto (USDC, USDT, BTC, ETH, SOL) by Blokbay',
        ],
        'secretKey' => [
            'FriendlyName' => 'Secret key',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => blokbay_connect_box() . 'sk_live_... from your Blokbay dashboard, section "Payments from your site".',
        ],
        'webhookSecret' => [
            'FriendlyName' => 'Webhook signing secret',
            'Type' => 'password',
            'Size' => '60',
            'Default' => '',
            'Description' => 'whsec_... In the same section set the webhook URL to https://&lt;your WHMCS address&gt;/modules/gateways/callback/blokbay.php',
        ],
        'publicKey' => [
            'FriendlyName' => 'Public key (optional)',
            'Type' => 'text',
            'Size' => '40',
            'Default' => '',
            'Description' => 'pk_live_... When set, webhooks from another Blokbay account are refused.',
        ],
        'apiUrl' => [
            'FriendlyName' => 'API address',
            'Type' => 'text',
            'Size' => '40',
            'Default' => '',
            'Description' => 'Leave empty (https://blokbay.com). Only used to test against another server.',
        ],
        'notes' => [
            'FriendlyName' => 'Invoice currencies',
            'Type' => 'System',
            'Value' => 'Accepted invoice currencies: ' . $currencies . '. Funds go straight to your wallet; 1% fixed per payment.',
        ],
    ];
}

/**
 * "Connect with Blokbay" box on the gateway settings page (admin area only). A WHMCS gateway module has no admin action of its own,
 * so the connection runs in the administrator's browser (Blokbay_WhmcsConnect::browserBox): PKCE in JavaScript, return on the same
 * settings page, keys written into the fields of this gateway and saved with "Save Changes" (WHMCS session and CSRF token).
 */
function blokbay_connect_box()
{
    if (!defined('ADMINAREA')) {
        return '';
    }
    $lang = '';
    if (isset($GLOBALS['aInt']) && is_object($GLOBALS['aInt']) && !empty($GLOBALS['aInt']->language)) {
        $lang = (string) $GLOBALS['aInt']->language;
    } elseif (!empty($_SESSION['adminlang']) && is_string($_SESSION['adminlang'])) {
        $lang = $_SESSION['adminlang'];
    }
    $system = blokbay_system_url([]);
    $core = new Blokbay_WhmcsConnect('', blokbay_lang_from_name($lang));

    return $core->browserBox([
        'platform' => 'whmcs',
        'fields' => ['secret_key' => 'secretKey', 'webhook_secret' => 'webhookSecret', 'public_key' => 'publicKey', 'api_url' => 'apiUrl'],
        'site' => rtrim($system, '/'),
        'webhook' => $system . 'modules/gateways/callback/blokbay.php',
        'connected' => null,
    ]);
}

/** Language code (en, it...) from a WHMCS language name ("italian") or a code; 'en' when unknown. */
function blokbay_lang_from_name($name)
{
    $map = [
        'english' => 'en', 'italian' => 'it', 'french' => 'fr', 'german' => 'de', 'spanish' => 'es',
        'portuguese-br' => 'pt', 'portuguese-pt' => 'pt', 'portuguese' => 'pt', 'russian' => 'ru', 'chinese' => 'zh',
        'japanese' => 'ja', 'hindi' => 'hi', 'korean' => 'ko', 'turkish' => 'tr', 'indonesian' => 'id', 'arabic' => 'ar',
        'vietnamese' => 'vi', 'polish' => 'pl',
    ];
    $name = strtolower(trim((string) $name));

    return $map[$name] ?? (preg_match('/^[a-z]{2}/', $name) ? substr($name, 0, 2) : 'en');
}

/** Language code (en, it, fr...) of the client, from the WHMCS language name ("english", "italian"...). */
function blokbay_lang_code(array $params = [])
{
    $name = '';
    if (!empty($params['clientdetails']['language']) && is_string($params['clientdetails']['language'])) {
        $name = $params['clientdetails']['language'];
    } elseif (isset($params['clientdetails']['model']) && is_object($params['clientdetails']['model']) && !empty($params['clientdetails']['model']->language)) {
        $name = (string) $params['clientdetails']['model']->language;
    } elseif (!empty($_SESSION['Language']) && is_string($_SESSION['Language'])) {
        $name = $_SESSION['Language'];
    } elseif (!empty($GLOBALS['CONFIG']['Language']) && is_string($GLOBALS['CONFIG']['Language'])) {
        $name = $GLOBALS['CONFIG']['Language'];
    }
    $map = [
        'english' => 'en', 'italian' => 'it', 'french' => 'fr', 'german' => 'de', 'spanish' => 'es',
        'portuguese-br' => 'pt', 'portuguese-pt' => 'pt', 'portuguese' => 'pt', 'russian' => 'ru', 'chinese' => 'zh',
        'japanese' => 'ja', 'hindi' => 'hi', 'korean' => 'ko', 'turkish' => 'tr', 'indonesian' => 'id', 'arabic' => 'ar',
        'vietnamese' => 'vi', 'polish' => 'pl',
    ];
    $name = strtolower(trim($name));

    return $map[$name] ?? (preg_match('/^[a-z]{2}$/', $name) && is_file(__DIR__ . '/blokbay/lang/' . $name . '.php') ? $name : 'en');
}

/** Client text in the client's language, English when missing. */
function blokbay_t($key, array $params = [], ...$args)
{
    static $cache = [];
    $code = blokbay_lang_code($params);
    if (!isset($cache[$code])) {
        $file = __DIR__ . '/blokbay/lang/' . $code . '.php';
        $cache[$code] = is_file($file) ? (array) include $file : [];
    }
    if (!isset($cache['en'])) {
        $cache['en'] = (array) include __DIR__ . '/blokbay/lang/en.php';
    }
    $text = $cache[$code][$key] ?? $cache['en'][$key] ?? $key;

    return $args ? vsprintf($text, $args) : $text;
}

/** Short tag of this WHMCS installation, so payments of another site on the same Blokbay account are never applied here. */
function blokbay_site_tag($systemUrl)
{
    return substr(hash('sha256', rtrim(strtolower((string) $systemUrl), '/')), 0, 8);
}

function blokbay_reference($invoiceId, $systemUrl)
{
    return 'whmcs:' . blokbay_site_tag($systemUrl) . ':' . (int) $invoiceId;
}

/** Invoice id from a payment reference of this site, or 0. */
function blokbay_invoice_from_reference($reference, $systemUrl)
{
    if (preg_match('/^whmcs:([a-f0-9]{8}):([1-9]\d{0,18})$/', (string) $reference, $m) && hash_equals(blokbay_site_tag($systemUrl), $m[1])) {
        return (int) $m[2];
    }

    return 0;
}

/** Token of the "Pay with crypto" link: HMAC of invoice, amount, currency and day with the secret key. */
function blokbay_pay_token($secretKey, $invoiceId, $amount, $currency, $day)
{
    return substr(hash_hmac('sha256', 'pay|' . (int) $invoiceId . '|' . $amount . '|' . strtoupper($currency) . '|' . $day, 'blokbay-whmcs:' . $secretKey), 0, 32);
}

function blokbay_system_url(array $params)
{
    $url = (string) ($params['systemurl'] ?? '');
    if ($url === '' && !empty($GLOBALS['CONFIG']['SystemURL'])) {
        $url = (string) $GLOBALS['CONFIG']['SystemURL'];
    }
    if ($url === '' && class_exists('\\WHMCS\\Config\\Setting')) {
        $url = (string) \WHMCS\Config\Setting::getValue('SystemURL');
    }

    return rtrim($url, '/') . '/';
}

function blokbay_message($text)
{
    return '<p class="blokbay-message">' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
}

/**
 * Invoice page: "Pay with crypto" button, or a message when the currency is not accepted.
 */
function blokbay_link($params)
{
    $currency = strtoupper((string) ($params['currency'] ?? ''));
    if (empty($params['secretKey'])) {
        return blokbay_message(blokbay_t('failed', $params));
    }
    if (!Blokbay_WhmcsClient::supported($currency)) {
        return blokbay_message(blokbay_t('unsupported', $params, $currency, implode(', ', array_keys(Blokbay_WhmcsClient::CURRENCIES))));
    }

    $invoiceId = (int) ($params['invoiceid'] ?? 0);
    $amount = Blokbay_WhmcsClient::amount($params['amount'] ?? 0, $currency);
    $day = gmdate('Ymd');
    $query = http_build_query([
        'pay' => 1,
        'invoice' => $invoiceId,
        'amount' => $amount,
        'currency' => $currency,
        'day' => $day,
        't' => blokbay_pay_token((string) $params['secretKey'], $invoiceId, $amount, $currency, $day),
    ]);
    $href = blokbay_system_url($params) . 'modules/gateways/callback/blokbay.php?' . $query;
    $h = static function ($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };

    return '<form method="get" action="' . $h(blokbay_system_url($params) . 'modules/gateways/callback/blokbay.php') . '" class="blokbay-pay">'
        . '<input type="hidden" name="pay" value="1">'
        . '<input type="hidden" name="invoice" value="' . $invoiceId . '">'
        . '<input type="hidden" name="amount" value="' . $h($amount) . '">'
        . '<input type="hidden" name="currency" value="' . $h($currency) . '">'
        . '<input type="hidden" name="day" value="' . $h($day) . '">'
        . '<input type="hidden" name="t" value="' . $h(blokbay_pay_token((string) $params['secretKey'], $invoiceId, $amount, $currency, $day)) . '">'
        . '<button type="submit" class="btn btn-success" data-href="' . $h($href) . '">' . $h(blokbay_t('pay', $params)) . '</button>'
        . '<p class="small text-muted">' . $h(blokbay_t('intro', $params)) . '</p>'
        . '</form>';
}
