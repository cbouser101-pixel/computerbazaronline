# Feedback

Create an API key scoped to **Feedback**. Send survey/follow-up contacts from the survey platform or CRM. Use a stable survey response or transaction ID in `external_id`.

## Fields

Common required fields are the contact's `name` and `phone`.

Automatic calls require `order_id` and explicit completed/delivered order confirmation. The call is due **3 hours after completion**, within calling hours. Pending/unpaid/in-transit orders are not called for feedback. A completed Parcel event automatically creates the corresponding Feedback record. See [order automation](../order-automation.md) for timestamp handling, duplicate prevention and worker setup.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `order_id` | string | `ORD-93831` | Related order |
| `order_status` | string | `completed` | Required completion confirmation |
| `order_completed_at` | datetime | `2026-12-18T14:30:00+05:30` | Completion time; `delivered_at` is also accepted |
| `service_name` | string | `Delivery` | Service being reviewed |
| `transaction_date` | string | `2026-11-28` | Service/transaction date |
| `rating` | number/string | `4` | Existing numeric rating if collected |
| `feedback_topic` | string | `Delivery experience` | Question/topic |
| `feedback_channel` | string | `SMS survey` | Origin of feedback request |
| `branch_or_city` | string | `Pune West` | Service location |

## Example

```json
{
  "external_id": "feedback:ORD-93831:survey-1",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "city": "Pune",
  "source": "Survey Platform",
  "custom_fields": {
    "order_id": "ORD-93831",
    "order_status": "completed",
    "order_completed_at": "2026-12-18T14:30:00+05:30",
    "service_name": "Delivery",
    "transaction_date": "2026-11-28",
    "rating": 4,
    "feedback_topic": "Delivery experience",
    "feedback_channel": "SMS survey",
    "branch_or_city": "Pune West"
  }
}
```

Initial stage: `Pending Feedback`. Department stages: `Pending Feedback`, `Satisfied`, `Not Satisfied`, `Complaint Registered`, `Resolved`. Results return through the [shared callback](../crm-integration.md#receive-call-results).
