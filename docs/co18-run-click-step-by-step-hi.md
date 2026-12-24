# CO-18 Denial Viewer: Run Click ka Step-by-Step Code Flow

## Is document ka maqsad

Yeh guide batati hai ki CO-18 Denials Viewer mein kaunsa code pehle chalta hai,
kaunsa baad mein, har stage par data kahan se aata hai, aur **Run** click ke
baad browser aur PHP kya karte hain.

Primary implementation:

- [`interface/reports/fqhc_denials_viewer.php`](../interface/reports/fqhc_denials_viewer.php)
- [`src/Billing/DenialResolutionHint.php`](../src/Billing/DenialResolutionHint.php)

## Ek nazar mein execution order

```text
Browser CO-18 select karta hai
    -> GET request report PHP ko bhejti hai
    -> PHP login/ACL/session/CSRF check karta hai
    -> PHP CO-18 ke liye SQL banata hai
    -> SQL activity rows aur claim rows ko UNION ALL karta hai
    -> PHP har row ka duplicate/resubmission/payment/writeoff state nikalta hai
    -> PHP HTML table render karta hai (calculated values pehle hidden hoti hain)
    -> Browser DOMContentLoaded par Run click handler attach karta hai

User Run click karta hai
    -> button disable + loader show
    -> 4 second baad calculated values show
    -> table se Action=Appeal rows collect, deduplicate aur cap (100) hoti hain
    -> koi Appeal row na ho: message, POST nahi
    -> Appeal rows hon: CSRF ke saath POST
    -> PHP POST handler data validate/sanitize karta hai
    -> formal appeal template render hota hai aur mail send hota hai
    -> JSON response browser mein success/error alert ban jata hai
```

## Step 1: User CO-18 select karta hai

Denial code dropdown GET form ka hissa hai. CO-18 change par
`fqhcResetResolutionFilters()` status, reason aur action filters clear karke form
submit karta hai.

Relevant locations:

- Dropdown: `fqhc_denials_viewer.php`, lines 2440-2446
- Filter reset: `fqhc_denials_viewer.php`, lines 2073-2079

Browser request mein `denial_code=CO-18` aur CSRF token bhejta hai. Yeh step
**Run button click nahi** hai; yeh report page ko CO-18 rows ke saath dobara load
karta hai.

## Step 2: PHP request aur access check karta hai

Report PHP sabse pehle OpenEMR globals load karta hai, phir `acct/rep` ya
`acct/rep_a` permission check karta hai. Uske baad session, GET filters aur CSRF
token process hote hain.

CO-18 select kiya ho to PHP GET CSRF token verify karta hai. Invalid token ho to
request ruk jaati hai.

Relevant location: `fqhc_denials_viewer.php`, file ke shuru ke ACL/session/filter
section (lagbhag lines 30-74).

## Step 3: GET request ke liye CO-18 SQL conditions banti hain

Report data do source se uthata hai:

1. `ar_activity`: posted ERA/payment/adjustment rows.
2. `claims` + `billing`: latest claim-process rows.

Dono SELECT `UNION ALL` se judte hain. CO-18 activity side par reason code
`CO-18`, raw `18`, ya memo mein CO-18 match hota hai. Claim side par latest
`process_file` ya `billing.process_file` match hota hai.

Relevant locations:

- Base activity filters: `fqhc_denials_viewer.php`, line 366 onward
- Activity SELECT: line 545 onward
- Claim SELECT: line 629 onward
- `UNION ALL`: line 783
- Final filter/join: line 803 onward

Yeh SQL **Run click ke waqt nahi** chalta. Yeh report page load/GET request ke
dauran chalta hai.

## Step 4: PHP har CO-18 row ka resolution state nikalta hai

Main helper:

```php
fqhcDenialRowResolutionState($row)
```

Location: `fqhc_denials_viewer.php`, line 1293.

### 4.1 CO-18 normalize aur claim versions check

