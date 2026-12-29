<?php
// Run with php protected/tests/ServiceCancelRefundTest.php (requires pdo_sqlite and the faketime command).
// The refund depends on today's date, so every case runs in its own PHP process with a fixed clock.
if (PHP_SAPI !== 'cli') {
    exit;
}

// name => [price, activated, months paid, cancelled, expected refund, return_credit, time zone]
$cases = [
    // 22 of 31 days used, 31 - 22
    'January service cancelled in February'     => [31, '2027-01-10 10:00:00', 1, '2027-02-01 10:00:00', 9],
    // 19 of 28 days used, 28 - 19
    'February service cancelled in March'       => [28, '2027-02-10 10:00:00', 1, '2027-03-01 10:00:00', 9],
    // 29 of 31 days used, 31 - 29
    'refund still due near the end'             => [31, '2027-01-10 10:00:00', 1, '2027-02-08 10:00:00', 2],
    // 10 of 30 days used, 30 - 10
    'same month (control)'                      => [30, '2027-04-10 10:00:00', 1, '2027-04-20 10:00:00', 20],
    // second period, March 10 to April 10, 22 of 31 days used
    'second paid month'                         => [31, '2027-02-10 10:00:00', 2, '2027-04-01 10:00:00', 9],
    // PHP adds one month to January 31 as March 3, so this period is March 3 to 31, 14 of 28 days used
    'activated on the 31st'                     => [28, '2027-01-31 10:00:00', 2, '2027-03-17 10:00:00', 14],
    // clocks go forward on March 14: the period has 743 hours and 504 are left, 74.30 * 504 / 743
    'daylight saving change'                    => [74.3, '2027-03-10 10:00:00', 1, '2027-03-20 10:00:00', 50.4, 1, 'America/New_York'],
    'cancelled at once'                         => [28, '2027-02-10 10:00:00', 1, '2027-02-10 10:00:00', 28],
    // 1 of 744 hours left, 74.40 / 744
    'one hour before the due time'              => [74.4, '2027-01-10 10:00:00', 1, '2027-02-10 09:00:00', 0.1],
    'at the due time'                           => [31, '2027-01-10 10:00:00', 1, '2027-02-10 10:00:00', 0],
    'later on the due day'                      => [31, '2027-01-10 10:00:00', 1, '2027-02-10 18:00:00', 0],
    'short period, later on the due day'        => [28, '2027-02-10 10:00:00', 1, '2027-03-10 18:00:00', 0],
    'after the due day'                         => [31, '2027-01-10 10:00:00', 1, '2027-02-12 10:00:00', 0],
    'return credit switched off'                => [31, '2027-01-10 10:00:00', 1, '2027-02-01 10:00:00', 0, 0],
];

