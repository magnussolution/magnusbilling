<?php
/**
 * Acoes do modulo "CallBack".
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
 * 19/09/2012
 */

class CallBackController extends Controller
{
    public $attributeOrder        = 't.id DESC';
    public $extraValues           = ['idUser' => 'username', 'idDid' => 'did'];
    public $fieldsInvisibleClient = [
        'variable',
    ];

    public function init()
    {
        $this->instanceModel = new CallBack;
        $this->abstractModel = CallBack::model();
        $this->titleReport   = Yii::t('zii', 'CallBack');
        parent::init();
    }

    public function actionReprocesar($value = '')
    {
        $this->checkActionAccess([], $this->instanceModel->getModule(), 'canUpdate');
        $raw = $_POST['filter'] ?? null;
        $filters = is_string($raw) ? json_decode($raw) : null;
        if (! is_array($filters) || ! $filters) {
            return $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
        }
        $filter = $this->createCondition($filters);
        if (trim($filter) === '' || trim($filter) === '1') {
            return $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
        }
        $filter = preg_replace('/\bt\./', '', $filter);
        $scope = $this->scopedUserCondition('id_user', $this->paramsFilter);
        $filter = "($filter) AND ($scope)";

        CallBack::model()->updateAll(['status' => '1', 'num_attempt' => 0, 'sessiontime' => 0], $filter, $this->paramsFilter);
        echo json_encode([
            'success' => true,
            'msg'     => $this->msgSuccess,
        ]);
    }
}
