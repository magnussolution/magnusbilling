<?php

/** PayPal Payments Standard: method/owner-bound checkout and verified IPN. */
class PaypalController extends Controller
{
    public function actionIndex()
    {
        if (!Yii::app()->request->isPostRequest) {
            http_response_code(200);
            return;
        }
        try {
            if (!$this->verifyPaypalIpn()) {
                $this->paypalLog('verification_failed');
                http_response_code(200);
                return;
            }
        } catch (Exception $e) {
            $this->paypalLog('verification_unavailable');
            throw new CHttpException(503, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        if (!isset($_POST['payment_status']) || $_POST['payment_status'] !== 'Completed') {
            $this->paypalLog('not_completed');
            http_response_code(200);
            return;
        }
        $method = $this->paypalMethod();
        if (!$method || !$this->isConfiguredPaypalReceiver($_POST, $method->username)) {
            $this->paypalLog('merchant_rejected');
            http_response_code(200);
            return;
        }
        $gross = isset($_POST['mc_gross']) ? $_POST['mc_gross'] : null;
        $currency = isset($_POST['mc_currency']) ? $_POST['mc_currency'] : null;
        $txn = isset($_POST['txn_id']) ? $_POST['txn_id'] : null;
        $reference = isset($_POST['item_number']) ? $_POST['item_number'] : null;
        if (!is_string($gross) || !preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $gross) || (float) $gross <= 0 ||
            !is_string($currency) || $currency !== PaypalPayment::currency($this->config['global']['base_currency']) ||
            !is_string($txn) || !preg_match('/^[A-Za-z0-9-]{1,64}$/D', $txn) || !is_string($reference)) {
            $this->paypalLog('payment_fields_rejected');
            http_response_code(200);
            return;
        }
        $gross = number_format((float) $gross, 2, '.', '');
        if (isset($_POST['custom']) && $_POST['custom'] !== '') {
            $identification = PaypalPayment::verifiedContext($_POST['custom'], $method, $reference, $gross, $currency);
        } else {
            // Preserve outstanding legacy buttons, while enforcing receiver, currency and owner.
            $identification = preg_match('/^\d{14}-(.+)-([1-9]\d*)$/D', $reference, $legacy)
                ? ['id_user' => (int) $legacy[2], 'username' => $legacy[1]] : false;
        }
        $user = $identification ? User::model()->findByPk((int) $identification['id_user']) : null;
        if (!$user || (int) $user->id_user !== (int) $method->id_user ||
            (isset($identification['username']) && $identification['username'] !== $user->username)) {
            $this->paypalLog('beneficiary_or_context_rejected');
            http_response_code(200);
            return;
        }
        $amount = (float) $gross;
        // Keep the historical PayPal flag: fee=1 deducts mc_fee, not an extra percentage.
        if ($method->fee == 1) {
            $fee = isset($_POST['mc_fee']) ? $_POST['mc_fee'] : null;
            if (!is_string($fee) || !preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $fee) || (float) $fee >= $amount) {
                $this->paypalLog('fee_rejected');
                http_response_code(200);
                return;
            }
            $amount = round($amount - (float) $fee, 4);
        }
        $this->creditPaypalPayment($method, $user, $amount, $txn);
        http_response_code(200);
    }

    protected function verifyPaypalIpn()
    {
        $ipn = new PaypalIPN();
        return $ipn->verifyIPN();
    }

    protected function paypalMethod()
    {
        $criteria = ['condition' => 'LOWER(t.payment_method) = :type',
            'params' => [':type' => 'paypal'], 'limit' => 2];
        if (isset($_GET['agent'])) {
            if (!is_string($_GET['agent']) || trim($_GET['agent']) === '') {
                return null;
            }
            $criteria['join'] = 'INNER JOIN pkg_user owner ON owner.id = t.id_user';
            $criteria['condition'] .= ' AND owner.username = :agent';
            $criteria['params'][':agent'] = trim($_GET['agent']);
        } else {
            $criteria['condition'] .= ' AND t.id_user = :owner';
            $criteria['params'][':owner'] = 1;
        }
        if (isset($_GET['id_method'])) {
            if (!is_string($_GET['id_method']) || !preg_match('/^[1-9]\d*$/D', $_GET['id_method'])) {
                return null;
            }
            $criteria['condition'] .= ' AND t.id = :id';
            $criteria['params'][':id'] = (int) $_GET['id_method'];
        }
        $methods = Methodpay::model()->findAll($criteria);
        return count($methods) === 1 ? $methods[0] : null;
    }

