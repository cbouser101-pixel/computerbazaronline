<?php
/**
 * Vozon AI Outbound Voice Calling & Recording Engine
 * Directly connects to Vozon Outbound API (api.vozon.ai)
 * Fetches real voice recordings, transcripts, and telecom outcomes
 * Core PHP 5.6 - 8.2 Compatible
 */

header('Content-Type: application/json');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

// Helper: Make cURL request to Vozon API
function vozon_api_request($endpoint, $method = 'GET', $data = null) {
    if (!defined('VOZON_API_KEY') || VOZON_API_KEY === '') {
        return array('success' => false, 'http_code' => 503, 'error' => 'VOZON_API_KEY is not configured in the server environment.');
    }
    $url = rtrim(VOZON_BASE_URL, '/') . '/' . ltrim($endpoint, '/');
    $ch = curl_init($url);

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

    $headers = array(
        'Authorization: Bearer ' . VOZON_API_KEY,
        'Content-Type: application/json'
    );

    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
    } elseif (strtoupper($method) !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_err = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        return array('success' => false, 'http_code' => 0, 'error' => 'Network error: ' . $curl_err);
    }

    $json = json_decode($response, true);
    return array(
        'success'   => ($http_code >= 200 && $http_code < 300),
        'http_code' => $http_code,
        'data'      => $json,
        'raw'       => $response
    );
}

// Helper: Format phone number into E.164
function clean_e164_phone($phone) {
    $p = preg_replace('/[^\d+]/', '', trim($phone));
    if (strpos($p, '+') === 0) {
        return $p;
    }
    if (strlen($p) === 10) {
        return '+91' . $p;
    }
    if (strlen($p) === 12 && substr($p, 0, 2) === '91') {
        return '+' . $p;
    }
    return '+' . $p;
}

function vozon_get_items($payload, $keys, $depth = 0) {
    if ($depth > 3 || !is_array($payload)) return array();
    foreach ($keys as $key) {
        if (isset($payload[$key]) && is_array($payload[$key])) {
            if (isset($payload[$key][0])) return $payload[$key];
            $nested = vozon_get_items($payload[$key], $keys, $depth + 1);
            if (!empty($nested)) return $nested;
        }
    }
    if (is_array($payload) && isset($payload[0])) return $payload;
    return array();
}

function vozon_transcript_text($call) {
    foreach (array('transcription_text', 'transcript_text') as $field) {
        if (!empty($call[$field]) && is_string($call[$field])) return $call[$field];
    }
    if (!empty($call['transcript']) && is_array($call['transcript'])) {
        $lines = array();
        foreach ($call['transcript'] as $turn) {
            $role = isset($turn['role']) ? ucfirst($turn['role']) : 'Speaker';
            $text = isset($turn['text']) ? $turn['text'] : (isset($turn['message']) ? $turn['message'] : '');
            if ($text !== '') $lines[] = $role . ': ' . $text;
        }
        return implode("\n", $lines);
    }
    return '';
}

function vozon_valid_contact_name($value) {
    if (!is_string($value) && !is_numeric($value)) return '';
    $name = trim(preg_replace('/\s+/', ' ', (string)$value));
    if ($name === '' || strlen($name) > 120 || preg_match('/^[+0-9() .-]+$/', $name)) return '';
    $lower = strtolower($name);
    if (in_array($lower, array('unknown', 'none', 'null', 'anonymous', 'caller', 'customer', 'candidate', 'user', 'name not returned by vozon', 'name unavailable', 'not returned'), true) || strpos($lower, 'caller ') === 0) return '';
    return $name;
}

function vozon_find_contact_name($payload, $depth = 0) {
    if ($depth > 5 || !is_array($payload)) return '';
    $first = isset($payload['firstName']) ? $payload['firstName'] : (isset($payload['first_name']) ? $payload['first_name'] : (isset($payload['givenName']) ? $payload['givenName'] : ''));
    $last = isset($payload['lastName']) ? $payload['lastName'] : (isset($payload['last_name']) ? $payload['last_name'] : (isset($payload['familyName']) ? $payload['familyName'] : ''));
    if (is_string($first) && is_string($last) && trim($first . $last) !== '') {
        $combined = vozon_valid_contact_name(trim($first . ' ' . $last));
        if ($combined !== '') return $combined;
    }
    $name_keys = array('caller_name', 'callerName', 'calleeName', 'participantName', 'recipientName', 'userName', 'displayName', 'candidate_name', 'candidateName', 'customer_name', 'customerName', 'contact_name', 'contactName', 'full_name', 'fullName', 'lead_name', 'leadName');
    if ($depth > 0) $name_keys[] = 'name';
    foreach ($name_keys as $key) {
        if (isset($payload[$key])) {
            $name = vozon_valid_contact_name($payload[$key]);
            if ($name !== '') return $name;
            if (is_array($payload[$key])) {
                $name = vozon_find_contact_name($payload[$key], $depth + 1);
                if ($name !== '') return $name;
            }
        }
    }
    foreach (array('metadata', 'structuredOutput', 'contact', 'customer', 'candidate', 'lead', 'variables', 'data', 'result', 'output', 'input') as $key) {
        if (isset($payload[$key]) && is_array($payload[$key])) {
            $name = vozon_find_contact_name($payload[$key], $depth + 1);
            if ($name !== '') return $name;
        }
    }
    return '';
}

