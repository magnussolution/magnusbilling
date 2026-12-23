<?php
class NanoCheckout
{
    const WINDOW = 1800;

    protected function quote($fiat, $credit)
    {
        return NanoPayment::convert($fiat, $credit);
    }

    protected function deposits($address, $since)
    {
        return NanoPayment::deposits($address, $since);
    }

    public function checkout($method, $user, $currency, $fiat, $credit, &$session)
    {
        $address = NanoPayment::walletAddress($method->username, $currency);
        if (!$address || $method->payment_method !== 'cryptocurrency' || !NanoPayment::isCurrency($currency) || !$method->active
            || (int) $method->id_user !== (int) $user->id_user
            || !preg_match('/^[0-9]{1,7}(?:[.][0-9]{1,2})?$/D', (string) $credit) || $credit <= 0) {
            throw new CHttpException(400, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        $db = Yii::app()->db;
        $key = implode(':', [$method->id, $user->id, $address, $credit, $fiat]);
        if (isset($session[$key])) {
            $row = $db->createCommand('SELECT * FROM pkg_nano_payment WHERE order_id=:id AND id_user=:user')
                ->queryRow(true, [':id' => $session[$key], ':user' => $user->id]);
            if ($row) {
                if ($row['send_hash'] !== null || $row['created_at'] + self::WINDOW < time()) {
                    unset($session[$key]);
                }
                return $row;
            }
        }
        $quote = $this->quote($fiat, $credit);
        if (!$quote || !is_finite($quote) || $quote <= 0 || $quote > 100000000) {
            throw new CHttpException(502, Yii::t('zii', 'Could not get the XNO price. Please try again in a few minutes.'));
        }

        // Reserve a different six-decimal amount per wallet. Keep even paid
        // amounts reserved until the full payment window has elapsed.
        $now = time();
        $db->createCommand('UPDATE pkg_nano_payment SET reserved=NULL WHERE reserved=1 AND created_at < :cutoff')
            ->execute([':cutoff' => $now - self::WINDOW]);
        $order = [
            'order_id' => bin2hex(random_bytes(16)), 'id_method' => $method->id,
            'id_user' => $user->id, 'owner_id' => $method->id_user, 'address' => $address,
            'credit' => $credit, 'created_at' => $now, 'reserved' => 1, 'send_hash' => null,
        ];
        $start = random_int(0, 88);
        for ($i = 0; $i < 89; ++$i) {
            $order['micro_xno'] = (int) round($quote * 10000) * 100 + 11 + (($start + $i) % 89);
            try {
                $db->createCommand()->insert('pkg_nano_payment', $order);
                $session[$key] = $order['order_id'];
                return $order;
            } catch (CDbException $e) {
                if (!in_array((int) ($e->errorInfo[1] ?? 0), [1062, 19], true)) {
                    throw $e;
                }
            }
        }
        throw new CHttpException(503, Yii::t('zii', 'Could not create the payment reference.'));
    }

    public function processPending()
    {
        $db = Yii::app()->db;
        // Allow a late cron run to observe transfers made before expiry.
        $since = time() - 2 * self::WINDOW;
        $orders = $db->createCommand('SELECT * FROM pkg_nano_payment WHERE send_hash IS NULL AND created_at >= :since')
            ->queryAll(true, [':since' => $since]);
        $cache = [];
        foreach ($orders as $order) {
            $address = $order['address'];
            if (!isset($cache[$address])) {
                $cache[$address] = [];
                try {
                    $cache[$address] = $this->deposits($address, $since);
                } catch (Throwable $e) {
                    Yii::log('Nano deposit lookup failed: ' . $e->getMessage(), 'error');
                }
            }
            foreach ($cache[$address] as $deposit) {
                $sent = intdiv($deposit->insertTime, 1000);
                if ($sent < $order['created_at'] || $sent > $order['created_at'] + self::WINDOW
                    || $deposit->amount !== self::formatAmount($order['micro_xno'])) {
                    continue;
                }
                try {
                    if ($this->settle($order, $deposit->txId)) {
                        break;
                    }
                } catch (Throwable $e) {
                    Yii::log('Nano credit failed for order ' . $order['order_id'] . ': ' . get_class($e), 'error');
                    break;
                }
            }
        }
    }

    public static function formatAmount($micro)
    {
        return sprintf('%d.%06d', intdiv($micro, 1000000), $micro % 1000000);
    }

    private function settle($order, $hash)
    {
        $db = Yii::app()->db;
        $tx = $db->beginTransaction();
        try {
            // One update claims both the order and the globally unique send hash.
            if ($db->createCommand('UPDATE pkg_nano_payment SET send_hash=:hash WHERE order_id=:id AND send_hash IS NULL')
                ->execute([':hash' => $hash, ':id' => $order['order_id']]) !== 1) {
                $tx->rollback();
                return false;
            }
            $lock = $db->driverName === 'mysql' ? ' FOR UPDATE' : '';
            $user = User::model()->findBySql('SELECT * FROM pkg_user WHERE id=:id' . $lock, [':id' => $order['id_user']]);
            if (!$user || (int) $user->id_user !== (int) $order['owner_id']) {
                throw new RuntimeException('Nano beneficiary changed');
            }
            $description = 'CriptoCurrency XNO, txid: ' . $hash;
            $refill = new Refill;
            $refill->id_user = $user->id;
            $refill->credit = $order['credit'];
            $refill->payment = 1;
            $refill->description = $description;
            if (!$refill->save() || $db->createCommand('UPDATE pkg_user SET credit=COALESCE(credit,0)+:credit WHERE id=:id')
                ->execute([':credit' => $order['credit'], ':id' => $user->id]) !== 1) {
                throw new RuntimeException('Nano credit failed');
            }
            $tx->commit();
        } catch (Throwable $e) {
            if ($tx->active) {
                $tx->rollback();
            }
            throw $e;
        }
        UserCreditManager::notifyConfirmedPayment($refill, $description);
        return true;
    }
}
