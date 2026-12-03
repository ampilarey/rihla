# Follow-ups to Transport and the travel agency

**Status: all nine items built, December 2026** — PRs #235–#243, one per item. Merges reach test.rihla.mv only; production is updated by hand.

**Asked for by the owner, December 2026** ("Write a plan so opus can build and
u can check after that"). Nine gaps left by the Transport (T1–T5) and travel
agency (A1–A3) builds. This file is written for a builder who has **not** seen
the conversation: every item names the files to read, what to build, and how
it is proved. A reviewer checks each PR against the "Done when" and "Reviewer
checks" lines.

## Rules for the builder

Read `AGENTS.md` first; everything in it applies. The ones that bite here:

- **One PR per item**, in the order below, on branch
  `claude/auto-cpanel-deploy-test-ja3n7k`. Squash-merge only when all 7 CI
  checks are green, with the full 40-character `expectedHeadSha`. After a
  merge: `git fetch origin main && git merge origin/main`; resolve conflicts
  with `--ours`, then prove `git diff <tested-commit> HEAD` is empty and grep
  for conflict markers before pushing.
- **Before every push:** `./vendor/bin/pint <named files>` (never bare),
  `COMPOSER_ALLOW_SUPERUSER=1 composer analyse`, the full `php artisan test`
  (no expected failures), and `npm run build` when a view changed (CI's
  "Committed build is current" fails otherwise). A migration → also run the
  touched tests on MariaDB (`DB_CONNECTION=mysql DB_HOST=127.0.0.1
  DB_DATABASE=rihla_test DB_USERNAME=rihla DB_PASSWORD=rihla`).
- **New columns on existing tables are plain** (`nullable`, indexed where
  looked up, **no foreign key**, no `->change()`): the SQLite rebuild traps.
- **A new table or personal column is classified in both**
  `App\Support\Anonymisation` (SCRUB or KEEP) **and** `App\Support\Forgetting`,
  in the same commit. A new model goes in
  `ModulesServiceProvider::BORN_IN_MODULES`.
- **A Filament resource that gates in `can*()` uses
  `App\Filament\Concerns\AuthorizesThroughCanMethods`**, and its test asserts
  a button is *hidden* for a role without the permission.
- **Every new string in a public view gets an entry in
  `resources/lang/en/messages.php`.** No Dhivehi or Arabic is written: it
  falls back to English.
- **Public pages are found by their random key** (`tickets_key`,
  `status_key`), never a reference: `BookingFlowTest` refuses it.
- **After the last item, look at the changed public pages at 390px** in
  Chromium (Playwright is installed; `hasTouch: true`), as PR #233 did.
- Every merge report gives the cPanel commands and says the merge reached
  **test.rihla.mv only**.

## What exists already (read before building)

| Thing | Where |
|---|---|
| Boat bookings, tickets, the desk | `modules/Transport/Models/{BoatBooking,BoatTicket,Sailing}.php`, `Services/TransportDesk.php` |
| Public boat pages | `modules/Transport/Http/Controllers/BoatController.php`, `resources/views/transport/{index,book,_passenger,tickets}.blade.php` |
| Cargo and charter requests | `Models/TransportRequest.php`, `Services/TransportRequests.php`, `Http/Controllers/TransportRequestController.php`, `resources/views/transport/{request,request-status}.blade.php` |
| Trips | `modules/Travel/Models/TravelRequest.php`, `Services/TravelRequests.php`, `Http/Controllers/TravelController.php`, `resources/views/travel/{index,request}.blade.php` |
| Operators | `Models/{OperatorMembership,OperatorStatement}.php`, `Services/{OperatorStatements,OperatorTeam}.php`, `Support/OperatorContext.php`, `app/Providers/Filament/OperatorPanelProvider.php` |
| The slip upload to copy | `resources/views/components/portal-slip-form.blade.php` (takes `:balance` and `:action`), `MyStayController::storePayment()`, `App\Services\Payments\SlipVault::attach()`, `Gateways::for(Payment::BANK_TRANSFER)->start()` |
| Refunds | `App\Services\Payments\Ledger::refund()` and the `refund` action in `app/Filament/Resources/Payments/Tables/PaymentsTable.php` |
| Host payouts to mirror | `modules/Stays/Models/Payout.php`, `modules/Stays/Services/Hosts/Payouts.php` |
| Notices and their e-mail | `App\Models\Notice` (`raise()`, kinds, `NEEDS_THEM_TO_ACT`, `ONCE`), `App\Models\Contracts\NoticeSubject`, `notices:email` |

All three payables implement `TakesPayments`; **recorded money moves nothing
until Finance verifies it** (`Ledger::reconcile`), and `storePaidTotal()` on
each model is what then changes the status. Keep that rule.

---

## Item 1 — Customers upload their transfer slip

**Done — PR #235, merged.**

**Why:** the tickets, cargo and trip pages show the bank details and nothing
else; staff match transfers by hand.

**Build**
- Three POST routes inside the existing `service:` groups in `routes/web.php`,
  each `->middleware('throttle:public-form')` and constrained to the 40-char
  key: `boats/tickets/{key}/slip`, `boats/requests/{key}/slip`,
  `travel/requests/{key}/slip`.
- One shared piece of code for the three (a trait or small service, e.g.
  `App\Services\Payments\CustomerSlip`): validate exactly as
  `MyStayController::storePayment()` does (amount integer ≥ 1, optional
  `paid_at`, `payer_name`, `payer_reference`, the slip file by
  `config('payments.slips.*')`), start a bank-transfer payment on the payable
  with a note saying it came from the customer's page, attach the slip with
  `SlipVault`, redirect back to the key page with a thank-you status.
- Refuse (404 or a validation error, never a payment) when nothing is owed,
  the amount exceeds what is owed, or the payable is not in a state that
  takes money: a boat booking must hold seats and not be fully paid; a cargo
  request must be `quoted`; a trip must be `accepted`.
- Render `<x-portal-slip-form :balance="…owed()" :action="…" />` on the three
  pages, under the bank details, only in those states and only when a bank
  account exists for the currency (the pages already compute `$transfer`).
- Show "We have your slip; we confirm once the money is in" on the page while
  an unverified payment exists, so nobody uploads twice.

**Done when** a customer uploads a slip on each of the three pages and it
appears on `/staff/payments` with the slip attached, unverified.

**Tests** (one file, `CustomerSlipTest`, or one per module): the upload makes
one unverified payment with a slip for each payable; the paid total and
status do **not** move until `Ledger::reconcile`; refused when nothing is
owed, over the amount owed, wrong state, wrong key; `data:forget` deletes the
slip file (it already walks payments — assert it).

**Reviewer checks:** no path lets an upload change `paid_minor` or a status;
the three controllers share one implementation; the throttle is on all three.

## Item 2 — An e-mail address on the boat and cargo forms

**Done — PR #236, merged.**

**Why:** neither form asks for one, so `notices:email` never reaches people
who book online (`noticeEmail()` only has the customer's, and they have none).

**Build**
- Migration: `contact_email` (string 190, nullable) on `boat_bookings` and on
  `transport_requests`. Plain columns.
- `TransportDesk::book()` gains an optional `?string $contactEmail` (keep the
  existing argument order; add it as a named trailing parameter) and
  `TransportRequests::submit()` reads `contact_email` from its array. Store
  lower-cased and trimmed, null when blank.
- Public forms (`transport/book.blade.php`, `transport/request.blade.php`):
  an optional "Email (optional)" field, validated `nullable|email|max:190`.
  Staff forms too: the `book` action in `SailingResource` and the `new`
  action in `ManageTransportRequests`.
- `noticeEmail()` on both models returns `contact_email ?? customer?->email`.
- `Anonymisation::SCRUB`: add `'contact_email' => 'email'` to both tables.

**Done when** a sailing cancelled after an online booking with an address
e-mails that address on the next `notices:email` run.

**Tests:** the field is stored from the public form and from the staff
action; `Notice::recipientEmail()` returns it for a booking with no customer;
`notices:email` (with `mail.default=smtp`, `Mail::fake()`) sends the
cancellation to it; `data:anonymise`/`data:forget` scrub it.

**Reviewer checks:** every existing caller of `TransportDesk::book()` still
compiles and passes (search for them); the column is in SCRUB for both tables.

## Item 3 — Refunds owed when a sailing is cancelled

**Done — PR #237, merged.**

**Why:** `TransportDesk::cancelSailing()` and `cancel()` cancel bookings and
free the seats, but a booking that had money on it keeps `paid_minor` and
nothing lists it. The refund itself already exists on the payments screen.

**Build**
- No new table. "Refund owed" is derived: a `BoatBooking` with status
  `cancelled` and `paid_minor > 0`. Add `scopeRefundOwed` and
  `refundOwed(): Money` on the model.
- `BoatBookingResource`: a filter "Refund owed", a badge on the navigation
  item counting them (as `TransportRequestResource::getNavigationBadge()`
  does for requests), the amount shown in the Total column's description
  ("Refund owed MVR 500"), and a row link to the payments screen filtered to
  that booking's payments (or, if simpler, a `refund` row action that calls
  `Ledger::refund()` on the booking's verified payments — gated by `payment.refund`, the
  permission `PaymentsTable::refundAction()` uses, and only for a payment
  whose status is `succeeded`, as there).
- A refund is a negative payment; `Ledger::recompute` then brings
  `paid_minor` to 0 and the booking drops off the list by itself. Check that
  `BoatBooking::storePaidTotal()` does not re-confirm a cancelled booking
  (it only confirms from `held`; assert it).
- The cancellation notice's body already says "we will move you or refund";
  when the booking had money on it, say the amount.
- Same treatment for a `TransportRequest` or `TravelRequest` is **out of
  scope**: both refuse cancelling while money is on them.

**Done when** staff cancel a sailing with one paid and one unpaid booking,
see exactly the paid one under "Refund owed", refund it, and the list is empty.

**Tests:** the scope and badge; the unpaid booking is not listed; after
`Ledger::refund` the booking leaves the list and stays `cancelled`; a role
without the refund permission sees no refund action; inside the operator
panel the filter shows only that operator's bookings.

**Reviewer checks:** no code path writes `paid_minor` directly; the refund
permission is the existing one, not `transport.book`.

## Item 4 — Mark an operator statement as paid

**Done — PR #238, merged.**

**Why:** `operator_statements` says what Rihla owes an operator and there is
nowhere to record that it was paid. Hosts have this (`Payout`, `Payouts`).

**Build**
- Read `modules/Stays/Models/Payout.php`, `Services/Hosts/Payouts.php` and
  how `HostStatementResource` shows payouts, and mirror the shape.
- New table `operator_payouts`: `operator_statement_id` (indexed),
  `amount_minor`, `currency`, `paid_on` (date), `reference` (the bank
  reference, string 100), `recorded_by` (indexed), timestamps. Model
  `OperatorPayout` in `modules/Transport/Models`, registered in
  `BORN_IN_MODULES`. KEEP in `Anonymisation`, exactly as `operator_statements` is (money
  between businesses). `Forgetting` only lists scrubbed tables, so it needs
  no entry; `ForgetCustomerTest` and `AnonymiseTest` will say if that is wrong.
- `OperatorStatements::recordPayout(statement, Money, date, reference, ?User)`:
  refuses a wrong currency, an amount under 1, a date in the future, and a
  total paid above `payable_minor`. `OperatorStatement::paid()` and
  `outstanding()`.
- `OperatorStatementResource`: a "Paid" column (paid of payable, with
  "Outstanding MVR …"), a state badge (unpaid / part paid / paid), and a
  "Record payout" row action — **staff panel only**
  (`! OperatorContext::inPanel()`) and `transport.manage`. The operator's
  owner sees the column and badge, read-only. Add the payouts to the
  statement PDF's notes.

**Done when** staff record a payout against a statement and the operator's
owner sees it as paid in their panel.

**Tests:** part payment then full; over-payment and wrong currency refused;
the action is hidden in the operator panel and for Booking Staff; an
operator sees only their own statements' payouts.

**Reviewer checks:** `AuthorizesThroughCanMethods` unaffected; `operator_payouts` is
in `Anonymisation::KEEP`.

## Item 5 — A reminder the day before a sailing

**Done — PR #239, merged.**

**Build**
- `Notice::SAILING_SOON` (label "Sailing tomorrow"), in `KINDS` and in `ONCE`
  (it must never be raised twice for a booking), **not** in
  `NEEDS_THEM_TO_ACT` (nothing is owed).
- A command `transport:remind` in `modules/Transport/Console/Commands`,
  registered in `TransportServiceProvider`, scheduled hourly in
  `routes/console.php` with `withoutOverlapping(10)`: for each **confirmed**
  booking on a `scheduled` sailing leaving between 12 and 36 hours from now,
  `Notice::raise()` with the route, the time, the boat and the tickets link
  (`BoatController::ticketUrl()`). `notices:email` then mails it.
- Idempotent and safe to run late, as every scheduled command here is.

**Tests:** raised once across two runs; not for held, cancelled or lapsed
bookings, nor a cancelled sailing, nor one leaving in 2 hours or 3 days.

## Item 6 — Return trips

**Done — PR #240, merged.**

**Scope, deliberately small:** two ordinary bookings made together, shown
together. No return fare, no discount, no new pricing.

**Build**
- Migration: `boat_bookings.linked_booking_id` (unsigned big integer,
  nullable, indexed, no foreign key).
- On `transport/book.blade.php`: an optional "Coming back?" select listing
  on-sale sailings on the reverse route (origin and destination swapped,
  same operator) leaving after this one within 30 days, with seats ≥ the
  party. None exist → the select is not shown.
- `TransportDesk::bookReturn(outbound Sailing, return Sailing, …)` books both
  **in one transaction**, locking the two sailing rows in ascending id order
  (to avoid a deadlock between two people booking the pair the other way
  round), so that if the return is full nothing is booked at all. Each
  booking points at the other.
- The tickets page shows both legs' tickets (each leg keeps its own
  `tickets_key`; either key opens both). Each leg is paid, confirmed,
  cancelled and boarded on its own, exactly as now.

