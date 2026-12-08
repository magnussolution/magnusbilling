<?php

class CallSummaryDayPrefix extends Model
{
    protected $_module = 'callsummarydayprefix';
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
        return 'pkg_cdr_summary_day_prefix';
    }

    public function primaryKey()
    {
        return 'id';
    }

    public function rules()
    {
        return $this->getExtraField([
            ['id_prefix, nbcall, nbcall_fail, sessiontime', 'numerical', 'integerOnly' => true],
            ['day, aloc_all_calls, buycost, sessionbill, lucro, asr', 'safe'],
        ]);
    }

    public function relations()
    {
        return ['idPrefix' => [self::BELONGS_TO, 'Prefix', 'id_prefix']];
    }
}
