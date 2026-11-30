# Parcel

Create an API key scoped to **Parcel**. Send order/delivery data from the order platform or client CRM. Use an order/event ID in `external_id` so platform retries do not create duplicate call jobs.

## Fields

Common required fields are recipient `name` and `phone`.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `order_id` | string | `ORD-93831` | Client order reference |
| `tracking_number` | string | `TRK-7812` | Shipment reference |
| `delivery_status` | string | `Delivery attempt failed` | Current status |
| `delivery_attempts` | number/string | `2` | Attempt count |
| `expected_delivery_date` | string | `2026-12-02` | Expected date, ISO format |
| `pickup_city` | string | `Mumbai` | Origin |
| `delivery_city` | string | `Pune` | Destination |
| `exception_reason` | string | `Customer unavailable` | Optional exception |

## Example

```json
{
  "external_id": "parcel:ORD-93831:TRK-7812",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "city": "Pune",
  "source": "Order Platform",
  "custom_fields": {
    "order_id": "ORD-93831",
    "tracking_number": "TRK-7812",
    "delivery_status": "Delivery attempt failed",
    "delivery_attempts": 2,
    "expected_delivery_date": "2026-12-02",
    "pickup_city": "Mumbai",
    "delivery_city": "Pune",
    "exception_reason": "Customer unavailable"
  }
}
```

Initial stage: `On the Way`. Department stages: `On the Way`, `Hold`, `RTO`, `Delivered`, `Order Cancelled`, `Other Problem`, `All Done`. Call results return through the [shared callback](../crm-integration.md#receive-call-results).