PHP denial code normalize karta hai. Agar code `CO-18` ya `18` hai, row duplicate
denial ke roop mein treat hoti hai. Current `claim_version` aur
`prior_submitted_claim_version` dono zero se bade hon to pehle submitted claim
ka evidence maana jata hai.

### 4.2 Original encounter search

Helper `fqhcOriginalEncounterMatches()` ko call karta hai. Yeh same patient aur
same DOS ke saath same code type, procedure code, modifier, lekin **alag
encounter ID** dhoondhta hai. Lookup ke main tables `form_encounter`, `billing`,
`claims`, `insurance_companies` aur `ar_activity` hain.

Location: `fqhc_denials_viewer.php`, line 1212.

### 4.3 Duplicate ya same-encounter ReSubmission

Same-encounter resubmission tab true hota hai jab:

- denial CO-18/18 ho;
- current aur prior submitted claim versions available hon;
- aur matching alag original encounter na mila ho.

Warna reason aam taur par `Duplicate` hota hai. Same-encounter hint mein 276/277
payer status verify karne ko kaha jata hai.

### 4.4 Balance, writeoff, aur insurance-paid state

Original encounter ke liye calculation:

```text
original balance = original charge - paid - adjusted
```

Charge positive ho aur remaining balance `0.005` ya kam ho to original encounter
settled maana jata hai.

Row ke current adjustment se:

```php
$writeoffDone = $adjustmentAmount !== 0.0;
```

`insurancePaid` true hota hai agar current payment positive ho, writeoff pehle se
maujood ho, ya original encounter settled ho.

Yeh saari calculations `fqhcDenialRowResolutionState()` ke andar hain, lines
1293-1354 ke aas-paas.

### 4.5 CO-18 status/reason/action ka final rule

`DenialResolutionHint::resolutionForRow()` ko normalized denial code,
resubmission flag, insurance-paid flag aur writeoff flag diye jate hain.

CO-18 result:

```php
'status' => $writeoffDone ? 'Closed' : 'Open',
'reason' => $isSameEncounterResubmission ? 'ReSubmission' : 'Duplicate',
'action' => $writeoffDone
    ? 'Appeal'
    : ($insurancePaid ? 'Writeoff' : 'Appeal'),
```

Location: `src/Billing/DenialResolutionHint.php`, lines 38-54.

Iska matlab: **Action ek PHP recommendation hai**. `Writeoff` label aane se
database mein writeoff post nahi hota.

## Step 5: PHP HTML table aur hidden calculated values render karta hai

Har row mein PHP calculation ka result aur appeal payload ke liye `data-*`
attributes render hote hain, jaise:

```text
data-appeal-denial
data-appeal-action
data-appeal-patient-name
data-appeal-claim-number
data-appeal-dos
data-appeal-provider-name
data-appeal-billed-amount
data-appeal-timeliness
```

CO-18 status/reason/action ke calculated elements `d-none` se pehle hidden hote
hain. Run click inhe baad mein visible karta hai.

Relevant locations:

- Row data attributes: `fqhc_denials_viewer.php`, line 2665 onward
- Status: line 2745 onward
- Reason: line 2760 onward
- Action: line 2776 onward

## Step 6: Browser page load par click handler attach karta hai

`DOMContentLoaded` par JavaScript table aur Run button dhoondh kar click handler
register karta hai.

Location: `fqhc_denials_viewer.php`, lines 2089-2095.

Is point par PHP report rows pehle hi calculate aur render kar chuka hota hai.
Click handler ka kaam values ko dikhana aur Appeal email request banana hai.

## Step 7: User Run click karta hai

Click handler:

1. Button disabled hai to return karta hai.
2. Button disable karta hai.
3. Loader show karta hai.
4. `setTimeout(..., 4000)` ke baad calculated CO-18 values, status, hints,
   reason aur action show karta hai.
5. Initial/demo values hide karta hai.
6. Run button hide aur loader close karta hai.

