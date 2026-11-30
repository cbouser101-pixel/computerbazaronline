# Accounts

Create an API key scoped to **Accounts**. Send account/payment cases from the client's billing system or CRM. `external_id` should be a stable invoice/case ID.

## Fields

Common required fields are the account contact's `name` and `phone`.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `account_reference` | string | `AC-204` | Account/customer reference |
| `invoice_id` | string | `INV-2891` | Invoice identifier |
| `amount_due` | number/string | `1250.50` | Amount to discuss |
| `currency` | string | `INR` | Currency code |
| `due_date` | string | `2026-12-10` | Due date, ISO format |
| `payment_status` | string | `Pending` | Current status |
| `payment_reference` | string | `PAY-901` | Existing payment/reference ID |
| `case_type` | string | `Payment reminder` | Payment/refund/reconciliation case |

## Example

```json
{
  "external_id": "accounts:INV-2891",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "email": "ravi@example.com",
  "city": "Pune",
  "source": "Client ERP",
  "custom_fields": {
    "account_reference": "AC-204",
    "invoice_id": "INV-2891",
    "amount_due": 1250.5,
    "currency": "INR",
    "due_date": "2026-12-10",
    "payment_status": "Pending",
    "payment_reference": "PAY-901",
    "case_type": "Payment reminder"
  }
}
```

Initial stage: `Payment Pending`. Department stages: `Payment Pending`, `Payment Received`, `Payment Failed`, `Refund Pending`, `Reconciled`. Call results return through the [shared callback](../crm-integration.md#receive-call-results).
