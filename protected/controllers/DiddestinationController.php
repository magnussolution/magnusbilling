<?php

/**
 * Acoes do modulo "Diddestination".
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

class DiddestinationController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues    = [
        'idUser'  => 'username',
        'idDid'   => 'did',
        'idIaAgent' => 'name',
        'idIvr'   => 'name',
        'idQueue' => 'name',
        'idSip'   => 'name',
    ];

    public $fieldsFkReport = [
        'id_user' => [
            'table'       => 'pkg_user',
            'pk'          => 'id',
            'fieldReport' => 'username',
        ],
        'id_ivr'  => [
            'table'       => 'pkg_ivr',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],
        'id_queue' => [
            'table'       => 'pkg_queue',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],
        'id_sip'  => [
            'table'       => 'pkg_sip',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],

    ];

    public $fieldsInvisibleClient = [
        'id_user',
        'idUserusername',
    ];

    public function init()
    {
        $this->instanceModel = new Diddestination;
        $this->abstractModel = Diddestination::model();
        $this->titleReport   = Yii::t('zii', 'DID Destination');
        parent::init();
    }

    public function actionImportFromCsv()
    {
        // CSV loads directly into the table without running beforeSave.
        if (! Yii::app()->session['isAdmin']) {
            $this->sendError('Access denied.', [], 403);
            return;
        }
        parent::actionImportFromCsv();
    }

    public function beforeSave($values)
    {

        $current = null;
        if (! $this->isNewRecord) {
            $current = Diddestination::model()->findByPk((int) $values['id']);
            if (! isset($current->id)) {
                $this->sendError('Invalid or unauthorized record.');
            }
        } else {
            // Apply the same default that will be persisted before checking the destination.
            $values['voip_call'] = isset($values['voip_call']) ? $values['voip_call'] : 1;
        }

        // Type 10 contains executable Asterisk dialplan, including on partial updates.
        if (! Yii::app()->session['isAdmin']) {
            $type = $values['voip_call'] ?? $current->voip_call;
            if (
                ($current !== null && (int) $current->voip_call === 10)
                || ! is_scalar($type) || ! preg_match('/^[0-9]+$/D', (string) $type)
                || (int) $type === 10
                || (isset($values['context']) && $values['context'] !== '')
            ) {
                $this->sendError('Access denied.', [], 403);
            }
            unset($values['context']);
        }

        if (Yii::app()->session['isClient']) {
            $userId = (int) Yii::app()->session['id_user'];
            $didId = array_key_exists('id_did', $values)
                ? $values['id_did'] : ($current !== null ? $current->id_did : null);
            if (
                $userId <= 0 || ! is_scalar($didId)
                || ($current !== null && (int) $current->id_user !== $userId)
            ) {
                $this->sendError('Invalid or unauthorized record.');
            }
            $did = Did::model()->findByPk((int) $didId);
            // Unassigned, unreserved DIDs can still be purchased through this flow.
            $available = $this->isNewRecord && isset($did->id)
                && $did->id_user == null && $did->reserved == 0;
            if (! isset($did->id) || ((int) $did->id_user !== $userId && ! $available)) {
                $this->sendError('Invalid or unauthorized record.');
            }
            $values['id_user'] = $userId;
        }

        $this->checkRelation($values);

        if ($this->isNewRecord) {

            $did       = Did::model()->findByPk((int) $values['id_did']);
            $modelUser = User::model()->findByPk((int) $values['id_user']);

            if (isset($modelUser->idGroup->idUserType->id) && $modelUser->idGroup->idUserType->id != 3) {
                echo json_encode([
                    'success' => false,
                    'rows'    => '[]',
                    'errors'  => Yii::t('zii', 'You only can set DID to CLIENTS'),
                ]);
                exit;
            }

            if ($did->reserved == 0) {
                $priceDid = $did->connection_charge + $did->fixrate;

                $modelUser->credit = $modelUser->credit + $modelUser->creditlimit;
                if ($modelUser->credit < $priceDid) {
                    echo json_encode([
                        'success' => false,
                        'rows'    => '[]',
                        'errors'  => Yii::t('zii', 'Customer not have credit for buy DID') . ' - ' . $did->did,
                    ]);
                    exit;
                }
            }
        }

        return $values;
    }

    public function checkRelation($values)
    {
        if ($this->isNewRecord) {

            switch ($values['voip_call']) {
                case '1':
                    $model = Sip::model()->findByPk((int) $values['id_sip']);
                    $name  = 'SIP ACCOUNT';
                    break;
                case '2':
                    $model = Ivr::model()->findByPk((int) $values['id_ivr']);
                    $name  = 'IVR';
                    break;
                case '7':
                    $model = Queue::model()->findByPk((int) $values['id_queue']);
                    $name  = 'QUEUE';
                    break;
                case '12':
                    $agent = Iaagent::model()->findByPk(isset($values['id_ia_agent']) ? (int) $values['id_ia_agent'] : 0);
                    $did   = Did::model()->findByPk(isset($values['id_did']) ? (int) $values['id_did'] : 0);
                    if (
                        ! isset($agent->id) || ! isset($did->id) || (int) $agent->activated !== 1
                        || (int) $agent->id_user !== (int) $values['id_user']
                        || (int) $agent->id_user !== (int) $did->id_user
                    ) {
                        $this->sendError('Select an active AI agent owned by the DID owner.');
                    }
                    break;
            }

            if (isset($name) && (! isset($model->id_user) || $values['id_user'] != $model->id_user)) {
                $this->sendError('Invalid or unauthorized record.');
            }
        } else {

            $modelDiddestination = Diddestination::model()->findByPk((int) $values['id']);

            $id_user = $modelDiddestination->id_user;

            $voip_call = isset($values['voip_call']) ? $values['voip_call'] : $modelDiddestination->voip_call;

            switch ($voip_call) {
                case '1':
                    $id_sip = isset($values['id_sip']) ? $values['id_sip'] : $modelDiddestination->id_sip;
                    $model  = Sip::model()->findByPk((int) $id_sip);
                    $name   = 'SIP ACCOUNT';
                    break;
                case '2':
                    $id_ivr = isset($values['id_ivr']) ? $values['id_ivr'] : $modelDiddestination->id_ivr;
                    $model  = Ivr::model()->findByPk((int) $id_ivr);
                    $name   = 'IVR';
                    break;
                case '7':
                    $id_queue = isset($values['id_queue']) ? $values['id_queue'] : $modelDiddestination->id_queue;
                    $model    = Queue::model()->findByPk((int) $id_queue);
                    $name     = 'QUEUE';
                    break;
                case '12':
                    $idAgent = isset($values['id_ia_agent']) ? (int) $values['id_ia_agent'] : (int) $modelDiddestination->id_ia_agent;
                    $idDid   = isset($values['id_did']) ? (int) $values['id_did'] : (int) $modelDiddestination->id_did;
                    $agent   = Iaagent::model()->findByPk($idAgent);
                    $did     = Did::model()->findByPk($idDid);
                    if (
                        ! isset($agent->id) || ! isset($did->id) || (int) $agent->activated !== 1
                        || (int) $agent->id_user !== (int) $id_user
                        || (int) $agent->id_user !== (int) $did->id_user
                    ) {
                        $this->sendError('Select an active AI agent owned by the DID owner.');
                    }
                    break;
            }

            if (isset($name) && (! isset($model->id_user) || $id_user != $model->id_user)) {
                $this->sendError('Invalid or unauthorized record.');
            }
        }
    }

    public function actionbulkdestinatintion()
    {
        $module = $this->instanceModel->getModule();
        $this->checkActionAccess([], $module, 'canCreate');
        $this->checkActionAccess([], $module, 'canUpdate');

        if (! Yii::app()->session['isAdmin']) {
            header('HTTP/1.0 403 Forbidden');
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => Yii::t('zii', 'Not allowed'),
            ]);
            return;
        }

        $this->isNewRecord = true;
        $values            = $this->getAttributesRequest();

        $id_user   = isset($values['id_user']) ? (int) $values['id_user'] : 0;
        $modelUser = $id_user > 0 ? $this->findAuthorizedBulkDestinationUser($id_user) : null;
        if (! isset($modelUser->id)) {
            header('HTTP/1.0 404 Not Found');
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => $this->msgRecordNotFound,
            ]);
            return;
        }

        $values['id_user'] = $id_user = (int) $modelUser->id;

        $bulkFilters = isset($values['filters']) && is_string($values['filters'])
            ? json_decode($values['filters'])
            : null;
        if (! $this->hasOnlyAllowedBulkDidFilters($bulkFilters)) {
            header('HTTP/1.0 400 Bad Request');
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => 'Invalid DID filter',
            ]);
            return;
        }

        $_GET['filter'] = $values['filters'];

        $this->setfilter($_GET);

        $modelDid = $this->findAuthorizedDidsForBulkDestination($this->filter, $this->paramsFilter);

        foreach ($modelDid as $key => $did) {

            $values['id_did'] = $did->id;
            $destination      = preg_replace('/\{DID\}/', $did->did, $values['destination']);

            if ($did->id_user == null && $did->reserved == 0) {

                //isnewDID

                $modelDiddestination            = new Diddestination();
                $modelDiddestination->id_did    = $did->id;
                $modelDiddestination->id_user   = $id_user;
                $modelDiddestination->voip_call = $values['voip_call'];
                $modelDiddestination->priority  = 1;
                if (strlen($values['destination']) && $values['destination'] != 'undefined') {
                    $modelDiddestination->destination = $destination;
                }
                if (strlen($values['id_ivr']) && $values['id_ivr'] != 'undefined') {
                    $modelDiddestination->id_ivr = $values['id_ivr'];
                }

                if (strlen($values['id_queue']) && $values['id_queue'] != 'undefined') {
                    $modelDiddestination->id_queue = $values['id_queue'];
                }

                if (strlen($values['id_sip']) && $values['id_sip'] != 'undefined') {
                    $modelDiddestination->id_sip = $values['id_sip'];
                }

                if (strlen($values['context']) && $values['context'] != 'undefined') {
                    $modelDiddestination->context = $values['context'];
                }
                if (! strlen($values['destination'])) {
                    $modelDiddestination->destination = '';
                }

                $values = $this->beforeSave($values);

                $modelDiddestination->save();

                $this->afterSave($modelDiddestination, $values);
            } else {
                //update destination

                $modelDiddestination = Diddestination::model()->find('id_did = :key', [':key' => $did->id]);

                if (isset($modelDiddestination)) {
                    if ($modelDiddestination->id_user == $id_user) {
                        //update destination
                        $modelDiddestination->voip_call = $values['voip_call'];
                        if (strlen($values['destination']) && $values['destination'] != 'undefined') {
                            $modelDiddestination->destination = $destination;
                        }
                        if (strlen($values['id_ivr']) && $values['id_ivr'] != 'undefined') {
                            $modelDiddestination->id_ivr = $values['id_ivr'];
                        }

                        if (strlen($values['id_queue']) && $values['id_queue'] != 'undefined') {
                            $modelDiddestination->id_queue = $values['id_queue'];
                        }

                        if (strlen($values['id_sip']) && $values['id_sip'] != 'undefined') {
                            $modelDiddestination->id_sip = $values['id_sip'];
                        }

                        if (strlen($values['context']) && $values['context'] != 'undefined') {
                            $modelDiddestination->context = $values['context'];
                        }

                        if (! strlen($values['destination'])) {
                            $modelDiddestination->destination = '';
                        }

                        $values = $this->beforeSave($values);
                        $modelDiddestination->save();
                    } else {
                        continue;
                    }
                }
            }
        }

        echo json_encode([
            $this->nameSuccess => $this->success,
            $this->nameMsg     => $this->msg,
        ]);
    }

    protected function hasOnlyAllowedBulkDidFilters($filters)
    {
        if (! is_array($filters) || count($filters) === 0) {
            return false;
        }

        $metadata = Did::model()->getMetaData();
        if (! isset($metadata->columns) || ! is_array($metadata->columns)) {
            return false;
        }

        $allowedFields = array_fill_keys(array_keys($metadata->columns), true);
        $allowedRelationFields = ['idUser.username' => true];

        foreach ($filters as $filter) {
            if (
                ! is_object($filter)
                || ! isset($filter->type)
                || ! isset($filter->field)
                || ! is_string($filter->field)
            ) {
                return false;
            }

            $field = trim($filter->field);
            if (! isset($allowedFields[$field]) && ! isset($allowedRelationFields[$field])) {
                return false;
            }
        }

        return true;
    }

    protected function findAuthorizedBulkDestinationUser($idUser)
    {
        $condition = 't.id = :bulkDestinationUserId';
        $params    = [':bulkDestinationUserId' => (int) $idUser];

        if (! Yii::app()->session['isAdmin']) {
            $condition .= ' AND 1 = 0';
        } elseif (Yii::app()->session['adminLimitUsers'] == true) {
            $condition .= ' AND t.id_group IN ('
                . 'SELECT gug.id_group FROM pkg_group_user_group gug '
                . 'WHERE gug.id_group_user = :bulkDestinationAdminGroup)';
            $params[':bulkDestinationAdminGroup'] = (int) Yii::app()->session['id_group'];
        }

        return User::model()->find([
            'condition' => $condition,
            'params'    => $params,
        ]);
    }

    protected function findAuthorizedDidsForBulkDestination($condition, $params = [])
    {
        if (! Yii::app()->session['isAdmin']) {
            return [];
        }

        $candidates = Did::model()->findAll([
            'condition' => $condition,
            'params'    => $params,
        ]);

        if (Yii::app()->session['adminLimitUsers'] != true) {
            return $candidates;
        }

        $candidateIds = array_map(function ($candidate) {
            return (int) $candidate->id;
        }, $candidates);
        if (count($candidateIds) === 0) {
            return [];
        }

        $criteria = new CDbCriteria();
        $criteria->addInCondition('t.id', $candidateIds);
        $criteria->addCondition(
            't.id_user IN (SELECT id FROM pkg_user WHERE id_group IN ('
                . 'SELECT gug.id_group FROM pkg_group_user_group gug '
                . 'WHERE gug.id_group_user = :bulkDestinationDidAdminGroup))'
        );
        $criteria->params[':bulkDestinationDidAdminGroup'] = (int) Yii::app()->session['id_group'];

        return Did::model()->findAll($criteria);
    }

    public function afterSave($model, $values)
    {
        if (Yii::app()->session['isAdmin']) {
            AsteriskAccess::instance()->writeDidContext();
        }

        if ($this->isNewRecord) {
            $modelDid = Did::model()->findByPk((int) $model->id_did);

            if ($modelDid->id_user == null && $modelDid->reserved == 0) //se for ativaçao adicionar o pagamento e cobrar
            {
                $modelDid->reserved = 1;
                $modelDid->id_user  = $model->id_user;
                $modelDid->save();

                //discount credit of customer
                $priceDid = $modelDid->connection_charge + $modelDid->fixrate;

                if ($priceDid > 0) // se tiver custo
                {

                    $modelUser = User::model()->findByPk((int) $model->id_user);

                    if ($modelUser->id_user == 1) //se for cliente do master
                    {
                        //adiciona a recarga e pagamento do custo de ativaçao
                        if ($modelDid->connection_charge > 0) {
                            UserCreditManager::releaseUserCredit(
                                $model->id_user,
                                $modelDid->connection_charge,
                                Yii::t('zii', 'Activation DID') . '' . $modelDid->did,
                                0
                            );
                        }

                        UserCreditManager::releaseUserCredit(
                            $model->id_user,
                            $modelDid->fixrate,
                            Yii::t('zii', 'Monthly payment DID') . '' . $modelDid->did,
                            0
                        );

                        $mail = new Mail(Mail::$TYPE_DID_CONFIRMATION, $model->id_user);
                        $mail->replaceInEmail(Mail::$BALANCE_REMAINING_KEY, $modelUser->credit);
                        $mail->replaceInEmail(Mail::$DID_NUMBER_KEY, $modelDid->did);
                        $mail->replaceInEmail(Mail::$DID_COST_KEY, '-' . $modelDid->fixrate);
                        $mail->send();
                    } else {
                        //charge the agent
                        $modelUser         = User::model()->findByPk((int) $modelUser->id_user);
                        $modelUser->credit = $modelUser->credit - $priceDid;
                        $modelUser->save();
                    }
                }

                //adiciona a recarga e pagamento
                $use              = new DidUse;
                $use->id_user     = $model->id_user;
                $use->id_did      = $model->id_did;
                $use->status      = 1;
                $use->month_payed = 1;
                $use->save();

                if (isset($mail)) {
                    $sendAdmin = $this->config['global ']['admin_received_email'] == 1 ? $mail->send($this->config['global ']['admin_email']) : null;
                }
            }
        }
        return;
    }

    public function afterDestroy($values)
    {
        return;
    }
}
