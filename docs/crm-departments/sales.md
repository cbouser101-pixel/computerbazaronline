# Sales

Create an API key scoped to **Sales**. Meta, website, partner, and other sales sources can share the same API key and payload layout. Set `source` per lead and namespace each platform ID in `external_id`.

## Fields

Common required fields are `name` and `phone`.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `product_id` | string | `PROD-41` | Product/service ID |
| `product_name` | string | `Home Internet 100 Mbps` | Product/service |
| `interest_category` | string | `New connection` | What the lead asked about |
| `quoted_amount` | number/string | `799` | Quote amount |
| `currency` | string | `INR` | Currency code |
| `preferred_contact_time` | string | `18:00-20:00` | Contact window |
| `campaign_reference` | string | `META-CMP-7` | Marketing campaign ID/name |
| `sales_region` | string | `Pune West` | Sales territory |

## Example

```json
{
  "external_id": "meta:lead:18392001",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "email": "ravi@example.com",
  "city": "Pune",
  "source": "Meta Lead Ads",
  "followup_consent": true,
  "custom_fields": {
    "product_id": "PROD-41",
    "product_name": "Home Internet 100 Mbps",
    "interest_category": "New connection",
    "quoted_amount": 799,
    "currency": "INR",
    "preferred_contact_time": "18:00-20:00",
    "campaign_reference": "META-CMP-7",
    "sales_region": "Pune West"
  }
}
```

Initial stage: `Lead Pending`. Department stages: `Lead Pending`, `Contacted`, `Follow-up`, `Order Done`, `Final Customer`, `Not Interested`, `Wrong Number`. Results return through the [shared callback](../crm-integration.md#receive-call-results).
