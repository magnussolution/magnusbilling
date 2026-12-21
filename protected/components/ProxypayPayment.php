<?php

// Only expose codes assembled locally. Provider response bodies may contain private data.
class ProxypayCheckoutException extends RuntimeException
{
}

/** Fixed-amount Multicaixa references. All stored timestamps are UTC. */
class ProxypayPayment
{
    private function check($valid, $status = 400)
    {
        if (!$valid) {
            throw new CHttpException($status, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
    }

    private function cents($value)
    {
        $this->check(is_scalar($value) && !is_bool($value) &&
            preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2})0*)?$/D', (string) $value, $parts));
        return 100 * (int) $parts[1] + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function money($cents)
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function validateMethod($method)
    {
        $this->check($method && $method->payment_method === 'proxypay' &&
            preg_match('/^[!-~]{1,500}$/D', (string) $method->proxypay_key) &&
            preg_match('/^[0-9]{1,5}$/D', (string) $method->proxypay_entity) &&
            (int) $method->proxypay_entity > 0 &&
            in_array((string) $method->proxypay_sandbox, ['0', '1'], true));
    }

    public function quote($method, $user, $amount, $currency)
    {
        $this->validateMethod($method);
        $this->check($user && (int) $method->active === 1 && (int) $method->id_user === (int) $user->id_user &&
            $method->proxypay_hours >= 1 && $method->proxypay_hours <= 8760);
        if (!in_array(strtoupper(trim($currency)), ['AOA', 'KZ'], true)) {
            throw new CHttpException(400, Yii::t('zii', 'ProxyPay requires AOA as the system currency.'));
        }
        $gross = $this->cents($amount);
        $rate = $this->cents($method->fee);
        $this->check($gross > 0 && $gross >= 100 * $method->min &&
            (!$method->max || $gross <= 100 * $method->max) && $rate < 10000);
        $net = intdiv($gross * (10000 - $rate) + 5000, 10000);
        $this->check($net > 0);
        return [
            'id_method' => (int) $method->id, 'id_user' => (int) $user->id,
            'owner_id' => (int) $method->id_user, 'sandbox' => (int) $method->proxypay_sandbox,
            'entity_id' => (int) $method->proxypay_entity,
            'amount' => $this->money($gross), 'credit' => $this->money($net),
        ];
    }

    protected function checkResponse($verb, $expected, $status, $errno, $body)
    {
        if ($errno || $body === false) {
            throw new ProxypayCheckoutException($verb . '-CURL-' . (int) $errno);
        }
        if ($status === $expected) {
            return $body;
        }

        $code = $verb . '-HTTP-' . (int) $status;
        if ($status === 400) {
            $errors = json_decode($body, true);
            $field = $errors[0]['param'] ?? $errors['errors'][0]['param'] ?? $errors['param'] ?? null;
            if (in_array($field, ['id', 'amount', 'end_datetime', 'custom_fields', 'callback_url'], true)) {
                $code .= '-' . strtoupper($field);
            }
        }
        throw new ProxypayCheckoutException($code, $status);
    }

    protected function request($method, $verb, $path, $expected, $payload = null)
    {
        $host = $method->proxypay_sandbox ? 'https://api.sandbox.proxypay.co.ao' : 'https://api.proxypay.co.ao';
        $curl = curl_init($host . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $verb,
            CURLOPT_POSTFIELDS => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Authorization: Token ' . $method->proxypay_key,
                'Accept: application/vnd.proxypay.v2+json',
                'Content-Type: application/json',
            ],
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $errno = curl_errno($curl);
        curl_close($curl);
        return $this->checkResponse($verb, $expected, $status, $errno, $body);
    }

    public function create($method, $user, $amount, $currency, $callback)
    {
        $order = $this->quote($method, $user, $amount, $currency);
        $this->check(parse_url($callback, PHP_URL_SCHEME) === 'https');
        $id = json_decode($this->request($method, 'POST', '/reference_ids', 200), true);
        // The v2 example returns a bare integer, the response schema also lists id.
        $id = is_array($id) ? ($id['id'] ?? null) : $id;
        if (!is_int($id) || $id <= 0 || $id > 999999999) {
            throw new ProxypayCheckoutException('POST-INVALID-ID');
        }
        $expires = time() + 3600 * (int) $method->proxypay_hours;
        $order += [
            'order_id' => bin2hex(random_bytes(16)), 'reference_id' => $id,
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', $expires),
        ];
        // Persist before PUT so a fast callback or a lost HTTP response cannot lose a payment.
        Yii::app()->db->createCommand()->insert('pkg_proxypay_payment', $order);
        $this->request($method, 'PUT', '/references/' . $id, 204, [
            'amount' => $order['amount'], 'end_datetime' => gmdate('c', $expires),
            'custom_fields' => ['order_id' => $order['order_id'], 'callback_url' => $callback],
        ]);
        return $order;
    }

    public function webhook($method, $body, $signature)
    {
        $this->validateMethod($method);
        $this->check(hash_equals(hash_hmac('sha256', $body, $method->proxypay_key), $signature), 403);
        $event = json_decode($body, true);
        $token = $event['custom_fields']['order_id'] ?? null;
        $this->check(is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token) &&
            is_int($event['id'] ?? null) && $event['id'] > 0 &&
            is_int($event['reference_id'] ?? null) && is_int($event['entity_id'] ?? null) &&
            is_string($event['amount'] ?? null) && is_string($event['datetime'] ?? null));
        $this->check(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/D', $event['datetime']));
        $paid = strtotime($event['datetime']);
        $this->check($paid !== false);
        $db = Yii::app()->db;
        $lock = $db->driverName === 'mysql' ? ' FOR UPDATE' : '';
        $tx = $db->beginTransaction();
        try {
            $order = $db->createCommand('SELECT * FROM pkg_proxypay_payment WHERE order_id=:id' . $lock)
                ->queryRow(true, [':id' => $token]);
            $this->check($order && (int) $order['id_method'] === (int) $method->id &&
                (int) $order['owner_id'] === (int) $method->id_user &&
                (int) $order['sandbox'] === (int) $method->proxypay_sandbox &&
                (int) $order['reference_id'] === $event['reference_id'] &&
                (int) $order['entity_id'] === $event['entity_id'] &&
                (int) $method->proxypay_entity === $event['entity_id'] &&
                $this->cents($order['amount']) === $this->cents($event['amount']) &&
                $paid >= strtotime($order['created_at'] . ' UTC') - 300 &&
                $paid <= strtotime($order['expires_at'] . ' UTC'), 409);
            if ($order['payment_id'] !== null) {
                $this->check((int) $order['payment_id'] === $event['id'], 409);
                $tx->commit();
                return;
            }

            $values = ['payment_id' => $event['id'], 'paid_at' => gmdate('Y-m-d H:i:s', $paid)];
            if (!$order['sandbox']) {
                $user = User::model()->findBySql('SELECT * FROM pkg_user WHERE id=:id' . $lock,
                    [':id' => $order['id_user']]);
                $this->check($user && (int) $user->id_user === (int) $order['owner_id'], 409);
                $refill = new Refill;
                $refill->id_user = $user->id;
                $refill->payment = 1;
                $refill->credit = $order['credit'];
                $refill->description = 'ProxyPay #' . $event['id'] . ' / ' . $event['reference_id'];
                if (!$refill->save() || $db->createCommand(
                    'UPDATE pkg_user SET credit=COALESCE(credit,0)+:credit WHERE id=:id'
                )->execute([':credit' => $order['credit'], ':id' => $user->id]) !== 1) {
                    throw new RuntimeException('ProxyPay credit failed');
                }
                $values['id_refill'] = $refill->id;
            }
            $db->createCommand()->update('pkg_proxypay_payment', $values, 'order_id=:id', [':id' => $token]);
            $tx->commit();
        } catch (Throwable $e) {
            if ($tx->active) {
                $tx->rollback();
            }
            throw $e;
        }
        if (isset($refill)) {
            try {
                ServicesProcess::checkIfServiceToPayAfterRefill($user->id);
            } catch (Throwable $e) {
                Yii::log('ProxyPay service processing failed for refill ' . $refill->id, 'error');
            }
            try {
                $mail = new Mail(Mail::$TYPE_REFILL, $user->id);
                $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
                $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $refill->credit);
                $mail->replaceInEmail(Mail::$DESCRIPTION, $refill->description);
                $mail->send();
            } catch (Throwable $e) {
                Yii::log('ProxyPay mail failed for refill ' . $refill->id, 'error');
            }
        }
    }
}
