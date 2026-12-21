<?php

/**
 * Url for customer register http://ip/billing/index.php/user/add .
 */
class BuyCreditController extends Controller
{

    public function actionMethod()
    {

        if (isset($_GET['l'])) {
            $data           = explode('|', $_GET['l']);
            $user           = $data[0];
            $pass           = $data[1];
            $_GET['amount'] = $data[2];

            $modelSip = AccessManager::checkAccess($user, $pass);

            if (! isset($modelSip->id)) {
                echo 'User or password is invalid';
                exit;
            }
            if (isset($data[3])) {
                $_GET['id_method'] = $data[3];
            } else {
                $methodPay         = Methodpay::model()->find('payment_method = :key', [':key' => 'Paypal']);
                $_GET['id_method'] = $methodPay->id;
            }
            Yii::app()->session['id_user']  = $modelSip->id_user;
            Yii::app()->session['id_plan']  = $modelSip->idUser->id_plan;
            Yii::app()->session['currency'] = $this->config['global']['base_currency'];
        }

        $modelUser = User::model()->findByPk((int) Yii::app()->session['id_user']);
        $modelPlan = Plan::model()->findByPk(Yii::app()->session['id_plan']);

        if (isset($_GET['mobile'])) {

            if (isset($_POST['pay_amount2']) && $_POST['pay_amount2'] > 0) {
                $_POST['pay_amount'] = $_POST['pay_amount2'];
            }

            if (isset($_POST['pay_amount']) && $_POST['pay_amount'] > 0 && isset($_POST['payment_method']) && $_POST['payment_method'] > 0) {
                $_GET['amount']    = $_POST['pay_amount'];
                $_GET['id_method'] = $_POST['payment_method'];
                //continue to the payment method
            } else {

                if (isset($_POST['id_method']) && $_POST['id_method'] > 0) {
                    $modelMethodPay = Methodpay::model()->findByPK((int) $_POST['id_method']);
                    $plan_parts     = explode(' ', $modelPlan->name);
                    if (is_numeric(end($plan_parts))) {
                        $modelMethodPay->min = end($plan_parts);
                    }
                } else {
                    $modelMethodPay = Methodpay::model()->findAll('active = 1');
                }

                $this->render('mobile', [
                    'modelMethodPay' => $modelMethodPay,
                    'modelUser'      => $modelUser,
                    'reference'      => date('YmdHis') . '-' . $modelUser->username . '-' . $modelUser->id,
                ]);
                exit;
            }
        }

        $modelMethodPay = Methodpay::model()->findByPK((int) $_GET['id_method']);
        if (! isset($modelMethodPay->id)) {
            exit;
        }

        $plan_parts = explode(' ', $modelPlan->name);
        if (is_numeric(end($plan_parts))) {
            $modelMethodPay->min = end($plan_parts);
        }

        if ($modelMethodPay->max > 0 && $_GET['amount'] > $modelMethodPay->max || $modelMethodPay->min > 0 && $_GET['amount'] < $modelMethodPay->min) {
            $error = Yii::t('zii', 'The minimum amount is') . ' ' . Yii::app()->session['currency'] . ' ' . $modelMethodPay->min;
            $error .= ' ' . Yii::t('zii', 'and') . ' ' . Yii::t('zii', 'The maximum amount is') . ' ' . Yii::app()->session['currency'] . ' ' . $modelMethodPay->max;
        }

        if (isset($error)) {
            echo "<script>alert('$error')</script>
            <script>window.close();</script>";
            exit;
        }

        if ($modelMethodPay->active == 0 || (isset(Yii::app()->session['id_agent']) && $modelMethodPay->id_user != Yii::app()->session['id_agent'])) {
            exit('invalid option');
        }

        if ($modelMethodPay->payment_method === 'proxypay') {
            $this->proxyCheckout($modelMethodPay, $modelUser, $_GET['amount']);
            return;
        }

        if ($modelMethodPay->payment_method === 'nowpayments') {
            $this->redirect($this->createUrl('nowpayments/index', [
                'amount' => $_GET['amount'],
                'id_method' => $modelMethodPay->id,
            ]));
            return;
        }

        if ($modelMethodPay->payment_method == 'Custom') {
            $url = preg_replace("/\%amount\%/", $_GET['amount'], $modelMethodPay->url);
            foreach ($modelUser as $key => $user) {
                $modelMethodPay->url = preg_replace("/\%$key\%/", $modelUser->$key, $url);
            }
            $modelMethodPay->url = $modelMethodPay->url . '?amount=' . $_GET['amount'] . '&id_method=' . $modelMethodPay->id;

            header('Location: ' . $modelMethodPay->url);
        } else {
            $this->render(strtolower($modelMethodPay->payment_method), [
                'modelMethodPay' => $modelMethodPay,
                'modelUser'      => $modelUser,
                'reference'      => date('YmdHis') . '-' . $modelUser->username . '-' . $modelUser->id,
            ]);
        }
    }