function vozon_transcript_contact_name($transcript) {
    if (!is_string($transcript) || $transcript === '') return '';
    if (preg_match('/\b(?:my name is|this is)\s+([\p{L}][\p{L} .\x27-]{1,70})/iu', $transcript, $match)) {
        $name = preg_split('/[,.!?\n]/u', trim($match[1]))[0];
        return vozon_valid_contact_name(trim($name));
    }
    if (preg_match('/मेरा नाम\s+([\p{Devanagari}]+(?:\s+[\p{Devanagari}]+){0,2})/u', $transcript, $match)) {
        $name = preg_replace('/\s+(है|हूँ|हूं)$/u', '', trim($match[1]));
        return vozon_valid_contact_name($name);
    }
    return '';
}

function vozon_classify_call($call) {
    $status = strtolower(isset($call['status']) ? $call['status'] : (isset($call['call_status']) ? $call['call_status'] : ''));
    $end_reason = strtolower(isset($call['endReason']) ? $call['endReason'] : '');
    $duration = isset($call['durationSeconds']) ? (int)$call['durationSeconds'] : (isset($call['duration']) ? (int)$call['duration'] : 0);
    $structured = isset($call['structuredOutput']) && is_array($call['structuredOutput']) ? $call['structuredOutput'] : array();

    if (in_array($status, array('no-answer', 'busy', 'canceled', 'cancelled', 'failed', 'not_answered'), true)) {
        if (strpos($end_reason, 'invalid_number') !== false || strpos($end_reason, 'invalid destination') !== false) return 'Wrong Number';
        return 'Not Received';
    }

    foreach (array('candidateInterest', 'interest', 'qualification', 'outcome', 'result') as $key) {
        if (!isset($structured[$key])) continue;
        $value = is_bool($structured[$key]) ? ($structured[$key] ? 'interested' : 'not interested') : strtolower((string)$structured[$key]);
        if (preg_match('/not interested|declined|rejected|not looking|do not contact/', $value)) return 'Not Interested';
        if (preg_match('/interested|qualified|accepted|interview/', $value) && !preg_match('/not interested|unqualified/', $value)) return 'Interview Interested';
    }

    $candidate_text = '';
    if (!empty($call['transcript']) && is_array($call['transcript'])) {
        foreach ($call['transcript'] as $turn) {
            $role = strtolower(isset($turn['role']) ? $turn['role'] : '');
            if (in_array($role, array('user', 'customer', 'caller', 'candidate'), true)) {
                $candidate_text .= ' ' . (isset($turn['text']) ? $turn['text'] : (isset($turn['message']) ? $turn['message'] : ''));
            }
        }
    } elseif (!empty($call['transcription_text'])) {
        preg_match_all('/(?:customer|candidate|user|caller):\\s*([^\\n]+)/i', $call['transcription_text'], $matches);
        if (!empty($matches[1])) $candidate_text = implode(' ', $matches[1]);
    }
    $candidate_text = strtolower($candidate_text);
    if (preg_match('/not interested|no thanks|do not contact|don.t contact|not looking for (a )?(job|work)|already accepted/', $candidate_text)) return 'Not Interested';
    if (preg_match('/i am interested|i.m interested|interested in (the|this|your) (job|role|position)|schedule (an )?interview|available for interview|please send (the )?details/', $candidate_text)) return 'Interview Interested';
    return ($status === 'completed' && $duration > 0) ? 'Call Received' : 'Call Failed';
}

$action = isset($_REQUEST['action']) ? trim($_REQUEST['action']) : 'make_call';

// ====================================================================
// ACTION 1: SYNC RECORDINGS & TRANSCRIPTS FROM VOZON
// ====================================================================
if ($action === 'vozon_agents') {
    $response = vozon_api_request('agents', 'GET');
    if (!$response['success']) {
        http_response_code($response['http_code'] ? $response['http_code'] : 503);
        echo json_encode(array('success' => false, 'error' => isset($response['data']['message']) ? $response['data']['message'] : $response['error']));
        exit;
    }
    $agents = vozon_get_items($response['data'], array('agents', 'data', 'results'));
    $safe_agents = array();
    foreach ($agents as $agent) {
        if (!is_array($agent)) continue;
        $id = isset($agent['id']) ? $agent['id'] : (isset($agent['agentId']) ? $agent['agentId'] : (isset($agent['_id']) ? $agent['_id'] : ''));
        if ($id === '') continue;
        $safe_agents[] = array('id' => $id, 'name' => isset($agent['name']) ? $agent['name'] : (isset($agent['agentName']) ? $agent['agentName'] : $id), 'status' => isset($agent['status']) ? $agent['status'] : (isset($agent['deploymentStatus']) ? $agent['deploymentStatus'] : ''));
    }
    echo json_encode(array('success' => true, 'agents' => $safe_agents));
    exit;
}

