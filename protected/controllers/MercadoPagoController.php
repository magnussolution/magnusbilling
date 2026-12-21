<?php

/**
 * Url for MP ruturn http://ip/billing/index.php/mercadoPago .
 * https://www.mercadopago.com.br/ipn-notifications
 */
class MercadoPagoController extends CController
{
    public $config;

    public function actionIndex()
    {
        Yii::log('mercadaoPago' . print_r($_REQUEST, true), 'error');

        if (! isset($_GET["id"], $_GET["topic"]) || ! ctype_digit($_GET["id"])) {
            http_response_code(400);
            return;
        }

        $info = $this->getPaymentInfo($_GET['id']);
        $payment = $info['response'] ?? [];
        if (($info['status'] ?? 0) != 200 || ($payment['status'] ?? null) !== 'approved') {
            return;
        }

        $identification = Util::getDataFromMethodPay($payment['description'] ?? '');
        $amount = $payment['transaction_amount'] ?? null;
        $code = (string) ($payment['id'] ?? '');
        if (!is_array($identification) || !ctype_digit($identification['id_user'])
            || !ctype_digit($code) || (int) $code <= 0 || !is_numeric($amount) || $amount <= 0) {
            http_response_code(400);
            return;
        }
        $description = "Pagamento confirmado, MERCADOPAGO:" . $code;
        UserCreditManager::creditConfirmedPayment($identification['id_user'], $amount, $description);
        http_response_code(200);
    }

    protected function getPaymentInfo($id)
    {
        require_once 'lib/mercadopago/mercadopago.php';

        $modelMethodpay = Methodpay::model()->find('payment_method = :key AND id_user = 1 AND active = 1', [':key' => 'MercadoPago']);

        $mp = new MP($modelMethodpay->username, $modelMethodpay->pagseguro_TOKEN);

        return $mp->get_payment_info($id);
    }
}
