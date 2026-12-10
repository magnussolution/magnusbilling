<?php

/**
 * Native NOWPayments checkout: pkg_method_pay.payment_method = nowpayments.
 * client_id = API Key; client_secret = IPN Secret used to authenticate callbacks.
 * No URL or username configuration is needed.
 * Callback: https://HOST/mbilling/index.php/nowpayments/ipn?id_method=METHOD_ID
 * Agent callbacks also include agent=USERNAME; without agent, callbacks select
 * the administrator (id_user=1). Legacy callbacks without id_method require
 * one method per owner. Disabled methods can still finish pending invoices.
 * Requires InnoDB, cURL, public HTTPS and the nowpayments CSRF exception.
 * Credits actual receipts in finished/partially_paid states, converted to
 * base_currency minus provider costs and pkg_method_pay.fee (%). A ledger
 * records cumulative credit so later callbacks apply only the difference.
 * Keep refill descriptions unchanged because they prevent duplicate credits.
 */
class NowpaymentsController extends Controller
{
    public $addAuthorizedNoSession = 'nowpayments';

    protected $apiKey;
    protected $ipnSecret;
    protected $diagnosticId;

    public function actionIndex()
    {
        $user = User::model()->findByPk((int) Yii::app()->session['id_user']);
        $method = $this->paymentMethod(isset($_GET['id_method']) ? $_GET['id_method'] : 0, true, $user ? (int) $user->id_user : 1);
        $amount = isset($_GET['amount']) && is_scalar($_GET['amount']) ? (string) $_GET['amount'] : '';
        if ($user && $this->ownsMethod($method, $user) && $amount === '') {
            header('Content-Type: text/html; charset=utf-8');
            echo '<form method="get" action="' . CHtml::encode($this->createUrl('nowpayments/index')) . '">';
            echo '<input type="hidden" name="id_method" value="' . (int) $method->id . '">';
            echo '<label>' . CHtml::encode(Yii::t('zii', 'Amount')) . ' (' .
                CHtml::encode($this->config['global']['base_currency']) . ') ';
            echo '<input name="amount" type="number" min="0.01" step="0.01" required></label> ';
            echo '<button type="submit">' . CHtml::encode(Yii::t('zii', 'Continue')) . '</button></form>';
            return;
        }
        if (!$user || !$this->ownsMethod($method, $user) ||
            !preg_match('/^\d{1,9}(\.\d{1,4})?$/D', $amount) || (float) $amount <= 0) {
            $this->invalid();
        }
        // Accept the panel's four decimal places and charge exactly two.
        $amount = number_format((float) $amount, 2, '.', '');
        if ((float) $amount <= 0) {
            $this->invalid();
        }
        $min = (float) $method->min;
        $plan = Plan::model()->findByPk($user->id_plan);
        if ($plan) {
            $parts = explode(' ', $plan->name);
            if (is_numeric(end($parts))) {
                $min = (float) end($parts);
            }
        }
        if (($min > 0 && (float) $amount < $min) ||
            ($method->max > 0 && (float) $amount > $method->max)) {
            $this->invalid();
        }
        $currency = $this->paymentCurrency();
        // Bind the beneficiary, method, amount and currency without trusting callback query parameters.
        $order = implode('-', ['mb8', $method->id, $user->id,
            number_format((float) $amount, 2, '.', ''), $currency, bin2hex(random_bytes(12))]);
        $order .= '-' . hash_hmac('sha256', $order, $this->ipnSecret);
        $invoice = $this->api($method, 'invoice', [
            'price_amount' => (float) $amount,
            'price_currency' => $currency,
            'is_fee_paid_by_user' => false,
            'order_id' => $order,
            'order_description' => (string) $user->username,
            'ipn_callback_url' => $this->callbackUrl($method, $user),
        ]);
        $url = isset($invoice['invoice_url']) ? $invoice['invoice_url'] : '';
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'], $parts['host']) ||
            $parts['scheme'] !== 'https' || strtolower($parts['host']) !== 'nowpayments.io') {
            $this->invalid(502);
        }
        $this->redirect($url);
    }

    public function actionIpn()
    {
        $this->diagnostic('ipn_received', [
            'request_method' => Yii::app()->request->requestType,
            'method_id' => isset($_GET['id_method']) && is_scalar($_GET['id_method']) ? (int) $_GET['id_method'] : null,
            'content_type' => isset($_SERVER['CONTENT_TYPE']) ? substr($_SERVER['CONTENT_TYPE'], 0, 100) : '',
        ]);
        if (Yii::app()->request->requestType !== 'POST') {
            $this->invalid(405);
        }
        $method = $this->paymentMethod(isset($_GET['id_method']) ? $_GET['id_method'] : 0, false);
        $rawBody = $this->readPayload();
        $body = json_decode($rawBody, true);
        $jsonError = json_last_error_msg();
        $signature = isset($_SERVER['HTTP_X_NOWPAYMENTS_SIG']) ? $_SERVER['HTTP_X_NOWPAYMENTS_SIG'] : '';
        $this->diagnostic('ipn_decoded', [
            'body_bytes' => strlen((string) $rawBody),
            'body_sha256' => hash('sha256', (string) $rawBody),
            'json_error' => $jsonError,
            'wire_numbers' => $this->wireNumbers((string) $rawBody),
            'empty_object_count' => substr_count((string) $rawBody, '{}'),
            'signature_present' => $signature !== '',
            'signature_length' => strlen($signature),
            'payment' => is_array($body) ? $this->paymentDetails($body) : [],
        ]);
        if (!is_array($body) || !preg_match('/^[a-f0-9]{128}$/iD', $signature)) {
            $this->invalid();
        }
        $this->sortPayload($body);
        $canonical = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $expected = hash_hmac('sha512', $canonical, $this->ipnSecret);
        if (!hash_equals($expected, strtolower($signature))) {
            $this->diagnostic('signature_mismatch', [
                'canonical_sha256' => hash('sha256', $canonical),
                'canonical_bytes' => strlen($canonical),
                'received_signature_sha256' => hash('sha256', strtolower($signature)),
                'calculated_signature_sha256' => hash('sha256', $expected),
                'raw_body_signature_matches' => hash_equals(hash_hmac('sha512', $rawBody, $this->ipnSecret), strtolower($signature)),
                'ascii_json_signature_matches' => hash_equals(hash_hmac('sha512', json_encode($body, JSON_UNESCAPED_SLASHES), $this->ipnSecret), strtolower($signature)),
                'serialize_precision' => ini_get('serialize_precision'),
                'precision' => ini_get('precision'),
                'php_version' => PHP_VERSION,
                'json_encode_error' => json_last_error_msg(),
            ]);
            $this->invalid(403);
        }
        $this->diagnostic('signature_verified');
        if (!isset($body['payment_status']) || !in_array($body['payment_status'], ['finished', 'partially_paid'], true)) {
            $this->diagnostic('payment_not_finished', $this->paymentDetails($body));
            $this->ack();
        }
        if (!isset($body['payment_id']) || !preg_match('/^\d+$/D', (string) $body['payment_id'])) {
            $this->invalid();
        }
        $payment = $this->api($method, 'payment/' . $body['payment_id']);
        $this->diagnostic('api_payment_received', $this->paymentDetails($payment));
        $order = isset($payment['order_id']) ? $payment['order_id'] : '';
        if (!is_string($order) || !preg_match('/^mb8-(\d+)-(\d+)-(\d+\.\d{2,4})-([a-z]{3})-([a-f0-9]{24})-([a-f0-9]{64})$/D', $order, $match)) {
            $this->invalid();
        }
        $unsigned = substr($order, 0, strrpos($order, '-'));
        if (!hash_equals(hash_hmac('sha256', $unsigned, $this->ipnSecret), $match[6]) ||
            (int) $match[1] !== (int) $method->id ||
            !isset($payment['payment_status'], $payment['payment_id'], $payment['price_currency'], $payment['price_amount']) ||
            (string) $payment['payment_id'] !== (string) $body['payment_id'] ||
            !in_array($payment['payment_status'], ['finished', 'partially_paid'], true) ||
            strtolower($payment['price_currency']) !== $match[4] ||
            $this->paymentCurrency() !== $match[4] ||
            !is_numeric($payment['price_amount']) || abs((float) $payment['price_amount'] - (float) $match[3]) > 0.000001 ||
            (float) $match[3] <= 0) {
            $this->invalid();
        }
        $this->applyPaymentCredit($method, $payment, $match, $order);
        $this->ack();
    }

    protected function applyPaymentCredit($method, $payment, $match, $order)
    {
        $db = Yii::app()->db;
        $transaction = $db->beginTransaction();
        $refill = null;
        try {
            $sql = 'SELECT id FROM pkg_user WHERE id = :id';
            if ($db->driverName === 'mysql') { $sql .= ' FOR UPDATE'; }
            $locked = $db->createCommand($sql)->queryScalar([':id' => $match[2]]);
            $user = User::model()->findByPk((int) $match[2]);
            if (!$locked || !$user || !$this->ownsMethod($method, $user)) {
                throw new Exception('Invalid NOWPayments beneficiary');
            }
            $where = 'id_method = :method AND order_hash = :order';
            $params = [':method' => (int) $method->id, ':order' => hash('sha256', $order)];
            $record = $db->createCommand()->select('*')->from('pkg_nowpayments_credit')->where($where, $params)->queryRow();
            $description = 'NOWPayments: ' . $order;
            if (!$record && Refill::model()->exists('id_user = :user AND description LIKE :description', [':user' => $user->id, ':description' => $description . '%'])) {
                // Historical credits used different rules. Never silently revalue an existing balance.
                $transaction->commit();
                $this->diagnostic('legacy_credit_preserved', ['user_id' => $user->id, 'order_sha256' => $params[':order']]);
                return;
            }
            if ($record && ((string) $record['payment_id'] !== (string) $payment['payment_id'] ||
                (int) $record['id_user'] !== (int) $user->id || $record['pay_currency'] !== strtolower($payment['pay_currency'] ?? ''))) {
                $transaction->commit();
                $this->diagnostic('payment_binding_requires_review', ['payment_id' => (string) $payment['payment_id'], 'order_sha256' => $params[':order']]);
                return;
            }
            $breakdown = $this->creditBreakdown($payment, $method, (float) $match[3], $record ?: null);
            $delta = round($breakdown['credit'] - ($record ? (float) $record['credited_amount'] : 0), 4);
            $this->diagnostic('credit_calculated', $breakdown + ['previous_credit' => $record ? (float) $record['credited_amount'] : 0, 'credit_delta' => $delta]);
            if (!$record || $delta != 0) {
                $refill = new Refill;
                $refill->id_user = $user->id;
                $refill->credit = $delta;
                $refill->payment = 1;
                $refill->description = $description . ';payment_id=' . $payment['payment_id'];
                $user->credit += $delta;
                if (!$refill->save() || !$user->save()) {
                    throw new Exception('Unable to persist NOWPayments credit');
                }
            }
            $values = ['payment_status' => $payment['payment_status'], 'actually_paid' => (string) $payment['actually_paid'],
                'provider_fee' => number_format($breakdown['provider_fee'], 12, '.', ''),
                'credited_amount' => number_format($breakdown['credit'], 4, '.', ''), 'updated_at' => date('Y-m-d H:i:s')];
            if ($record) {
                $db->createCommand()->update('pkg_nowpayments_credit', $values, $where, $params);
            } else {
                $db->createCommand()->insert('pkg_nowpayments_credit', $values + ['id_method' => (int) $method->id,
                    'order_hash' => $params[':order'], 'payment_id' => (string) $payment['payment_id'], 'id_user' => (int) $user->id,
                    'pay_currency' => strtolower($payment['pay_currency']), 'currency' => $breakdown['currency'],
                    'exchange_rate' => number_format($breakdown['exchange_rate'], 24, '.', ''),
                    'fee_percent' => number_format($breakdown['additional_fee_percent'], 2, '.', '')]);
            }
            $transaction->commit();
            $this->diagnostic($refill ? 'credit_committed' : 'duplicate_skipped', ['user_id' => $user->id,
                'invoice_amount' => (float) $match[3], 'gross_amount' => $breakdown['gross_amount'],
                'credit' => $delta, 'credited_total' => $breakdown['credit'], 'payment_status' => $payment['payment_status'],
                'refill_id' => $refill ? $refill->id : null, 'order_sha256' => $params[':order']]);
        } catch (Exception $e) {
            if ($transaction->active) { $transaction->rollback(); }
            Yii::log('NOWPayments credit failed: ' . $e->getMessage(), 'error');
            $this->invalid(500);
        }
        if ($refill) {
            try {
                $this->sendRefillMail($user, $refill, $payment, $breakdown, $order);
            } catch (Exception $e) { Yii::log('NOWPayments refill email failed', 'error'); }
            try {
                $this->sendPaymentNotification($method, $user, $refill, $payment, $breakdown, $order);
            } catch (Exception $e) { Yii::log('NOWPayments payment notification email failed', 'error'); }
            if ($refill->credit > 0) {
                try { ServicesProcess::checkIfServiceToPayAfterRefill($user->id); }
                catch (Exception $e) { Yii::log('NOWPayments service processing failed', 'error'); }
            }
        }
    }

    protected function sendRefillMail($user, $refill, $payment, $breakdown, $order)
    {
        $this->createRefillMail($user, $refill, $payment, $breakdown, $order)->send();
    }

    protected function sendPaymentNotification($method, $user, $refill, $payment, $breakdown, $order)
    {
        $email = trim((string) ($method->notification_email ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) { return; }
        $mail = $this->createRefillMail($user, $refill, $payment, $breakdown, $order);
        $mail->setToEmail($email);
        $mail->setToEmail2('');
        NowpaymentsReceipt::attach($mail, $user, $refill, $payment, $breakdown, $order);
        $mail->send();
    }

    protected function createRefillMail($user, $refill, $payment, $breakdown, $order)
    {
        $mail = new Mail(Mail::$TYPE_REFILL, $user->id);
        $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
        $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $refill->credit);
        $mail->replaceInEmail(Mail::$DESCRIPTION, $refill->description);
        return $mail;
    }

    protected function creditBreakdown($payment, $method, $invoiceAmount, $snapshot = null)
    {
        $percent = $snapshot ? $snapshot['fee_percent'] : $method->fee;
        if (!is_numeric($percent) || !is_finite((float) $percent) || $percent < 0 || $percent > 100) {
            $this->diagnostic('fee_invalid', ['method_id' => (int) $method->id]);
            $this->invalid(502);
        }
        $priceCurrency = strtolower($payment['price_currency']);
        $payCurrency = isset($payment['pay_currency']) ? strtolower($payment['pay_currency']) : '';
        $payAmount = isset($payment['pay_amount']) ? $payment['pay_amount'] : null;
        if ($payCurrency === '' || !is_numeric($payAmount) || !is_finite((float) $payAmount) || $payAmount <= 0) {
            $this->diagnostic('fee_exchange_quote_missing', $this->paymentDetails($payment));
            $this->invalid(502);
        }
        // Use this payment's quote, never assume that one USDT equals one USD.
        $rate = $snapshot ? (float) $snapshot['exchange_rate'] : $invoiceAmount / (float) $payAmount;
        $actuallyPaid = $payment['actually_paid'] ?? null;
        if (!is_numeric($actuallyPaid) || !is_finite((float) $actuallyPaid) || $actuallyPaid <= 0 || !is_finite($rate) || $rate <= 0) {
            $this->diagnostic('actual_payment_missing', $this->paymentDetails($payment));
            $this->invalid(502);
        }
        $gross = (float) $actuallyPaid * $rate;
        $providerFee = null;
        $feeSource = null;
        if (isset($payment['fee']) && is_array($payment['fee'])) {
            $fee = $payment['fee'];
            $feeCurrency = isset($fee['currency']) ? strtolower($fee['currency']) : '';
            $total = 0.0;
            $complete = true;
            foreach (['depositFee', 'withdrawalFee', 'serviceFee'] as $key) {
                if (!isset($fee[$key]) || !is_numeric($fee[$key]) || !is_finite((float) $fee[$key]) || $fee[$key] < 0) {
                    $complete = false;
                    break;
                }
                $total += (float) $fee[$key];
            }
            if ($complete && ($feeCurrency === $priceCurrency || $feeCurrency === $payCurrency)) {
                $providerFee = $total * ($feeCurrency === $priceCurrency ? 1 : $rate);
                $feeSource = 'provider_fee_fields';
            }
        }
        // A same-asset payout is authoritative for the actual amount received after provider costs.
        if (isset($payment['actually_paid'], $payment['outcome_amount'], $payment['outcome_currency']) &&
            strtolower($payment['outcome_currency']) === $payCurrency &&
            is_numeric($payment['actually_paid']) && is_finite((float) $payment['actually_paid']) && $payment['actually_paid'] > 0 &&
            is_numeric($payment['outcome_amount']) && is_finite((float) $payment['outcome_amount']) && $payment['outcome_amount'] >= 0 &&
            $payment['outcome_amount'] <= $payment['actually_paid']) {
            $providerFee = ((float) $payment['actually_paid'] - (float) $payment['outcome_amount']) * $rate;
            $feeSource = 'same_currency_payin_minus_payout';
        }
        if ($providerFee === null) {
            $this->diagnostic('provider_fee_unavailable', $this->paymentDetails($payment));
            $this->invalid(502);
        }
        $additionalFee = $gross * (float) $percent / 100;
        $credit = max(0, round($gross - $providerFee - $additionalFee, 4));
        if (!is_finite($credit) || $credit > $gross + 0.00005) {
            $this->diagnostic('net_credit_invalid', ['gross' => $gross, 'provider_fee' => $providerFee, 'additional_fee' => $additionalFee]);
            $this->invalid(502);
        }
        return ['invoice_amount' => $invoiceAmount, 'actually_paid' => (float) $actuallyPaid, 'exchange_rate' => $rate, 'gross_amount' => $gross, 'currency' => $priceCurrency, 'provider_fee' => $providerFee,
            'provider_fee_source' => $feeSource, 'additional_fee_percent' => (float) $percent,
            'additional_fee' => $additionalFee, 'credit' => $credit];
    }

    protected function paymentCurrency()
    {
        $currency = strtolower(trim($this->config['global']['base_currency']));
        // Billing may store a display symbol; NOWPayments requires a currency code.
        $symbols = ['r$' => 'brl', 'us$' => 'usd', '$' => 'usd', '€' => 'eur', '£' => 'gbp'];
        return isset($symbols[$currency]) ? $symbols[$currency] : $currency;
    }

    protected function ownsMethod($method, $user)
    {
        return (int) $method->id_user === (int) $user->id_user;
    }

    protected function callbackUrl($method, $user = null)
    {
        $params = ['id_method' => (int) $method->id];
        if ((int) $method->id_user !== 1) {
            $owner = User::model()->findByPk((int) $method->id_user);
            if (!$owner || (int) $owner->id !== (int) $method->id_user || trim((string) $owner->username) === '') {
                $this->diagnostic('callback_owner_invalid', ['owner_id' => (int) $method->id_user]);
                $this->invalid();
            }
            $params['agent'] = $owner->username;
        }
        if ($user !== null) {
            if (!$this->ownsMethod($method, $user)) {
                $this->invalid();
            }
            // Informational only. IPN credit always uses the beneficiary in the signed order.
            $params['username'] = (string) $user->username;
        }
        return $this->createAbsoluteUrl('nowpayments/ipn', $params);
    }

    protected function paymentMethod($id, $requireActive = true, $ownerId = 1)
    {
        if (!is_scalar($id) || ((string) $id !== '' && !preg_match('/^\d+$/D', (string) $id))) {
            $this->invalid();
        }
        $criteria = [
            'condition' => 't.payment_method = :method' . ($requireActive ? ' AND t.active = 1' : ''),
            'params' => [':method' => 'nowpayments'],
            'limit' => 2,
        ];
        if (isset($_GET['agent'])) {
            if (!is_string($_GET['agent']) || trim($_GET['agent']) === '') {
                $this->invalid();
            }
            $criteria['join'] = 'INNER JOIN pkg_user owner ON owner.id = t.id_user';
            $criteria['condition'] .= ' AND owner.username = :agent';
            $criteria['params'][':agent'] = trim($_GET['agent']);
        } else {
            $criteria['condition'] .= ' AND t.id_user = :owner_id';
            $criteria['params'][':owner_id'] = (int) $ownerId;
        }
        if ((int) $id > 0) {
            $criteria['condition'] .= ' AND t.id = :method_id';
            $criteria['params'][':method_id'] = (int) $id;
        }
        $methods = Methodpay::model()->findAll($criteria);
        $this->diagnostic('payment_method_type_lookup', [
            'matches' => count($methods),
            'require_active' => $requireActive,
            'requested_method_id' => (int) $id,
        ]);
        if (count($methods) !== 1) {
            $this->invalid();
        }
        $method = $methods[0];
        if (!$method || $method->payment_method !== 'nowpayments' ||
            ($requireActive && !$method->active)) {
            $this->invalid();
        }
        $this->diagnostic('payment_method_found', ['method_id' => (int) $method->id, 'owner_id' => (int) $method->id_user, 'active' => (bool) $method->active]);
        if (trim((string) $method->client_id) === '' || trim((string) $method->client_secret) === '') {
            $this->invalid();
        }
        $this->apiKey = trim($method->client_id);
        $this->ipnSecret = trim($method->client_secret);
        $this->diagnostic('credentials_loaded', [
            'api_key_length' => strlen($this->apiKey),
            'ipn_secret_length' => strlen($this->ipnSecret),
            'ipn_secret_trimmed' => $method->client_secret !== $this->ipnSecret,
        ]);
        return $method;
    }

    protected function api($method, $endpoint, $data = null)
    {
        $this->diagnostic('api_request', ['endpoint' => $endpoint, 'method' => $data === null ? 'GET' : 'POST']);
        $curl = curl_init('https://api.nowpayments.io/v1/' . $endpoint);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['x-api-key: ' . $this->apiKey, 'Content-Type: application/json'],
        ]);
        if ($data !== null) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($curl);
        $curlError = curl_error($curl);
        curl_close($curl);
        $result = is_string($raw) ? json_decode($raw, true) : null;
        $this->diagnostic('api_response', [
            'endpoint' => $endpoint,
            'http_status' => $status,
            'curl_errno' => $curlErrno,
            'curl_error' => $curlError,
            'response_bytes' => strlen((string) $raw),
            'json_error' => json_last_error_msg(),
            'provider_code' => is_array($result) && isset($result['code']) ? $result['code'] : null,
            'provider_message' => is_array($result) && isset($result['message']) ? $result['message'] : null,
        ]);
        if ($status < 200 || $status >= 300 || !is_array($result)) {
            Yii::log('NOWPayments API request failed (HTTP ' . $status . ')', 'error');
            $this->invalid(502);
        }
        return $result;
    }

    protected function readPayload()
    {
        return file_get_contents('php://input');
    }

    protected function sortPayload(&$payload)
    {
        ksort($payload);
        foreach ($payload as &$value) {
            if (is_array($value)) {
                $this->sortPayload($value);
            }
        }
    }

    /** Log only selected payment fields; never store full payloads or replayable signatures. */
    protected function paymentDetails($payment)
    {
        $details = [];
        foreach (['payment_id', 'invoice_id', 'payment_status', 'price_amount', 'price_currency',
            'pay_amount', 'pay_currency', 'actually_paid', 'actually_paid_at_fiat',
            'outcome_amount', 'outcome_currency'] as $key) {
            if (isset($payment[$key]) && is_scalar($payment[$key])) {
                $details[$key] = $payment[$key];
            }
        }
        if (isset($payment['fee']) && is_array($payment['fee'])) {
            foreach (['currency', 'depositFee', 'withdrawalFee', 'serviceFee'] as $key) {
                if (isset($payment['fee'][$key]) && is_scalar($payment['fee'][$key])) {
                    $details['fee'][$key] = $payment['fee'][$key];
                }
            }
        }
        if (isset($payment['order_id']) && is_string($payment['order_id'])) {
            $details['order_sha256'] = hash('sha256', $payment['order_id']);
        }
        return $details;
    }

    protected function wireNumbers($rawBody)
    {
        $numbers = [];
        foreach (['payment_id', 'invoice_id', 'price_amount', 'pay_amount', 'actually_paid',
            'actually_paid_at_fiat', 'outcome_amount'] as $key) {
            if (preg_match('/"' . $key . '"\\s*:\\s*(-?\\d+(?:\\.\\d+)?(?:[eE][+-]?\\d+)?)(?=\\s*[,}])/', $rawBody, $match)) {
                $numbers[$key] = $match[1];
            }
        }
        return $numbers;
    }

    protected function diagnostic($event, $details = [])
    {
        if ($this->diagnosticId === null) {
            $this->diagnosticId = bin2hex(random_bytes(8));
        }
        $json = json_encode(['request_id' => $this->diagnosticId, 'event' => $event,
            'details' => $details], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        // Provider error messages are external data and may echo request credentials.
        foreach ([$this->apiKey, $this->ipnSecret] as $secret) {
            if (is_string($secret) && $secret !== '') {
                $json = str_replace([$secret, substr(json_encode($secret), 1, -1)], '[redacted]', $json);
            }
        }
        Yii::log('NOWPayments ' . substr($json, 0, 6000), 'error', 'application.nowpayments');
    }

    protected function invalid($status = 400)
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $this->diagnostic('request_rejected', [
            'http_status' => $status,
            'source_line' => isset($caller[0]['line']) ? $caller[0]['line'] : null,
            'source_method' => isset($caller[1]['function']) ? $caller[1]['function'] : null,
        ]);
        throw new CHttpException($status, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
    }

    protected function ack()
    {
        $this->diagnostic('ipn_acknowledged');
        header('Content-Type: application/json');
        echo '{"status":"ok"}';
        Yii::app()->end();
    }
}
