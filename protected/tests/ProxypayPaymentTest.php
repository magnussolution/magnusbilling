<?php
// php protected/tests/ProxypayPaymentTest.php — isolated Yii database, no network calls.
$root = dirname(__DIR__, 2);
require_once $root . '/yii/framework/yii.php';
require_once $root . '/protected/components/Model.php';
require_once $root . '/protected/models/Refill.php';
require_once $root . '/protected/models/Methodpay.php';
require_once $root . '/protected/components/ProxypayPayment.php';
class User extends CActiveRecord
{
    public static function model($name = __CLASS__) { return parent::model($name); }
    public function tableName() { return 'pkg_user'; }
}
class ServicesProcess
{
    public static $calls = 0;
    public static function checkIfServiceToPayAfterRefill($id) { self::$calls++; }
}
class ProxyStub extends ProxypayPayment
{
    public $payload;
    public function response($verb, $status, $body, $errno = 0)
    {
        return $this->checkResponse($verb, $verb === 'POST' ? 200 : 204, $status, $errno, $body);
    }

    protected function request($method, $verb, $path, $expected, $payload = null)
    {
        if ($verb === 'POST' && $path === '/reference_ids' && $expected === 200) {
            return '123456789';
        }
        checkProxy($verb === 'PUT' && $path === '/references/123456789' && $expected === 204, 'reference creation');
        $this->payload = $payload;
    }
}
function checkProxy($ok, $message)
{
    if (!$ok) { throw new Exception($message); }
    echo "PASS $message\n";
}
function rejectProxy($callback, $message)
{
    try { $callback(); } catch (CHttpException $e) { echo "PASS $message\n"; return; }
    throw new Exception("Accepted $message");
}
if (!Yii::app()) {
    Yii::createConsoleApplication(['basePath' => $root . '/protected', 'components' => [
        'db' => ['class' => 'CDbConnection', 'connectionString' => 'sqlite::memory:'],
    ]]);
    $db = Yii::app()->db;
    $db->createCommand('CREATE TABLE pkg_method_pay(id INTEGER PRIMARY KEY, payment_method TEXT, country TEXT,
        active INTEGER, id_user INTEGER, SLIdProduto INTEGER, min INTEGER, max INTEGER, fee NUMERIC,
        proxypay_key TEXT, proxypay_entity TEXT, proxypay_hours INTEGER, proxypay_sandbox INTEGER,
        notification_email TEXT, obs TEXT, client_id TEXT, client_secret TEXT, stripe_webhook_secret TEXT,
        P2P_tax_amount TEXT, P2P_CustomerSiteID TEXT, P2P_KeyID TEXT, P2P_Passphrase TEXT,
        P2P_RecipientKeyID TEXT, pagseguro_TOKEN TEXT, url TEXT, show_name TEXT, SLvalidationtoken TEXT,
        SLAppToken TEXT, SLAccessToken TEXT, SLSecret TEXT, username TEXT)')->execute();
    $settings = new Methodpay;
    $settings->attributes = ['id' => 1, 'payment_method' => 'proxypay', 'country' => 'Global', 'active' => 1,
        'proxypay_key' => "  Authorization: Token MockABC123=\r\n", 'proxypay_entity' => ' 00411 ',
        'proxypay_hours' => 24, 'proxypay_sandbox' => 0, 'fee' => '1,25'];
    checkProxy($settings->save() && $settings->refresh() && $settings->proxypay_key === 'MockABC123=' &&
        $settings->proxypay_entity === '00411', 'save and reload pasted key, entity, production mode');
    foreach (['proxypay_key' => "bad\nkey", 'proxypay_entity' => '00000', 'proxypay_hours' => 0,
        'proxypay_sandbox' => 3, 'fee' => 100] as $field => $invalid) {
        $settings->$field = $invalid;
        checkProxy(!$settings->save() && array_keys($settings->getErrors()) === [$field], 'error attributed to ' . $field);
        $settings->refresh();
    }
    $db->createCommand('CREATE TABLE pkg_user(id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC)')->execute();
    $db->createCommand('CREATE TABLE pkg_refill(id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC, payment INTEGER,
        description TEXT, invoice_number TEXT, image TEXT, date TEXT)')->execute();
    $db->createCommand('CREATE TABLE pkg_proxypay_payment(order_id TEXT PRIMARY KEY, id_user INTEGER, id_method INTEGER,
        owner_id INTEGER, sandbox INTEGER, entity_id INTEGER, reference_id INTEGER, payment_id INTEGER, amount NUMERIC,
        credit NUMERIC, created_at TEXT, expires_at TEXT, paid_at TEXT, id_refill INTEGER, UNIQUE(sandbox,entity_id,payment_id))')->execute();
}
$db = Yii::app()->db;
$db->createCommand('INSERT INTO pkg_user (id,id_user,credit) VALUES (42,7,10)')->execute();
$user = User::model()->findByPk(42);
$method = (object) ['id' => 5, 'id_user' => 7, 'payment_method' => 'proxypay', 'active' => 1,
    'proxypay_key' => 'mock-secret', 'proxypay_entity' => '00411', 'proxypay_hours' => 24,
    'proxypay_sandbox' => 1, 'min' => 1, 'max' => 5000, 'fee' => '1.25'];
