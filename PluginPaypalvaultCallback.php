<?php

require_once 'api.php';

class PluginPaypalvaultCallback extends PluginCallback
{
    private $api;

    public function processCallback()
    {
        // Execute PluginCallback::processCallback() first
        if (!parent::processCallback()) {
            return;
        }

        $this->api = new PayPalVaultAPI();

        // PayPal webhooks are POSTed to this same URL
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->processWebhook();
            return;
        }

        CE_Lib::log(4, 'PayPal Vault callback invoked');

        $clientId = isset($_GET['clientId']) ? (string) $_GET['clientId'] : '';
        $invoiceId = isset($_GET['invoiceId']) ? (string) $_GET['invoiceId'] : '';
        $isSignup = isset($_GET['isSignup']) && $_GET['isSignup'] == 1;
        $timestamp = isset($_GET['ts']) ? (string) $_GET['ts'] : '';
        $signature = isset($_GET['sig']) ? (string) $_GET['sig'] : '';

        $clientExecURL = CE_Lib::getSoftwareURL();
        if ($invoiceId === '') {
            $successUrl = $clientExecURL . "/index.php?fuse=clients&controller=userprofile&view=paymentmethod";
            $failureUrl = $successUrl;
        } elseif ($isSignup) {
            if ($this->settings->get('Signup Completion URL') != '') {
                $successUrl = $this->settings->get('Signup Completion URL') . '?success=1';
                $failureUrl = $this->settings->get('Signup Completion URL');
            } else {
                $successUrl = $clientExecURL . "/order.php?step=complete&pass=1";
                $failureUrl = $clientExecURL . "/order.php?step=3";
            }
        } else {
            $successUrl = $clientExecURL . "/index.php?fuse=billing&paid=1&controller=invoice&view=invoice&id=" . urlencode($invoiceId);
            $failureUrl = $clientExecURL . "/index.php?fuse=billing&cancel=1&controller=invoice&view=invoice&id=" . urlencode($invoiceId);
        }

        // The callback is public: only trust the client, invoice and signup flag that we signed,
        // and only charge an invoice that belongs to that client.
        $invoice = null;
        if ($invoiceId !== '') {
            $invoice = new Invoice($invoiceId);
        }
        $isTrusted = $clientId !== ''
            && $this->api->isValidCallbackSignature($clientId, $invoiceId, $isSignup, $timestamp, $signature)
            && ($invoice === null || (string) $invoice->getUserID() === $clientId);
        if (!$isTrusted) {
            CE_Lib::log(1, 'PayPal Vault callback rejected: invalid signature or invoice owner (client ' . $clientId . ', invoice ' . $invoiceId . ')');
            CE_Lib::addErrorMessage($this->user->lang('Your payment method was not updated'));
            header('Location: ' . $failureUrl);
            exit;
        }

        try {
            $vaultId = $this->handleVaultReturn($clientId);
        } catch (Exception $e) {
            CE_Lib::log(1, 'PayPal Vault callback: could not save the vault for client ' . $clientId . ': ' . $e->getMessage());
            CE_Lib::addErrorMessage($this->user->lang('Your payment method was not updated'));
            header('Location: ' . $failureUrl);
            exit;
        }

        // Skip the charge when the invoice is already paid, e.g. when the client reloads this page
        if ($invoice !== null && $invoice->getBalanceDue() > 0) {
            $params = [
                'userCurrency' => $invoice->getCurrency(),
                'invoiceTotal' => $invoice->getBalanceDue(),
                'invoiceNumber' => $invoiceId
            ];

            // chargeVault() records a failed charge on the invoice
            if ($this->api->chargeVault($params, $vaultId) !== '') {
                CE_Lib::addErrorMessage($this->user->lang('There was an error performing this operation.'));
                header('Location: ' . $failureUrl);
                exit;
            }
        }

        header('Location: ' . $successUrl);
        exit;
    }

    /**
     * Handle a PayPal webhook for a capture that was pending.
     *
     * Only the capture id is taken from the body; settlePendingCapture() reads the capture back
     * from PayPal before changing the invoice.
     *
     * @return void
     */
    private function processWebhook()
    {
        $event = json_decode((string) file_get_contents('php://input'), true);
        $eventType = is_array($event) ? mb_strtoupper((string) ($event['event_type'] ?? '')) : '';
        $captureId = is_array($event) ? (string) ($event['resource']['id'] ?? '') : '';

        $handledEvents = array('PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED');
        if (!in_array($eventType, $handledEvents, true) || $captureId === '') {
            CE_Lib::log(4, 'PayPal Vault webhook ignored: ' . $eventType);
            return;
        }

        try {
            $result = $this->api->settlePendingCapture($captureId);
            CE_Lib::log(4, 'PayPal Vault webhook ' . $eventType . ': ' . $result);
        } catch (Exception $e) {
            // Ask PayPal to send the webhook again later
            CE_Lib::log(1, 'PayPal Vault webhook ' . $eventType . ' for capture ' . $captureId . ' failed: ' . $e->getMessage());
            http_response_code(500);
        }
    }

    /**
     * Exchange the approved setup token for a payment token and save it for the client.
     *
     * @param string $clientId Client id, already verified against the callback signature.
     *
     * @return string The payment token (vault) id.
     */
    private function handleVaultReturn($clientId)
    {
        $setupToken = isset($_GET['approval_token_id']) ? (string) $_GET['approval_token_id'] : '';
        if ($setupToken === '') {
            throw new CE_Exception('Missing PayPal setup token in return.');
        }

        $paymentToken = $this->api->exchangeSetupTokenForPaymentToken($setupToken);

        if (!isset($paymentToken['id']) || $paymentToken['id'] === '') {
            throw new CE_Exception('Unable to exchange setup token for PayPal payment token.');
        }

        $this->setVaultIdForThisPlugin($clientId, $paymentToken['id']);

        return $paymentToken['id'];
    }

    /**
     * Store the vault id (Payment Token) to Billing-Profile-ID for this plugin folder key.
     */
    private function setVaultIdForThisPlugin($clientId, $profile_id)
    {
        $user = new User($clientId);

        $Billing_Profile_ID = '';
        $profile_id_array = array();
        if ($user->getCustomFieldsValue('Billing-Profile-ID', $Billing_Profile_ID) && $Billing_Profile_ID != '') {
            $existing = @unserialize($Billing_Profile_ID);
            if (is_array($existing)) {
                $profile_id_array = $existing;
            }
        }


        $profile_id_array[basename(dirname(__FILE__))] = $profile_id;
        $user->updateCustomTag('Billing-Profile-ID', serialize($profile_id_array));
        $user->save();
    }
}