if (! isset($argv[1])) {
    $failures = 0;
    foreach ($cases as $name => $case) {
        $clock  = new DateTime($case[3], new DateTimeZone($case[6] ?? 'UTC'));
        $output = [];
        exec('TZ=UTC faketime -f ' . escapeshellarg(gmdate('Y-m-d H:i:s', $clock->getTimestamp())) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1', $output, $status);
        $failures += $status === 0 ? 0 : 1;
        echo $status === 0 ? 'PASS' : 'FAIL', ": $name", $status === 0 ? '' : ' - ' . implode(' ', $output), "\n";
    }
    exit($failures ? 1 : 0);
}

list($price, $activated, $months, $cancelled, $refund, $returnCredit, $timeZone) = $cases[$argv[1]] + [5 => 1, 6 => 'UTC'];

$root = dirname(__DIR__, 2);
chdir($root);
require $root . '/yii/framework/yii.php';

class Mail
{
    public static $TYPE_SERVICES_RELEASED = 'services_released';
    public static $SERVICE_NAME           = '$service_name$';
    public static $SERVICE_PRICE          = '$service_price$';
    public function __construct($type, $id_user) {}
    public function replaceInEmail($key, $value) {}
    public function send() {}
}

$app = Yii::createWebApplication([
    'basePath'   => $root . '/protected',
    'import'     => ['application.models.*', 'application.components.*'],
    'components' => ['db' => [
        'class'            => 'CDbConnection',
        'connectionString' => 'sqlite::memory:',
    ]],
]);
date_default_timezone_set($timeZone);
if (date('Y-m-d H:i:s') !== $cancelled) {
    echo 'the clock is not fixed: ', date('Y-m-d H:i:s');
    exit(2);
}

foreach ([
    'CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, id_user INTEGER, id_group INTEGER, id_plan INTEGER, username TEXT, password TEXT, credit NUMERIC, contract_value NUMERIC, '
        . 'id_offer, active, enableexpire, expiredays, typepaid, creditlimit, credit_notification, sipaccountlimit, restriction, '
        . 'callingcard_pin, callshop, plan_day, active_paypal, boleto, boleto_day, calllimit, disk_space, id_group_agent, cpslimit, '
        . 'restriction_use, credit_notification_daily, email_services, email_did, inbound_call_limit, language, mix_monitor_format, '
        . 'calllimit_error, zipcode, phone, mobile, vat, telegram_id, telegram_username, city, state, country, loginkey, lastname, '
        . 'firstname, redial, neighborhood, company_website, dist, address, email, email2, doc, description, prefix_local, '
        . 'expirationdate, lastuse, company_name, commercial_name)',
    'CREATE TABLE pkg_services (id INTEGER PRIMARY KEY, name TEXT, type TEXT, price NUMERIC, calllimit INTEGER, return_credit INTEGER)',
    'CREATE TABLE pkg_services_use (id INTEGER PRIMARY KEY, id_user INTEGER, id_services INTEGER, reservationdate TEXT, releasedate TEXT, status INTEGER, month_payed INTEGER, reminded INTEGER)',
    'CREATE TABLE pkg_refill (id INTEGER PRIMARY KEY, id_user INTEGER, credit NUMERIC, description TEXT, payment INTEGER, invoice_number TEXT, image TEXT, date TEXT)',
    "INSERT INTO pkg_user (id, id_user, id_group, username, password, credit, contract_value, calllimit, callingcard_pin) VALUES (2, 1, 3, 'client', 'user-pass', 100, 0, 12, 1)",
    "INSERT INTO pkg_services (id, name, type, price, calllimit, return_credit) VALUES (1, 'Ten more calls', 'calllimit', $price, 10, $returnCredit)",
    "INSERT INTO pkg_services_use (id, id_user, id_services, reservationdate, status, month_payed, reminded) VALUES (1, 2, 1, '$activated', 1, $months, 0)",
] as $sql) {
    $app->db->createCommand($sql)->execute();
}

ob_start();
try {
    ServicesProcess::release(1);
} catch (Throwable $e) {
    ob_end_clean();
    echo get_class($e), ': ', $e->getMessage();
    exit(2);
}
$response = json_decode(ob_get_clean(), true);

$user    = $app->db->createCommand('SELECT credit, calllimit FROM pkg_user WHERE id = 2')->queryRow();
$service = $app->db->createCommand('SELECT status, releasedate FROM pkg_services_use WHERE id = 1')->queryRow();
$refills = $app->db->createCommand('SELECT credit FROM pkg_refill WHERE id_user = 2 AND payment = 1')->queryColumn();

$checks = [
    'balance change'  => [(float) $refund, round($user['credit'] - 100, 4)],
    'refill rows'     => [$refund > 0 ? [(float) $refund] : [], array_map(function ($credit) {
        return round($credit, 4);
    }, $refills)],
    'service status'  => [0, (int) $service['status']],
    'release date'    => [$cancelled, $service['releasedate']],
    'response'        => [true, $response['success'] ?? null],
];
if ($refund > 0) {
    $checks['call limit without the service'] = [2, (int) $user['calllimit']];
}
$failed = 0;
foreach ($checks as $name => $check) {
    if ($check[0] !== $check[1]) {
        $failed = 1;
        echo $name, ': expected ', json_encode($check[0]), ', got ', json_encode($check[1]), '; ';
    }
}
exit($failed);