$api = new ProxyStub;
checkProxy($api->response('POST', 200, '325680000') === '325680000' &&
    $api->response('PUT', 204, '') === '', 'successful reference responses');
foreach ([
    ['POST', 401, 'private', 0, 'POST-HTTP-401'],
    ['PUT', 400, '[{"param":"amount","message":"private"}]', 0, 'PUT-HTTP-400-AMOUNT'],
    ['PUT', 400, '{"errors":[{"param":"private"}]}', 0, 'PUT-HTTP-400'],
    ['POST', 503, '<html>private</html>', 0, 'POST-HTTP-503'],
    ['POST', 0, false, 28, 'POST-CURL-28'],
] as [$verb, $status, $body, $errno, $code]) {
    try {
        $api->response($verb, $status, $body, $errno);
        throw new Exception('Expected ' . $code);
    } catch (ProxypayCheckoutException $e) {
        checkProxy($e->getMessage() === $code && $e->getCode() === $status, 'safe diagnosis ' . $code);
    }
}
$url = 'https://example.invalid/index.php/proxypay/webhook?id_method=5';
foreach (['0', '5001', '1.005', '1e2', '-10'] as $bad) {
    rejectProxy(fn() => $api->quote($method, $user, $bad, 'AOA'), 'invalid amount ' . $bad);
}
rejectProxy(fn() => $api->quote($method, $user, '10', 'USD'), 'wrong currency');
$method->id_user = 1;
rejectProxy(fn() => $api->quote($method, $user, '10', 'Kz'), 'wrong reseller');
$method->id_user = 7;
$deliver = function ($event) use ($method, $api) {
    $raw = json_encode($event);
    $api->webhook($method, $raw, hash_hmac('sha256', $raw, $method->proxypay_key));
};
$balance = fn() => (float) User::model()->findByPk(42)->credit;
foreach ([1, 0] as $sandbox) {
    $method->proxypay_sandbox = $sandbox;
    $order = $api->create($method, $user, '1000', 'AOA', $url);
    checkProxy($api->payload['amount'] === '1000.00' && $api->payload['custom_fields']['callback_url'] === $url &&
        $order['credit'] === '987.50', 'amount, fee and callback');
    $event = ['id' => 156200026356, 'datetime' => gmdate('c'), 'amount' => '1000.00', 'entity_id' => 411,
        'reference_id' => 123456789, 'custom_fields' => $api->payload['custom_fields']];
    rejectProxy(fn() => $api->webhook($method, json_encode($event), 'invalid'), 'bad signature');
    foreach (['amount' => '999.99', 'reference_id' => 1, 'entity_id' => 12, 'datetime' => gmdate('c', time()+90000)] as $key => $value) {
        rejectProxy(fn() => $deliver([$key => $value] + $event), 'invalid ' . $key);
    }
    $method->proxypay_sandbox = 1 - $sandbox;
    rejectProxy(fn() => $deliver($event), 'environment mismatch');
    $method->proxypay_sandbox = $sandbox;
    $deliver($event);
    $deliver($event);
    rejectProxy(fn() => $deliver(['id' => 99] + $event), 'second payment for same order');
    checkProxy($balance() === ($sandbox ? 10.0 : 997.50) && (int) Refill::model()->count() === 1 - $sandbox &&
        ServicesProcess::$calls === 1 - $sandbox, 'idempotent settlement sandbox=' . $sandbox);
}
$other = $api->create($method, $user, '1000', 'Kz', $url);
$event['custom_fields'] = $api->payload['custom_fields'];
try {
    $deliver($event);
    throw new Exception('Duplicate payment accepted on another order');
} catch (CDbException $e) {
    checkProxy($balance() === 997.50 && (int) Refill::model()->count() === 1, 'transaction rollback on duplicate payment ID');
}
