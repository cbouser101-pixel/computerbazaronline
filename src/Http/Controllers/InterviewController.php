<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Security\Sanitizer;

final class InterviewController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        $stageFilter = $req->query('stage');
        $counts = $this->c->interviewRepo->summaryCounts();
        $rows = $this->c->interviewRepo->listFiltered($stageFilter, 200);

        return Response::html($this->c->view->render('interviews/index', [
            'pageTitle' => 'Candidate Interview Pipeline',
            'activeNav' => 'interviews',
            'stageFilter' => $stageFilter,
            'counts' => $counts,
            'interviews' => $rows,
            'stages' => StageCatalog::INTERVIEW_STAGES,
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function update(Request $req): Response
    {
        $user = $this->c->auth->user();
        $id = (int) $req->postString('interview_id', '0');
        $stage = $req->postString('stage');
        $date = $req->postString('scheduled_date');
        $time = $req->postString('scheduled_time');
        $notes = Sanitizer::cleanMultiline($req->postString('interview_notes'), 2000);

        if ($id > 0 && $this->c->interviewRepo->updateInterview($id, $stage, $date !== '' ? $date : null, $time !== '' ? $time : null, $notes)) {
            $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'interview_updated', 'interview', (string) $id, ['stage' => $stage, 'date' => $date], $req->ip());
            $_SESSION['flash_msg'] = "Interview #{$id} updated to '{$stage}'.";
        } else {
            $_SESSION['flash_err'] = 'Could not update interview record.';
        }
        $returnStage = $req->postString('return_stage');
        return Response::redirect('/interviews' . ($returnStage !== '' ? '?stage=' . rawurlencode($returnStage) : ''));
    }
}
