<?php

/**
 * Url for IcePay ruturn http://ip/billing/index.php/icepay .
 */
class IcepayController extends Controller
{

    public function actionIndex()
    {
        if (isset($_POST)) {
            $modelMethodpay = Methodpay::model()->find("payment_method = 'IcePay'");

            if (preg_match("/ /", $modelMethodpay->show_name)) {
                $type        = explode(" ", $modelMethodpay->show_name);
                $typePayment = 'ICEPAY_' . $type[0];
            } else {
                $typePayment = 'ICEPAY_' . $modelMethodpay->show_name;
            }

            require_once "lib/icepay/icepay.php";
            $method = new $typePayment($modelMethodpay->username, $modelMethodpay->pagseguro_TOKEN);

            if (!$method->OnSuccess()) {
                http_response_code(400);
                echo Yii::t('zii', 'Invalid request parameters. Check the submitted values.');
                return;
            }

            $data = $method->GetData();
            if ($data->status === 'OPEN') {
                echo Yii::t('zii', 'Pending');
                return;
            }
            if ($data->status !== 'OK' || !ctype_digit((string) $data->paymentID)
                || !ctype_digit((string) $data->orderID) || (int) $data->paymentID <= 0) {
                http_response_code(400);
                return;
            }

            $order = RefillIcepay::model()->findByPk((int) $data->orderID);
            if ($order && $order->credit > 0 && UserCreditManager::creditConfirmedPayment(
                $order->id_user, $order->credit, 'Ycepay No.' . $data->paymentID, $order->id
            )) {
                echo '<h1>' . Yii::t('zii', 'Credit added') . '</h1>';
            }
        }
    }
}
