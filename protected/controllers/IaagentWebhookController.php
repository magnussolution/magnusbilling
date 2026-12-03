<?php
class IaagentWebhookController extends CController
{
    public function actionIndex()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            return;
        }
        require_once dirname(__DIR__) . '/components/IaagentService.php';
        try {
            $raw = file_get_contents('php://input', false, null, 0, 1048577);
            $h = [];
            foreach (['id', 'timestamp', 'signature'] as $n) $h['webhook-' . $n] = $_SERVER['HTTP_WEBHOOK_' . strtoupper($n)] ?? '';
            if (strlen($raw) > 1048576) {
                http_response_code(413);
                return;
            }
            $e = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            $type = $e['type'] ?? '';
            if (!in_array($type, ['realtime.call.incoming', 'live.transport.incoming', 'live.call.incoming'], true)) {
                echo 'Ignored';
                return;
            }
            $api = $type === 'realtime.call.incoming' ? 'realtime' : 'live';
            if ($type === 'live.transport.incoming' && ($e['data']['type'] ?? '') !== 'sip') {
                echo 'Ignored';
                return;
            }
            $call = $api === 'live' ? ($e['data']['session_id'] ?? '') : ($e['data']['call_id'] ?? '');
            if (!is_string($call) || !preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $call)) {
                http_response_code(400);
                return;
            }
            $token = '';
            foreach ($e['data']['sip_headers'] ?? [] as $header) if (strcasecmp($header['name'] ?? '', 'X-MB-IAAGENT') === 0) $token = $header['value'] ?? '';
            if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
                http_response_code(403);
                return;
            }
            $pending = IaagentService::ROOT . '/pending/' . $token . '.json';
            $file = IaagentService::ROOT . '/queue/' . hash('sha256', $token) . '.json';
            $lock = fopen($pending . '.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Authorization lock failed');
            try {
                if (!is_file($pending)) {
                    http_response_code(403);
                    return;
                }
                $p = json_decode(file_get_contents($pending), true, 64, JSON_THROW_ON_ERROR);
                $agent = IaagentService::loadAgent((int)($p['agent']['id'] ?? 0), (int)($p['agent']['id_user'] ?? 0));
                if (!IaagentService::verify($raw, $h, $agent['openai_webhook_secret'])) {
                    http_response_code(403);
                    return;
                }
                if (($p['agent']['api'] ?? '') !== $api) {
                    echo 'Other API ignored';
                    return;
                }
                if (is_file($file)) {
                    echo 'Already queued';
                    return;
                }
                if (time() - ($p['created'] ?? 0) > 90 || !is_file(IaagentService::ROOT . '/pending/' . $token . '.alive')) {
                    echo 'Call no longer active';
                    return;
                }
                $job = ['call' => $call, 'api' => $api, 'agent' => $p['agent'], 'caller' => $p['caller'] ?? '', 'did' => $p['did'], 'id_destination' => $p['id_destination'], 'asterisk_uniqueid' => $p['asterisk_uniqueid'], 'token' => $token, 'status' => 'queued', 'created' => time(), 'attempts' => 0];
                IaagentService::save($file, $job);
                echo 'Queued';
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable $e) {
            error_log('IAAGENT webhook: ' . $e->getMessage());
            http_response_code(503);
        }
    }
}
