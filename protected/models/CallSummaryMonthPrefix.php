<?php

class CallSummaryMonthPrefix extends Model
{
    protected $_module = 'callsummarymonthprefix';
    public $sumsessiontime;
    public $sumsessionbill;
    public $sumbuycost;
    public $sumlucro;
    public $summarkup;
    public $sumnbcall;
    public $sumnbcallfail;

    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    public function tableName()
    {
        return 'pkg_cdr_summary_month_prefix';
    }

    public function primaryKey()
    {
        return 'id';
    }

    public function rules()
    {
        return $this->getExtraField([
            ['id_prefix, nbcall, nbcall_fail, sessiontime', 'numerical', 'integerOnly' => true],
            ['month, aloc_all_calls, buycost, sessionbill, lucro, asr', 'safe'],
        ]);
    }

    public function relations()
    {
        return ['idPrefix' => [self::BELONGS_TO, 'Prefix', 'id_prefix']];
    }
}
