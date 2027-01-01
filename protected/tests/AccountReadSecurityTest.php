<?php
// Run with php protected/tests/AccountReadSecurityTest.php (requires pdo_sqlite).
if (PHP_SAPI !== 'cli') {
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$root = dirname(__DIR__, 2);
chdir($root);
require $root . '/yii/framework/yii.php';

$app = Yii::createWebApplication([
    'basePath' => $root . '/protected',
    'import' => ['application.components.*', 'application.models.*', 'application.controllers.*'],
    'components' => [
        'db' => ['class' => 'CDbConnection', 'connectionString' => 'sqlite::memory:'],
        'session' => ['class' => 'CHttpSession', 'autoStart' => false],
    ],
]);

$_SESSION = [
    'id_user' => 2,
    'user_type' => 3,
    'isAdmin' => false,
    'isAgent' => false,
    'isClient' => true,
    'action' => ['user' => 'r', 'did' => 'r'],
];

$app->db->createCommand('CREATE TABLE pkg_user (
    id INTEGER PRIMARY KEY, id_user INTEGER, username TEXT, password TEXT,
    google_authenticator_key TEXT, callingcard_pin INTEGER, loginkey TEXT, credit INTEGER,
    id_group INTEGER, email TEXT, active INTEGER DEFAULT 1, googleAuthenticator_enable INTEGER DEFAULT 0,
    firstname TEXT, lastname TEXT
)')->execute();
$app->db->createCommand('CREATE TABLE pkg_group_user (id INTEGER PRIMARY KEY, id_user_type INTEGER)')->execute();
$app->db->createCommand('CREATE TABLE pkg_log (
    id INTEGER PRIMARY KEY, id_user INTEGER, id_log_actions INTEGER, ip TEXT, description TEXT, date TEXT
)')->execute();
$app->db->createCommand('CREATE TABLE pkg_did (
    id INTEGER PRIMARY KEY, id_user INTEGER, reserved INTEGER, activated INTEGER
)')->execute();
$app->db->createCommand('CREATE TABLE pkg_sip (id INTEGER PRIMARY KEY, id_user INTEGER)')->execute();

foreach ([1 => 'operator', 2 => 'customer'] as $id => $username) {
    $app->db->createCommand()->insert('pkg_group_user', ['id' => $id, 'id_user_type' => $id === 1 ? 1 : 3]);
    $app->db->createCommand()->insert('pkg_user', [
        'id' => $id,
        'id_user' => 1,
        'id_group' => $id,
        'username' => $username,
        'password' => 'fixture password',
        'google_authenticator_key' => 'fixture seed',
        'callingcard_pin' => 123456,
        'loginkey' => 'fixture key',
        'credit' => 0,
    ]);
}

foreach ([[1, 2, 1, 1], [2, null, 0, 1], [3, null, 0, 0]] as [$id, $owner, $reserved, $active]) {
    $app->db->createCommand()->insert('pkg_did', [
        'id' => $id, 'id_user' => $owner, 'reserved' => $reserved, 'activated' => $active,
    ]);
}

function readRows($controller, $model, $action, $query = [])
{
    $controller->controllerName = $controller->id;
    $controller->modelName = get_class($model);
    $controller->abstractModel = $controller->instanceModel = $model;
    $controller->extraValues = [];
    $controller->join = '';
    $_GET = $query + ['start' => '0', 'limit' => '25'];

    ob_start();
    $ran = (new CInlineAction($controller, $action))->runWithParams($_GET);
    $response = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    if (!$ran || (int) $response['count'] !== count($response['rows'])) {
        throw new RuntimeException('Invalid listing response');
    }
    return $response['rows'];
}

if ((new ReflectionMethod(UserController::class, 'actionRead'))->getNumberOfParameters() !== 0) {
    throw new RuntimeException('Public lists must take no bound arguments');
}
foreach ([[], ['condition' => 'unused', 'asJson' => '0'], ['condition' => ['unused']]] as $query) {
    $rows = readRows(new UserController('user'), User::model(), 'read', $query);
    if (array_map('intval', array_column($rows, 'id')) !== [2]) {
        throw new RuntimeException('Customer listing must use its account scope');
    }
    if (array_intersect(['password', 'google_authenticator_key', 'callingcard_pin', 'loginkey'], array_keys($rows[0]))) {
        throw new RuntimeException('Account credentials were returned');
    }
}

$otherAccountFilter = json_encode([['field' => 'id', 'type' => 'numeric', 'comparison' => 'eq', 'value' => 1]]);
if (readRows(new UserController('user'), User::model(), 'read', ['filter' => $otherAccountFilter])) {
    throw new RuntimeException('Normal filters must also respect account scope');
}

class AccountReportTestController extends UserController
{
    public function sendError($message, $params = [], $statusCode = null)
    {
        throw new InvalidArgumentException($message, $statusCode);
    }
}

$report = new AccountReportTestController('user');
$report->abstractModel = User::model();
if ($report->getColumnsFromReport([['dataIndex' => 'username']], null, 'pdf') !== 'username') {
    throw new RuntimeException('Reports must still support public account fields');
}
foreach (['password', 't.google_authenticator_key', 'CALLINGCARD_PIN'] as $field) {
    try {
        $report->getColumnsFromReport([['dataIndex' => $field]]);
    } catch (InvalidArgumentException $error) {
        if ($error->getCode() === 400) {
            continue;
        }
        throw $error;
    }
    throw new RuntimeException('A credential field was accepted for export');
}

$owned = readRows(new DidController('did'), Did::model(), 'read');
$available = readRows(new DidController('did'), Did::model(), 'readBuy');
if (array_map('intval', array_column($owned, 'id')) !== [1]
    || array_map('intval', array_column($available, 'id')) !== [2]) {
    throw new RuntimeException('Owned and available DIDs must use their respective filters');
}

$account = User::model()->findByPk(1);
$password = 'example administrator password';
foreach ([strtoupper(sha1($password)), password_hash($password, PASSWORD_DEFAULT)] as $stored) {
    $account->password = $stored;
    if (!$account->matchesAdministratorPassword($password)
        || $account->matchesAdministratorPassword('incorrect password')
        || $account->matchesAdministratorPassword($stored)) {
        throw new RuntimeException('Invalid administrator password verification');
    }
}

$connection = $app->db->pdoInstance;
$connection->sqliteCreateCollation('utf8_bin', 'strcmp');
$connection->sqliteCreateFunction('SHA1', 'sha1', 1);
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';

class AccountLoginTestController extends AuthenticationController
{
    public function verifyLogin() {}
    public function checkCaptcha() {}

    protected function establishAuthenticatedSession($modelUser, $sipuserLogin = false)
    {
        Yii::app()->session['id_user'] = (int) $modelUser->id;
    }
}

function loginResult($fields)
{
    $_POST = $_REQUEST = $fields;
    $controller = new AccountLoginTestController('authentication');
    $controller->config = ['global' => ['sipuser_login' => 0]];
    ob_start();
    $controller->actionLogin();
    return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR)['success'];
}

$previousHash = strtoupper(sha1($password));
User::model()->updateByPk(1, ['password' => $previousHash]);
if (loginResult(['user' => 'operator', 'panel_password' => $password]) !== 'operator'
    || !password_verify($password, User::model()->findByPk(1)->password)) {
    throw new RuntimeException('A valid administrator login must upgrade the legacy verifier');
}
if (loginResult(['user' => 'operator', 'panel_password' => $password]) !== 'operator'
    || loginResult(['user' => 'customer', 'password' => strtoupper(sha1('fixture password'))]) !== 'customer') {
    throw new RuntimeException('Current administrator and legacy customer login must work');
}

echo "Account list and administrator password checks passed.\n";
