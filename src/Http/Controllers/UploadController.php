<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\RbacPolicy;

final class UploadController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        if ($req->query('download_template') === '1') {
            return Response::csv(
                'leadops_import_template.csv',
                ['Name', 'Phone', 'Email', 'City', 'Source', 'Department', 'Do Not Call'],
                []
            );
        }

        $uploadResult = $_SESSION['upload_result'] ?? null;
        unset($_SESSION['upload_result']);

        return Response::html($this->c->view->render('upload/index', [
            'pageTitle' => 'CSV Bulk Contact Import',
            'activeNav' => 'upload',
            'selectedDepartment' => $req->query('department', 'HR Calling'),
            'sources' => SourceCatalog::CANONICAL_SOURCES,
            'uploadResult' => $uploadResult,
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function handleUpload(Request $req): Response
    {
        $user = $this->c->auth->user();
        $file = $req->file('leads_file');
        $deptName = $req->postString('default_department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept !== null && $user !== null && !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'You do not have permission to import into ' . $deptName . '.';
            return Response::redirect('/upload');
        }
        if ($file === null) {
            $_SESSION['upload_result'] = ['success' => false, 'error' => 'Please choose a CSV file.'];
            return Response::redirect('/upload');
        }

        $maxBytes = (int) $this->c->securityConfig->get('upload.max_bytes', 5 * 1024 * 1024);
        $enqueueAutoCalls = $req->postString('enqueue_auto_calls') === '1';
        $result = $this->c->csvImportService->importUploadedFile(
            $file,
            $req->postString('default_source', SourceCatalog::SOURCE_FB),
            $deptName,
            $enqueueAutoCalls,
            $maxBytes,
            (int) ($user['id'] ?? 0),
            (string) ($user['username'] ?? ''),
            $req->ip()
        );
        if (!empty($result['success']) && $enqueueAutoCalls && (int) ($result['queued_calls'] ?? 0) > 0) {
            try {
                $dispatched = $this->c->dispatchService->dispatchDueJobs(5);
                $result['dispatched_now'] = (int) ($dispatched['sent'] ?? 0);
            } catch (\Throwable $e) {
                $this->c->logger->error('CSV immediate dispatch failed', ['error' => $e->getMessage()]);
            }
        }
        $_SESSION['upload_result'] = $result;
        return Response::redirect('/upload?department=' . rawurlencode($deptName));
    }
}
