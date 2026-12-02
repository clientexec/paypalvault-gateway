<?php

require_once 'modules/billing/models/class.gateway.plugin.php';

class PayPalVaultAPI
{
    /**
     * Seconds a signed callback URL stays valid.
     */
    private const CALLBACK_LIFETIME = 86400;

    /**
     * Webhook events the callback handles: a pending capture finishing at PayPal.
     */
    private const WEBHOOK_EVENTS = array('PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED');

    /**
     * Whether the webhook was already checked in this request.
     *
     * @var bool
     */
    private static $webhookChecked = false;

    private $settings;

    public function __construct()
    {
        $this->settings = new CE_Settings();
    }

    /**
     * Charge an invoice to a vaulted PayPal token and record the result on the invoice.
     *
     * Failures are recorded as rejected payments instead of being thrown, so batch processing
     * carries on with the next invoice. A PENDING capture is recorded as pending, which takes
     * the invoice out of automatic charging and avoids charging it again.
     *
     * @param array  $params  Expects invoiceNumber, invoiceTotal and userCurrency (or currency).
     * @param string $vaultId PayPal payment token id.
     *
     * @return string Empty on success or pending, otherwise the error message.
     */
    public function chargeVault($params, $vaultId)
    {
        $amount = sprintf("%01.2f", round($params['invoiceTotal'], 2));

        $user = null;
        $cPlugin = new Plugin($params['invoiceNumber'], 'paypalvault', $user);
        $cPlugin->setAmount($amount);
        $cPlugin->setAction('charge');
        $cPlugin->m_Last4 = "NA";

        try {
            $order = $this->createVaultedOrder($params, $vaultId);
        } catch (Exception $e) {
            CE_Lib::log(1, 'PayPal Vault charge failed for invoice ' . $params['invoiceNumber'] . ': ' . $e->getMessage());
            $cPlugin->PaymentRejected("PayPal Vault payment of {$amount} was rejected: " . $e->getMessage());
            return $e->getMessage();
        }

        if (!isset($order['id']) || $order['id'] === '') {
            $error = 'Unable to create PayPal order for vaulted charge.';
            CE_Lib::log(1, 'PayPal Vault charge failed for invoice ' . $params['invoiceNumber'] . ': ' . $error);
            $cPlugin->PaymentRejected("PayPal Vault payment of {$amount} was rejected: " . $error);
            return $error;
        }

        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;
        // Fall back to the order id when PayPal returns no capture
        $captureId = $capture['id'] ?? $order['id'];
        $status = mb_strtoupper((string) ($capture['status'] ?? ($order['status'] ?? '')));

        $cPlugin->setTransactionID($captureId);

        switch ($status) {
            case 'COMPLETED':
                $cPlugin->PaymentAccepted($amount, "PayPal Vault payment of {$amount} was accepted. (Capture ID: {$captureId})", $captureId);
                return '';
            case 'PENDING':
                $cPlugin->PaymentPending("PayPal Vault payment of {$amount} is pending at PayPal. (Capture ID: {$captureId})", $captureId);
                // The webhook is what marks this invoice paid later
                $this->ensureWebhookQuietly();
                return '';
            default:
                $error = 'PayPal charge did not complete. Status: ' . $status;
                CE_Lib::log(1, 'PayPal Vault charge failed for invoice ' . $params['invoiceNumber'] . ': ' . $error);
                $cPlugin->PaymentRejected("PayPal Vault payment of {$amount} was rejected: " . $error . " (Capture ID: {$captureId})");
                return $error;
        }
    }

    /**
     * Sign the callback parameters so the callback can trust the client, invoice and signup flag.
     *
     * @param int|string $clientId  Client id.
     * @param int|string $invoiceId Invoice id, or empty when only the payment method is updated.
     * @param bool       $isSignup  Whether the payment comes from signup.
     * @param int|string $timestamp Unix time the callback URL was created.
     *
     * @return string
     */
    public function getCallbackSignature($clientId, $invoiceId, $isSignup, $timestamp)
    {
        $secret = (string) $this->settings->get('plugin_paypalvault_Secret');
        if ($secret === '') {
            throw new CE_Exception('PayPal Vault Secret is not configured.');
        }

        return hash_hmac('sha256', $clientId . '|' . $invoiceId . '|' . ($isSignup ? '1' : '0') . '|' . $timestamp, $secret);
    }

