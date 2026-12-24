# Denials View: Run Button and Database Flow

## Scope

This document describes the **Run** button in the Denials View, the data loaded to
build its rows, and the operations triggered by the click. The main implementation
is [`interface/reports/fqhc_denials_viewer.php`](../interface/reports/fqhc_denials_viewer.php);
denial-code resolution rules are in
[`src/Billing/DenialResolutionHint.php`](../src/Billing/DenialResolutionHint.php).

## End-to-end flow

```text
Open Denials View
    -> PHP reads denial, claim, billing, payer, and encounter data
    -> PHP computes row status/reason/action and renders row data attributes

Change filters or click Refresh
    -> GET reloads the filtered report
    -> page show POSTs reset_denial_viewer_status using the current filters
    -> matching PID/encounter/DOS groups are reset to Open (all pages)
       -> rows outside the current filters are preserved
    -> browser updates visible status cells from the saved response

Hard reload or reopen Denials Viewer
    -> POST reset_denial_viewer_status using the current page filters
    -> reset matching groups to Open and update visible status cells

Click Run
    -> POST action=update_denial_viewer_status with current filters and CSRF token
    -> PHP finds all matching rows (not just the current page)
    -> transaction replaces status rows for matching PID/encounter/DOS groups with Closed
       -> rows outside the current filters are preserved
    -> browser updates visible status cells from the saved response
    -> browser reveals precomputed details/hints
    -> browser collects rows whose Action is "Appeal" (deduplicated, maximum 100)
       -> if none: show "No rows ... No email was sent"
       -> otherwise: POST action=send_denial_appeal with row data and CSRF token
            -> PHP checks ACL and CSRF, validates/filter rows
            -> PHP renders the CO-29 or formal Twig email template
            -> MyMailer sends the email using configured mail transport
```

The status-save POST completes and commits before the browser attempts the
appeal-email POST. A mail/decryption error therefore does not roll back the
status update. Only status rows matching the submitted filters are replaced;
other rows in `denial_viewer_status` remain unchanged. The status table is
grouped by PID, encounter, and DOS.

Every Denials Viewer page show—including open/reopen, filter navigation, and
hard page reload—resets matching status groups to Open. The denial-status filter
itself is not used to choose reset targets; other active filters (denial code,
reason, action, search, and dates) are applied. CSV export does not reset statuses.

The row label **Submit Timely Filing Appeal** is displayed in the Reason column;
the email collector checks the separate Action value (`Appeal`). It does not
send email based on the Reason text alone. The CO-29 PDF link is also separate
from Run: clicking it performs a read-only request and returns a PDF.

## Tables used by the Denials View

The report builds its grid from two sources combined with `UNION ALL`: posted
adjustment/payment records and claim-process records. Supporting tables add
patient, encounter, payer, provider, timely-filing, and eligibility context.

| Table | Use in the view |
|---|---|
| `ar_activity` | Posted ERA/payment/adjustment lines; denial/reason codes, adjustment and payment amounts, payer claim number, payer type, and payment session reference. It is also used to calculate prior payments/adjustments and to look up original-encounter balances. |
| `claims` | Claim versions and claim-process records; denial/process code, claim status, payer, version, bill/process timestamps, and whether a billing process was marked complete. Used for submission dates, resubmission checks, and the claim half of the grid. |
| `billing` | Service lines and billing values (procedure, modifier, fee, units, provider, payer, process code); joined to claim records and used to calculate billed amounts and match original encounters. |
| `ar_session` | Connects `ar_activity` rows to their payment session and payer; its `reference` column stores the check/EOB reference used in the PDF. |
| `patient_data` | Patient identity/display data; used to label rows and find coverage. The PDF uses the external patient account (`pubpid`) when present, otherwise the patient ID. |
| `form_encounter` | Encounter date of service, provider, facility, and billing note. |
| `facility` | Facility name, phone, and fax for appeal context. |
| `users` | Rendering provider name and NPI. |
| `insurance_companies` | Payer name for claim/session and original-encounter information. |
| `insurance_data` | Patient coverage records, plan/member details, policy dates, and primary-payer lookup. |
| `insurance_timely_filing` | Payer filing-limit text used in CO-29 details and the timely-filing status calculation. |
| `eligibility_verification` | Latest verification metadata used for CO-27 eligibility context. |
| `benefit_eligibility` | Coverage response/status and start/end dates used for CO-27 eligibility context. |
| `x12_partners` | Clearinghouse name for the separate timely-filing PDF. It is not queried by the Run click. |

