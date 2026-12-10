<?php

/** Native voice-agent routing shared by AGI, Yii webhook and PHP worker. */
class IaagentService
{
    const ROOT = '/var/lib/asterisk/magnusbilling-iaagent';
    const MODELS = ['gpt-realtime', 'gpt-realtime-2.1-mini', 'gpt-live-1.1'];
    public static function secrets()
    {
        return json_decode(file_get_contents('/etc/magnusbilling/iaagent-secrets.json'), true, 32, JSON_THROW_ON_ERROR);
    }
    public static function writeSecrets(array $secrets)
    {
        $path = '/etc/magnusbilling/iaagent-secrets.json';
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($secrets, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) throw new RuntimeException('Secret configuration write failed');
        chown($tmp, 'root');
        chgrp($tmp, 'www-data');
        chmod($tmp, 0640);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Secret configuration commit failed');
        }
    }
    public static function db()
    {
        $s = parse_ini_file('/etc/asterisk/res_config_mysql.conf');
        return new PDO('mysql:host=' . $s['dbhost'] . ';dbname=' . $s['dbname'] . ';charset=utf8mb4', $s['dbuser'], $s['dbpass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    }
    public static function agent(array $row)
    {
        if ((int)($row['activated'] ?? 0) !== 1 || !in_array($row['model'] ?? '', self::MODELS, true)) throw new RuntimeException('Agent disabled or unsupported model');
        if (!preg_match('/^[a-z]{2,3}(?:-[a-zA-Z]{2,8})?$/D', $row['language'] ?? '')) throw new RuntimeException('Invalid agent language');
        $backendUrl = trim($row['backend_url'] ?? '');
        $u = parse_url($backendUrl);
        if ($backendUrl === '' || !$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment'])) throw new RuntimeException('Agent requires an HTTPS backend URL');
        $secrets = self::secrets();
        $agentSecrets = $secrets['agents'][(string)(int)$row['id']] ?? [];
        $backendCredential = (string)($agentSecrets['backend_credential'] ?? '');
        $openaiKey = (string)($agentSecrets['api_key'] ?? '');
        $webhookSecret = (string)($agentSecrets['webhook_secret'] ?? '');
        $projectId = trim((string)($agentSecrets['project_id'] ?? ''));
        if ($backendCredential === '' || $openaiKey === '' || $webhookSecret === '' || !preg_match('/^proj_[a-zA-Z0-9_-]+$/D', $projectId)) throw new RuntimeException('Agent OpenAI and backend credentials must be configured');
        return [
            'id' => (int)$row['id'],
            'id_user' => (int)$row['id_user'],
            'name' => $row['name'],
            'model' => $row['model'],
            'api' => $row['model'] === 'gpt-live-1.1' ? 'live' : 'realtime',
            'language' => $row['language'],
            'instructions' => '',
            'voice' => $row['voice'],
            'greeting' => '',
            'record_calls' => (bool)$row['record_call'],
            'share_openai_credentials' => (int)($row['share_openai_credentials'] ?? 0) === 1,
            'max_duration' => 600,
            'backend_model' => 'gpt-4.1-mini',
            'backend_url' => $backendUrl,
            'backend_credential' => $backendCredential,
            'openai_api_key' => $openaiKey,
            'openai_project_id' => $projectId,
            'openai_webhook_secret' => $webhookSecret,
        ];
    }
    public static function loadAgent($id, $owner)
    {
        $q = self::db()->prepare('SELECT * FROM pkg_ia_agent WHERE id=? AND id_user=? AND activated=1');
        $q->execute([(int)$id, (int)$owner]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Agent not found for DID owner');
        return self::agent($row);
    }
    public static function save($path, array $data)
    {
        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false) throw new RuntimeException('State write failed');
        chmod($tmp, 0660);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('State commit failed');
        }
    }
    public static function api(array $c, $call, $action, $body, $api = 'realtime')
    {
        if (!in_array($api, ['live', 'realtime'], true)) throw new RuntimeException('Invalid transport API');
        if (empty($c['openai_api_key']) || empty($c['openai_project_id'])) throw new RuntimeException('Agent OpenAI credentials are missing');
        $path = $api === 'live' ? '/v1/live/sessions/' : '/v1/realtime/calls/';
        $ch = curl_init('https://api.openai.com' . $path . rawurlencode($call) . '/' . $action);
        $opts = [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['openai_api_key'], 'OpenAI-Project: ' . $c['openai_project_id'], 'Content-Type: application/json']];
        if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status < 200 || $status >= 300) throw new RuntimeException('OpenAI ' . $api . ' ' . $action . ' HTTP ' . $status);
        return $out;
    }
    public static function backend(array $c, string $endpoint, array $payload): array
    {
        if (empty($c['backend_url']) || empty($c['backend_credential'])) throw new RuntimeException('Agent backend is not configured');
        if (!in_array($endpoint, ['call.start', 'tool.execute', 'call.end'], true)) throw new RuntimeException('Invalid backend endpoint');
        $ch = curl_init(rtrim($c['backend_url'], '/') . '/' . $endpoint);
        $out = '';
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => false, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['backend_credential'], 'Content-Type: application/json', 'Accept: application/json'], CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$out) {
            if (strlen($out) + strlen($chunk) > 65536) return 0;
            $out .= $chunk;
            return strlen($chunk);
        }]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($ok === false || $status < 200 || $status >= 300) throw new RuntimeException('Agent backend ' . $endpoint . ' failed (HTTP ' . $status . ($err !== '' ? '; transport error' : '') . ')');
        $data = json_decode($out, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Agent backend returned invalid JSON');
        return $data;
    }
    public static function externalStart(array $c, array $call): array
    {
        $payload = ['call_id' => $call['call_id'], 'agent_id' => $c['id'], 'caller' => $call['caller'], 'did' => $call['did'], 'language' => $c['language']];
        if (!empty($c['share_openai_credentials'])) {
            $payload['openai_credentials'] = ['api_key' => $c['openai_api_key'], 'project_id' => $c['openai_project_id']];
        }
        $r = self::backend($c, 'call.start', $payload);
        foreach (['instructions', 'greeting', 'settings_json', 'tools'] as $key) if (!array_key_exists($key, $r)) throw new RuntimeException('Backend call.start missing ' . $key);
        if (!is_string($r['instructions']) || trim($r['instructions']) === '' || !is_string($r['greeting']) || trim($r['greeting']) === '' || !is_array($r['settings_json']) || !is_array($r['tools'])) throw new RuntimeException('Backend call.start returned invalid agent configuration');
        if (count($r['tools']) > 32 || strlen(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 65536) throw new RuntimeException('Backend agent configuration is too large');
        $names = [];
        foreach ($r['tools'] as $tool) if (!is_array($tool) || ($tool['type'] ?? '') !== 'function' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $tool['name'] ?? '') || isset($names[$tool['name']]) || !is_array($tool['parameters'] ?? null) || ($tool['parameters']['type'] ?? '') !== 'object') throw new RuntimeException('Backend returned an invalid tool schema');
        else $names[$tool['name']] = true;
        $c['instructions'] = $r['instructions'];
        $c['greeting'] = $r['greeting'];
        $c['settings_json'] = $r['settings_json'];
        $c['tools'] = $r['tools'];
        $c['external_backend'] = true;
        $c['max_duration'] = max(30, min(7200, (int)($r['settings_json']['max_duration'] ?? 600)));
        $c['backend_model'] = (string)($r['settings_json']['backend_model'] ?? 'gpt-4.1-mini');
        return $c;
    }
    public static function verify($raw, $headers, $secret, $now = null)
    {
        $id = $headers['webhook-id'] ?? '';
        $ts = $headers['webhook-timestamp'] ?? '';
        if (!$id || !ctype_digit($ts) || abs(($now ?? time()) - (int)$ts) > 300) return false;
        $key = base64_decode(preg_replace('/^whsec_/', '', $secret), true);
        if (!$key) return false;
        $signature = base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $raw, $key, true));
        foreach (preg_split('/\s+/', $headers['webhook-signature'] ?? '') as $part) if (hash_equals('v1,' . $signature, $part)) return true;
        return false;
    }
    public static function instructions(array $c)
    {
        $languageRule = $c['language'] === 'pt-BR'
            ? 'Fale exclusivamente em português brasileiro durante toda a conversa. Não use espanhol nem mude de idioma, mesmo se o paciente falar em outro idioma.'
            : 'Language required for every spoken response: ' . $c['language'] . '.';
        $out = $c['instructions'] . "\n" . $languageRule . ' Never invent completed actions or external data.';
        if (!empty($c['external_backend'])) $out .= "\nBackend context: " . json_encode($c['settings_json'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (!empty($c['greeting'])) $out .= "\nStart the call with this greeting: " . $c['greeting'];
        return $out;
    }
    public static function tools(array $c)
    {
        if (empty($c['external_backend']) || !is_array($c['tools'] ?? null)) throw new RuntimeException('Agent tools must come from the external backend');
        return $c['tools'];
    }
    public static function session(array $c)
    {
        $instructions = self::instructions($c);
        $tools = self::tools($c);
        if ($c['api'] === 'live') {
            $greetingPrompt = $c['language'] === 'pt-BR'
                ? 'Speak exclusively in Brazilian Portuguese (Português do Brasil) for the entire conversation. Do not speak Spanish. Say exactly this greeting: ' . $c['greeting'] . '. Then pause and listen.'
                : 'Greet the caller immediately in ' . $c['language'] . ': ' . $c['greeting'] . '. Then pause and listen.';
            return ['session' => [
            'input' => [['type' => 'message', 'role' => 'developer', 'content' => [['type' => 'input_text', 'text' => $greetingPrompt]]]],
            'type' => 'live',
            'model' => $c['model'],
            'instructions' => $instructions . "\nDelegate scheduling, data lookup and ending the call to the backend. Do not claim success until the backend confirms it.",
            'audio' => ['output' => ['voice' => $c['voice']]],
            'delegation' => ['type' => 'responses', 'responses' => ['model' => $c['backend_model'] ?? 'gpt-4.1-mini', 'instructions' => $instructions . "\nYou are the backend. Use the registered tools to perform tasks. Never invent results.", 'tools' => $tools, 'parallel_tool_calls' => false]],
        ]];
        }
        return ['type' => 'realtime', 'model' => $c['model'], 'instructions' => $instructions, 'audio' => ['input' => ['turn_detection' => ['type' => 'server_vad', 'create_response' => true, 'interrupt_response' => true]], 'output' => ['voice' => $c['voice']]], 'tools' => $tools];
    }
    public static function websocketPath($id, $api)
    {
        return $api === 'live' ? '/v1/live/sessions/' . rawurlencode($id) . '/attach' : '/v1/realtime?call_id=' . rawurlencode($id);
    }
    public static function dispatchTool($name, $args, &$state, array $c)
    {
        if (!is_array($args)) return ['error' => 'Invalid arguments'];
        if (empty($c['external_backend'])) return ['error' => 'External backend is required'];
        return self::backend($c, 'tool.execute', ['call_id' => $c['_call_id'], 'agent_id' => $c['id'], 'language' => $c['language'], 'tool_name' => $name, 'arguments' => $args]);
    }
}
