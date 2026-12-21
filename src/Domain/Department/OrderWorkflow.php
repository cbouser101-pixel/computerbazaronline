<?php
declare(strict_types=1);

namespace LeadOps\Domain\Department;

use DateTimeImmutable;
use DateTimeZone;
use LeadOps\Core\Clock;

final class OrderWorkflow
{
    public const DEPARTMENTS = ['Parcel', 'Sales', 'Feedback', 'B2B Order', 'Final Customer Sales', 'RTO'];

    public static function completed(array $fields, string $stage = ''): bool
    {
        $statuses = array_map(static fn ($value): string => strtolower(trim((string) $value)), [$fields['order_status'] ?? '', $fields['delivery_status'] ?? '', $fields['parcel_status'] ?? '', $stage]);
        if (array_intersect($statuses, ['cancelled', 'canceled', 'order cancelled', 'refunded', 'rto']) !== []) {
            return false;
        }
        return array_intersect($statuses, ['delivered', 'complete', 'completed', 'order completed', 'order_complete', 'delivery completed']) !== [];
    }

    public static function completionUtc(array $fields): ?string
    {
        foreach (['delivered_at', 'order_completed_at', 'completed_at'] as $key) {
            $raw = trim((string) ($fields[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            // A calendar date alone cannot establish a three-hour delay.
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $raw)) {
                return null;
            }
            try {
                $date = new DateTimeImmutable($raw, new DateTimeZone('Asia/Kolkata'));
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                    return null;
                }
                return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                return null;
            }
        }
        return null;
    }

    /** The same eligibility rule applies to automatic, campaign and manual calls. */
    public static function callPlan(string $department, array $fields, string $stage = ''): array
    {
        $ready = ['eligible' => true, 'run_after' => Clock::utcNow(), 'reason' => 'Ready for automatic call'];
        if (!in_array($department, self::DEPARTMENTS, true)) {
            return $ready;
        }
        if (in_array($department, ['Parcel', 'Feedback'], true) && trim((string) ($fields['order_id'] ?? '')) === '') {
            return ['eligible' => false, 'run_after' => null, 'reason' => 'Awaiting CRM order ID'];
        }
        if ($department === 'Feedback') {
            if (in_array($stage, ['Satisfied', 'Not Satisfied', 'Complaint Registered', 'Resolved'], true)) {
                return ['eligible' => false, 'run_after' => null, 'reason' => 'Feedback already recorded: ' . $stage];
            }
            if (!self::completed($fields)) {
                return ['eligible' => false, 'run_after' => null, 'reason' => 'Awaiting completed/delivered order confirmation from CRM'];
            }
            $completedAt = self::completionUtc($fields);
            if ($completedAt === null) {
                return ['eligible' => false, 'run_after' => null, 'reason' => 'Awaiting a valid CRM delivery/completion timestamp'];
            }
            $due = (new DateTimeImmutable($completedAt, new DateTimeZone('UTC')))->modify('+3 hours')->format('Y-m-d H:i:s');
            return ['eligible' => true, 'run_after' => $due, 'reason' => $due > Clock::utcNow() ? 'Scheduled 3 hours after order completion' : 'Feedback call due'];
        }
        if ($department === 'Parcel') {
            $status = (string) ($fields['workflow_stage'] ?? $stage);
            if (!in_array($status, ['On the Way', 'Hold'], true)) {
                return ['eligible' => false, 'run_after' => null, 'reason' => 'Parcel notification closed: ' . $status];
            }
            if (trim((string) ($fields['tracking_number'] ?? '')) === '') {
                return ['eligible' => false, 'run_after' => null, 'reason' => 'Awaiting CRM tracking number'];
            }
        }
        if (in_array($department, ['Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order'], true)
            && (in_array($stage, ['Order Done', 'Not Interested', 'Wrong Number'], true) || in_array((string) ($fields['workflow_stage'] ?? $stage), ['Order Done', 'Not Interested', 'Wrong Number'], true))) {
            return ['eligible' => false, 'run_after' => null, 'reason' => 'Follow-up closed: ' . $stage];
        }
        if ($department === 'RTO' && in_array($stage, ['Agree to Order Receive', 'Final Order Cancelled'], true)) {
            return ['eligible' => false, 'run_after' => null, 'reason' => 'RTO resolved: ' . $stage];
        }
        return $ready;
    }

    public static function voiceVariables(string $department, array $fields): array
    {
        $fields['call_purpose'] = match ($department) {
            'Parcel' => ($fields['workflow_stage'] ?? $fields['lead_type'] ?? '') === 'Hold' ? 'parcel_hold_notification' : 'parcel_on_the_way_notification',
            'Feedback' => 'post_delivery_feedback',
            'Final Customer Sales' => 'final_customer_laptop_sales',
            'B2B Order' => 'b2b_order_followup',
            'RTO' => 'rto_confirmation',
            'Field Payment' => 'failed_payment_followup',
            'Sales' => ($fields['lead_type'] ?? '') === 'Failed Payment' ? 'failed_payment_followup' : 'sales_followup',
            default => 'candidate_followup',
        };
        if ($department === 'Parcel') {
            $fields['parcel_status'] = $fields['workflow_stage'] ?? $fields['lead_type'] ?? '';
        }
        if (in_array($department, ['Sales', 'Final Customer Sales', 'B2B Order', 'Field Payment'], true)) {
            $fields['data_guidance'] = 'Use only supplied CRM facts (interested_product, budget, customer_requirement, order_id, order_amount, payment_status). Assist the customer with laptop options, pricing, showroom visit, or order confirmation without inventing unverified order details.';
        } else {
            // The configured voice agent receives CRM facts; missing tracking facts must not be invented.
            $fields['data_guidance'] = 'Use only supplied CRM facts. Read order_id and tracking_number when asked. Use current_location and tracking_updated_at for location questions. If unavailable, say tracking information is unavailable; do not invent a location or delivery date.';
        }
        return $fields;
    }

    public static function feedbackStage(array $structured): ?string
    {
        $raw = strtolower(trim((string) ($structured['feedback_status'] ?? '')));
        foreach (['Satisfied', 'Not Satisfied', 'Complaint Registered', 'Resolved'] as $stage) {
            if ($raw === strtolower($stage)) {
                return $stage;
            }
        }
        return null;
    }
}