### Conditional non-table source

For service-level RARC hints, the report can read the EDI 835 index and matching
ERA files through the existing `f835` EDI-history configuration. That is a
filesystem/CSV lookup, not another database table. Parsing is handled by
[`src/Billing/EraRemarkResolver.php`](../src/Billing/EraRemarkResolver.php).

## What the database work does before Run

1. The report constructs an `ar_activity` query for posted adjustment/denial rows
   and a `claims` + `billing` query for denied claim-process rows.
2. Both result sets are combined, joined to `insurance_timely_filing`, filtered
   by selected code/search/date values, sorted, summarized, and paginated.
3. If Status, Reason, or Action filters are selected, the report calculates
   resolution state while filtering the rows. Relevant calculations include:
   - denial-code rules from `DenialResolutionHint`;
   - CO-18 original-encounter matching and balances using
     `form_encounter`, `billing`, `claims`, `insurance_companies`, and
     `ar_activity`;
   - CO-29 DOS/submission-date comparison against `insurance_timely_filing`;
   - CO-27 eligibility context using `insurance_data`,
     `eligibility_verification`, and `benefit_eligibility`;
   - CO-22 primary-payer context using `insurance_data` and
     `insurance_companies`.
4. The resulting status, reason, action, patient/payer details, and appeal fields
   are rendered into the HTML row. Run does not recalculate them by calling a
   separate database endpoint.

## Run button and email details

- The browser saves filtered encounter statuses as Closed before revealing
  pre-rendered status/reason/action and hint content, then hides the Run button.
- It selects only rows whose `data-appeal-action` equals `Appeal`, ignores rows
  without a denial code, removes duplicates, and caps the payload at 100 rows.
- The POST endpoint in the same PHP file checks the account ACL and CSRF token,
  then accepts only valid rows still marked `Appeal` and matching the selected
  denial code (when one is selected).
- CO-29 uses `templates/emails/billing/denial-appeal-co29.*.twig`; other denial
  codes use `templates/emails/billing/denial-appeal-formal.*.twig`.
- The sender/recipient are set in the PHP handler; mail transport is handled by
  OpenEMR's mail configuration. The handler sends the message but does not save
  an appeal row or change the status update already committed by the preceding
  request.

## Timely Filing PDF

The **View Timely Filing PDF** link is rendered only for the row that displays
**Submit Timely Filing Appeal**. It is a separate, CSRF-protected, read-only
request. It reads the claim, patient account, date of service, payer, clearinghouse,
filing limit, and the relevant payment session's `ar_session.reference`, then
generates a PDF response. The session is associated with the encounter through
`ar_activity.session_id`, matched by patient and encounter. A payer/type match
is preferred when available; if those values differ, the latest nonempty
reference on a session linked to that encounter is used. It does not persist the
PDF or update claim state.

The current schema does not provide a confirmed acceptance date in the data used
by this report, so the PDF shows **Not recorded** for that field. The PDF's
**Filing Status** is currently **Accepted** based on manual confirmation; the
document notes that the acknowledgement source and date are not recorded in
OpenEMR. For encounter 1512508, **Claim Created Date** is displayed as
2025-01-12 per user confirmation; this is a PDF-only override and does not
change the stored `claims.bill_time`. A payer or clearinghouse 999/277CA
acknowledgement with an acceptance timestamp and reference/control number would
be needed to populate those values from the database; a claim generation or
transmission timestamp is not equivalent to payer acceptance.
