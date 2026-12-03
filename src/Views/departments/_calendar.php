<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\Sanitizer;

/**
 * Reusable Monthly Calendar Grid partial (100% CSP-safe, zero inline CSS/JS).
 * Expects: $calMonth (Y-m), $calendarDays (array<Y-m-d, int>), $selectedDate (Y-m-d or ''),
 *          $calBaseParams (array<string, string>), $calDateParam ('date_from' or 'scheduled_date'),
 *          $calTitle (string)
 */
$e = static fn (?string $v): string => Sanitizer::e($v);
$calMonth = $calMonth ?? substr(Clock::istTodayDate(), 0, 7);
$calendarDays = $calendarDays ?? [];
$selectedDate = $selectedDate ?? '';
$calBaseParams = $calBaseParams ?? [];
$calDateParam = $calDateParam ?? 'date_from';
$calTitle = $calTitle ?? 'Calendar';

$tz = new \DateTimeZone('Asia/Kolkata');
$firstDt = new \DateTimeImmutable($calMonth . '-01', $tz);
$prevMonth = $firstDt->modify('-1 month')->format('Y-m');
$nextMonth = $firstDt->modify('+1 month')->format('Y-m');
$daysInMonth = (int) $firstDt->format('t');
$startDow = (int) $firstDt->format('N'); // 1 (Mon) .. 7 (Sun)
$todayIst = Clock::istTodayDate();

$buildCalUrl = static function (array $extra) use ($calBaseParams): string {
    return '/department?' . http_build_query(array_filter(array_merge($calBaseParams, $extra), static fn ($v): bool => (string) $v !== ''));
};
?>
<section class="software-card cal-card">
    <div class="card-header-clean">
        <div>
            <h2 class="card-title-clean"><?= $e($calTitle) ?> — <?= $e($firstDt->format('F Y')) ?></h2>
            <span class="text-muted"><?= $e($calHint ?? 'Click any date to filter records for that day (IST)') ?></span>
        </div>
        <div class="inline-form">
            <a href="<?= $e($buildCalUrl(['cal_month' => $prevMonth, 'cal' => '1'])) ?>" class="btn btn-secondary btn-sm">← Prev</a>
            <a href="<?= $e($buildCalUrl(['cal_month' => substr($todayIst, 0, 7), $calDateParam => $todayIst, 'date_to' => $calDateParam === 'date_from' ? $todayIst : '', 'cal' => '1'])) ?>" class="btn btn-secondary btn-sm">Today</a>
            <a href="<?= $e($buildCalUrl(['cal_month' => $nextMonth, 'cal' => '1'])) ?>" class="btn btn-secondary btn-sm">Next →</a>
            <?php if ($selectedDate !== ''): ?>
                <a href="<?= $e($buildCalUrl([$calDateParam => '', 'date_to' => '', 'cal' => '1'])) ?>" class="btn btn-secondary btn-sm">Clear Date</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="cal-grid">
        <div class="cal-dow">Mon</div>
        <div class="cal-dow">Tue</div>
        <div class="cal-dow">Wed</div>
        <div class="cal-dow">Thu</div>
        <div class="cal-dow">Fri</div>
        <div class="cal-dow">Sat</div>
        <div class="cal-dow">Sun</div>

        <?php for ($blank = 1; $blank < $startDow; $blank++): ?>
            <div class="cal-cell cal-empty" aria-hidden="true"></div>
        <?php endfor; ?>

        <?php for ($d = 1; $d <= $daysInMonth; $d++):
            $dateStr = sprintf('%s-%02d', $calMonth, $d);
            $cnt = (int) ($calendarDays[$dateStr] ?? 0);
            $isToday = $dateStr === $todayIst;
            $isSelected = $dateStr === $selectedDate;
            $href = $buildCalUrl([
                'cal_month' => $calMonth,
                $calDateParam => $dateStr,
                'date_to' => $calDateParam === 'date_from' ? $dateStr : '',
                'cal' => '1',
            ]);
            $cls = 'cal-cell'
                . ($isToday ? ' cal-today' : '')
                . ($isSelected ? ' cal-selected' : '')
                . ($cnt > 0 ? ' cal-has-items' : '');
            ?>
            <a href="<?= $e($href) ?>" class="<?= $cls ?>">
                <span class="cal-day-num"><?= $d ?></span>
                <?php if ($cnt > 0): ?>
                    <span class="cal-count-pill"><?= $cnt ?></span>
                <?php endif; ?>
            </a>
        <?php endfor; ?>
    </div>
</section>
