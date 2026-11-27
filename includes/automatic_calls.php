<?php
/** Queue and send calls for newly ingested contacts. Historical Vozon sync is intentionally excluded. */
function automatic_call_enqueue($conn, $lead_id) {
    $lead_id = (int)$lead_id;
    if (!$conn || $lead_id < 1) return false;
    $lead = $conn->prepare('SELECT l.id, d.auto_call_enabled FROM `leads` l LEFT JOIN `departments` d ON d.name = l.department WHERE l.id = ?');
    if (!$lead) return false;
    $lead->bind_param('i', $lead_id);
    $lead->execute();
    $row = $lead->get_result()->fetch_assoc();
    $lead->close();
    if (!$row || (int)$row['auto_call_enabled'] !== 1) return false;
    $exists = $conn->prepare('SELECT id FROM `auto_call_queue` WHERE `lead_id` = ?');
    if (!$exists) return false;
    $exists->bind_param('i', $lead_id);
    $exists->execute();
    $known = $exists->get_result()->fetch_assoc();
    $exists->close();
    if ($known) return false;
    $insert = $conn->prepare("INSERT INTO `auto_call_queue` (`lead_id`, `status`, `queued_at`, `updated_at`) VALUES (?, 'queued', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
    if (!$insert) return false;
    $insert->bind_param('i', $lead_id);
    $saved = $insert->execute();
    $insert->close();
    return $saved;
}

function automatic_call_status($conn, $lead_id) {
    $status = $conn->prepare('SELECT `status`, `last_error` FROM `auto_call_queue` WHERE `lead_id` = ?');
    if (!$status) return null;
    $lead_id = (int)$lead_id;
    $status->bind_param('i', $lead_id);
    $status->execute();
    $row = $status->get_result()->fetch_assoc();
    $status->close();
    return $row ? $row : null;
}

function automatic_call_items($payload) {
    if (!is_array($payload)) return array();
    foreach (array('agents', 'data', 'results') as $key) {
        if (isset($payload[$key]) && is_array($payload[$key])) {
            if (isset($payload[$key][0])) return $payload[$key];
            $nested = automatic_call_items($payload[$key]);
            if ($nested) return $nested;
        }
    }
    return isset($payload[0]) ? $payload : array();
}

function automatic_vozon_request($endpoint, $payload = null, $method = 'POST') {
    if (!defined('VOZON_API_KEY') || VOZON_API_KEY === '') return array('success' => false, 'error' => 'Vozon API key is not configured.');
    $ch = curl_init(rtrim(VOZON_BASE_URL, '/') . '/' . ltrim($endpoint, '/'));
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . VOZON_API_KEY, 'Content-Type: application/json')));
    if (strtoupper($method) === 'GET') curl_setopt($ch, CURLOPT_HTTPGET, true);
    else { curl_setopt($ch, CURLOPT_POST, true); if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload)); }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    $curl_number = curl_errno($ch);
    curl_close($ch);
    $data = $raw !== false ? json_decode($raw, true) : null;
    $message = is_array($data) && !empty($data['message']) ? (string)$data['message'] : ('Vozon HTTP ' . $code);
    return array('success' => $raw !== false && $code >= 200 && $code < 300, 'http_code' => $code, 'curl_errno' => $curl_number, 'data' => $data, 'error' => $raw === false ? 'Vozon network error: ' . $curl_error : $message);
}

