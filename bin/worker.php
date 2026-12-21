<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

use LeadOps\Bootstrap;

$daemon = in_array('--daemon', $argv, true);
$container = Bootstrap::boot($root);

$lockPath = $root . '/storage/leadops_worker.lock';
$lock = fopen($lockPath, 'c+');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$tickCount = 0;
$runTick = static function () use ($container, &$tickCount): void {
    $tickCount++;
    $crmPull = $container->crmPullService->syncDueConnectors(5);
    $scheduled = $container->campaignService->processDueScheduledCampaigns();
    $ordersQueued = $container->orderAutomationService->reconcile();
    if ($container->vozon->isConfigured()) {
        $container->syncService->refreshActiveCalls(10, 15);
    }
    $batchSize = (int) $container->appConfig->get('worker.batch_size', 10);
    $dispatched = $container->dispatchService->dispatchDueJobs($batchSize);
    $crmCallbacks = $container->crmWebhookService->deliverDueEvents($batchSize);
    $synced = ['calls_synced' => 0];
    if ($container->vozon->isConfigured()) {
        $hasCalls = (int) $container->db->pdo()->query('SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL')->fetchColumn() > 0;
        $synced = (!$hasCalls || ($tickCount % 12 === 1))
            ? $container->syncService->syncIncremental(!$hasCalls, 15, 12)
            : $container->syncService->syncQuickRecent(50, 8, 6);
        $errMsg = !empty($synced['success']) ? '' : (string) ($synced['error'] ?? 'Vozon sync failed.');
        @file_put_contents(
            $container->rootPath . '/storage/vozon_sync.stamp',
            (string) json_encode(['ts' => time(), 'error' => $errMsg, 'source' => 'worker'])
        );
    }
    $analyzed = $container->callAnalysisService->processPending(25);
    @file_put_contents($container->rootPath . '/storage/worker-heartbeat.json', json_encode(['ts' => time(), 'last_error' => $dispatched['last_error'] ?? '']), LOCK_EX);
    if (
        ($crmPull['connectors_run'] ?? 0) > 0
        || ($crmPull['leads_created'] ?? 0) > 0
        || $scheduled > 0
        || ($dispatched['sent'] ?? 0) > 0
        || ($synced['new_calls'] ?? 0) > 0
        || $analyzed > 0
        || $crmCallbacks > 0
        || ($tickCount % 12 === 1)
    ) {
        $container->logger->info('Worker tick completed', [
            'tick' => $tickCount,
            'crm_connectors_synced' => $crmPull['connectors_run'] ?? 0,
            'crm_leads_pulled' => $crmPull['leads_created'] ?? 0,
            'scheduled_started' => $scheduled,
            'order_calls_queued' => $ordersQueued,
            'dispatched' => $dispatched,
            'calls_synced' => $synced['calls_synced'] ?? 0,
            'new_calls' => $synced['new_calls'] ?? 0,
            'calls_analyzed' => $analyzed,
            'crm_callbacks_delivered' => $crmCallbacks,
        ]);
    }
};

if (!$daemon) {
    $runTick();
} else {
    while (true) {
        try {
            $runTick();
        } catch (\Throwable $e) {
            $container->logger->error('Worker tick failed', ['error' => $e->getMessage()]);
        }
        sleep(5);
    }
}

flock($lock, LOCK_UN);
fclose($lock);
