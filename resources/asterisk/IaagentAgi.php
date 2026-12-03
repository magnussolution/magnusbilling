<?php
require_once dirname(__DIR__, 2) . '/protected/components/IaagentService.php';
class IaagentAgi
{
    public static function dial($agi, $MAGNUS, $did, array $destination, $owner)
    {
        $pending = null;
        $alive = null;
        $recording = false;
        try {
            $id = (int)($destination['id_ia_agent'] ?? 0);
            if ($id <= 0) throw new RuntimeException('Select id_ia_agent for the DID');
            $row = $agi->query('SELECT * FROM pkg_ia_agent WHERE id=' . $id . ' AND id_user=' . (int)$owner . ' AND activated=1 LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new RuntimeException('Agent not active or not owned by DID owner');
            $c = IaagentService::agent($row);
            $token = bin2hex(random_bytes(32));
            $pending = IaagentService::ROOT . '/pending/' . $token . '.json';
            $alive = IaagentService::ROOT . '/pending/' . $token . '.alive';
            unset($c['backend_credential'], $c['openai_api_key'], $c['openai_webhook_secret']);
            IaagentService::save($pending, ['did' => (string)$did, 'caller' => (string)($MAGNUS->CallerID ?? ''), 'id_destination' => (int)$destination['id'], 'asterisk_uniqueid' => (string)$MAGNUS->uniqueid, 'created' => time(), 'agent' => $c]);
            if (file_put_contents($alive, '1', LOCK_EX) === false) throw new RuntimeException('Call marker could not be created');
            chmod($alive, 0660);
            $agi->set_variable('__IAAGENT_TOKEN', $token);
            $agi->set_variable('__IAAGENT_PROJECT', $c['openai_project_id']);
            $agi->set_variable('__IAAGENT_MAX_DURATION', (string)$c['max_duration']);
            $MAGNUS->sip_account = '';
            if ($c['record_calls']) {
                $recordId = preg_replace('/[^a-zA-Z0-9_.-]/', '_', (string)$MAGNUS->uniqueid);
                $safeDid = preg_replace('/[^0-9+]/', '', (string)$did);
                $agi->execute('MixMonitor', '/var/spool/asterisk/monitor/iaagent/' . $safeDid . '-' . $recordId . '.wav,b');
                $recording = true;
            }
            $agi->verbose('IAAGENT agent=' . $id . ' model=' . $c['model'] . ' language=' . $c['language'], 3);
            $MAGNUS->run_dial($agi, 'Local/s@iaagent-openai/n', ',45,', 'no', $c['max_duration']);
            $answered = $agi->get_variable('ANSWEREDTIME');
            $status = $agi->get_variable('DIALSTATUS');
            return ['answeredtime' => $answered['data'] ?? 0, 'dialstatus' => $status['data'] ?? 'CHANUNAVAIL'];
        } catch (Throwable $e) {
            $agi->verbose('IAAGENT unavailable: ' . $e->getMessage(), 1);
            return ['answeredtime' => 0, 'dialstatus' => 'CHANUNAVAIL'];
        } finally {
            if ($alive) @unlink($alive);
            if ($recording) $agi->execute('StopMixMonitor');
        }
    }
}
