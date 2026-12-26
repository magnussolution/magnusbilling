<?php
// Run with php protected/tests/CallbackAccessTest.php (requires pdo_sqlite).
if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__, 2);
chdir($root);
require $root . '/yii/framework/yii.php';

class AsteriskAccess
{
    public static $calls = [];
    public static function callFileValue($value) { return $value; }
    public static function buildCallFile($directives, $variables) { return $directives + $variables; }
    public static function generateCallFile($call, $time = 0) { self::$calls[] = $call; }
}

$app = Yii::createWebApplication([
    'basePath'   => $root . '/protected',
    'import'     => ['application.models.*', 'application.components.*'],
    'components' => ['db' => [
        'class'            => 'CDbConnection',
        'connectionString' => 'sqlite::memory:',
    ]],
]);
$pdo = $app->db->pdoInstance;
$pdo->sqliteCreateCollation('utf8_bin', 'strcmp');
$pdo->sqliteCreateFunction('MD5', 'md5', 1);
foreach ([
    'CREATE TABLE pkg_configuration (id INTEGER PRIMARY KEY, config_key TEXT, config_value TEXT, config_group_title TEXT)',
    'CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, id_user INTEGER, id_plan INTEGER, username TEXT, password TEXT, email TEXT, credit NUMERIC, creditlimit NUMERIC, typepaid INTEGER, prefix_local TEXT)',
    'CREATE TABLE pkg_sip (id INTEGER PRIMARY KEY, id_user INTEGER, name TEXT, secret TEXT)',
    'CREATE TABLE pkg_plan (id INTEGER PRIMARY KEY, name TEXT)',
    'CREATE TABLE pkg_prefix (id INTEGER PRIMARY KEY, prefix TEXT)',
    'CREATE TABLE pkg_rate (id INTEGER PRIMARY KEY, id_plan INTEGER, id_prefix INTEGER, id_trunk_group INTEGER, rateinitial NUMERIC, initblock INTEGER, billingblock INTEGER, minimal_time_charge INTEGER, connectcharge NUMERIC, disconnectcharge NUMERIC, additional_grace INTEGER, package_offer INTEGER, status INTEGER)',
    'CREATE TABLE pkg_user_rate (id INTEGER PRIMARY KEY, id_user INTEGER, id_prefix INTEGER, rateinitial NUMERIC, initblock INTEGER, billingblock INTEGER)',
    'CREATE TABLE pkg_trunk_group (id INTEGER PRIMARY KEY, type INTEGER)',
    'CREATE TABLE pkg_trunk_group_trunk (id INTEGER PRIMARY KEY, id_trunk_group INTEGER, id_trunk INTEGER)',
    'CREATE TABLE pkg_trunk (id INTEGER PRIMARY KEY, id_provider INTEGER, trunkcode TEXT, trunkprefix TEXT, removeprefix TEXT, providertech TEXT, status INTEGER)',
    'CREATE TABLE pkg_rate_provider (id INTEGER PRIMARY KEY, id_provider INTEGER, id_prefix INTEGER, buyrate NUMERIC)',
    "INSERT INTO pkg_user VALUES (2, 1, 1, 'client', 'user-pass', 'client@example.test', 10, 0, 0, '')",
    "INSERT INTO pkg_sip VALUES (1, 2, 'phone', 'sip-pass')",
    "INSERT INTO pkg_plan VALUES (1, 'plan')",
    "INSERT INTO pkg_prefix VALUES (1, '44')",
    'INSERT INTO pkg_rate VALUES (1, 1, 1, 1, 0.1, 1, 1, 0, 0, 0, 0, 0, 1)',
    'INSERT INTO pkg_trunk_group VALUES (1, 1)',
    'INSERT INTO pkg_trunk_group_trunk VALUES (1, 1, 1)',
    "INSERT INTO pkg_trunk VALUES (1, 1, 'trunk', '', '', 'PJSIP', 1)",
    'INSERT INTO pkg_rate_provider VALUES (1, 1, 1, 0.01)',
] as $sql) {
    $app->db->createCommand($sql)->execute();
}

$failures = 0;
function check($name, $expected, $test)
{
    global $failures;
    try {
        $actual = $test();
    } catch (Throwable $e) {
        $actual = get_class($e) . ': ' . $e->getMessage();
    }
    $failures += $actual === $expected ? 0 : 1;
    echo $actual === $expected ? 'PASS' : 'FAIL', ": $name",
        $actual === $expected ? '' : ' - got ' . var_export($actual, true), "\n";
}

$login = function ($user, $password) {
    $modelSip = AccessManager::checkAccess($user, md5($password));
    return isset($modelSip->id) ? (int) $modelSip->id_user : null;
};
check('SIP credentials', 2, fn() => $login('phone', 'sip-pass'));
check('user credentials', 2, fn() => $login('client', 'user-pass'));
check('email credentials', 2, fn() => $login('client@example.test', 'user-pass'));
check('wrong password', null, fn() => $login('phone', 'user-pass'));

require $root . '/protected/controllers/Call0800WebController.php';
$_GET['l'] = 'phone|' . md5('sip-pass') . '|442079460000|442079460001';
$callback = function () {
    AsteriskAccess::$calls = [];
    ob_start();
    try {
        (new Call0800WebController('call0800Web'))->actionCallback();
    } finally {
        $output = ob_get_clean();
    }
    $calls = AsteriskAccess::$calls;
    return [$output, count($calls), $calls[0]['Channel'] ?? null, $calls[0]['SECCALL'] ?? null];
};
$expected = ['CallBack Success', 1, 'PJSIP/trunk/442079460000', '442079460001'];
check('callback without a custom user rate', $expected, $callback);
$app->db->createCommand('INSERT INTO pkg_user_rate VALUES (1, 2, 1, 0.2, 6, 6)')->execute();
check('callback with a custom user rate', $expected, $callback);

exit($failures ? 1 : 0);
