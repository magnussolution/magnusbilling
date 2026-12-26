<?php

/**
 * Acoes do modulo "Did".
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
 * 24/09/2012
 */

class DidController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues    = ['idUser' => 'username', 'idServer' => 'name'];
    public $config;

    private $uploaddir;

    public $fieldsFkReport = [
        'id_user' => [
            'table'       => 'pkg_user',
            'pk'          => 'id',
            'fieldReport' => 'username',
        ],
    ];
    public $fieldsInvisibleAgent = [
        'id_user',
        'id_didgroup',
        'connection_sell',
        'minimal_time_buy',
        'buyrateinitblock',
        'buyrateincrement',
        'minimal_time_charge',
        'initblock',
        'increment',
        'charge_of',
        'id_server',
        'block_expression_1',
        'block_expression_2',
        'block_expression_3',
        'send_to_callback_1',
        'send_to_callback_2',
        'send_to_callback_3',
        'cbr',
        'cbr_ua',
        'cbr_total_try',
        'cbr_time_try',
        'cbr_em',
        'TimeOfDay_monFri',
        'TimeOfDay_sat',
        'TimeOfDay_sun',
        'workaudio',
        'noworkaudio',
        'fixrate',
        'buy_rate_1',
        'buy_rate_2',
        'buy_rate_3',
        'calllimit',
        'expression_1',
        'expression_2',
        'expression_3',
        'buy_rate_1',
        'buy_rate_2',
        'buy_rate_3',
        'selling_rate_1',
        'selling_rate_2',
        'selling_rate_3',
    ];

    public $fieldsInvisibleClient = [
        'id_user',
        'id_didgroup',
        'connection_sell',
        'minimal_time_buy',
        'buyrateinitblock',
        'buyrateincrement',
        'minimal_time_charge',
        'initblock',
        'increment',
        'charge_of',
        'id_server',
        'block_expression_1',
        'block_expression_2',
        'block_expression_3',
        'send_to_callback_1',
        'send_to_callback_2',
        'send_to_callback_3',
        'cbr',
        'cbr_ua',
        'cbr_total_try',
        'cbr_time_try',
        'cbr_em',
        'TimeOfDay_monFri',
        'TimeOfDay_sat',
        'TimeOfDay_sun',
        'workaudio',
        'noworkaudio',
        'fixrate',
        'buy_rate_1',
        'buy_rate_2',
        'buy_rate_3',
        'calllimit',
        'expression_1',
        'expression_2',
        'expression_3',
        'buy_rate_1',
        'buy_rate_2',
        'buy_rate_3',
        'selling_rate_1',
        'selling_rate_2',
        'selling_rate_3',
        'agent_client_rate_1',
        'agent_client_rate_2',
        'agent_client_rate_3',
    ];

    public $fieldsNotUpdateClient = [

        'did',
        'activated',
    ];

    public $fieldsNotUpdateAgent = [

        'did',
        'activated',
    ];

    public function init()
    {
        $this->uploaddir     = $this->magnusFilesDirectory . 'sounds/';
        $this->instanceModel = new Did;
        $this->abstractModel = Did::model();
        $this->titleReport   = Yii::t('zii', 'DID');

        if (Yii::app()->session['isClient']) {
            $this->attributeOrder = 't.id_user DESC';
        }
        parent::init();
    }

    public function extraFilterCustomAgent($filter)
    {

        //for agents add filter for show only numbers free
        $filter .= ' AND activated = 1 AND (reserved = 0  OR id_user IN (SELECT id FROM pkg_user WHERE id_user = ' . Yii::app()->session['id_user'] . '))';
        return $filter;
    }

    public function extraFilterCustomClient($filter)
    {

        //for agents add filter for show only numbers free
        $filter .= ' AND (id_user = ' . Yii::app()->session['id_user'] . ')';
        return $filter;
    }

    public function actionReadBuy()
    {
        $condition = 'reserved = 0 AND activated = 1';
        parent::actionRead($asJson = true, $condition);
    }

    public function actionBuyBulk()
    {
        $ids = $this->decodeDidPurchaseValue($_POST['ids'] ?? null);
        $this->buyDids(is_array($ids) ? $ids : [$ids], Yii::app()->session['id_user'], true);
    }

    public function actionBuy()
    {
        $id = $this->decodeDidPurchaseValue($_POST['id'] ?? null);
        $userId = isset($_POST['id_user'])
            ? $this->decodeDidPurchaseValue($_POST['id_user'])
            : Yii::app()->session['id_user'];
        $this->buyDids([$id], $userId, false);
    }

    private function decodeDidPurchaseValue($value)
    {
        return is_string($value) ? json_decode($value) : null;
    }

    private function buyDids($ids, $userId, $allowCreditLimit)
    {
        $success = false;
        try {
            $userId = $this->validateDidPurchaseId($userId);
            if (! $ids) {
                throw new DomainException('Invalid request parameters. Check the submitted values.');
            }
            $ids = array_unique(array_map([$this, 'validateDidPurchaseId'], $ids));
            sort($ids, SORT_NUMERIC);
            $this->reserveDids($ids, $userId, $allowCreditLimit);
            $success = true;
            $message = 'The DID has been activated for you.';
        } catch (DomainException $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            Yii::log('DID purchase failed: ' . get_class($e), 'error');
            $message = 'Disallowed action';
        }

        echo json_encode([
            $this->nameSuccess => $success,
            $this->nameMsg     => Yii::t('zii', $message),
        ]);
    }

    private function validateDidPurchaseId($id)
    {
        if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
            || (int) $id < 1 || (int) $id > 2147483647) {
            throw new DomainException('Invalid request parameters. Check the submitted values.');
        }
        return (int) $id;
    }

    private function reserveDids($ids, $userId, $allowCreditLimit)
    {
        $db = Yii::app()->db;
        $transaction = $db->beginTransaction();
        $refills = [];
        $confirmations = [];
        try {
            // Both entry points lock the beneficiary before locking DIDs in ascending ID order.
            $user = $this->findAuthorizedDidPurchaseUser($userId);
            if (! $user || (int) $user->id_user > 1 || (! $allowCreditLimit && (int) $user->id_user !== 1)) {
                throw new DomainException('Not allowed');
            }

            $criteria = new CDbCriteria();
            $criteria->addInCondition('id', $ids);
            $sql = 'SELECT * FROM pkg_did WHERE ' . $criteria->condition . ' ORDER BY id';
            if ($db->driverName === 'mysql') {
                $sql .= ' FOR UPDATE';
            }
            $dids = Did::model()->findAllBySql($sql, $criteria->params);
            if (count($dids) !== count($ids)) {
                throw new DomainException('Record not found.');
            }

            $total = 0;
            foreach ($dids as $did) {
                if ((int) $did->reserved !== 0 || (int) $did->activated !== 1) {
                    throw new DomainException('Disallowed action');
                }
                if ($did->fixrate < 0 || $did->connection_charge < 0) {
                    throw new DomainException('Disallowed action');
                }
                $total += round($did->fixrate + $did->connection_charge, 5);
            }
            $available = (float) $user->credit;
            if ($allowCreditLimit && (int) $user->typepaid === 1) {
                $available += $user->creditlimit;
            }
            if (round($total, 5) > round($available, 5)) {
                throw new DomainException('You not have enough credit to buy the DID');
            }

            $sip = Sip::model()->find('id_user = :user', [':user' => $userId]);
            if (! $sip) {
                throw new DomainException('Record not found.');
            }

            foreach ($dids as $did) {
                if (! $did->saveAttributes(['id_user' => $userId, 'reserved' => 1])) {
                    throw new RuntimeException('DID reservation failed');
                }

                $use = new DidUse();
                $use->id_user = $userId;
                $use->id_did = $did->id;
                $use->status = 1;
                $use->month_payed = 1;

                $destination = new Diddestination();
                $destination->id_user = $userId;
                $destination->id_did = $did->id;
                $destination->id_sip = $sip->id;
                $destination->destination = '';
                $destination->priority = 1;
                $destination->voip_call = 1;
                if (! $use->save() || ! $destination->save()) {
                    throw new RuntimeException('DID use or destination could not be saved');
                }

                $charges = [
                    'Monthly payment DID' => $did->fixrate,
                    'Activation DID'      => $did->connection_charge,
                ];
                foreach ($charges as $label => $amount) {
                    if ($amount <= 0) {
                        continue;
                    }
                    $description = Yii::t('zii', $label) . ' ' . $did->did;
                    $refill = new Refill();
                    $refill->id_user = $userId;
                    $refill->credit = -$amount;
                    $refill->description = $description;
                    $refill->payment = 1;
                    if (! $refill->save()) {
                        throw new RuntimeException('DID charge could not be saved');
                    }
                    $db->createCommand('UPDATE pkg_user SET credit = COALESCE(credit, 0) - :amount WHERE id = :id')
                        ->execute([':amount' => $amount, ':id' => $userId]);
                    $refills[] = [$refill, $description];
                }

                if ($did->fixrate > 0 || $did->connection_charge > 0) {
                    $user->refresh();
                    $confirmations[] = [$did, $user->credit];
                }
            }
            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->active) {
                $transaction->rollBack();
            }
            throw $e;
        }

        foreach ($refills as [$refill, $description]) {
            UserCreditManager::notifyConfirmedPayment($refill, $description);
        }
        foreach ($confirmations as [$did, $balance]) {
            try {
                $mail = new Mail(Mail::$TYPE_DID_CONFIRMATION, $userId);
                $mail->replaceInEmail(Mail::$BALANCE_REMAINING_KEY, $balance);
                $mail->replaceInEmail(Mail::$DID_NUMBER_KEY, $did->did);
                $mail->replaceInEmail(Mail::$DID_COST_KEY, '-' . $did->fixrate);
                $mail->send();
            } catch (Throwable $e) {
                Yii::log('DID confirmation email failed for DID ' . $did->id, 'error');
            }
        }
    }

    protected function findAuthorizedDidPurchaseUser($idUser)
    {
        $condition = 't.id = :purchaseUserId';
        $params    = [':purchaseUserId' => (int) $idUser];

        if (Yii::app()->session['isClient']) {
            $condition .= ' AND t.id = :authenticatedUser';
            $params[':authenticatedUser'] = (int) Yii::app()->session['id_user'];
        } elseif (Yii::app()->session['isAgent']) {
            $condition .= ' AND (t.id = :authenticatedAgent OR t.id_user = :authenticatedAgent)';
            $params[':authenticatedAgent'] = (int) Yii::app()->session['id_user'];
        } elseif (Yii::app()->session['isAdmin']) {
            if (Yii::app()->session['adminLimitUsers'] == true) {
                $condition .= ' AND t.id_group IN ('
                    . 'SELECT gug.id_group FROM pkg_group_user_group gug '
                    . 'WHERE gug.id_group_user = :authenticatedGroup)';
                $params[':authenticatedGroup'] = (int) Yii::app()->session['id_group'];
            }
        } else {
            $condition .= ' AND 1 = 0';
        }

        $sql = 'SELECT t.* FROM pkg_user t WHERE ' . $condition;
        if (Yii::app()->db->driverName === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        return User::model()->findBySql($sql, $params);
    }

    public function actionRead($asJson = true, $condition = null)
    {
        //altera o sort se for a coluna username.
        if (isset($_GET['sort']) && $_GET['sort'] === 'username') {
            $_GET['sort'] = 'id_user';
        }

        parent::actionRead($asJson = true, $condition = null);
    }

    public function beforeSave($values)
    {
        if (isset($_FILES["workaudio"]) && strlen($_FILES["workaudio"]["name"]) > 1) {
            $data                = explode('.', $_FILES["workaudio"]["name"]);
            $typefile            = array_pop($data);
            $values['workaudio'] = "idDidAudioProWork_" . $values['id'] . '.' . $typefile;
        }

        if (isset($_FILES["noworkaudio"]) && strlen($_FILES["noworkaudio"]["name"]) > 1) {
            $data                  = explode('.', $_FILES["noworkaudio"]["name"]);
            $typefile              = array_pop($data);
            $values['noworkaudio'] = "idDidAudioProNoWork_" . $values['id'] . '.' . $typefile;
        }

        return $values;
    }

    public function afterSave($model, $values)
    {

        if (isset($_FILES["workaudio"]) && strlen($_FILES["workaudio"]["name"]) > 1) {
            if (file_exists($this->uploaddir . 'idDidAudioProWork_' . $model->id . '.wav')) {
                unlink($this->uploaddir . 'idDidAudioProWork_' . $model->id . '.wav');
            }
            $typefile = Util::validExtension($_FILES['workaudio']['tmp_name'], $_FILES["workaudio"]["name"], ['gsm', 'wav']);
            $uploadfile = $this->uploaddir . 'idDidAudioProWork_' . $model->id . '.' . $typefile;
            move_uploaded_file($_FILES["workaudio"]["tmp_name"], $uploadfile);
        }
        if (isset($_FILES["noworkaudio"]) && strlen($_FILES["noworkaudio"]["name"]) > 1) {
            if (file_exists($this->uploaddir . 'idDidAudioProNoWork_' . $model->id . '.wav')) {
                unlink($this->uploaddir . 'idDidAudioProNoWork_' . $model->id . '.wav');
            }
            $typefile = Util::validExtension($_FILES['noworkaudio']['tmp_name'], $_FILES["noworkaudio"]["name"], ['gsm', 'wav']);
            $uploadfile = $this->uploaddir . 'idDidAudioProNoWork_' . $model->id . '.' . $typefile;
            move_uploaded_file($_FILES["noworkaudio"]["tmp_name"], $uploadfile);
        }

        if ($this->isNewRecord && preg_match('/\-/', $model->did)) {
            $interval = preg_split('/\-/', $model->did);
            if (strlen($interval[0]) == strlen($interval[1]) && $interval[1] > $interval[0]) {
                for ($i = $interval[0]; $i <= $interval[1]; $i++) {
                    if ($i == $interval[0]) {
                        $model->did = $interval[0];
                        try {
                            $model->save();
                        } catch (Exception $e) {
                            Did::model()->deleteByPk((int) $model->id);
                        }
                    } else {
                        $modelDid             = new Did;
                        $modelDid->attributes = $values;
                        $modelDid->did        = $i;
                        try {
                            $modelDid->save();
                        } catch (Exception $e) {
                            //
                        }
                    }
                }
            }
        }
    }

    public function actionLiberar()
    {
        $this->checkActionAccess([], $this->instanceModel->getModule(), 'canUpdate');

        if (isset($_POST['ids']) || isset($_POST['filter'])) {

            if (isset($_POST['filter'])) {
                if (! Yii::app()->session['isAdmin']) {
                    echo json_encode([
                        $this->nameSuccess => false,
                        $this->nameMsg     => 'You only can release all DIDs as admin',
                    ]);
                    exit;
                }
                $ids = $this->updateGetIdsFromFilter($this->abstractModel->primaryKey(), $_POST['filter']);
            } else {
                $ids = json_decode($_POST['ids']);
            }

            if (! is_array($ids)) {
                echo json_encode([
                    $this->nameSuccess => false,
                    $this->nameMsg     => 'Did not selected',
                ]);
                return;
            }

            $authorizedDids = [];
            foreach ($ids as $key => $id) {
                $modelDid = $this->findAuthorizedDidForRelease((int) $id);
                if (! isset($modelDid->id)) {
                    header('HTTP/1.0 404 Not Found');
                    echo json_encode([
                        $this->nameSuccess => false,
                        $this->nameMsg     => $this->msgRecordNotFound,
                    ]);
                    return;
                }
                $authorizedDids[(int) $modelDid->id] = $modelDid;

                if (isset($modelDid->id) && isset($modelDid->idUser->did_days) && $modelDid->idUser->did_days > 0) {
                    $didUse = DidUse::model()->find('id_did = :key AND releasedate = :key1 AND status = 1', [
                        'key'   => $id,
                        ':key1' => '0000-00-00 00:00:00',
                    ]);

                    $date = date('Y-m-d', strtotime($didUse->reservationdate . " + " . $modelDid->idUser->did_days . " day"));

                    if ($date > date('Y-m-d')) {
                        echo json_encode([
                            $this->nameSuccess => false,
                            $this->nameMsg     => 'DID ' . $modelDid->did . '. Clients are requested to hold the DID for at least ' . $modelDid->idUser->did_days . ' days before deleting the DID as per carrier policy to avoid spamming fresh DIDs. Thank you',
                        ]);
                        exit;
                    }
                }
            }

            foreach ($ids as $key => $id) {
                $modelDid = $authorizedDids[(int) $id];
                if ($modelDid->reserved == 1 && $modelDid->id_user > 0) {
                    Did::model()->updateByPk(
                        $id,
                        [
                            'reserved' => 0,
                            'id_user'  => null,
                        ]
                    );

                    Diddestination::model()->deleteAll("id_did = :key", [':key' => $id]);

                    $didUse = DidUse::model()->find('id_did = :key AND releasedate = :key1 AND status = 1', [
                        'key'   => $id,
                        ':key1' => '0000-00-00 00:00:00',
                    ]);

                    if (isset($didUse->id)) {

                        $modelDidHistory                  = new DidHistory();
                        $modelDidHistory->username        = $didUse->idUser->username;
                        $modelDidHistory->did             = $modelDid->did;
                        $modelDidHistory->releasedate     = date('Y-m-d H:i:s');
                        $modelDidHistory->reservationdate = $didUse->reservationdate;
                        $modelDidHistory->month_payed     = $didUse->month_payed;
                        $modelDidHistory->description     = $didUse->idDid->description;
                        try {
                            $modelDidHistory->save();
                        } catch (Exception $e) {
                        }
                    }

                    DidUse::model()->updateAll(
                        [
                            'releasedate' => date('Y-m-d H:i:s'),
                            'status'      => 0,
                        ],
                        'id_did = :key AND releasedate = :key1 AND status = 1',
                        [
                            ':key'  => $id,
                            ':key1' => '0000-00-00 00:00:00',
                        ]
                    );

                    $info    = 'DID ' . $modelDid->did . ' was released User: ' . Yii::app()->session['username'] . ' IP: ' . $_SERVER['REMOTE_ADDR'];
                    Yii::log($info, 'error');
                    MagnusLog::insertLOG(1, $info);
                }
            }

            echo json_encode([
                $this->nameSuccess => true,
                $this->nameMsg     => $this->msgSuccess,
            ]);
        } else {
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => 'Did not selected',
            ]);
        }
    }

    protected function findAuthorizedDidForRelease($idDid)
    {
        $condition = 't.id = :releaseDidId';
        $params    = [':releaseDidId' => (int) $idDid];

        if (Yii::app()->session['isClient']) {
            $condition .= ' AND t.id_user = :authenticatedUser';
            $params[':authenticatedUser'] = (int) Yii::app()->session['id_user'];
        } elseif (Yii::app()->session['isAgent']) {
            $condition .= ' AND t.id_user IN ('
                . 'SELECT id FROM pkg_user WHERE id = :authenticatedAgent OR id_user = :authenticatedAgent)';
            $params[':authenticatedAgent'] = (int) Yii::app()->session['id_user'];
        } elseif (Yii::app()->session['isAdmin']) {
            if (Yii::app()->session['adminLimitUsers'] == true) {
                $condition .= ' AND t.id_user IN ('
                    . 'SELECT id FROM pkg_user WHERE id_group IN ('
                    . 'SELECT gug.id_group FROM pkg_group_user_group gug '
                    . 'WHERE gug.id_group_user = :authenticatedGroup))';
                $params[':authenticatedGroup'] = (int) Yii::app()->session['id_group'];
            }
        } else {
            $condition .= ' AND 1 = 0';
        }

        return Did::model()->find([
            'condition' => $condition,
            'params'    => $params,
        ]);
    }

    public function beforeDestroy($values)
    {
        $ids = [];

        if (isset($_POST['filter']) && strlen($_POST['filter']) > 0 && Yii::app()->session['isAdmin']) {
            $ids = $this->updateGetIdsFromFilter($this->abstractModel->primaryKey(), $_POST['filter']);
        } else if (is_array($values)) {
            if (isset($values['id'])) {
                $ids[] = $values['id'];
            } else {
                foreach ($values as $value) {
                    if (is_array($value) && isset($value['id'])) {
                        $ids[] = $value['id'];
                    } else if (is_numeric($value)) {
                        $ids[] = $value;
                    }
                }
            }
        } else if (is_numeric($values)) {
            $ids[] = $values;
        }

        foreach (array_unique($ids) as $id) {
            $modelDid = Did::model()->findByPk((int) $id);
            if (isset($modelDid->id) && $modelDid->reserved == 0) {
                CallSummaryMonthDid::model()->deleteAll("id_did = :key", [':key' => $modelDid->id]);
                DidUse::model()->deleteAll("id_did = :key", [':key' => $modelDid->id]);
            }
        }

        return $values;
    }
}
