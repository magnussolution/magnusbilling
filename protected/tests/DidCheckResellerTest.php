<?php
// Run with php protected/tests/DidCheckResellerTest.php (requires pdo_sqlite).
// The schema and fixtures live in a private in-memory database.
if (PHP_SAPI !== 'cli') {
    exit;
}

$root = dirname(__DIR__, 2);
chdir($root);
date_default_timezone_set('UTC');
require $root . '/yii/framework/yii.php';

class Mail
{
    public static $TYPE_REFILL           = 'refill';
    public static $TYPE_DID_PAID         = 'did_paid';
    public static $TYPE_DID_UNPAID       = 'did_unpaid';
    public static $TYPE_DID_RELEASED     = 'did_released';
    public static $DESCRIPTION           = '$description$';
    public static $BALANCE_REMAINING_KEY = '$balance_remaining$';
    public static $DID_NUMBER_KEY        = '$did$';
    public static $DID_COST_KEY          = '$did_cost$';
    public static $DAY_REMAINING_KEY     = '$days_remaining$';
    public static $NEXT_DUE_DATE         = '$next_due_date$';
    public static $ITEM_ID_KEY           = '$itemID$';
    public static $ITEM_AMOUNT_KEY       = '$itemAmount$';
    public function __construct($type, $id_user = null, $id_agent = null) {}
    public function replaceInEmail($key, $val) {}
    public function send($to_email = null) {}
}

$app = Yii::createConsoleApplication([
    'basePath'   => $root . '/protected',
    'import'     => ['application.models.*', 'application.components.*', 'application.commands.*'],
    'components' => ['db' => [
        'class'            => 'CDbConnection',
        'connectionString' => 'sqlite::memory:',
    ]],
]);
define('LOGFILE', '/dev/null');
$db = $app->db;

// Build the needed tables from the columns and defaults in script/database.sql.
$schema = file_get_contents($root . '/script/database.sql');
foreach (['pkg_configuration', 'pkg_user', 'pkg_did', 'pkg_did_use', 'pkg_did_destination',
    'pkg_did_history', 'pkg_refill', 'pkg_services', 'pkg_services_use'] as $table) {
    preg_match("/CREATE TABLE `$table` \((.*?)\n\)/s", $schema, $create);
    preg_match_all("/^  `(\w+)` (\w+)[^\n]*?(DEFAULT (?:'[^']*'|CURRENT_TIMESTAMP))?,?$/m", $create[1], $columns, PREG_SET_ORDER);
    $definitions = [];
    foreach ($columns as $column) {
        $type          = preg_match('/int$/', $column[2]) ? 'INTEGER' : (in_array($column[2], ['decimal', 'float']) ? 'NUMERIC' : 'TEXT');
        $definitions[] = $column[1] === 'id' ? 'id INTEGER PRIMARY KEY' : "$column[1] $type " . ($column[3] ?? '');
    }
    $db->createCommand("CREATE TABLE $table (" . implode(', ', $definitions) . ')')->execute();
}

const RESELLER = 2;
const CUSTOMER = 3;
const DIRECT   = 4;

function setConfig($key, $value)
{
    $db = Yii::app()->db;
    $db->createCommand()->delete('pkg_configuration', 'config_key = :key', [':key' => $key]);
    $db->createCommand()->insert('pkg_configuration', [
        'config_key' => $key, 'config_value' => $value, 'config_group_title' => 'global', 'status' => 1,
    ]);
}

// Start again with a reseller, the reseller's customer and a direct client.
function resetData($reseller = [])
{
    $db = Yii::app()->db;
    foreach (['pkg_refill', 'pkg_did_history', 'pkg_did_use', 'pkg_did'] as $table) {
        $db->createCommand()->delete($table);
    }
    foreach ([DIRECT, CUSTOMER, RESELLER] as $id) {
        $db->createCommand()->delete('pkg_user', 'id = :id', [':id' => $id]);
    }
    foreach ([
        ['id' => RESELLER, 'id_user' => 1, 'id_group' => 2, 'username' => 'reseller'] + $reseller + ['credit' => 100],
        ['id' => CUSTOMER, 'id_user' => RESELLER, 'id_group' => 3, 'username' => 'customer', 'credit' => 20],
        ['id' => DIRECT, 'id_user' => 1, 'id_group' => 3, 'username' => 'direct', 'credit' => 100],
    ] as $user) {
        $db->createCommand()->insert('pkg_user', $user + ['password' => 'user-pass', 'callingcard_pin' => 1000 + $user['id']]);
    }
}

function addDid($id, $id_user, $reserved, $months)
{
    $db = Yii::app()->db;
    $db->createCommand()->insert('pkg_did', [
        'id' => $id, 'id_user' => $id_user, 'did' => "555000$id", 'fixrate' => 5, 'reserved' => 1,
    ]);
    $db->createCommand()->insert('pkg_did_use', [
        'id' => $id, 'id_user' => $id_user, 'id_did' => $id, 'status' => 1, 'month_payed' => $months,
        'reservationdate' => date('Y-m-d H:i:s', strtotime($reserved)),
    ]);
}

function runCommand($times = 1)
{
    while ($times--) {
        $command         = new DidCheckCommand('didcheck', null);
        $command->config = LoadConfig::getConfig();
        $command->run([]);
    }
}

// Balance, followed by one "amount description" line per refill row.
function account($id)
{
    $db      = Yii::app()->db;
    $account = [(float) $db->createCommand("SELECT credit FROM pkg_user WHERE id = $id")->queryScalar()];
    foreach ($db->createCommand("SELECT credit, description FROM pkg_refill WHERE id_user = $id ORDER BY id")->queryAll() as $row) {
        $account[] = (float) $row['credit'] . ' ' . $row['description'];
    }
    return $account;
}