    protected function creditPaypalPayment($method, $user, $amount, $txn)
    {
        $transaction = Yii::app()->db->beginTransaction();
        try {
            $sql = 'SELECT id FROM pkg_user WHERE id = :id';
            if (Yii::app()->db->driverName === 'mysql') {
                $sql .= ' FOR UPDATE';
            }
            Yii::app()->db->createCommand($sql)->queryScalar([':id' => (int) $user->id]);
            $user = User::model()->findByPk((int) $user->id);
            if (!$user || (int) $user->id_user !== (int) $method->id_user) {
                throw new Exception('PayPal beneficiary owner changed');
            }
            if (Refill::model()->countRefill($txn, $user->id) > 0) {
                $transaction->commit();
                $this->paypalLog('duplicate_skipped', ['txn_id' => $txn]);
                return;
            }
            if ($this->config['global']['paypal_new_user'] == 0 &&
                Refill::model()->count('id_user = :id', [':id' => $user->id]) == 0) {
                $transaction->commit();
                $this->notifyBlockedPaypalUser($user, $amount, $txn);
                $this->paypalLog('first_payment_requires_review', ['user_id' => $user->id, 'txn_id' => $txn]);
                return;
            }
            $description = 'Paypal, Nro. de transaccion ' . $txn;
            $refill = new Refill;
            $refill->id_user = $user->id;
            $refill->credit = $amount;
            $refill->payment = 1;
            $refill->description = $description;
            $user->credit += $amount;
            if (!$refill->save() || !$user->save()) {
                throw new Exception('PayPal credit persistence failed');
            }
            $transaction->commit();
            $this->paypalLog('credit_committed', ['method_id' => $method->id, 'owner_id' => $method->id_user,
                'user_id' => $user->id, 'credit' => $amount, 'txn_id' => $txn, 'refill_id' => $refill->id]);
        } catch (Exception $e) {
            if ($transaction->active) {
                $transaction->rollback();
            }
            $this->paypalLog('credit_failed', ['txn_id' => $txn]);
            throw new CHttpException(500, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        try {
            $this->sendPaypalRefillMail($user, $refill, $description);
        } catch (Exception $e) {
            $this->paypalLog('refill_email_failed', ['txn_id' => $txn]);
        }
        try {
            ServicesProcess::checkIfServiceToPayAfterRefill($user->id);
        } catch (Exception $e) {
            $this->paypalLog('services_processing_failed', ['txn_id' => $txn]);
        }
    }

    protected function sendPaypalRefillMail($user, $refill, $description)
    {
        $mail = new Mail(Mail::$TYPE_REFILL, $user->id);
        $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
        $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $refill->credit);
        $mail->replaceInEmail(Mail::$DESCRIPTION, $description);
        $mail->send();
    }

    protected function notifyBlockedPaypalUser($user, $amount, $txn)
    {
        $subject = 'RECURRING SERVICES : PAYPAL';
        $content = "SERVICE NAME = PAYPAL\n\nCARDID = " . $user->id;
        $content .= "\nTotal transation = " . $amount;
        $content .= "\nERROR,  PAYMENT STARTD BUT NO COMPLETE, FISRT PAYMENT FOR USER " . $user->username . ",   TRANSACTION ID " . $txn;
        $mail = new Mail(null, $user->id, null, $content, $subject);
        $mail->send($this->config['global']['admin_email']);
    }

    protected function paypalLog($event, $details = [])
    {
        Yii::log('EPAYMENT PAYPAL ' . json_encode(['event' => $event, 'details' => $details]), 'error', 'application.paypal');
    }

    protected function isConfiguredPaypalReceiver($ipn, $configuredReceiver)
    {
        $configuredReceiver = strtolower(trim((string) $configuredReceiver));
        if ($configuredReceiver === '' || !is_array($ipn)) {
            return false;
        }
        foreach (['receiver_email', 'business'] as $field) {
            if (isset($ipn[$field]) && is_string($ipn[$field]) &&
                hash_equals($configuredReceiver, strtolower(trim($ipn[$field])))) {
                return true;
            }
        }
        return false;
    }
}

class PaypalIPN
{
    /** @var bool Indicates if the sandbox endpoint is used. */
    private $use_sandbox = false;
    /** @var bool Indicates if the local certificates are used. */
    private $use_local_certs = true;

