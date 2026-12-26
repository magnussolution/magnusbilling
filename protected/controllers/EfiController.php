<?php

/**
 * Url for Efi ruturn http://ip/billing/index.php/efi .
 */
require_once "lib/efi/vendor/autoload.php";

use Efi\EfiPay;

class EfiController extends Controller
{
    public function actionIndex()
    {
        $token = isset($_POST['notification']) ? $_POST['notification'] : null;
        if (! is_string($token) || $token === '' || strlen($token) > 255) {
            http_response_code(400);
            return;
        }

        $db = Yii::app()->db;
        $method = $db->createCommand("SELECT client_id, client_secret FROM pkg_method_pay WHERE payment_method = 'EFI' LIMIT 1")
            ->queryRow();
        if (! $method) {
            http_response_code(503);
            return;
        }

        try {
            $api = $this->createEfiPay([
                'client_id'     => $method['client_id'],
                'client_secret' => $method['client_secret'],
                'sandbox'       => false,
            ]);
            $notification = $api->getNotification(['token' => $token], []);
            $history = isset($notification['data']) ? $notification['data'] : [];
            $last = $history ? end($history) : [];
            $chargeId = (string) ($last['identifiers']['charge_id'] ?? '');
            $status = $last['status']['current'] ?? null;
            if (! ctype_digit($chargeId) || ! is_string($status)) {
                http_response_code(422);
                return;
            }

            $intent = 'EFI charge pending, ID:' . $chargeId;
            $refills = Refill::model()->findAll([
                'condition' => 'invoice_number = :chargeId AND (description = :intent OR description LIKE :intentDetails'
                    . ' OR description = :paidDescription)',
                'params' => [
                    ':chargeId'        => $chargeId,
                    ':intent'          => $intent,
                    ':intentDetails'   => $intent . ',%',
                    ':paidDescription' => 'EFI charge paid, ID:' . $chargeId,
                ],
                'limit' => 2,
            ]);
            if (count($refills) !== 1) {
                http_response_code(404);
                return;
            }
            $refill = $refills[0];
            if ((int) $refill->payment === 1) {
                return;
            }

            if ($status !== 'paid') {
                // Keep the checkout reference available for a later paid notification.
                if (in_array($status, ['unpaid', 'refunded', 'contested', 'canceled', 'waiting'], true)) {
                    $db->createCommand('UPDATE pkg_refill SET description = :description WHERE id = :id AND payment = 0')
                        ->execute([':description' => $intent . ', ' . $status, ':id' => (int) $refill->id]);
                }
                return;
            }

            $amount = $last['value'] ?? null;
            $expectedCents = (int) round((float) $refill->credit * 100);
            if ((! is_int($amount) && ! is_string($amount)) || ! ctype_digit((string) $amount)
                || $expectedCents <= 0 || (int) $amount !== $expectedCents) {
                http_response_code(422);
                return;
            }

            $description = 'EFI charge paid, ID:' . $chargeId;
            $settled = UserCreditManager::settlePendingRefill($refill, $description);
        } catch (Throwable $e) {
            Yii::log('EFI callback could not be processed: ' . get_class($e), 'error');
            http_response_code(500);
            return;
        }

        if ($settled) {
            try {
                $mail = new Mail(Mail::$TYPE_REFILL, $refill->id_user);
                $mail->replaceInEmail(Mail::$ITEM_ID_KEY, $refill->id);
                $mail->replaceInEmail(Mail::$ITEM_AMOUNT_KEY, $refill->credit);
                $mail->replaceInEmail(Mail::$DESCRIPTION, $description);
                $mail->send();
            } catch (Throwable $e) {
                Yii::log('EFI refill email failed for refill ' . $refill->id, 'error');
            }
            echo 'o boleto foi pago';
        }
    }

    protected function createEfiPay($options)
    {
        return new EfiPay($options);
    }
}
