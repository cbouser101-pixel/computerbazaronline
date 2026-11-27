<?php
// Keep Vozon call history current while the local PHP server is running.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$lock_path = __DIR__ . '/storage/vozon_sync_worker.lock';
$app_base_url = rtrim(getenv('LEADOPS_BASE_URL') ? getenv('LEADOPS_BASE_URL') : 'http://localhost:8000', '/');
$lock = fopen($lock_path, 'c+');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;

$failures = 0;
while (true) {
    $server_reached = false;
    foreach (array('auto_call_worker.php', 'ai_caller.php?action=sync_vozon') as $endpoint) {
        $request = curl_init($app_base_url . '/' . $endpoint);
        curl_setopt_array($request, array(
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 120
        ));
        curl_exec($request);
        if ((int)curl_getinfo($request, CURLINFO_HTTP_CODE) > 0) $server_reached = true;
        curl_close($request);
    }
    if (!$server_reached) {
        $failures++;
        if ($failures >= 5) break;
    } else {
        $failures = 0;
    }
    sleep(60);
}

flock($lock, LOCK_UN);
fclose($lock);
