<?php

/** Adds verified payment details to the existing refill email, retaining sender and recipients. */
class NowpaymentsReceipt
{
    public static function attach($mail, $user, $refill, $payment, $breakdown, $order, $creditedAt = null)
    {
        $body = $mail->getMessage();
        if (trim($body) === '') { return; }
        $creditedAt = $creditedAt ?: new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $name = trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? ''));
        $currency = strtoupper($breakdown['currency']);
        $received = isset($payment['outcome_amount'], $payment['outcome_currency'])
            ? self::amount($payment['outcome_amount']) . ' ' . self::asset($payment['outcome_currency'])
            : self::amount($breakdown['gross_amount'] - $breakdown['provider_fee']) . ' ' . $currency;
        $values = [
            'client_name' => $name !== '' ? $name : $user->username,
            'username' => $user->username,
            'actually_paid' => self::amount($payment['actually_paid']) . ' ' . self::asset($payment['pay_currency']),
            'actually_received' => $received,
            'credit_added' => number_format((float) $refill->credit, 4, '.', '') . ' ' . $currency,
            'total_credited' => number_format((float) $breakdown['credit'], 4, '.', '') . ' ' . $currency,
            'provider_fee' => self::amount($breakdown['provider_fee']) . ' ' . $currency,
            'additional_fee' => self::amount($breakdown['additional_fee']) . ' ' . $currency . ' (' . self::amount($breakdown['additional_fee_percent']) . '%)',
            'payment_time' => self::paymentTime($payment['updated_at'] ?? null, $creditedAt),
            'credit_time' => $creditedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC',
            'transaction_id' => (string) $payment['payment_id'],
            'order_id' => $order,
        ];
        if (!empty($payment['invoice_id'])) { $values['invoice_id'] = (string) $payment['invoice_id']; }
        if (!empty($payment['payin_hash']) && is_string($payment['payin_hash'])) { $values['transaction_hash'] = $payment['payin_hash']; }
        // Templates may forward email through an HTTP provider as JSON. Preserve that transport.
        $json = json_decode($body, true);
        if (is_array($json) && isset($json['url'])) {
            $json['nowpayments_receipt'] = $values;
            $mail->setMessage(json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return;
        }
        $labels = ['client_name'=>'Client name', 'username'=>'Username', 'actually_paid'=>'Amount actually paid',
            'actually_received'=>'Amount actually received', 'credit_added'=>'Credit added',
            'total_credited'=>'Total credited for this payment', 'provider_fee'=>'NOWPayments fees',
            'additional_fee'=>'Additional fee', 'payment_time'=>'Payment date and time',
            'credit_time'=>'Credit date and time', 'transaction_id'=>'Transaction ID', 'order_id'=>'Order ID',
            'invoice_id'=>'Invoice ID', 'transaction_hash'=>'Blockchain transaction hash'];
        $language = in_array($user->language ?? '', ['pt_BR','en','es','fr','de','it','pl','ru'], true) ? $user->language : 'en';
        if (!Yii::app()->hasComponent('nowpaymentsReceiptMessages')) {
            Yii::app()->setComponent('nowpaymentsReceiptMessages', ['class'=>'CPhpMessageSource',
                'basePath'=>dirname(__DIR__, 2) . '/resources/locale/php', 'language'=>'en', 'forceTranslation'=>true]);
        }
        $translate = function ($key) use ($language) { return Yii::t('zii', $key, [], 'nowpaymentsReceiptMessages', $language); };
        $html = '<section><h3>' . CHtml::encode($translate('NOWPayments payment details')) . '</h3><table role="presentation" style="border-collapse:collapse;width:100%">';
        foreach ($values as $key=>$value) {
            $html .= '<tr><th style="text-align:left;vertical-align:top;padding:6px;border-bottom:1px solid #ddd">' . CHtml::encode($translate($labels[$key])) . '</th>';
            $html .= '<td style="padding:6px;border-bottom:1px solid #ddd;word-break:break-all">' . CHtml::encode($value) . '</td></tr>';
        }
        $html .= '</table></section>';
        $end = strripos($body, '</body>');
        $mail->setMessage($end === false ? $body . $html : substr($body, 0, $end) . $html . substr($body, $end));
    }

    private static function asset($code)
    {
        $assets = ['usdttrc20'=>'USDT (TRON / TRC20)', 'usdtbsc'=>'USDT (BNB Smart Chain / BEP20)',
            'usdterc20'=>'USDT (Ethereum / ERC20)'];
        $code = strtolower((string) $code);
        return $assets[$code] ?? strtoupper($code);
    }

    private static function amount($value)
    {
        $value = (string) $value;
        if (stripos($value, 'e') !== false) { $value = number_format((float) $value, 18, '.', ''); }
        return strpos($value, '.') === false ? $value : rtrim(rtrim($value, '0'), '.');
    }

    private static function paymentTime($value, $fallback)
    {
        try { $time = is_string($value) && $value !== '' ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : $fallback; }
        catch (Exception $e) { $time = $fallback; }
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }
}
