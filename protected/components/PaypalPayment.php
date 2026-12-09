<?php

/** Shared checkout metadata for PayPal Payments Standard and its verified IPNs. */
class PaypalPayment
{
    public static function currency($currency)
    {
        $currency = strtoupper(trim((string) $currency));
        $symbols = ['U$S' => 'USD', 'U$' => 'USD', 'US$' => 'USD', '$' => 'USD',
            'R$' => 'BRL', '€' => 'EUR', 'AUD$' => 'AUD', '£' => 'GBP'];
        return isset($symbols[$currency]) ? $symbols[$currency] : $currency;
    }

    public static function checkoutData($method, $user, $amount, $currency, $reference)
    {
        $currency = self::currency($currency);
        if (strcasecmp((string) $method->payment_method, 'Paypal') !== 0 || !$method->active ||
            (int) $method->id_user !== (int) $user->id_user ||
            !is_scalar($amount) || !preg_match('/^\d{1,9}(?:\.\d{1,4})?$/D', (string) $amount) ||
            !preg_match('/^[A-Z]{3}$/D', $currency)) {
            self::invalid();
        }
        $amount = number_format((float) $amount, 2, '.', '');
        if ((float) $amount <= 0) {
            self::invalid();
        }
        $params = ['id_method' => (int) $method->id];
        if ((int) $method->id_user !== 1) {
            $owner = User::model()->findByPk((int) $method->id_user);
            if (!$owner || trim((string) $owner->username) === '') {
                self::invalid();
            }
            $params['agent'] = $owner->username;
        }
        // The existing private field persists across deployments; no extra credential is required.
        $secret = self::signingSecret($method);
        $payload = json_encode([(int) $method->id, (int) $user->id, $amount, $currency, hash('sha256', $reference)]);
        $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $context = 'mbpp1.' . $encoded;
        $context .= '.' . hash_hmac('sha256', $context, $secret);
        return ['amount' => $amount, 'currency' => $currency, 'custom' => $context,
            'notify_url' => Yii::app()->createAbsoluteUrl('paypal/index', $params)];
    }

    private static function signingSecret($method)
    {
        if (trim((string) $method->client_secret) === '') {
            $secret = bin2hex(random_bytes(32));
            Yii::app()->db->createCommand(
                "UPDATE pkg_method_pay SET client_secret = :secret WHERE id = :id
                 AND (client_secret IS NULL OR TRIM(client_secret) = '')"
            )->execute([':secret' => $secret, ':id' => (int) $method->id]);
            $method->client_secret = Yii::app()->db->createCommand(
                'SELECT client_secret FROM pkg_method_pay WHERE id = :id'
            )->queryScalar([':id' => (int) $method->id]);
        }
        if (trim((string) $method->client_secret) === '') {
            self::invalid();
        }
        return trim($method->client_secret);
    }

    public static function verifiedContext($custom, $method, $reference, $amount, $currency)
    {
        if (!is_string($custom) || strlen($custom) > 256 || trim((string) $method->client_secret) === '' ||
            !preg_match('/^mbpp1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $custom, $parts)) {
            return false;
        }
        $expected = hash_hmac('sha256', 'mbpp1.' . $parts[1], trim($method->client_secret));
        if (!hash_equals($expected, $parts[2])) {
            return false;
        }
        $data = json_decode(base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        if (!is_array($data) || count($data) !== 5 || !isset($data[0], $data[1], $data[2], $data[3], $data[4]) ||
            !is_int($data[0]) || !is_int($data[1]) || $data[0] !== (int) $method->id || $data[1] <= 0 ||
            $data[2] !== $amount || $data[3] !== $currency || !hash_equals(hash('sha256', $reference), (string) $data[4])) {
            return false;
        }
        return ['id_user' => $data[1]];
    }

    private static function invalid()
    {
        throw new CHttpException(400, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
    }
}
