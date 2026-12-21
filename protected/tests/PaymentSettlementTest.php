<?php
// Run with php protected/tests/PaymentSettlementTest.php. No provider requests.
$root = dirname(__DIR__, 2);
chdir($root);
require 'yii/framework/yii.php';
require 'protected/components/UserCreditManager.php';
require 'protected/components/Util.php';
class Controller extends CController {}
class Methodpay
{
    static function model() { return new self; }
    function find($condition) { return (object)['show_name'=>'Fixture', 'username'=>'', 'pagseguro_TOKEN'=>'']; }
}
class ICEPAY_Fixture
{
    function OnSuccess() { return $_GET['verified']; }
    function GetData() { return (object)['status'=>$_GET['Status'], 'orderID'=>1, 'paymentID'=>'777']; }
}
class User extends CActiveRecord
{
    public static $fail = false;
    static function model($className = __CLASS__) { return parent::model($className); }
    function tableName() { return 'pkg_user'; }
    protected function beforeSave() { return !self::$fail; }
}
class RefillIcepay extends CActiveRecord
{
    static function model($className = __CLASS__) { return parent::model($className); }
    function tableName() { return 'pkg_refill_icepay'; }
}
class Refill extends CActiveRecord
{
    static function model($className = __CLASS__) { return parent::model($className); }
    function tableName() { return 'pkg_refill'; }
    protected function beforeSave()
    {
        $this->description .= ', Old credit 0';
        return true;
    }
}
class Mail
{
    static $TYPE_REFILL, $ITEM_ID_KEY, $ITEM_AMOUNT_KEY, $DESCRIPTION, $sent = 0;
    function replaceInEmail($key, $value) {}
    function send() { ++self::$sent; }
}
class ServicesProcess
{
    static $calls = 0;
    static function checkIfServiceToPayAfterRefill($id) { ++self::$calls; }
}
require 'protected/controllers/IcepayController.php';
require 'protected/controllers/MercadoPagoController.php';
class FixtureMercadoPago extends MercadoPagoController
{
    public $status = 'approved';
    protected function getPaymentInfo($id)
    {
        return ['status'=>200, 'response'=>['status'=>$this->status, 'description'=>'date-user-2',
            'transaction_amount'=>5, 'id'=>$id]];
    }
}
Yii::createWebApplication(['basePath'=>$root.'/protected', 'components'=>[
    'db'=>['class'=>'CDbConnection', 'connectionString'=>'sqlite::memory:'],
    'request'=>['hostInfo'=>'https://example.org', 'scriptUrl'=>'/index.php'],
]]);
$db = Yii::app()->db;
$db->createCommand('CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, credit NUMERIC)')->execute();
$db->createCommand('CREATE TABLE pkg_refill (id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC, payment INTEGER, description TEXT)')->execute();
$db->createCommand('CREATE TABLE pkg_refill_icepay (id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC)')->execute();
$db->createCommand('INSERT INTO pkg_user VALUES (2,0)')->execute();
$db->createCommand('INSERT INTO pkg_refill_icepay VALUES (1,2,10)')->execute();
function checkSettlement($balance, $count, $pending, $label)
{
    if (User::model()->findByPk(2)->credit != $balance || Refill::model()->count() != $count
        || RefillIcepay::model()->count() != $pending || Mail::$sent !== $count || ServicesProcess::$calls !== $count) {
        throw new RuntimeException("FAIL $label");
    }
    echo "PASS $label\n";
}
function icepayReturn($status, $verified = true)
{
    $_GET = ['Status'=>$status, 'verified'=>$verified];
    ob_start();
    try {
        (new IcepayController('icepay'))->actionIndex();
    } finally {
        ob_end_clean();
    }
}
icepayReturn('OPEN');
checkSettlement(0, 0, 1, 'pending order preserved');
icepayReturn('OK', false);
checkSettlement(0, 0, 1, 'unverified return ignored');
User::$fail = true;
try {
    icepayReturn('OK');
    throw new RuntimeException('Expected retryable failure');
} catch (CHttpException $e) {
    if ($e->statusCode !== 500) { throw $e; }
}
User::$fail = false;
checkSettlement(0, 0, 1, 'order and refill rolled back');
icepayReturn('OK');
icepayReturn('OK');
checkSettlement(10, 1, 0, 'confirmed retry and replay');
$mp = new FixtureMercadoPago('mercadoPago');
$_GET = ['id'=>'1234', 'topic'=>'payment'];
$mp->status = 'pending';
$mp->actionIndex();
checkSettlement(10, 1, 0, 'pending MercadoPago ignored');
$mp->status = 'approved';
$mp->actionIndex();
$mp->actionIndex();
checkSettlement(15, 2, 0, 'approved MercadoPago credited once');
$_GET['id'] = '123';
$mp->actionIndex();
checkSettlement(20, 3, 0, 'distinct payment with shared prefix');
