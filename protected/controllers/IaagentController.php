<?php

/** Actions for the AI agent registry module. */
class IaagentController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues = ['idUser' => 'username'];
    public $fieldsInvisibleClient = ['id_user', 'idUserusername', 'share_openai_credentials'];
    public $fieldsFkReport = [
        'id_user' => [
            'table' => 'pkg_user',
            'pk' => 'id',
            'fieldReport' => 'username',
        ],
    ];

    public function init()
    {
        $this->instanceModel = new Iaagent;
        $this->abstractModel = Iaagent::model();
        $this->titleReport = Yii::t('zii', 'AI Agents');
        parent::init();
    }

    public function beforeSave($values)
    {
        // Sending the OpenAI key to a configurable endpoint is an administrator-only action.
        if (empty(Yii::app()->session['isAdmin'])) {
            $values['share_openai_credentials'] = 0;
        }

        return parent::beforeSave($values);
    }
}
