<?php

/**
 * Actions of module "User".
 *
 * MagnusBilling <info@magnusbilling.com>
 * 15/04/2013
 */

class UserController extends Controller
{

    const MAX_BULK_USERS = 1000;

    public $attributeOrder = 't.credit DESC';
    public $titleReport    = 'User';
    public $subTitleReport = 'User';

    public $extraValues   = ['idGroup' => 'name,id_user_type', 'idPlan' => 'name', 'idUser' => 'username'];
    public $nameFkRelated = 'idUser';

    public $fieldsFkReport = [
        'id_group' => [
            'table'       => 'pkg_group_user',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],
        'id_plan'  => [
            'table'       => 'pkg_plan',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],
        'id_user'  => [
            'table'       => 'pkg_user',
            'pk'          => 'id',
            'fieldReport' => 'username',
        ],
    ];

    public $fieldsInvisibleClient = [
        'active_paypal',
        'boleto',
        'boleto_day',
        'callshop',
        'creditlimit',
        'currency',
        'description',
        'enableexpire',
        'expirationdate',
        'expiredays',
        'firstusedate',
        'id_group',
        'idGroupname',
        'id_user',
        'idAgentlogin',
        'creationdate',
        'lastuse',
        'typepaid',
        'loginkey',
        'last_notification',
        'restriction',
        'plan_day',
        'idGroupid_user_type',
        'idPlanname',
        'calllimit',
        'inbound_call_limit',
        'active'
    ];

    public $fieldsInvisibleAgent = [
        'id_group',
        'idGroupname',
        'enableexpire',
        'expirationdate',
        'loginkey',
    ];

    public $fieldsNotUpdateClient = [
        'credit',
        'id_plan',
        'id_user',
        'id_group_agent',
        'id_offer',
        'typepaid',
        'creditlimit',
        'calllimit',
        'restriction',
        'restriction_use',
    ];

    public $fieldsNotUpdateAgent = [
        'credit',
        'typepaid',
        'creditlimit',
        'id_user',
        'id_group_agent',
        'restriction',
        'restriction_use',
    ];

    public function init()
    {
        $this->instanceModel = new User;
        $this->abstractModel = User::model();
        parent::init();
    }

