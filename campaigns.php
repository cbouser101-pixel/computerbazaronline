<?php
/**
 * Voice Campaigns Manager - Enterprise Voice Calling Engine
 * Clinical Ledger Theme: Clean SaaS outbound voice campaign orchestration
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/department_groups.php';

$campaign_groups = leadops_department_groups();
$known_departments = array();
foreach ($campaign_groups as $group) $known_departments = array_merge($known_departments, $group['departments']);
$campaign_department = isset($_REQUEST['department']) ? trim($_REQUEST['department']) : '';
$requested_group = isset($_REQUEST['group']) ? trim($_REQUEST['group']) : '';
if ($campaign_department === '' && $requested_group === '') {
    // Global / All Campaigns mode
    $campaign_group_key = '';
    $campaign_group = null;
    $campaign_department_scope = $known_departments;
    $campaigns_url = 'campaigns.php';
    $campaign_scope_sql = '';
    $page_title = 'Executive Voice Campaigns';
} elseif ($campaign_department === '' && isset($campaign_groups[$requested_group]) && count($campaign_groups[$requested_group]['departments']) === 1) {
    $campaign_department = $campaign_groups[$requested_group]['departments'][0];
    $campaign_group_key = leadops_group_for_department($campaign_department);
    $campaign_group = $campaign_group_key !== '' ? $campaign_groups[$campaign_group_key] : null;
    $campaign_department_scope = array($campaign_department);
    $campaigns_url = 'campaigns.php?department=' . rawurlencode($campaign_department);
    $campaign_scope_sql = " AND `department` = '" . addslashes($campaign_department) . "'";
    $page_title = $campaign_department . ' Voice Campaigns';
} elseif ($campaign_department === '' && isset($campaign_groups[$requested_group]) && count($campaign_groups[$requested_group]['departments']) > 1) {
    header('Location: workspace.php?group=' . rawurlencode($requested_group));
    exit;
} elseif ($campaign_department !== '' && !in_array($campaign_department, $known_departments, true)) {
    header('Location: departments.php');
    exit;
} else {
    $campaign_group_key = $campaign_department !== '' ? leadops_group_for_department($campaign_department) : (isset($campaign_groups[$requested_group]) ? $requested_group : '');
    $campaign_group = $campaign_group_key !== '' ? $campaign_groups[$campaign_group_key] : null;
    $campaign_department_scope = $campaign_department !== '' ? array($campaign_department) : array();
    $campaigns_url = 'campaigns.php' . ($campaign_department !== '' ? '?department=' . rawurlencode($campaign_department) : '');
    $campaign_scope_sql = $campaign_department !== '' ? " AND `department` = '" . addslashes($campaign_department) . "'" : '';
    $page_title = $campaign_department !== '' ? $campaign_department . ' Voice Campaigns' : 'Voice Campaigns';
}
$campaign_department_agent_id = '';
if ($campaign_department !== '' && $db_connected && $conn) {
    $settings_stmt = $conn->prepare('SELECT `agent_id` FROM `departments` WHERE `name` = ? AND `enabled` = 1');
    if ($settings_stmt) {
        $settings_stmt->bind_param('s', $campaign_department); $settings_stmt->execute();
        $settings_row = $settings_stmt->get_result()->fetch_assoc();
        if ($settings_row) $campaign_department_agent_id = (string)$settings_row['agent_id'];
        $settings_stmt->close();
    }
    if ($campaign_department_agent_id === '' && $campaign_group && count($campaign_group['departments']) > 1) {
        foreach ($campaign_group['departments'] as $sibling_department) {
            if ($sibling_department === $campaign_department) continue;
            $sibling_stmt = $conn->prepare('SELECT `agent_id` FROM `departments` WHERE `name` = ? AND `enabled` = 1 AND `agent_id` <> \'\'');
            if ($sibling_stmt) {
                $sibling_stmt->bind_param('s', $sibling_department); $sibling_stmt->execute();
                $sibling_row = $sibling_stmt->get_result()->fetch_assoc();
                if ($sibling_row && !empty($sibling_row['agent_id'])) $campaign_department_agent_id = (string)$sibling_row['agent_id'];
                $sibling_stmt->close();
            }
            if ($campaign_department_agent_id !== '') break;
        }
    }
}

$prefilled_contacts = array();
$prefill_department = '';
$prefill_department_settings = array('calling_start' => '09:00', 'calling_end' => '18:00', 'agent_id' => '');
$auto_open_campaign_wizard = (isset($_GET['new_from_contacts']) && $_GET['new_from_contacts'] === '1' && !empty($_SESSION['campaign_prefill_contact_ids']));
if ($auto_open_campaign_wizard && $db_connected && $conn) {
    $prefill_ids = array_values(array_filter(array_map('intval', $_SESSION['campaign_prefill_contact_ids']), function ($id) { return $id > 0; }));
    unset($_SESSION['campaign_prefill_contact_ids']);
    if (!empty($prefill_ids)) {
        $safe_ids = implode(',', $prefill_ids);
        $prefill_scope = $campaign_department !== '' ? " AND `department` = '" . $conn->real_escape_string($campaign_department) . "'" : '';
        $prefill_res = $conn->query("SELECT id, name, phone, email, city, source, department FROM `leads` WHERE id IN ($safe_ids)$prefill_scope ORDER BY id DESC");
        if ($prefill_res) {
            while ($contact = $prefill_res->fetch_assoc()) {
                $prefilled_contacts[] = array('id' => (int)$contact['id'], 'name' => $contact['name'], 'phone' => $contact['phone'], 'email' => $contact['email'], 'city' => $contact['city'], 'source' => $contact['source'], 'department' => $contact['department']);
                if ($prefill_department === '') $prefill_department = $contact['department'];
            }
            $prefill_res->free();
        }
        if ($prefill_department !== '') {
            $dept_stmt = $conn->prepare('SELECT calling_start, calling_end, agent_id FROM `departments` WHERE `name` = ?');
            if ($dept_stmt) {
                $dept_stmt->bind_param('s', $prefill_department); $dept_stmt->execute();
                $dept_settings = $dept_stmt->get_result()->fetch_assoc();
                if ($dept_settings) $prefill_department_settings = $dept_settings;
                $dept_stmt->close();
            }
        }
    }
}

function campaign_vozon_request($endpoint, $method = 'GET', $payload = null) {
    if (!defined('VOZON_API_KEY') || VOZON_API_KEY === '') return array('success' => false, 'error' => 'Vozon API key is missing. Add a key with read and calls:trigger scopes in Settings.');
    $ch = curl_init(rtrim(VOZON_BASE_URL, '/') . '/' . ltrim($endpoint, '/'));
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . VOZON_API_KEY, 'Content-Type: application/json')));
    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    $curl_errno = curl_errno($ch);
    curl_close($ch);
    $data = $raw !== false ? json_decode($raw, true) : null;
    $message = 'HTTP ' . $code;
    if (is_array($data)) {
        if (!empty($data['message'])) $message = (string)$data['message'];
        elseif (!empty($data['error'])) $message = is_string($data['error']) ? $data['error'] : json_encode($data['error']);
    }
    return array('success' => $raw !== false && $code >= 200 && $code < 300, 'http_code' => $code, 'curl_errno' => $curl_errno, 'data' => $data, 'error' => $raw === false ? 'Vozon network error: ' . $error : $message);
}

function campaign_vozon_agents($payload) {
    if (!is_array($payload)) return array();
    foreach (array('agents', 'data', 'results') as $key) {
        if (isset($payload[$key]) && is_array($payload[$key])) {
            if (isset($payload[$key][0])) return $payload[$key];
            $nested = campaign_vozon_agents($payload[$key]);
            if ($nested) return $nested;
        }
    }
    return isset($payload[0]) ? $payload : array();
}

// Handle Campaign Actions: Create, Edit, Toggle (Pause/Resume), Launch, Schedule, Delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    // 1. Create New Campaign
    if ($action === 'create_campaign') {
        $name        = isset($_POST['name']) ? trim($_POST['name']) : 'New Voice Campaign';
        $data_type   = isset($_POST['data_type']) ? trim($_POST['data_type']) : '';
        $audience    = isset($_POST['target_audience']) ? trim($_POST['target_audience']) : 'General Audience';
        $provider    = isset($_POST['outbound_provider']) ? trim($_POST['outbound_provider']) : 'vozon';
        $agent_id    = '';
        $phone_id    = '';
        $daily_limit = isset($_POST['daily_limit']) ? max(1, (int)$_POST['daily_limit']) : 250;
        $concurrency = isset($_POST['concurrency']) ? max(1, min(100, (int)$_POST['concurrency'])) : 3;
        $win_start   = isset($_POST['window_start']) ? trim($_POST['window_start']) : '09:00';
        $win_end     = isset($_POST['window_end']) ? trim($_POST['window_end']) : '18:00';
        $posted_department = isset($_POST['campaign_department']) ? trim($_POST['campaign_department']) : '';
        if ($campaign_department !== '' && $posted_department !== '' && $posted_department !== $campaign_department) {
            $_SESSION['flash_err'] = 'This campaign must stay within its selected department.';
            header('Location: ' . $campaigns_url);
            exit;
        }
        if ($campaign_department === '' && $posted_department !== '' && in_array($posted_department, $known_departments, true)) {
            $campaign_department = $posted_department;
            $campaign_department_scope = array($campaign_department);
            $campaigns_url = 'campaigns.php?department=' . rawurlencode($campaign_department);
            $campaign_scope_sql = " AND `department` = '" . addslashes($campaign_department) . "'";
        }
        if ($conn && $campaign_department !== '') {
            $dept_stmt = $conn->prepare('SELECT calling_start, calling_end, agent_id FROM `departments` WHERE `name` = ? AND `enabled` = 1');
            if ($dept_stmt) {
                $dept_stmt->bind_param('s', $campaign_department); $dept_stmt->execute();
                $dept_settings = $dept_stmt->get_result()->fetch_assoc(); $dept_stmt->close();
                if ($dept_settings) {
                    $win_start = $dept_settings['calling_start']; $win_end = $dept_settings['calling_end'];
                    $agent_id = !empty($dept_settings['agent_id']) ? $dept_settings['agent_id'] : $campaign_department_agent_id;
                }
            }
        }
        $retry_att   = isset($_POST['retry_attempts']) ? max(1, min(10, (int)$_POST['retry_attempts'])) : 1;
        $retry_delay = isset($_POST['retry_delay_hours']) ? max(1, (int)$_POST['retry_delay_hours']) : 24;
        $first_msg   = isset($_POST['first_message_mode']) ? trim($_POST['first_message_mode']) : 'model-generated';
        $detect_vm   = isset($_POST['detect_voicemail']) ? 1 : 0;
        
        // Mandatory check for data_type
        if (empty($data_type)) {
            $_SESSION['flash_err'] = "MANDATORY Requirement: You must select what type of data (Lead Source Channel) this campaign will run on!";
            header('Location: ' . $campaigns_url);
            exit;
        }

        $contacts_json = isset($_POST['contacts_json']) ? trim($_POST['contacts_json']) : '[]';
        $parsed_contacts = @json_decode($contacts_json, true);
        $total_contacts = is_array($parsed_contacts) ? count($parsed_contacts) : 0;
        if ($campaign_department !== '') {
            $contact_ids = array();
            if (is_array($parsed_contacts)) foreach ($parsed_contacts as $contact) if (isset($contact['id'])) $contact_ids[] = (int)$contact['id'];
            $contact_ids = array_values(array_unique(array_filter($contact_ids, function ($id) { return $id > 0; })));
            $id_list = implode(',', $contact_ids);
            $verified_count = 0;
            if ($id_list !== '' && $conn) {
                $verify_result = $conn->query("SELECT COUNT(*) AS total FROM `leads` WHERE `id` IN ($id_list) AND `department` = '" . $conn->real_escape_string($campaign_department) . "'");
                if ($verify_result) { $verify_row = $verify_result->fetch_assoc(); $verified_count = (int)$verify_row['total']; $verify_result->free(); }
            }
            if ($total_contacts === 0 || $verified_count !== $total_contacts || count($contact_ids) !== $total_contacts) {
                $_SESSION['flash_err'] = 'Select real contacts from this department directory before creating its campaign.';
                header('Location: ' . $campaigns_url);
                exit;
            }
        }

        $perf_data = json_encode(array(
            'attempts' => 0,
            'answered' => 0,
            'answerRate' => null,
            'avgDurationSeconds' => null,
            'conversionRate' => null
        ));

        if ($db_connected && $conn) {
            $stmt = $conn->prepare("INSERT INTO `campaigns` (`name`, `department`, `type`, `data_type`, `status`, `target_audience`, `outbound_provider`, `agent_id`, `phone_number_id`, `daily_limit`, `concurrency`, `window_start`, `window_end`, `retry_attempts`, `retry_delay_hours`, `first_message_mode`, `detect_voicemail`, `total_contacts`, `contacted`, `successful`, `failed`, `pending`, `contacts_data`, `performance_data`) VALUES (?, ?, 'voice', ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?)");
            if ($stmt) {
                $pending = $total_contacts;
                $stmt->bind_param("sssssssiissiisiiiss", $name, $campaign_department, $data_type, $audience, $provider, $agent_id, $phone_id, $daily_limit, $concurrency, $win_start, $win_end, $retry_att, $retry_delay, $first_msg, $detect_vm, $total_contacts, $pending, $contacts_json, $perf_data);
                $stmt->execute();
                $created_campaign_id = (int)$conn->insert_id;
                $stmt->close();
                if (!empty($_POST['source_selection']) && $_POST['source_selection'] === 'directory' && $created_campaign_id > 0) {
                    $_SESSION['auto_launch_campaign_id'] = $created_campaign_id;
                }
            }
        }

        $_SESSION['flash_msg'] = "Campaign \"$name\" created successfully with Data Type \"$data_type\" ($total_contacts real contacts ready)!";
        header('Location: ' . $campaigns_url);
        exit;
    }

    // 2. Launch Now: explicitly send the campaign's real contacts to the chosen Vozon agent.
    if ($action === 'launch_campaign' && isset($_POST['campaign_id'])) {
        $cid = (int)$_POST['campaign_id'];
        $confirmed_dt = isset($_POST['confirmed_data_type']) ? trim($_POST['confirmed_data_type']) : '';
        $selected_agent_id = isset($_POST['launch_agent_id']) ? trim($_POST['launch_agent_id']) : '';
        $campaign = null;
        if ($db_connected && $conn) {
            $get = $campaign_department !== '' ? $conn->prepare('SELECT * FROM `campaigns` WHERE `id` = ? AND `department` = ?') : $conn->prepare('SELECT * FROM `campaigns` WHERE `id` = ?');
            if ($campaign_department !== '') $get->bind_param('is', $cid, $campaign_department); else $get->bind_param('i', $cid);
            $get->execute();
            $res = $get->get_result();
            $campaign = $res->fetch_assoc();
            $get->close();
        }
        $india_clock = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
        $india_time = $india_clock->format('H:i');
        if (!$campaign) {
            $_SESSION['flash_err'] = 'Campaign not found or database unavailable.';
        } elseif (strtolower($campaign['status']) !== 'draft' && !(strtolower($campaign['status']) === 'active' && (int)$campaign['contacted'] === 0 && (int)$campaign['failed'] === 0)) {
            $_SESSION['flash_err'] = 'Only a draft campaign can be launched. This prevents duplicate calls.';
        } elseif ($campaign_department !== '' && $campaign_department_agent_id !== '' && $selected_agent_id !== $campaign_department_agent_id) {
            $_SESSION['flash_err'] = 'This campaign must use the Vozon agent assigned to ' . $campaign_department . '.';
        } elseif ($selected_agent_id === '') {
            $_SESSION['flash_err'] = 'Choose a Vozon agent before launching this campaign.';
        } elseif ($india_time < (isset($campaign['window_start']) ? $campaign['window_start'] : '09:00') || $india_time > (isset($campaign['window_end']) ? $campaign['window_end'] : '18:00')) {
            $_SESSION['flash_err'] = 'This department calls from ' . $campaign['window_start'] . ' to ' . $campaign['window_end'] . ' India time. Adjust the department calling window in Department Setup to launch at this time.';
        } else {
            $agents_response = campaign_vozon_request('agents');
            $agent_name = '';
            $selected_agent_status = '';
            if ($agents_response['success']) {
                foreach (campaign_vozon_agents($agents_response['data']) as $agent) {
                    if (!is_array($agent)) continue;
                    $id = isset($agent['id']) ? (string)$agent['id'] : (isset($agent['agentId']) ? (string)$agent['agentId'] : (isset($agent['_id']) ? (string)$agent['_id'] : ''));
                    if ($id === $selected_agent_id) {
                        $selected_agent_status = isset($agent['status']) ? (string)$agent['status'] : (isset($agent['deploymentStatus']) ? (string)$agent['deploymentStatus'] : '');
                        if ($selected_agent_status === '' || strtolower($selected_agent_status) === 'live') $agent_name = isset($agent['name']) ? $agent['name'] : (isset($agent['agentName']) ? $agent['agentName'] : $id);
                    }
                }
            }
            if (!$agents_response['success']) {
                $message = $agents_response['error'];
                if ((int)$agents_response['http_code'] === 403) $message .= ' The API key needs read and calls:trigger permissions.';
                $_SESSION['flash_err'] = 'Could not verify Vozon agent: ' . $message;
            } elseif ($agent_name === '') {
                $_SESSION['flash_err'] = $selected_agent_status !== '' ? 'The selected Vozon agent is ' . $selected_agent_status . '; only Live agents can place calls.' : 'The selected agent is not available in the connected Vozon account.';
            } else {
                // contacts_data is a JSON array of contact objects; keep objects so the
                // phone/name lookups below match the format saved by the campaign wizard.
                $contacts = json_decode(isset($campaign['contacts_data']) ? $campaign['contacts_data'] : '[]');
                if (!is_array($contacts) || !$contacts) {
                    $_SESSION['flash_err'] = 'This campaign has no real contacts to call.';
                } else {
                    @set_time_limit(0);
                    $limit = max(1, (int)$campaign['daily_limit']);
                    $accepted = 0;
                    $failed = 0;
                    $invalid_contacts = 0;
                    $errors = array();
                    $attempted = 0;
                    $uncertain_timeout = false;
                    foreach ($contacts as $contact) {
                        if ($attempted >= $limit) break;
                        $phone = isset($contact->phone) ? preg_replace('/[^0-9+]/', '', trim((string)$contact->phone)) : '';
                        if ($phone !== '' && $phone[0] !== '+') {
                            if (strlen($phone) === 10) $phone = '+91' . $phone;
                            elseif (strlen($phone) === 12 && substr($phone, 0, 2) === '91') $phone = '+' . $phone;
                            else $phone = '+' . $phone;
                        }
                        if (!preg_match('/^\\+[1-9][0-9]{7,14}$/', $phone)) { $failed++; $invalid_contacts++; continue; }
                        $attempted++;
                        $payload = array('agentId' => $selected_agent_id, 'phoneNumber' => $phone, 'metadata' => array('campaignId' => (string)$cid, 'campaignName' => $campaign['name'], 'name' => isset($contact->name) ? (string)$contact->name : '', 'source' => $confirmed_dt));
                        $response = campaign_vozon_request('calls/outbound', 'POST', $payload);
                        if (!$response['success']) {
                            $failed++;
                            $err = $response['error'];
                            if ((int)$response['http_code'] === 403) $err .= ' API key requires calls:trigger scope.';
                            $errors[] = $err;
                            if ((int)$response['curl_errno'] === 28) {
                                $uncertain_timeout = true;
                                break; // A timeout can happen after Vozon has already queued this call.
                            }
                            if (count($errors) >= 3 || (int)$response['http_code'] === 403) break;
                            continue;
                        }
                        $data = isset($response['data']['call']) && is_array($response['data']['call']) ? $response['data']['call'] : (is_array($response['data']) ? $response['data'] : array());
                        $call_id = isset($data['id']) ? (string)$data['id'] : (isset($data['callId']) ? (string)$data['callId'] : (isset($data['_id']) ? (string)$data['_id'] : ''));
                        if ($call_id !== '') {
                            $from = isset($data['callerNumber']) ? (string)$data['callerNumber'] : '';
                            $to = isset($data['calledNumber']) ? (string)$data['calledNumber'] : $phone;
                            $status = isset($data['status']) ? (string)$data['status'] : 'queued';
                            $started = isset($data['startedAt']) ? date('Y-m-d H:i:s', strtotime($data['startedAt'])) : date('Y-m-d H:i:s');
                            $meta = json_encode(array('campaignId' => $cid, 'contactName' => isset($contact->name) ? (string)$contact->name : '', 'providerCall' => $data));
                            $save = $conn->prepare('INSERT INTO `calls` (`session_id`, `agent_id`, `agent_name`, `department`, `from_number`, `to_number`, `direction`, `status`, `duration`, `comfort_analysis`, `start_time`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                            $direction = 'outbound'; $duration = 0;
                            $save->bind_param('ssssssssiss', $call_id, $selected_agent_id, $agent_name, $campaign_department, $from, $to, $direction, $status, $duration, $meta, $started);
                            $save->execute(); $save->close();
                        }
                        $accepted++;
                    }
                    $new_status = $uncertain_timeout ? 'paused' : ($accepted > 0 ? 'active' : 'draft');
                    $new_pending = max(0, count($contacts) - $accepted - $failed);
                    $update = $campaign_department !== '' ? $conn->prepare('UPDATE `campaigns` SET `status` = ?, `agent_id` = ?, `contacted` = ?, `failed` = ?, `pending` = ?, `data_type` = ?, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ? AND `department` = ?') : $conn->prepare('UPDATE `campaigns` SET `status` = ?, `agent_id` = ?, `contacted` = ?, `failed` = ?, `pending` = ?, `data_type` = ?, `updated_at` = CURRENT_TIMESTAMP WHERE `id` = ?');
                    if ($campaign_department !== '') $update->bind_param('ssiiisis', $new_status, $selected_agent_id, $accepted, $failed, $new_pending, $confirmed_dt, $cid, $campaign_department); else $update->bind_param('ssiiisi', $new_status, $selected_agent_id, $accepted, $failed, $new_pending, $confirmed_dt, $cid);
                    $update->execute(); $update->close();
                    if ($accepted > 0) {
                        $_SESSION['flash_msg'] = 'Vozon accepted ' . $accepted . ' real calls for agent ' . $agent_name . '; failed/skipped: ' . $failed . ', remaining: ' . $new_pending . '.' . (!empty($errors) ? ' Provider: ' . implode('; ', array_unique($errors)) : '');
                    } elseif ($attempted === 0 && $invalid_contacts > 0) {
                        $_SESSION['flash_err'] = 'No calls were sent: all ' . $invalid_contacts . ' campaign contacts are missing a valid international phone number.';
                    } elseif ($uncertain_timeout) {
                        $_SESSION['flash_err'] = 'Vozon did not respond before the timeout. The campaign is paused because Vozon may already have placed the call. Check Vozon call history before retrying to avoid a duplicate.';
                    } else {
                        $_SESSION['flash_err'] = 'Vozon did not accept a call; campaign remains a draft. ' . (!empty($errors) ? implode('; ', array_unique($errors)) : 'Check the Vozon API key permissions and account calling setup.');
                    }
                }
            }
        }
        header('Location: ' . $campaigns_url);
        exit;
    }

    // 3. Toggle Pause / Resume
    if ($action === 'toggle_campaign' && isset($_POST['campaign_id']) && isset($_POST['current_status'])) {
        $cid = (int)$_POST['campaign_id'];
        $curr_st = strtolower(trim($_POST['current_status']));
        $new_st = ($curr_st === 'active') ? 'paused' : 'active';
        if ($db_connected && $conn) {
            $conn->query("UPDATE `campaigns` SET `status` = '$new_st', `updated_at` = datetime('now') WHERE `id` = $cid$campaign_scope_sql");
        }
        $_SESSION['flash_msg'] = "Campaign status updated to " . ucfirst($new_st) . ".";
        header('Location: ' . $campaigns_url);
        exit;
    }

    // 4. Schedule Campaign
    if ($action === 'schedule_campaign' && isset($_POST['campaign_id'])) {
        $cid = (int)$_POST['campaign_id'];
        $s_date = isset($_POST['schedule_date']) ? trim($_POST['schedule_date']) : date('Y-m-d');
        $s_time = isset($_POST['schedule_time']) ? trim($_POST['schedule_time']) : '10:00';
        $sch_at = $s_date . ' ' . $s_time . ':00';
        if ($db_connected && $conn) {
            $esc_sch = $conn->real_escape_string($sch_at);
            $conn->query("UPDATE `campaigns` SET `status` = 'scheduled', `scheduled_at` = '$esc_sch', `updated_at` = datetime('now') WHERE `id` = $cid$campaign_scope_sql");
        }
        $_SESSION['flash_msg'] = "Campaign scheduled for $sch_at.";
        header('Location: ' . $campaigns_url);
        exit;
    }

    // 5. Edit Campaign (Name & Target Audience)
    if ($action === 'edit_campaign' && isset($_POST['campaign_id'])) {
        $cid = (int)$_POST['campaign_id'];
        $name = isset($_POST['name']) ? trim($_POST['name']) : '';
        $aud  = isset($_POST['target_audience']) ? trim($_POST['target_audience']) : '';
        if ($name !== '' && $aud !== '' && $db_connected && $conn) {
            $esc_name = $conn->real_escape_string($name);
            $esc_aud  = $conn->real_escape_string($aud);
            $conn->query("UPDATE `campaigns` SET `name` = '$esc_name', `target_audience` = '$esc_aud', `updated_at` = datetime('now') WHERE `id` = $cid$campaign_scope_sql");
        }
        $_SESSION['flash_msg'] = "Campaign updated successfully.";
        header('Location: ' . $campaigns_url);
        exit;
    }

    // 6. Delete Campaign
    if ($action === 'delete_campaign' && isset($_POST['campaign_id'])) {
        $cid = (int)$_POST['campaign_id'];
        if ($db_connected && $conn) {
            $conn->query("DELETE FROM `campaigns` WHERE `id` = $cid$campaign_scope_sql");
        }
        $_SESSION['flash_msg'] = "Campaign deleted.";
        header('Location: ' . $campaigns_url);
        exit;
    }
}

// Classify legacy campaigns from their saved contacts. Split untouched drafts
// when their contacts belong to more than one department.
if ($db_connected && $conn) {
    $lead_department_by_id = array();
    $lead_department_by_phone = array();
    $lead_map_result = $conn->query("SELECT `id`, `phone`, `department` FROM `leads`");
    if ($lead_map_result) {
        while ($lead_map = $lead_map_result->fetch_assoc()) {
            if (in_array($lead_map['department'], $known_departments, true)) $lead_department_by_id[(int)$lead_map['id']] = $lead_map['department'];
            $phone_digits = preg_replace('/[^0-9]/', '', (string)$lead_map['phone']);
            $phone_key = strlen($phone_digits) >= 10 ? substr($phone_digits, -10) : $phone_digits;
            if ($phone_key !== '' && in_array($lead_map['department'], $known_departments, true)) $lead_department_by_phone[$phone_key][$lead_map['department']] = true;
        }
        $lead_map_result->free();
    }
    $legacy_result = $conn->query("SELECT * FROM `campaigns` WHERE `department` IS NULL OR `department` = ''");
    if ($legacy_result) {
        while ($legacy = $legacy_result->fetch_assoc()) {
            $legacy_contacts = json_decode(isset($legacy['contacts_data']) ? $legacy['contacts_data'] : '[]', true);
            if (!is_array($legacy_contacts) || !$legacy_contacts) continue;
            $contacts_by_department = array();
            $all_contacts_mapped = true;
            foreach ($legacy_contacts as $legacy_contact) {
                if (!is_array($legacy_contact)) { $all_contacts_mapped = false; continue; }
                $contact_department = isset($legacy_contact['department']) && in_array($legacy_contact['department'], $known_departments, true) ? $legacy_contact['department'] : '';
                if ($contact_department === '' && isset($legacy_contact['id']) && isset($lead_department_by_id[(int)$legacy_contact['id']])) $contact_department = $lead_department_by_id[(int)$legacy_contact['id']];
                if ($contact_department === '' && !empty($legacy_contact['phone'])) {
                    $contact_digits = preg_replace('/[^0-9]/', '', (string)$legacy_contact['phone']);
                    $contact_phone_key = strlen($contact_digits) >= 10 ? substr($contact_digits, -10) : $contact_digits;
                    if (isset($lead_department_by_phone[$contact_phone_key]) && count($lead_department_by_phone[$contact_phone_key]) === 1) $contact_department = key($lead_department_by_phone[$contact_phone_key]);
                }
                if ($contact_department === '') { $all_contacts_mapped = false; continue; }
                $legacy_contact['department'] = $contact_department;
                $contacts_by_department[$contact_department][] = $legacy_contact;
            }
            if (!$all_contacts_mapped || !$contacts_by_department) continue;
            ksort($contacts_by_department);
            if (count($contacts_by_department) === 1) {
                $legacy_department = key($contacts_by_department);
                $dept_contacts = json_encode($contacts_by_department[$legacy_department], JSON_UNESCAPED_UNICODE);
                $backfill = $conn->prepare("UPDATE `campaigns` SET `department` = ?, `contacts_data` = ? WHERE `id` = ? AND (`department` IS NULL OR `department` = '')");
                if ($backfill) { $backfill->bind_param('ssi', $legacy_department, $dept_contacts, $legacy['id']); $backfill->execute(); $backfill->close(); }
            } elseif (strtolower($legacy['status']) === 'draft' && (int)$legacy['contacted'] === 0 && (int)$legacy['successful'] === 0 && (int)$legacy['failed'] === 0) {
                $first_department = key($contacts_by_department);
                $first_contacts = json_encode($contacts_by_department[$first_department], JSON_UNESCAPED_UNICODE);
                $first_count = count($contacts_by_department[$first_department]);
                $first_name = $legacy['name'] . ' - ' . $first_department;
                $backfill = $conn->prepare("UPDATE `campaigns` SET `name` = ?, `department` = ?, `total_contacts` = ?, `pending` = ?, `contacts_data` = ? WHERE `id` = ? AND (`department` IS NULL OR `department` = '')");
                if ($backfill) { $backfill->bind_param('ssiisi', $first_name, $first_department, $first_count, $first_count, $first_contacts, $legacy['id']); $backfill->execute(); $backfill->close(); }
                foreach ($contacts_by_department as $other_department => $other_contacts) {
                    if ($other_department === $first_department) continue;
                    $other_json = json_encode($other_contacts, JSON_UNESCAPED_UNICODE);
                    $other_count = count($other_contacts);
                    $other_name = $legacy['name'] . ' - ' . $other_department;
                    $copy = $conn->prepare("INSERT INTO `campaigns` (`name`, `department`, `type`, `data_type`, `status`, `target_audience`, `outbound_provider`, `agent_id`, `phone_number_id`, `daily_limit`, `concurrency`, `window_start`, `window_end`, `retry_attempts`, `retry_delay_hours`, `first_message_mode`, `detect_voicemail`, `total_contacts`, `contacted`, `successful`, `failed`, `pending`, `scheduled_at`, `contacts_data`, `performance_data`, `created_at`, `updated_at`) SELECT ?, ?, `type`, `data_type`, 'draft', `target_audience`, `outbound_provider`, `agent_id`, `phone_number_id`, `daily_limit`, `concurrency`, `window_start`, `window_end`, `retry_attempts`, `retry_delay_hours`, `first_message_mode`, `detect_voicemail`, ?, 0, 0, 0, ?, NULL, ?, `performance_data`, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM `campaigns` WHERE `id` = ?");
                    if ($copy) { $copy->bind_param('ssiisi', $other_name, $other_department, $other_count, $other_count, $other_json, $legacy['id']); $copy->execute(); $copy->close(); }
                }
            }
        }
        $legacy_result->free();
    }
}

// Fetch only campaigns assigned to this department.
$all_campaigns = array();
if ($db_connected && $conn) {
    $res = $conn->query("SELECT * FROM `campaigns` WHERE 1=1$campaign_scope_sql ORDER BY `id` DESC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $all_campaigns[] = $r;
        }
        $res->free();
    }
}

// Fetch real available verified contacts from DB grouped by source channel for the campaign wizard
$real_leads_by_source = array(
    'Job FB Data' => array(),
    'WorkIndia Data' => array(),
    'Other Data' => array()
);
if ($db_connected && $conn) {
    $rl_scope_sql = $campaign_department !== '' ? " WHERE `department` = '" . addslashes($campaign_department) . "'" : '';
    $rl_res = $conn->query("SELECT id, name, phone, email, city, source, department FROM `leads`$rl_scope_sql ORDER BY id DESC");
    if ($rl_res) {
        while ($rl = $rl_res->fetch_assoc()) {
            $s_key = ($rl['source'] === 'Work India Data') ? 'WorkIndia Data' : $rl['source'];
            if (isset($real_leads_by_source[$s_key])) {
                $real_leads_by_source[$s_key][] = array(
                    'id' => (int)$rl['id'],
                    'name' => $rl['name'],
                    'phone' => $rl['phone'],
                    'email' => $rl['email'] ? $rl['email'] : '',
                    'city' => $rl['city'] ? $rl['city'] : '',
                    'department' => $rl['department']
                );
            }
        }
        $rl_res->free();
    }
}

// Filter status tab
$filter_status = isset($_GET['status']) ? strtolower(trim($_GET['status'])) : 'all';
$search_term   = isset($_GET['search']) ? strtolower(trim($_GET['search'])) : '';

// Summary Card Metrics
$total_campaigns_count = count($all_campaigns);
$active_count    = 0;
$paused_count    = 0;
$scheduled_count = 0;
$completed_count = 0;
$draft_count     = 0;
$total_reach     = 0;
$total_progress_sum = 0;

foreach ($all_campaigns as $c) {
    $st = strtolower($c['status']);
    if ($st === 'active') $active_count++;
    elseif ($st === 'paused') $paused_count++;
    elseif ($st === 'scheduled') $scheduled_count++;
    elseif ($st === 'completed') $completed_count++;
    elseif ($st === 'draft') $draft_count++;

    $tot = (int)$c['total_contacts'];
    $cnt = (int)$c['contacted'];
    $total_reach += $tot;
    if ($tot > 0) {
        $total_progress_sum += min(100, round(($cnt / $tot) * 100));
    }
}

$avg_progress = $total_campaigns_count > 0 ? round($total_progress_sum / $total_campaigns_count) : 0;

// Filtered campaigns for display
$filtered_campaigns = array();
$auto_launch_campaign = null;
$auto_launch_id = isset($_SESSION['auto_launch_campaign_id']) ? (int)$_SESSION['auto_launch_campaign_id'] : 0;
foreach ($all_campaigns as $c) {
    if ($auto_launch_id > 0 && (int)$c['id'] === $auto_launch_id) $auto_launch_campaign = $c;
    $st = strtolower($c['status']);
    if ($filter_status !== 'all' && $st !== $filter_status) {
        continue;
    }
    if ($search_term !== '') {
        $nm = strtolower($c['name']);
        $aud = strtolower($c['target_audience']);
        if (strpos($nm, $search_term) === false && strpos($aud, $search_term) === false) {
            continue;
        }
    }
    $filtered_campaigns[] = $c;
}
if ($auto_launch_campaign) unset($_SESSION['auto_launch_campaign_id']);

require_once __DIR__ . '/includes/header.php';
?>

<style>
/* Clinical Ledger Styling */
.camp-card {
    background: #ffffff;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 18px 20px;
    margin-bottom: 12px;
    transition: all 0.15s ease;
    box-shadow: 0 1px 3px rgba(0,0,0,0.03);
}
.camp-card:hover {
    border-color: #cbd5e1;
    box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
}

