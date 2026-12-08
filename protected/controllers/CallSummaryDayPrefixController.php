<?php

class CallSummaryDayPrefixController extends CallSummaryPrefixController
{
    public $attributeOrder = 'day DESC, id_prefix ASC';

    public function init()
    {
        $this->instanceModel = new CallSummaryDayPrefix;
        $this->abstractModel = CallSummaryDayPrefix::model();
        $this->titleReport = Yii::t('zii', 'Summary Day Prefix');
        parent::init();
    }
}
