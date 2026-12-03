<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2) . '/protected/components/IaagentService.php';
class IaagentSocket
{
    private $s;
    function __construct($call, $api = 'realtime', $apiKey = '')
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $this->s = stream_socket_client('tls://api.openai.com:443', $errno, $err, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException('WebSocket connection failed');
        stream_set_timeout($this->s, 120);
        if ($apiKey === '') throw new RuntimeException('Agent OpenAI API key is missing');
        $key = base64_encode(random_bytes(16));
        $this->write("GET " . IaagentService::websocketPath($call, $api) . " HTTP/1.1\r\nHost: api.openai.com\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer " . $apiKey . "\r\n\r\n");
        $status = fgets($this->s);
        $headers = [];
        while (($line = fgets($this->s)) !== false && trim($line) !== '') {
            $p = explode(':', $line, 2);
            if (count($p) === 2) $headers[strtolower(trim($p[0]))] = trim($p[1]);
        }
        if (!str_contains((string)$status, ' 101 ') || ($headers['sec-websocket-accept'] ?? '') !== base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true))) throw new RuntimeException('WebSocket upgrade failed');
    }
    private function write($data)
    {
        while (strlen($data)) {
            $n = fwrite($this->s, $data);
            if (!$n) throw new RuntimeException('Socket write');
            $data = substr($data, $n);
        }
    }
    private function read($n)
    {
        $out = '';
        while (strlen($out) < $n) {
            $b = fread($this->s, $n - strlen($out));
            if ($b === false || $b === '') throw new RuntimeException(feof($this->s) ? 'Socket closed' : 'Socket timed out', feof($this->s) ? 1000 : 0);
            $out .= $b;
        }
        return $out;
    }
    function ready($seconds = 1)
    {
        $read = [$this->s];
        $write = null;
        $except = null;
        $n = stream_select($read, $write, $except, $seconds);
        if ($n === false) throw new RuntimeException('Socket select failed');
        return $n > 0;
    }
    function send($event)
    {
        $this->frame(json_encode($event), 1);
    }
    private function frame($data, $opcode)
    {
        $n = strlen($data);
        $mask = random_bytes(4);
        $head = chr(128 | $opcode) . ($n < 126 ? chr(128 | $n) : ($n < 65536 ? chr(254) . pack('n', $n) : chr(255) . pack('NN', 0, $n)));
        for ($i = 0; $i < $n; $i++) $data[$i] = $data[$i] ^ $mask[$i % 4];
        $this->write($head . $mask . $data);
    }
    function receive()
    {
        try {
            return $this->receiveMessage();
        } catch (RuntimeException $e) {
            if ($e->getCode() === 1000) return null;
            throw $e;
        }
    }
    private function receiveMessage()
    {
        $data = '';
        do {
            $h = $this->read(2);
            $op = ord($h[0]) & 15;
            $final = (ord($h[0]) & 128) !== 0;
            $len = ord($h[1]) & 127;
            if ($len === 126) $len = unpack('n', $this->read(2))[1];
            elseif ($len === 127) {
                $v = unpack('Nhigh/Nlow', $this->read(8));
                if ($v['high']) throw new RuntimeException('Oversized frame');
                $len = $v['low'];
            }
            if ($len > 1048576) throw new RuntimeException('Oversized frame');
            $mask = (ord($h[1]) & 128) ? $this->read(4) : null;
            $body = $len ? $this->read($len) : '';
            if ($mask) for ($i = 0; $i < $len; $i++) $body[$i] = $body[$i] ^ $mask[$i % 4];
            if ($op === 8) return null;
            if ($op === 9) {
                $this->frame($body, 10);
                continue;
            }
            if ($op === 10) continue;
            $data .= $body;
            if (strlen($data) > 1048576) throw new RuntimeException('Oversized message');
            if ($final) return json_decode($data, true, 64, JSON_THROW_ON_ERROR);
        } while (true);
    }
}
function storeJob($file, array $j)
{
    IaagentService::save($file, $j);
}
function recordUsage(array &$j, array $e)
{
    $type = $e['type'] ?? '';
    if (in_array($type, ['session.created', 'session.updated', 'session.started'], true) && !empty($e['session']['model'])) $j['session_model'] = $e['session']['model'];
    if (in_array($type, ['session.usage.updated', 'session.closed'], true) && isset($e['usage'])) $j['voice_usage'] = $e['usage'];
    if ($type === 'session.closed') {
        $j['final_usage_confirmed'] = true;
        $j['close_reason'] = $e['reason'] ?? null;
    }
    if ($type === 'response.done') $r = $e['response'] ?? [];
    elseif ($type === 'response.event' && in_array($e['event']['type'] ?? '', ['response.completed', 'response.incomplete', 'response.failed'], true)) $r = $e['event']['response'] ?? [];
    else $r = [];
    if (isset($r['usage'], $r['id'])) $j['response_usage'][$r['id']] = $r['usage'];
}
function executeTool($item, &$state, $c, &$seen, &$closing)
{
    $id = $item['call_id'] ?? '';
    if (!$id || isset($seen[$id])) return null;
    $seen[$id] = true;
    $args = json_decode($item['arguments'] ?? '{}', true);
    $out = IaagentService::dispatchTool($item['name'] ?? '', $args, $state, $c);
    if (($item['name'] ?? '') === 'encerrar_ligacao' && !isset($out['error'])) $closing = microtime(true) + 5;
    return ['type' => 'function_call_output', 'call_id' => $id, 'output' => json_encode($out, JSON_UNESCAPED_UNICODE)];
}
function handleCall($file)
{
    $lock = fopen($file . '.worker', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    $j = json_decode(file_get_contents($file), true);
    if (!in_array($j['status'] ?? '', ['queued', 'accepted'], true)) return;
    // An accepted job can be redispatched only after its previous worker died.
    // End that session instead of replaying greetings or business actions.
    if (($j['status'] ?? '') === 'accepted') {
        $b = IaagentService::loadAgent($j['agent']['id'], $j['agent']['id_user']);
        try {
            IaagentService::api($b, $j['call'], 'hangup', null, $j['api'] ?? 'realtime');
        } catch (Throwable $ignored) {
        }
        if (!empty($b['backend_url'])) {
            try {
                IaagentService::backend($b, 'call.end', ['call_id' => $j['call'], 'agent_id' => $b['id'], 'reason' => 'worker_interrupted']);
            } catch (Throwable $ignored) {
            }
        }
        $j['status'] = 'interrupted';
        $j['error'] = 'Previous call controller stopped';
        $j['finished_at'] = microtime(true);
        storeJob($file, $j);
        $summary = $j;
        unset($summary['token'], $summary['agent']);
        if (isset($j['agent']['id'])) $summary['id_ia_agent'] = $j['agent']['id'];
        IaagentService::save(IaagentService::ROOT . '/calls/' . basename($file), $summary);
        return;
    }
    if (empty($j['agent']) || time() - $j['created'] > 100 || $j['attempts'] >= 3) {
        $j['status'] = 'expired';
        storeJob($file, $j);
        return;
    }
    $j['attempts']++;
    storeJob($file, $j);
    $call = $j['call'];
    $api = $j['api'];
    $c = IaagentService::loadAgent($j['agent']['id'], $j['agent']['id_user']);
    $ws = null;
    $backendStarted = false;
    $endReason = 'worker_error';
    $alive = IaagentService::ROOT . '/pending/' . $j['token'] . '.alive';
    $closing = false;
    $hangupSent = false;
    try {
        if (!is_file($alive)) {
            $j['status'] = 'caller_gone';
            storeJob($file, $j);
            return;
        }
        if ($j['status'] === 'queued') {
            $c = IaagentService::externalStart($c, ['call_id' => $call, 'caller' => $j['caller'] ?? '', 'did' => $j['did']]);
            $backendStarted = true;
            $c['_call_id'] = $call;
            $j['backend_started_at'] = microtime(true);
            $j['requested_model'] = $c['model'];
            IaagentService::api($c, $call, 'accept', IaagentService::session($c), $api);
            $j['status'] = 'accepted';
            $j['accepted_at'] = microtime(true);
            storeJob($file, $j);
        }
        $ws = new IaagentSocket($call, $api, $c['openai_api_key']);
        $state = [];
        $seen = [];
        $liveContinue = false;
        if ($api === 'realtime') $ws->send(['type' => 'response.create', 'response' => ['instructions' => 'Greet the caller in ' . $c['language'] . ' using this greeting: ' . $c['greeting'] . '. Follow the agent instructions.', 'output_modalities' => ['audio']]]);
        error_log('IAAGENT connected agent=' . $c['id'] . ' model=' . $c['model'] . ' api=' . $api);
        $end = microtime(true) + $c['max_duration'];
        $finalizeBy = null;
        while (true) {
            $now = microtime(true);
            if (!$hangupSent && (!is_file($alive) || $now >= $end || ($closing && $now >= $closing))) {
                IaagentService::api($c, $call, 'hangup', null, $api);
                $hangupSent = true;
                $finalizeBy = $now + 10;
                if ($api === 'realtime') break;
            }
            if ($finalizeBy && $now > $finalizeBy) break;
            if (!$ws->ready(1)) continue;
            $e = $ws->receive();
            if ($e === null) break;
            $type = $e['type'] ?? '';
            recordUsage($j, $e);
            if ($type === 'error') throw new RuntimeException('OpenAI event error: ' . ($e['error']['code'] ?? 'unknown'));
            if ($type === 'transport.failed') throw new RuntimeException('SIP transport failed: ' . ($e['error']['code'] ?? 'unknown'));
            if ($type === 'transport.answered') $j['answered_at'] = microtime(true);
            if ($api === 'realtime' && $type === 'response.done') {
                $outputs = [];
                foreach ($e['response']['output'] ?? [] as $item) if (($item['type'] ?? '') === 'function_call') {
                    $out = executeTool($item, $state, $c, $seen, $closing);
                    if ($out) $outputs[] = $out;
                }
                foreach ($outputs as $out) $ws->send(['type' => 'conversation.item.create', 'item' => $out]);
                if ($outputs && !$closing) $ws->send(['type' => 'response.create']);
            }
            if ($api === 'live' && $type === 'response.event') {
                $nested = $e['event'];
                if (($nested['type'] ?? '') === 'response.output_item.done' && ($nested['item']['type'] ?? '') === 'function_call') {
                    $out = executeTool($nested['item'], $state, $c, $seen, $closing);
                    if ($out) {
                        $ws->send(['type' => 'response.item.create', 'event_id' => 'tool_' . bin2hex(random_bytes(8)), 'item' => $out]);
                        $liveContinue = true;
                    }
                }
                if (in_array($nested['type'] ?? '', ['response.failed', 'response.incomplete'], true)) throw new RuntimeException('Live backend response failed');
                if (($nested['type'] ?? '') === 'response.completed' && $liveContinue) {
                    $ws->send(['type' => 'response.create', 'event_id' => 'continue_' . bin2hex(random_bytes(8))]);
                    $liveContinue = false;
                }
            }
            if ($closing && in_array($type, ['session.output_transcript.delta', 'session.output_audio.delta'], true)) $closing = min($end, microtime(true) + 3);
            storeJob($file, $j);
            if ($type === 'session.closed') break;
        }
        $j['status'] = 'done';
        $endReason = !empty($j['close_reason']) ? (string)$j['close_reason'] : (!is_file($alive) ? 'caller_hangup' : 'completed');
    } catch (Throwable $e) {
        $j['error'] = $e->getMessage();
        error_log('IAAGENT call ' . substr(hash('sha256', $call), 0, 12) . ': ' . $j['error']);
        $endReason = 'error';
        if ($j['status'] === 'accepted') {
            try {
                IaagentService::api($c, $call, 'hangup', null, $api);
            } catch (Throwable $ignored) {
            }
            $j['status'] = 'failed';
        } elseif ($j['attempts'] >= 3) $j['status'] = 'failed';
    }
    if ($backendStarted) {
        try {
            IaagentService::backend($c, 'call.end', ['call_id' => $call, 'agent_id' => $c['id'], 'reason' => $endReason]);
            $j['backend_ended_at'] = microtime(true);
        } catch (Throwable $e) {
            $j['backend_end_error'] = $e->getMessage();
            error_log('IAAGENT call.end failed: ' . $e->getMessage());
        }
    }
    $j['finished_at'] = microtime(true);
    storeJob($file, $j);
    if (in_array($j['status'], ['done', 'failed'], true)) {
        $summary = $j;
        unset($summary['token'], $summary['agent'], $summary['caller']);
        $summary['id_ia_agent'] = $c['id'];
        $summary['id_user'] = $c['id_user'];
        IaagentService::save(IaagentService::ROOT . '/calls/' . basename($file), $summary);
    }
}
if (defined('IAAGENT_TEST_MODE')) return;
$children = [];
while (true) {
    while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) unset($children[$pid]);
    foreach (glob(IaagentService::ROOT . '/queue/*.json') as $file) {
        $j = json_decode(file_get_contents($file), true);
        if (!in_array($j['status'] ?? '', ['queued', 'accepted'], true) || count($children) >= 8 || in_array($file, $children, true)) continue;
        $pid = pcntl_fork();
        if ($pid === 0) {
            handleCall($file);
            exit;
        }
        if ($pid > 0) $children[$pid] = $file;
    }
    foreach (['pending/*', 'queue/*'] as $pattern) foreach (glob(IaagentService::ROOT . '/' . $pattern) as $old) if (filemtime($old) < time() - 86400) @unlink($old);
    sleep(1);
}
