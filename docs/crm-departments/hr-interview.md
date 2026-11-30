# HR Interview

Create an API key scoped to **HR Interview** for interview confirmations, reminders, or schedule changes. Use `external_id` to match the applicant/interview record.

## Fields

Common required fields are `name` and `phone`. Recommended `custom_fields`:

| Name | Type | Example | Purpose |
| --- | --- | --- | --- |
| `candidate_id` | string | `CAND-1042` | Applicant ID |
| `job_title` | string | `Operations Associate` | Role |
| `interview_date` | string | `2026-12-05` | Date, ISO `YYYY-MM-DD` |
| `interview_time` | string | `14:30` | Local time, Asia/Kolkata |
| `interview_mode` | string | `Phone` | Phone/video/in-person |
| `interviewer_name` | string | `Neha` | Interview contact |
| `interview_location` | string | `Jaipur Office` | In-person location |
| `meeting_url` | string | `https://meet.example/...` | Video meeting link if applicable |

The example fields are optional to the API. Your client-side adapter should require the fields needed for that interview type and the Vozon agent should use matching names.

## Example

```json
{
  "external_id": "hr-interview:CAND-1042:2026-12-05",
  "name": "Asha Kumar",
  "phone": "+919876543210",
  "email": "asha@example.com",
  "city": "Jaipur",
  "source": "HR Calling",
  "custom_fields": {
    "candidate_id": "CAND-1042",
    "job_title": "Operations Associate",
    "interview_date": "2026-12-05",
    "interview_time": "14:30",
    "interview_mode": "Phone",
    "interviewer_name": "Neha",
    "interview_location": "Jaipur Office"
  }
}
```

Initial stage: `Interview Pending`. Department stages: `Interview Pending`, `Today Final Confirmed`, `Cancelled`, `Old Pending Interview`, `Next Follow-up Interview`. Results return through the [shared callback](../crm-integration.md#receive-call-results).
