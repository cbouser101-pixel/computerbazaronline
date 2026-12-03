<?php
declare(strict_types=1);

use LeadOps\Core\Clock;

/** @var array{rows:list<array<string,mixed>>,total:int} $loadedContacts */
$loadedContacts = $loadedContacts ?? ['rows' => [], 'total' => 0];
$contactPage = max(1, (int) ($contactPage ?? 1));
$contactPageCount = max(1, (int) ceil((int) $loadedContacts['total'] / 25));
$loadedOpen = (int) $loadedContacts['total'] <= 25
    || str_contains((string) ($_SESSION['flash_msg'] ?? '') . ' ' . (string) ($_SESSION['flash_err'] ?? ''), 'CSV imported')
    || $contactPage > 1;
$contactPageUrl = static function (int $page) use ($currentParams): string {
    return '/department?' . http_build_query(array_merge($currentParams, ['contact_page' => $page]));
};
?>
<details class="loaded-contacts" <?= $loadedOpen ? 'open' : '' ?>>
    <summary>Loaded Contacts: <strong><?= (int) $loadedContacts['total'] ?></strong> <span class="text-muted">— view names and mobile numbers</span></summary>
    <div class="loaded-contacts-scroll">
        <table class="loaded-contacts-table">
            <thead><tr><th>Select</th><th>Name</th><th>Mobile</th><th>Source</th><th>Last result</th><th>Added (IST)</th><th>Action</th></tr></thead>
            <tbody>
            <?php if ($loadedContacts['rows'] === []): ?>
                <tr><td colspan="7" class="text-muted">No contacts match these filters.</td></tr>
            <?php else: ?>
                <?php foreach ($loadedContacts['rows'] as $contact):
                    $id = (int) $contact['id'];
                    $name = (string) $contact['name'];
                    $phone = (string) $contact['phone_e164'];
                    $dnc = (int) $contact['do_not_call'] === 1;
                    ?>
                    <tr>
                        <td><input type="checkbox" class="contact-select-check" value="<?= $id ?>"
                            data-phone="<?= $e($phone) ?>" data-name="<?= $e($name) ?>"
                            data-dnc="<?= $dnc ? '1' : '0' ?>" data-callable="<?= $dnc ? '0' : '1' ?>"
                            <?= $dnc ? 'disabled' : '' ?> aria-label="Select <?= $e($name) ?> to call"></td>
                        <td><strong><?= $e($name) ?></strong></td>
                        <td class="mono"><?= $e($phone) ?></td>
                        <td><?= $e((string) $contact['source']) ?></td>
                        <td><?= $e((string) $contact['call_status']) ?><?= $dnc ? ' · Do Not Call' : '' ?></td>
                        <td><?= $e(Clock::formatUtcToIst((string) $contact['created_at'], 'd M, H:i')) ?></td>
                        <td class="loaded-contacts-actions">
                            <?php if ($canCall && !$dnc): ?>
                                <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $id ?>"
                                    data-call-department="<?= $e($deptName) ?>" data-lead-name="<?= $e($name) ?>"
                                    data-lead-phone="<?= $e($phone) ?>">Call</button>
                            <?php endif; ?>
                            <?php if ($canDelete): ?>
                                <form method="POST" action="/contacts/delete" class="inline-form" data-confirm="Delete this contact?">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="lead_id" value="<?= $id ?>">
                                    <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                    <input type="hidden" name="redirect_to" value="<?= $e($recentUrl) ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($contactPageCount > 1): ?>
        <nav class="call-log-pagination" aria-label="Loaded contact pages">
            <span>Page <?= $contactPage ?> of <?= $contactPageCount ?></span>
            <span class="call-log-page-links">
                <?php if ($contactPage > 1): ?><a class="btn btn-secondary btn-sm" href="<?= $e($contactPageUrl($contactPage - 1)) ?>">Previous</a><?php endif; ?>
                <?php if ($contactPage < $contactPageCount): ?><a class="btn btn-secondary btn-sm" href="<?= $e($contactPageUrl($contactPage + 1)) ?>">Next</a><?php endif; ?>
            </span>
        </nav>
    <?php endif; ?>
</details>
