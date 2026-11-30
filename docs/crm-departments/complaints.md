# Complaints

Create an API key scoped to **Complaints**. Send support cases from the ticketing platform or CRM. Use the ticket ID in `external_id` so retries update the same case.

## Fields

Common required fields are the customer's `name` and `phone`.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `complaint_id` | string | `TCK-5821` | Support ticket ID |
| `issue_category` | string | `Late delivery` | Complaint type |
| `priority` | string | `High` | Ticket urgency |
| `created_at` | string | `2026-11-29T10:30:00+05:30` | Ticket creation time |
| `target_resolution_date` | string | `2026-12-01` | Requested resolution date |
| `ticket_status` | string | `Open` | Current ticket status |
| `issue_summary` | string | `Package arrived damaged` | Short issue description |
| `order_or_reference_id` | string | `ORD-93831` | Related order/account |

## Example

```json
{
  "external_id": "support:TCK-5821",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "email": "ravi@example.com",
  "city": "Pune",
  "source": "Support CRM",
  "custom_fields": {
    "complaint_id": "TCK-5821",
    "issue_category": "Late delivery",
    "priority": "High",
    "created_at": "2026-11-29T10:30:00+05:30",
    "target_resolution_date": "2026-12-01",
    "ticket_status": "Open",
    "issue_summary": "Package arrived damaged",
    "order_or_reference_id": "ORD-93831"
  }
}
```

Initial stage: `Open`. Department stages: `Open`, `In Progress`, `Waiting for Customer`, `Resolved`, `Escalated`. Results return through the [shared callback](../crm-integration.md#receive-call-results).
