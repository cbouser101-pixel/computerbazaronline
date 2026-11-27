<?php
/**
 * REST API & Webhook Ingestion Endpoint
 * Ingests incoming leads from Facebook Ads, WorkIndia, and custom webhooks
 * Core PHP 5.6 - 8.2 Compatible
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/automatic_calls.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (!$data) {
        $data = $_POST;
    }

    $name   = isset($data['name']) ? trim($data['name']) : '';
    $phone  = isset($data['phone']) ? trim($data['phone']) : '';
    $email  = isset($data['email']) ? trim($data['email']) : '';
    $city   = isset($data['city']) ? trim($data['city']) : '';
    $source = isset($data['source']) ? trim($data['source']) : 'Other Data';
    $department = isset($data['department']) ? trim($data['department']) : 'HR Calling';
    $department_names = array();
    if ($db_connected && $conn) {
        $department_result = $conn->query('SELECT name FROM `departments` WHERE enabled = 1');
        if ($department_result) { while ($department_row = $department_result->fetch_assoc()) $department_names[] = $department_row['name']; $department_result->free(); }
    }
    if (!in_array($department, $department_names, true)) $department = 'HR Calling';
    $initial_stages = array('HR Calling' => 'Pending Call', 'HR Interview' => 'Interview Pending', 'Parcel' => 'On the Way', 'Accounts' => 'Payment Pending', 'Sales' => 'Lead Pending', 'Field Payment' => 'Pending Payment', 'Feedback' => 'Pending Feedback', 'Complaints' => 'Open');
    $department_stage = isset($initial_stages[$department]) ? $initial_stages[$department] : 'Pending Call';

    // Normalize source
    $valid_sources = array('Job FB Data', 'Work India Data', 'Other Data');
    if (!in_array($source, $valid_sources)) {
        if (stripos($source, 'fb') !== false || stripos($source, 'facebook') !== false) {
            $source = 'Job FB Data';
        } elseif (stripos($source, 'work') !== false || stripos($source, 'india') !== false) {
            $source = 'Work India Data';
        } else {
            $source = 'Other Data';
        }
    }

    if (empty($name) || empty($phone)) {
        http_response_code(400);
        echo json_encode(array(
            'success' => false,
            'error'   => 'Missing required parameters: name and phone are mandatory.'
        ));
        exit;
    }

    if ($db_connected && $conn) {
        $stmt = $conn->prepare("INSERT INTO `leads` (`source`, `department`, `department_stage`, `name`, `phone`, `email`, `city`, `call_status`, `ai_notes`) VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending Call', 'Ingested via REST Webhook API')");
        if ($stmt) {
            $stmt->bind_param("sssssss", $source, $department, $department_stage, $name, $phone, $email, $city);
            if ($stmt->execute()) {
                $lead_id = $stmt->insert_id;
                $stmt->close();
                automatic_call_enqueue($conn, $lead_id);
                automatic_call_dispatch($conn, 1);
                $auto_call_status = automatic_call_status($conn, $lead_id);
                http_response_code(201);
                echo json_encode(array(
                    'success' => true,
                    'message' => 'Lead successfully ingested into ' . $department . ' / ' . $source,
                    'lead_id' => $lead_id,
                    'source'  => $source,
                    'department' => $department,
                    'status'  => 'Pending Call',
                    'automatic_call_status' => $auto_call_status ? $auto_call_status['status'] : 'disabled',
                    'automatic_call_error' => $auto_call_status ? $auto_call_status['last_error'] : ''
                ));
                exit;
            }
        }
    }

    http_response_code(503);
    echo json_encode(array(
        'success' => false,
        'error' => 'Lead was not saved because the database is unavailable.'
    ));
    exit;
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(array(
        'service'   => 'AutoLead Ingestion API',
        'version'   => '2.5.0',
        'status'    => $db_connected ? 'healthy' : 'unavailable',
        'endpoint'  => 'POST /api/leads.php',
        'database_driver' => $db_driver,
        'message' => $db_connected ? 'Ready to accept real leads.' : 'Database unavailable; lead ingestion is disabled.'
    ));
    exit;
} else {
    http_response_code(405);
    echo json_encode(array('error' => 'Method not allowed'));
    exit;
}
