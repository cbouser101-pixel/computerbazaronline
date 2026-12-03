<?php
declare(strict_types=1);
?>
<div class="page-header">
    <div>
        <h1>Performance Matrices</h1>
        <p>Live department, source, call, and interview metrics.</p>
    </div>
    <div class="header-actions">
        <a href="/department?name=HR+Calling" class="btn btn-secondary">HR Calling</a>
        <a href="/department?name=HR+Interview" class="btn btn-primary">HR Interview</a>
    </div>
</div>

<?php require __DIR__ . '/_performance_report.php'; ?>
