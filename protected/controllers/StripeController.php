<?php

class StripeController extends Controller
{
    public $addAuthorizedNoSession = 'stripe';

    public function actionWebhook()
    {
        if (!Yii::app()->request->isPostRequest) {
            throw new CHttpException(405, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        $payments = $this->stripePayments();
        $method = $payments->method($_GET['id_method'] ?? 0, $_GET['agent'] ?? null);
        try {
            $payments->webhook($method, file_get_contents('php://input'), $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        } catch (CHttpException $e) { throw $e; }
        catch (Exception $e) {
            $payments->log('webhook_processing_failed', ['method_id'=>$method->id]);
            throw new CHttpException(500, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        header('Content-Type: application/json');
        echo '{"status":"ok"}';
    }

    protected function stripePayments() { return new StripePayment; }
}
