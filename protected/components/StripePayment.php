<?php

/** Stripe Checkout account selection and idempotent credit shared by return and webhook. */
class StripePayment
{
    public function method($id, $agent = null, $ownerId = 1, $active = false)
    {
        if (!is_scalar($id) || !preg_match('/^\d*$/D', (string) $id)) {
            $this->invalid();
        }
        $criteria = ['condition' => 'LOWER(t.payment_method) = :type' . ($active ? ' AND t.active = 1' : ''),
            'params' => [':type' => 'stripe'], 'limit' => 2];
        if ($agent !== null) {
            if (!is_string($agent) || trim($agent) === '') {
                $this->invalid();
            }
            $criteria['join'] = 'INNER JOIN pkg_user owner ON owner.id = t.id_user';
            $criteria['condition'] .= ' AND owner.username = :agent';
            $criteria['params'][':agent'] = trim($agent);
        } else {
            $criteria['condition'] .= ' AND t.id_user = :owner';
            $criteria['params'][':owner'] = (int) $ownerId;
        }
        if ((int) $id > 0) {
            $criteria['condition'] .= ' AND t.id = :id';
            $criteria['params'][':id'] = (int) $id;
        }
        $methods = Methodpay::model()->findAll($criteria);
        if (count($methods) !== 1 || trim((string) $methods[0]->client_secret) === '') {
            $this->invalid();
        }
        return $methods[0];
    }

    public static function currency($currency)
    {
        $currency = strtolower(trim((string) $currency));
        $map = ['u$s'=>'usd', 'u$'=>'usd', 'us$'=>'usd', '$'=>'usd', 'r$'=>'brl', '€'=>'eur', 'aud$'=>'aud', '£'=>'gbp'];
        return isset($map[$currency]) ? $map[$currency] : $currency;
    }

    public static function factor($currency)
    {
        return in_array($currency, ['bif','clp','djf','gnf','jpy','kmf','krw','mga','pyg','rwf','vnd','vuv','xaf','xof','xpf'], true) ? 1 : 100;
    }

    public function callbackParams($method)
    {
        $params = ['id_method' => (int) $method->id];
        if ((int) $method->id_user !== 1) {
            $owner = User::model()->findByPk((int) $method->id_user);
            if (!$owner || trim((string) $owner->username) === '') {
                $this->invalid();
            }
            $params['agent'] = $owner->username;
        }
        return $params;
    }

    public function checkout($method, $user, $amount, $currency)
    {
        $currency = self::currency($currency);
        if (!$method->active || (int) $method->id_user !== (int) $user->id_user ||
            !is_scalar($amount) || !preg_match('/^\d{1,9}(?:\.\d{1,4})?$/D', (string) $amount) ||
            !preg_match('/^[a-z]{3}$/D', $currency)) {
            $this->invalid();
        }
        $factor = self::factor($currency);
        $minor = (int) round((float) $amount * $factor);
        $gross = $minor / $factor;
        if ($minor <= 0 || $minor > 99999999 ||
            ($factor === 1 && abs((float) $amount - $gross) > 0.000001) ||
            (in_array($currency, ['isk','ugx'], true) && $minor % 100 !== 0)) {
            $this->invalid();
        }
        $min = (float) $method->min;
        $plan = Plan::model()->findByPk((int) $user->id_plan);
        if ($plan) {
            $parts = explode(' ', $plan->name);
            if (is_numeric(end($parts))) { $min = (float) end($parts); }
        }
        if (($min > 0 && $gross < $min) || ($method->max > 0 && $gross > $method->max)) {
            $this->invalid();
        }
        $params = $this->callbackParams($method);
        $metadata = ['user_id'=>(string)$user->id, 'method_id'=>(string)$method->id,
            'owner_id'=>(string)$method->id_user, 'amount_minor'=>(string)$minor, 'currency'=>$currency];
        $request = ['mode'=>'payment', 'line_items'=>[['price_data'=>['currency'=>$currency,
            'product_data'=>['name'=>'user,' . $user->username], 'unit_amount'=>$minor], 'quantity'=>1]],
            'client_reference_id'=>'user,' . $user->id, 'metadata'=>$metadata,
            'payment_intent_data'=>['metadata'=>$metadata],
            'success_url'=>Yii::app()->createAbsoluteUrl('buyCredit/stripSuccess', $params) . '&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url'=>Yii::app()->createAbsoluteUrl('buyCredit/stripError', $params)];
        if (filter_var($user->email, FILTER_VALIDATE_EMAIL)) { $request['customer_email'] = $user->email; }
        return $this->createSession($method, $request);
    }

    public static function sdk()
    {
        require_once dirname(__DIR__, 2) . '/lib/stripe/vendor/autoload.php';
    }

    protected function client($method)
    {
        self::sdk();
        return new \Stripe\StripeClient(['api_key'=>trim($method->client_secret), 'max_network_retries'=>1]);
    }

    protected function createSession($method, $params) { return $this->client($method)->checkout->sessions->create($params); }