Location: `fqhc_denials_viewer.php`, lines 2095-2123.

**4 seconds sirf UI delay hai.** Is dauran CO-18 calculation dobara nahi hoti.

## Step 8: Email ke liye rows choose hoti hain

JavaScript table ke `tbody tr` scan karta hai. Row tab eligible hoti hai jab:

- usmein kam se kam 17 cells hon;
- `data-appeal-denial` maujood ho;
- `data-appeal-action` case-insensitive comparison mein `Appeal` ho.

`Writeoff` action wali row email list mein nahi jaati.

Duplicate payload rows ko claim number (ya patient name + DOS) aur denial code se
deduplicate kiya jata hai. Payload maximum 100 rows tak limit hota hai.

Har row se patient/member, claim number, DOS, provider, amount, payer, contact
details aur `timeliness` field li jaati hai. `timeliness` attribute missing ho
to browser `unknown` bhejta hai. CO-18 formal template mein timeliness CO-29
branch ki tarah use nahi hoti.

Location: `fqhc_denials_viewer.php`, lines 2124-2167.

## Step 9: Appeal row nahi mile to process yahin rukta hai

`appealRows.length === 0` ho to browser “No rows with Action Appeal... No email
was sent” alert add karta hai aur `return` karta hai. Is case mein POST request
nahi jaati.

Location: `fqhc_denials_viewer.php`, lines 2168-2171.

## Step 10: Appeal row ho to POST request jaati hai

Browser POST mein yeh fields bhejta hai:

```text
action=send_denial_appeal
csrf_token_form=<form token>
denial_code=<selected code>
appeals=<up to 100 JSON rows>
```

`fetch()` same-origin credentials use karta hai. Location:
`fqhc_denials_viewer.php`, lines 2171-2183.

## Step 11: PHP POST receive, validate aur sanitize karta hai

Isi PHP file ke start mein POST route match hota hai:

```php
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'send_denial_appeal'
) {
```

Phir server:

1. POST CSRF check karta hai.
2. JSON `appeals` parse karta hai.
3. First 100 entries tak process karta hai.
4. Sirf action `Appeal` wali valid entries rakhta hai.
5. Denial code ko normalize karke selected code se match karta hai.
6. Text values se control characters hata kar trim karta hai.
7. Validated rows se Twig template data banata hai.

Location: `fqhc_denials_viewer.php`, lines 75-132.

Yeh handler posted row fields ko revalidate/sanitize karta hai. Yeh row ke liye
poora CO-18 resolution dobara database se calculate nahi karta.

## Step 12: Email render, send, JSON response

CO-18 ke liye PHP formal appeal HTML aur text Twig templates render karta hai.
`MyMailer` send karta hai. Send success par JSON `success: true`, error par
`success: false` aur message deta hai.

Location: `fqhc_denials_viewer.php`, lines 134-165.

Browser `response.json()` parse karke message alert ke roop mein dikhata hai:

- success: green alert;
- failure: red alert;
- network/JSON error: generic email failure alert.

Location: `fqhc_denials_viewer.php`, lines 2183-2194.

## Final behavior: kya save hota hai?

Run click:

- status/reason/action ko database mein save nahi karta;
- claim state ko update nahi karta;
- writeoff post nahi karta;
- sirf eligible `Appeal` rows ke liye email send karne ki koshish karta hai.

Isliye full sequence yaad rakhein:

```text
GET/page load = SQL + PHP calculation + HTML row render
Run click     = values reveal + Appeal row collection
POST          = validation + email send + JSON response
```

## Source code index

- [Report PHP: request, SQL, helpers, UI aur POST handler](../interface/reports/fqhc_denials_viewer.php)
- [CO-18 resolution rules](../src/Billing/DenialResolutionHint.php)
- [Formal appeal HTML template](../templates/emails/billing/denial-appeal-formal.html.twig)
- [Formal appeal text template](../templates/emails/billing/denial-appeal-formal.text.twig)
