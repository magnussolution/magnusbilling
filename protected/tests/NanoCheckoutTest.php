<?php
// php protected/tests/NanoCheckoutTest.php — no external payments.
$root = dirname(__DIR__, 2);
require_once $root . '/yii/framework/yii.php';
require_once $root . '/protected/components/Model.php';
require_once $root . '/protected/models/Refill.php';
require_once $root . '/protected/components/NanoPayment.php';
require_once $root . '/protected/components/NanoCheckout.php';
require_once $root . '/protected/components/UserCreditManager.php';
class User extends CActiveRecord
{
    public static function model($name = __CLASS__) { return parent::model($name); }
    public function tableName() { return 'pkg_user'; }
}
class Mail
{
    public static $TYPE_REFILL, $ITEM_ID_KEY, $ITEM_AMOUNT_KEY, $DESCRIPTION, $calls = 0;
    public function replaceInEmail($key, $value) {}
    public function send() { ++self::$calls; }
}
class ServicesProcess
{
    public static $calls = 0;
    public static function checkIfServiceToPayAfterRefill($id) { ++self::$calls; }
}
class NanoFixture extends NanoCheckout
{
    public $transfers = [];
    protected function quote($fiat, $credit) { return 1234.5678; }
    protected function deposits($address, $since) { return $this->transfers; }
}
function nanoCheck($ok, $message)
{
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
if (Yii::app()) {
    return;
}
Yii::createConsoleApplication(['basePath'=>$root.'/protected', 'components'=>[
    'db'=>['class'=>'CDbConnection', 'connectionString'=>'sqlite::memory:'],
]]);
$db = Yii::app()->db;
$db->createCommand('CREATE TABLE pkg_user(id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC)')->execute();
$db->createCommand('INSERT INTO pkg_user VALUES(2,1,0),(3,1,0)')->execute();
$db->createCommand('CREATE TABLE pkg_refill(id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC, description TEXT, payment INTEGER, image TEXT, invoice_number TEXT, date TEXT)')->execute();
$db->createCommand('CREATE TABLE pkg_nano_payment(order_id TEXT PRIMARY KEY, id_method INTEGER, id_user INTEGER,
    owner_id INTEGER, address TEXT, credit NUMERIC, micro_xno INTEGER, created_at INTEGER, reserved INTEGER,
    send_hash TEXT UNIQUE, UNIQUE(address,micro_xno,reserved))')->execute();
$address = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';
$method = (object)['id'=>8, 'payment_method'=>'cryptocurrency', 'id_user'=>1, 'active'=>1, 'username'=>'XNO(NANO)=>'.$address];
$checkout = new NanoFixture();
$session = [];
$create = function ($id) use ($checkout, $method, &$session) {
    return $checkout->checkout($method, User::model()->findByPk($id), 'XNO(NANO)', 'USD', '10.00', $session);
};
$order = $create(2);
nanoCheck($create(2)['order_id'] === $order['order_id'], 'page refresh reuses the order');
$other = $create(3);
nanoCheck($order['micro_xno'] != $other['micro_xno'], 'different users reserve distinct amounts');
$amount = NanoCheckout::formatAmount($order['micro_xno']);
nanoCheck(preg_match('/^1234[.]5678[0-9]{2}$/D', $amount), 'no thousands separator');
$send = (object)['txId'=>str_repeat('A', 64), 'amount'=>$amount, 'insertTime'=>($order['created_at']-1)*1000];
$checkout->transfers = [$send];
$checkout->processPending();
$send->insertTime = ($order['created_at']+1801)*1000;
$checkout->processPending();
nanoCheck(!Refill::model()->count(), 'previous and late sends ignored');
$send->insertTime = $order['created_at']*1000;
$db->createCommand("CREATE TRIGGER fail BEFORE UPDATE ON pkg_user BEGIN SELECT RAISE(ABORT,'simulation'); END")->execute();
$checkout->processPending();
nanoCheck(!Refill::model()->count() && !$db->createCommand('SELECT COUNT(send_hash) FROM pkg_nano_payment')->queryScalar()
    && !Mail::$calls && !ServicesProcess::$calls, 'balance failure rolls back claim and refill');
$db->createCommand('DROP TRIGGER fail')->execute();
$checkout->processPending();
$checkout->processPending();
nanoCheck(User::model()->findByPk(2)->credit == 10 && Refill::model()->count() == 1 &&
    Mail::$calls === 1 && ServicesProcess::$calls === 1, 'retry and replay credit exactly once');
nanoCheck($create(2)['send_hash'] === $send->txId, 'payment visible on refresh');
$send->amount = NanoCheckout::formatAmount($other['micro_xno']);
$send->insertTime = $other['created_at']*1000;
$checkout->processPending();
nanoCheck(User::model()->findByPk(3)->credit == 0, 'send hash cannot be used by a second account');
$send->txId = str_repeat('B', 64);
$checkout->processPending();
nanoCheck(User::model()->findByPk(3)->credit == 10 && Refill::model()->count() == 2, 'second distinct transfer accepted');

$expired = $create(2);
$db->createCommand('UPDATE pkg_nano_payment SET created_at=:past WHERE order_id=:id')
    ->execute([':past'=>time()-1900, ':id'=>$expired['order_id']]);
nanoCheck($create(2)['order_id'] === $expired['order_id'], 'expired page does not silently replace the quote');
nanoCheck($create(2)['order_id'] !== $expired['order_id'], 'new request after expiry creates a new quote');