// [months paid, in use] for each DID.
function dids()
{
    $rows = Yii::app()->db->createCommand('SELECT month_payed, status FROM pkg_did_use ORDER BY id')->queryAll();
    return array_map(fn($row) => [(int) $row['month_payed'], (int) $row['status']], $rows);
}

$failures = 0;
$finished = false;
// The command calls exit when no DID is in use, which must not look like a pass.
register_shutdown_function(function () use (&$finished) {
    if (! $finished) {
        echo "FAIL: the test stopped early\n";
        exit(1);
    }
});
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
        $actual === $expected ? '' : ' - got ' . json_encode($actual), "\n";
}

setConfig('service_daytopay', 5);
setConfig('admin_received_email', 0);
setConfig('charge_did_services_before_due_date', 1);

// Twelve months paid, the next one due in two days or two days ago. Payment opens
// five days before the due date, so these reach the two branches that charge.
$branches = ['before the due date' => '-12 months +2 days', 'past the due date' => '-12 months -2 days'];

foreach ($branches as $when => $reserved) {
    $charge = function ($id_user, $times, $reseller = []) use ($reserved) {
        resetData($reseller);
        addDid(1, $id_user, $reserved, 12);
        runCommand($times);
        return [account(RESELLER), account(CUSTOMER), account(DIRECT), dids()];
    };
    $paid = '-5 Monthly payment DID 5550001, Old credit ';

    check("reseller pays, $when", [[95.0, $paid . '100'], [20.0], [100.0], [[13, 1]]],
        fn() => $charge(CUSTOMER, 1));
    check("reseller pays once when run twice, $when", [[95.0, $paid . '100'], [20.0], [100.0], [[13, 1]]],
        fn() => $charge(CUSTOMER, 2));
    check("postpaid reseller pays from the credit limit, $when", [[-5.0, $paid . '0'], [20.0], [100.0], [[13, 1]]],
        fn() => $charge(CUSTOMER, 1, ['credit' => 0, 'typepaid' => 1, 'creditlimit' => 10]));
    check("direct client pays, $when", [[100.0], [20.0], [95.0, $paid . '100'], [[13, 1]]],
        fn() => $charge(DIRECT, 1));

    // The DID is kept until the due date and released after it.
    $kept = $when === 'before the due date' ? 1 : 0;
    check("reseller without enough credit is not charged, $when", [[4.0], [20.0], [100.0], [[12, $kept]]],
        fn() => $charge(CUSTOMER, 1, ['credit' => 4]));
    check("postpaid reseller over the credit limit is not charged, $when", [[-7.0], [20.0], [100.0], [[12, $kept]]],
        fn() => $charge(CUSTOMER, 1, ['credit' => -7, 'typepaid' => 1, 'creditlimit' => 10]));
    check("credit for one of two DIDs, $when", [[3.0, $paid . '8'], [[13, 1], [12, $kept]]],
        function () use ($reserved) {
            resetData(['credit' => 8]);
            addDid(1, CUSTOMER, $reserved, 12);
            addDid(2, CUSTOMER, $reserved, 12);
            runCommand();
            return [account(RESELLER), dids()];
        });
}

// 100 less the first month paid at assignment is 95; eleven more months leave 40.
check('eleven months cost the reseller 55', [40.0, 11, -55.0, [[12, 1]]], function () {
    resetData(['credit' => 95]);
    addDid(1, CUSTOMER, '-11 months -2 days', 1);
    runCommand(12);
    $rows = array_slice(account(RESELLER), 1);
    return [account(RESELLER)[0], count($rows), array_sum(array_map('floatval', $rows)), dids()];
});

check('a failed balance update rolls back the payment and the cron can retry', [
    [[100.0], [[12, 1]]],
    [[95.0, '-5 Monthly payment DID 5550001, Old credit 100'], [[13, 1]]],
], function () use ($branches, $db) {
    resetData();
    addDid(1, CUSTOMER, $branches['past the due date'], 12);
    $db->createCommand("CREATE TRIGGER fail_did_debit BEFORE UPDATE OF credit ON pkg_user "
        . "BEGIN SELECT RAISE(ABORT, 'simulated debit failure'); END")->execute();
    try {
        runCommand();
        throw new RuntimeException('Expected the simulated debit failure');
    } catch (CDbException $e) {
        if (strpos($e->getMessage(), 'simulated debit failure') === false) {
            throw $e;
        }
        $rolledBack = [account(RESELLER), dids()];
    } finally {
        $db->createCommand('DROP TRIGGER fail_did_debit')->execute();
    }
    runCommand(2);
    return [$rolledBack, [account(RESELLER), dids()]];
});

check('a stale cron snapshot cannot charge a month twice', [
    [95.0, '-5 Monthly payment DID 5550001, Old credit 100'],
    [[13, 1]],
], function () use ($branches) {
    resetData();
    addDid(1, CUSTOMER, $branches['past the due date'], 12);
    $staleDidUse = DidUse::model()->findByPk(1);
    runCommand();
    $command = new DidCheckCommand('didcheck', null);
    $charge = new ReflectionMethod($command, 'chargeMonthlyDid');
    $charge->invoke($command, $staleDidUse, RESELLER);
    return [account(RESELLER), dids()];
});

setConfig('charge_did_services_before_due_date', 0);
check('no charge before the due date when that setting is off', [[100.0], [[12, 1]]], function () use ($branches) {
    resetData();
    addDid(1, CUSTOMER, $branches['before the due date'], 12);
    runCommand();
    return [account(RESELLER), dids()];
});

$finished = true;
exit($failures ? 1 : 0);
