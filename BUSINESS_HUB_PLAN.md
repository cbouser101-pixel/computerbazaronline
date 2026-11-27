# Department Business Hub

## Requirements taken from the client sheet

- Department workspaces for HR Calling, HR Interview, Parcel, Accounts, Sales, Field Payment, Feedback, and Complaints.
- Department contact totals, call outcomes, stage filters, and today/total views.
- Department-specific call windows and Vozon agent assignments.
- Select contacts from a filtered directory, open a campaign with those contacts already loaded, configure it, and explicitly launch calls.
- Interview confirmation, cancellation, pending, and follow-up tracking.
- Excel/CSV intake and WhatsApp contact access.

## Implemented in this build

- The eight departments are seeded into the database and shown as separate sidebar links. Each opens its own contact workspace.
- Contacts have department and department-stage fields. Existing Vozon contacts are assigned to HR Calling; interested candidates now route to HR Interview and create interview records.
- Manual and CSV contact intake can set a department. A CSV `Department` column overrides the upload default when it matches a configured department.
- Department pages include outcome cards, stage filters, editable workflow stages, department handoff, WhatsApp chat links, and checkbox selection.
- A selection opens the campaign wizard with the selected real contacts preloaded. Creating the campaign then opens its launch confirmation with the department agent preselected.
- Department Setup saves calling windows and live-agent assignments. Campaign launch checks the configured India-time call window and accepts only Live agents.
- The dashboard includes a department overview. Historical call data was synced from both Vozon agents and categorized; no sample contacts were added to the upload template.

## Remaining integrations

- CRM/lead-ad source webhooks need the customer’s endpoint credentials and field mapping before they can ingest new leads automatically.
- WhatsApp currently opens a chat link; automated WhatsApp messaging needs a WhatsApp Business provider and credentials.
- Campaigns launch immediately for the selected batch. Scheduled background dialing and automatic retries need a persistent worker/cron process; this local PHP server does not currently run one.
- Accounts and payment tracking are department stages only. A financial ledger requires the client’s payment fields, transaction source, and reconciliation rules.
