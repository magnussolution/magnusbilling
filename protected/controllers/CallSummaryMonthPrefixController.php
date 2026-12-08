<?php

class CallSummaryMonthPrefixController extends CallSummaryPrefixController
{
    public $attributeOrder = 'month DESC, id_prefix ASC';

    public function init()
    {
        $this->instanceModel = new CallSummaryMonthPrefix;
        $this->abstractModel = CallSummaryMonthPrefix::model();
        $this->titleReport = Yii::t('zii', 'Summary Month Prefix');
        parent::init();
    }
}
