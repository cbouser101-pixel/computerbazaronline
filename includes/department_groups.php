<?php
function leadops_department_groups() {
    return array(
        'hr' => array('label' => 'Human Resources', 'short' => 'HR', 'icon' => 'HR', 'color' => '#4f46e5', 'tint' => '#eef2ff', 'departments' => array('HR Calling', 'HR Interview'), 'description' => 'Calling, candidate screening and interviews'),
        'parcel' => array('label' => 'Parcel', 'short' => 'Parcel', 'icon' => 'P', 'color' => '#ea580c', 'tint' => '#fff7ed', 'departments' => array('Parcel'), 'description' => 'Delivery status, returns and exceptions'),
        'accounts' => array('label' => 'Accounts', 'short' => 'Accounts', 'icon' => 'A', 'color' => '#0891b2', 'tint' => '#ecfeff', 'departments' => array('Accounts'), 'description' => 'Payments, refunds and reconciliation'),
        'sales' => array('label' => 'Sales', 'short' => 'Sales', 'icon' => 'S', 'color' => '#16a34a', 'tint' => '#f0fdf4', 'departments' => array('Sales'), 'description' => 'Leads, orders and follow-ups'),
        'field-payment' => array('label' => 'Field Payment', 'short' => 'Field Payment', 'icon' => 'FP', 'color' => '#ca8a04', 'tint' => '#fefce8', 'departments' => array('Field Payment'), 'description' => 'Collection visits and payment outcomes'),
        'feedback' => array('label' => 'Feedback', 'short' => 'Feedback', 'icon' => 'F', 'color' => '#db2777', 'tint' => '#fdf2f8', 'departments' => array('Feedback'), 'description' => 'Customer feedback and satisfaction'),
        'complaints' => array('label' => 'Complaints', 'short' => 'Complaints', 'icon' => 'C', 'color' => '#dc2626', 'tint' => '#fef2f2', 'departments' => array('Complaints'), 'description' => 'Issues, escalation and resolution')
    );
}
function leadops_group_for_department($name) {
    foreach (leadops_department_groups() as $key => $group) if (in_array($name, $group['departments'], true)) return $key;
    return '';
}
