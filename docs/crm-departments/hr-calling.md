# HR Calling

Create an API key scoped to **HR Calling**. WorkIndia, Job Hai, Meta Lead Ads, website forms, and other hiring sources can use that key; identify each source in the request's `source` field.

## Fields

Common required fields are `name` and `phone`. Send `external_id` to make retries safe and to match the result callback to the applicant record.

| `custom_fields` name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `job_title` | string | `Customer Support Executive` | Role applied for |
| `experience_years` | number/string | `2` | Relevant experience |
| `preferred_shift` | string | `Day` | Candidate's shift preference |
| `preferred_location` | string | `Jaipur` | Preferred work location |
| `expected_salary` | number/string | `25000` | Expected monthly salary |
| `notice_period_days` | number/string | `15` | Availability |
| `education_level` | string | `Graduate` | Education level |
| `campaign_name` | string | `Jaipur Support Hiring` | Optional campaign attribution |

These are recommended names, not server-enforced required fields. If the Vozon script needs a value, send it under the exact name configured in the agent.

## Example

```json
{
  "external_id": "workindia:WI-84721",
  "name": "Asha Kumar",
  "phone": "+919876543210",
  "email": "asha@example.com",
  "city": "Jaipur",
  "source": "WorkIndia Data",
  "followup_consent": true,
  "do_not_call": false,
  "custom_fields": {
    "job_title": "Customer Support Executive",
    "experience_years": 2,
    "preferred_shift": "Day",
    "preferred_location": "Jaipur",
    "expected_salary": 25000,
    "notice_period_days": 15,
    "education_level": "Graduate",
    "campaign_name": "Jaipur Support Hiring"
  }
}
```

Initial stage: `Pending Call`. Department stages: `Pending Call`, `Call Received`, `Call Failed`, `Not Received`, `Interview Interested`, `Not Interested`, `Wrong Number`.

## Source handling

Use one field layout for WorkIndia, Job Hai, and Meta. Map each platform's name/phone/email/city fields to the common fields and map role/experience/shift to the `custom_fields` names above. Set `source` to `WorkIndia Data`, `Job Hai`, or `Meta Lead Ads`; namespace `external_id`, for example `jobhai:lead:84721`.

Results are sent to the configured shared CRM callback. See [the callback contract](../crm-integration.md#receive-call-results).
