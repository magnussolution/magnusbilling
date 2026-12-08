<?php

class CallSummaryPerPrefixController extends CallSummaryPrefixController
{
    public $attributeOrder = 'id_prefix ASC';

    public function init()
    {
        $this->instanceModel = new CallSummaryPerPrefix;
        $this->abstractModel = CallSummaryPerPrefix::model();
        $this->titleReport = Yii::t('zii', 'Summary per Prefix');
        parent::init();
    }
}