function automatic_call_dispatch($conn, $limit) {
    $result = array('sent' => 0, 'waiting' => 0, 'failed' => 0);
    if (!$conn || !defined('VOZON_API_KEY') || VOZON_API_KEY === '') return $result;
    $limit = max(1, min(10, (int)$limit));
    $queue = $conn->query("SELECT q.id AS queue_id, q.lead_id, l.name, l.phone, l.source, l.department, d.agent_id, d.calling_start, d.calling_end FROM `auto_call_queue` q JOIN `leads` l ON l.id = q.lead_id JOIN `departments` d ON d.name = l.department WHERE q.status = 'queued' AND d.enabled = 1 AND d.auto_call_enabled = 1 ORDER BY q.id ASC LIMIT " . $limit);
    if (!$queue) return $result;
    $rows = array();
    while ($row = $queue->fetch_assoc()) $rows[] = $row;
    $queue->free();
    foreach ($rows as $row) {
        $clock = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
        $now = $clock->format('H:i');
        if ($now < $row['calling_start'] || $now > $row['calling_end']) { $result['waiting']++; continue; }
        if (empty($row['agent_id'])) { $result['waiting']++; continue; }
        $agents_response = automatic_vozon_request('agents', null, 'GET');
        if (!$agents_response['success']) { $result['waiting']++; continue; }
        $agent_name = '';
        foreach (automatic_call_items($agents_response['data']) as $agent) {
            if (!is_array($agent)) continue;
            $agent_id = isset($agent['id']) ? (string)$agent['id'] : (isset($agent['agentId']) ? (string)$agent['agentId'] : (isset($agent['_id']) ? (string)$agent['_id'] : ''));
            $agent_status = isset($agent['status']) ? (string)$agent['status'] : (isset($agent['deploymentStatus']) ? (string)$agent['deploymentStatus'] : '');
            if ($agent_id === (string)$row['agent_id'] && strtolower($agent_status) === 'live') { $agent_name = isset($agent['name']) ? (string)$agent['name'] : (isset($agent['agentName']) ? (string)$agent['agentName'] : $agent_id); break; }
        }
        if ($agent_name === '') { $result['waiting']++; continue; }
        $phone = preg_replace('/[^0-9+]/', '', trim((string)$row['phone']));
        if ($phone !== '' && $phone[0] !== '+') {
            if (strlen($phone) === 10) $phone = '+91' . $phone;
            elseif (strlen($phone) === 12 && substr($phone, 0, 2) === '91') $phone = '+' . $phone;
            else $phone = '+' . $phone;
        }
        $queue_id = (int)$row['queue_id'];
        if (!preg_match('/^\\+[1-9][0-9]{7,14}$/', $phone)) {
            $update = $conn->prepare("UPDATE `auto_call_queue` SET `status` = 'failed', `last_error` = 'Invalid international phone number', `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ? AND `status` = 'queued'");
            if ($update) { $update->bind_param('i', $queue_id); $update->execute(); $update->close(); }
            $result['failed']++;
            continue;
        }
        $claim = $conn->prepare("UPDATE `auto_call_queue` SET `status` = 'sending', `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ? AND `status` = 'queued'");
        if (!$claim) continue;
        $claim->bind_param('i', $queue_id);
        $claim->execute();
        $claimed = $claim->affected_rows === 1;
        $claim->close();
        if (!$claimed) continue;
        $payload = array('agentId' => (string)$row['agent_id'], 'phoneNumber' => $phone, 'metadata' => array('leadId' => (string)$row['lead_id'], 'name' => (string)$row['name'], 'department' => (string)$row['department'], 'source' => (string)$row['source'], 'trigger' => 'automatic_new_contact'));
        $response = automatic_vozon_request('calls/outbound', $payload);
        if (!$response['success']) {
            $uncertain = !empty($response['curl_errno']) && (int)$response['curl_errno'] === 28;
            $status = $uncertain ? 'uncertain' : 'failed';
            $message = substr($response['error'] . ($response['http_code'] === 403 ? ' (API key requires calls:trigger scope)' : ''), 0, 2000);
            $update = $conn->prepare('UPDATE `auto_call_queue` SET `status` = ?, `last_error` = ?, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ?');
            if ($update) { $update->bind_param('ssi', $status, $message, $queue_id); $update->execute(); $update->close(); }
            $result['failed']++;
            continue;
        }
        $data = isset($response['data']['call']) && is_array($response['data']['call']) ? $response['data']['call'] : (is_array($response['data']) ? $response['data'] : array());
        $call_id = isset($data['id']) ? (string)$data['id'] : (isset($data['callId']) ? (string)$data['callId'] : (isset($data['_id']) ? (string)$data['_id'] : ''));
        $accept = $conn->prepare("UPDATE `auto_call_queue` SET `status` = 'accepted', `provider_call_id` = ?, `last_error` = '', `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ?");
        if ($accept) { $accept->bind_param('si', $call_id, $queue_id); $accept->execute(); $accept->close(); }
        if ($call_id !== '') {
            $from = isset($data['callerNumber']) ? (string)$data['callerNumber'] : '';
            $to = isset($data['calledNumber']) ? (string)$data['calledNumber'] : $phone;
            $call_status = isset($data['status']) ? (string)$data['status'] : 'queued';
            $started = isset($data['startedAt']) ? date('Y-m-d H:i:s', strtotime($data['startedAt'])) : date('Y-m-d H:i:s');
            $direction = 'outbound'; $duration = 0; $meta = json_encode(array('automatic' => true, 'leadId' => (int)$row['lead_id'], 'department' => $row['department']));
            $save = $conn->prepare('INSERT INTO `calls` (`session_id`, `agent_id`, `agent_name`, `department`, `from_number`, `to_number`, `direction`, `status`, `duration`, `comfort_analysis`, `start_time`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            if ($save) { $save->bind_param('ssssssssiss', $call_id, $row['agent_id'], $agent_name, $row['department'], $from, $to, $direction, $call_status, $duration, $meta, $started); $save->execute(); $save->close(); }
            $lead_update = $conn->prepare('UPDATE `leads` SET `vozon_call_id` = ? WHERE `id` = ?');
            if ($lead_update) { $lead_update->bind_param('si', $call_id, $row['lead_id']); $lead_update->execute(); $lead_update->close(); }
        }
        $result['sent']++;
    }
    return $result;
}