    /**
     * Check a callback signature created by getCallbackSignature(), and that it hasn't expired.
     *
     * @param int|string $clientId  Client id.
     * @param int|string $invoiceId Invoice id, or empty.
     * @param bool       $isSignup  Whether the payment comes from signup.
     * @param string     $timestamp Timestamp from the callback URL.
     * @param string     $signature Signature from the callback URL.
     *
     * @return bool
     */
    public function isValidCallbackSignature($clientId, $invoiceId, $isSignup, $timestamp, $signature)
    {
        if ($signature === '' || (string) $this->settings->get('plugin_paypalvault_Secret') === '') {
            return false;
        }

        if (!ctype_digit((string) $timestamp)) {
            return false;
        }

        // Allow a little clock drift into the future
        $age = time() - (int) $timestamp;
        if ($age > self::CALLBACK_LIFETIME || $age < -300) {
            return false;
        }

        return hash_equals($this->getCallbackSignature($clientId, $invoiceId, $isSignup, $timestamp), $signature);
    }

    /**
     * Get a capture from PayPal.
     *
     * @param string $captureId PayPal capture id.
     *
     * @return array
     */
    public function getCapture($captureId)
    {
        $accessToken = $this->getAnAccessToken();

        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken
        );

        return $this->makeApiRequest('/v2/payments/captures/' . urlencode($captureId), $headers, false, 'GET');
    }

    /**
     * URL PayPal sends webhooks to: this plugin's callback.
     *
     * @return string
     */
    public static function getWebhookUrl()
    {
        return rtrim(CE_Lib::getSoftwareURL(), '/') . '/plugins/gateways/paypalvault/callback.php';
    }

    /**
     * Make sure the PayPal app has a webhook for this site's callback with the capture events.
     *
     * Same approach as the PayPal plugin: list the app's webhooks, then create ours if it's missing.
     * A webhook already at our URL is extended with any missing events.
     * PayPal only accepts HTTPS webhook URLs, so nothing is done for an HTTP site.
     *
     * @return string What was done, for the log.
     */
    public function ensureWebhook()
    {
        $url = self::getWebhookUrl();
        if (mb_strtolower(mb_substr($url, 0, 8)) !== 'https://') {
            return 'skipped, PayPal webhooks need an HTTPS URL (' . $url . ')';
        }

        $accessToken = $this->getAnAccessToken();
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken
        );

        $list = $this->makeApiRequest('/v1/notifications/webhooks', $headers, false, 'GET');
        if (!isset($list['webhooks']) || !is_array($list['webhooks'])) {
            throw new CE_Exception('Unable to list PayPal webhooks.');
        }

        foreach ($list['webhooks'] as $webhook) {
            if (!isset($webhook['url']) || $webhook['url'] !== $url) {
                continue;
            }

            $names = array();
            foreach ($webhook['event_types'] ?? array() as $eventType) {
                if (isset($eventType['name'])) {
                    $names[] = $eventType['name'];
                }
            }
            $missing = array_diff(self::WEBHOOK_EVENTS, $names);
            if (in_array('*', $names, true) || count($missing) === 0) {
                return 'webhook ' . ($webhook['id'] ?? '') . ' already set up';
            }

            $eventTypes = array();
            foreach (array_merge($names, array_values($missing)) as $name) {
                $eventTypes[] = array('name' => $name);
            }
            $patch = array(array('op' => 'replace', 'path' => '/event_types', 'value' => $eventTypes));
            $this->makeApiRequest('/v1/notifications/webhooks/' . urlencode($webhook['id']), $headers, json_encode($patch), 'PATCH');

            return 'webhook ' . $webhook['id'] . ' updated with ' . implode(', ', $missing);
        }

        $eventTypes = array();
        foreach (self::WEBHOOK_EVENTS as $name) {
            $eventTypes[] = array('name' => $name);
        }
        $created = $this->makeApiRequest(
            '/v1/notifications/webhooks',
            $headers,
            json_encode(array('url' => $url, 'event_types' => $eventTypes)),
            'POST'
        );
        if (!isset($created['id'])) {
            throw new CE_Exception('Unable to create PayPal webhook.');
        }

        return 'webhook ' . $created['id'] . ' created';
    }

    /**
     * Run ensureWebhook() once per request without letting a failure stop a payment.
     *
     * @return void
     */
    public function ensureWebhookQuietly()
    {
        if (self::$webhookChecked) {
            return;
        }
        self::$webhookChecked = true;

        try {
            CE_Lib::log(4, 'PayPal Vault webhook: ' . $this->ensureWebhook());
        } catch (Exception $e) {
            CE_Lib::log(1, 'PayPal Vault could not set up its PayPal webhook, so pending payments will not update automatically: ' . $e->getMessage());
        }
    }

    /**
     * Settle a pending capture once PayPal completes or declines it.
     *
     * Called from the webhook. The webhook body isn't trusted: the capture is read back from
     * PayPal, and only a pending invoice that recorded this capture is updated.
     *
     * @param string $captureId PayPal capture id from the webhook.
     *
     * @return string What was done, for the log.
     */
    public function settlePendingCapture($captureId)
    {
        $finder = new Plugin();
        if (!$finder->retrieveInvoiceForTransaction($captureId)) {
            return 'No invoice has capture ' . $captureId;
        }
        $invoiceId = $finder->m_ID;

        $invoice = new Invoice($invoiceId);
        if (!$invoice->isPending()) {
            return 'Invoice ' . $invoiceId . ' is not pending';
        }

        $capture = $this->getCapture($captureId);
        $status = mb_strtoupper((string) ($capture['status'] ?? ''));
        $amount = sprintf('%01.2f', round((float) ($capture['amount']['value'] ?? 0), 2));

        $user = null;
        $cPlugin = new Plugin($invoiceId, 'paypalvault', $user);
        $cPlugin->setAmount($amount);
        $cPlugin->setAction('charge');
        $cPlugin->m_Last4 = "NA";
        $cPlugin->setTransactionID($captureId);

        switch ($status) {
            case 'COMPLETED':
                $cPlugin->PaymentAccepted($amount, "PayPal Vault payment of {$amount} was completed at PayPal. (Capture ID: {$captureId})", $captureId);
                return 'Invoice ' . $invoiceId . ' paid';
            case 'DECLINED':
            case 'FAILED':
                $cPlugin->PaymentRejected("PayPal Vault payment of {$amount} was declined at PayPal. Status: {$status} (Capture ID: {$captureId})");
                return 'Invoice ' . $invoiceId . ' payment declined';
            default:
                return 'Capture ' . $captureId . ' is ' . $status . '; invoice ' . $invoiceId . ' left pending';
        }
    }
    /**
     * Create a Setup Token for PayPal Vault.
     */
    public function createVaultSetupToken($params, $returnUrl, $cancelUrl)
    {
        $accessToken = $this->getAnAccessToken();

        $brandName = $this->settings->get('plugin_paypalvault_Brand Name');
        if ($brandName == '') {
            $brandName = $this->settings->get('Company Name');
        }



        $payload = array(
            'customer' => [
                'id' => $params['CustomerID']
            ],
            'payment_source' => array(
                'paypal' => array(
                    'description' => "{$brandName} Billing Authorization",
                    'permit_multiple_payment_tokens' => false,
                    'usage_pattern' => 'DEFERRED',
                    'usage_type' => 'MERCHANT',
                    'customer_type' => 'CONSUMER',
                    'experience_context' => array(
                        'shipping_preference' => 'NO_SHIPPING',
                        'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
                        'brand_name' => $brandName,
                        'return_url' => $returnUrl,
                        'cancel_url' => $cancelUrl
                    )
                )
            )
        );

        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: ' . uniqid('ce_', true)
        );

        return $this->makeApiRequest('/v3/vault/setup-tokens', $headers, json_encode($payload), 'POST');
    }

    /**
     * Exchange a Setup Token for a Payment Token (vault id).
     */
    public function exchangeSetupTokenForPaymentToken($setupTokenId)
    {
        $accessToken = $this->getAnAccessToken();

        $payload = array(
            'payment_source' => array(
                'token' => array(
                    'id' => $setupTokenId,
                    'type' => 'SETUP_TOKEN'
                )
            )
        );

        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: ' . uniqid('ce_', true)
        );

        return $this->makeApiRequest('/v3/vault/payment-tokens', $headers, json_encode($payload), 'POST');
    }

    /**
     * Create an order using a vaulted PayPal token.
     */
    public function createVaultedOrder($params, $vaultId)
    {
        $currency = $params['userCurrency'];
        if ($currency == '') {
            $currency = $params['currency'];
        }
        if ($currency == '') {
            $currency = 'USD';
        }

        $amount = sprintf("%01.2f", round($params['invoiceTotal'], 2));
        CE_Lib::log(4, 'PayPalVault createVaultedOrder using vault_id=' . $vaultId . ' invoice=' . $params['invoiceNumber'] . ' amount=' . $amount . ' ' . $currency);

        $accessToken = $this->getAnAccessToken();

        $payload = array(
            'intent' => 'CAPTURE',
            'purchase_units' => array(
                array(
                    'reference_id' => (string)$params['invoiceNumber'],
                    'amount' => array(
                        'currency_code' => $currency,
                        'value' => (string)$amount
                    )
                )
            ),
            'payment_source' => array(
                'paypal' => array(
                    'vault_id' => $vaultId
                )
            )
        );

        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: ' . uniqid('ce_', true)
        );

        return $this->makeApiRequest('/v2/checkout/orders', $headers, json_encode($payload), 'POST');
    }

    /**
     * Capture an order.
     */
    public function captureOrder($params, $orderId)
    {
        $accessToken = $this->getAnAccessToken();

        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: ' . uniqid('ce_', true)
        );

        return $this->makeApiRequest('/v2/checkout/orders/' . urlencode($orderId) . '/capture', $headers, false, 'POST');
    }

    /**
     * Refund a PayPal capture (full or partial).
     *
     * @param array $params
     *   Expected keys:
     *     - invoiceRefundTransactionId (required) PayPal capture id
     *     - amount (optional) amount to refund; when omitted PayPal refunds the remaining captured amount
     *     - currency (optional) currency of amount; defaults to userCurrency
     *
     * @return array STATUS (COMPLETED or PENDING), REFUND_ID, and AMOUNT/CURRENCY as reported by PayPal
     *               (AMOUNT is null when PayPal does not return it and no amount was requested)
     */
    public function refundOrder($params)
    {
        $captureId = $params['invoiceRefundTransactionId'] ?? null;
        if ($captureId === null || $captureId === '') {
            throw new CE_Exception('Missing PayPal capture id for refund.');
        }

        $currency = $params['currency'] ?? ($params['userCurrency'] ?? 'USD');
        $amount = $params['amount'] ?? null;

        $payload = false;
        if ($amount !== null && $amount !== '' && is_numeric($amount)) {
            // PayPal requires correctly formatted decimals
            $amount = number_format((float)$amount, 2, '.', '');

            $payload = json_encode([
                'amount' => [
                    'value' => $amount,
                    'currency_code' => $currency
                ]
            ]);
        } else {
            $amount = null;
        }

        $accessToken = $this->getAnAccessToken();
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: ' . uniqid('ce_refund_', true),
            // Ask for the full refund resource so the response includes the refunded amount
            'Prefer: return=representation'
        ];

        $response = $this->makeApiRequest(
            '/v2/payments/captures/' . urlencode($captureId) . '/refund',
            $headers,
            $payload,
            'POST'
        );

        if (!isset($response['status']) || !isset($response['id'])) {
            throw new CE_Exception('Unexpected PayPal refund response.');
        }

        $status = strtoupper($response['status']);
        if ($status !== 'COMPLETED' && $status !== 'PENDING') {
            $reason = $response['status_details']['reason'] ?? '';
            throw new CE_Exception(
                'PayPal refund not completed. Status: ' . $response['status'] . ($reason !== '' ? ' (' . $reason . ')' : '')
            );
        }

        if (isset($response['amount']['value'])) {
            $amount = $response['amount']['value'];
            $currency = $response['amount']['currency_code'] ?? $currency;
        }

        return [
            'STATUS' => $status,
            'REFUND_ID' => $response['id'],
            'AMOUNT' => $amount,
            'CURRENCY' => $currency
        ];
    }



    /**
     * OAuth token (Client Credentials) - uses /v1/oauth2/token.
     */
    public function getAnAccessToken()
    {
        $sandbox = ($this->settings->get('plugin_paypalvault_Use PayPal Sandbox') == '1') ? 'sandbox.' : '';
        $url = 'https://api-m.' . $sandbox . 'paypal.com/v1/oauth2/token';

        $clientId = $this->settings->get('plugin_paypalvault_Client ID');
        $secret = $this->settings->get('plugin_paypalvault_Secret');

        $header = array(
            'Content-Type: application/x-www-form-urlencoded'
        );

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $clientId . ':' . $secret);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, 'grant_type=client_credentials');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);

        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $caPathOrFile = \Composer\CaBundle\CaBundle::getSystemCaRootBundlePath();
        curl_setopt($ch, is_dir($caPathOrFile) ? CURLOPT_CAPATH : CURLOPT_CAINFO, $caPathOrFile);

        $response = curl_exec($ch);

        if (!$response) {
            throw new CE_Exception('cURL Paypal Error: ' . curl_error($ch) . ' (' . curl_errno($ch) . ')');
        }

        $response = json_decode($response, true);
        curl_close($ch);

        if (!isset($response['access_token'])) {
            CE_Lib::log(4, 'PayPal OAuth response: ' . print_r($response, true));
            throw new CE_Exception('Unable to obtain PayPal access token.');
        }

        return $response['access_token'];
    }

    /**
     * Generic PayPal API request helper supporting v2/v3 endpoints.
     *
     * $path should start with "/v2/..." or "/v3/..." etc.
     */
    public function makeApiRequest($path, $headers, $data = false, $method = 'POST', $acceptHTTPcode = false)
    {
        $sandbox = ($this->settings->get('plugin_paypalvault_Use PayPal Sandbox') == '1') ? 'sandbox.' : '';
        $base = 'https://api-m.' . $sandbox . 'paypal.com';
        $url = $base . $path;

        CE_Lib::log(4, 'Making PayPalVault request to: ' . $url);

        $ch = curl_init($url);

        switch (strtoupper($method)) {
            case 'POST':
                curl_setopt($ch, CURLOPT_POST, 1);
                break;
            case 'PATCH':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
                break;
            case 'GET':
                curl_setopt($ch, CURLOPT_HTTPGET, 1);
                break;
            default:
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
                break;
        }

        if ($data !== false) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);

        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $caPathOrFile = \Composer\CaBundle\CaBundle::getSystemCaRootBundlePath();
        curl_setopt($ch, is_dir($caPathOrFile) ? CURLOPT_CAPATH : CURLOPT_CAINFO, $caPathOrFile);

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($raw === false) {
            CE_Lib::log(4, 'PayPalVault Response HTTP Code: ' . print_r($httpCode, true));
            if (!$acceptHTTPcode || !in_array($httpCode, $acceptHTTPcode)) {
                throw new CE_Exception('cURL Paypal Error: ' . curl_error($ch) . ' (' . curl_errno($ch) . ')');
            }
            curl_close($ch);
            return array();
        }

        $decoded = json_decode($raw, true);
        CE_Lib::log(4, 'PayPalVault Response HTTP Code: ' . print_r($httpCode, true));
        CE_Lib::log(4, 'PayPalVault Response: ' . print_r($decoded, true));

        // Basic error handling
        if ($httpCode >= 400) {
            $msg = 'PayPal API error';
            if (is_array($decoded)) {
                if (isset($decoded['message'])) {
                    $msg = $decoded['message'];
                } elseif (isset($decoded['name'])) {
                    $msg = $decoded['name'];
                }
                if (isset($decoded['details'][0]['description'])) {
                    $msg .= ' - ' . $decoded['details'][0]['description'];
                }
            }
            curl_close($ch);
            throw new CE_Exception($msg);
        }

        curl_close($ch);
        return is_array($decoded) ? $decoded : array();
    }
}
