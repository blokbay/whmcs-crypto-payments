<?php
/**
 * Blokbay Crypto Payment Gateway for WHMCS: callback file.
 *
 * Three kinds of request arrive here:
 *  - GET ?pay=1&invoice=..&amount=..&currency=..&day=..&t=..   the client pressed "Pay with crypto": create the
 *    Blokbay payment and redirect to the Blokbay payment page;
 *  - POST with a Blokbay-Signature header                       signed webhook (payment.paid, payment.expired, ping);
 *  - GET ?invoice=..&blokbay_payment=gp_...                     the client is back from the payment page.
 * Paid payments are always read again from the Blokbay API with the secret key before addInvoicePayment is called.
 *
 * @author  Blokbay <mail@blokbay.com>
 * @license MIT
 */

// Require libraries needed for gateway module functions (as in the WHMCS sample callback).
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../blokbay.php';

$gatewayModuleName = basename(__FILE__, '.php');
$gatewayParams = getGatewayVariables($gatewayModuleName);

// Die if module is not active.
if (empty($gatewayParams['type'])) {
    die('Module Not Activated');
}

$systemUrl = blokbay_system_url($gatewayParams);
$client = new Blokbay_WhmcsClient((string) ($gatewayParams['secretKey'] ?? ''), (string) ($gatewayParams['apiUrl'] ?? ''));

