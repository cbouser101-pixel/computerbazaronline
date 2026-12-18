# CRM order calling and feedback automation

Parcel has two sidebar workspaces: **Parcel On the Way** and **Parcel Hold**. Both use the Parcel API key/connector and agent. The selected type scopes the list, status filters, counts and bulk selection. A CRM transition updates that order's type; its earlier calls remain in its history. Call outcomes are saved separately from the CRM shipment stage.

## CRM input

Send updates to `POST /api/v1/crm/parcel`, `/sales`, `/feedback`, `/hr-calling`, or `/hr-interview` with the department's API key. Pull connectors use the same normalization. Each order needs a distinct, stable `external_id`; do not reuse a customer ID as the reference for several orders. Different orders on the same phone stay separate. A master key can use the same external reference in different departments after migration 012.

```json
{
  "external_id": "order:ORD-1001",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "source": "Client CRM",
  "department_stage": "Hold",
  "custom_fields": {
    "order_id": "ORD-1001",
    "tracking_number": "AWB-1001",
    "courier_name": "Client courier",
    "current_location": "Jaipur sorting hub",
    "tracking_updated_at": "2026-12-18T11:30:00+05:30",
    "expected_delivery_date": "2026-12-20",
    "hold_reason": "Address confirmation required"
  }
}
```

Parcel requires an order ID and tracking/AWB number before a notification can be dialed. The input form, CSV import, push API and pull connector all preserve order variables. Nested `order`, `shipment`, `parcel` objects are flattened; mappings can explicitly select nested paths. `awb`, `awb_number`, `tracking_id`, `shipment_current_location`, and other common aliases normalize to the canonical names. For a pull connector, map `department_stage` when its status uses a nested path.

An On the Way or Hold event queues its notification immediately. A different current status cancels older automatic notifications that are still queued. Identical sync retries update the facts but do not create duplicate calls. Data is loaded from the current saved CRM record when dispatching; the worker syncs due connectors before dispatching. Completed, cancelled and RTO shipments do not receive new in-transit notifications. DNC and department calling hours are always respected.

## Completion → feedback

Send a Parcel `Delivered` event with `delivered_at` (or `order_completed_at`/`completed_at`), or send the completed order directly to Feedback. A payment marked `paid`/`Order Done` alone does **not** prove delivery completion. Feedback requires `order_id` and an explicit `order_status: completed`/`delivered` confirmation. Parcel completion automatically creates/updates the corresponding Feedback order without moving its Parcel history. Direct Feedback ingestion matches that same phone and order.

The due time is **completion time + 3 hours**, never four hours. ISO 8601 timestamps with an offset are recommended; a timestamp without an offset is interpreted in Asia/Kolkata. A date alone or invalid timestamp does not qualify. If CRM confirms completion without any timestamp, the first confirmed receipt starts a conservative three-hour delay. Duplicate updates preserve that start time. Corrected completion timestamps reschedule the existing queued job. A cancellation/reversal cancels any still-queued feedback. Recorded feedback (`Satisfied`, `Not Satisfied`, `Complaint Registered`, `Resolved`) is not automatically called again.

Manual calls and campaigns also enforce the same Feedback eligibility and three-hour minimum. The Feedback page shows the due time or missing completion/order-data reason, agent/automatic-calling setup, and job waiting/failure reasons. `Scheduled Call`, `Call Due`, `Dispatch Failed`, `Call Failed` and `Not Received` filters support follow-up work.

## Voice agent configuration

Bind a live agent and outbound phone in **Calling & Agent Setup**, enable automatic calling, and enable automatic calls on each CRM pull connector. CRM push and the order form schedule automatically. An explicit import/connector automation opt-out stays disabled during worker reconciliation.

The current Vozon adapter sends canonical data in `metadata.variables` and `metadata.customFields`. Configure the corresponding agents to consume these fields; supplying metadata alone does not change an agent's existing script. `call_purpose` is `parcel_on_the_way_notification`, `parcel_hold_notification`, `post_delivery_feedback`, `sales_followup`, or `failed_payment_followup`.

Suggested Parcel instruction: for On the Way, tell the recipient the order is in transit; for Hold, explain the supplied hold reason and ask for the missing confirmation. Read the supplied order ID and tracking number when asked. Answer location questions only from `current_location`, stating `tracking_updated_at` when relevant. If that information is missing, say it is unavailable. Do not invent a location or delivery date.

Suggested Feedback instruction: confirm the customer received the referenced order, ask about their experience and record their rating/comments. Emit a structured `feedback_status` of `Satisfied`, `Not Satisfied`, or `Complaint Registered` for the configured result integration.

This app consumes CRM shipment facts. It does not currently make carrier-specific tracking requests or install a live lookup tool inside Vozon. The CRM must refresh tracking facts in its push events/pull endpoint; connect a carrier lookup tool to the voice agent if live carrier queries during a call are required.

## Deployment and health

Run `php bin/migrate.php`, then keep `php bin/worker.php --daemon` supervised, or run `php bin/worker.php --once` every minute. The token-protected worker HTTP endpoint also syncs due CRM connectors and reconciles order automation before dispatch. No browser needs to stay open. A one-minute scheduler means a newly received event may wait up to its next tick; the daemon checks every five seconds. Provider acceptance, calling windows and connector sync intervals can add delay.

Run `php bin/check-automation.php` to inspect database reachability, worker heartbeat, department setup, queue counts and Feedback waiting reasons without printing credentials or customer details. Workspaces warn when the worker has not checked in for three minutes. Run migrations on the deployed MySQL database before enabling the worker for this release.
