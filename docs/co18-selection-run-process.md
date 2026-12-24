# CO-18 Selection and Run Click Process

## Purpose

This document explains the complete code path for selecting **CO-18** in the
Denials Viewer and then clicking **Run**. It covers:

- dropdown selection;
- GET request and CSRF validation;
- SQL filtering and row loading;
- CO-18 duplicate/resubmission calculation;
- status, reason, action, and hint rendering;
- the Run button browser behavior;
- appeal-email collection and POST handling;
- database and email side effects.

The primary implementation is
[`interface/reports/fqhc_denials_viewer.php`](../interface/reports/fqhc_denials_viewer.php).
The reusable CO-18 resolution rules are in
[`src/Billing/DenialResolutionHint.php`](../src/Billing/DenialResolutionHint.php).

## Table of Contents

1. [Selecting CO-18](#1-selecting-co-18)
2. [PHP reads the selected filter](#2-php-reads-the-selected-filter)
3. [ACL and session checks](#3-acl-and-session-checks)
4. [CO-18 filter options](#4-co-18-filter-options)
5. [SQL filtering for CO-18](#5-sql-filtering-for-co-18)
6. [CO-18 duplicate versus resubmission](#6-co-18-duplicate-versus-resubmission)
7. [Status, reason, and action logic](#7-co-18-status-reason-and-action-logic)
8. [Resolution filters](#8-resolution-filters)
9. [Row rendering before Run](#9-row-rendering-before-run)
10. [What happens when Run is clicked](#10-what-happens-when-run-is-clicked)
11. [Appeal-row collection](#11-appeal-row-collection)
12. [Appeal POST request](#12-appeal-post-request)
13. [PHP appeal handler](#13-php-appeal-handler)
14. [CO-18 email rendering](#14-co-18-email-rendering)
15. [Mail sending](#15-mail-sending)
16. [Database writes](#16-database-writes)
17. [Complete flow summary](#17-complete-flow-summary)
18. [Related tests](#18-related-tests)

## 1. Selecting CO-18

The filter form is rendered in `fqhc_denials_viewer.php`.

Relevant form code:

```php
<form method="get" action="<?php echo attr($reportScript); ?>">
    <select id="denial_code" name="denial_code"
            onchange="fqhcResetResolutionFilters(this)">
        <option value="CO-18">CO-18 - Exact duplicate claim/service</option>
    </select>
</form>
```

The actual dropdown options are built by:

- `$denialCodes = ['CO-16', 'CO-18', 'CO-22 / PR-22', 'CO-27', 'CO-29'];`
- each `$code` is rendered as an `<option>`.
- `fqhcDenialLabel()` adds the OpenEMR claim-adjustment reason description.

For CO-18, `onchange="fqhcResetResolutionFilters(this)"` first clears:

- `denial_status`;
- `denial_reason`;
- `denial_action`.

It then submits the GET form. The browser therefore changes the URL with parameters
such as:

```text
fqhc_denials_viewer.php
  ?denial_code=CO-18
  &denial_status=
  &denial_reason=
  &denial_action=
  &csrf_token_form=<token>
```

Selecting CO-18 does not execute the Run button and does not send an email.

## 2. PHP reads the selected filter

At the start of `fqhc_denials_viewer.php`, PHP reads the query parameters:

```php
$selectedCode = trim((string)$_GET['denial_code']);
$selectedDenialStatus = trim((string)($_GET['denial_status'] ?? ''));
$selectedDenialReason = trim((string)($_GET['denial_reason'] ?? ''));
$selectedDenialAction = trim((string)($_GET['denial_action'] ?? ''));
```

When a nonempty denial code is present, the page validates the GET CSRF token:

```php
if ($denialCodeParamProvided
    && $selectedCode !== ''
    && !CsrfUtils::verifyCsrfToken($csrfToken, session: $session)
) {
    CsrfUtils::csrfNotVerified();
}
```

Failed CSRF validation stops the request.

## 3. ACL and session checks

Before querying data, the page requires one of these accounting report ACL
permissions:

- `acct/rep`;
- `acct/rep_a`.

If neither permission exists, `AccessDeniedHelper::denyWithTemplate()` returns the
access-denied page. The active session is loaded before CSRF and data processing.

## 4. CO-18 filter options

`DenialResolutionHint::reasonsForCode('CO-18')` returns:

```php
['Duplicate', 'ReSubmission']
```

`DenialResolutionHint::actionsForCode('CO-18')` returns:

```php
['Appeal', 'Writeoff']
```

`DenialResolutionHint::statusesForCode('CO-18')` returns:

```php
['Open', 'Closed']
```

Because the status dropdown can show `Manual`, which is a separate UI filter
option, the effective filter choices are:

- `Open`;
- `Closed`;
- `Manual`.

Changing the denial code clears previously selected status/reason/action values,
preventing a reason or action from another denial code from being reused.

## 5. SQL filtering for CO-18

The report combines two row sources with `UNION ALL`:

1. posted `ar_activity` adjustment/payment records;
2. current claim-process records from `claims` joined to `billing`.

For activity rows, CO-18 can match when the `ar_activity.reason_code` is `CO-18`,
the raw code is `18`, or the memo-like text contains `CO-18`.

For claim rows, the report searches the latest claim version's
`process_file` or `billing.process_file` using CO-18/18 patterns.

CO-18 is not one unrestricted text match. The report normalizes and matches:

- `CO-18`;
- `18`;
- underscore/hyphen variants;
- text containing `CO-18`.

The combined SQL is additionally wrapped with:

```sql
LEFT JOIN insurance_timely_filing AS timely_filing
ON timely_filing.insurance_company_id = denial_rows.payer_company_id
```

Six fixed CO-18 demo encounters are excluded from the final combined result:

```text
440998, 457322, 444905, 786834, 414348, 704545
```

These exclusions apply only when the row also matches CO-18 or raw code `18`.
The final CO-18 rows are sorted and paginated after resolution filters are applied.

### Tables read during report preparation

| Table | CO-18 use |
|---|---|
| `ar_activity` | ERA/payment/adjustment lines, denial code, reason code, memo, payment amount, adjustment amount, claim reference, and session link |
| `claims` | Latest claim version, status, payer, process code, bill process, bill time, and submission context |
| `billing` | Patient encounter, CPT/HCPCS, modifier, units, fee, payer/process code, and rendered provider |
| `form_encounter` | Encounter date of service and encounter-to-patient relationship |
| `patient_data` | Patient name, account/member identity, and display fields |
| `insurance_companies` | Payer name and company identity |
| `insurance_data` | Member ID and coverage context |
| `ar_session` | Payment session and claim-payment context |
| `insurance_timely_filing` | Payer filing-limit context joined to the final row |
| `facility` and `users` | Facility/provider contact details, name, and rendering NPI |

## 6. CO-18 duplicate versus resubmission

For every CO-18 row, PHP calls:

```php
fqhcDenialRowResolutionState($row)
```

It first normalizes the denial code with `fqhcExtractDenialCode()`.

The code is considered duplicate denial when the result is:

- `CO-18`;
- `18`.

### Claim-version detection

The row must contain:

- a current claim version greater than zero;
- a prior submitted claim version greater than zero.

This means both values must exist before the row can be classified as a
same-encounter resubmission.

### Original-encounter lookup

When needed, `fqhcOriginalEncounterMatches()` searches for an earlier or distinct
encounter for the same patient where:

- the date of service matches;
- the procedure code type matches;
- the CPT/HCPCS code matches;
- the modifier matches;
- the encounter ID is different;
- the payer is known.

The lookup reads:

- `form_encounter`;
- `billing`;
- `claims`;
- `insurance_companies`;
- `ar_activity`.

It calculates for each earlier encounter:

```text
remaining balance =
    charge
    - posted payments
    - adjustments/writeoffs
```

The lookup considers an original encounter settled when its charge is greater
than zero and the remaining balance is `<= 0.005`.

### Classification result

There are two important classifications:

| Situation | CO-18 reason |
|---|---|
| Original claim versions exist, but no matching earlier encounter with the same patient/DOS/code/modifier is found | `ReSubmission` |
| A matching earlier encounter exists, or no prior-submission state proves resubmission | `Duplicate` |

The exact same-encounter hint is:

```text
Exact same encounter resubmission: verify the prior claim payer status
(276/277) before taking action; do not submit again until its status is
confirmed.
```

This hint is not a database update. It tells billing staff to verify payer status.

## 7. CO-18 status, reason, and action logic

`DenialResolutionHint::resolutionForRow()` uses four inputs:

```php
[
    'code',
    'isSameEncounterResubmission',
    'insurancePaid',
    'writeoffDone',
]
```

For CO-18:

```php
'status' => $writeoffDone ? 'Closed' : 'Open'
'reason' => $isSameEncounterResubmission ? 'ReSubmission' : 'Duplicate'
'action' => $writeoffDone
    ? 'Appeal'
    : ($insurancePaid ? 'Writeoff' : 'Appeal')
```

The resulting combinations are:

| Prior resubmission | Insurance paid | Writeoff already present | Status | Reason | Action |
|---|---:|---:|---|---|---|
| No | No | No | Open | Duplicate | Appeal |
| No | Yes | No | Open | Duplicate | Writeoff |
| Yes | No | No | Open | ReSubmission | Appeal |
| Yes | Yes | No | Open | ReSubmission | Writeoff |
| Any | Yes/No | Yes | Closed | Duplicate/ReSubmission | Appeal |

`insurancePaid` is true when either:

- `ar_activity.pay_amount > 0`;
- a writeoff/adjustment is already present;
- an original encounter matching the claim is fully settled.

`writeoffDone` is true when a nonzero `adj_amount` is found.

## 8. Resolution filters

After PHP calculates each row's state, optional status/reason/action filters are
matched against it.

The filter logic is:

```php
($status === '' || statusMatchesFilter(status, statusFilter))
&& ($reason === '' || resolution.reason === reason)
&& ($action === '' || resolution.action === action)
```

For status:

- `Open` means nonclosed;
- `Closed` means `Closed`, `Resolved`, `Payment Received`, or
  `Adjusted/Write-Off`;
- `Manual` means exactly `Manual`;
- no status filter means all rows.

When status/reason/action filters are selected, SQL loads candidates and PHP
filters the calculated resolution values. This is necessary because many values
depend on original-encounter and claim balances, not only the stored denial code.

## 9. Row rendering before Run

The report renders calculated state into every `<tr>`, even though many values
use `d-none` before the Run button is clicked.

For CO-18, the table writes row data attributes including:

```text
data-appeal-denial=CO-18
data-appeal-action=Appeal|Writeoff
data-appeal-patient-name=...
data-appeal-member-id=...
data-appeal-payer-name=...
data-appeal-claim-number=...
data-appeal-dos=...
data-appeal-submission-date=...
data-appeal-provider-name=...
data-appeal-billed-amount=...
data-appeal-facility-name=...
data-appeal-contact-phone=...
data-appeal-contact-fax=...
data-appeal-provider-npi=...
```

These attributes are precomputed from PHP/database values. Run does not rerun SQL
to calculate them.

## 10. What happens when Run is clicked

The browser finds `#fqhc-run-denial-hints` and attaches a `click` listener.

The click sequence is:

1. Return immediately if the button is already disabled.
2. Disable the button.
3. Show the page loader.
4. Wait 4000 ms.
5. Reveal precomputed `.fqhc-co18-calculated-value` elements.
6. Hide the demo/initial CO-18 values.
7. Reveal status, hint, reason, and action values.
8. Hide the Run button.
9. Hide the loader.
10. Collect all rows whose action is `Appeal`.
11. Send a POST request if eligible appeal rows exist.

The 4000 ms delay is browser-side UI behavior only.

The click reveals or switches:

- status;
- reason;
- action;
- writeoff amount;
- payment proof links;
- original encounter details;
- CO-18 resubmission details;
- general hint content.

For CO-18, the initial display can show `Open`, but the post-Run calculated value
can replace it with `Closed` when writeoff/adjustment is already recorded.

## 11. Appeal-row collection

The Run JavaScript scans `table tbody tr`.

Only a row is eligible when:

- it has at least 17 table cells;
- `data-appeal-denial` is present;
- `data-appeal-action` is exactly `Appeal`, case-insensitively.

Rows with `Writeoff` are not added to the email payload.

Duplicate appeal rows are removed using:

```text
claim number or patient-name|DOS
+ '|'
+ denial code
```

The payload is capped at 100 rows.

If no appeal rows exist, the browser appends:

```text
No rows with Action "Appeal" were found. No email was sent.
```

It does not issue a POST in this case.

## 12. Appeal POST request

If eligible rows exist, browser JavaScript sends:

```http
POST /interface/reports/fqhc_denials_viewer.php
Content-Type: application/x-www-form-urlencoded;charset=UTF-8
```

The form fields are:

- `action=send_denial_appeal`;
- `csrf_token_form=<token>`;
- `denial_code=<selected denial code>`;
- `appeals=<JSON array>`;

The request uses `credentials: 'same-origin'` so the existing login session is
included.

## 13. PHP appeal handler

The POST handler in the same PHP file starts with:

```php
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
```

It then:

1. decodes the `appeals` JSON;
2. limits processing to the first 100 entries;
3. ignores malformed rows;
4. ignores rows that are not action `Appeal`;
5. normalizes their denial code;
6. rejects an entry if its denial code differs from the selected code;
7. strips control characters and trims text values;
8. validates `timeliness` as `within`, `outside`, or `unknown`.

For CO-18 selected on the page, the code filter is `CO-18`.

The handler does not trust the browser action alone. It rejects posted entries
unless:

- `resolution_action=Appeal`;
- `denial_code` matches the selected page code;
- the entry is valid and within the 100-row limit.

## 14. CO-18 email rendering

CO-18 uses the formal appeal templates:

- `templates/emails/billing/denial-appeal-formal.html.twig`;
- `templates/emails/billing/denial-appeal-formal.text.twig`.

CO-29 uses separate CO-29 templates. CO-18 does not use the CO-29 PDF or
timely-filing templates.

For CO-18, the Twig template includes:

```text
The claim or service may have been treated as a duplicate.
Please compare it with any prior submission for the same date of service
and service, and verify the prior claim's receipt and adjudication status.
We request reconsideration if this claim is distinct or the prior
submission was not resolved.
```

The template includes patient/member, claim, DOS, payer, provider, billed amount,
facility, and provider contact fields supplied in the POST payload.

The sender and recipient are currently hard-coded in the PHP handler:

```text
sender: khyatipleverlumesolutions@gmail.com
recipient: khyatipleverlumesolutions@gmail.com
```

The email subject is:

```text
RE: FORMAL APPEAL - CLAIM DENIAL CO-18
```

## 15. Mail sending

The handler creates `MyMailer(true)`, sets HTML and text bodies, and calls
`send()`.

Success JSON:

```json
{"success":true,"message":"Appeal email sent successfully."}
```

Failure JSON:

```json
{"success":false,"message":"Appeal email could not be sent. ..."}
```

The browser displays the returned JSON in a Bootstrap success or danger alert.

## 16. Database writes

Selecting CO-18, loading the report, clicking Run, and sending the appeal email
does **not** execute `INSERT`, `UPDATE`, or `DELETE` for:

- denial status;
- denial reason;
- denial action;
- writeoff state;
- claim status;
- claim resubmission state;
- appeal history.

The writeoff value and status are derived from existing `ar_activity.adj_amount`
and payment/claim data.

The displayed status/reason/action changes are browser UI state plus PHP-rendered
calculated values. They are not persisted when Run is clicked.

The only external side effect of the CO-18 Run action is sending an email.

## 17. Complete flow summary

```text
User selects CO-18
    -> onchange clears status/reason/action
    -> GET form submitted
    -> PHP validates ACL and CSRF
    -> PHP reads CO-18-specific reason/action/status options
    -> PHP constructs CO-18 SQL conditions
    -> SQL combines ar_activity and latest claims/billing rows
    -> PHP finds matching prior encounters
    -> PHP calculates balance, writeoff, payment, resubmission, reason/action
    -> PHP renders table rows and data attributes

User clicks Run
    -> button disabled
    -> loader shown
    -> 4000 ms browser delay
    -> calculated values revealed
    -> button hidden
    -> rows with Action=Appeal collected
    -> duplicates removed
    -> payload capped at 100

No eligible Appeal rows
    -> show "No email was sent"
    -> no POST

Eligible Appeal rows
    -> POST with CSRF and JSON appeal data
    -> PHP verifies CSRF
    -> PHP sanitizes and revalidates rows
    -> PHP renders formal HTML/text Twig templates
    -> MyMailer sends CO-18 appeal email
    -> JSON success/failure returned to browser
```

## 18. Related tests

CO-18 resolution combinations are covered in:

```text
tests/Tests/Isolated/Billing/ParseERATest.php
```

The isolated tests verify:

- writeoff plus denied claim produces `Closed / Duplicate / Appeal`;
- paid duplicate with no writeoff produces `Open / Duplicate / Writeoff`;
- same-encounter resubmission produces `ReSubmission`;
- same-encounter CO-18 produces the specific 276/277 verification hint;
- plain `18` is normalized into the CO-18 rule set.

## 19. Key implementation locations

| Responsibility | Location |
|---|---|
| ACL, GET/POST routing, CSRF, report SQL, row rendering, JavaScript, PDF/appeal entry points | [`interface/reports/fqhc_denials_viewer.php`](../interface/reports/fqhc_denials_viewer.php) |
| CO-18 reasons, actions, statuses, and resolution combinations | [`src/Billing/DenialResolutionHint.php`](../src/Billing/DenialResolutionHint.php) |
| CO-18 formal appeal HTML template | [`templates/emails/billing/denial-appeal-formal.html.twig`](../templates/emails/billing/denial-appeal-formal.html.twig) |
| CO-18 formal appeal text template | [`templates/emails/billing/denial-appeal-formal.text.twig`](../templates/emails/billing/denial-appeal-formal.text.twig) |
| Resolution unit tests | [`tests/Tests/Isolated/Billing/ParseERATest.php`](../tests/Tests/Isolated/Billing/ParseERATest.php) |
| Denials Viewer overview | [`docs/denials-view-run-process.md`](denials-view-run-process.md) |

## 20. Data and state ownership

The page has a strict separation between persisted claim data and browser-calculated
display state:

```text
Persisted in database
    - posted payment/adjustment amounts
    - denial and process codes
    - claim versions
    - encounter/DOS/procedure information
    - payer and facility/provider records

Calculated by PHP
    - Duplicate versus ReSubmission
    - original encounter matches
    - settled/open original balance
    - insurance paid/writeoff state
    - status/reason/action

Calculated by browser
    - whether calculated values are currently visible
    - duplicate email-row keys
    - whether the Run button is disabled/hidden
    - success or failure email alert

Not persisted by Run
    - status
    - reason
    - action
    - resubmission classification
    - appeal email history
```

As a result, refreshing or reloading the Denials Viewer reruns the PHP calculations
from database state. It does not restore a server-side Run state.
