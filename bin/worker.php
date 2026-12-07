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

$runTick = static function () use ($container): void {
    $crmPull = $container->crmPullService->syncDueConnectors(5);
    $scheduled = $container->campaignService->processDueScheduledCampaigns();
    $batchSize = (int) $container->appConfig->get('worker.batch_size', 10);
    $dispatched = $container->dispatchService->dispatchDueJobs($batchSize);
    $crmCallbacks = $container->crmWebhookService->deliverDueEvents($batchSize);
    $synced = ['calls_synced' => 0];
    if ($container->vozon->isConfigured()) {
        $synced = $container->syncService->syncIncremental(false);
        $errMsg = !empty($synced['success']) ? '' : (string) ($synced['error'] ?? 'Vozon sync failed.');
        @file_put_contents(
            $container->rootPath . '/storage/vozon_sync.stamp',
            (string) json_encode(['ts' => time(), 'error' => $errMsg])
        );
    }
    $analyzed = $container->callAnalysisService->processPending(2);
    $container->logger->info('Worker tick completed', [
        'crm_connectors_synced' => $crmPull['connectors_run'],
        'crm_leads_pulled' => $crmPull['leads_created'],
        'scheduled_started' => $scheduled,
        'dispatched' => $dispatched,
        'calls_synced' => $synced['calls_synced'] ?? 0,
        'calls_analyzed' => $analyzed,
        'crm_callbacks_delivered' => $crmCallbacks,
    ]);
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
        sleep(30);
    }
}

flock($lock, LOCK_UN);
fclose($lock);
