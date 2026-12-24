<?php

/**
 * Acoes do modulo "Queue".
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
 * 17/08/2012
 */

class QueueController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues    = ['idUser' => 'username'];

    public $fieldsFkReport = [
        'id_user' => [
            'table'       => 'pkg_user',
            'pk'          => 'id',
            'fieldReport' => 'username',
        ],
    ];

    public function init()
    {
        $this->instanceModel = new Queue;
        $this->abstractModel = Queue::model();
        $this->titleReport   = Yii::t('zii', 'Queue');
        parent::init();
    }

    public function afterSave($model, $values)
    {

        if (isset($_FILES["musiconhold"]) && strlen($_FILES["musiconhold"]["name"]) > 1) {

            $uploaddir = '/var/lib/asterisk/moh/' . $model->name;

            if (! is_dir($uploaddir)) {
                mkdir($uploaddir, 0755, true);
            }

            $typefile = Util::validExtension($_FILES['musiconhold']['tmp_name'], $_FILES["musiconhold"]["name"], ['gsm', 'wav']);
            $uploadfile = $uploaddir . '/queue-' . time() . '.' . $typefile;
            move_uploaded_file($_FILES["musiconhold"]["tmp_name"], $uploadfile);

            $model->musiconhold = $model->name;
            $model->save();
        }

        if (isset($_FILES["periodic-announce"]) && strlen($_FILES["periodic-announce"]["name"]) > 1) {

            $uploaddir  = '/var/lib/asterisk/moh/';
            $typefile = Util::validExtension($_FILES['periodic-announce']['tmp_name'], $_FILES["periodic-announce"]["name"], ['gsm', 'wav']);
            $uploadfile = $uploaddir . 'queue-periodic-announce-' . $model->id . '.' . $typefile;
            move_uploaded_file($_FILES["periodic-announce"]["tmp_name"], $uploadfile);
            $model->{'periodic-announce'} = 'queue-periodic-announce-' . $model->id;
            $model->save();
        }

        $files = glob('/var/lib/asterisk/moh/queue-periodic-announce-' . $model->id . '*');

        if (! isset($files[0])) {
            $model->{'periodic-announce'} = 'queue-periodic-announce';
            $model->save();
        }

        $modelQueue = Queue::model()->findAll([
            'condition' => 'musiconhold != "default"',
            'group'     => 'musiconhold',
        ]);

        $file = '/etc/asterisk/musiconhold_magnus.conf';
        $line = '';
        $fd   = fopen($file, "w");
        foreach ($modelQueue as $key => $queue) {
            if ($fd) {
                $line .= "\n\n[" . $queue->name . "]\n";
                $line .= "mode=files\n";
                $line .= "directory=/var/lib/asterisk/moh/" . $queue->name . "\n\n";
            }
        }

        if (fwrite($fd, $line) === false) {
            Yii::log("Impossible to write to the file ($file)", 'error');
        }

        AsteriskAccess::instance()->generateQueueFile();

        return;
    }

    public function actionDeleteMusicOnHold()
    {
        $this->checkActionAccess([], $this->instanceModel->getModule(), 'canUpdate');

        if (! isset($_POST['id_queue']) || ! is_numeric($_POST['id_queue'])) {
            return;
        }

        $modelQueue = $this->findAuthorizedQueueForMusicDelete((int) $_POST['id_queue']);
        if (isset($modelQueue->id)) {
            $musicDirectory = '/var/lib/asterisk/moh/' . $modelQueue->name;
            if (is_dir($musicDirectory)) {
                rmdir($musicDirectory);
            }
            echo json_encode([
                $this->nameSuccess => true,
                $this->nameMsg     => 'All musiconhold deleted from queue',
            ]);
        } else {
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => 'Queue not found',
            ]);
        }
    }

    protected function findAuthorizedQueueForMusicDelete($idQueue)
    {
        $condition = 't.id = :queueId';
        $params    = [':queueId' => (int) $idQueue];

        if (Yii::app()->session['isClient']) {
            $condition .= ' AND t.id_user = :authenticatedUser';
            $params[':authenticatedUser'] = (int) Yii::app()->session['id_user'];
        } elseif (Yii::app()->session['isAgent']) {
            $condition .= ' AND t.id_user IN ('
                . 'SELECT id FROM pkg_user WHERE id_user = :authenticatedAgent)';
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

        return Queue::model()->find(['condition' => $condition, 'params' => $params]);
    }

    public function actionResetQueueStats()
    {
        $session = Yii::app()->session;
        $module = $this->instanceModel->getModule();
        $this->checkActionAccess([], $module, 'canRead');
        if (! $session['logged'] || ! $session['isAdmin'] || (int) $session['id_group'] < 1
            || ! AccessManager::getInstance($module)->canDelete()) {
            return $this->sendError('Access denied.', [], 403);
        }

        if (! Yii::app()->request->isPostRequest) {
            return $this->sendError('Invalid request parameters. Check the submitted values.', [], 405);
        }
        $ids = $this->parseResetQueueIds($_POST['ids'] ?? null);
        if (! $ids) {
            return $this->sendError('Invalid request parameters. Check the submitted values.', [], 400);
        }

        $criteria = new CDbCriteria();
        $criteria->select = 't.id, t.name';
        $criteria->addInCondition('t.id', $ids);
        $group = (int) $session['id_group'];
        if ($session['adminLimitUsers'] || GroupUserGroup::model()->exists('id_group_user = :group', [':group' => $group])) {
            $criteria->addCondition('t.id_user IN (SELECT u.id FROM pkg_user u '
                . 'JOIN pkg_group_user_group gug ON gug.id_group = u.id_group '
                . 'WHERE gug.id_group_user = :adminGroup)');
            $criteria->params[':adminGroup'] = $group;
        }

        // Authorize the entire selection before sending any commands to Asterisk.
        $queues = Queue::model()->findAll($criteria);
        if (count($queues) !== count($ids)) {
            return $this->sendError('Invalid or unauthorized record.', [], 403);
        }
        foreach ($queues as $queue) {
            if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.@+\-]*\z/', $queue->name)) {
                return $this->sendError('Invalid or unauthorized record.', [], 400);
            }
        }

        // pkg_queue_status tracks live calls and must survive a statistics reset.
        try {
            $asterisk = AsteriskAccess::instance();
            foreach ($queues as $queue) {
                $response = $asterisk->queueReseteStats($queue->name);
                if (! in_array($response['Response'] ?? null, ['Success', 'Follows'], true)) {
                    throw new RuntimeException('Queue reset failed');
                }
            }
        } catch (Exception $e) {
            Yii::log('Queue statistics reset failed', 'error', __METHOD__);
            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => Yii::t('zii', 'Could not reset statistics for all selected queues.'),
            ]);
            return;
        }

        echo json_encode([
            $this->nameSuccess => true,
            $this->nameMsg     => $this->msgSuccess,
        ]);
    }

    private function parseResetQueueIds($raw)
    {
        $values = is_string($raw) ? json_decode($raw) : null;
        if (! is_array($values)) {
            return [];
        }

        $ids = [];
        foreach ($values as $value) {
            if ((! is_int($value) && ! is_string($value))
                || ! preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)
                || $value > 2147483647) {
                return [];
            }
            $ids[(int) $value] = (int) $value;
        }
        return array_values($ids);
    }

    public function afterUpdateAll($strIds)
    {
        AsteriskAccess::instance()->generateQueueFile();
        return;
    }

    public function afterDestroy($values)
    {
        AsteriskAccess::instance()->generateQueueFile();
        return;
    }
}
