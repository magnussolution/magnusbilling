<?php

/** CLI registry. Per-agent credentials live only in the protected secrets file. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2) . '/protected/components/IaagentService.php';
function validAgentUrl(string $url): bool
{
    $u = parse_url(trim($url));
    return $u && ($u['scheme'] ?? '') === 'https' && !empty($u['host']) && !isset($u['user']) && !isset($u['pass']) && !isset($u['query']) && !isset($u['fragment']);
}
function safeAgentRow(array $row, array $secrets): array
{
    $a = $secrets['agents'][(string)$row['id']] ?? [];
    unset($row['backend_credential'], $row['api_key'], $row['openai_api_key'], $row['webhook_secret']);
    $row['openai_api_key_configured'] = !empty($a['api_key']);
    $row['openai_project_id_configured'] = !empty($a['project_id']);
    $row['openai_webhook_secret_configured'] = !empty($a['webhook_secret']);
    $row['backend_credential_configured'] = !empty($a['backend_credential']);
    return $row;
}
try {
    $db = IaagentService::db();
    $action = $argv[1] ?? 'help';
    $secrets = IaagentService::secrets();
    $agents = $secrets['agents'] ?? [];
    if (!is_array($agents)) $agents = [];
    if ($action === 'list' || $action === 'show') {
        $rows = $action === 'list' ? $db->query('SELECT * FROM pkg_ia_agent ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) : [];
        if ($action === 'show') {
            $q = $db->prepare('SELECT * FROM pkg_ia_agent WHERE id=?');
            $q->execute([(int)($argv[2] ?? 0)]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('Agent not found');
            $rows = [$row];
        }
        foreach ($rows as &$r) $r = safeAgentRow($r, $secrets);
        unset($r);
        echo json_encode($action === 'list' ? $rows : $rows[0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit;
    }
    if (in_array($action, ['create', 'update'], true)) {
        $input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new RuntimeException('JSON object required on stdin');
        $allowed = ['id_user', 'name', 'model', 'language', 'voice', 'activated', 'record_call', 'backend_url', 'share_openai_credentials', 'api_key', 'project_id', 'webhook_secret', 'backend_credential'];
        if (array_diff(array_keys($input), $allowed)) throw new RuntimeException('Unknown field');
        $newSecrets = [];
        foreach (['api_key', 'project_id', 'webhook_secret', 'backend_credential'] as $f) if (array_key_exists($f, $input)) {
            $v = trim((string)$input[$f]);
            if ($v === '') throw new RuntimeException($f . ' must be non-empty');
            $newSecrets[$f] = $v;
            unset($input[$f]);
        }
        if ($action === 'create') {
            foreach (['id_user', 'name', 'model', 'language', 'voice', 'backend_url'] as $f) if (!isset($input[$f])) throw new RuntimeException($f . ' is required');
            foreach (['api_key', 'project_id', 'webhook_secret', 'backend_credential'] as $f) if (empty($newSecrets[$f])) throw new RuntimeException('All per-agent credentials are required');
            $input['activated'] = $input['activated'] ?? 1;
            $input['record_call'] = $input['record_call'] ?? 0;
            $input['share_openai_credentials'] = $input['share_openai_credentials'] ?? 0;
            if ((int)$input['id_user'] < 1 || trim((string)$input['name']) === '' || !in_array($input['model'], IaagentService::MODELS, true) || !preg_match('/^[a-z]{2,3}(?:-[a-zA-Z]{2,8})?$/D', (string)$input['language']) || trim((string)$input['voice']) === '' || !validAgentUrl((string)$input['backend_url']) || !in_array((int)$input['activated'], [0, 1], true) || !in_array((int)$input['record_call'], [0, 1], true) || !in_array((int)$input['share_openai_credentials'], [0, 1], true) || !preg_match('/^proj_[a-zA-Z0-9_-]+$/D', $newSecrets['project_id'])) throw new RuntimeException('Invalid agent metadata or OpenAI project ID');
            $fields = array_keys($input);
            $q = $db->prepare('INSERT INTO pkg_ia_agent(' . implode(',', $fields) . ') VALUES(' . implode(',', array_fill(0, count($fields), '?')) . ')');
            $q->execute(array_values($input));
            $id = (int)$db->lastInsertId();
            $agents[(string)$id] = $newSecrets;
            $secrets['agents'] = $agents;
            IaagentService::writeSecrets($secrets);
            IaagentService::loadAgent($id, (int)$input['id_user']);
            echo 'Created agent ' . $id . PHP_EOL;
            exit;
        }
        $id = (int)($argv[2] ?? 0);
        $q = $db->prepare('SELECT * FROM pkg_ia_agent WHERE id=?');
        $q->execute([$id]);
        $old = $q->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Agent not found');
        if (isset($input['id_user']) && (int)$input['id_user'] !== (int)$old['id_user']) throw new RuntimeException('Agent ownership cannot be changed');
        unset($input['id_user']);
        $candidate = array_merge($old, $input);
        if (trim((string)$candidate['name']) === '' || !in_array($candidate['model'], IaagentService::MODELS, true) || !preg_match('/^[a-z]{2,3}(?:-[a-zA-Z]{2,8})?$/D', (string)$candidate['language']) || trim((string)$candidate['voice']) === '' || !validAgentUrl((string)$candidate['backend_url']) || !in_array((int)$candidate['activated'], [0, 1], true) || !in_array((int)$candidate['record_call'], [0, 1], true) || !in_array((int)($candidate['share_openai_credentials'] ?? 0), [0, 1], true)) throw new RuntimeException('Invalid agent metadata');
        $effective = array_merge($agents[(string)$id] ?? [], $newSecrets);
        if (!preg_match('/^proj_[a-zA-Z0-9_-]+$/D', (string)($effective['project_id'] ?? ''))) throw new RuntimeException('Agent OpenAI project ID is not configured');
        $fields = array_keys($input);
        if ($fields) {
            $q = $db->prepare('UPDATE pkg_ia_agent SET ' . implode(',', array_map(function ($f) {
                return '`' . $f . '`=?';
            }, $fields)) . ' WHERE id=?');
            $values = array_values($input);
            $values[] = $id;
            $q->execute($values);
        }
        if ($newSecrets) {
            $agents[(string)$id] = $effective;
            $secrets['agents'] = $agents;
            IaagentService::writeSecrets($secrets);
        }
        IaagentService::loadAgent($id, (int)$old['id_user']);
        if (!$fields && !$newSecrets) throw new RuntimeException('No fields supplied');
        echo 'Updated agent ' . $id . PHP_EOL;
        exit;
    }
    if ($action === 'link') {
        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT x.*,d.id_user AS did_owner FROM pkg_did_destination x JOIN pkg_did d ON d.id=x.id_did WHERE x.id=? FOR UPDATE');
            $q->execute([(int)($argv[2] ?? 0)]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['id_user'] !== (int)$row['did_owner']) throw new RuntimeException('Invalid DID destination owner');
            $agent = IaagentService::loadAgent((int)($argv[3] ?? 0), (int)$row['did_owner']);
            $q = $db->prepare('UPDATE pkg_did_destination SET voip_call=12,id_ia_agent=? WHERE id=?');
            $q->execute([$agent['id'], (int)$row['id']]);
            $db->commit();
            echo 'Linked destination ' . (int)$row['id'] . ' to agent ' . $agent['id'] . PHP_EOL;
            exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    echo "Usage: php manage.php list | show ID | create < agent.json | update ID < changes.json | link DESTINATION_ID AGENT_ID\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
