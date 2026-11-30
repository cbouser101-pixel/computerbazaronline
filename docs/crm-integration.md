# Client CRM Integration

This integration lets a client CRM send leads to LeadOps and receive the final call result back.

WorkIndia, Job Hai, Meta Lead Ads, and similar platforms are **sources**, not departments. Use one API key per LeadOps department; send the source name on each lead. Map each source's differently named fields into the same department payload. The department-specific field sets and examples are in [Department Integration Pages](crm-departments/README.md).

## Setup

1. In **Settings → Create Ingestion API Key**, create a key for each department workflow, for example `HR Calling` or `Parcel`. Set its default source as a fallback.
2. Give each key only to the client's server-side developer. Do not put the key in browser code.
3. Configure the target CRM's HTTPS callback URL and a random shared secret in the server `.env`:

   ```dotenv
   CRM_RESULT_WEBHOOK_URL=https://client.example.com/integrations/leadops/call-result
   CRM_RESULT_WEBHOOK_SECRET=use-a-long-random-secret
   ```

4. Keep the LeadOps worker running. It dispatches queued calls and retries CRM callback delivery.

The key's department is authoritative. The `source` payload field records the lead channel (`WorkIndia Data`, `Meta Lead Ads`, `Job Hai`, etc.); if omitted, LeadOps uses that key's default source. The current built-in HR department is `HR Calling`; a distinct `HR Letter` department should only be added if it needs a separate calling workflow.

## Send a lead

`POST https://YOUR-LEADOPS-HOST/api/v1/leads`

Headers:

```http
Authorization: Bearer YOUR_API_KEY
Content-Type: application/json
Accept: application/json
```

Common fields:

| Field | Required | Meaning |
| --- | --- | --- |
| `external_id` | Required for result callbacks | Stable lead ID from the client's CRM; also makes retries idempotent. |
| `name` | Yes | Contact name, up to 120 characters. |
| `phone` | Yes | Local 10-digit or international E.164 phone. |
| `email` | No | Contact email. |
| `city` | No | City/location. |
| `source` | No | Channel/source label, up to 50 characters. The API key's default source is used if omitted. |
| `followup_consent` | No | Boolean. Defaults to `false`. |
| `do_not_call` | No | Boolean. If `true`, the lead is saved but no call is queued. |
| `custom_fields` | No | Up to 50 named scalar values, total JSON size up to 8 KB. |

Department comes from the API key. `source` may be sent per lead. `custom_fields` carries workflow-specific values and is also passed to the Vozon agent as `metadata.customFields`; configure the agent to use the same field names.

### HR / job lead example

```json
{
  "external_id": "jobhai:lead:84721",
  "name": "Asha Kumar",
  "phone": "+919876543210",
  "email": "asha@example.com",
  "city": "Jaipur",
  "source": "Job Hai",
  "followup_consent": true,
  "custom_fields": {
    "job_title": "Customer Support Executive",
    "experience_years": 2,
    "preferred_shift": "Day",
    "work_location": "Jaipur"
  }
}
```

Use a key bound to `HR Calling` and a source such as `Job Hai` or `WorkIndia Data`.

### Parcel example

```json
{
  "external_id": "orders:parcel:ORD-93831",
  "name": "Ravi Singh",
  "phone": "+919812345678",
  "city": "Pune",
  "source": "Client CRM",
  "custom_fields": {
    "order_id": "ORD-93831",
    "tracking_number": "TRK-7812",
    "delivery_status": "Delivery attempt failed",
    "attempt_count": 2
  }
}
```

Use a key bound to the `Parcel` department. Keep custom field names stable between the CRM and the Vozon agent configuration.

Successful response:

```json
{
  "success": true,
  "lead_id": 123,
  "external_id": "jobhai:lead:84721",
  "deduplicated": false,
  "department": "HR Calling",
  "source": "Job Hai",
  "automatic_call_status": "queued",
  "do_not_call": false
}
```

`queued` means LeadOps accepted the lead for dispatch. The worker places the call when the department is enabled, an active Vozon agent is assigned, and the configured calling window allows it. A repeated `external_id` on the same API key returns the existing lead and does not queue another call.

## Receive call results

When Vozon reports a terminal call result, LeadOps updates its lead record and sends a `POST` to `CRM_RESULT_WEBHOOK_URL`. Events are retried with backoff after network errors or non-2xx responses; the client should still process `X-LeadOps-Event-Id` idempotently.

Example event:

```json
{
  "event": "lead.call_result.updated",
  "external_id": "jobhai:lead:84721",
  "leadops_lead_id": 123,
  "department": "HR Calling",
  "source": "Job Hai",
  "call_status": "Interview Interested",
  "department_stage": "Interview Pending",
  "provider_call_id": "vozon-call-id",
  "call_duration_seconds": 94,
  "updated_at": "2026-11-29 12:30:00"
}
```

Verify the raw request body using HMAC-SHA256 and the shared secret:

```text
expected = hex(hmac_sha256(raw_body, CRM_RESULT_WEBHOOK_SECRET))
X-LeadOps-Signature: sha256=<expected>
```

Use `external_id` to update the matching client CRM record. The callback contains result/status fields, not the transcript or recording. Supported call outcomes include `Call Received`, `Not Received`, `Wrong Number`, `Call Failed`, `Interview Interested`, and `Not Interested`.