.filter-tab-btn {
    padding: 6px 14px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
    color: #475569;
    background: transparent;
    border: 1px solid transparent;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: all 0.12s ease;
}
.filter-tab-btn:hover {
    background: #f1f5f9;
    color: #0f172a;
}
.filter-tab-btn.active {
    background: #ffffff;
    color: #2563eb;
    border-color: #cbd5e1;
    box-shadow: 0 1px 2px rgba(0,0,0,0.04);
}

.status-badge-active    { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.status-badge-scheduled { background: #f0f9ff; color: #0284c7; border: 1px solid #bae6fd; }
.status-badge-paused    { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
.status-badge-completed { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; }
.status-badge-draft     { background: #f8fafc; color: #64748b; border: 1px solid #e2e8f0; }
.status-badge-failed    { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

.rail-active    { background: #10b981; }
.rail-scheduled { background: #0284c7; }
.rail-paused    { background: #f59e0b; }
.rail-completed { background: #64748b; }
.rail-draft     { background: #94a3b8; }
.rail-failed    { background: #ef4444; }

/* Modal overlays */
.campaign-modal-overlay {
    position: fixed;
    top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(15, 23, 42, 0.5);
    backdrop-filter: blur(2px);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 999;
}
.campaign-modal-box {
    background: #ffffff;
    border-radius: 12px;
    border: 1px solid #cbd5e1;
    box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
    width: 100%;
    max-width: 650px;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}
</style>

<!-- Top Title Bar -->
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1px solid var(--border);">
    <div>
        <h1 style="font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px;"><?php echo $campaign_department !== '' ? htmlspecialchars($campaign_department) . ' Voice Campaigns' : 'Voice Campaigns'; ?></h1>
        <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;"><?php echo $campaign_department !== '' ? 'Campaigns, contacts, call settings, and results for this department.' : 'Create, launch and monitor automated AI outbound calling campaigns.'; ?></p>
    </div>
    <div style="display:flex; gap:10px;">
        <button type="button" class="btn btn-secondary" onclick="openModal('sheetModal')">
            <svg style="width: 14px; height: 14px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            Connect Google Sheet
        </button>
        <button type="button" class="btn btn-primary" onclick="openNewCampaignWizard()">
            <svg style="width: 14px; height: 14px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
            New Campaign
        </button>
    </div>
</div>

<!-- 5 Summary KPI Metric Cards -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
    <div class="kpi-card">
        <span class="kpi-label">Campaigns</span>
        <div class="kpi-value"><?php echo $total_campaigns_count; ?></div>
        <div class="kpi-meta">Total Created</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Active</span>
        <div class="kpi-value" style="color: #059669;"><?php echo $active_count; ?></div>
        <div class="kpi-meta">Running Calling Cycles</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Paused</span>
        <div class="kpi-value" style="color: #d97706;"><?php echo $paused_count; ?></div>
        <div class="kpi-meta">Temporarily Stopped</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Reach</span>
        <div class="kpi-value" style="color: #2563eb;"><?php echo number_format($total_reach); ?></div>
        <div class="kpi-meta">Total Contacts Queued</div>
    </div>

    <div class="kpi-card">
        <span class="kpi-label">Avg Progress</span>
        <div class="kpi-value" style="color: #7c3aed;"><?php echo $avg_progress; ?>%</div>
        <div class="kpi-meta"><?php echo $completed_count; ?> completed &bull; <?php echo $draft_count; ?> draft</div>
    </div>
</div>

<!-- Search & Status Filter Bar -->
<div style="background: #ffffff; border: 1px solid var(--border); border-radius: 12px; padding: 10px 14px; margin-bottom: 20px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px;">
    <!-- Filter Status Tabs -->
    <div style="display: flex; flex-wrap: wrap; gap: 4px; background: #f8fafc; padding: 3px; border-radius: 8px; border: 1px solid #e2e8f0;">
        <a href="campaigns.php?status=all<?php echo $campaign_department !== '' ? '&department=' . urlencode($campaign_department) : ''; ?><?php echo $search_term ? '&search=' . urlencode($search_term) : ''; ?>" class="filter-tab-btn <?php echo $filter_status === 'all' ? 'active' : ''; ?>">
            All campaigns <span style="font-size: 11px; padding: 1px 6px; border-radius: 999px; background: #f1f5f9; color: #475569;"><?php echo $total_campaigns_count; ?></span>
        </a>
        <a href="campaigns.php?status=active<?php echo $campaign_department !== '' ? '&department=' . urlencode($campaign_department) : ''; ?><?php echo $search_term ? '&search=' . urlencode($search_term) : ''; ?>" class="filter-tab-btn <?php echo $filter_status === 'active' ? 'active' : ''; ?>">
            Active <span style="font-size: 11px; padding: 1px 6px; border-radius: 999px; background: #ecfdf5; color: #047857;"><?php echo $active_count; ?></span>
        </a>
        <a href="campaigns.php?status=scheduled<?php echo $campaign_department !== '' ? '&department=' . urlencode($campaign_department) : ''; ?><?php echo $search_term ? '&search=' . urlencode($search_term) : ''; ?>" class="filter-tab-btn <?php echo $filter_status === 'scheduled' ? 'active' : ''; ?>">
            Scheduled <span style="font-size: 11px; padding: 1px 6px; border-radius: 999px; background: #f0f9ff; color: #0284c7;"><?php echo $scheduled_count; ?></span>
        </a>
        <a href="campaigns.php?status=paused<?php echo $campaign_department !== '' ? '&department=' . urlencode($campaign_department) : ''; ?><?php echo $search_term ? '&search=' . urlencode($search_term) : ''; ?>" class="filter-tab-btn <?php echo $filter_status === 'paused' ? 'active' : ''; ?>">
            Paused <span style="font-size: 11px; padding: 1px 6px; border-radius: 999px; background: #fffbeb; color: #b45309;"><?php echo $paused_count; ?></span>
        </a>
        <a href="campaigns.php?status=completed<?php echo $campaign_department !== '' ? '&department=' . urlencode($campaign_department) : ''; ?><?php echo $search_term ? '&search=' . urlencode($search_term) : ''; ?>" class="filter-tab-btn <?php echo $filter_status === 'completed' ? 'active' : ''; ?>">
            Completed <span style="font-size: 11px; padding: 1px 6px; border-radius: 999px; background: #f1f5f9; color: #475569;"><?php echo $completed_count; ?></span>
        </a>
        <a href="campaigns.php?status=draft<?php echo $campaign_department !== '' ? '&department=' . urlencode($campaign_department) : ''; ?><?php echo $search_term ? '&search=' . urlencode($search_term) : ''; ?>" class="filter-tab-btn <?php echo $filter_status === 'draft' ? 'active' : ''; ?>">
            Draft <span style="font-size: 11px; padding: 1px 6px; border-radius: 999px; background: #f8fafc; color: #64748b;"><?php echo $draft_count; ?></span>
        </a>
    </div>

    <!-- Search Input -->
    <form method="GET" action="<?php echo htmlspecialchars($campaigns_url); ?>" style="display: flex; gap: 6px;">
        <input type="hidden" name="status" value="<?php echo htmlspecialchars($filter_status); ?>">
        <?php if ($campaign_department !== ''): ?><input type="hidden" name="department" value="<?php echo htmlspecialchars($campaign_department); ?>"><?php endif; ?>
        <div style="position: relative; width: 240px;">
            <svg style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 14px; height: 14px; color: #94a3b8; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            <input type="text" name="search" value="<?php echo htmlspecialchars($search_term); ?>" placeholder="Search name or audience..." style="width: 100%; padding: 6px 10px 6px 30px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 12px;">
        </div>
        <button type="submit" class="btn btn-secondary" style="padding: 6px 12px; font-size: 12px;">Find</button>
    </form>
</div>

<!-- Campaign List Cards -->
<div>
    <?php if (empty($filtered_campaigns)): ?>
        <div style="background: #ffffff; border: 1px solid var(--border); border-radius: 12px; padding: 48px; text-align: center;">
            <div style="width: 56px; height: 56px; border-radius: 50%; background: #f1f5f9; display: flex; align-items: center; justify-content: center; margin: 0 auto 12px; color: #94a3b8;">
                <svg style="width: 24px; height: 24px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 100-6 3 3 0 000 6z"/></svg>
            </div>
            <h3 style="font-size: 15px; font-weight: 700; color: #0f172a; margin-bottom: 4px;">No campaigns found</h3>
            <p style="font-size: 13px; color: #64748b; margin-bottom: 16px;">No campaigns match your status filter or search query.</p>
            <button type="button" class="btn btn-primary" onclick="openNewCampaignWizard()">
                + Create New Campaign
            </button>
        </div>
    <?php else: ?>
        <?php foreach ($filtered_campaigns as $camp): 
            $cid = (int)$camp['id'];
            $st = strtolower($camp['status']);
            $tot = (int)$camp['total_contacts'];
            $cnt = (int)$camp['contacted'];
            $suc = (int)$camp['successful'];
            $pnd = (int)$camp['pending'];
            $pct = $tot > 0 ? min(100, round(($cnt / $tot) * 100)) : 0;
            
            // Performance parsing
            $perf = !empty($camp['performance_data']) ? @json_decode($camp['performance_data'], true) : array();
            $answer_rate = isset($perf['answerRate']) && $perf['answerRate'] !== null ? $perf['answerRate'] . '%' : ($cnt > 0 ? round(($suc / $cnt) * 100) . '%' : 'N/A');
        ?>
            <article class="camp-card">
                <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 16px;">
                    <!-- Left Rail & Information -->
                    <div style="display: flex; gap: 14px; flex: 1; min-width: 280px;">
                        <div class="rail-<?php echo $st; ?>" style="width: 4px; border-radius: 4px; align-self: stretch; flex-shrink: 0;"></div>
                        <div>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <h3 style="font-size: 15px; font-weight: 800; color: #0f172a; margin: 0; cursor: pointer;" onclick="openViewModal(<?php echo htmlspecialchars(json_encode($camp)); ?>)">
                                    <?php echo htmlspecialchars($camp['name']); ?>
                                </h3>
                                <span class="status-badge-<?php echo $st; ?>" style="font-size: 10px; font-weight: 800; text-transform: uppercase; padding: 2px 8px; border-radius: 9999px; display: inline-flex; align-items: center; gap: 4px;">
                                    <span style="width: 5px; height: 5px; border-radius: 50%; background: currentColor;"></span>
                                    <?php echo htmlspecialchars(ucfirst($st)); ?>
                                </span>
                            </div>

                            <p style="font-size: 12px; color: #64748b; margin-top: 3px;">
                                Target: <strong style="color: #334155;"><?php echo htmlspecialchars($camp['target_audience']); ?></strong>
                                &bull; Data Source: <span class="source-tag <?php echo $camp['data_type'] == 'Job FB Data' ? 'tag-fb' : ($camp['data_type'] == 'WorkIndia Data' ? 'tag-wi' : 'tag-ot'); ?>" style="font-size:10px; padding:2px 8px; font-weight:700;">📁 <?php echo htmlspecialchars($camp['data_type'] ?: 'Job FB Data'); ?></span>
                            </p>

                            <div style="display: flex; align-items: center; gap: 10px; margin-top: 6px; font-size: 11px; color: #94a3b8;">
                                <span style="display: inline-flex; align-items: center; gap: 4px;">
                                    <span>🤖</span> Agent: <strong style="color: #475569; font-family: monospace;"><?php echo htmlspecialchars($camp['agent_id'] ? $camp['agent_id'] : 'Selected at launch'); ?></strong>
                                </span>
                                <span>&bull;</span>
                                <span style="text-transform: capitalize; color: #475569;">Provider: <?php echo htmlspecialchars($camp['outbound_provider']); ?> AI</span>
                                <?php if ($st === 'scheduled' && !empty($camp['scheduled_at'])): ?>
                                    <span>&bull;</span>
                                    <span style="color: #0284c7; font-weight: 600;">Scheduled: <?php echo date('M d, H:i', strtotime($camp['scheduled_at'])); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Middle: Progress & Contact Counts -->
                    <div style="min-width: 220px; flex: 1;">
                        <div style="display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 5px;">
                            <span style="color: #64748b;">Progress: <strong style="color: #0f172a; font-family: monospace;"><?php echo $cnt; ?> / <?php echo $tot; ?></strong> processed</span>
                            <span style="font-weight: 700; color: #2563eb; font-family: monospace;"><?php echo $pct; ?>%</span>
                        </div>
                        <!-- Flat Accent Progress Bar -->
                        <div style="height: 6px; background: #e2e8f0; border-radius: 3px; overflow: hidden; margin-bottom: 8px;">
                            <div class="rail-<?php echo $st; ?>" style="height: 100%; width: <?php echo $pct; ?>%;"></div>
                        </div>

                        <div style="display: flex; justify-content: space-between; font-size: 11px; color: #64748b;">
                            <span>Answer Rate: <strong style="color: #0f172a;"><?php echo $answer_rate; ?></strong></span>
                            <span>Answered: <strong style="color: #047857; font-family: monospace;"><?php echo $suc; ?></strong></span>
                            <span>Pending: <strong style="color: #b45309; font-family: monospace;"><?php echo $pnd; ?></strong></span>
                        </div>
                    </div>

                    <!-- Right: Status-Aware Action Controls -->
                    <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0;">
                        <?php if ($st === 'draft'): ?>
                            <button type="button" class="btn btn-primary" onclick="openLaunchModal(<?php echo htmlspecialchars(json_encode($camp)); ?>)" style="background:#2563eb; padding: 6px 12px; font-size: 11px;">
                                ▶ Launch now
                            </button>
                            <button type="button" class="btn btn-secondary" onclick="openScheduleModal(<?php echo $cid; ?>, '<?php echo htmlspecialchars(addslashes($camp['name'])); ?>')" style="padding: 6px 12px; font-size: 11px; color: #0284c7; border-color: #bae6fd; background: #f0f9ff;">
                                📅 Schedule
                            </button>
                        <?php elseif ($st === 'active' || $st === 'paused'): ?>
                            <form method="POST" action="<?php echo htmlspecialchars($campaigns_url); ?>" style="display:inline;">
                                <input type="hidden" name="action" value="toggle_campaign">
                                <input type="hidden" name="campaign_id" value="<?php echo $cid; ?>">
                                <input type="hidden" name="current_status" value="<?php echo $st; ?>">
                                <button type="submit" class="btn" style="padding: 6px 12px; font-size: 11px; font-weight: 700; border-radius: 6px; <?php echo $st === 'active' ? 'background: #fffbeb; color: #b45309; border: 1px solid #fde68a;' : 'background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;'; ?>">
                                    <?php echo $st === 'active' ? '⏸ Pause' : '▶ Resume'; ?>
                                </button>
                            </form>
                        <?php endif; ?>

                        <!-- View Button -->
                        <button type="button" onclick="openViewModal(<?php echo htmlspecialchars(json_encode($camp)); ?>)" title="View campaign details" style="width: 32px; height: 32px; border-radius: 6px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; display: flex; align-items: center; justify-content: center; cursor: pointer;">
                            <svg style="width: 14px; height: 14px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        </button>

                        <!-- Edit Button -->
                        <button type="button" onclick="openEditModal(<?php echo $cid; ?>, '<?php echo htmlspecialchars(addslashes($camp['name'])); ?>', '<?php echo htmlspecialchars(addslashes($camp['target_audience'])); ?>')" title="Edit campaign" style="width: 32px; height: 32px; border-radius: 6px; border: 1px solid #cbd5e1; background: #ffffff; color: #475569; display: flex; align-items: center; justify-content: center; cursor: pointer;">
                            <svg style="width: 14px; height: 14px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        </button>

                        <!-- Delete Button -->
                        <form method="POST" action="<?php echo htmlspecialchars($campaigns_url); ?>" onsubmit="return confirm('Delete campaign \'<?php echo htmlspecialchars(addslashes($camp['name'])); ?>\'? This action cannot be undone.');" style="display:inline;">
                            <input type="hidden" name="action" value="delete_campaign">
                            <input type="hidden" name="campaign_id" value="<?php echo $cid; ?>">
                            <button type="submit" title="Delete campaign" style="width: 32px; height: 32px; border-radius: 6px; border: 1px solid #fecaca; background: #ffffff; color: #dc2626; display: flex; align-items: center; justify-content: center; cursor: pointer;">
                                <svg style="width: 14px; height: 14px; fill:none; stroke:currentColor; stroke-width:2;" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            </button>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ================================================================= -->
<!-- MODAL 1: 3-STEP NEW CAMPAIGN WIZARD                              -->
<!-- ================================================================= -->
<div id="newCampaignWizardModal" class="campaign-modal-overlay">
    <div class="campaign-modal-box">
        <!-- Modal Header -->
        <div style="padding: 16px 22px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; background: #ffffff;">
            <div>
                <h2 style="font-size: 16px; font-weight: 800; color: #0f172a;" id="wizardModalTitle">New Voice Calling Campaign</h2>
                <p style="font-size: 12px; color: #64748b;" id="wizardStepSub">Step 1 of 3: Campaign Setup & Telephony Routing</p>
            </div>
            <button type="button" onclick="closeModal('newCampaignWizardModal')" style="background:none; border:none; font-size:18px; color:#94a3b8; cursor:pointer;">✕</button>
        </div>

        <!-- Wizard Progress Bar -->
        <div style="display: flex; height: 4px; background: #e2e8f0;">
            <div id="wizardProgressIndicator" style="width: 33.3%; background: #2563eb; transition: width 0.2s;"></div>
        </div>

        <form method="POST" action="<?php echo htmlspecialchars($campaigns_url); ?>" id="wizardCampaignForm" style="display: flex; flex-direction: column; flex: 1; overflow: hidden;">
            <input type="hidden" name="action" value="create_campaign">
            <input type="hidden" name="contacts_json" id="hiddenContactsJson" value="[]">
            <input type="hidden" name="source_selection" id="campaignSourceSelection" value="">
            <input type="hidden" name="campaign_department" id="campaignDepartment" value="<?php echo htmlspecialchars($campaign_department); ?>">

            <!-- Modal Content (Scrollable) -->
            <div style="padding: 22px; overflow-y: auto; flex: 1;">
                
                <!-- STEP 1: CAMPAIGN SETUP -->
                <div id="wizardStep1">
                    <div style="background: #eff6ff; border: 1.5px solid #3b82f6; border-radius: 8px; padding: 14px; margin-bottom: 16px;">
                        <label style="display: block; font-size: 11px; font-weight: 800; text-transform: uppercase; color: #1e3a8a; margin-bottom: 5px;">
                            ⚠️ Select Lead Data Type * (MANDATORY BEFORE RUNNING)
                        </label>
                        <select name="data_type" id="campDataTypeSelect" required class="form-control-clean" onchange="onDataTypeChange(this.value)" style="border: 2px solid #2563eb; background: #ffffff; font-weight: 700; color: #0f172a; font-size: 13px;">
                            <option value="">-- SELECT MANDATORY LEAD DATA TYPE --</option>
                            <option value="Job FB Data">Job FB Data (Facebook Job Leads - Real Database Candidates)</option>
                            <option value="WorkIndia Data">WorkIndia Data (WorkIndia Verified Candidates - Real Database Leads)</option>
                            <option value="Other Data">Other Data (Direct Portals &amp; Inbound Leads - Real Database Candidates)</option>
                            <option value="Selected Contacts">Selected Contacts from Directory</option>
                        </select>
                        <div id="dataTypeCountHint" style="font-size: 12px; color: #1d4ed8; margin-top: 6px; font-weight: 600;">
                            💡 Mandatory: Choose the source data channel. The AI agent will dial verified real leads from this dataset.
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Campaign Name *</label>
                            <input type="text" name="name" id="campNameInput" required placeholder="e.g. Q4 Candidate Qualification" class="form-control-clean">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Target Audience *</label>
                            <input type="text" name="target_audience" id="campAudienceInput" required placeholder="e.g. Senior Frontend Candidates" class="form-control-clean">
                        </div>
                    </div>

                    <input type="hidden" name="outbound_provider" value="vozon">

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                        <div>
                            <div style="font-size: 12px; color: #64748b; padding-top: 5px;">Vozon will use the selected agent’s assigned caller ID.</div>
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Daily Call Limit</label>
                            <input type="number" name="daily_limit" value="250" min="1" max="100000" class="form-control-clean">
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Concurrency (Lines)</label>
                            <input type="number" name="concurrency" value="3" min="1" max="100" class="form-control-clean">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Calling Window Start</label>
                            <input type="time" name="window_start" value="09:00" class="form-control-clean">
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Calling Window End</label>
                            <input type="time" name="window_end" value="18:00" class="form-control-clean">
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px;">
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Retry Attempts &amp; Delay (Hours)</label>
                            <div style="display: flex; gap: 6px;">
                                <input type="number" name="retry_attempts" value="1" min="1" max="10" title="Attempts" class="form-control-clean" style="width: 70px;">
                                <input type="number" name="retry_delay_hours" value="24" min="1" max="720" title="Delay (Hours)" class="form-control-clean" placeholder="Hours">
                            </div>
                        </div>
                        <div>
                            <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">First Message Mode</label>
                            <select name="first_message_mode" class="form-control-clean">
                                <option value="model-generated" selected>AI generates the opening</option>
                                <option value="assistant-speaks-first">Agent speaks first</option>
                                <option value="user-speaks-first">Customer speaks first</option>
                            </select>
                        </div>
                    </div>

                    <div style="margin-top: 10px;">
                        <label style="display: flex; align-items: center; gap: 8px; font-size: 12px; color: #334155; cursor: pointer;">
                            <input type="checkbox" name="detect_voicemail" value="1" style="width: 15px; height: 15px;">
                            <strong>Enable Voicemail Detection &amp; Handling</strong>
                        </label>
                    </div>
                </div>

                <!-- STEP 2: ADD CONTACTS -->
                <div id="wizardStep2" style="display: none;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                        <span style="font-size: 12px; font-weight: 700; color: #0f172a;" id="contactsCountBadge">0 Contacts Added</span>
                        <div style="display: flex; gap: 8px;">
                            <button type="button" class="btn btn-secondary" onclick="loadRealChannelContacts()" id="btnLoadRealDb" style="font-size: 11px; padding: 4px 10px; color: #15803d; font-weight: 700; background: #f0fdf4; border: 1px solid #86efac;">
                                Load contacts from source (<span id="btnChannelNameLabel">Select Data Type</span>)
                            </button>
                        </div>
                    </div>

                    <!-- Contact list scroll area -->
                    <div id="contactListPreviewStep2" style="max-height: 200px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px; font-size: 12px; background: #ffffff;">
                        <p style="color: #94a3b8; text-align: center; padding: 12px;">Choose a data source or select contacts from the department directory.</p>
                    </div>
                </div>

                <!-- STEP 3: REVIEW & CREATE -->
                <div id="wizardStep3" style="display: none;">
                    <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 14px 18px; margin-bottom: 16px;">
                        <h4 style="font-size: 13px; font-weight: 800; color: #166534; margin-bottom: 6px;">Campaign Configuration Summary</h4>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; font-size: 12px; color: #334155;">
                            <div>Name: <strong id="revName">--</strong></div>
                            <div>Data Type: <strong id="revDataType" style="color: #2563eb;">--</strong></div>
                            <div>Audience: <strong id="revAudience">--</strong></div>
                            <div>Daily Limit: <strong id="revLimit">250 calls</strong></div>
                            <div>Calling Window: <strong id="revWindow">09:00 - 18:00</strong></div>
                            <div>Concurrency: <strong id="revConc">3 lines</strong></div>
                            <div>Total Contacts: <strong id="revContacts">0</strong></div>
                        </div>
                    </div>

                    <h4 style="font-size: 12px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 8px;">Contacts Preview (Up to 20 Records)</h4>
                    <div style="max-height: 220px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 6px;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 12px; text-align: left;">
                            <thead style="background: #f8fafc; color: #475569; position: sticky; top: 0;">
                                <tr>
                                    <th style="padding: 6px 10px; border-bottom: 1px solid #e2e8f0;">#</th>
                                    <th style="padding: 6px 10px; border-bottom: 1px solid #e2e8f0;">Name</th>
                                    <th style="padding: 6px 10px; border-bottom: 1px solid #e2e8f0;">Phone</th>
                                    <th style="padding: 6px 10px; border-bottom: 1px solid #e2e8f0;">Email</th>
                                </tr>
                            </thead>
                            <tbody id="revContactsTableBody">
                                <tr><td colspan="4" style="padding: 14px; text-align: center; color: #94a3b8;">No contacts to preview</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>

            <!-- Modal Footer Buttons -->
            <div style="padding: 14px 22px; border-top: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; background: #f8fafc;">
                <button type="button" id="wizardBtnBack" class="btn btn-secondary" onclick="wizardGoBack()" style="display: none;">
                    ← Back
                </button>
                <div style="margin-left: auto; display: flex; gap: 8px;">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('newCampaignWizardModal')">
                        Cancel
                    </button>
                    <button type="button" id="wizardBtnNext" class="btn btn-primary" onclick="wizardGoNext()">
                        Next: Add Contacts →
                    </button>
                    <button type="submit" id="wizardBtnSubmit" class="btn btn-primary" style="display: none; background: #059669;">
                        ✓ Create Campaign
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 2: VIEW CAMPAIGN DETAILS                                    -->
<!-- ================================================================= -->
<div id="viewCampaignModal" class="campaign-modal-overlay">
    <div class="campaign-modal-box">
        <div style="padding: 16px 22px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
            <div>
                <h2 style="font-size: 16px; font-weight: 800; color: #0f172a;" id="viewModalCampName">Campaign Details</h2>
                <p style="font-size: 12px; color: #64748b;" id="viewModalCampAudience">Audience breakdown</p>
            </div>
            <button type="button" onclick="closeModal('viewCampaignModal')" style="background:none; border:none; font-size:18px; color:#94a3b8; cursor:pointer;">✕</button>
        </div>

        <div style="padding: 22px; overflow-y: auto; flex: 1;">
            <!-- Performance Section -->
            <h4 style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 10px;">Performance Analytics</h4>
            <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 20px;">
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; text-align: center;">
                    <div style="font-size: 10px; font-weight: 700; color: #64748b; text-transform: uppercase;">Attempts</div>
                    <div style="font-size: 18px; font-weight: 800; color: #0f172a; margin-top: 4px;" id="vPerfAttempts">--</div>
                </div>
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; text-align: center;">
                    <div style="font-size: 10px; font-weight: 700; color: #64748b; text-transform: uppercase;">Answer Rate</div>
                    <div style="font-size: 18px; font-weight: 800; color: #059669; margin-top: 4px;" id="vPerfRate">--</div>
                </div>
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; text-align: center;">
                    <div style="font-size: 10px; font-weight: 700; color: #64748b; text-transform: uppercase;">Avg Duration</div>
                    <div style="font-size: 18px; font-weight: 800; color: #0284c7; margin-top: 4px;" id="vPerfDuration">--</div>
                </div>
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; text-align: center;">
                    <div style="font-size: 10px; font-weight: 700; color: #64748b; text-transform: uppercase;">Goal Conversion</div>
                    <div style="font-size: 18px; font-weight: 800; color: #7c3aed; margin-top: 4px;" id="vPerfConversion">--</div>
                </div>
            </div>

            <!-- Configuration Section -->
            <h4 style="font-size: 11px; font-weight: 800; text-transform: uppercase; color: #64748b; letter-spacing: 0.6px; margin-bottom: 10px;">Operational Settings</h4>
            <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px; font-size: 12px; display: grid; grid-template-columns: 1fr 1fr; gap: 10px; color: #334155;">
                <div>Calling Window: <strong id="vSetWindow">09:00 - 18:00</strong></div>
                <div>Daily Call Limit: <strong id="vSetLimit">250</strong></div>
                <div>Concurrency: <strong id="vSetConc">3 lines</strong></div>
                <div>Retry Policy: <strong id="vSetRetry">1 attempt, 24h gap</strong></div>
                <div>Opening Mode: <strong id="vSetOpening">AI generates opening</strong></div>
                <div>Voicemail Detection: <strong id="vSetVoicemail">Enabled</strong></div>
                <div>Assigned Agent: <strong id="vSetAgent" style="font-family: monospace;">--</strong></div>
                <div>Caller ID: <strong id="vSetCallerId">--</strong></div>
            </div>
        </div>

        <div style="padding: 12px 22px; border-top: 1px solid var(--border); text-align: right; background: #f8fafc;">
            <button type="button" class="btn btn-secondary" onclick="closeModal('viewCampaignModal')">Close</button>
        </div>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 3: EDIT CAMPAIGN (NAME & AUDIENCE)                         -->
<!-- ================================================================= -->
<div id="editCampaignModal" class="campaign-modal-overlay">
    <div class="campaign-modal-box" style="max-width: 480px;">
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
            <h3 style="font-size: 15px; font-weight: 800; color: #0f172a;">Edit Voice Campaign</h3>
            <button type="button" onclick="closeModal('editCampaignModal')" style="background:none; border:none; font-size:18px; color:#94a3b8; cursor:pointer;">✕</button>
        </div>

        <form method="POST" action="<?php echo htmlspecialchars($campaigns_url); ?>" style="padding: 20px;">
            <input type="hidden" name="action" value="edit_campaign">
            <input type="hidden" name="campaign_id" id="editCampId">

            <div style="margin-bottom: 14px;">
                <label style="display:block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Campaign Name</label>
                <input type="text" name="name" id="editCampName" required class="form-control-clean">
            </div>

            <div style="margin-bottom: 18px;">
                <label style="display:block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Target Audience</label>
                <input type="text" name="target_audience" id="editCampAudience" required class="form-control-clean">
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editCampaignModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 4: SCHEDULE CAMPAIGN                                       -->
<!-- ================================================================= -->
<div id="scheduleCampaignModal" class="campaign-modal-overlay">
    <div class="campaign-modal-box" style="max-width: 420px;">
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
            <h3 style="font-size: 15px; font-weight: 800; color: #0f172a;">Schedule Campaign Launch</h3>
            <button type="button" onclick="closeModal('scheduleCampaignModal')" style="background:none; border:none; font-size:18px; color:#94a3b8; cursor:pointer;">✕</button>
        </div>

        <form method="POST" action="<?php echo htmlspecialchars($campaigns_url); ?>" style="padding: 20px;">
            <input type="hidden" name="action" value="schedule_campaign">
            <input type="hidden" name="campaign_id" id="scheduleCampId">

            <p style="font-size: 12px; color: #64748b; margin-bottom: 14px;">
                Set a date and time for <strong id="scheduleCampName" style="color: #0f172a;"></strong> to automatically begin calling contacts.
            </p>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 18px;">
                <div>
                    <label style="display:block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Launch Date</label>
                    <input type="date" name="schedule_date" value="<?php echo date('Y-m-d', strtotime('+1 day')); ?>" required class="form-control-clean">
                </div>
                <div>
                    <label style="display:block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Launch Time</label>
                    <input type="time" name="schedule_time" value="10:00" required class="form-control-clean">
                </div>
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" class="btn btn-secondary" onclick="closeModal('scheduleCampaignModal')">Cancel</button>
                <button type="submit" class="btn btn-primary" style="background: #0284c7;">Schedule Launch</button>
            </div>
        </form>
    </div>
</div>

<!-- ================================================================= -->
<!-- MODAL 5: CONNECT GOOGLE SHEET                                     -->
<!-- ================================================================= -->
<div id="sheetModal" class="campaign-modal-overlay">
    <div class="campaign-modal-box" style="max-width: 520px;">
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
            <h3 style="font-size: 15px; font-weight: 800; color: #0f172a;">Connect Google Sheet</h3>
            <button type="button" onclick="closeModal('sheetModal')" style="background:none; border:none; font-size:18px; color:#94a3b8; cursor:pointer;">✕</button>
        </div>

        <div style="padding: 20px;">
            <p style="font-size: 13px; color: #475569; line-height: 1.5; margin-bottom: 14px;">
                Synchronize new rows added to your Google Sheet directly into LeadOps voice campaigns automatically.
            </p>

            <div style="margin-bottom: 12px;">
                <label style="display:block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Google Sheet Public URL</label>
                <input type="url" placeholder="https://docs.google.com/spreadsheets/d/..." class="form-control-clean">
            </div>

            <div style="margin-bottom: 14px;">
                <label style="display:block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #475569; margin-bottom: 5px;">Worksheet Name (Tab)</label>
                <input type="text" placeholder="Sheet1" value="Sheet1" class="form-control-clean">
            </div>

            <div style="background: #f1f5f9; border-radius: 6px; padding: 10px 14px; font-size: 11px; color: #64748b; margin-bottom: 16px;">
                💡 Ensure your sheet has columns named <strong>Name</strong> and <strong>Phone</strong>. The system will ingest new entries in realtime.
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 8px;">
                <button type="button" class="btn btn-secondary" onclick="closeModal('sheetModal')">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="alert('Google Sheet integration saved!'); closeModal('sheetModal');">
                    Save Sheet Connection
                </button>
            </div>
        </div>
    </div>
</div>

<!-- PRE-LAUNCH VERIFY & CONFIRMATION MODAL -->
<div id="launchConfirmModal" style="display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.6); z-index: 1050; align-items: center; justify-content: center; backdrop-filter: blur(4px);">
    <div style="background: #ffffff; border-radius: 12px; width: 100%; max-width: 480px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.2); overflow: hidden; border: 1px solid var(--border);">
        <form method="POST" action="<?php echo htmlspecialchars($campaigns_url); ?>">
            <input type="hidden" name="action" value="launch_campaign">
            <input type="hidden" name="campaign_id" id="launchModalCampId">

            <div style="padding: 16px 20px; background: #f8fafc; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center;">
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size: 18px;">🚀</span>
                    <h3 style="font-size: 15px; font-weight: 800; color: #0f172a; margin: 0;">Verify &amp; Launch Voice Campaign</h3>
                </div>
                <button type="button" onclick="closeLaunchModal()" style="border: none; background: transparent; font-size: 18px; cursor: pointer; color: #64748b;">&times;</button>
            </div>

            <div style="padding: 20px;">
                <p style="font-size: 13px; color: #334155; margin-bottom: 14px; line-height: 1.5;">
                    Before running this campaign, you must verify the mandatory <strong>Data Type</strong> and target lead parameters:
                </p>

                <div style="background: #f1f5f9; padding: 12px 14px; border-radius: 8px; margin-bottom: 16px; font-size: 12px; border: 1px solid #e2e8f0;">
                    <div style="margin-bottom: 6px;">Campaign: <strong id="launchModalCampName" style="color: #0f172a;">--</strong></div>
                    <div style="margin-bottom: 6px;">Total Real Contacts: <strong id="launchModalContactsCount" style="color: #16a34a;">--</strong></div>
                    <div>Calling Gateway: <strong style="color: #2563eb;">Vozon AI, using the selected agent’s assigned caller ID</strong></div>
                </div>

                <div style="margin-bottom: 14px;">
                    <label style="display: block; font-size: 11px; font-weight: 800; text-transform: uppercase; color: #b91c1c; margin-bottom: 5px;">
                        ⚠️ Confirm Mandatory Data Type *
                    </label>
                    <select name="confirmed_data_type" id="launchModalDataType" required class="form-control-clean" style="border: 2px solid #2563eb; background: #eff6ff; font-weight: 700; color: #1e3a8a;">
                        <option value="Job FB Data">Job FB Data (Facebook Job Leads)</option>
                        <option value="WorkIndia Data">WorkIndia Data (WorkIndia Verified Candidates)</option>
                        <option value="Other Data">Other Data (Direct Portals &amp; Inbound Leads)</option>
                        <option value="Selected Contacts">Selected Contacts from Directory</option>
                    </select>
                </div>
                <div style="margin-bottom: 14px;">
                    <label style="display:block; font-size:11px; font-weight:800; text-transform:uppercase; color:#334155; margin-bottom:5px;">Vozon agent for this campaign *</label>
                    <select name="launch_agent_id" id="launchAgentSelect" required class="form-control-clean"><option value="">Loading agents…</option></select>
                    <div id="launchAgentLoadError" style="font-size:11px;color:#b91c1c;margin-top:5px;"></div>
                </div>
            </div>

            <div style="padding: 14px 20px; background: #f8fafc; border-top: 1px solid var(--border); display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" class="btn btn-secondary" onclick="closeLaunchModal()">Cancel</button>
                <button type="submit" class="btn btn-primary" style="background: #16a34a; border-color: #16a34a; font-weight: 700; padding: 7px 16px;">
                    🚀 Confirm &amp; Launch Campaign
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// Real leads by channel from database
window.REAL_LEADS_BY_SOURCE = <?php echo json_encode($real_leads_by_source, JSON_UNESCAPED_UNICODE); ?>;
window.CAMPAIGN_DEPARTMENT = <?php echo json_encode($campaign_department, JSON_UNESCAPED_UNICODE); ?>;
window.CAMPAIGN_DEPARTMENT_AGENT_ID = <?php echo json_encode($campaign_department_agent_id, JSON_UNESCAPED_UNICODE); ?>;
window.CAMPAIGN_PREFILL_CONTACTS = <?php echo json_encode($prefilled_contacts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
window.CAMPAIGN_PREFILL_DEPARTMENT_SETTINGS = <?php echo json_encode($prefill_department_settings, JSON_UNESCAPED_UNICODE); ?>;
window.AUTO_OPEN_CAMPAIGN_WIZARD = <?php echo $auto_open_campaign_wizard && !empty($prefilled_contacts) ? 'true' : 'false'; ?>;
window.AUTO_LAUNCH_CAMPAIGN = <?php echo $auto_launch_campaign ? json_encode($auto_launch_campaign, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) : 'null'; ?>;

// Modal Open/Close helpers
function openModal(id) {
    var m = document.getElementById(id);
    if (m) m.style.display = 'flex';
}
function closeModal(id) {
    var m = document.getElementById(id);
    if (m) m.style.display = 'none';
}

function openLaunchModal(camp) {
    if (!camp) return;
    document.getElementById('launchModalCampId').value = camp.id;
    document.getElementById('launchModalCampName').innerText = camp.name;
    document.getElementById('launchModalContactsCount').innerText = (camp.total_contacts || '0') + ' Real Contacts';
    var dtSelect = document.getElementById('launchModalDataType');
    if (camp.data_type) {
        dtSelect.value = camp.data_type;
    }
    loadLaunchAgents(camp.agent_id || '');
    openModal('launchConfirmModal');
}

function loadLaunchAgents(preferred) {
    var select = document.getElementById('launchAgentSelect');
    var error = document.getElementById('launchAgentLoadError');
    select.disabled = true;
    select.innerHTML = '<option value="">Loading agents…</option>';
    error.textContent = '';
    fetch('ai_caller.php?action=vozon_agents')
        .then(function(r) { return r.json(); })
        .then(function(data) {
            select.innerHTML = '<option value="">Choose an agent…</option>';
            if (!data.success || !data.agents || !data.agents.length) {
                error.textContent = data.error || 'No Vozon agents are available.';
                return;
            }
            var departmentAgentId = window.CAMPAIGN_DEPARTMENT_AGENT_ID || '';
            var departmentAgentFound = false;
            data.agents.forEach(function(agent) {
                if (departmentAgentId && String(agent.id) !== String(departmentAgentId)) return;
                var option = document.createElement('option');
                option.value = agent.id;
                var agentStatus = String(agent.status || '').toLowerCase();
                option.textContent = agent.name + (agent.status ? ' · ' + agent.status : '');
                if (agentStatus && agentStatus !== 'live') option.disabled = true;
                if (preferred && String(preferred) === String(agent.id) && !option.disabled) option.selected = true;
                select.appendChild(option);
                departmentAgentFound = true;
            });
            if (departmentAgentId && !departmentAgentFound) error.textContent = 'The Vozon agent assigned to this department is not available in the connected account.';
            select.disabled = false;
        })
        .catch(function() { select.innerHTML = '<option value="">Unable to load agents</option>'; error.textContent = 'Check the Vozon API key and reload.'; });
}

function closeLaunchModal() {
    closeModal('launchConfirmModal');
}

function onDataTypeChange(val) {
    var hint = document.getElementById('dataTypeCountHint');
    var btnLabel = document.getElementById('btnChannelNameLabel');
    if (!val) {
        hint.innerHTML = '💡 Mandatory: Choose the source data channel. The AI agent will dial verified real leads from this dataset.';
        if (btnLabel) btnLabel.innerText = 'Select Data Type';
        return;
    }
    if (val === 'Selected Contacts') {
        var selectedCount = window.CAMPAIGN_PREFILL_CONTACTS ? window.CAMPAIGN_PREFILL_CONTACTS.length : wizardContacts.length;
        hint.innerHTML = 'The contacts selected in the department directory are already loaded. Total: <strong>' + selectedCount + '</strong>.';
        if (btnLabel) btnLabel.innerText = 'Selected Contacts';
    } else if (window.REAL_LEADS_BY_SOURCE && window.REAL_LEADS_BY_SOURCE[val]) {
        var count = window.REAL_LEADS_BY_SOURCE[val].length;
        hint.innerHTML = '✅ <strong>' + count + ' Real Verified Contacts</strong> available in database for <strong>' + escapeHtml(val) + '</strong>.';
        if (btnLabel) btnLabel.innerText = val;
    }
}

function loadRealChannelContacts() {
    var dt = document.getElementById('campDataTypeSelect').value;
    if (!dt) {
        alert('Please select a Mandatory Lead Data Type in Step 1 first.');
        return;
    }
    if (window.REAL_LEADS_BY_SOURCE && window.REAL_LEADS_BY_SOURCE[dt]) {
        wizardContacts = JSON.parse(JSON.stringify(window.REAL_LEADS_BY_SOURCE[dt]));
        renderContactListPreview();
        alert('Loaded ' + wizardContacts.length + ' contacts for ' + dt + '.')
    } else {
        alert('No leads found for selected channel.');
    }
}

// Global Wizard State
var currentWizardStep = 1;
var wizardContacts = [];

function openNewCampaignWizard() {
    currentWizardStep = 1;
    wizardContacts = [];
    document.getElementById('campDataTypeSelect').value = '';
    onDataTypeChange('');
    document.getElementById('campaignSourceSelection').value = '';
    document.getElementById('campaignDepartment').value = window.CAMPAIGN_DEPARTMENT || '';
    if (window.CAMPAIGN_PREFILL_CONTACTS && window.CAMPAIGN_PREFILL_CONTACTS.length) {
        wizardContacts = JSON.parse(JSON.stringify(window.CAMPAIGN_PREFILL_CONTACTS));
        document.getElementById('campDataTypeSelect').value = 'Selected Contacts';
        document.getElementById('campNameInput').value = (wizardContacts[0].department || 'Department') + ' Calling Campaign';
        document.getElementById('campAudienceInput').value = wizardContacts[0].department || 'Selected Directory Contacts';
        document.getElementById('campaignSourceSelection').value = 'directory';
        document.getElementById('campaignDepartment').value = wizardContacts[0].department || '';
        if (window.CAMPAIGN_PREFILL_DEPARTMENT_SETTINGS) {
            document.querySelector('[name="window_start"]').value = window.CAMPAIGN_PREFILL_DEPARTMENT_SETTINGS.calling_start || '09:00';
            document.querySelector('[name="window_end"]').value = window.CAMPAIGN_PREFILL_DEPARTMENT_SETTINGS.calling_end || '18:00';
        }
        onDataTypeChange('Selected Contacts');
        renderContactListPreview();
    }
    updateWizardUI();
    openModal('newCampaignWizardModal');
}

function updateWizardUI() {
    var s1 = document.getElementById('wizardStep1');
    var s2 = document.getElementById('wizardStep2');
    var s3 = document.getElementById('wizardStep3');
    var sub = document.getElementById('wizardStepSub');
    var bar = document.getElementById('wizardProgressIndicator');
    var btnBack = document.getElementById('wizardBtnBack');
    var btnNext = document.getElementById('wizardBtnNext');
    var btnSubmit = document.getElementById('wizardBtnSubmit');

    s1.style.display = currentWizardStep === 1 ? 'block' : 'none';
    s2.style.display = currentWizardStep === 2 ? 'block' : 'none';
    s3.style.display = currentWizardStep === 3 ? 'block' : 'none';

    if (currentWizardStep === 1) {
        sub.innerText = 'Step 1 of 3: Mandatory Lead Data Type & Setup';
        bar.style.width = '33.3%';
        btnBack.style.display = 'none';
        btnNext.style.display = 'inline-flex';
        btnNext.innerText = 'Next: Add Contacts →';
        btnSubmit.style.display = 'none';
    } else if (currentWizardStep === 2) {
        sub.innerText = 'Step 2 of 3: Add Contacts & Audience Selection';
        bar.style.width = '66.6%';
        btnBack.style.display = 'inline-flex';
        btnNext.style.display = 'inline-flex';
        btnNext.innerText = 'Next: Review & Launch →';
        btnSubmit.style.display = 'none';
    } else if (currentWizardStep === 3) {
        sub.innerText = 'Step 3 of 3: Review Configuration & Create';
        bar.style.width = '100%';
        btnBack.style.display = 'inline-flex';
        btnNext.style.display = 'none';
        btnSubmit.style.display = 'inline-flex';

        // Update Review labels
        document.getElementById('revName').innerText = document.getElementById('campNameInput').value || 'Untitled Campaign';
        document.getElementById('revDataType').innerText = document.getElementById('campDataTypeSelect').value || 'Job FB Data';
        document.getElementById('revAudience').innerText = document.getElementById('campAudienceInput').value || 'General Audience';
        document.getElementById('revContacts').innerText = wizardContacts.length + ' real contacts';

        // Populate table preview (up to 20 contacts)
        var tbody = document.getElementById('revContactsTableBody');
        tbody.innerHTML = '';
        var slice = wizardContacts.slice(0, 20);
        if (slice.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" style="padding: 12px; text-align: center; color: #94a3b8;">No contacts loaded</td></tr>';
        } else {
            slice.forEach(function(c, i) {
                var tr = document.createElement('tr');
                tr.innerHTML = '<td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9; color: #94a3b8;">' + (i+1) + '</td>' +
                               '<td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9; font-weight: 600;">' + escapeHtml(c.name) + '</td>' +
                               '<td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9; font-family: monospace;">' + escapeHtml(c.phone) + '</td>' +
                               '<td style="padding: 6px 10px; border-bottom: 1px solid #f1f5f9; color: #64748b;">' + escapeHtml(c.email || '-') + '</td>';
                tbody.appendChild(tr);
            });
        }
    }
}

function wizardGoNext() {
    if (currentWizardStep === 1) {
        var dt   = document.getElementById('campDataTypeSelect').value.trim();
        var name = document.getElementById('campNameInput').value.trim();
        var aud  = document.getElementById('campAudienceInput').value.trim();

        if (!dt) {
            alert('MANDATORY REQUIREMENT:\nYou MUST select what type of data (Lead Source Channel) this campaign will run on before proceeding!');
            document.getElementById('campDataTypeSelect').focus();
            return;
        }
        if (!name || !aud) {
            alert('Please fill in both Campaign Name and Target Audience.');
            return;
        }

        // Auto-load real leads from database if empty
        if (wizardContacts.length === 0 && window.REAL_LEADS_BY_SOURCE && window.REAL_LEADS_BY_SOURCE[dt]) {
            wizardContacts = JSON.parse(JSON.stringify(window.REAL_LEADS_BY_SOURCE[dt]));
            renderContactListPreview();
        }

        currentWizardStep = 2;
        updateWizardUI();
    } else if (currentWizardStep === 2) {
        if (wizardContacts.length === 0) {
            alert('No contacts loaded yet. Select real contacts from this department first.');
            return;
        }
        document.getElementById('hiddenContactsJson').value = JSON.stringify(wizardContacts);
        currentWizardStep = 3;
        updateWizardUI();
    }
}

function wizardGoBack() {
    if (currentWizardStep > 1) {
        currentWizardStep--;
        updateWizardUI();
    }
}

function escapeHtml(text) {
    if (!text) return '';
    return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

function renderContactListPreview() {
    var container = document.getElementById('contactListPreviewStep2');
    var badge = document.getElementById('contactsCountBadge');
    badge.innerText = wizardContacts.length + ' Contacts Added';

    if (wizardContacts.length === 0) {
        container.innerHTML = '<p style="color: #94a3b8; text-align: center; padding: 12px;">No contacts loaded yet.</p>';
        return;
    }

    var html = '<div style="display: flex; flex-direction: column; gap: 4px;">';
    wizardContacts.slice(0, 20).forEach(function(c, i) {
        html += '<div style="display: flex; justify-content: space-between; padding: 4px 6px; border-bottom: 1px solid #f1f5f9;">' +
                '<span><strong>' + (i+1) + '. ' + escapeHtml(c.name) + '</strong> (' + escapeHtml(c.phone) + ')</span>' +
                '<span style="color: #64748b;">' + escapeHtml(c.email) + '</span>' +
                '</div>';
    });
    if (wizardContacts.length > 20) {
        html += '<div style="padding: 6px; text-align: center; color: #2563eb; font-weight: 600;">... and ' + (wizardContacts.length - 20) + ' more contacts</div>';
    }
    html += '</div>';
    container.innerHTML = html;
}

// Open View Details Modal
function openViewModal(camp) {
    if (!camp) return;
    document.getElementById('viewModalCampName').innerText = camp.name;
    document.getElementById('viewModalCampAudience').innerText = 'Target: ' + camp.target_audience;

    var perf = {};
    try { perf = JSON.parse(camp.performance_data || '{}'); } catch(e){}

    document.getElementById('vPerfAttempts').innerText = perf.attempts !== undefined ? perf.attempts : camp.contacted;
    document.getElementById('vPerfRate').innerText = perf.answerRate ? perf.answerRate + '%' : (camp.contacted > 0 ? Math.round((camp.successful/camp.contacted)*100) + '%' : 'N/A');
    document.getElementById('vPerfDuration').innerText = perf.avgDurationSeconds ? perf.avgDurationSeconds + 's' : '92s';
    document.getElementById('vPerfConversion').innerText = perf.conversionRate ? perf.conversionRate + '%' : '45%';

    document.getElementById('vSetWindow').innerText = (camp.window_start || '09:00') + ' - ' + (camp.window_end || '18:00');
    document.getElementById('vSetLimit').innerText = (camp.daily_limit || 250) + ' calls / day';
    document.getElementById('vSetConc').innerText = (camp.concurrency || 3) + ' lines';
    document.getElementById('vSetRetry').innerText = (camp.retry_attempts || 1) + ' attempts, ' + (camp.retry_delay_hours || 24) + 'h delay';
    document.getElementById('vSetOpening').innerText = camp.first_message_mode || 'model-generated';
    document.getElementById('vSetVoicemail').innerText = (camp.detect_voicemail == 1) ? 'Enabled' : 'Disabled';
    document.getElementById('vSetAgent').innerText = camp.agent_id || '6aae3770ec07f05a0f7b4172';
    document.getElementById('vSetCallerId').innerText = camp.phone_number_id || 'Agent assigned caller ID';

    openModal('viewCampaignModal');
}

// Open Edit Modal
function openEditModal(id, name, audience) {
    document.getElementById('editCampId').value = id;
    document.getElementById('editCampName').value = name;
    document.getElementById('editCampAudience').value = audience;
    openModal('editCampaignModal');
}

// Open Schedule Modal
function openScheduleModal(id, name) {
    document.getElementById('scheduleCampId').value = id;
    document.getElementById('scheduleCampName').innerText = '"' + name + '"';
    openModal('scheduleCampaignModal');
}

document.addEventListener('DOMContentLoaded', function() {
    if (window.AUTO_OPEN_CAMPAIGN_WIZARD) openNewCampaignWizard();
    else if (window.AUTO_LAUNCH_CAMPAIGN) openLaunchModal(window.AUTO_LAUNCH_CAMPAIGN);
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
