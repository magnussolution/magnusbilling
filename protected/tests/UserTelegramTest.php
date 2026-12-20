<?php
// Run with php protected/tests/UserTelegramTest.php (requires pdo_sqlite).
if (PHP_SAPI !== 'cli') {
    exit;
}

require __DIR__ . '/../../yii/framework/yii.php';
require __DIR__ . '/../components/Model.php';
require __DIR__ . '/../models/User.php';
require __DIR__ . '/../components/BaseController.php';
require __DIR__ . '/../components/Controller.php';
require __DIR__ . '/../controllers/UserController.php';

require __DIR__ . '/../models/Sip.php';

$app = Yii::createConsoleApplication([
    'basePath' => dirname(__DIR__),
    'components' => ['db' => [
        'class' => 'CDbConnection',
        'connectionString' => 'sqlite::memory:',
    ]],
]);
$app->db->createCommand("CREATE TABLE pkg_user (
    id INTEGER PRIMARY KEY, id_offer INTEGER DEFAULT 0, contract_value INTEGER DEFAULT 0,
    telegram_id VARCHAR(20) DEFAULT '', telegram_username VARCHAR(33) DEFAULT ''
)")->execute();
$app->db->createCommand('CREATE TABLE pkg_sip (id INTEGER PRIMARY KEY, id_user INTEGER)')->execute();
$app->db->createCommand('INSERT INTO pkg_user (id) VALUES (1)')->execute();

$controller = new UserController('user');
$controller->abstractModel = User::model();
foreach ([['9007199254740993', '@example_user'], ['123', 'example_user'], ['', '']] as [$id, $name]) {
    $fields = ['telegram_id' => $id, 'telegram_username' => $name];
    $user = User::model()->findByPk(1);
    $user->attributes = $fields;
    if (!$user->save(true, array_keys($fields))) {
        throw new RuntimeException('Could not save Telegram fields');
    }
    $rows = $controller->getAttributesModels([User::model()->findByPk(1)]);
    $row = json_decode(json_encode($rows), true)[0];
    foreach ($fields as $key => $value) {
        if (($row[$key] ?? null) !== $value) {
            throw new RuntimeException("Unexpected API value for $key");
        }
    }
}
foreach (['telegram_id' => '123x', 'telegram_username' => 'bad name'] as $field => $invalid) {
    $user->$field = $invalid;
    if ($user->validate([$field])) {
        throw new RuntimeException("Invalid $field accepted");
    }
}
echo "Telegram fields passed\n";
