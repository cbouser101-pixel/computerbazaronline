<?php
declare(strict_types=1);

namespace LeadOps\Domain\Department;

final class StageCatalog
{
    /** @var array<string, array{label: string, short: string, icon: string, badge_class: string, description: string, departments: list<string>}> */
    public const GROUPS = [
        'hr' => [
            'label' => 'Human Resources',
            'short' => 'HR',
            'icon' => 'HR',
            'badge_class' => 'group-hr',
            'description' => 'Calling, candidate screening and interviews',
            'departments' => ['HR Calling', 'HR Interview'],
        ],
        'parcel' => [
            'label' => 'Parcel',
            'short' => 'Parcel',
            'icon' => 'P',
            'badge_class' => 'group-parcel',
            'description' => 'Delivery status, returns and exceptions',
            'departments' => ['Parcel', 'RTO'],
        ],
        'accounts' => [
            'label' => 'Accounts',
            'short' => 'Accounts',
            'icon' => 'A',
            'badge_class' => 'group-accounts',
            'description' => 'Payments, refunds and reconciliation',
            'departments' => ['Accounts'],
        ],
        'sales' => [
            'label' => 'Sales',
            'short' => 'Sales',
            'icon' => 'S',
            'badge_class' => 'group-sales',
            'description' => 'Leads, orders and follow-ups',
            'departments' => ['Sales', 'Final Customer Sales', 'B2B Order'],
        ],
        'field-payment' => [
            'label' => 'Field Payment',
            'short' => 'Field Payment',
            'icon' => 'FP',
            'badge_class' => 'group-field-payment',
            'description' => 'Collection visits and payment outcomes',
            'departments' => ['Field Payment'],
        ],
        'feedback' => [
            'label' => 'Feedback',
            'short' => 'Feedback',
            'icon' => 'F',
            'badge_class' => 'group-feedback',
            'description' => 'Customer feedback and satisfaction',
            'departments' => ['Feedback'],
        ],
        'complaints' => [
            'label' => 'Complaints',
            'short' => 'Complaints',
            'icon' => 'C',
            'badge_class' => 'group-complaints',
            'description' => 'Issues, escalation and resolution',
            'departments' => ['Complaints'],
        ],
    ];

    /** @var array<string, list<string>> */
    public const STAGES_BY_DEPARTMENT = [
        'HR Calling' => ['Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interview Interested', 'Not Interested', 'Wrong Number'],
        'HR Interview' => ['Interview Pending', 'Today Final Confirmed', 'Completed', 'No Show', 'Cancelled', 'Old Pending Interview', 'Next Follow-up Interview'],
        'Parcel' => ['On the Way', 'Hold', 'Location Changed', 'Call Received', 'Not Received', 'Order Cancelled', 'Other Problem', 'All Done', 'Delivered', 'RTO'],
        'RTO' => ['Pending Call', 'Call Received', 'Not Received', 'Call Failed', 'Agree to Order Receive', 'Final Order Cancelled', 'Old Customer Pending Call', 'Wrong Number'],
        'Accounts' => ['Payment Pending', 'Payment Received', 'Payment Failed', 'Refund Pending', 'Reconciled'],
        'Sales' => ['Sales Customer', 'Failed Payment', 'Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interested', 'Final Customer Order', 'Order Done', 'Not Interested', 'Unclear', 'Wrong Number'],
        'Final Customer Sales' => ['Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interested', 'Today Final Order', 'Next Follow-up', 'Not Interested', 'Unclear', 'Order Done', 'Wrong Number'],
        'B2B Order' => ['On the Way', 'Old', 'Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interested', 'Not Interested', 'Today Final', 'Unclear', 'Order Done', 'Wrong Number'],
        'Field Payment' => ['Failed Payment', 'Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interested', 'Not Interested', 'Final Customer Order', 'Unclear', 'Order Done', 'Wrong Number'],
        'Feedback' => ['Pending Feedback', 'Call Received', 'Not Received', 'Call Failed', 'Satisfied', 'Not Satisfied', 'Complaint Registered', 'Executive Related Problem', 'Parcel Related Problem', 'Product Related Problem', 'Open', 'In Progress', 'Waiting for Customer', 'Escalated', 'Resolved', 'Wrong Number'],
        'Complaints' => ['Open', 'In Progress', 'Waiting for Customer', 'Resolved', 'Escalated'],
    ];

    /** @var list<string> */
    public const FEEDBACK_TYPES = [
        'Feedback',
        'Complaints',
    ];

    /** @var list<string> */
    public const FINAL_SALES_TYPES = [
        'Sales',
        'Failed Payment',
    ];

    /** @var list<string> */
    public const B2B_ORDER_TYPES = [
        'On the Way',
        'Old',
    ];

    /** @var list<string> */
    public const SALES_TYPES = [
        'Sales Customer',
        'Failed Payment',
    ];

    /** @var list<string> */
    public const PARCEL_TYPES = [
        'On the Way',
        'Hold',
    ];

    /** @var list<string> */
    public const INTERVIEW_STAGES = [
        'Pending Scheduling',
        'Scheduled',
        'Today Final Confirmed',
        'Completed',
        'No Show',
        'Cancelled',
        'Old Pending',
        'Next Followup',
    ];

    /** @var list<string> */
    public const INTERVIEW_BRANCHES = [
        'Azad Nagar',
        'Sabzi Mandi',
    ];

    /** @var list<string> */
    public const CALL_STATUSES = [
        'Pending Call',
        'Call Received',
        'Call Failed',
        'Not Received',
        'Wrong Number',
        'Interview Interested',
        'Not Interested',
    ];

    /**
     * @return list<string>
     */
    public static function stagesFor(string $departmentName): array
    {
        return self::STAGES_BY_DEPARTMENT[$departmentName] ?? ['Pending'];
    }

    public static function initialStageFor(string $departmentName): string
    {
        $stages = self::stagesFor($departmentName);
        return $stages[0];
    }

    public static function isValidStageFor(string $departmentName, string $stage): bool
    {
        return in_array($stage, self::stagesFor($departmentName), true);
    }

    public static function groupKeyForDepartment(string $departmentName): string
    {
        foreach (self::GROUPS as $key => $group) {
            if (in_array($departmentName, $group['departments'], true)) {
                return $key;
            }
        }
        return 'hr';
    }

    public static function slugFor(string $departmentName): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $departmentName), '-'));
        return $slug !== '' ? $slug : 'department';
    }

    public static function mapHrInterviewStageToInterviewBoard(string $deptStage): string
    {
        return match ($deptStage) {
            'Interview Pending' => 'Pending Scheduling',
            'Scheduled' => 'Interview Pending',
            'Today Total' => 'Interview Pending',
            'Old Pending Interview' => 'Old Pending',
            'Next Follow-up Interview' => 'Next Followup',
            'Today Final Confirmed' => 'Today Final Confirmed',
            'Completed' => 'Completed',
            'No Show' => 'No Show',
            'Cancelled' => 'Cancelled',
            default => 'Pending Scheduling',
        };
    }

    public static function mapInterviewBoardToHrInterviewStage(string $interviewStage): string
    {
        return match ($interviewStage) {
            'Pending Scheduling' => 'Interview Pending',
            'Scheduled' => 'Interview Pending',
            'Today Total' => 'Interview Pending',
            'Old Pending' => 'Old Pending Interview',
            'Next Followup' => 'Next Follow-up Interview',
            'Today Final Confirmed' => 'Today Final Confirmed',
            'Completed' => 'Completed',
            'No Show' => 'No Show',
            'Cancelled' => 'Cancelled',
            default => 'Interview Pending',
        };
    }
}
