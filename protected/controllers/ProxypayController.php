<?php

// Public callback only. Do not expose the panel controller's inherited CRUD actions.
class ProxypayController extends CController
{
    public function actionWebhook()
    {
        if (!Yii::app()->request->isPostRequest) {
            http_response_code(405);
            return;
        }
        try {
            $method = Methodpay::model()->findByPk((int) ($_GET['id_method'] ?? 0));
            (new ProxypayPayment)->webhook($method, file_get_contents('php://input'), $_SERVER['HTTP_X_SIGNATURE'] ?? '');
            http_response_code(204);
        } catch (CHttpException $e) {
            http_response_code($e->statusCode);
        } catch (Throwable $e) {
            Yii::log('ProxyPay webhook failed for method ' . (int) ($_GET['id_method'] ?? 0), 'error');
            http_response_code(500);
        }
    }
}