    /** Production Postback URL */
    const VERIFY_URI = 'https://ipnpb.paypal.com/cgi-bin/webscr';
    /** Sandbox Postback URL */
    const SANDBOX_VERIFY_URI = 'https://ipnpb.sandbox.paypal.com/cgi-bin/webscr';

    /** Response from PayPal indicating validation was successful */
    const VALID = 'VERIFIED';
    /** Response from PayPal indicating validation failed */
    const INVALID = 'INVALID';

    /**
     * Sets the IPN verification to sandbox mode (for use when testing,
     * should not be enabled in production).
     * @return void
     */
    public function useSandbox()
    {
        $this->use_sandbox = true;
    }

    /**
     * Sets curl to use php curl's built in certs (may be required in some
     * environments).
     * @return void
     */
    public function usePHPCerts()
    {
        $this->use_local_certs = false;
    }

    /**
     * Determine endpoint to post the verification data to.
     *
     * @return string
     */
    public function getPaypalUri()
    {
        if ($this->use_sandbox) {
            return self::SANDBOX_VERIFY_URI;
        } else {
            return self::VERIFY_URI;
        }
    }

    /**
     * Verification Function
     * Sends the incoming post data back to PayPal using the cURL library.
     *
     * @return bool
     * @throws Exception
     */
    public function verifyIPN()
    {
        if (!count($_POST)) {
            Yii::log('EPAYMENT PAYPAL: Missing POST Data', 'error');
            throw new Exception("Missing POST Data");
        }

        $raw_post_data  = file_get_contents('php://input');
        $raw_post_array = explode('&', $raw_post_data);
        $myPost         = array();
        foreach ($raw_post_array as $keyval) {
            $keyval = explode('=', $keyval, 2);
            if (count($keyval) == 2) {
                // Since we do not want the plus in the datetime string to be encoded to a space, we manually encode it.
                if ($keyval[0] === 'payment_date') {
                    if (substr_count($keyval[1], '+') === 1) {
                        $keyval[1] = str_replace('+', '%2B', $keyval[1]);
                    }
                }
                $myPost[$keyval[0]] = urldecode($keyval[1]);
            }
        }

        // Build the body of the verification post request, adding the _notify-validate command.
        $req                     = 'cmd=_notify-validate';
        $get_magic_quotes_exists = false;
        if (function_exists('get_magic_quotes_gpc')) {
            $get_magic_quotes_exists = true;
        }
        foreach ($myPost as $key => $value) {
            if ($get_magic_quotes_exists == true && get_magic_quotes_gpc() == 1) {
                $value = urlencode(stripslashes($value));
            } else {
                $value = urlencode($value);
            }
            $req .= "&$key=$value";
        }

        // Post the data back to PayPal, using curl. Throw exceptions if errors occur.
        $ch = curl_init($this->getPaypalUri());
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $req);
        curl_setopt($ch, CURLOPT_SSLVERSION, 6);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        // This is often required if the server is missing a global cert bundle, or is using an outdated one.
        if ($this->use_local_certs) {
            curl_setopt($ch, CURLOPT_CAINFO, __DIR__ . "/cert/cacert.pem");
        }
        curl_setopt($ch, CURLOPT_FORBID_REUSE, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'User-Agent: PHP-IPN-Verification-Script',
            'Connection: Close',
        ));
        $res = curl_exec($ch);

        Yii::log(print_r($res, true), 'error');
        if (!($res)) {
            $errno  = curl_errno($ch);
            $errstr = curl_error($ch);
            curl_close($ch);
            Yii::log("cURL error: [$errno] $errstr", 'error');
            throw new Exception("cURL error: [$errno] $errstr");
        }

        $info      = curl_getinfo($ch);
        $http_code = $info['http_code'];
        if ($http_code != 200) {
            Yii::log("PayPal responded with http code $http_code", 'error');
            throw new Exception("PayPal responded with http code $http_code");
        }

        curl_close($ch);

        // Check if PayPal verifies the IPN data, and if so, return true.
        if ($res == self::VALID) {
            return true;
        } else {
            return false;
        }
    }
}