**Tests:** both booked or neither; the reverse-route list excludes other
operators and full sailings; either key shows both legs; cancelling one leg
leaves the other; a MySQL-only lock test in the style of `TransportLockTest`
asserting the blocking statement is the `sailings … for update`.

**Reviewer checks:** lock order is by id, not by argument order; a refused
return leaves `seats_taken` unchanged on the outbound.

## Item 7 — A printable PDF ticket

**Done — PR #241, merged.**

**Build**
- Route `boats/tickets/{key}/pdf` in the transport group; a button on the
  tickets page, shown only while the booking holds seats.
- A dompdf view `resources/views/pdf/boat-tickets.blade.php`: one block per
  passenger with the route, date and time, boat, passenger name, adult or
  child, the booking reference, status, and the QR (the existing PNG data
  URI from `BoatController::qr()`, which is private today: move it somewhere
  both can call — a PNG, which dompdf draws). **No hex
  literals and no Tailwind in it**: colours come from `App\Support\Brand`
  (`BrandColourTest` refuses a hex in `resources/views/pdf/`). English only
  (dompdf does not shape Arabic).
- Record the download in the audit trail as `Manifest::audit()` does.

**Tests:** 200 with `application/pdf` for a held or confirmed booking; 404
for a cancelled one and for a wrong key; the audit row; `BrandColourTest`
still passes.