/** Ends the request with a status code and a short text (webhooks: Blokbay retries anything that is not 2xx). */
function blokbay_cb_end($code, $text)
{
    if (!headers_sent()) {
        http_response_code((int) $code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $text;
    exit;
}

function blokbay_cb_redirect($url)
{
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('Location: ' . $url, true, 302);
    }
    exit;
}

/** Client currency (= invoice currency in WHMCS) and invoice data, through the internal API. */
function blokbay_cb_invoice($invoiceId)
{
    $invoice = localAPI('GetInvoice', ['invoiceid' => (int) $invoiceId]);
    if (!is_array($invoice) || ($invoice['result'] ?? '') !== 'success') {
        return null;
    }
    $details = localAPI('GetClientsDetails', ['clientid' => (int) $invoice['userid'], 'stats' => false]);
    $clientData = is_array($details['client'] ?? null) ? $details['client'] : (is_array($details) ? $details : []);
    $invoice['currency_code'] = strtoupper((string) ($clientData['currency_code'] ?? ''));
    $invoice['currency_id'] = (int) ($clientData['currency'] ?? 0);
    $invoice['email'] = (string) ($clientData['email'] ?? '');
    $invoice['language'] = (string) ($clientData['language'] ?? '');

    return $invoice;
}

/** Converts an amount from one currency code to another with the WHMCS exchange rates (only when "Convert To For Processing" is used). */
function blokbay_cb_convert($amount, $fromCode, $toCode)
{
    if (!function_exists('convertCurrency')) {
        return null;
    }
    $list = localAPI('GetCurrencies', []);
    $ids = [];
    foreach ((array) ($list['currencies']['currency'] ?? []) as $c) {
        $ids[strtoupper((string) ($c['code'] ?? ''))] = (int) ($c['id'] ?? 0);
    }
    if (empty($ids[$fromCode]) || empty($ids[$toCode])) {
        return null;
    }

    return round((float) convertCurrency($amount, $ids[$fromCode], $ids[$toCode]), 2);
}

/** One request at a time per payment (the webhook and the client's return can arrive together). */
function blokbay_cb_lock($paymentId, $release = false)
{
    if (!class_exists('WHMCS\\Database\\Capsule')) {
        return true;
    }
    $name = 'whmcs_blokbay_' . substr(hash('sha256', $paymentId), 0, 40);
    try {
        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $st = $pdo->prepare($release ? 'SELECT RELEASE_LOCK(?)' : 'SELECT GET_LOCK(?, 10)');
        $st->execute([$name]);

        return $release || (int) $st->fetchColumn() === 1;
    } catch (\Throwable $e) {
        return true;
    }
}

/**
 * Applies a Blokbay payment to its invoice. Returns [status text for the log, invoice id].
 * $source is 'webhook' or 'return'.
 */
function blokbay_cb_apply(array $gatewayParams, array $payment, $gatewayModuleName, $systemUrl, $source)
{
    $paymentId = (string) $payment['id'];
    $invoiceId = blokbay_invoice_from_reference((string) ($payment['reference'] ?? ''), $systemUrl);
    if ($invoiceId === 0) {
        logTransaction($gatewayParams['name'], ['payment' => $paymentId, 'reference' => $payment['reference'] ?? null, 'source' => $source], 'Ignored: not an invoice of this site');

        return ['ignored', 0];
    }
    if (($payment['status'] ?? '') !== 'paid') {
        logTransaction($gatewayParams['name'], ['payment' => $paymentId, 'status' => $payment['status'] ?? null, 'source' => $source], 'Pending');

        return ['pending', $invoiceId];
    }

    // Halts if the invoice does not exist.
    $invoiceId = checkCbInvoiceID($invoiceId, $gatewayParams['name']);
    $invoice = blokbay_cb_invoice($invoiceId);
    if ($invoice === null) {
        logTransaction($gatewayParams['name'], ['payment' => $paymentId, 'invoice' => $invoiceId], 'Error: invoice not readable');

        return ['error', $invoiceId];
    }

    if (!blokbay_cb_lock($paymentId)) {
        blokbay_cb_end(503, 'busy');
    }
    // Halts if this payment is already recorded (repeated webhook, client's return after the webhook).
    checkCbTransID($paymentId);

    $log = [
        'payment' => $paymentId,
        'invoice' => $invoiceId,
        'amount' => $payment['amount'] ?? null,
        'currency' => $payment['currency'] ?? null,
        'coin' => $payment['coin'] ?? null,
        'network' => $payment['network'] ?? null,
        'tx' => $payment['tx'] ?? null,
        'source' => $source,
    ];

    if (strcasecmp((string) ($invoice['status'] ?? ''), 'Paid') === 0) {
        logTransaction($gatewayParams['name'], $log + ['balance' => $invoice['balance'] ?? null], 'Invoice already paid: Blokbay payment not applied, add it as credit if needed');
        blokbay_cb_lock($paymentId, true);

        return ['already_paid', $invoiceId];
    }

    $payCurrency = strtoupper((string) ($payment['currency'] ?? ''));
    $amountDec = Blokbay_WhmcsClient::CURRENCIES[$payCurrency] ?? null;
    if ($amountDec === null || !preg_match('/^\d+(\.\d+)?$/', (string) ($payment['amount'] ?? ''))) {
        logTransaction($gatewayParams['name'], $log, 'Error: amount or currency not valid');
        blokbay_cb_lock($paymentId, true);

        return ['error', $invoiceId];
    }
    $amount = (float) $payment['amount'];

    if ($invoice['currency_code'] !== '' && $payCurrency !== $invoice['currency_code']) {
        // The payment was created in the "Convert To For Processing" currency: back to the invoice currency.
        $converted = blokbay_cb_convert($amount, $payCurrency, $invoice['currency_code']);
        if ($converted === null) {
            logTransaction($gatewayParams['name'], $log + ['invoice_currency' => $invoice['currency_code']], 'Error: currency does not match the invoice, apply the payment manually');
            blokbay_cb_lock($paymentId, true);

            return ['currency_mismatch', $invoiceId];
        }
        $log['converted'] = $converted . ' ' . $invoice['currency_code'];
        $amount = $converted;
    }

    $balance = (float) ($invoice['balance'] ?? 0);
    $status = abs($amount - $balance) < 0.005 ? 'Success' : 'Success (amount ' . number_format($amount, 2, '.', '') . ', balance was ' . number_format($balance, 2, '.', '') . ')';
    logTransaction($gatewayParams['name'], $log, $status);

    addInvoicePayment($invoiceId, $paymentId, $amount, 0, $gatewayModuleName);
    blokbay_cb_lock($paymentId, true);

    return ['paid', $invoiceId];
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// ---------------------------------------------------------------- 1. "Pay with crypto"
if ($method === 'GET' && !empty($_GET['pay'])) {
    $invoiceId = (int) ($_GET['invoice'] ?? 0);
    $amount = (string) ($_GET['amount'] ?? '');
    $currency = strtoupper((string) ($_GET['currency'] ?? ''));
    $day = (string) ($_GET['day'] ?? '');
    $token = (string) ($_GET['t'] ?? '');
    $invoiceUrl = $systemUrl . 'viewinvoice.php?id=' . $invoiceId;
    $fresh = in_array($day, [gmdate('Ymd'), gmdate('Ymd', time() - 86400)], true);
    $expected = blokbay_pay_token((string) ($gatewayParams['secretKey'] ?? ''), $invoiceId, $amount, $currency, $day);
    if ($invoiceId < 1 || !$fresh || !hash_equals($expected, $token) || !Blokbay_WhmcsClient::supported($currency)) {
        blokbay_cb_redirect($invoiceUrl);
    }
    $invoice = blokbay_cb_invoice($invoiceId);
    if ($invoice === null || strcasecmp((string) ($invoice['status'] ?? ''), 'Unpaid') !== 0) {
        blokbay_cb_redirect($invoiceUrl);
    }
    $langParams = ['clientdetails' => ['language' => $invoice['language']]];
    $data = [
        'amount' => Blokbay_WhmcsClient::amount($amount, $currency),
        'currency' => $currency,
        'reference' => blokbay_reference($invoiceId, $systemUrl),
        'description' => mb_substr(blokbay_t('invoice', $langParams, ($invoice['invoicenum'] ?? '') !== '' ? $invoice['invoicenum'] : '#' . $invoiceId), 0, 200),
        'url_success' => $systemUrl . 'modules/gateways/callback/blokbay.php?invoice=' . $invoiceId,
        'url_cancel' => $invoiceUrl,
    ];
    if (filter_var($invoice['email'], FILTER_VALIDATE_EMAIL)) {
        $data['customer_email'] = $invoice['email'];
    }
    // Same key for the same invoice, amount, currency and day: a double click or a reload reuses the payment (valid 24 hours).
    $key = 'whmcs-' . blokbay_site_tag($systemUrl) . '-' . $invoiceId . '-' . $data['amount'] . '-' . $currency . '-' . gmdate('Ymd');
    $res = $client->createPayment($data, $key);
    $url = is_string($res['url'] ?? null) ? $res['url'] : '';
    if (empty($res['id']) || !preg_match('#^https?://#i', $url)) {
        logTransaction($gatewayParams['name'], ['invoice' => $invoiceId, 'error' => $res['error'] ?? 'error', 'message' => $res['message'] ?? null, 'http' => $res['_code'] ?? 0], 'Error: payment not created');
        blokbay_cb_end(502, blokbay_t('failed', $langParams));
    }
    blokbay_cb_redirect($url);
}

// ---------------------------------------------------------------- 2. Signed webhook
if ($method === 'POST') {
    $raw = (string) file_get_contents('php://input');
    $signature = (string) ($_SERVER['HTTP_BLOKBAY_SIGNATURE'] ?? '');
    if (!Blokbay_WhmcsClient::verifySignature($raw, $signature, (string) ($gatewayParams['webhookSecret'] ?? ''))) {
        logTransaction($gatewayParams['name'], ['event' => $_SERVER['HTTP_BLOKBAY_EVENT_ID'] ?? null, 'signature' => $signature !== '' ? 'present' : 'missing'], 'Error: invalid webhook signature');
        blokbay_cb_end(401, 'invalid signature');
    }
    $event = json_decode($raw, true);
    if (!is_array($event) || !isset($event['type'])) {
        blokbay_cb_end(400, 'bad payload');
    }
    $pk = trim((string) ($gatewayParams['publicKey'] ?? ''));
    if ($pk !== '' && ($event['account'] ?? null) !== $pk) {
        logTransaction($gatewayParams['name'], ['event' => $event['id'] ?? null, 'account' => $event['account'] ?? null], 'Error: webhook from another Blokbay account');
        blokbay_cb_end(400, 'wrong account');
    }
    if ($event['type'] !== 'payment.paid') {
        blokbay_cb_end(200, 'ok: nothing to do for ' . substr((string) $event['type'], 0, 40));
    }
    $paymentId = (string) ($event['data']['id'] ?? '');
    if (!Blokbay_WhmcsClient::isPaymentId($paymentId)) {
        blokbay_cb_end(400, 'payment id missing');
    }
    // Never trust the request body: read the payment again with the secret key.
    $payment = $client->getPayment($paymentId);
    if (($payment['id'] ?? null) !== $paymentId || !isset($payment['status'])) {
        blokbay_cb_end(503, 'payment not readable, retry later');
    }
    $result = blokbay_cb_apply($gatewayParams, $payment, $gatewayModuleName, $systemUrl, 'webhook');
    blokbay_cb_end(200, 'ok: ' . $result[0]);
}

// ---------------------------------------------------------------- 3. Client back from the payment page
$invoiceId = (int) ($_GET['invoice'] ?? 0);
$paymentId = (string) ($_GET['blokbay_payment'] ?? '');
$back = $systemUrl . ($invoiceId > 0 ? 'viewinvoice.php?id=' . $invoiceId : 'clientarea.php?action=invoices');
if ($invoiceId < 1 || !Blokbay_WhmcsClient::isPaymentId($paymentId)) {
    blokbay_cb_redirect($back);
}
// checkCbTransID() halts when the webhook already recorded the payment: the client is still sent to the invoice.
$GLOBALS['blokbay_back'] = $back . '&paymentsuccess=true';
register_shutdown_function(static function () {
    if (!empty($GLOBALS['blokbay_back']) && !headers_sent()) {
        header('Location: ' . $GLOBALS['blokbay_back'], true, 302);
    }
});
$payment = $client->getPayment($paymentId);
if (($payment['id'] ?? null) !== $paymentId || ($payment['status'] ?? '') !== 'paid'
    || blokbay_invoice_from_reference((string) ($payment['reference'] ?? ''), $systemUrl) !== $invoiceId) {
    $GLOBALS['blokbay_back'] = $back;
    blokbay_cb_redirect($back);
}
$result = blokbay_cb_apply($gatewayParams, $payment, $gatewayModuleName, $systemUrl, 'return');
if (!in_array($result[0], ['paid', 'already_paid'], true)) {
    $GLOBALS['blokbay_back'] = $back;
}
blokbay_cb_redirect($GLOBALS['blokbay_back']);
