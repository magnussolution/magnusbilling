<?php

/**
 * Acoes do modulo "Methodpay".
 *
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v2.1
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 * 04/09/2017
 */
class PagHiperController extends Controller
{
    public function actionIndex()
    {
        $isPix = isset($_POST['transaction_id']);
        if ($isPix) {
            $filter = "payment_method = 'paghiperpix'";
        } else {
            $filter = "payment_method = 'paghiper'";
        }
        $params = [];

        if (isset($_GET['id_agent'])) {
            $filter .= " AND id_user = :key1";
            $params = [':key1' => (int) $_GET['id_agent']];
        } elseif ($isPix) {
            $filter .= " AND id_user = 1";
        } else {
            $filter .= " AND id = 1";
        }

        $modelMethodpay = Methodpay::model()->find([
            'condition' => $filter,
            'params'    => $params,
        ]);

        if ( ! isset($modelMethodpay->id)) {
            Yii::log(print_r('Not found paghiper method', true), 'error');
            exit;
        }

        $token  = $modelMethodpay->pagseguro_TOKEN;

        $apiKey = $modelMethodpay->client_id;

        if (count($_POST) > 0) {
            // POST recebido, indica que é a requisição do NPI.

            if ($isPix) {
                $transactionId = $_POST['transaction_id'];
                $notificationId = $_POST['notification_id'] ?? null;
                if (! is_string($transactionId) || ! preg_match('/\A[a-zA-Z0-9]{16}\z/', $transactionId)
                    || ! is_string($notificationId) || $notificationId === '' || strlen($notificationId) > 128) {
                    http_response_code(400);
                    return;
                }

                try {
                    $status = $this->getPagHiperPixNotification($apiKey, $token, $transactionId, $notificationId);
                    if ($status === null) {
                        http_response_code(502);
                        return;
                    }
                    if (in_array($status->status ?? null, ['paid', 'completed'], true)
                        && ! $this->creditVerifiedPagHiperPix($status, $transactionId, (int) $modelMethodpay->id_user)) {
                        Yii::log('PAGHIPER PIX: notification did not match a refill intent', 'error');
                        http_response_code(422);
                    }
                } catch (Throwable $e) {
                    Yii::log('PAGHIPER PIX: settlement failed: ' . get_class($e), 'error');
                    http_response_code(500);
                }
                return;
            }

            $transacaoID = isset($_POST['idTransacao']) ? $_POST['idTransacao'] : '';

            $status        = $_POST['status'];
            $codRetorno    = $_POST['codRetorno'];
            $valorOriginal = $_POST['valorOriginal'];
            $valorLoja     = $_POST['valorLoja'];
            //PREPARA O POST A SER ENVIADO AO PAGHIPER PARA CONFIRMAR O RETORNO
            //INICIO - NAO ALTERAR//
            //Não realizar alterações no script abaixo//
            $post = "idTransacao=$transacaoID" .
                "&status=$status" .
                "&codRetorno=$codRetorno" .
                "&valorOriginal=$valorOriginal" .
                "&valorLoja=$valorLoja" .
                "&token=$token";

            $enderecoPost = "https://www.paghiper.com/checkout/confirm/";

            ob_start();
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $enderecoPost);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HEADER, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $resposta = curl_exec($ch);
            curl_close($ch);

            $confirmado = (strcmp($resposta, "VERIFICADO") == 0);

            Yii::log('confirmado=' . $confirmado, 'error');

            //FIM - NAO ALTERAR//

            if ($confirmado) {
                $providerTransaction = $this->getPagHiperTransactionStatus($apiKey, $token, $transacaoID);
                if (! $this->creditVerifiedPagHiperTransaction($providerTransaction, $transacaoID)) {
                    Yii::log('PAGHIPER: verified callback did not match a pending refill intent', 'error');
                }
                header("HTTP/1.1 200 OK");
            } else {
                echo 'error';
            }
        } else {
            echo '<h3>Obrigado por efetuar a compra.</h3>';
            header("HTTP/1.1 200 OK");
        }
    }

    protected function getPagHiperPixNotification($apiKey, $token, $transactionId, $notificationId)
    {
        $request = curl_init('https://pix.paghiper.com/invoice/notification/');
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'apiKey'          => $apiKey,
                'token'           => $token,
                'transaction_id'  => $transactionId,
                'notification_id' => $notificationId,
            ]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_TIMEOUT        => 30,
        ]);

        $body = curl_exec($request);
        $code = curl_getinfo($request, CURLINFO_HTTP_CODE);
        curl_close($request);
        if ($body === false || $code < 200 || $code >= 300) {
            return null;
        }
        $response = json_decode($body);
        return $response->status_request ?? null;
    }

    protected function creditVerifiedPagHiperPix($status, $transactionId, $merchantId)
    {
        if (($status->result ?? null) !== 'success'
            || ! in_array($status->status ?? null, ['paid', 'completed'], true)
            || ($status->transaction_id ?? null) !== $transactionId
            || ! isset($status->value_cents, $status->value_cents_paid)
            || (! is_int($status->value_cents) && ! is_string($status->value_cents))
            || (! is_int($status->value_cents_paid) && ! is_string($status->value_cents_paid))
            || ! ctype_digit((string) $status->value_cents) || ! ctype_digit((string) $status->value_cents_paid)) {
            return false;
        }

        $refills = Refill::model()->findAll([
            'condition' => 'invoice_number = :transactionId AND id_user IN ('
                . 'SELECT id FROM pkg_user WHERE id = :merchant OR id_user = :agent)',
            'params' => [
                ':transactionId' => $transactionId,
                ':merchant'      => $merchantId,
                ':agent'         => $merchantId,
            ],
            'limit' => 2,
        ]);
        if (count($refills) !== 1 || $refills[0]->invoice_number !== $transactionId) {
            return false;
        }

        $refill = $refills[0];
        $expectedCents = (int) round((float) $refill->credit * 100);
        if ($expectedCents <= 0 || (int) $status->value_cents !== $expectedCents
            || (int) $status->value_cents_paid !== $expectedCents) {
            return false;
        }

        if ((int) $refill->payment === 1) {
            return true;
        }

        $description = 'PIX, PAGHIPER:' . $transactionId;
        if (UserCreditManager::settlePendingRefill($refill, $description)) {
            UserCreditManager::notifyConfirmedPayment($refill, $description);
            return true;
        }

        $refill->refresh();
        return (int) $refill->payment === 1 && $refill->description === $description;
    }

    protected function getPagHiperTransactionStatus($apiKey, $token, $transactionId)
    {
        if (trim((string) $apiKey) === '' || trim((string) $token) === '' || trim((string) $transactionId) === '') {
            return null;
        }

        $ch = curl_init('https://api.paghiper.com/transaction/status/');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'apiKey'        => $apiKey,
            'token'         => $token,
            'transaction_id' => $transactionId,
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json',
            'Content-Type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }

        $decoded = json_decode($response);
        return isset($decoded->status_request) ? $decoded->status_request : null;
    }

    protected function creditVerifiedPagHiperTransaction($providerTransaction, $transactionId)
    {
        if (! is_object($providerTransaction)
            || ! isset($providerTransaction->result, $providerTransaction->status)
            || ! isset($providerTransaction->order_id, $providerTransaction->value_cents)
            || $providerTransaction->result !== 'success'
            || ! in_array($providerTransaction->status, ['paid', 'completed'], true)
            || ! is_numeric($providerTransaction->value_cents)) {
            return false;
        }

        $modelRefill = Refill::model()->find(
            'invoice_number = :orderId AND payment = 0',
            [':orderId' => (string) $providerTransaction->order_id]
        );
        if (! isset($modelRefill->id)) {
            return false;
        }

        $expectedCents = (int) round(((float) $modelRefill->credit) * 100);
        if ($expectedCents !== (int) $providerTransaction->value_cents) {
            return false;
        }

        $transaction = Yii::app()->db->beginTransaction();
        try {
            $description = 'Pagamento confirmado, PAGHIPER:' . $transactionId;
            $command = Yii::app()->db->createCommand(
                'UPDATE pkg_refill SET payment = 1, description = :description '
                . 'WHERE id = :id AND payment = 0'
            );
            $command->bindValue(':description', $description, PDO::PARAM_STR);
            $command->bindValue(':id', (int) $modelRefill->id, PDO::PARAM_INT);
            if ($command->execute() !== 1) {
                $transaction->rollBack();
                return false;
            }

            UserCreditManager::releaseUserCredit(
                (int) $modelRefill->id_user,
                $modelRefill->credit,
                $description,
                2,
                $transactionId
            );
            $transaction->commit();
            return true;
        } catch (Exception $e) {
            if ($transaction->active) {
                $transaction->rollBack();
            }
            Yii::log('PAGHIPER credit failed: ' . $e->getMessage(), 'error');
            return false;
        }
    }
}