    public function applyFilterToLimitedAdmin()
    {
        if (Yii::app()->session['user_type'] == 1 && Yii::app()->session['adminLimitUsers'] == true) {
            $this->filter .= " AND t.id_group IN (SELECT gug.id_group
                                FROM pkg_group_user_group gug
                                WHERE gug.id_group_user = :idgA0)";
            $this->paramsFilter['idgA0'] = Yii::app()->session['id_group'];
        }
    }

    public function checkAgentEdit($values)
    {
        //not allow agent edit his account.
        if (Yii::app()->session['isAgent'] && ! $this->isNewRecord && Yii::app()->session['id_user'] == $values['id']) {
            echo json_encode([
                'success' => false,
                'rows'    => [],
                'errors'  => Yii::t('zii', 'You cannot EDIT your account.'),
            ]);
            exit();
        }
    }
    public function afterDestroy($values)
    {
        AsteriskAccess::instance()->generateSipPeers();

        return;
    }

    public function beforeDestroy($values)
    {
        $this->checkAdminPermissionAction($values, 'd');
        $this->checkAgentEdit($values);
        return $values;
    }

    public function beforeUpdateAll($values, $ids)
    {
        $this->checkAgentPlan($values);
        if (isset($values['id_group'])) {
            if (! is_scalar($values['id_group']) || ! preg_match('/\A[1-9][0-9]*\z/', (string) $values['id_group'])) {
                $this->sendError('Invalid or unauthorized record.', [], 400);
            }
            if (Yii::app()->session['isAdmin'] && Yii::app()->session['adminLimitUsers']
                && ! GroupUserGroup::model()->exists('id_group_user = :admin AND id_group = :group', [
                    ':admin' => Yii::app()->session['id_group'], ':group' => $values['id_group'],
                ])
            ) {
                $this->sendError('Invalid or unauthorized record.', [], 403);
            }
            // Check the destination group as well as each account's existing group.
            $wasNew = $this->isNewRecord;
            $this->isNewRecord = true;
            try {
                $this->checkAdminPermissionAction($values, 'u');
            } finally {
                $this->isNewRecord = $wasNew;
            }
        }
        return parent::beforeUpdateAll($values, $ids);
    }

    private function checkAgentPlan($values)
    {
        if (Yii::app()->session['isAgent'] && array_key_exists('id_plan', $values)) {
            $plan = $values['id_plan'];
            if ((! is_string($plan) && ! is_int($plan)) || ! preg_match('/\A[1-9][0-9]*\z/', (string) $plan)
                || ! Plan::model()->exists('id = :plan AND id_user = :agent', [
                    ':plan' => $plan,
                    ':agent' => Yii::app()->session['id_user'],
                ])) {
                $this->sendError('Invalid or unauthorized record.', [], 403);
            }
        }
    }

    public function beforeSave($values)
    {
        unset($values['google_authenticator_key']);
        if (!$this->isNewRecord) {
            foreach (['password', 'callingcard_pin'] as $field) {
                if (($values[$field] ?? '') === '') {
                    unset($values[$field]);
                }
            }
        }

        $this->checkAgentPlan($values);

        $this->checkAdminPermissionAction($values, 'u');
        if (isset($values['id_group_agent'])) {
            if (Yii::app()->session['user_type'] == 1 && $values['id_group_agent'] > 0) {

                $modelGroupUser = GroupUser::model()->find(
                    'id_user_type = 3 AND id = :key',
                    [':key' => $values['id_group_agent']]
                );

                if (! isset($modelGroupUser)) {
                    echo json_encode([
                        'success' => false,
                        'rows'    => [],
                        'errors'  => Yii::t('zii', 'Group no allow for agent users'),
                    ]);
                    exit();
                }
            }
        }

        if (Yii::app()->session['isAgent']) {
            //get the group id_group_agent
            $modelUser          = User::model()->findByPk((int) Yii::app()->session['id_user']);
            $values['id_group'] = $modelUser->id_group_agent;

            $this->checkAgentEdit($values);

            if (isset($error)) {
                echo json_encode([
                    'success' => false,
                    'rows'    => [],
                    'errors'  => $error,
                ]);
                exit();
            }
        }

        if ($this->isNewRecord) {

            $groupType = GroupUser::model()->find(
                "id=:field1",
                [
                    'field1' => $values['id_group'],
                ]
            );
            $idUserType = $groupType->id_user_type;

            if (Yii::app()->session['isAdmin'] == true && $idUserType == 1) {
                if (!User::canHashAdministratorPassword($values['password'] ?? null)) {
                    $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
                }
                $values['password'] = password_hash($values['password'], PASSWORD_DEFAULT);
            }

            if (Yii::app()->session['user_type'] == 2) {
                $values['id_user'] = Yii::app()->session['id_user'];

                $modelAgent = User::model()->findByPk((int) $values['id_user']);

                $values['id_group'] = $modelAgent->id_group_agent;
            } else {
                $values['id_user'] = 1;
            }
        } else {

            $modelUser = User::model()->findByPk((int) $values['id']);

            $idUserTypeOld = $modelUser->idGroup->idUserType->id;

            if (isset($idUserTypeOld) && $idUserTypeOld == 1 && isset($values['password'])) {
                MagnusLog::insertLOG(2, 'User try change the password');

                echo json_encode([
                    'success' => false,
                    'rows'    => [],
                    'errors'  => Yii::t('zii', 'You are not allowed to edit this field'),
                ]);
                exit;
            }

            if (isset($idUserType) && $idUserType != $idUserTypeOld) {
                MagnusLog::insertLOG(2, 'User try change the group');
                echo json_encode([
                    'success' => false,
                    'rows'    => [],
                    'errors'  => Yii::t('zii', 'You cannot change user type group'),
                ]);
                exit;
            }

            if (isset($values['enableexpire']) && $values['enableexpire'] == 0) {
                $values['expirationdate'] = '0000-00-00 00:00:00';
            }
        }
        if (isset($values['id_plan'])) {
            $values['id_plan'] = $values['id_plan'] < 1 ? null : $values['id_plan'];
        }

        if (isset($values['id_group_agent'])) {
            $values['id_group_agent'] = $values['id_group_agent'] == 0 || ! is_numeric($values['id_group_agent'])
                ? null :
                $values['id_group_agent'];
        }

        if (isset($values['id_offer'])) {
            $values['id_offer'] = $values['id_offer'] === 0 ? null : $values['id_offer'];
        }

        return $values;
    }

    public function afterSave($model, $values)
    {

        if ($model->idGroup->idUserType->id == 3) {
            $modelSip = $this->isNewRecord ?
                new Sip() :
                Sip::model()->findByAttributes(['id_user' => $model->id]);

            if ($this->isNewRecord || isset($modelSip->id_user)) {
                $modelSip->id_user = $model->id;
                if ($this->isNewRecord) {
                    $modelSip->name         = $model->username;
                    $modelSip->allow        = 'g729,gsm,alaw,ulaw';
                    $modelSip->host         = 'dynamic';
                    $modelSip->insecure     = 'no';
                    $modelSip->defaultuser  = $model->username;
                    $modelSip->secret       = $model->password;
                    $modelSip->context      = 'billing';
                }

                $modelSip->save();
            }

            AsteriskAccess::instance()->generateSipPeers();
        }

        if (! $this->isNewRecord && isset($model->id_group_agent) && $model->id_group_agent > 1) {
            $modelUser = User::model()->find("id_user = :key", [':key' => $model->id]);
            if (isset($modelUser->id)) {
                $modelUser->id_group = $model->id_group_agent;
                $modelUser->save();
            }
        }

        $modelOfferUse = OfferUse::model()->findAll(
            "id_user = :id_user AND releasedate = '0000-00-00 00:00:00' AND status = 1 ",
            [
                ':id_user' => $model->id,
            ]
        );

        if ($model->id_offer > 0) {

            if ($model->id_offer != $modelOfferUse[0]->id_offer) {
                //if exists a offer to this user, disable that to add the new.
                if (isset($modelOfferUse[0]->id)) {
                    $modelOfferUse[0]->releasedate = date('Y-m-d H:i:s');
                    $modelOfferUse[0]->status      = 0;
                    $modelOfferUse[0]->save();
                }

                $modelOfferUse              = new OfferUse();
                $modelOfferUse->id_user     = $model->id;
                $modelOfferUse->id_offer    = $model->id_offer;
                $modelOfferUse->status      = 1;
                $modelOfferUse->month_payed = 1;
                $modelOfferUse->save();
            }
        } else if ($model->id_offer == 0 and count($modelOfferUse)) {

            $modelOfferUse[0]->releasedate = date('Y-m-d H:i:s');
            $modelOfferUse[0]->status      = 0;
            $modelOfferUse[0]->save();
        }

        if ($model->idGroup->idUserType->id == 3) {
            $this->createCallshopRates($model, $values);
        }

        return;
    }

    public function checkAdminPermissionAction($values = '', $type)
    {
        if (Yii::app()->session['isAdmin']) {

            if ($this->isNewRecord) {
                $user_id_group = $values['id_group'];
            } else if ($type == 'u' || $type == 'd') {

                if (isset($values['id'])) {
                    $modelUser = User::model()->findByPk((int) $values['id']);
                } else if ($values[0]['id']) {
                    $modelUser = User::model()->findByPk((int) $values[0]['id']);
                }
                $user_id_group = $modelUser->id_group;
            }

            if (isset($user_id_group)) {
                $modelGroupUser = GroupUser::model()->find(
                    'id_user_type = 1 AND id = :key',
                    [':key' => $user_id_group]
                );

                if (isset($modelGroupUser->id)) {
                    // try create or edit a administratio, check permissions
                    $modelModels = Module::model()->find('module = :key', [':key' => 'groupuser']);

                    $modelGroupModule = GroupModule::model()->find('id_group = :key AND id_module = :key1', [
                        ':key'  => Yii::app()->session['id_group'],
                        ':key1' => $modelModels->id,
                    ]);
                    Yii::log($type, 'error');
                    if ($type == 'd') {
                        if (! preg_match('/d/', $modelGroupModule->action)) {
                            echo json_encode([
                                'success' => false,
                                'rows'    => [],
                                'errors'  => Yii::t('zii', 'You have no permission to delete administrator users'),
                            ]);
                            exit();
                        }
                    } else if ($type == 'c') {
                        if (! preg_match('/c/', $modelGroupModule->action)) {
                            echo json_encode([
                                'success' => false,
                                'rows'    => [],
                                'errors'  => Yii::t('zii', 'You have no permission to create administrator users'),
                            ]);
                            exit();
                        }
                    } else {
                        if (! preg_match('/c|u/', $modelGroupModule->action)) {
                            echo json_encode([
                                'success' => false,
                                'rows'    => [],
                                'errors'  => Yii::t('zii', 'You have no permission to update administrator users'),
                            ]);
                            exit();
                        }
                    }
                }
            }
        }
    }

    public function createCallshopRates($model, $values)
    {

        if ($model->callshop == 0) {

            $modelRateCallshop = RateCallshop::model()->deleteAll(
                'id_user = :id_user',
                [':id_user' => $model->id]
            );
        } elseif ($model->callshop == 1) {

            $modelRateCallshop = RateCallshop::model()->findAll(
                'id_user = :id_user',
                [':id_user' => $model->id]
            );
            if (count($modelRateCallshop) == 0) {
                RateCallshop::model()->createCallShopRates($model);
            }
        }
    }


    public function actionCredit()
    {
        if (! Yii::app()->session['id_user']) {
            $this->sendError('Access denied for module "{module}".', ['{module}' => $module]);
            exit;
        }

        $modelUser = $this->findAuthorizedCreditUser((int) Yii::app()->session['id_user']);
        if (! isset($modelUser->id)) {
            header('HTTP/1.0 404 Not Found');
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => $this->msgRecordNotFound,
            ]);
            return;
        }

        $credit    = ['rows' => ['credit' => $modelUser->credit]];

        echo json_encode($credit);
    }

    protected function findAuthorizedCreditUser($idUser)
    {
        $condition = 't.id = :creditUserId';
        $params    = [':creditUserId' => $idUser];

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

        return $this->abstractModel->find([
            'condition' => $condition,
            'params'    => $params,
        ]);
    }

    public function extraFilterCustomClient($filter)
    {
        //se for cliente filtrar pelo pkg_user.id
        $filter .= ' AND t.id = :dfby';
        $this->paramsFilter[':dfby'] = Yii::app()->session['id_user'];

        return $filter;
    }

    public function extraFilterCustomAgent($filter)
    {
        //se é agente filtrar pelo t.id_user e t.id
        $this->join .= ' JOIN pkg_user user ON t.id_user = user.id ';
        $filter .= ' AND ( t.id_user = :agfby OR t.id = :agfby)';
        $this->paramsFilter[':agfby'] = Yii::app()->session['id_user'];

        return $filter;
    }

    public function actionGetNewUsername()
    {
        echo json_encode([
            $this->nameSuccess => true,
            'newUsername'      => Util::getNewUsername(false),
        ]);
    }

    public function actionGetNewPassword()
    {
        echo json_encode([
            $this->nameSuccess => true,
            'newPassword'      => Util::generatePassword(8, true, true, true, false),
        ]);
    }

    public function actionGetNewPinCallingcard()
    {
        echo json_encode([
            $this->nameSuccess  => true,
            'newCallingcardPin' => Util::generatePinCallingcard(),
        ]);
    }

    public function actionBulk()
    {
        $this->checkActionAccess([], $this->instanceModel->getModule(), 'canCreate');

        if (! Yii::app()->session['isAdmin'] && ! Yii::app()->session['isAgent']) {
            $this->bulkError(Yii::t('zii', 'Access denied.'));
            return;
        }

        $values = $this->getAttributesRequest();
        $totalToCreate = $this->parseBulkPositiveInteger(
            isset($values['totalToCreate']) ? $values['totalToCreate'] : null,
            self::MAX_BULK_USERS
        );
        $credit = $this->parseBulkCredit(isset($_POST['credit']) ? $_POST['credit'] : 0);
        $idPlan = $this->parseBulkPositiveInteger(isset($values['id_plan']) ? $values['id_plan'] : null);
        $language = isset($values['language']) ? trim((string) $values['language']) : '';
        $active = isset($values['active']) ? filter_var(
            $values['active'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 1]]
        ) : false;

        if ($totalToCreate === null || $credit === null || $idPlan === null
            || ! preg_match('/^[A-Za-z_]{2,5}$/D', $language)
            || $active === false
        ) {
            $this->bulkError(Yii::t('zii', 'Invalid bulk user data.'));
            return;
        }

        if (Yii::app()->session['isAgent']) {
            $id_user = (int) Yii::app()->session['id_user'];
            $modelAgent = User::model()->findByPk($id_user);
            $values['id_group'] = isset($modelAgent->id) ? (int) $modelAgent->id_group_agent : 0;
            $planOwner = $id_user;
        } else {
            $id_user = 1;
            $values['id_group'] = $this->parseBulkPositiveInteger(
                isset($values['id_group']) ? $values['id_group'] : null
            );
            $planOwner = 1;
        }

        $modelGroupUser = $this->findAuthorizedBulkUserGroup($values['id_group']);
        $modelPlan = Plan::model()->find(
            'id = :idPlan AND id_user = :planOwner',
            [':idPlan' => $idPlan, ':planOwner' => $planOwner]
        );

        if (! isset($modelGroupUser->id) || (int) $modelGroupUser->id_user_type !== 3
            || ! isset($modelPlan->id)
        ) {
            $this->bulkError($this->msgRecordNotFound, 404);
            return;
        }

        $transaction = Yii::app()->db->beginTransaction();
        try {
            if (Yii::app()->session['isAgent'] && $credit > 0) {
                $limitError = $this->validateBulkAgentCredit($id_user, $credit * $totalToCreate);
                if ($limitError !== null) {
                    $transaction->rollBack();
                    $this->bulkError($limitError);
                    return;
                }
            }

            for ($i = 0; $i < $totalToCreate; $i++) {
                $modelUser                  = new User();
                $modelUser->username        = Util::getNewUsername();
                $modelUser->password        = Util::generatePassword(8, true, true, true, false);
                $modelUser->callingcard_pin = Util::generatePinCallingcard();
                $modelUser->id_group        = (int) $modelGroupUser->id;
                $modelUser->language        = $language;
                $modelUser->id_plan         = (int) $modelPlan->id;
                $modelUser->active          = $active;
                $modelUser->id_user         = $id_user;
                $modelUser->credit          = $credit;

                if (! $modelUser->save()) {
                    throw new RuntimeException(json_encode($modelUser->getErrors()));
                }

                $modelSip              = new Sip();
                $modelSip->id_user     = $modelUser->id;
                $modelSip->name        = $modelUser->username;
                $modelSip->allow       = $this->config['global']['default_codeds'];
                $modelSip->host        = 'dynamic';
                $modelSip->insecure    = 'no';
                $modelSip->defaultuser = $modelUser->username;
                $modelSip->secret      = $modelUser->password;
                if (! $modelSip->save()) {
                    throw new RuntimeException(json_encode($modelSip->getErrors()));
                }

                if ($credit > 0) {
                    $modelRefill              = new Refill();
                    $modelRefill->id_user     = $modelUser->id;
                    $modelRefill->payment     = 1;
                    $modelRefill->credit      = $credit;
                    $modelRefill->description = Yii::t('zii', 'Automatic credit');
                    if (! $modelRefill->save()) {
                        throw new RuntimeException(json_encode($modelRefill->getErrors()));
                    }
                }
            }

            $transaction->commit();
        } catch (Exception $e) {
            if ($transaction->active) {
                $transaction->rollBack();
            }
            Yii::log('Bulk user creation failed: ' . $e->getMessage(), 'error');
            $this->bulkError(Yii::t('zii', 'Unable to create bulk users.'), 500);
            return;
        }

        AsteriskAccess::instance()->generateSipPeers();

        echo json_encode([
            $this->nameSuccess => true,
            $this->nameMsg     => $this->msgSuccess,
        ]);
    }

    protected function parseBulkPositiveInteger($value, $maximum = PHP_INT_MAX)
    {
        if (is_int($value)) {
            $parsed = $value;
        } elseif (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT);
        } else {
            return null;
        }

        return $parsed !== false && $parsed > 0 && $parsed <= $maximum ? (int) $parsed : null;
    }

    protected function parseBulkCredit($value)
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || ! preg_match('/^[0-9]{1,11}(?:\.[0-9]{1,4})?$/D', $value)) {
            return null;
        }

        return round((float) $value, 4);
    }

    protected function findAuthorizedBulkUserGroup($idGroup)
    {
        if (! is_int($idGroup) || $idGroup <= 0) {
            return null;
        }

        $condition = 't.id = :idGroup AND t.id_user_type = 3';
        $params = [':idGroup' => $idGroup];
        if (Yii::app()->session['isAdmin'] && Yii::app()->session['adminLimitUsers'] == true) {
            $condition .= ' AND t.id IN (SELECT gug.id_group FROM pkg_group_user_group gug '
                . 'WHERE gug.id_group_user = :authenticatedGroup)';
            $params[':authenticatedGroup'] = (int) Yii::app()->session['id_group'];
        }

        return GroupUser::model()->find($condition, $params);
    }

    protected function validateBulkAgentCredit($idAgent, $requestedCredit)
    {
        $sql = 'SELECT credit, creditlimit, typepaid FROM pkg_user WHERE id = :idAgent';
        if (Yii::app()->db->getDriverName() === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $command = Yii::app()->db->createCommand($sql);
        $command->bindValue(':idAgent', (int) $idAgent, PDO::PARAM_INT);
        $agent = $command->queryRow();
        if (! is_array($agent)) {
            return $this->msgRecordNotFound;
        }

        $command = Yii::app()->db->createCommand(
            'SELECT COALESCE(SUM(credit), 0) FROM pkg_user WHERE id_user = :idAgent'
        );
        $command->bindValue(':idAgent', (int) $idAgent, PDO::PARAM_INT);
        $customerCredit = (float) $command->queryScalar();
        $availableAgentCredit = (float) $agent['credit'];
        if ((int) $agent['typepaid'] === 1) {
            $availableAgentCredit += (float) $agent['creditlimit'];
        }

        $configuredMultiplier = isset($this->config['global']['agent_limit_refill'])
            ? $this->config['global']['agent_limit_refill']
            : 0;
        $limitMultiplier = max(0, (float) $configuredMultiplier);
        $maximumCredit = $limitMultiplier * $availableAgentCredit;
        if ($customerCredit + $requestedCredit > $maximumCredit + 0.00001) {
            return Yii::t('zii', 'Limit refill exceeded, your limit is') . ' ' . $maximumCredit;
        }

        return null;
    }

    private function bulkError($message, $status = 400)
    {
        http_response_code($status);
        echo json_encode([
            $this->nameSuccess => false,
            $this->nameMsg     => $message,
        ]);
    }

    public function actionResendActivationEmail()
    {

        if (!Yii::app()->session['isAdmin']) {
            return;
        }
        $modelUser = User::model()->findByPk((int) $_POST['id']);
        $mail      = new Mail(Mail::$TYPE_SIGNUPCONFIRM, $modelUser->id);
        try {
            $mail->send();
            echo json_encode([
                $this->nameSuccess => true,
                $this->nameMsg     => '',
            ]);
        } catch (Exception $e) {
        }
    }

    public function setAttributesModels($attributes, $models)
    {

        $pkCount = is_array($attributes) || is_object($attributes) ? $attributes : [];
        for ($i = 0; $i < count($pkCount); $i++) {

            if ($attributes[$i]['id_offer'] > 0) {

                $modelOfferUse = OfferUse::model()->find('id_offer = :key AND id_user = :key1 AND status = 1 AND releasedate = "0000-00-00 00:00:00"', [
                    ':key'  => $attributes[$i]['id_offer'],
                    ':key1' => $attributes[$i]['id'],
                ]);

                if (! isset($modelOfferUse->id)) {
                    $attributes[$i]['offer'] = 0;
                    continue;
                }

                $modelOffer     = Offer::model()->findByPk((int) $attributes[$i]['id_offer']);
                $freetimetocall = $modelOffer->freetimetocall;
                $packagetype    = $modelOffer->packagetype;
                $billingtype    = $modelOffer->billingtype;
                $startday       = date('d', strtotime($modelOfferUse->reservationdate));
                $id_offer       = $modelOffer->id;
                $id_user        = $attributes[$i]['id'];

                switch ($packagetype) {
                    case 0:
                        $attributes[$i]['offer'] = -1;
                        break;
                    case 1:
                        $attributes[$i]['offer'] = $freetimetocall;
                        if ($freetimetocall > 0) {

                            $number_calls_used = $this->freeCallUsed($id_user, $id_offer, $billingtype, $startday);

                            if ($number_calls_used > 0) {
                                $attributes[$i]['offer'] = $freetimetocall - $number_calls_used;
                            }
                        }
                        break;
                    case 2:

                        $attributes[$i]['offer'] = $freetimetocall / 60;
                        if ($freetimetocall > 0) {
                            $freetimetocall_used = $this->packageUsedSeconds($id_user, $id_offer, $billingtype, $startday);
                            if ($freetimetocall_used > 0) {
                                $attributes[$i]['offer'] = ($freetimetocall - $freetimetocall_used) / 60;
                            }
                        }
                        break;
                }
            } else {

                $modelSip                    = Sip::model()->count('id_user = :key', [':key' => $attributes[$i]['id']]);
                $attributes[$i]['sip_count'] = $modelSip;
                $attributes[$i]['offer']     = 0;
            }
        }
        return $attributes;
    }

    public function freeCallUsed($id_user, $id_offer, $billingtype, $startday)
    {

        $CLAUSE_DATE   = $this->checkDaysPackage($startday, $billingtype);
        $sql           = "SELECT  COUNT(*) AS id FROM pkg_offer_cdr " . "WHERE $CLAUSE_DATE AND id_user = '$id_user' AND id_offer = '$id_offer' LIMIT 1";
        $modelOfferCdr = OfferCdr::model()->findBySql($sql);

        return isset($modelOfferCdr->id) ? $modelOfferCdr->id : 0;
    }

    public function packageUsedSeconds($id_user, $id_offer, $billingtype, $startday)
    {
        $CLAUSE_DATE   = $this->checkDaysPackage($startday, $billingtype);
        $sql           = "SELECT sum(used_secondes) AS used_secondes FROM pkg_offer_cdr " . "WHERE $CLAUSE_DATE AND id_user = '$id_user' AND id_offer = '$id_offer' ";
        $modelOfferCdr = OfferCdr::model()->findBySql($sql);

        return isset($modelOfferCdr->used_secondes) ? $modelOfferCdr->used_secondes : 0;
    }

    public function checkDaysPackage($startday, $billingtype)
    {
        if ($billingtype == 0) {
            /* PROCESSING FOR MONTHLY*/
            /* if > last day of the month*/
            if ($startday > date("t")) {
                $startday = date("t");
            }

            if ($startday <= 0) {
                $startday = 1;
            }

            /* Check if the startday is upper that the current day*/
            if ($startday > date("j")) {
                $year_month = date('Y-m', strtotime('-1 month'));
            } else {
                $year_month = date('Y-m');
            }

            $yearmonth   = sprintf("%s-%02d", $year_month, $startday);
            $CLAUSE_DATE = " TIMESTAMP(date_consumption) >= TIMESTAMP('$yearmonth')";
        } else {

            /* PROCESSING FOR WEEKLY*/
            $startday  = $startday % 7;
            $dayofweek = date("w");
            /* Numeric representation of the day of the week 0 (for Sunday) through 6 (for Saturday)*/
            if ($dayofweek == 0) {
                $dayofweek = 7;
            }

            if ($dayofweek < $startday) {
                $dayofweek = $dayofweek + 7;
            }

            $diffday     = $dayofweek - $startday;
            $CLAUSE_DATE = "date_consumption >= DATE_SUB(CURRENT_DATE, INTERVAL $diffday DAY) ";
        }

        return $CLAUSE_DATE;
    }

    public function removeColumns($columns)
    {

        foreach ($columns as $key => $column) {
            if ($column['dataIndex'] == 'sip_count') {
                unset($columns[$key]);
            }
        }

        return $columns;
    }
}
