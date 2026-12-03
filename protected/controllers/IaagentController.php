<?php

/** Actions for the AI agent registry module. */
class IaagentController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues = ['idUser' => 'username'];
    public $fieldsInvisibleClient = ['id_user', 'idUserusername'];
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
}
