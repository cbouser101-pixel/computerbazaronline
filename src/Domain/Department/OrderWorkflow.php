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
        if ($department === 'Feedback' && trim((string) ($fields['order_id'] ?? '')) === '') {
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
            if (!in_array($status, ['On the Way', 'Hold', 'Location Changed'], true)) {
                return ['eligible' => false, 'run_after' => null, 'reason' => 'Parcel notification closed: ' . $status];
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

    /** @param array<string, mixed>|null $lead */
    public static function voiceVariables(string $department, array $fields, ?array $lead = null): array
    {
        $parcelStage = (string) ($fields['workflow_stage'] ?? ($fields['lead_type'] ?? ($lead['department_stage'] ?? '')));
        $locChanged = !empty($fields['location_changed']) && !in_array(strtolower(trim((string) $fields['location_changed'])), ['0', 'false', 'no', ''], true);

        $fields['call_purpose'] = match ($department) {
            'Parcel' => $parcelStage === 'Hold'
                ? 'parcel_hold_notification'
                : ($locChanged ? 'parcel_location_changed_notification' : 'parcel_on_the_way_notification'),
            'Feedback' => 'post_delivery_feedback',
            'Final Customer Sales' => 'final_customer_laptop_sales',
            'B2B Order' => 'b2b_order_followup',
            'RTO' => 'rto_confirmation',
            'Field Payment' => 'failed_payment_followup',
            'Sales' => ($fields['lead_type'] ?? ($lead['department_stage'] ?? '')) === 'Failed Payment' ? 'failed_payment_followup' : 'sales_followup',
            'HR Interview' => 'interview_confirmation',
            default => 'candidate_followup',
        };
        if (empty($fields['CallDirection'])) {
            $fields['CallDirection'] = 'outbound';
        }
        $rawGenericName = trim((string) ($fields['customer_name'] ?? ($fields['name'] ?? ($lead['name'] ?? ''))));
        if ($rawGenericName !== ''
            && !preg_match('/^(customer(\s+\d+)?|name unavailable|unknown|test|null)$/i', $rawGenericName)) {
            if (empty($fields['name'])) {
                $fields['name'] = $rawGenericName;
            }
            if (empty($fields['customer_name'])) {
                $fields['customer_name'] = $rawGenericName;
            }
        } elseif ($department === 'Feedback') {
            $fields['data_guidance'] = 'POST-DELIVERY FEEDBACK & COMPLAINT MODE: Order was delivered/completed. Ask politely about delivery and product experience, note any complaint details, and confirm overall satisfaction using only supplied CRM facts (order_id, tracking_number, delivered_at).';
        } elseif ($department === 'RTO') {
            $fields['data_guidance'] = 'RTO CONFIRMATION MODE: Parcel was marked RTO / returned or pending re-delivery. Politely confirm whether the customer agrees to receive the re-delivered order or confirms final order cancellation, using only supplied CRM facts (order_id, tracking_number, current_location).';
        } else {
            $fields['name'] = '';
        }
        if (in_array($department, ['HR Calling', 'HR Interview'], true)) {
            $fields['CallPurpose'] = $fields['call_purpose'];
            $rawName = trim((string) ($fields['customer_name'] ?? ($fields['candidate_name'] ?? ($lead['name'] ?? ''))));
            if ($rawName !== '' && !in_array(strtolower($rawName), ['name unavailable', 'unknown', 'customer', 'candidate'], true)) {
                $fields['customer_name'] = $rawName;
                $fields['candidate_name'] = $rawName;
            }
            if ($department === 'HR Interview') {
                $ivDate = trim((string) ($fields['interview_date'] ?? ''));
                $rawIvTime = trim((string) ($fields['interview_time'] ?? ''));
                $ivTime = preg_match('/^\d{2}:\d{2}(?::\d{2})?$/', $rawIvTime)
                    ? Clock::formatHm12h(substr($rawIvTime, 0, 5))
                    : $rawIvTime;
                if ($ivTime !== '') {
                    $fields['interview_time'] = $ivTime;
                }
                $ivBranch = trim((string) ($fields['branch'] ?? ''));
                $fields['data_guidance'] = 'INTERVIEW CONFIRMATION CALL: Confirm whether the candidate is coming for the in-person office interview'
                    . ($ivDate !== '' ? (' on ' . $ivDate) : ' today')
                    . ($ivTime !== '' ? (' at ' . $ivTime) : ' (between 10:00 AM and 5:00 PM)')
                    . ($ivBranch !== '' ? (' at ' . $ivBranch . ' branch') : '')
                    . '. Confirm branch and tell them WhatsApp location and HR number will follow after the call.';
            } elseif ($department === 'Feedback') {
            $fields['data_guidance'] = 'POST-DELIVERY FEEDBACK & COMPLAINT MODE: Order was delivered/completed. Ask politely about delivery and product experience, note any complaint details, and confirm overall satisfaction using only supplied CRM facts (order_id, tracking_number, delivered_at).';
        } elseif ($department === 'RTO') {
            $fields['data_guidance'] = 'RTO CONFIRMATION MODE: Parcel was marked RTO / returned or pending re-delivery. Politely confirm whether the customer agrees to receive the re-delivered order or confirms final order cancellation, using only supplied CRM facts (order_id, tracking_number, current_location).';
        } else {
                $fields['data_guidance'] = 'HR SCREENING CALL: Screen the candidate politely in Bhilwara (city, age/education, computer experience, preferred branch Azad Nagar or Session Court) and ask when they can visit for interview (10:00 AM - 5:00 PM).';
            }
            return $fields;
        }
        if ($department === 'Parcel') {
            $fields['parcel_status'] = $parcelStage;
            $rawName = trim((string) ($fields['customer_name'] ?? ($lead['name'] ?? '')));
            if ($rawName !== '' && !in_array(strtolower($rawName), ['name unavailable', 'unknown', 'customer'], true)) {
                $fields['customer_name'] = $rawName;
            }
            $currentLoc = trim((string) ($fields['current_location'] ?? ($fields['forward_location'] ?? ($fields['new_location'] ?? ($lead['city'] ?? '')))));
            $prevLoc = trim((string) ($fields['previous_location'] ?? ($fields['pickup_location'] ?? ($fields['pickup_city'] ?? ''))));
            $arrivingDate = trim((string) ($fields['arriving_date'] ?? ($fields['expected_delivery_date'] ?? '')));
            $trackingId = trim((string) ($fields['tracking_number'] ?? ($fields['tracking_id'] ?? ($fields['order_id'] ?? ($lead['external_id'] ?? '')))));
            if ($currentLoc !== '') {
                $fields['current_location'] = $currentLoc;
                $fields['forward_location'] = $currentLoc;
                $fields['delivery_location'] = $currentLoc;
            }
            if ($prevLoc !== '') {
                $fields['previous_location'] = $prevLoc;
                $fields['pickup_location'] = $prevLoc;
            }
            if ($arrivingDate !== '') {
                $fields['arriving_date'] = $arrivingDate;
            }
            if ($trackingId !== '' && empty($fields['tracking_id'])) {
                $fields['tracking_id'] = $trackingId;
            }
            if ($parcelStage === 'Hold') {
                $fields['CallType'] = 'outbound_out_for_delivery';
            } elseif ($department === 'Feedback') {
            $fields['data_guidance'] = 'POST-DELIVERY FEEDBACK & COMPLAINT MODE: Order was delivered/completed. Ask politely about delivery and product experience, note any complaint details, and confirm overall satisfaction using only supplied CRM facts (order_id, tracking_number, delivered_at).';
        } elseif ($department === 'RTO') {
            $fields['data_guidance'] = 'RTO CONFIRMATION MODE: Parcel was marked RTO / returned or pending re-delivery. Politely confirm whether the customer agrees to receive the re-delivered order or confirms final order cancellation, using only supplied CRM facts (order_id, tracking_number, current_location).';
        } else {
                $fields['location_changed'] = $locChanged ? 'true' : 'false';
            }
        }
        if ($fields['call_purpose'] === 'failed_payment_followup') {
            if (empty($fields['payment_status'])) {
                $fields['payment_status'] = 'failed_payment';
            }
            $fields['data_guidance'] = 'FAILED PAYMENT FOLLOW-UP MODE: Use the FAILED PAYMENT opening and flow. Politely inform the customer their order booking payment failed/stayed incomplete, ask what issue occurred during payment, and tell them a BOOK ORDER / WhatsApp payment link will be sent right after the call. Do NOT start with generic laptop sales questions unless the customer asks.';
        } elseif ($department === 'Final Customer Sales') {
            $routedFrom = trim((string) ($fields['routed_from_department'] ?? ''));
            $prefix = $routedFrom !== '' ? ("FINAL CUSTOMER FOLLOW-UP (Interested lead from {$routedFrom}): ") : 'FINAL CUSTOMER FOLLOW-UP: ';
            $fields['data_guidance'] = $prefix . 'Use only supplied CRM facts (interested_product, budget, customer_requirement, order_id, order_amount, payment_status). Follow up with the interested customer on laptop options, pricing, showroom visit, or order confirmation to close as Today Final Order, Next Follow-up, Order Done, or Not Interested.';
        } elseif (in_array($department, ['Sales', 'B2B Order'], true)) {
            $fields['data_guidance'] = 'Use only supplied CRM facts (interested_product, budget, customer_requirement, order_id, order_amount, payment_status). Assist the customer with laptop options, pricing, showroom visit, or order confirmation without inventing unverified order details.';
        } elseif ($department === 'Parcel') {
            $curr = trim((string) ($fields['current_location'] ?? ''));
            $prev = trim((string) ($fields['previous_location'] ?? ''));
            if ($parcelStage === 'Hold') {
                $holdNote = trim((string) ($fields['hold_reason'] ?? ''));
                $fields['data_guidance'] = 'Parcel is on Hold / Out for delivery' . ($curr !== '' ? " at {$curr}" : '') . ($holdNote !== '' ? " (Hold reason: {$holdNote})" : '') . '. Confirm availability, tell the customer never to share OTP, and open only on video call.';
            } elseif ($locChanged && $curr !== '') {
                $fields['data_guidance'] = 'LOCATION CHANGED: Parcel location changed' . ($prev !== '' ? " from {$prev}" : '') . " to {$curr}. Tell the customer clearly that their parcel location has changed and it will now arrive at / is heading to {$curr}. Never invent missing tracking numbers or dates.";
            } elseif ($department === 'Feedback') {
            $fields['data_guidance'] = 'POST-DELIVERY FEEDBACK & COMPLAINT MODE: Order was delivered/completed. Ask politely about delivery and product experience, note any complaint details, and confirm overall satisfaction using only supplied CRM facts (order_id, tracking_number, delivered_at).';
        } elseif ($department === 'RTO') {
            $fields['data_guidance'] = 'RTO CONFIRMATION MODE: Parcel was marked RTO / returned or pending re-delivery. Politely confirm whether the customer agrees to receive the re-delivered order or confirms final order cancellation, using only supplied CRM facts (order_id, tracking_number, current_location).';
        } else {
                $fields['data_guidance'] = 'Parcel is On the Way' . ($curr !== '' ? " and is currently at {$curr}" : '') . '. Inform the customer where the parcel has reached using only supplied CRM facts; never invent missing tracking numbers, locations, or dates.';
            }
        } elseif ($department === 'Feedback') {
            $fields['data_guidance'] = 'POST-DELIVERY FEEDBACK & COMPLAINT MODE: Order was delivered/completed. Ask politely about delivery and product experience, note any complaint details, and confirm overall satisfaction using only supplied CRM facts (order_id, tracking_number, delivered_at).';
        } elseif ($department === 'RTO') {
            $fields['data_guidance'] = 'RTO CONFIRMATION MODE: Parcel was marked RTO / returned or pending re-delivery. Politely confirm whether the customer agrees to receive the re-delivered order or confirms final order cancellation, using only supplied CRM facts (order_id, tracking_number, current_location).';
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