if ($action === 'sync_vozon') {
    if (!$db_connected || !$conn) {
        http_response_code(503);
        echo json_encode(array('success' => false, 'error' => 'Database is unavailable.'));
        exit;
    }
    $sync_state_file = __DIR__ . '/storage/vozon_sync_state.json';
    $sync_state = @fopen($sync_state_file, 'c+');
    $previous_sync = array();
    if ($sync_state && !flock($sync_state, LOCK_EX | LOCK_NB)) {
        fclose($sync_state);
        echo json_encode(array('success' => true, 'skipped' => true, 'message' => 'Vozon sync is already running.'));
        exit;
    }
    if ($sync_state) {
        $previous_sync = json_decode(stream_get_contents($sync_state), true);
        if (is_array($previous_sync) && !empty($previous_sync['synced_at']) && time() - (int)$previous_sync['synced_at'] < 60) {
            flock($sync_state, LOCK_UN); fclose($sync_state);
            echo json_encode(array('success' => true, 'skipped' => true, 'message' => 'Vozon data is current.'));
            exit;
        }
    }
    $agent_response = vozon_api_request('agents', 'GET');
    if (!$agent_response['success']) {
        http_response_code($agent_response['http_code'] ? $agent_response['http_code'] : 503);
        echo json_encode(array('success' => false, 'error' => isset($agent_response['data']['message']) ? $agent_response['data']['message'] : $agent_response['error']));
        exit;
    }
    $agents = vozon_get_items($agent_response['data'], array('agents', 'data', 'results'));
    $agent_map = array();
    foreach ($agents as $agent) {
        if (!is_array($agent)) continue;
        $id = isset($agent['id']) ? $agent['id'] : (isset($agent['agentId']) ? $agent['agentId'] : (isset($agent['_id']) ? $agent['_id'] : ''));
        if ($id !== '') $agent_map[(string)$id] = isset($agent['name']) ? $agent['name'] : (isset($agent['agentName']) ? $agent['agentName'] : (string)$id);
    }
    $agent_department_map = array();
    $department_agent_result = $conn->query("SELECT name, agent_id FROM `departments` WHERE enabled = 1 AND agent_id IS NOT NULL AND agent_id != ''");
    if ($department_agent_result) {
        while ($department_agent = $department_agent_result->fetch_assoc()) $agent_department_map[(string)$department_agent['agent_id']] = $department_agent['name'];
        $department_agent_result->free();
    }
    if (empty($agent_map)) {
        echo json_encode(array('success' => true, 'calls_synced' => 0, 'created_count' => 0, 'updated_count' => 0, 'names_found' => 0, 'message' => 'No Vozon agents were returned by the account.'));
        exit;
    }

    $saved_names_by_phone = array();
    $campaign_names = $conn->query('SELECT `contacts_data` FROM `campaigns`');
    if ($campaign_names) {
        while ($campaign_row = $campaign_names->fetch_assoc()) {
            $saved_contacts = json_decode($campaign_row['contacts_data'], true);
            if (!is_array($saved_contacts)) continue;
            foreach ($saved_contacts as $saved_contact) {
                if (!is_array($saved_contact) || empty($saved_contact['phone'])) continue;
                $saved_name = isset($saved_contact['name']) ? vozon_valid_contact_name($saved_contact['name']) : '';
                $saved_phone = preg_replace('/[^0-9]/', '', (string)$saved_contact['phone']);
                if ($saved_name !== '' && strlen($saved_phone) >= 10) $saved_names_by_phone[substr($saved_phone, -10)][$saved_name] = true;
            }
        }
        $campaign_names->free();
    }

    $all_calls = array();
    foreach ($agent_map as $sync_agent_id => $sync_agent_name) {
        for ($page = 1; $page <= 50; $page++) {
            $query = 'calls?' . http_build_query(array('agentId' => $sync_agent_id, 'limit' => 100, 'page' => $page));
            $page_response = vozon_api_request($query, 'GET');
            if (!$page_response['success']) {
                http_response_code($page_response['http_code'] ? $page_response['http_code'] : 503);
                echo json_encode(array('success' => false, 'error' => isset($page_response['data']['message']) ? $page_response['data']['message'] : $page_response['error']));
                exit;
            }
            $page_calls = vozon_get_items($page_response['data'], array('calls', 'data', 'results'));
            foreach ($page_calls as $item) {
                if (isset($item['call']) && is_array($item['call'])) $item = $item['call'];
                $item_agent = isset($item['agentId']) ? (string)$item['agentId'] : $sync_agent_id;
                if ($item_agent === $sync_agent_id) {
                    $item['_syncAgentId'] = $sync_agent_id;
                    $item['_syncAgentName'] = $sync_agent_name;
                    $all_calls[] = $item;
                }
            }
            $paging = isset($page_response['data']['pagination']) && is_array($page_response['data']['pagination']) ? $page_response['data']['pagination'] : array();
            $total_pages = isset($paging['pages']) ? (int)$paging['pages'] : 1;
            if (empty($page_calls) || $page >= $total_pages || $page >= 50) break;
        }
    }

    usort($all_calls, function ($left, $right) {
        $left_time = isset($left['startedAt']) ? strtotime($left['startedAt']) : 0;
        $right_time = isset($right['startedAt']) ? strtotime($right['startedAt']) : 0;
        return $left_time <=> $right_time;
    });

    $created_count = 0;
    $updated_count = 0;
    $call_count = 0;
    $name_values_found = 0;
    $names_updated = 0;
    $call_changes = 0;
    $provider_signature_parts = array();
    foreach ($all_calls as $call) {
        $agent_id = isset($call['_syncAgentId']) ? $call['_syncAgentId'] : (isset($call['agentId']) ? (string)$call['agentId'] : '');
        $agent_name = isset($call['_syncAgentName']) ? $call['_syncAgentName'] : (isset($agent_map[$agent_id]) ? $agent_map[$agent_id] : $agent_id);
        $call_department = isset($agent_department_map[$agent_id]) ? $agent_department_map[$agent_id] : '';
        $call_id = isset($call['id']) ? (string)$call['id'] : (isset($call['callId']) ? (string)$call['callId'] : '');
        if ($call_id === '') continue;
        $status = isset($call['status']) ? (string)$call['status'] : (isset($call['call_status']) ? (string)$call['call_status'] : 'unknown');
        $duration = isset($call['durationSeconds']) ? (int)$call['durationSeconds'] : (isset($call['duration']) ? (int)$call['duration'] : 0);
        $direction = isset($call['direction']) ? strtolower((string)$call['direction']) : 'outbound';
        $voip = isset($call['voip']) && is_array($call['voip']) ? $call['voip'] : array();
        $from_phone = isset($call['callerNumber']) ? $call['callerNumber'] : (isset($voip['from']) ? $voip['from'] : '');
        $to_phone = isset($call['calledNumber']) ? $call['calledNumber'] : (isset($voip['to']) ? $voip['to'] : '');
        $contact_phone = ($direction === 'inbound') ? $from_phone : $to_phone;
        if ($contact_phone === '') $contact_phone = $to_phone !== '' ? $to_phone : $from_phone;
        $phone = $contact_phone !== '' ? clean_e164_phone($contact_phone) : '';
        $transcript = vozon_transcript_text($call);
        $recording = isset($call['recordingUrl']) ? $call['recordingUrl'] : (isset($call['recording']['downloadUrl']) ? $call['recording']['downloadUrl'] : '');
        $provider_signature_parts[] = $call_id . '|' . $status . '|' . $duration . '|' . sha1($transcript);
        $mapped_status = vozon_classify_call($call);
        $metadata = isset($call['metadata']) && is_array($call['metadata']) ? $call['metadata'] : array();
        $structured = isset($call['structuredOutput']) && is_array($call['structuredOutput']) ? $call['structuredOutput'] : array();
        $agent_label = isset($call['agentName']) ? $call['agentName'] : $agent_name;
        $sentiment = isset($call['sentiment']) ? $call['sentiment'] : 'neutral';
        if (is_array($sentiment)) $sentiment = isset($sentiment['label']) ? $sentiment['label'] : 'neutral';
        $comfort = strtolower((string)$sentiment) === 'positive' ? 'comfortable' : (strtolower((string)$sentiment) === 'negative' ? 'uncomfortable' : 'not_assessed');
        $call_meta = json_encode(array('comfort' => $comfort, 'sentiment' => strtolower((string)$sentiment), 'reason' => 'Imported from Vozon; interest category is based on structured agent output or explicit candidate transcript wording.', 'evidence' => $transcript, 'agentId' => $agent_id, 'agentName' => $agent_label, 'endReason' => isset($call['endReason']) ? $call['endReason'] : null, 'structuredOutput' => $structured, 'metadata' => $metadata, 'usage' => isset($call['usage']) ? $call['usage'] : null, 'billing' => isset($call['billing']) ? $call['billing'] : null, 'providerCall' => $call));
        $started_timestamp = isset($call['startedAt']) ? strtotime($call['startedAt']) : false;
        $started = $started_timestamp ? date('Y-m-d H:i:s', $started_timestamp) : date('Y-m-d H:i:s');

        $existing_call = $conn->prepare('SELECT id, comfort_analysis, status, duration, transcription, recording_url FROM `calls` WHERE `session_id` = ?');
        $existing_call->bind_param('s', $call_id);
        $existing_call->execute();
        $existing_call_result = $existing_call->get_result();
        $known_call = $existing_call_result->fetch_assoc();
        $existing_call->close();
        if (!$known_call || (string)$known_call['status'] !== $status || (int)$known_call['duration'] !== $duration || (string)$known_call['transcription'] !== $transcript || (string)$known_call['recording_url'] !== $recording) $call_changes++;
        $contact_name = vozon_find_contact_name($call);
        if ($contact_name === '' && $known_call && !empty($known_call['comfort_analysis'])) {
            $local_call_meta = json_decode($known_call['comfort_analysis'], true);
            if (is_array($local_call_meta)) $contact_name = vozon_find_contact_name($local_call_meta);
        }
        if ($contact_name === '') $contact_name = vozon_transcript_contact_name($transcript);
        if ($contact_name === '' && $phone !== '') {
            $name_phone = preg_replace('/[^0-9]/', '', $phone);
            $name_key = strlen($name_phone) >= 10 ? substr($name_phone, -10) : '';
            if ($name_key !== '' && isset($saved_names_by_phone[$name_key]) && count($saved_names_by_phone[$name_key]) === 1) $contact_name = key($saved_names_by_phone[$name_key]);
        }
        if ($contact_name !== '') $name_values_found++;
        if ($known_call) {
            $save_call = $conn->prepare('UPDATE `calls` SET `agent_id` = ?, `agent_name` = ?, `department` = ?, `from_number` = ?, `to_number` = ?, `direction` = ?, `status` = ?, `duration` = ?, `recording_url` = ?, `transcription` = ?, `comfort_analysis` = ?, `start_time` = ? WHERE `session_id` = ?');
            $save_call->bind_param('sssssssisssss', $agent_id, $agent_label, $call_department, $from_phone, $to_phone, $direction, $status, $duration, $recording, $transcript, $call_meta, $started, $call_id);
            $save_call->execute();
            $save_call->close();
        } else {
            $save_call = $conn->prepare('INSERT INTO `calls` (`session_id`, `agent_id`, `agent_name`, `department`, `from_number`, `to_number`, `direction`, `status`, `duration`, `recording_url`, `transcription`, `comfort_analysis`, `start_time`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $save_call->bind_param('ssssssssissss', $call_id, $agent_id, $agent_label, $call_department, $from_phone, $to_phone, $direction, $status, $duration, $recording, $transcript, $call_meta, $started);
            $save_call->execute();
            $save_call->close();
        }
        $call_count++;

        if ($phone !== '') {
            $contact_department = $call_department;
            if ($call_department === '') {
                if (stripos($agent_label, 'parcel') !== false) $contact_department = 'Parcel';
                elseif (stripos($agent_label, 'account') !== false) $contact_department = 'Accounts';
                elseif (stripos($agent_label, 'sales') !== false) $contact_department = 'Sales';
                elseif (stripos($agent_label, 'payment') !== false) $contact_department = 'Field Payment';
                elseif (stripos($agent_label, 'feedback') !== false) $contact_department = 'Feedback';
                elseif (stripos($agent_label, 'complaint') !== false) $contact_department = 'Complaints';
                elseif (stripos($agent_label, 'interview') !== false) $contact_department = 'HR Interview';
            }
            $metadata_lead_id = isset($metadata['leadId']) ? (int)$metadata['leadId'] : 0;
            $existing_lead = null;
            if ($metadata_lead_id > 0) {
                $match = $conn->prepare('SELECT id, name, department FROM `leads` WHERE `id` = ?');
                $match->bind_param('i', $metadata_lead_id);
            }
            if ($metadata_lead_id > 0) {
                $match->execute();
                $match_result = $match->get_result();
                $existing_lead = $match_result->fetch_assoc();
                $match->close();
            }
            if (!$existing_lead) {
                $phone_suffix = '%' . substr(preg_replace('/\D/', '', $phone), -10);
                if ($call_department !== '') {
                    $match = $conn->prepare("SELECT id, name, department FROM `leads` WHERE (`phone` = ? OR `phone` LIKE ?) AND `department` = ? ORDER BY CASE WHEN `name` IS NULL OR `name` = '' OR `name` LIKE 'Name not returned by Vozon%' THEN 1 ELSE 0 END, id DESC LIMIT 1");
                    $match->bind_param('sss', $phone, $phone_suffix, $contact_department);
                } else {
                    $match = $conn->prepare("SELECT id, name, department FROM `leads` WHERE `phone` = ? OR `phone` LIKE ? ORDER BY CASE WHEN `name` LIKE 'Name not returned by Vozon%' THEN 1 ELSE 0 END, id DESC LIMIT 1");
                    $match->bind_param('ss', $phone, $phone_suffix);
                }
                $match->execute();
                $match_result = $match->get_result();
                $existing_lead = $match_result->fetch_assoc();
                $match->close();
                if (!$existing_lead && $call_department === 'HR Calling') {
                    $match = $conn->prepare("SELECT id, name, department FROM `leads` WHERE (`phone` = ? OR `phone` LIKE ?) AND `department` = 'HR Interview' ORDER BY CASE WHEN `name` IS NULL OR `name` = '' OR `name` LIKE 'Name not returned by Vozon%' THEN 1 ELSE 0 END, id DESC LIMIT 1");
                    $match->bind_param('ss', $phone, $phone_suffix);
                    $match->execute();
                    $match_result = $match->get_result();
                    $existing_lead = $match_result->fetch_assoc();
                    $match->close();
                }
            }
            $existing_name = $existing_lead && isset($existing_lead['name']) ? trim($existing_lead['name']) : '';
            $existing_name_is_placeholder = $existing_name === '' || stripos($existing_name, 'Name not returned by Vozon') === 0 || stripos($existing_name, 'Caller ') === 0 || $existing_name === 'Name unavailable';
            $fallback_name = 'Name unavailable';
            $display_name = !$existing_name_is_placeholder ? $existing_name : ($contact_name !== '' ? $contact_name : $fallback_name);
            $notes = 'Imported from Vozon agent ' . $agent_label . '; provider outcome: ' . $status . '.';
            $source_other = 'Other Data';
            $lead_id_for_interview = 0;
            if ($existing_lead) {
                $lead_id_to_update = (int)$existing_lead['id'];
                $lead_id_for_interview = $lead_id_to_update;
                if ($existing_name_is_placeholder) {
                    $update_lead = $conn->prepare("UPDATE `leads` SET `source` = ?, `name` = ?, `vozon_call_id` = ?, `recording_url` = ?, `transcript` = ?, `call_duration` = ?, `call_status` = ?, `department_stage` = CASE WHEN `department` IN ('HR Calling', 'Parcel') THEN ? ELSE `department_stage` END, `ai_notes` = ?, `interest_summary` = ? WHERE `id` = ?");
                    $update_lead->bind_param('sssssissssi', $source_other, $display_name, $call_id, $recording, $transcript, $duration, $mapped_status, $mapped_status, $notes, $notes, $lead_id_to_update);
                    if ($display_name !== $existing_name) $names_updated++;
                } else {
                    $update_lead = $conn->prepare("UPDATE `leads` SET `source` = ?, `vozon_call_id` = ?, `recording_url` = ?, `transcript` = ?, `call_duration` = ?, `call_status` = ?, `department_stage` = CASE WHEN `department` IN ('HR Calling', 'Parcel') THEN ? ELSE `department_stage` END, `ai_notes` = ?, `interest_summary` = ? WHERE `id` = ?");
                    $update_lead->bind_param('ssssissssi', $source_other, $call_id, $recording, $transcript, $duration, $mapped_status, $mapped_status, $notes, $notes, $lead_id_to_update);
                }
                $update_lead->execute();
                $update_lead->close();
                $updated_count++;
            } elseif ($contact_department !== '') {
                $insert_lead = $conn->prepare('INSERT INTO `leads` (`source`, `department`, `department_stage`, `name`, `phone`, `call_status`, `call_duration`, `ai_notes`, `vozon_call_id`, `recording_url`, `transcript`, `interest_summary`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $insert_lead->bind_param('ssssssisssss', $source_other, $contact_department, $mapped_status, $display_name, $phone, $mapped_status, $duration, $notes, $call_id, $recording, $transcript, $notes);
                $insert_lead->execute();
                $insert_lead->close();
                $lead_id_for_interview = (int)$conn->insert_id;
                $created_count++;
            }
            if ($lead_id_for_interview > 0 && $mapped_status === 'Interview Interested') {
                $route = $conn->prepare("UPDATE `leads` SET `department` = 'HR Interview', `department_stage` = 'Interview Pending' WHERE `id` = ? AND `department` = 'HR Calling'");
                if ($route) { $route->bind_param('i', $lead_id_for_interview); $route->execute(); $route->close(); }
                $interview_check = $conn->prepare('SELECT id FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
                if ($interview_check) {
                    $interview_check->bind_param('i', $lead_id_for_interview); $interview_check->execute();
                    $has_interview = $interview_check->get_result()->fetch_assoc(); $interview_check->close();
                    if (!$has_interview) {
                        $add_interview = $conn->prepare('INSERT INTO `interviews` (`lead_id`, `stage`, `interview_notes`) VALUES (?, ?, ?)');
                        if ($add_interview) { $stage = 'Today Total'; $interview_notes = 'Candidate expressed interview interest in the Vozon call; routed to HR Interview.'; $add_interview->bind_param('iss', $lead_id_for_interview, $stage, $interview_notes); $add_interview->execute(); $add_interview->close(); }
                    }
                }
            }
        }
    }

    $missing_names = $conn->query("SELECT COUNT(*) AS total FROM `leads` WHERE `name` LIKE 'Name not returned by Vozon%'");
    if ($missing_names) {
        $missing_row = $missing_names->fetch_assoc();
        $missing_names->free();
        $remaining_missing_names = (int)$missing_row['total'];
        if ($remaining_missing_names > 0) {
            $conn->query("UPDATE `leads` SET `name` = 'Name unavailable' WHERE `name` LIKE 'Name not returned by Vozon%'");
            $names_updated += $remaining_missing_names;
        }
    }
    sort($provider_signature_parts, SORT_STRING);
    $provider_signature = hash('sha256', implode("\n", $provider_signature_parts));
    if (isset($previous_sync['signature']) && $previous_sync['signature'] === $provider_signature) $call_changes = 0;
    if ($sync_state) {
        rewind($sync_state); ftruncate($sync_state, 0);
        fwrite($sync_state, json_encode(array('synced_at' => time(), 'calls' => $call_count, 'signature' => $provider_signature)));
        fflush($sync_state); flock($sync_state, LOCK_UN); fclose($sync_state);
    }
    echo json_encode(array('success' => true, 'agents_synced' => count($agent_map), 'total_fetched' => count($all_calls), 'calls_synced' => $call_count, 'call_changes' => $call_changes, 'created_count' => $created_count, 'updated_count' => $updated_count, 'names_found' => $name_values_found, 'names_updated' => $names_updated, 'category' => 'Other Data', 'message' => 'Imported calls and transcripts from all Vozon agents; repeated syncs update the same call records.'));
    exit;
}

// ====================================================================
// ACTION 2: INITIATE OUTBOUND CALL VIA VOZON API
// ====================================================================
$lead_id = isset($_POST['lead_id']) ? (int)$_POST['lead_id'] : 0;
$lead = null;

if ($db_connected && $conn && $lead_id > 0) {
    $stmt = $conn->prepare("SELECT id, name, phone, source FROM `leads` WHERE `id` = ?");
    if ($stmt) {
        $stmt->bind_param("i", $lead_id);
        $stmt->execute();
        $res = $stmt->get_result();
        $lead = $res->fetch_assoc();
        $stmt->close();
    }
}

if (!$lead) {
    $lead = array(
        'id'     => $lead_id > 0 ? $lead_id : 1,
        'name'   => 'Candidate #' . $lead_id,
        'phone'  => '+919820033813',
        'source' => 'Job FB Data'
    );
}

$dest_phone = clean_e164_phone($lead['phone']);

// Payload for Vozon Outbound Call API
$call_payload = array(
    'agentId'     => VOZON_AGENT_ID,
    'phoneNumber' => $dest_phone,
    'metadata'    => array(
        'leadId'      => (string)$lead['id'],
        'name'        => $lead['name'],
        'source'      => $lead['source']
    )
);

// Trigger call to Vozon API
$vozon_res = vozon_api_request('calls/outbound', 'POST', $call_payload);

$call_id = '';
$call_status = 'Pending Call';
$recording_url = '';
$transcript = '';
$duration = 0;
$ai_notes = '';
$interview_created = false;
$telecom_error = '';

if ($vozon_res['success'] && isset($vozon_res['data'])) {
    // Call accepted by Vozon
    $c_data = isset($vozon_res['data']['call']) ? $vozon_res['data']['call'] : $vozon_res['data'];
    $call_id = isset($c_data['id']) ? $c_data['id'] : (isset($c_data['callId']) ? $c_data['callId'] : (isset($c_data['_id']) ? $c_data['_id'] : ''));

    // Wait 2.5 seconds to query initial live outcome
    usleep(2500000);

    if (!empty($call_id)) {
        $detail_res = vozon_api_request("calls/$call_id", 'GET');
        if ($detail_res['success'] && isset($detail_res['data']['call'])) {
            $cd = $detail_res['data']['call'];
            $st = isset($cd['status']) ? $cd['status'] : '';
            $duration = isset($cd['durationSeconds']) ? (int)$cd['durationSeconds'] : 0;
            $recording_url = isset($cd['recordingUrl']) ? $cd['recordingUrl'] : (isset($cd['recording']['downloadUrl']) ? $cd['recording']['downloadUrl'] : '');
            $err = isset($cd['errorMessage']) ? $cd['errorMessage'] : '';
            $reason = isset($cd['endReason']) ? $cd['endReason'] : '';

            if (!empty($cd['transcript_text'])) {
                $transcript = $cd['transcript_text'];
            } elseif (!empty($cd['transcription_text'])) {
                $transcript = $cd['transcription_text'];
            }

            if ($st === 'completed') {
                $call_status = 'Call Received';
                $ai_notes = "Vozon call completed ($duration s). Review the actual transcript to determine candidate interest.";
            } elseif ($st === 'failed') {
                if (stripos($err, '403') !== false || stripos($err, 'Forbidden') !== false) {
                    $call_status = 'Wrong Number';
                    $telecom_error = "Vozon Telecom Gateway Rejected (SIP 403 Forbidden). Carrier route denied destination: $dest_phone.";
                    $ai_notes = $telecom_error;
                } else {
                    $call_status = 'Not Received';
                    $telecom_error = "Vozon Call Failed: " . ($err ? $err : $reason);
                    $ai_notes = $telecom_error;
                }
            } else {
                $call_status = 'Call Received';
                $ai_notes = "Vozon Call Initiated on line (Status: $st). Waiting for candidate response.";
            }
        }
    }

    // Store only transcripts actually returned by the provider.
} else {
    // Vozon API returned error (e.g. 502 Vobiz rejection or 403 Forbidden)
    $raw_err = isset($vozon_res['data']['message']) ? $vozon_res['data']['message'] : (isset($vozon_res['error']) ? $vozon_res['error'] : 'HTTP Error ' . $vozon_res['http_code']);
    
    $telecom_error = $raw_err;
    $call_status = 'Call Failed';
    $ai_notes = "Vozon call request failed: $raw_err";
    $transcript = '';
}

// Compute Interest Summary & Follow-Up Date
$interest_summary = '';
$follow_up_date = null;

if ($call_status === 'Interview Interested') {
    $interest_summary = "INTERESTED: Candidate confirmed strong alignment with the job requirements and accepted the interview invitation for technical screening.";
} elseif ($call_status === 'Not Interested') {
    $interest_summary = "NOT INTERESTED: Candidate declined immediate opportunity. Follow-up requires explicit consent and manual scheduling.";
} elseif ($call_status === 'Call Received' && $duration > 0) {
    $interest_summary = "Call connected; follow-up is not scheduled until the candidate requests it or an operator schedules it.";
} elseif ($call_status === 'Call Failed' || $call_status === 'Not Received' || $call_status === 'Wrong Number') {
    $interest_summary = "Call did not reach a confirmed candidate outcome; no follow-up was scheduled.";
} else {
    $interest_summary = "Call outcome is not confirmed; no follow-up was scheduled.";
}

// The app has no consent field yet, so a call result alone never schedules a retry.

// Update Database
if ($db_connected && $conn && $lead_id > 0) {
    $esc_f_date = $follow_up_date ? "'$follow_up_date'" : "NULL";
    $upd = $conn->prepare("UPDATE `leads` SET `call_status` = ?, `call_duration` = ?, `ai_notes` = ?, `vozon_call_id` = ?, `recording_url` = ?, `transcript` = ?, `interest_summary` = ?, `follow_up_date` = ? WHERE `id` = ?");
    if ($upd) {
        $upd->bind_param("sissssssi", $call_status, $duration, $ai_notes, $call_id, $recording_url, $transcript, $interest_summary, $follow_up_date, $lead_id);
        $upd->execute();
        $upd->close();
    }

    $log = $conn->prepare("INSERT INTO `call_logs` (`lead_id`, `duration_sec`, `status_assigned`, `transcript`, `vozon_call_id`, `recording_url`) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log) {
        $log->bind_param("iissss", $lead_id, $duration, $call_status, $transcript, $call_id, $recording_url);
        $log->execute();
        $log->close();
    }

    if ($call_status === 'Interview Interested') {
        $chk = $conn->prepare("SELECT id FROM `interviews` WHERE `lead_id` = ?");
        if ($chk) {
            $chk->bind_param("i", $lead_id);
            $chk->execute();
            $res = $chk->get_result();
            if ($res->num_rows == 0) {
                $today = date('Y-m-d');
                $time = '11:00:00';
                $i_stmt = $conn->prepare("INSERT INTO `interviews` (`lead_id`, `stage`, `scheduled_date`, `scheduled_time`, `interview_notes`) VALUES (?, 'Today Total', ?, ?, ?)");
                if ($i_stmt) {
                    $i_stmt->bind_param("isss", $lead_id, $today, $time, $ai_notes);
                    $i_stmt->execute();
                    $i_stmt->close();
                    $interview_created = true;
                }
            }
            $chk->close();
        }
    } elseif ($follow_up_date !== null) {
        // Automatically schedule 2-day follow-up
        $chk_f = $conn->prepare("SELECT id FROM `interviews` WHERE `lead_id` = ?");
        if ($chk_f) {
            $chk_f->bind_param("i", $lead_id);
            $chk_f->execute();
            $res_f = $chk_f->get_result();
            if ($res_f->num_rows == 0) {
                $f_notes = "Automated 2-Day Re-engagement Followup: Candidate was not interested initially. Scheduled for $follow_up_date.";
                $time = '11:00:00';
                $f_stmt = $conn->prepare("INSERT INTO `interviews` (`lead_id`, `stage`, `scheduled_date`, `scheduled_time`, `interview_notes`) VALUES (?, 'Next Followup', ?, ?, ?)");
                if ($f_stmt) {
                    $f_stmt->bind_param("isss", $lead_id, $follow_up_date, $time, $f_notes);
                    $f_stmt->execute();
                    $f_stmt->close();
                }
            }
            $chk_f->close();
        }
    }
}

echo json_encode(array(
    'success'           => empty($telecom_error),
    'vozon_call_id'     => $call_id,
    'lead_id'           => $lead['id'],
    'name'              => $lead['name'],
    'phone'             => $dest_phone,
    'status'            => $call_status,
    'duration_sec'      => $duration,
    'recording_url'     => $recording_url,
    'transcript'        => $transcript,
    'ai_notes'          => $ai_notes,
    'telecom_error'     => $telecom_error,
    'interview_created' => $interview_created,
    'vozon_agent'       => 'HR-CBO (+918071583001)'
));
exit;
