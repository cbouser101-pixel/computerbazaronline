<?php if (\LeadOps\Security\RbacPolicy::can($user, 'leads.create')): ?>
<dialog id="orderInputDialog" class="app-dialog" closedby="any" aria-labelledby="orderInputTitle">
    <div class="dialog-header"><h1 id="orderInputTitle" class="dialog-title">Add <?= $e($displayTitle) ?></h1><button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button></div>
    <form method="POST" action="/contacts/add" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <input type="hidden" name="auto_call" value="1">
        <div class="dialog-body">
            <div class="grid-2">
                <div class="field"><label for="orderName">Customer name *</label><input id="orderName" name="name" class="form-control" required maxlength="120"></div>
                <div class="field"><label for="orderPhone">Phone *</label><input id="orderPhone" name="phone" type="tel" class="form-control" required></div>
            </div>
            <div class="field"><label for="orderSource">Source</label><input id="orderSource" name="source" class="form-control" value="Client CRM" maxlength="50"></div>
            <div class="field"><label for="orderReference">Order ID<?= ($deptName === 'Parcel' || $isFeedback) ? ' *' : '' ?></label><input id="orderReference" name="order_id" class="form-control" <?= ($deptName === 'Parcel' || $isFeedback) ? 'required' : '' ?> maxlength="150"></div>
            <?php if (!$isFeedback):
                $orderTypeChoices = match (true) {
                    $isSales => ['Sales Customer', 'Failed Payment'],
                    $isFinalSales => ['Pending Call', 'Interested', 'Today Final Order', 'Next Follow-up'],
                    $isFailedPayment => ['Failed Payment'],
                    $isB2bOrder => ['On the Way', 'Old'],
                    $isRto => ['Pending Call'],
                    default => ['On the Way', 'Hold'],
                };
                ?>
                <div class="field"><label for="orderStage"><?= $isFinalSales ? 'Customer Stage *' : 'Order type *' ?></label><select id="orderStage" name="department_stage" class="form-control" required>
                    <?php foreach ($orderTypeChoices as $inputType): ?><option value="<?= $e($inputType) ?>" <?= $inputType === $subType ? 'selected' : '' ?>><?= $e($inputType) ?></option><?php endforeach; ?>
                </select></div>
            <?php endif; ?>
            <?php if ($deptName === 'Parcel'): ?>
                <?php foreach (['tracking_number' => 'Tracking / AWB number *', 'courier_name' => 'Courier', 'current_location' => 'Latest location from CRM', 'hold_reason' => 'Hold reason', 'expected_delivery_date' => 'Expected delivery date', 'tracking_updated_at' => 'Tracking updated at (IST)'] as $inputKey => $inputLabel): ?>
                    <div class="field"><label for="order-<?= $e($inputKey) ?>"><?= $e($inputLabel) ?></label><input id="order-<?= $e($inputKey) ?>" name="<?= $e($inputKey) ?>" type="<?= $inputKey === 'expected_delivery_date' ? 'date' : ($inputKey === 'tracking_updated_at' ? 'datetime-local' : 'text') ?>" class="form-control" <?= $inputKey === 'tracking_number' ? 'required' : '' ?> maxlength="200"></div>
                <?php endforeach; ?>
                <p class="text-muted">The automatic call uses this order's current CRM status and tracking information.</p>
            <?php elseif ($isFeedback): ?>
                <input type="hidden" name="order_status" value="completed">
                <div class="field"><label for="orderCompletedAt">Order completion / delivery time (IST) *</label><input id="orderCompletedAt" name="order_completed_at" type="datetime-local" class="form-control" required></div>
                <p class="text-muted">Only completed orders qualify. Feedback calls are scheduled 3 hours after this time, within calling hours.</p>
            <?php elseif ($isFinalSales): ?>
                <div class="grid-2">
                    <div class="field"><label for="fcType">Came From</label><select id="fcType" name="routed_from_department" class="form-control"><option value="Sales">Sales (Interested)</option><option value="Failed Payment">Failed Payment (Interested)</option></select></div>
                    <div class="field"><label for="fcBudget">Budget</label><input id="fcBudget" name="budget" class="form-control" placeholder="e.g. 25000 - 35000" maxlength="80"></div>
                </div>
                <div class="field"><label for="fcProduct">Interested Laptop / Product</label><input id="fcProduct" name="interested_product" class="form-control" placeholder="e.g. Dell i5 8GB/256GB SSD" maxlength="150"></div>
                <div class="field"><label for="fcReq">Requirement / Notes</label><input id="fcReq" name="customer_requirement" class="form-control" placeholder="Customer requirement or callback notes" maxlength="400"></div>
            <?php else: ?>
                <div class="field"><label for="orderAmount">Order / outstanding amount</label><input id="orderAmount" name="order_amount" type="number" min="0" step="0.01" class="form-control"></div>
                <div class="field"><label for="orderPaymentStatus">Payment status</label><input id="orderPaymentStatus" name="payment_status" class="form-control"></div>
            <?php endif; ?>
        </div>
        <div class="dialog-footer"><button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Save &amp; schedule automatic call</button></div>
    </form>
</dialog>
<?php endif; ?>
