# Field Payment

Create an API key scoped to **Field Payment**. Send collection/visit cases from the field-agent app or CRM. Use a stable payment/case ID in `external_id`.

## Fields

Common required fields are the contact's `name` and `phone`.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `account_reference` | string | `AC-204` | Customer/account ID |
| `invoice_id` | string | `INV-2891` | Invoice being collected |
| `amount_due` | number/string | `1250.50` | Amount due |
| `currency` | string | `INR` | Currency code |
| `due_date` | string | `2026-12-10` | Due date |
| `visit_address` | string | `12 MG Road, Pune` | Visit location |
| `field_agent_name` | string | `Neha` | Assigned agent |
| `payment_status` | string | `Pending` | Current status |
| `payment_reference` | string | `PAY-901` | Payment reference if already paid |

## Example

```json
{
  "external_id": "field-payment:INV-2891:visit-1",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "city": "Pune",
  "source": "Field Agent App",
  "custom_fields": {
    "account_reference": "AC-204",
    "invoice_id": "INV-2891",
    "amount_due": 1250.5,
    "currency": "INR",
    "due_date": "2026-12-10",
    "visit_address": "12 MG Road, Pune",
    "field_agent_name": "Neha",
    "payment_status": "Pending"
  }
}
```

Initial stage: `Pending Payment`. Department stages: `Pending Payment`, `Payment Received`, `Payment Failed`, `Disputed`. Results return through the [shared callback](../crm-integration.md#receive-call-results).
