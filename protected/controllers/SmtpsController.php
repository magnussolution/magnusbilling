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

class SmtpsController extends Controller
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

    public $fieldsInvisibleClient = [
        'id_user',
        'password',
        'username',
        'host',
        'port',
        'encryption',
    ];

    public function init()
    {
        $this->instanceModel = new Smtps;
        $this->abstractModel = Smtps::model();
        $this->titleReport   = 'SMTP';

        parent::init();
    }

    public function extraFilterCustomAgent($filter)
    {
        //se é agente filtrar pelo user.id_user

        $this->relationFilter['idUser'] = [
            'condition' => "idUser.id = :agfby",
        ];

        $this->paramsFilter[':agfby'] = Yii::app()->session['id_user'];

        return $filter;
    }

    public function beforeSave($values)
    {
        $session = Yii::app()->session;
        if (!$session['isAdmin'] && !$session['isAgent']) {
            $this->sendError('Invalid or unauthorized record.');
        }
        $current = !$this->isNewRecord ? Smtps::model()->findByPk((int) $values['id']) : null;
        if (!$this->isNewRecord && (!$current || (!$session['isAdmin'] && (int) $current->id_user !== (int) $session['id_user']))) {
            $this->sendError('Invalid or unauthorized record.');
        }
        $owner = $session['isAdmin']
            ? (isset($values['id_user']) ? (int) $values['id_user'] : ($current ? (int) $current->id_user : 1))
            : (int) $session['id_user'];
        if ($owner <= 0 || !User::model()->findByPk($owner)) {
            $this->sendError('Invalid or unauthorized record.');
        }
        $duplicate = Smtps::model()->find('id_user = :owner AND id <> :id', [
            ':owner' => $owner, ':id' => $current ? (int) $current->id : 0,
        ]);
        if ($duplicate) {
            $this->sendError('Do you already have a SMTP');
        }
        $values['id_user'] = $owner;
        return $values;
    }

    public function beforeUpdateAll($values, $ids)
    {
        $this->sendError('Invalid or unauthorized record.');
    }

    public function checkAgentPermission($values, $namePk)
    {
        if ($this->isNewRecord) {
            if ((int) ($values['id_user'] ?? 0) !== (int) Yii::app()->session['id_user']) {
                $this->sendError('Invalid or unauthorized record.');
            }
            return;
        }
        $smtp = Smtps::model()->findByPk((int) $values[$namePk]);
        if (!$smtp || (int) $smtp->id_user !== (int) Yii::app()->session['id_user']) {
            $this->sendError('Invalid or unauthorized record.');
        }
    }

    public function afterSave($model, $values)
    {
        if (!$this->success || (int) $model->id_user === 1) { return; }
        $templates = TemplateMail::model()->findAll(
            "id_user = 1 AND mailtype IN ('signup', 'signupconfirmed', 'reminder', 'refill')"
        );
        foreach ($templates as $template) {
            if (TemplateMail::model()->exists('id_user = :owner AND mailtype = :type AND language = :language', [
                ':owner' => $model->id_user, ':type' => $template->mailtype, ':language' => $template->language,
            ])) { continue; }
            $copy = new TemplateMail;
            $copy->id_user = $model->id_user;
            $copy->mailtype = $template->mailtype;
            $copy->fromemail = $model->username;
            $copy->fromname = $template->fromname;
            $copy->subject = $template->subject;
            $copy->messagehtml = $template->messagehtml;
            $copy->language = $template->language;
            $copy->status = $template->status;
            if (!$copy->save()) { Yii::log('SMTP default template creation failed', 'error'); }
        }
    }

    public function actionTestMail()
    {
        $smtp = Smtps::model()->findByPk((int) Yii::app()->request->getParam('id'));
        if (!$smtp || (!Yii::app()->session['isAdmin'] &&
            (!Yii::app()->session['isAgent'] || (int) $smtp->id_user !== (int) Yii::app()->session['id_user']))) {
            $this->sendError('Invalid or unauthorized record.');
        }

        $modelUser = User::model()->findByPk((int) Yii::app()->session['id_user']);

        if ( ! preg_match("/@/", $modelUser->email)) {

            echo json_encode([
                $this->nameSuccess => false,
                $this->nameMsg     => 'PLEASE CONFIGURE A VALID EMAIL TO USER ' . $modelUser->username,
            ]);
            exit;
        }

        $mail = new Mail(Mail::$TYPE_SIGNUP, $modelUser->id);
        $mail->setSmtpUser($smtp->id_user);
        $mail->setTitle('MagnusBilling email test');
        $mail->setMessage('<br>Hi, this is a email from MagnusBilling.');
        $mail->send();

        if (preg_match("/Erro/", $mail->output)) {
            $sussess = false;
        } else {
            $output  = $this->msgSuccess;
            $sussess = true;
        }

        echo json_encode([
            $this->nameSuccess => $sussess,
            $this->nameMsg     => $mail->output,
        ]);
    }

}
