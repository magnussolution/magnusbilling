<?php

/**
 * NOWPayments hosted checkout (Custom payment method).
 *
 * pkg_method_pay.username = API_KEY|IPN_SECRET;
 * url = https://HOST/mbilling/index.php/nowpayments?id_method=ID
 * BuyCreditController appends amount and id_method to the configured URL.
 * Use a query string in that URL, e.g. /nowpayments/index?checkout=1.
 * The amount form is only a fallback for direct access without an amount.
 *
 * IMPORTANT: external POST callbacks need an existing CSRF exception for
 * "nowpayments" in protected/config/noCsrfValidation.php (the existing
 * HttpRequest configuration hook). This controller cannot bypass CSRF:
 * Yii validates it before loading controllers. Without that configuration,
 * callbacks are blocked and automatic credit cannot work.
 * Callback: https://HOST/mbilling/index.php/nowpayments/ipn?id_method=ID
 * Configure the same callback in the NOWPayments dashboard.
 *
 * Uses base_currency, credits the requested amount without deducting fees,
 * and only accepts finished payments. Keep credentials for pending invoices.
 * Requires InnoDB, PHP cURL and a public HTTPS installation. Do not edit the
 * NOWPayments refill descriptions: they are used to prevent duplicate credit.
 */
class NowpaymentsController extends Controller
{
    public $addAuthorizedNoSession = 'nowpayments';

    protected $apiKey;
    protected $ipnSecret;

    public function actionIndex()
    {
        $method = $this->paymentMethod(isset($_GET['id_method']) ? $_GET['id_method'] : 0);
        $user = User::model()->findByPk((int) Yii::app()->session['id_user']);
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
            'order_id' => $order,
            'ipn_callback_url' => $this->createAbsoluteUrl('nowpayments/ipn', ['id_method' => $method->id]),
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
        if (Yii::app()->request->requestType !== 'POST') {
            $this->invalid(405);
        }
        $method = $this->paymentMethod(isset($_GET['id_method']) ? $_GET['id_method'] : 0, false);
        $body = json_decode($this->readPayload(), true);
        $signature = isset($_SERVER['HTTP_X_NOWPAYMENTS_SIG']) ? $_SERVER['HTTP_X_NOWPAYMENTS_SIG'] : '';
        if (!is_array($body) || !preg_match('/^[a-f0-9]{128}$/iD', $signature)) {
            $this->invalid();
        }
        $this->sortPayload($body);
        $expected = hash_hmac('sha512', json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->ipnSecret);
        if (!hash_equals($expected, strtolower($signature))) {
            $this->invalid(403);
        }
        if (!isset($body['payment_status']) || $body['payment_status'] !== 'finished') {
            $this->ack();
        }
        if (!isset($body['payment_id']) || !preg_match('/^\d+$/D', (string) $body['payment_id'])) {
            $this->invalid();
        }
        $payment = $this->api($method, 'payment/' . $body['payment_id']);
        $order = isset($payment['order_id']) ? $payment['order_id'] : '';
        if (!is_string($order) || !preg_match('/^mb8-(\d+)-(\d+)-(\d+\.\d{2,4})-([a-z]{3})-([a-f0-9]{24})-([a-f0-9]{64})$/D', $order, $match)) {
            $this->invalid();
        }
        $unsigned = substr($order, 0, strrpos($order, '-'));
        if (!hash_equals(hash_hmac('sha256', $unsigned, $this->ipnSecret), $match[6]) ||
            (int) $match[1] !== (int) $method->id ||
            !isset($payment['payment_status'], $payment['payment_id'], $payment['price_currency'], $payment['price_amount']) ||
            (string) $payment['payment_id'] !== (string) $body['payment_id'] ||
            $payment['payment_status'] !== 'finished' ||
            strtolower($payment['price_currency']) !== $match[4] ||
            $this->paymentCurrency() !== $match[4] ||
            !is_numeric($payment['price_amount']) || abs((float) $payment['price_amount'] - (float) $match[3]) > 0.000001 ||
            (float) $match[3] <= 0) {
            $this->invalid();
        }
        $db = Yii::app()->db;
        $transaction = $db->beginTransaction();
        try {
            // Serialize callbacks for this beneficiary, including multiple payments on one invoice.
            $locked = $db->createCommand('SELECT id FROM pkg_user WHERE id = :id FOR UPDATE')->queryScalar([':id' => $match[2]]);
            $user = User::model()->findByPk((int) $match[2]);
            if (!$locked || !$user || !$this->ownsMethod($method, $user)) {
                throw new Exception('Invalid NOWPayments beneficiary');
            }
            $description = 'NOWPayments: ' . $order;
            if (!Refill::model()->exists('id_user = :user AND description LIKE :description', [':user' => $user->id, ':description' => $description . '%'])) {
                $refill = new Refill;
                $refill->id_user = $user->id;
                $refill->credit = (float) $match[3];
                $refill->payment = 1;
                $refill->description = $description;
                $user->credit += $refill->credit;
                if (!$refill->save() || !$user->save()) {
                    throw new Exception('Unable to persist NOWPayments credit');
                }
                $credited = true;
            }
            $transaction->commit();
        } catch (Exception $e) {
            if ($transaction->active) {
                $transaction->rollback();
            }
            Yii::log('NOWPayments credit failed: ' . $e->getMessage(), 'error');
            $this->invalid(500);
        }
        if (isset($credited)) {
            // The payment is already committed; ancillary failures must not credit it again.
            try {
                $mail = new Mail(Mail::$TYPE_REFILL, $user->id);
                $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
                $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $refill->credit);
                $mail->replaceInEmail(Mail::$DESCRIPTION, $description);
                $mail->send();
                ServicesProcess::checkIfServiceToPayAfterRefill($user->id);
            } catch (Exception $e) {
                Yii::log('NOWPayments post-credit processing failed', 'error');
            }
        }
        $this->ack();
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

    protected function paymentMethod($id, $requireActive = true)
    {
        $method = is_scalar($id) ? Methodpay::model()->findByPk((int) $id) : null;
        if (!$method || $method->payment_method !== 'Custom' ||
            ($requireActive && !$method->active)) {
            $this->invalid();
        }
        $credentials = explode('|', (string) $method->username);
        if (count($credentials) !== 2 || trim($credentials[0]) === '' || trim($credentials[1]) === '') {
            $this->invalid();
        }
        $this->apiKey = trim($credentials[0]);
        $this->ipnSecret = trim($credentials[1]);
        return $method;
    }

    protected function api($method, $endpoint, $data = null)
    {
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
        curl_close($curl);
        $result = is_string($raw) ? json_decode($raw, true) : null;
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

    protected function invalid($status = 400)
    {
        throw new CHttpException($status, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
    }

    protected function ack()
    {
        header('Content-Type: application/json');
        echo '{"status":"ok"}';
        Yii::app()->end();
    }
}