    private function proxyCheckout($method, $user, $amount)
    {
        header('Cache-Control: no-store');
        $payments = new ProxypayPayment;
        $currency = $this->config['global']['base_currency'];
        $order = $payments->quote($method, $user, $amount, $currency);
        $request = Yii::app()->request;
        if ($request->isPostRequest && isset($_POST['confirm_proxy'])) {
            $token = $_POST[$request->csrfTokenName] ?? null;
            if (!is_string($token) || !hash_equals($request->csrfToken, $token)) {
                throw new CHttpException(403, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
            }
            try {
                $callback = $this->createAbsoluteUrl('proxypay/webhook', ['id_method' => $method->id], 'https');
                $order = $payments->create($method, $user, $amount, $currency, $callback);
            } catch (Throwable $e) {
                $environment = $method->proxypay_sandbox ? 'TEST' : 'PROD';
                $reason = $e instanceof ProxypayCheckoutException
                    ? $e->getMessage()
                    : ($e instanceof CDbException ? 'DATABASE' : 'LOCAL');
                $code = 'PP-' . $environment . '-' . $reason;
                Yii::log('ProxyPay ' . $code . ' method=' . (int) $method->id . ' exception=' . get_class($e), 'error');
                $message = $e instanceof ProxypayCheckoutException && $e->getCode() === 401
                    ? Yii::t('zii', 'ProxyPay rejected the API key. Ask the administrator to check the key for the selected environment.')
                    : Yii::t('zii', 'Could not create the payment reference.');
                throw new CHttpException(502, $message . ' [' . $code . ']');
            }
            $this->redirect($this->createUrl('buyCredit/proxyStatus', ['order' => $order['order_id']]));
            return;
        }
        $this->renderPartial('proxypay', ['order' => $order]);
    }

    public function actionProxyStatus()
    {
        header('Cache-Control: no-store');
        $token = $_GET['order'] ?? '';
        $userId = (int) Yii::app()->session['id_user'];
        $order = $userId && is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token)
            ? Yii::app()->db->createCommand('SELECT * FROM pkg_proxypay_payment WHERE order_id=:token AND id_user=:user')
                ->queryRow(true, [':token' => $token, ':user' => $userId])
            : null;
        if (!$order) {
            throw new CHttpException(404, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        $this->renderPartial('proxypay', ['order' => $order]);
    }

    public function actionPayServiceLink()
    {

        $model    = new ServicesUse();
        $criteria = new CDbCriteria();
        if (isset($_GET['id_service_use'])) {
            $ids = json_decode($_GET['id_service_use']);
            $criteria->addCondition('status = 2');
        } else if (isset($_GET['id_user'])) {
            $criteriaUser = new CDbCriteria();
            $id_user      = (int) $_GET['id_user'];
            $criteriaUser->addCondition('id_user = :id_user');
            //$criteriaUser->addInCondition('reminded', array(2,3));
            $criteriaUser->params[':id_user'] = $id_user;
            $modelServicesUse                 = ServicesUse::model()->findAll($criteriaUser);
            $ids                              = [];
            foreach ($modelServicesUse as $key => $value) {
                $ids[] = $value->id;
            }

            $criteria->addCondition('status = 1');
            //$criteria->addCondition('reminded = 2 OR reminded= 3');
        }

        $criteria->addInCondition('id', $ids);

        $modelServicesUse = ServicesUse::model()->findAll($criteria);
        $total            = $this->getAuthoritativeServiceTotal($modelServicesUse);

        if (Yii::app()->session['isAdmin']) {
            foreach ($modelServicesUse as $key => $value) {
                if ($value->id_user != $modelServicesUse[0]->id_user) {
                    $this->render('payservicelink', [
                        'model'   => $model,
                        'message' => 'Your cannot process service payment of diferent users.',
                    ]);
                    exit;
                }
            }

            if (isset($modelServicesUse[0]->id) && $modelServicesUse[0]->idUser->typepaid == 1) {
                $modelServicesUse[0]->idUser->credit = $modelServicesUse[0]->idUser->credit + $modelServicesUse[0]->idUser->creditlimit;
            }

            if (! isset($modelServicesUse[0]->id)) {
                $this->render('payservicelink', [
                    'model'   => $model,
                    'message' => 'This service was paid or canceled.',
                ]);
                exit;
            } else if ($modelServicesUse[0]->idUser->credit >= $total) {
                ServicesProcess::activation([
                    'id_services' => $ids,
                    'id_user'     => (int) $modelServicesUse[0]->id_user,
                    'id_method'   => null,
                ]);
                $this->render('payservicelink', [
                    'model'   => $model,
                    'message' => 'Your services are actived!',
                ]);

                return;
            } else {
                $this->render('payservicelink', [
                    'model'   => $model,
                    'message' => 'User not have enogth credit to pay the services.',
                ]);
                exit;
            }
        }

        if (! is_array($modelServicesUse) || ! isset($modelServicesUse[0]->id)) {
            $this->render('payservicelink', [
                'model'   => $model,
                'message' => 'Your selection not have any service pending.',
            ]);
            exit;
        }

        if ($_POST) {
            if (isset($_POST['ServicesUse']['use_credit']) && $_POST['ServicesUse']['use_credit'] == 1) {

                if ($modelServicesUse[0]->idUser->typepaid == 1) {
                    $modelServicesUse[0]->idUser->credit = $modelServicesUse[0]->idUser->credit + $modelServicesUse[0]->idUser->creditlimit;
                }

                if ($modelServicesUse[0]->idUser->credit >= $total) {
                    ServicesProcess::activation([
                        'id_services' => $ids,
                        'id_user'     => (int) Yii::app()->session['id_user'],
                        'id_method'   => (int) $_POST['ServicesUse']['id_method'],
                    ]);
                    $this->render('payservicelink', [
                        'model'   => $model,
                        'message' => 'Your services are actived!',
                    ]);

                    return;
                } else {
                    $total -= $modelServicesUse[0]->idUser->credit;
                }
            }

            if ($_POST['ServicesUse']['id_method'] < 1) {
                $model->addError('id_method', Yii::t('zii', 'Group no allow for agent users'));
            } else {

                if (isset($_GET['id_service_use'])) {
                    $link         = $_SERVER['HTTP_REFERER'] . "index.php/buyCredit/payServiceLink/?id_service_use=" . $_GET['id_service_use'];
                    $mail         = new Mail(Mail::$TYPE_SERVICES_PENDING, $modelServicesUse[0]->id_user);
                    $serviceNames = '';
                    foreach ($modelServicesUse as $key => $value) {
                        $serviceNames .= $value->idServices->name . ', ';
                    }

                    $mail->replaceInEmail(Mail::$SERVICE_NAME, $serviceNames);
                    $mail->replaceInEmail(Mail::$SERVICE_PRICE, $total);
                    $mail->replaceInEmail(Mail::$SERVICE_PENDING_URL, $link);
                    try {
                        @$mail->send();
                    } catch (Exception $e) {
                        //error SMTP
                    }
                }

                $modelMethodPay = Methodpay::model()->findByPk((int) $_POST['ServicesUse']['id_method']);
                $total          = $modelMethodPay->payment_method == 'Pagseguro' ? intval($total) : $total;

                $this->redirect(
                    [
                        'buyCredit/method',
                        'amount'    => $total,
                        'id_method' => (int) $_POST['ServicesUse']['id_method'],
                        'id_user'   => $modelServicesUse[0]->id_user,
                    ]
                );
            }
        }

        $modelMethodPay = Methodpay::model()->findAll(
            'id_user = :key AND active = 1',
            [':key' => $modelServicesUse[0]->idUser->id_user]
        );

        if ($modelServicesUse[0]->idUser->typepaid == 1) {
            $modelServicesUse[0]->idUser->credit = $modelServicesUse[0]->idUser->credit + $modelServicesUse[0]->idUser->creditlimit;
        }

        $this->render('payservicelink', [
            'model'            => $model,
            'modelMethodPay'   => $modelMethodPay,
            'modelServicesUse' => $modelServicesUse,
            'currency'         => Yii::app()->session['currency'],
        ]);
    }

    protected function getAuthoritativeServiceTotal($modelServicesUse)
    {
        $total = 0.0;

        foreach ($modelServicesUse as $modelServiceUse) {
            if (isset($modelServiceUse->idServices->price)) {
                $total += (float) $modelServiceUse->idServices->price;
            }
        }

        return $total;
    }


    protected function stripePayments() { return new StripePayment; }

    public function actionCreateCheckoutSessionStripe()
    {
        if (!Yii::app()->request->isPostRequest) {
            throw new CHttpException(405, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        $payments = $this->stripePayments();
        $user = User::model()->findByPk((int) Yii::app()->session['id_user']);
        if (!$user) {
            throw new CHttpException(403, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        $method = $payments->method($_POST['id_method'] ?? 0, null, $user->id_user, true);
        try {
            $session = $payments->checkout($method, $user, $_POST['amount'] ?? '', $this->config['global']['base_currency']);
            if (!isset($session->url) || !is_string($session->url) || parse_url($session->url, PHP_URL_SCHEME) !== 'https') {
                throw new Exception('Invalid Stripe Checkout URL');
            }
        } catch (CHttpException $e) { throw $e; }
        catch (Exception $e) {
            $payments->log('checkout_failed', ['method_id'=>$method->id]);
            throw new CHttpException(502, Yii::t('zii', 'Invalid request parameters. Check the submitted values.'));
        }
        header('Content-Type: application/json');
        echo json_encode(['id'=>$session->id, 'url'=>$session->url]);
    }

    public function actionStripSuccess()
    {
        $payments = $this->stripePayments();
        $result = 'error';
        try {
            $user = User::model()->findByPk((int) Yii::app()->session['id_user']);
            if (!$user) { throw new Exception('Stripe return requires customer session'); }
            $method = $payments->method($_GET['id_method'] ?? 0, $_GET['agent'] ?? null, $user->id_user);
            $session = $payments->retrieve($method, $_GET['session_id'] ?? '');
            if ($payments->credit($method, $session, $user->id)) { $result = 'success'; }
        } catch (Exception $e) {
            $payments->log('return_not_completed');
        }
        $this->render('stripe', ['result'=>$result]);
    }

    public function actionStripError()
    {
        $this->render('stripe', ['result'=>'error']);
    }
}
