<?php
/**
 * Acoes do modulo "PhoneNumber".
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
 * 28/10/2012
 */

class PhoneNumberController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues    = ['idPhonebook' => 'name'];

    public $fieldsFkReport = [
        'id_phonebook' => [
            'table'       => 'pkg_phonebook',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],
    ];

    public function init()
    {
        $this->instanceModel = new PhoneNumber;
        $this->abstractModel = PhoneNumber::model();
        $this->titleReport   = Yii::t('zii', 'Phonenumber');
        parent::init();
    }

    private const PHONEBOOK_OWNER = '(SELECT book.id_user FROM pkg_phonebook book WHERE book.id = id_phonebook)';

    public function applyFilterToLimitedAdmin()
    {
        // The owner resides on the phonebook and is checked in scopeFilter().
    }

    public function extraFilterCustom($filter)
    {
        // Phone numbers use the phonebook scope for every role.
        return $filter;
    }

    protected function scopeFilter($filter, &$params)
    {
        $scope = $this->scopedUserCondition(self::PHONEBOOK_OWNER, $params);
        return "($filter) AND ($scope)";
    }

    public function beforeSave($values)
    {
        if (!$this->isNewRecord) {
            $this->authorizeNumber($values['id'] ?? null);
        }
        if ($this->isNewRecord || array_key_exists('id_phonebook', $values)) {
            $values['id_phonebook'] = $this->authorizedScopedTarget(
                PhoneBook::model(),
                $values['id_phonebook'] ?? null,
                't.id_user'
            );
        }
        return $values;
    }

    public function beforeDestroy($values)
    {
        if (empty($_POST['filter'])) {
            foreach (array_key_exists(0, $values) ? $values : [$values] as $row) {
                $this->authorizeNumber($row['id'] ?? null);
            }
        }
        return $values;
    }

    public function checkAgentPermission($values, $namePk)
    {
        if (!$this->isNewRecord) {
            $this->authorizeNumber($values[$namePk] ?? null);
        }
    }

    private function authorizeNumber($id)
    {
        $this->authorizedScopedTarget($this->abstractModel, $id, self::PHONEBOOK_OWNER);
    }

    public function actionCsv()
    {
        $_GET['columns'] = preg_replace('/status/', 't.status', $_GET['columns']);
        $_GET['columns'] = preg_replace('/name/', 't.name', $_GET['columns']);

        if ( ! AccessManager::getInstance($this->instanceModel->getModule())->canRead()) {
            header('HTTP/1.0 401 Unauthorized');
            $this->sendError('Access denied for module "{module}".', ['{module}' => $this->instanceModel->getModule()]);
        }

        if ( ! isset(Yii::app()->session['id_user'])) {
            $info = 'User try export CSV without login';
            MagnusLog::insertLOG(7, $info);
            exit;
        } else {
            $info = 'User try export CSV ' . $this->abstractModel->tableName();
            MagnusLog::insertLOG(7, $info);
        }

        $columns = json_decode($_GET['columns'], true);

        if (json_last_error() !== 0) {
            exit;
        }

        $columns = $this->repaceColumns($columns);

        $columns = $this->removeColumns($columns);

        $columns = $this->subscribeColunms($columns);

        $this->setLimit($_GET);

        $this->setStart($_GET);

        $this->setSort();

        $this->order = 't.id ASC';

        $this->setfilter($_GET);

        $this->applyFilterToLimitedAdmin();

        $nameFileCsv = $this->nameFileReport . time();
        $this->convertRelationFilter();
        $header = [];
        foreach ($columns as $key => $value) {
            $header[] = $value['header'];
        }

        $where = $this->scopeFilter($this->filter, $this->paramsFilter);
        $sql = "SELECT " . $this->getColumnsFromReport($columns) . " FROM " . $this->abstractModel->tableName() . " t $this->join WHERE $where";

        $command = Yii::app()->db->createCommand($sql);
        if ((is_array($this->paramsFilter) || is_object($this->paramsFilter)) && count($this->paramsFilter)) {
            foreach ($this->paramsFilter as $key => $value) {
                $command->bindValue($key, $value, PDO::PARAM_STR);
            }

        }

        //create a file pointer
        $f = fopen('php://memory', 'w');
        fputcsv($f, $header, ';');

        foreach ($command->queryAll() as $key => $fields) {
            $fieldsCsv = [];

            foreach ($fields as $key => $value) {

                if ($key == 'Description' && preg_match('/DTMF/', $value)) {
                    preg_match_all('/.* at (.*)/', $value, $date);
                    $date = isset($date[1][0]) ? $date[1][0] : '';
                    array_push($fieldsCsv, $date);

                    $data = explode('|', $value);
                    foreach ($data as $key => $line) {
                        $line    = preg_replace('/DTMF/', 'press', $line);
                        $details = explode('at', $line);
                        array_push($fieldsCsv, $details[0]);
                    }

                } else {
                    array_push($fieldsCsv, $value);
                }

            }
            fputcsv($f, $fieldsCsv, ';');
        }

        fseek($f, 0);

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $this->modelName . '_' . date('Y-m-d') . '.csv"');

        fpassthru($f);
    }
    public function actionReport($value = '')
    {
        $_POST['columns'] = preg_replace('/status/', 't.status', $_POST['columns']);
        $_POST['columns'] = preg_replace('/name/', 't.name', $_POST['columns']);

        parent::actionReport();
    }

    public function getAttributesRequest()
    {
        $arrPost = array_key_exists($this->nameRoot, $_POST) ? json_decode($_POST[$this->nameRoot], true) : $_POST;

        //alterar para try = 0 se activar os numeros
        if ($this->abstractModel->tableName() == 'pkg_phonenumber') {
            if (isset($arrPost['status']) && $arrPost['status'] == 1) {
                $arrPost['try'] = '0';
            }
        }

        return $arrPost;
    }

    public function importCsvSetAdditionalParams()
    {
        $values = $this->getAttributesRequest();
        return [['key' => 'id_phonebook', 'value' => $values['id_phonebook']]];
    }

    public function actionReprocesar()
    {
        $module = $this->instanceModel->getModule();

        if ( ! AccessManager::getInstance($module)->canUpdate()) {
            header('HTTP/1.0 401 Unauthorized');
            $this->sendError('Access denied for module "{module}".', ['{module}' => $module]);
        }

        $filter = $_POST['filter'] ?? null;
        $filter = is_string($filter) ? json_decode($filter) : null;
        if (!is_array($filter) || !$filter) {
            $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
        }
        $condition = $this->createCondition($filter);
        if (empty($this->relationFilter['idPhonebook']['condition'])) {
            $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
        }

        $bookFilter = $this->relationFilter['idPhonebook']['condition'];
        $scope = $this->scopedUserCondition('idPhonebook.id_user', $this->paramsFilter);
        $this->abstractModel->reprocess($condition, "($bookFilter) AND ($scope)", $this->paramsFilter);

        echo json_encode([
            $this->nameSuccess => true,
            $this->nameMsg     => Yii::t('zii', 'Operation was successful.'),
        ]);
    }
}
