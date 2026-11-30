# Department CRM Integration Pages

Use these pages as the developer handoff for each LeadOps department. They all use the shared endpoint, authentication, common fields, response, and signed result callback described in [CRM Integration](../crm-integration.md).

## Recommended routing

Create one API key per department, not per lead source. The key pins the department. For multiple sources entering the same department, use the same endpoint and key, set `source` on each request, and map each platform's fields to the same department-specific `custom_fields` names.

| LeadOps department | Key department | Example sources | Initial stage |
| --- | --- | --- | --- |
| [HR Calling](hr-calling.md) | `HR Calling` | `WorkIndia Data`, `Job Hai`, `Meta Lead Ads` | `Pending Call` |
| [HR Interview](hr-interview.md) | `HR Interview` | `HR Calling`, `Client CRM` | `Interview Pending` |
| [Parcel](parcel.md) | `Parcel` | `Client CRM`, `Shopify`, `Order Platform` | `On the Way` |
| [Accounts](accounts.md) | `Accounts` | `Client ERP`, `Billing CRM` | `Payment Pending` |
| [Sales](sales.md) | `Sales` | `Meta Lead Ads`, `Website`, `Job Hai` | `Lead Pending` |
| [Field Payment](field-payment.md) | `Field Payment` | `Field Agent App`, `Client CRM` | `Pending Payment` |
| [Feedback](feedback.md) | `Feedback` | `Survey`, `Client CRM` | `Pending Feedback` |
| [Complaints](complaints.md) | `Complaints` | `Support CRM`, `Client CRM` | `Open` |

Example source names are labels for attribution; use the actual source names agreed with the client. For stable deduplication and callback matching, namespace IDs from different source systems, such as `workindia:123`, `jobhai:456`, and `meta:789`.

## Shared request rules

- `POST /api/v1/leads` with `Authorization: Bearer <API_KEY>` and JSON content type.
- Required core fields: `name`, `phone`. Use an E.164 phone when possible, such as `+919876543210`.
- `external_id` should be sent for idempotent retries and is required to map callback results back to the client CRM.
- Optional common fields: `email`, `city`, `source`, `followup_consent`, and `do_not_call`.
- Put department-specific values in `custom_fields`. Use stable snake_case names, no more than 50 scalar fields and 8 KB total.
- Custom field names are passed to the Vozon agent in `metadata.customFields`. Configure the agent with the same names. The server accepts custom names but does not enforce the example department schema.
- Do not send `call_status`, `department_stage`, or `provider_call_id` as lead input. LeadOps sets those as call results and returns them in the callback.

## Source field mapping example: HR leads

Different source APIs often call the same field by different names. Normalize before posting to LeadOps:

| Source field | LeadOps field |
| --- | --- |
| WorkIndia `applicationId` / Job Hai `lead_id` / Meta `id` | `external_id` with a source prefix |
| `candidateName` / `full_name` / `name` | `name` |
| `mobile` / `phone_number` / `phone` | `phone` |
| `emailAddress` / `email` | `email` |
| `currentCity` / `city` | `city` |
| Job/role/position field | `custom_fields.job_title` |
| Experience field | `custom_fields.experience_years` |

Example IDs: `workindia:WI-84721`, `jobhai:JB-29420`, `meta:18392001`. Keep the source value separately in `source`; do not encode the source name into `name` or other user fields.