    public function retrieve($method, $id)
    {
        if (!is_string($id) || !preg_match('/^cs_[A-Za-z0-9_]{1,240}$/D', $id)) { $this->invalid(); }
        return $this->client($method)->checkout->sessions->retrieve($id, []);
    }

    public function webhook($method, $raw, $signature)
    {
        self::sdk();
        if (trim((string) $method->stripe_webhook_secret) === '') {
            $this->log('webhook_secret_missing', ['method_id'=>$method->id]);
            $this->invalid(503);
        }
        try {
            $event = \Stripe\Webhook::constructEvent($raw, $signature, trim($method->stripe_webhook_secret));
        } catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
            $this->log('webhook_rejected', ['method_id'=>$method->id]);
            $this->invalid(400);
        }
        if (!in_array($event->type, ['checkout.session.completed','checkout.session.async_payment_succeeded'], true)) {
            return false;
        }
        $this->log('webhook_verified', ['method_id'=>$method->id, 'event_id'=>$event->id]);
        $session = $this->retrieve($method, $event->data->object->id);
        return $this->credit($method, $session);
    }

    public function credit($method, $session, $expectedUserId = null)
    {
        if (($session->payment_status ?? null) !== 'paid') { return false; }
        $metadata = $session->metadata;
        $userId = isset($metadata->user_id) ? (string) $metadata->user_id : '';
        $total = $session->amount_total;
        $currency = self::currency(LoadConfig::getConfig()['global']['base_currency']);
        if (($session->mode ?? null) !== 'payment' || !preg_match('/^[1-9]\d*$/D', $userId) ||
            ($expectedUserId !== null && (int) $expectedUserId !== (int) $userId) ||
            !is_int($total) || $total <= 0 || $session->currency !== $currency ||
            !is_string($session->id) || !preg_match('/^cs_[A-Za-z0-9_]{1,240}$/D', $session->id)) {
            $this->invalid();
        }
        $newMetadata = isset($metadata->method_id) || isset($metadata->owner_id) || isset($metadata->amount_minor) || isset($metadata->currency);
        if (!$newMetadata && $expectedUserId === null) { $this->invalid(); }
        if ($newMetadata && (!isset($metadata->method_id, $metadata->owner_id, $metadata->amount_minor, $metadata->currency) || (string)$metadata->method_id !== (string)$method->id ||
            (string)$metadata->owner_id !== (string)$method->id_user || (string)$metadata->amount_minor !== (string)$total ||
            (string)$metadata->currency !== $currency || $session->client_reference_id !== 'user,' . $userId)) {
            $this->invalid();
        }
        $transaction = Yii::app()->db->beginTransaction();
        try {
            $sql = 'SELECT id FROM pkg_user WHERE id = :id';
            if (Yii::app()->db->driverName === 'mysql') { $sql .= ' FOR UPDATE'; }
            Yii::app()->db->createCommand($sql)->queryScalar([':id'=>(int)$userId]);
            $user = User::model()->findByPk((int)$userId);
            if (!$user || (int)$user->id_user !== (int)$method->id_user) { $this->invalid(); }
            if (Refill::model()->countRefill($session->id, $user->id) > 0) {
                $transaction->commit();
                $this->log('duplicate_skipped', ['session_id'=>$session->id]);
                return true;
            }
            $refill = new Refill;
            $refill->id_user = $user->id;
            $refill->credit = $total / self::factor($currency);
            $refill->payment = 1;
            $refill->description = 'Stripe, transaccion ' . $session->id;
            $user->credit += $refill->credit;
            if (!$refill->save() || !$user->save()) { throw new Exception('Stripe persistence failed'); }
            $transaction->commit();
        } catch (Exception $e) {
            if ($transaction->active) { $transaction->rollback(); }
            $this->log('credit_failed', ['session_id'=>$session->id]);
            throw $e;
        }
        $this->log('credit_committed', ['method_id'=>$method->id, 'owner_id'=>$method->id_user,
            'user_id'=>$user->id, 'session_id'=>$session->id, 'credit'=>$refill->credit, 'refill_id'=>$refill->id]);
        try { $this->sendMail($user, $refill); } catch (Exception $e) { $this->log('refill_email_failed'); }
        try { ServicesProcess::checkIfServiceToPayAfterRefill($user->id); } catch (Exception $e) { $this->log('services_processing_failed'); }
        return true;
    }

    protected function sendMail($user, $refill)
    {
        $mail = new Mail(Mail::$TYPE_REFILL, $user->id);
        $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
        $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $refill->credit);
        $mail->replaceInEmail(Mail::$DESCRIPTION, $refill->description);
        $mail->send();
    }

    public function log($event, $details = [])
    {
        Yii::log('STRIPE ' . json_encode(['event'=>$event, 'details'=>$details]), 'error', 'application.stripe');
    }

    protected function invalid($status = 400)
    {
        throw new CHttpException($status, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
    }
}