## Item 8 — Operator panel: a Team page, and cargo requests

**Done — PR #242, merged.**

**8a. Team.** A Filament page `modules/Transport/Filament/Pages/OperatorTeam`
(or a resource on `OperatorMembership`) in the operator panel only: the
operator's members with role, "Add" (through `Services\OperatorTeam::add()`),
change role, and remove — owners only (`transport.manage`), and an owner can
neither remove nor demote the **last** owner. Add it to
`OperatorPanelProvider`. The "Give access" header action on the statements
page stays for Rihla's staff (it is how a first owner is made) and is hidden
inside the operator panel once this page exists.

**8b. Cargo and charter requests for an operator.** `transport_requests.partner_id`
exists and is always Rihla today. Staff get an "Assign to operator" row
action on `TransportRequestResource` (`transport.manage`, staff panel only).
The resource is added to `OperatorPanelProvider::RESOURCES` and scoped by
`OperatorContext` exactly as the other shared resources are
(`$isScopedToTenant = false`, `getEloquentQuery()` filtering `partner_id`,
`whereRaw('1 = 0')` when in the panel with no tenant). Inside their panel an
operator's owner quotes and advances their own requests; **recording money
stays Rihla's** (hide `RecordPayment` in the operator panel — the customer
pays Rihla, as for online seats).

**Tests:** last-owner rule; crew cannot open Team; an operator sees only
requests assigned to them and cannot see another's by id; an operator can
quote and advance but has no record-payment action.

**Reviewer checks:** isolation holds for a user who is *also* Rihla staff
(use a role that holds permission rows, per AGENTS.md).

## Item 9 — Boats and Travel on the homepage

**Done — PR #243 (this PR).**

`resources/views/home.blade.php` lists only `Services::staysCatalogue()`.
Add a card each for Boats and Travel, shown unless that service is off, with
a "coming soon" tag when it is, linking to `transport.index` and
`travel.index`. Reuse the existing card markup. Lighthouse gates the
homepage: accessibility and SEO must stay 100 and the page under 900 KB, so
no new images beyond an icon already in the build.

**Tests:** absent when off, present with the tag when coming soon, present
when on. Then run the Lighthouse check locally as AGENTS.md describes.

---

## Not in this plan (each needs something from the owner)

Live flight and hotel booking (a supplier account), card payment (BML), SMS
and WhatsApp Business (a provider), Dhivehi and Arabic for these pages (a
translator), and automating a host's share of a package (the owner's rule).
