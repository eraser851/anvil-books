# Larkspur Piano Service, February to April 2027: invoicing, worked by hand

> **SYNTHETIC.** Larkspur Piano Service, its owner, its customers and vendors, and every figure and event on this page are invented for Anvil Books' tests. Nothing is taken from any real business or person. Nothing here is accounting or tax advice.

Anvil Books 0.7's invoicing fixture, written before any invoicing code: the first three months in which Odile Brandt bills her customers from Anvil, February 1 to April 30, 2027. It continues the ledger fixture in `../LarkspurYear` (the year 2026 and January 2027) and changes nothing in it: the ledger grows from 112 entries to 141. It follows the invoicing plan (`BOOKS_0.7_INVOICING_PLAN.md`), section L and its decisions V1 to V24 as approved on December 18, 2026, and the decisions approved on December 19, 2026 (addresses on every document, the tie rule for oldest first, a carried-in credit, a part payment over two income accounts, rules measured on later dates, a month of negative sales tax shown as it is), on top of the framework plan's ledger rules. A seventh decision of that day, that an invoice draft dated in a year refuses that year's close, has no case here: no year is closed in the period. It is meant to be read by an accountant without reading any code: every document and every entry is written out below, each with a sentence saying what happened.

## What is in this folder

| File | What it holds |
|---|---|
| [invoicing.json](invoicing.json) | The input: what is entered when invoicing starts (the business's address, the customers' addresses and emails, the five unpaid invoices and the one credit carried in, items, the tax rate, the customers' new fields, the new Bad debts account), every document and action in the order it is done, the two closes, and 16 attempts that must not post. The choices the plan left open are under `conventions`. |
| [expectations.php](expectations.php) | Works out every expected figure from `invoicing.json` and `../LarkspurYear/year.json`, with no Books code and no framework: whole cents in PHP integers, no fractions. It posts the year again itself and checks that every figure up to January 31, 2027 equals `../LarkspurYear/expected.json`. It also checks every invariant (below) and writes `expected.json`. |
| `expected.json` | What `expectations.php` writes: each document with its totals, number, entry, status and kept copies of the names and addresses; the carried-in credit; the applications; receivables by customer after every event and on every day; aging, statements, the sales tax summary, the cash basis and the tie case; the trial balance, balance sheet and income statements; the period's general ledger; the accounting equation for each day. Not edited by hand. |
| `WORKED.md` | This page. |

```
php tests/Support/LarkspurInvoicing/expectations.php          writes expected.json
php tests/Support/LarkspurInvoicing/expectations.php --check  fails if expected.json is stale or a check fails
```

`tests/Feature/LarkspurInvoicingExpectationsTest.php` runs the same comparison, checks the shape of `invoicing.json` with code of its own, and holds the hand-worked figures below as written-out numbers.

## Words used here

The ledger's words (account, entry, debit and credit, receivable, trial balance, reversal, lock date, source event, and the rest) are defined in `../LarkspurYear/WORKED.md` and mean the same here. The invoicing words, each defined once:

- **Customer:** a contact marked as a customer. **Receivables** (accounts receivable, 1200): what customers owe, line by line by customer.
- **Invoice:** a request for payment for work or parts. **Issuing** it makes it final: it takes its number, posts its entry and can never be edited. Before that it is a **draft**, which posts nothing and has no number.
- **Line:** one row of an invoice: a description, a quantity, a unit price, the income account it goes to, and whether sales tax applies (**taxable**). An **item** is a saved line (Tuning at 165.00, say) that fills a new line; the line keeps its own copy.
- **Subtotal:** the lines added up. **Taxable amount:** the taxable lines added up. **Sales tax:** the taxable amount times the rate, rounded once per invoice. **Total:** subtotal plus tax.
- **Tax-exempt customer:** one the business does not charge sales tax (here a music school with an exemption certificate). Its taxable lines are **exempt sales**. Lines not marked taxable are **non-taxable sales**.
- **Payment:** money received from a customer. **Application:** the record that a payment (or a credit note, or a write-off) settles a named invoice, by an amount, on a date. Applications post nothing: the payment already lowered the customer's receivables when it was received.
- **Open balance** of an invoice: its total less everything applied to it. **Due date:** issue date plus the payment terms (30 days here). **Overdue:** past the due date with an open balance; due today is not overdue.
- **Customer credit:** money received or credited and not yet applied to an invoice: an overpayment kept on purpose, a duplicate payment. It is shown as a negative balance on that customer's receivables. **Applying credit** later uses it on an invoice; a **refund** pays it back.
- **Credit note:** a document lowering what a customer owes on one invoice (a part returned). It posts part of the invoice's entry turned around and is applied to the invoice at once.
- **Void:** cancelling an issued document as if it had not been issued, by a reversal entry dated on the void's date. The document keeps its number and is shown as void. Anything applied to or by it is **released** (applied back by a minus amount) on the same date.
- **Write-off:** giving up on the whole open balance of an invoice, moved to an expense (6090 Bad debts).
- **Carried-in invoice:** an invoice from before invoicing started in Anvil, entered so it can be paid and aged. It posts nothing: the ledger already holds it in receivables. A **carried-in credit** is the same for money a customer had paid ahead: it posts nothing, is numbered CI-0001 onwards, and is applied like any credit.
- **Kept copy:** the customer's name, address and email and the business's name and address, copied onto a document when it is written. A later change to the contact does not change the document.
- **Aging:** open balances grouped by how many days past due they are. **Statement:** one customer's activity between two dates, with the balance before and after.
- **Sales tax summary:** the tax charged in a period, by rate, less the tax on credit notes and voids, checked against the movement of 2200 Sales tax payable.
- **Cash basis:** income counted when the customer's money is applied to the invoice rather than when the invoice is issued. Anvil 0.7 shows no cash-basis report; the figures below prove the applications are enough to make one later.

## The rules used

`expectations.php` lists them as D1 to D7 in its header, on top of the ledger's rules (each entry balances; numbers given at posting, without gaps; nothing dated in closed books; retained earnings worked out, never posted):

- **Arithmetic.** A line's amount is quantity × unit price, rounded to a whole cent, half away from zero; a line of 0.00 is refused. Tax is the taxable amount × the rate, rounded once per invoice, half up. The rate is held in millionths (8% is 80,000; 8.25% is 82,500). The total must be above zero.
- **Rates.** An invoice uses the rate in force on its issue date and keeps a copy of it. A credit note uses its invoice's rate, and its tax never exceeds the invoice's tax not yet credited.
- **What posts.** An invoice: receivables up by its total (naming the customer), each income account down by its lines (added up per account), sales tax payable down by the tax. A credit note: the same turned around for its lines. A payment: the bank account up, receivables down. A refund: receivables up, the bank account down. A write-off: Bad debts up, receivables down. A void: the reversal of the document's entry. Applications and carried-in invoices post nothing.
- **Payments and credit.** A payment applies to the invoices chosen, never beyond an invoice's open balance; a leftover becomes credit only when "Keep as credit" is ticked. Credit is applied later or refunded, oldest first: by date, then the one recorded first. A void releases what the document applied, on the void's date; a payment cannot be voided if that would leave the customer's credit below zero. Each of these limits is measured on the date of the change and on every later date.
- **Receivables.** On every day, a customer's receivables (the lines on 1200 naming it) equal its open invoices, carried-in ones included, less its unapplied credit, carried-in credits included.
- **Dates.** Nothing is issued, received, applied or voided on or before the lock date; a document dated in closed books is voided by a reversal dated in open books. From the invoicing start date, a journal entry may not touch receivables.
- **Reports.** Aging, statements, the sales tax summary and the cash basis are worked from the documents and their applications; each is checked against the ledger.

### Choices the plan left open, assumed here

Each is in `invoicing.json` under `conventions`, so a different answer is a change in one place and a run of the script.

- Each document table numbers its rows 1, 2, 3 ... in the order they are written; the five carried-in invoices are invoices 1 to 5, written at setup before any issued invoice (1038 last of them), so INV-1045 is invoice 6. The carried-in credit is a row of the credit notes table (the plan's section K: kind `carried_in`), written at setup, so it is row 1 and CN-0001 is row 2. A refused attempt writes nothing and uses no id. (An engine may skip an auto-increment id after a rolled-back insert: tests should find documents by number or key, not by id.) (`document_ids`)
- Every document's entry, every void's reversal and the journal entry take the ledger's entry sequence (J-), continuing after J-0111; entry ids continue after 112 (the invoicing plan's framework ask 5: J- means ledger entry, only the opening entry has its own). (`entry_numbers`)
- Every kind of entry the documents post (invoice, credit note, customer payment, customer refund, write-off, reversal) and the journal entry take numbers from the journal sequence `J-`. (`sequence_for_kind`)
- Invoices: prefix INV-, four digits, no yearly reset, set forward at setup to continue at 1045. Credit notes: prefix CN-, four digits, no yearly reset, from CN-0001. A number is taken only when a document is issued; a refused issue takes none. (`document_sequences`)
- Each document's entry has the source the plan's section G names (invoice / credit_note / customer_payment / customer_refund / write_off, the document's id, issued / received / paid / written_off). A void is the framework's reversal (ledger_entry, the reversed entry's id, reversed). The journal entry paying the sales tax is (journal_draft, 109, posted): the year's drafts were 1 to 108. (`sources`)
- An entry's memo is written by the document from these patterns; {ref} is the method and reference (", check 2231", ", cash", ", bank transfer Transfer 0303"). The plan gives no wording. The patterns: invoice "Invoice {number}, {customer}"; credit note "Credit note {number} on {invoice}, {customer}"; payment "Payment from {customer}{ref}"; refund "Refund to {customer}{ref}"; write-off "Write-off of {invoice}, {customer}"; void "Void of {document}: {reason}"; a payment named in a void "payment {id} from {customer}". (`memos`)
- Payment methods are labels only, written as: `check` "check", `cash` "cash", `bank_transfer` "bank transfer", `card` "card", `other` "other". (`method_labels`)
- An entry's lines are in the order of the plan's section G table: for an invoice, receivables, then each income account in code order, then sales tax; for a credit note, each income account in code order, sales tax, then receivables; a payment, the bank account then receivables; a refund, receivables then the bank account; a write-off, the expense then receivables. A reversal turns every line around in the same order. (`line_order`)
- Only the receivables line names the customer; the bank, income, sales tax and bad debts lines name none, as the year's payments and billing entries name none there. (`contacts_on_document_lines`)
- A line made from an item keeps the item's account and taxable choice unchanged; its description and, for an item priced each time (unit price 0), its unit price are typed. The discount line is a free-text line (no item). (`item_copies`)
- Due date = issue date + the customer's terms in calendar days; no customer has terms of its own, so every invoice is net 30 (the install's default). Carried-in invoices keep the due date they had (January 30, 2027). (`due_dates`)
- An invoice is overdue from the day after its due date (due today is not overdue). Days past due = the date less the due date, and 0 for an invoice not yet due (never a minus). Aging buckets: current (not past due), 1 to 30, 31 to 60, 61 to 90 and over 90 days past due, so an invoice exactly 90 days past due is in 61 to 90. A customer's unapplied credit is its own column (a minus), so the aging's total equals receivables. (`overdue_and_aging`)
- One status per invoice, the first that applies: void (voided on or before the date), written off (a standing write-off on or before the date), paid (open balance zero), overdue, part paid (something applied), open. (`status_order`)
- An invoice's open balance on a date is its total less every application dated on or before that date (payments, credit notes, write-offs, and releases as minus applications); from its void's date it is zero. (`open_balance_on_a_date`)
- A customer's credit on a date is, over its payments, credit notes and carried-in credits not voided by then, each one's amount less what it has applied and less what refunds drew from it. Applying credit and refunds draw from the oldest credit first; the plan says oldest first for applying credit and nothing for refunds, so refunds follow the same rule. (`customer_credit`)
- Oldest first (approved December 19, 2026): by date, then by the order recorded, the one recorded first first (within one table, the lower id). For credit the date is the date of the payment, credit note or carried-in credit. The tie case is Hollis's payments 11 and 12, both dated April 29, 2027, with credit applied on April 30. (`oldest_first`)
- "Credit below zero", "over the open balance", "over the credit" and "refund over credit" are measured on the date of the change and on every later date on which anything is already recorded (approved December 19, 2026). A change dated before something already recorded is refused when it would break the rule on that later date. Two attempts are refused only by this reading: `void-payment-before-its-refund` and `payment-before-the-credit-note`. (`measured_on_later_dates`)
- A credit note's tax is its taxable amount times the invoice's rate (its copy), rounded half up once, but never more than the invoice's tax not yet credited; when it takes the invoice's whole taxable amount not yet credited, its tax is exactly the tax not yet credited (section D). It is applied to its invoice at once, on its date, up to the invoice's open balance; any rest is the customer's credit. (`credit_note_tax`)
- For a tax-exempt customer, taxable lines are reported as exempt sales: the document's taxable amount is zero and its exempt amount is what those lines add up to. Lines not marked taxable are non-taxable sales. (`exempt_sales`)
- The 8% rate (starts January 1, 2026) is entered at setup; the 8.25% rate (starts April 1, 2027) is entered on March 30, 2027. An invoice takes the rate whose start date is the latest on or before its issue date, among the rates entered by the day it is issued. (`tax_rates`)
- "Void and copy to a new draft" voids first, then makes the draft; the copy is corrected and issued the same day. (`void_and_copy`)
- Applications (and releases) obey the lock date as postings do. A payment's applications carry its date; a credit note's, its date; an apply-credit, the date the person gives; a release, the void's date. (`applications_and_the_lock`)
- A write-off's amount is the invoice's open balance when it is recorded, not typed; its date is on or after the invoice's date and its last application. (`write_off_amount`)
- Carried-in invoices have no lines, no tax and no entry; their old numbers (1038, 1041 to 1044) are kept as text. Carried-in credits have no lines and no entry either; they take their own sequence, CI- and four digits from CI-0001, and are applied like any credit. On the day before the invoicing start date each customer's carried-in invoices less its carried-in credits equal its receivables by contact. (`carried_in`)
- Every invoice, credit note and carried-in item keeps, when it is written, the customer's name, billing address and email and the business's name and address as they stand then (section C, step 3). They are entered at setup, before the carried-in items. Every address and email is invented: the streets and towns do not exist and the emails end in .test. (`kept_copies`)
- From the invoicing start date a journal entry with a line on the receivables account is refused, whatever its other lines; documents are not journal entries and post to receivables as section G says. (`journal_to_receivables`)
- Every one-step form carries a request key; in this fixture the key is the event's own key (the app's are 32 lower-case hex characters). A form sent again with the same key returns the first document; a draft issued again returns the invoice it became. (`request_keys`)
- Invoice drafts are numbered 1, 2, 3 ... in the order they are made: drafts 1 to 10 become INV-1045 to INV-1054 (draft 7 was first tried with a closed date); draft 11, the zero-total invoice, is refused and then discarded. (`drafts`)
- A statement lists every document that moved the customer's balance between the two dates (invoices, voids, payments, payment voids, credit notes, refunds, write-offs), in date and then entry order, with the balance before and after. Applying credit moves no balance and is not a line. (`statements`)
- For a period: invoices issued in it (by issue date), less credit notes dated in it, less voids dated in it (each void at the voided invoice's figures and rate, whatever the invoice's date). Each of taxable, exempt and non-taxable sales and the tax is shown that way, the tax by rate. The account check compares the net tax with the movement of 2200 from document entries in the period; any other movement (a journal entry) is named. (`sales_tax_summary`)
- The cash-basis figures (V17) come from the applications alone. Applications from payments and from carried-in credits count; a credit note's or a write-off's application counts nothing. A carried-in credit is money received before the switch and held as a deposit: it counts when it is applied, as a payment kept as credit does. An application to an invoice is split over the invoice's posted income and tax lines less the credit notes against it dated on or before the application, by largest remainder, ties to the earlier account in code order (section E). A release turns around the split of the application it releases. Applying credit later counts on the application's date. Payments received and kept as credit, refunds, and carried-in credits not yet applied are customer deposits, not income. Receipts on carried-in invoices are shown on their own line, unsplit: those invoices have no lines. (`cash_basis`)
- The first quarter's sales tax is paid over by a journal entry (journal_draft 109) dated and posted April 20, 2027, as the year's fixture pays each quarter's tax. (`tax_payment_journal`)
- 6090 Bad debts (expense, subtype expense, role bad_debts) is added to the chart at setup, February 1, 2027. The year's 33 accounts are unchanged. (`new_account`)
- The plan's table lists "Close through February 28" (March 12) after event 9, but events 10 to 13 are dated March 3 to 10: the close is placed where its date puts it, after the payment of March 10. The close through March 31 is on April 14, after the payments of April 10. (`order_of_the_closes`)
- The period holds the invoicing documents, the voids, the tax rate change, the two closes and the first quarter's sales tax payment, and nothing else of the business (no rent, bills or depreciation), so its net income is the documents' alone. Every report is drawn from the ledger as it finally stands, as in the year's fixture. (`the_new_period_only`)
- The refusal reasons have names chosen here; the plan gives them in words. `invoicing.json` says each in a sentence: `date_in_closed_books`, `before_invoicing_start`, `no_lines`, `zero_line`, `quantity_not_above_zero`, `account_not_income`, `total_not_above_zero`, `taxable_below_zero`, `due_before_issue`, `no_tax_rate`, `not_a_customer`, `amount_not_above_zero`, `account_not_bank`, `invoice_other_customer`, `invoice_void`, `write_off_stands`, `application_over_open_balance`, `applications_over_payment`, `leftover_not_kept_as_credit`, `application_before_document_date`, `application_over_credit`, `credit_note_over_invoice`, `refund_over_credit`, `credit_note_names_invoice`, `already_void`, `void_before_document_date`, `credit_below_zero`, `write_off_date_too_early`, `account_not_expense`, `journal_to_receivables`, `fewer_than_two_lines`, `zero_amount`, `unbalanced`, `unknown_account`, `contact_required`. (`refusal_reasons`)
- An attempt that breaks more than one rule lists every rule it breaks; the engine may give any one of them. (`refusal_reasons_when_several_apply`)

## Moving in: February 1, 2027

Odile starts invoicing in Anvil on February 1, 2027. She enters the business's address and her customers' addresses and emails, then her five unpaid invoices and one credit from the spreadsheet as carried-in items, sets the invoice numbers to continue at 1045, adds four items and the 8% sales tax rate, adds a Bad debts account, and marks Hollis Academy of Music tax-exempt.

**The books then.** Closed through December 31, 2026 (closed again on January 22, 2027, after the late utilities bill). The last entry is J-0111; the next entry will be J-0112. On January 31, 2027 receivables are 2,119.80, all from the care home's November visit and December's work; sales tax payable is 0.00 (the last quarter of 2026 was paid on January 20).

**Addresses.** Entered first, so every document below keeps them (`kept_copies`). All are invented.

| Who | Address | Email |
|---|---|---|
| Larkspur Piano Service (the business) | 14 Larkspur Lane, Brindlewick | |
| Westbrook Community Choir | Westbrook Hall, 3 Chorister Row, Brindlewick | treasurer@westbrook-choir.test |
| Hollis Academy of Music | 220 Conservatory Way, Marrowvale | bursar@hollis-academy.test |
| Tamsin Okafor | 7 Quillfeather Close, Brindlewick | tamsin.okafor@mail.test |
| Ravi and Mei Lindqvist | 41 Orchard Bend, Marrowvale | lindqvist.family@mail.test |
| Pinecrest Senior Living | 1 Pinecrest Drive, Oxbrindle | office@pinecrest-living.test |

Each address is two lines; the comma above stands for the line break.

**Carried-in invoices** (they post nothing; old numbers kept as text). Written in this order, as invoices 1 to 5:

| Old number | Customer | Dated | Due | Amount |
|---|---|---|---|--:|
| 1041 | Westbrook Community Choir | December 31, 2026 | January 30, 2027 | 660.00 |
| 1042 | Hollis Academy of Music | December 31, 2026 | January 30, 2027 | 799.80 |
| 1043 | Tamsin Okafor | December 31, 2026 | January 30, 2027 | 165.00 |
| 1044 | Pinecrest Senior Living | December 31, 2026 | January 30, 2027 | 495.00 |
| 1038 | Pinecrest Senior Living | November 30, 2026 | December 30, 2026 | 330.00 |
| **Total** | | | | **2,449.80** |

**Carried-in credit** (it posts nothing; its own number):

| Number | Customer | Dated | Amount | Reason |
|---|---|---|--:|---|
| CI-0001 | Pinecrest Senior Living | December 22, 2026 | 330.00 | Paid ahead: the care home's check of December 22, 2026, sent for the winter visits. |

The care home's November visit was billed as 1038 on November 30, 330.00. Its check of December 22 for 330.00 came with a note: it was for the winter visits, not for 1038. Odile's spreadsheet left 1038 open and held the check as paid ahead. The ledger saw one billing of 330.00 and one receipt of 330.00, so the year's receivables for the care home are only December's 495.00. Entered here, 1038 stays open and CI-0001 holds the 330.00. CI-0001 is row 1 of the credit notes table, kind `carried_in`; it uses its own sequence (CI-, four digits, from CI-0001, no yearly reset), not the credit notes' CN- sequence.

**The check by customer on January 31, 2027:** carried-in invoices less carried-in credits equal receivables, to the cent.

| Customer | Carried-in invoices | Less carried-in credits | Net | Receivables on January 31, 2027 | Difference |
|---|--:|--:|--:|--:|--:|
| Westbrook Community Choir | 660.00 | 0.00 | 660.00 | 660.00 | 0.00 |
| Hollis Academy of Music | 799.80 | 0.00 | 799.80 | 799.80 | 0.00 |
| Tamsin Okafor | 165.00 | 0.00 | 165.00 | 165.00 | 0.00 |
| Ravi and Mei Lindqvist | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 |
| Pinecrest Senior Living | 825.00 | 330.00 | 495.00 | 495.00 | 0.00 |
| **Total** | **2,449.80** | **330.00** | **2,119.80** | **2,119.80** | **0.00** |

Pinecrest: 330.00 + 495.00 = 825.00; 825.00 − 330.00 = 495.00. Ravi and Mei Lindqvist owe nothing on January 31 and have nothing carried in. Aged on January 31, 1038 is 32 days past due (31 to 60) and the other four are 1 day past due (1 to 30); the care home's row shows 495.00 in 1 to 30, 330.00 in 31 to 60 and (330.00) of credit, 495.00 in all.

**Items:**

| Item | Description | Unit price | Account | Taxable |
|---|---|--:|---|---|
| Tuning | Piano tuning | 165.00 | 4010 Tuning | no |
| Repair labor per hour | Repair labor, per hour | 86.67 | 4020 Repairs and regulation | no |
| Regulation | Action regulation, priced each time | priced each time | 4020 Repairs and regulation | no |
| Parts | Parts, priced each time | priced each time | 4030 Parts sold | yes |

**Sales tax rate:** "Sales tax", 8% (80,000 millionths), from January 1, 2026. (The 8.25% rate from April 1, 2027 is entered on March 30.) **Customers:** every customer on the install's terms, net 30. **Hollis Academy of Music** is marked tax-exempt, with the note "Exemption certificate on file, January 2027". **New account:** 6090 Bad debts (expense, role `bad_debts`). **Numbering:** invoices continue at INV-1045; credit notes start at CN-0001.

## February 2027

February shows the first invoices with the rounding of a quantity and of the tax, a tax-exempt customer, one payment over a carried-in invoice and a new one, a carried-in credit applied, an overpayment kept as credit, and a mistake corrected by "void and copy" within the month. Every invoice keeps its customer's name, address and email and the business's name and address as entered at setup.

#### INV-1045 · Westbrook Community Choir · February 3, 2027

Two of the choir's pianos tuned and key bushings replaced. The tax on the bushings, 37.35 at 8%, is 2.988 and rounds up to 2.99.

Draft 1. Issued February 3, 2027, due March 5, 2027 (net 30). Rate in force: 8%. Bill to: Westbrook Community Choir, Westbrook Hall, 3 Chorister Row, Brindlewick, treasurer@westbrook-choir.test. From: Larkspur Piano Service, 14 Larkspur Lane, Brindlewick.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 2 | 165.00 | 330.00 | 4010 Tuning | no |
| 2 | Key bushings | 3 | 12.45 | 37.35 | 4030 Parts sold | yes |

Lines: 2 × 165.00 = 330.00; 3 × 12.45 = 37.35. Subtotal 367.35. Taxable 37.35 × 8% = 2.988, so 2.99. Total 367.35 + 2.99 = **370.34**.

**J-0112** · February 3, 2027 · Invoice INV-1045, Westbrook Community Choir · source (invoice, 6, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 370.34 |  | Westbrook Community Choir |
| 4010 Tuning |  | 330.00 |  |
| 4030 Parts sold |  | 37.35 |  |
| 2200 Sales tax payable |  | 2.99 |  |
| **Total** | **370.34** | **370.34** | |

> **Must not post** (`issue-twice`, tried February 3, 2027): Draft 1 issued a second time (a double click): the invoice it became is returned; no number is taken, nothing posts. Returns INV-1045.

#### Payment 1 · Westbrook Community Choir · February 9, 2027 · 1,030.34

One check pays December's carried-in invoice 1041 and INV-1045: one payment over two invoices, one of them carried in.

Applied: 660.00 to carried-in 1041; 370.34 to INV-1045. Into 1010 Checking, check 2231.

**J-0113** · February 9, 2027 · Payment from Westbrook Community Choir, check 2231 · source (customer_payment, 1, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 1,030.34 |  |  |
| 1200 Accounts receivable |  | 1,030.34 | Westbrook Community Choir |
| **Total** | **1,030.34** | **1,030.34** | |

> **Must not post** (`payment-form-twice`, tried February 9, 2027): The payment form sent again with the same request key: the first payment is returned; nothing posts. Returns payment 1 (J-0113).

#### INV-1046 · Hollis Academy of Music · February 10, 2027

Six of the music school's pianos tuned and hammer felts replaced. The school is tax-exempt: the felts are exempt sales and no tax is charged.

Draft 2. Issued February 10, 2027, due March 12, 2027 (net 30). Rate in force: 8%; the customer is tax-exempt ("Exemption certificate on file, January 2027").

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 6 | 165.00 | 990.00 | 4010 Tuning | no |
| 2 | Hammer felts | 4 | 18.75 | 75.00 | 4030 Parts sold | yes |

Lines: 6 × 165.00 = 990.00; 4 × 18.75 = 75.00. Subtotal 1,065.00. The customer is tax-exempt: the taxable lines, 75.00, are exempt sales; taxable amount 0.00, tax 0.00. Total 1,065.00 + 0.00 = **1,065.00**.

**J-0114** · February 10, 2027 · Invoice INV-1046, Hollis Academy of Music · source (invoice, 7, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 1,065.00 |  | Hollis Academy of Music |
| 4010 Tuning |  | 990.00 |  |
| 4030 Parts sold |  | 75.00 |  |
| **Total** | **1,065.00** | **1,065.00** | |

#### INV-1047 · Tamsin Okafor · February 12, 2027

Two and a quarter hours of repair and a damper part. 2.25 hours at 86.67 is 195.0075, which rounds to 195.01; the tax on the part, 1.904, rounds to 1.90.

Draft 3. Issued February 12, 2027, due March 14, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Repair labor, sticking keys | 2.25 | 86.67 | 195.01 | 4020 Repairs and regulation | no |
| 2 | Damper part | 1 | 23.80 | 23.80 | 4030 Parts sold | yes |

Lines: 2.25 × 86.67 = 195.0075, so 195.01; 1 × 23.80 = 23.80. Subtotal 218.81. Taxable 23.80 × 8% = 1.904, so 1.90. Total 218.81 + 1.90 = **220.71**.

**J-0115** · February 12, 2027 · Invoice INV-1047, Tamsin Okafor · source (invoice, 8, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 220.71 |  | Tamsin Okafor |
| 4020 Repairs and regulation |  | 195.01 |  |
| 4030 Parts sold |  | 23.80 |  |
| 2200 Sales tax payable |  | 1.90 |  |
| **Total** | **220.71** | **220.71** | |

#### Payment 2 · Tamsin Okafor · February 16, 2027 · 165.00

Tamsin Okafor pays December's carried-in invoice 1043 in cash, banked the same day.

Applied: 165.00 to carried-in 1043. Into 1010 Checking, cash.

**J-0116** · February 16, 2027 · Payment from Tamsin Okafor, cash · source (customer_payment, 2, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 165.00 |  |  |
| 1200 Accounts receivable |  | 165.00 | Tamsin Okafor |
| **Total** | **165.00** | **165.00** | |

#### INV-1048 · Pinecrest Senior Living · February 18, 2027

Two of the care home's pianos tuned, the first of the winter visits. (In March it turns out the visit was already billed: this invoice is voided then.)

Draft 4. Issued February 18, 2027, due March 20, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 2 | 165.00 | 330.00 | 4010 Tuning | no |

Lines: 2 × 165.00 = 330.00. Subtotal 330.00. No taxable line: tax 0.00. Total 330.00 + 0.00 = **330.00**.

**J-0117** · February 18, 2027 · Invoice INV-1048, Pinecrest Senior Living · reversed by J-0127 · source (invoice, 9, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 330.00 |  | Pinecrest Senior Living |
| 4010 Tuning |  | 330.00 |  |
| **Total** | **330.00** | **330.00** | |

#### Carried-in credit applied · Pinecrest Senior Living · February 18, 2027

The care home's carried-in credit, its check of December 22 sent for the winter visits, is applied to INV-1048 the day it is issued. Nothing posts.

Application 4: 330.00 from CI-0001 to INV-1048. No entry. CI-0001 has 0.00 left; INV-1048 is paid.

> **Must not post** (`leftover-not-ticked`, tried February 20, 2027): The care home's $1,000.00 first entered without ticking "Keep as credit": the form says it is over by $175.00 and refuses. Refused: `leftover_not_kept_as_credit`.

#### Payment 3 · Pinecrest Senior Living · February 20, 2027 · 1,000.00

The care home sends a round $1,000.00: it pays carried-in 1038 and 1044, and Odile ticks "Keep $175.00 as credit" for the rest.

Applied: 330.00 to carried-in 1038; 495.00 to carried-in 1044; kept as credit (ticked): 175.00 (1,000.00 − 330.00 − 495.00). Into 1010 Checking, check 50817.

**J-0118** · February 20, 2027 · Payment from Pinecrest Senior Living, check 50817 · source (customer_payment, 3, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 1,000.00 |  |  |
| 1200 Accounts receivable |  | 1,000.00 | Pinecrest Senior Living |
| **Total** | **1,000.00** | **1,000.00** | |

#### INV-1049 · Ravi and Mei Lindqvist · February 22, 2027

The Lindqvists' piano tuned and a bass string replaced, but the tuning is entered twice (2 instead of 1).

Draft 5. Issued February 22, 2027, due March 24, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 2 | 165.00 | 330.00 | 4010 Tuning | no |
| 2 | Bass string | 1 | 40.00 | 40.00 | 4030 Parts sold | yes |

Lines: 2 × 165.00 = 330.00; 1 × 40.00 = 40.00. Subtotal 370.00. Taxable 40.00 × 8% = 3.20. Total 370.00 + 3.20 = **373.20**.

**J-0119** · February 22, 2027 · Invoice INV-1049, Ravi and Mei Lindqvist · reversed by J-0120 · source (invoice, 10, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 373.20 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 330.00 |  |
| 4030 Parts sold |  | 40.00 |  |
| 2200 Sales tax payable |  | 3.20 |  |
| **Total** | **373.20** | **373.20** | |

#### Void of INV-1049 · February 24, 2027

The mistake is found two days later: "Void and copy to a new draft" voids INV-1049 by a reversal dated February 24, in open books, and makes draft 6 from it. Reason: "Tuning entered twice; replaced by a corrected invoice."

**J-0120** · February 24, 2027 · Void of INV-1049: Tuning entered twice; replaced by a corrected invoice. · reverses J-0119 · source (ledger_entry, 120, reversed)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable |  | 373.20 | Ravi and Mei Lindqvist |
| 4010 Tuning | 330.00 |  |  |
| 4030 Parts sold | 40.00 |  |  |
| 2200 Sales tax payable | 3.20 |  |  |
| **Total** | **373.20** | **373.20** | |

#### INV-1050 · Ravi and Mei Lindqvist · February 24, 2027

The copy, corrected to one tuning, is issued the same day and takes the next number.

Draft 6, copied from void INV-1049. Issued February 24, 2027, due March 26, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 1 | 165.00 | 165.00 | 4010 Tuning | no |
| 2 | Bass string | 1 | 40.00 | 40.00 | 4030 Parts sold | yes |

Lines: 1 × 165.00 = 165.00; 1 × 40.00 = 40.00. Subtotal 205.00. Taxable 40.00 × 8% = 3.20. Total 205.00 + 3.20 = **208.20**.

**J-0121** · February 24, 2027 · Invoice INV-1050, Ravi and Mei Lindqvist · source (invoice, 11, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 208.20 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 165.00 |  |
| 4030 Parts sold |  | 40.00 |  |
| 2200 Sales tax payable |  | 3.20 |  |
| **Total** | **208.20** | **208.20** | |

> **Must not post** (`journal-to-receivables`, tried March 1, 2027): A journal entry billing a customer after the invoicing start date: receivables move only through documents. Refused: `journal_to_receivables`.

### February 2027: the month end

**Open invoices and their status on February 28, 2027:**

| Invoice | Status | Open balance |
|---|---|--:|
| carried-in 1038 | paid | 0.00 |
| carried-in 1041 | paid | 0.00 |
| carried-in 1042 | overdue | 799.80 |
| carried-in 1043 | paid | 0.00 |
| carried-in 1044 | paid | 0.00 |
| INV-1045 | paid | 0.00 |
| INV-1046 | open | 1,065.00 |
| INV-1047 | open | 220.71 |
| INV-1048 | paid | 0.00 |
| INV-1049 | void | 0.00 |
| INV-1050 | open | 208.20 |

**Receivables and aging on February 28, 2027** (days past due; a customer's credit in its own column):

| Customer | Current | 1-30 | 31-60 | 61-90 | Over 90 | Credit | Owed (receivables) |
|---|--:|--:|--:|--:|--:|--:|--:|
| Hollis Academy of Music | 1,065.00 | 799.80 | 0.00 | 0.00 | 0.00 | 0.00 | 1,864.80 |
| Tamsin Okafor | 220.71 | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | 220.71 |
| Ravi and Mei Lindqvist | 208.20 | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | 208.20 |
| Pinecrest Senior Living | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | (175.00) | (175.00) |
| **Total** | **1,493.91** | **799.80** | **0.00** | **0.00** | **0.00** | **(175.00)** | **2,118.71** |

Open: carried-in 1042 799.80 (due January 30, 29 days past due); INV-1046 1,065.00 (due March 12, not past due); INV-1047 220.71 (due March 14, not past due); INV-1050 208.20 (due March 26, not past due). The total equals 1200 Accounts receivable on the trial balance.

**Trial balance, February 28, 2027.** Income and expense accounts show 2027 so far (January's rent included); retained earnings are worked out.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 6,897.77 |  |
| 1020 Savings | 6,085.13 |  |
| 1200 Accounts receivable | 2,118.71 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,310.00 |
| 2010 Credit card |  | 239.29 |
| 2100 Accounts payable |  | 522.70 |
| 2200 Sales tax payable |  | 8.09 |
| 2700 Van loan |  | 3,645.15 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |  |
| 3800 Retained earnings |  | 9,172.62 |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 1,815.00 |
| 4020 Repairs and regulation |  | 195.01 |
| 4030 Parts sold |  | 176.15 |
| 6010 Workshop rent | 850.00 |  |
| **Totals** | **55,451.61** | **55,451.61** |

**Income statement, February 2027:**

| | Amount |
|---|--:|
| 4010 Tuning | 1,815.00 |
| 4020 Repairs and regulation | 195.01 |
| 4030 Parts sold | 176.15 |
| **Total income** | **2,186.16** |
| **Total expenses** | **0.00** |
| **Net income** | **2,186.16** |

**Balance sheet, February 28, 2027:** total assets 24,791.61 = liabilities 4,415.23 + equity 20,376.38 (retained earnings worked out 9,172.62, net income this year 1,336.16).

## March 2027

March shows a part payment, a credit note, an invoice refused for a closed date, a discount line, the void of an invoice from the closed month, a duplicate payment kept as credit and refunded, credit applied later, and the tax rounding down.

#### Payment 4 · Hollis Academy of Music · March 3, 2027 · 500.00

A part payment: the music school pays $500.00 of carried-in invoice 1042, leaving $299.80 open.

Applied: 500.00 to carried-in 1042. Into 1010 Checking, bank_transfer Transfer 0303.

**J-0122** · March 3, 2027 · Payment from Hollis Academy of Music, bank transfer Transfer 0303 · source (customer_payment, 4, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 500.00 |  |  |
| 1200 Accounts receivable |  | 500.00 | Hollis Academy of Music |
| **Total** | **500.00** | **500.00** | |

> **Must not post** (`credit-note-over-invoice`, tried March 5, 2027): A credit note of 3 hours at 86.67 = 260.01 against INV-1047, whose total is 220.71. Refused: `credit_note_over_invoice`.

#### CN-0001 · Tamsin Okafor · on INV-1047 · March 5, 2027

The damper part is returned. The credit note takes the invoice's whole taxable amount, so its tax is exactly the invoice's tax, 1.90, at the invoice's 8%; it is applied to INV-1047 at once.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Damper part, returned | 1 | 23.80 | 23.80 | 4030 Parts sold | yes |

Lines: 1 × 23.80 = 23.80. Subtotal 23.80. Taxable 23.80 × 8% = 1.904, so 1.90 (the invoice's rate; the whole taxable amount not yet credited, so exactly the tax not yet credited). Total 23.80 + 1.90 = **25.70**. Applied to INV-1047 at once: 25.70.

**J-0123** · March 5, 2027 · Credit note CN-0001 on INV-1047, Tamsin Okafor · source (credit_note, 2, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 4030 Parts sold | 23.80 |  |  |
| 2200 Sales tax payable | 1.90 |  |  |
| 1200 Accounts receivable |  | 25.70 | Tamsin Okafor |
| **Total** | **25.70** | **25.70** | |

> **Must not post** (`over-open-balance`, tried March 8, 2027): INV-1047's original total applied after the credit note lowered its open balance to 195.01: over by 25.70. Refused: `application_over_open_balance`.

> **Must not post** (`payment-before-the-credit-note`, tried March 8, 2027): The same payment of 220.71 to INV-1047, dated March 4, the day before CN-0001. On March 4 alone INV-1047's open balance is 220.71 and it fits. From March 5 the credit note's 25.70 is applied too: 220.71 + 25.70 = 246.41 against a total of 220.71, over by 25.70 on March 5 and every later date. Refused only because later dates count (`measured_on_later_dates`): `application_over_open_balance`.

#### Payment 5 · Tamsin Okafor · March 8, 2027 · 195.01

Tamsin Okafor pays what is left of INV-1047: paid by a credit note and a payment together.

Applied: 195.01 to INV-1047. Into 1010 Checking, check 412.

**J-0124** · March 8, 2027 · Payment from Tamsin Okafor, check 412 · source (customer_payment, 5, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 195.01 |  |  |
| 1200 Accounts receivable |  | 195.01 | Tamsin Okafor |
| **Total** | **195.01** | **195.01** | |

> **Must not post** (`void-while-credit-note`, tried March 8, 2027): INV-1047 cannot be voided while CN-0001 names it. Refused: `credit_note_names_invoice`.

#### Payment 6 · Ravi and Mei Lindqvist · March 10, 2027 · 208.20

The Lindqvists pay the corrected invoice.

Applied: 208.20 to INV-1050. Into 1010 Checking, check 1906.

**J-0125** · March 10, 2027 · Payment from Ravi and Mei Lindqvist, check 1906 · source (customer_payment, 6, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 208.20 |  |  |
| 1200 Accounts receivable |  | 208.20 | Ravi and Mei Lindqvist |
| **Total** | **208.20** | **208.20** | |

**Closed through February 28, 2027**, on March 12, 2027.

> **Must not post** (`issue-into-closed`, tried March 14, 2027): Draft 7 issued with the date of the work, February 26: the books are closed through February 28. No number is taken. Refused: `date_in_closed_books`.

#### INV-1051 · Westbrook Community Choir · March 14, 2027

Four pianos tuned for the choir's spring concert, less a concert discount of $60.00 on a line of its own. Draft 7 was first given the date of the work, February 26, and refused: February is closed. Issued dated March 14, its two lines net into one line on 4010 Tuning.

Draft 7. Issued March 14, 2027, due April 13, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 4 | 165.00 | 660.00 | 4010 Tuning | no |
| 2 | Concert discount | 1 | -60.00 | -60.00 | 4010 Tuning | no |

Lines: 4 × 165.00 = 660.00; 1 × -60.00 = -60.00. Subtotal 600.00. No taxable line: tax 0.00. Total 600.00 + 0.00 = **600.00**.

**J-0126** · March 14, 2027 · Invoice INV-1051, Westbrook Community Choir · source (invoice, 12, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 600.00 |  | Westbrook Community Choir |
| 4010 Tuning |  | 600.00 |  |
| **Total** | **600.00** | **600.00** | |

#### Void of INV-1048 · March 16, 2027

INV-1048, dated February 18 in closed books, is voided by a reversal dated March 16 in open books. The $330.00 of carried-in credit applied to it is released and becomes credit again: $175.00 + $330.00 = $505.00. Reason: "Visit already billed; duplicate invoice."

Released: application 4 (330.00 from CI-0001 to INV-1048) by application 11, (330.00), reason "invoice voided".

**J-0127** · March 16, 2027 · Void of INV-1048: Visit already billed; duplicate invoice. · reverses J-0117 · source (ledger_entry, 118, reversed)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable |  | 330.00 | Pinecrest Senior Living |
| 4010 Tuning | 330.00 |  |  |
| **Total** | **330.00** | **330.00** | |

#### Payment 7 · Westbrook Community Choir · March 18, 2027 · 600.00

The choir pays INV-1051.

Applied: 600.00 to INV-1051. Into 1010 Checking, check 2240.

**J-0128** · March 18, 2027 · Payment from Westbrook Community Choir, check 2240 · source (customer_payment, 7, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 600.00 |  |  |
| 1200 Accounts receivable |  | 600.00 | Westbrook Community Choir |
| **Total** | **600.00** | **600.00** | |

#### Payment 8 · Westbrook Community Choir · March 19, 2027 · 600.00

The choir's other treasurer pays INV-1051 again. Nothing is open, so the whole $600.00 is kept as credit, ticked.

Applied: nothing; kept as credit (ticked): 600.00. Into 1010 Checking, check 0388.

**J-0129** · March 19, 2027 · Payment from Westbrook Community Choir, check 0388 · source (customer_payment, 8, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 600.00 |  |  |
| 1200 Accounts receivable |  | 600.00 | Westbrook Community Choir |
| **Total** | **600.00** | **600.00** | |

#### INV-1052 · Pinecrest Senior Living · March 20, 2027

Four of the care home's pianos tuned.

Draft 8. Issued March 20, 2027, due April 19, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 4 | 165.00 | 660.00 | 4010 Tuning | no |

Lines: 4 × 165.00 = 660.00. Subtotal 660.00. No taxable line: tax 0.00. Total 660.00 + 0.00 = **660.00**.

**J-0130** · March 20, 2027 · Invoice INV-1052, Pinecrest Senior Living · source (invoice, 13, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 660.00 |  | Pinecrest Senior Living |
| 4010 Tuning |  | 660.00 |  |
| **Total** | **660.00** | **660.00** | |

> **Must not post** (`apply-credit-closed-date`, tried March 20, 2027): The care home's credit applied with the date February 27: February is closed, and INV-1052 is dated March 20. Refused: `application_before_document_date`, `date_in_closed_books`.

#### Credit applied · Pinecrest Senior Living · March 20, 2027

The care home's $505.00 credit is applied to INV-1052 the same day, leaving $155.00 open. Nothing posts.

Oldest first: CI-0001 (December 22, 2026) has 330.00, payment 3 (February 20, 2027) has 175.00. Application 13: 330.00 from CI-0001 to INV-1052. Application 14: 175.00 from payment 3 to INV-1052. 330.00 + 175.00 = 505.00; 660.00 − 505.00 = 155.00 open. No entry.

> **Must not post** (`refund-over-credit`, tried March 24, 2027): A refund of $700.00 to the choir, whose credit is $600.00. Refused: `refund_over_credit`.

#### Refund 1 · Westbrook Community Choir · March 24, 2027 · 600.00

The duplicate $600.00 is paid back to the choir by check, out of its credit. Drawn from: 600.00 of payment 8's credit.

**J-0131** · March 24, 2027 · Refund to Westbrook Community Choir, check 1302 · source (customer_refund, 1, paid)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 600.00 |  | Westbrook Community Choir |
| 1010 Checking |  | 600.00 |  |
| **Total** | **600.00** | **600.00** | |

> **Must not post** (`void-refunded-payment`, tried March 24, 2027): The duplicate payment voided after its credit was refunded would leave the choir's credit at minus $600.00: void the refund first. Refused: `credit_below_zero`. Dated the day of the refund, it is refused on its own date too.

> **Must not post** (`void-payment-before-its-refund`, tried March 24, 2027): The same void dated March 20, before the refund of March 24. On March 20 alone the choir's credit goes from 600.00 to 0.00, not below zero. From March 24 the refund has drawn 600.00 from it: 0.00 − 600.00 = (600.00). Refused only because later dates count (`measured_on_later_dates`): `credit_below_zero`.

#### INV-1053 · Ravi and Mei Lindqvist · March 25, 2027

Regulation of the Lindqvists' piano and two bridle straps. The tax on 19.90 at 8%, 1.592, rounds down to 1.59.

Draft 9. Issued March 25, 2027, due April 24, 2027 (net 30). Rate in force: 8%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Action regulation, 2 hours | 2 | 86.67 | 173.34 | 4020 Repairs and regulation | no |
| 2 | Bridle straps | 2 | 9.95 | 19.90 | 4030 Parts sold | yes |

Lines: 2 × 86.67 = 173.34; 2 × 9.95 = 19.90. Subtotal 193.24. Taxable 19.90 × 8% = 1.592, so 1.59. Total 193.24 + 1.59 = **194.83**.

**J-0132** · March 25, 2027 · Invoice INV-1053, Ravi and Mei Lindqvist · source (invoice, 14, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 194.83 |  | Ravi and Mei Lindqvist |
| 4020 Repairs and regulation |  | 173.34 |  |
| 4030 Parts sold |  | 19.90 |  |
| 2200 Sales tax payable |  | 1.59 |  |
| **Total** | **194.83** | **194.83** | |

#### New sales tax rate · entered March 30, 2027

The state's rate rises to 8.25% from April 1; Odile enters the new rate on March 30, and the same day starts draft 10 for Tamsin Okafor. "Sales tax", 8.25% (82,500 millionths), from April 1, 2027. Nothing posts.

### March 2027: the month end

**Open invoices and their status on March 31, 2027:**

| Invoice | Status | Open balance |
|---|---|--:|
| carried-in 1038 | paid | 0.00 |
| carried-in 1041 | paid | 0.00 |
| carried-in 1042 | overdue | 299.80 |
| carried-in 1043 | paid | 0.00 |
| carried-in 1044 | paid | 0.00 |
| INV-1045 | paid | 0.00 |
| INV-1046 | overdue | 1,065.00 |
| INV-1047 | paid | 0.00 |
| INV-1048 | void | 0.00 |
| INV-1049 | void | 0.00 |
| INV-1050 | paid | 0.00 |
| INV-1051 | paid | 0.00 |
| INV-1052 | part paid | 155.00 |
| INV-1053 | open | 194.83 |

**Receivables and aging on March 31, 2027** (days past due; a customer's credit in its own column):

| Customer | Current | 1-30 | 31-60 | 61-90 | Over 90 | Credit | Owed (receivables) |
|---|--:|--:|--:|--:|--:|--:|--:|
| Hollis Academy of Music | 0.00 | 1,065.00 | 299.80 | 0.00 | 0.00 | 0.00 | 1,364.80 |
| Ravi and Mei Lindqvist | 194.83 | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | 194.83 |
| Pinecrest Senior Living | 155.00 | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | 155.00 |
| **Total** | **349.83** | **1,065.00** | **299.80** | **0.00** | **0.00** | **0.00** | **1,714.63** |

Open: carried-in 1042 299.80 (due January 30, 60 days past due); INV-1046 1,065.00 (due March 12, 19 days past due); INV-1053 194.83 (due April 24, not past due); INV-1052 155.00 (due April 19, not past due). The total equals 1200 Accounts receivable on the trial balance.

**Trial balance, March 31, 2027.** Income and expense accounts show 2027 so far (January's rent included); retained earnings are worked out.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 8,400.98 |  |
| 1020 Savings | 6,085.13 |  |
| 1200 Accounts receivable | 1,714.63 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,310.00 |
| 2010 Credit card |  | 239.29 |
| 2100 Accounts payable |  | 522.70 |
| 2200 Sales tax payable |  | 7.78 |
| 2700 Van loan |  | 3,645.15 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |  |
| 3800 Retained earnings |  | 9,172.62 |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 2,745.00 |
| 4020 Repairs and regulation |  | 368.35 |
| 4030 Parts sold |  | 172.25 |
| 6010 Workshop rent | 850.00 |  |
| **Totals** | **56,550.74** | **56,550.74** |

**Income statement, March 2027:**

| | Amount |
|---|--:|
| 4010 Tuning | 930.00 |
| 4020 Repairs and regulation | 173.34 |
| 4030 Parts sold | (3.90) |
| **Total income** | **1,099.44** |
| **Total expenses** | **0.00** |
| **Net income** | **1,099.44** |

**Balance sheet, March 31, 2027:** total assets 25,890.74 = liabilities 4,414.92 + equity 21,475.82 (retained earnings worked out 9,172.62, net income this year 2,435.60).

## April 2027

April shows the new tax rate taken by issue date, a payment recorded to the wrong customer and voided, the first quarter's sales tax paid over, a write-off with tax inside, a part payment of an invoice over two income accounts, and two credits of the same date, where the tie rule decides which is used.

#### INV-1054 · Tamsin Okafor · April 2, 2027

Drafted March 30, issued April 2: the rate in force on the issue date, 8.25%, applies. 31.00 at 8.25% is 2.5575, which rounds to 2.56.

Draft 10, made March 30, 2027. Issued April 2, 2027, due May 2, 2027 (net 30). Rate in force: 8.25%.

| # | Description | Quantity | Unit price | Amount | Account | Taxable |
|--:|---|--:|--:|--:|---|---|
| 1 | Piano tuning | 1 | 165.00 | 165.00 | 4010 Tuning | no |
| 2 | Key leads | 2 | 15.50 | 31.00 | 4030 Parts sold | yes |

Lines: 1 × 165.00 = 165.00; 2 × 15.50 = 31.00. Subtotal 196.00. Taxable 31.00 × 8.25% = 2.5575, so 2.56. Total 196.00 + 2.56 = **198.56**.

**J-0133** · April 2, 2027 · Invoice INV-1054, Tamsin Okafor · source (invoice, 15, issued)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 198.56 |  | Tamsin Okafor |
| 4010 Tuning |  | 165.00 |  |
| 4030 Parts sold |  | 31.00 |  |
| 2200 Sales tax payable |  | 2.56 |  |
| **Total** | **198.56** | **198.56** | |

#### Payment 9 · Westbrook Community Choir · April 9, 2027 · 155.00

The care home's check for $155.00 is recorded to the choir by mistake. The choir has nothing open, so it is kept as credit.

Applied: nothing; kept as credit (ticked): 155.00. Into 1010 Checking, check 50902.

**J-0134** · April 9, 2027 · Payment from Westbrook Community Choir, check 50902 · reversed by J-0135 · source (customer_payment, 9, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 155.00 |  |  |
| 1200 Accounts receivable |  | 155.00 | Westbrook Community Choir |
| **Total** | **155.00** | **155.00** | |

#### Void of payment 9 from Westbrook Community Choir · April 10, 2027

The next day the mistake is found and the payment voided: its reversal takes the $155.00 off the choir's credit. Reason: "Recorded to the wrong customer."

**J-0135** · April 10, 2027 · Void of payment 9 from Westbrook Community Choir: Recorded to the wrong customer. · reverses J-0134 · source (ledger_entry, 135, reversed)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking |  | 155.00 |  |
| 1200 Accounts receivable | 155.00 |  | Westbrook Community Choir |
| **Total** | **155.00** | **155.00** | |

#### Payment 10 · Pinecrest Senior Living · April 10, 2027 · 155.00

The same check recorded again, to the care home, paying what was left of INV-1052.

Applied: 155.00 to INV-1052. Into 1010 Checking, check 50902.

**J-0136** · April 10, 2027 · Payment from Pinecrest Senior Living, check 50902 · source (customer_payment, 10, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 155.00 |  |  |
| 1200 Accounts receivable |  | 155.00 | Pinecrest Senior Living |
| **Total** | **155.00** | **155.00** | |

**Closed through March 31, 2027**, on April 14, 2027.

> **Must not post** (`payment-into-closed`, tried April 16, 2027): A payment dated March 30 entered on April 16, after March is closed. Refused: `date_in_closed_books`.

#### Journal entry · April 20, 2027

The first quarter's sales tax is paid over, by a journal entry as in 0.7: the tax charged less the tax on the credit note and the void, $7.78.

**J-0137** · April 20, 2027 · Sales tax for January to March 2027 · source (journal_draft, 109, posted)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2200 Sales tax payable | 7.78 |  |  |
| 1010 Checking |  | 7.78 |  |
| **Total** | **7.78** | **7.78** | |

#### Write-off of INV-1053 · Ravi and Mei Lindqvist · April 28, 2027 · 194.83

The Lindqvists have moved and letters come back: INV-1053's whole open balance, tax inside, is written off to 6090 Bad debts. The tax stays as charged and paid. The amount is the invoice's open balance: nothing was applied to it before.

**J-0138** · April 28, 2027 · Write-off of INV-1053, Ravi and Mei Lindqvist · source (write_off, 1, written_off)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6090 Bad debts | 194.83 |  |  |
| 1200 Accounts receivable |  | 194.83 | Ravi and Mei Lindqvist |
| **Total** | **194.83** | **194.83** | |

> **Must not post** (`void-while-written-off`, tried April 29, 2027): INV-1053 cannot be voided while its write-off stands: undo the write-off first. Refused: `write_off_stands`.

> **Must not post** (`zero-total`, tried April 29, 2027): A tuning and a discount of the same amount: the total is $0.00. Draft 11 is then discarded. Refused: `total_not_above_zero`.

#### Payment 11 · Hollis Academy of Music · April 29, 2027 · 300.00

The school's building fund sends $300.00 with no invoice named; Odile keeps it as credit, ticked.

Applied: nothing; kept as credit (ticked): 300.00. Into 1010 Checking, bank transfer Transfer 0429-1.

**J-0139** · April 29, 2027 · Payment from Hollis Academy of Music, bank transfer Transfer 0429-1 · source (customer_payment, 11, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 300.00 |  |  |
| 1200 Accounts receivable |  | 300.00 | Hollis Academy of Music |
| **Total** | **300.00** | **300.00** | |

#### Payment 12 · Hollis Academy of Music · April 29, 2027 · 500.00

The same day the music department pays $400.00 of INV-1046, a part payment of an invoice whose lines post to two income accounts, and sends $100.00 more toward the May tunings, kept as credit, ticked.

Applied: 400.00 to INV-1046 (application 17); kept as credit (ticked): 100.00. Into 1010 Checking, bank transfer Transfer 0429-2. INV-1046's open balance: 1,065.00 − 400.00 = 665.00.

**J-0140** · April 29, 2027 · Payment from Hollis Academy of Music, bank transfer Transfer 0429-2 · source (customer_payment, 12, received)

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 500.00 |  |  |
| 1200 Accounts receivable |  | 500.00 | Hollis Academy of Music |
| **Total** | **500.00** | **500.00** | |

On the cash basis the 400.00 is split over INV-1046's lines, 990.00 on 4010 Tuning and 75.00 on 4030 Parts sold (1,065.00, no tax), by largest remainder:

| Account | Exact share | Cents kept | Remainder | Share |
|---|--:|--:|--:|--:|
| 4010 Tuning | 400.00 × 990.00 / 1,065.00 = 371.830985... | 371.83 | 0.0985... of a cent | 371.83 |
| 4030 Parts sold | 400.00 × 75.00 / 1,065.00 = 28.169014... | 28.16 | 0.9014... of a cent | 28.17 |
| **Total** | 400.00 | 399.99 | one cent left | **400.00** |

The one cent left goes to the larger remainder, 4030: 371.83 + 28.17 = 400.00.

#### Credit applied · Hollis Academy of Music · April 30, 2027

The bursar asks that $250.00 of the school's credit go to INV-1046. Nothing posts.

The school has two credits, both dated April 29: payment 11 (300.00) and payment 12's 100.00. The dates tie, so the one recorded first is used first (`oldest_first`): payment 11. Application 18: 250.00 from payment 11 to INV-1046. Payment 11 has 50.00 left, payment 12 still 100.00: the school's credit is 150.00. INV-1046's open balance: 665.00 − 250.00 = 415.00. No entry.

This is the tie case. On the cash basis the 250.00 is split over INV-1046's lines the same way:

| Account | Exact share | Cents kept | Remainder | Share |
|---|--:|--:|--:|--:|
| 4010 Tuning | 250.00 × 990.00 / 1,065.00 = 232.394366... | 232.39 | 0.4366... of a cent | 232.39 |
| 4030 Parts sold | 250.00 × 75.00 / 1,065.00 = 17.605633... | 17.60 | 0.5633... of a cent | 17.61 |
| **Total** | 250.00 | 249.99 | one cent left | **250.00** |

Had payment 12 been used first, the 250.00 would be two applications: 100.00 from payment 12 (4010 92.957..., 4030 7.042...: 92.95 + 7.04 = 99.99, the cent to 4010, whose remainder of 0.77 of a cent beats 4030's 0.42: 92.96 and 7.04) and 150.00 from payment 11 (4010 139.436..., 4030 10.563...: 139.43 + 10.56 = 149.99, the cent to 4010, 0.66 of a cent against 0.33: 139.44 and 10.56). Together 4010 232.40 and 4030 17.60, a cent apart from the rule's 232.39 and 17.61. So the order of the tie changes the cash-basis income by account, and the rule fixes it.

### April 2027: the month end

**Open invoices and their status on April 30, 2027:**

| Invoice | Status | Open balance |
|---|---|--:|
| carried-in 1038 | paid | 0.00 |
| carried-in 1041 | paid | 0.00 |
| carried-in 1042 | overdue | 299.80 |
| carried-in 1043 | paid | 0.00 |
| carried-in 1044 | paid | 0.00 |
| INV-1045 | paid | 0.00 |
| INV-1046 | overdue | 415.00 |
| INV-1047 | paid | 0.00 |
| INV-1048 | void | 0.00 |
| INV-1049 | void | 0.00 |
| INV-1050 | paid | 0.00 |
| INV-1051 | paid | 0.00 |
| INV-1052 | paid | 0.00 |
| INV-1053 | written off | 0.00 |
| INV-1054 | open | 198.56 |

**Receivables and aging on April 30, 2027** (days past due; a customer's credit in its own column):

| Customer | Current | 1-30 | 31-60 | 61-90 | Over 90 | Credit | Owed (receivables) |
|---|--:|--:|--:|--:|--:|--:|--:|
| Hollis Academy of Music | 0.00 | 0.00 | 415.00 | 299.80 | 0.00 | (150.00) | 564.80 |
| Tamsin Okafor | 198.56 | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | 198.56 |
| **Total** | **198.56** | **0.00** | **415.00** | **299.80** | **0.00** | **(150.00)** | **763.36** |

Open: carried-in 1042 299.80 (due January 30, 90 days past due); INV-1046 415.00 (due March 12, 49 days past due); INV-1054 198.56 (due May 2, not past due). Hollis has overdue invoices and 150.00 of unapplied credit at once: 415.00 + 299.80 − 150.00 = 564.80. The total equals 1200 Accounts receivable on the trial balance.

**Trial balance, April 30, 2027.** Income and expense accounts show 2027 so far (January's rent included); retained earnings are worked out.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 9,348.20 |  |
| 1020 Savings | 6,085.13 |  |
| 1200 Accounts receivable | 763.36 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,310.00 |
| 2010 Credit card |  | 239.29 |
| 2100 Accounts payable |  | 522.70 |
| 2200 Sales tax payable |  | 2.56 |
| 2700 Van loan |  | 3,645.15 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |  |
| 3800 Retained earnings |  | 9,172.62 |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 2,910.00 |
| 4020 Repairs and regulation |  | 368.35 |
| 4030 Parts sold |  | 203.25 |
| 6010 Workshop rent | 850.00 |  |
| 6090 Bad debts | 194.83 |  |
| **Totals** | **56,741.52** | **56,741.52** |

**Income statement, April 2027:**

| | Amount |
|---|--:|
| 4010 Tuning | 165.00 |
| 4030 Parts sold | 31.00 |
| **Total income** | **196.00** |
| 6090 Bad debts | 194.83 |
| **Total expenses** | **194.83** |
| **Net income** | **1.17** |

**Balance sheet, April 30, 2027:** total assets 25,886.69 = liabilities 4,409.70 + equity 21,476.99 (retained earnings worked out 9,172.62, net income this year 2,436.77).

## The period together

**Income statement, The first quarter of 2027 (January from the year's fixture, then February and March):**

| | Amount |
|---|--:|
| 4010 Tuning | 2,745.00 |
| 4020 Repairs and regulation | 368.35 |
| 4030 Parts sold | 172.25 |
| **Total income** | **3,285.60** |
| 6010 Workshop rent | 850.00 |
| **Total expenses** | **850.00** |
| **Net income** | **2,435.60** |

**Income statement, February to April 2027:**

| | Amount |
|---|--:|
| 4010 Tuning | 2,910.00 |
| 4020 Repairs and regulation | 368.35 |
| 4030 Parts sold | 203.25 |
| **Total income** | **3,481.60** |
| 6090 Bad debts | 194.83 |
| **Total expenses** | **194.83** |
| **Net income** | **3,286.77** |

February 2,186.16 + March 1,099.44 + April 1.17 = 3,286.77. The period holds only the invoicing documents and the tax payment (no rent, bills or depreciation), so this is the documents' net income alone.

**Balance sheet, April 30, 2027:**

| | Amount |
|---|--:|
| **Assets** | |
| Bank: 1010 Checking | 9,348.20 |
| Bank: 1020 Savings | 6,085.13 |
| Receivables: 1200 Accounts receivable | 763.36 |
| Fixed assets: 1500 Tools and equipment | 15,000.00 |
| Accumulated depreciation: 1510 Accumulated depreciation | (5,310.00) |
| **Total assets** | **25,886.69** |
| **Liabilities** | |
| Credit card: 2010 Credit card | 239.29 |
| Payables: 2100 Accounts payable | 522.70 |
| Other current liabilities: 2200 Sales tax payable | 2.56 |
| Long-term liabilities: 2700 Van loan | 3,645.15 |
| **Total liabilities** | **4,409.70** |
| **Equity** | |
| Owner's equity: 3010 Owner's capital | 3,000.00 |
| Owner's draws: 3020 Owner's draws | (24,500.00) |
| Opening balance equity: 3900 Opening balance equity | 31,367.60 |
| Retained earnings (worked out) | 9,172.62 |
| Net income this year | 2,436.77 |
| **Total equity** | **21,476.99** |
| **Liabilities plus equity** | **25,886.69** |

Checking moved from 4,702.43 to 9,348.20: up 4,645.77 (customers' payments less the refund and the voided payment, less the tax paid over). Hollis's two payments of April 29, 800.00, move 800.00 from receivables to checking; the trial balance's totals, the income and the tax are unchanged by them. Sales tax payable stands at 2.56, April's tax at 8.25%.

## Statements, February 1 to April 30, 2027

One per customer; the balance before is receivables on January 31, the balance after is receivables on April 30, and each line is the receivables line of one entry. Applying credit moves no balance and is not a line. A minus balance is the customer's credit.

**Westbrook Community Choir**

| Date | What | Document | Entry | Charges | Payments and credits | Balance |
|---|---|---|---|--:|--:|--:|
| January 31 | Balance before | | | | | 660.00 |
| February 3 | Invoice | INV-1045 | J-0112 | 370.34 |  | 1,030.34 |
| February 9 | Payment | Payment 1, check 2231 | J-0113 |  | 1,030.34 | 0.00 |
| March 14 | Invoice | INV-1051 | J-0126 | 600.00 |  | 600.00 |
| March 18 | Payment | Payment 7, check 2240 | J-0128 |  | 600.00 | 0.00 |
| March 19 | Payment | Payment 8, check 0388 | J-0129 |  | 600.00 | (600.00) |
| March 24 | Refund | Refund 1, check 1302 | J-0131 | 600.00 |  | 0.00 |
| April 9 | Payment | Payment 9, check 50902 | J-0134 |  | 155.00 | (155.00) |
| April 10 | Void | Void of payment 9 from Westbrook Community Choir | J-0135 | 155.00 |  | 0.00 |
| April 30 | **Balance after** | | | | | **0.00** |

**Hollis Academy of Music**

| Date | What | Document | Entry | Charges | Payments and credits | Balance |
|---|---|---|---|--:|--:|--:|
| January 31 | Balance before | | | | | 799.80 |
| February 10 | Invoice | INV-1046 | J-0114 | 1,065.00 |  | 1,864.80 |
| March 3 | Payment | Payment 4, bank transfer Transfer 0303 | J-0122 |  | 500.00 | 1,364.80 |
| April 29 | Payment | Payment 11, bank transfer Transfer 0429-1 | J-0139 |  | 300.00 | 1,064.80 |
| April 29 | Payment | Payment 12, bank transfer Transfer 0429-2 | J-0140 |  | 500.00 | 564.80 |
| April 30 | **Balance after** | | | | | **564.80** |

**Tamsin Okafor**

| Date | What | Document | Entry | Charges | Payments and credits | Balance |
|---|---|---|---|--:|--:|--:|
| January 31 | Balance before | | | | | 165.00 |
| February 12 | Invoice | INV-1047 | J-0115 | 220.71 |  | 385.71 |
| February 16 | Payment | Payment 2, cash | J-0116 |  | 165.00 | 220.71 |
| March 5 | Credit note | CN-0001 on INV-1047 | J-0123 |  | 25.70 | 195.01 |
| March 8 | Payment | Payment 5, check 412 | J-0124 |  | 195.01 | 0.00 |
| April 2 | Invoice | INV-1054 | J-0133 | 198.56 |  | 198.56 |
| April 30 | **Balance after** | | | | | **198.56** |

**Ravi and Mei Lindqvist**

| Date | What | Document | Entry | Charges | Payments and credits | Balance |
|---|---|---|---|--:|--:|--:|
| January 31 | Balance before | | | | | 0.00 |
| February 22 | Invoice | INV-1049 | J-0119 | 373.20 |  | 373.20 |
| February 24 | Void | Void of INV-1049 | J-0120 |  | 373.20 | 0.00 |
| February 24 | Invoice | INV-1050 | J-0121 | 208.20 |  | 208.20 |
| March 10 | Payment | Payment 6, check 1906 | J-0125 |  | 208.20 | 0.00 |
| March 25 | Invoice | INV-1053 | J-0132 | 194.83 |  | 194.83 |
| April 28 | Write-off | Write-off of INV-1053 | J-0138 |  | 194.83 | 0.00 |
| April 30 | **Balance after** | | | | | **0.00** |

**Pinecrest Senior Living**

| Date | What | Document | Entry | Charges | Payments and credits | Balance |
|---|---|---|---|--:|--:|--:|
| January 31 | Balance before | | | | | 495.00 |
| February 18 | Invoice | INV-1048 | J-0117 | 330.00 |  | 825.00 |
| February 20 | Payment | Payment 3, check 50817 | J-0118 |  | 1,000.00 | (175.00) |
| March 16 | Void | Void of INV-1048 | J-0127 |  | 330.00 | (505.00) |
| March 20 | Invoice | INV-1052 | J-0130 | 660.00 |  | 155.00 |
| April 10 | Payment | Payment 10, check 50902 | J-0136 |  | 155.00 | 0.00 |
| April 30 | **Balance after** | | | | | **0.00** |

The care home's balance before, 495.00, is carried-in 1038 and 1044 (825.00) less CI-0001 (330.00). Applying CI-0001 on February 18 and March 20 moves no balance and is not a line, as for any credit applied.

## The sales tax summary

Invoices by issue date, less credit notes and voids by their own dates (a void at the voided invoice's figures). Every sale in the period is at one rate, so each table has one rate row.

**February 1, 2027 to February 28, 2027**

| Rate | | Taxable sales | Exempt sales | Non-taxable sales | Tax |
|---|---|--:|--:|--:|--:|
| 8% | Invoices | 141.15 | 75.00 | 2,340.01 | 11.29 |
| 8% | less credit notes | 0.00 | 0.00 | 0.00 | 0.00 |
| 8% | less voids | 40.00 | 0.00 | 330.00 | 3.20 |
| 8% | **Net** | 101.15 | 75.00 | 2,010.01 | 8.09 |

Net tax charged 8.09. Sales tax payable moved by 8.09 from invoicing: the same amount. Whole movement: 8.09.

**March 1, 2027 to March 31, 2027**

| Rate | | Taxable sales | Exempt sales | Non-taxable sales | Tax |
|---|---|--:|--:|--:|--:|
| 8% | Invoices | 19.90 | 0.00 | 1,433.34 | 1.59 |
| 8% | less credit notes | 23.80 | 0.00 | 0.00 | 1.90 |
| 8% | less voids | 0.00 | 0.00 | 330.00 | 0.00 |
| 8% | **Net** | (3.90) | 0.00 | 1,103.34 | (0.31) |

Net tax charged (0.31). Sales tax payable moved by (0.31) from invoicing: the same amount. Whole movement: (0.31). The month is shown as it is, below zero (approved December 19, 2026): nothing is carried to another month on this page. Whether a return would carry it forward is question 16.

**January 1, 2027 to March 31, 2027**

| Rate | | Taxable sales | Exempt sales | Non-taxable sales | Tax |
|---|---|--:|--:|--:|--:|
| 8% | Invoices | 161.05 | 75.00 | 3,773.35 | 12.88 |
| 8% | less credit notes | 23.80 | 0.00 | 0.00 | 1.90 |
| 8% | less voids | 40.00 | 0.00 | 660.00 | 3.20 |
| 8% | **Net** | 97.25 | 75.00 | 3,113.35 | 7.78 |

Net tax charged 7.78. Sales tax payable moved by 7.78 from invoicing: the same amount. It also moved by (52.00) from J-0110 (January 20, 2027, "Sales tax for October to December 2026"). Whole movement: (44.22).

**April 1, 2027 to April 30, 2027**

| Rate | | Taxable sales | Exempt sales | Non-taxable sales | Tax |
|---|---|--:|--:|--:|--:|
| 8.25% | Invoices | 31.00 | 0.00 | 165.00 | 2.56 |
| 8.25% | less credit notes | 0.00 | 0.00 | 0.00 | 0.00 |
| 8.25% | less voids | 0.00 | 0.00 | 0.00 | 0.00 |
| 8.25% | **Net** | 31.00 | 0.00 | 165.00 | 2.56 |

Net tax charged 2.56. Sales tax payable moved by 2.56 from invoicing: the same amount. It also moved by (7.78) from J-0137 (April 20, 2027, "Sales tax for January to March 2027"). Whole movement: (5.22).

The first quarter's net tax, 7.78, is 2.99 (INV-1045) + 1.90 (INV-1047) + 3.20 (INV-1049) − 3.20 (its void) + 3.20 (INV-1050) + 1.59 (INV-1053) − 1.90 (CN-0001), and is what J-0137 pays over on April 20. April's 2.56 (INV-1054 at 8.25%) is still owed on April 30. The written-off INV-1053's 1.59 stays as charged and paid.

## The cash basis, from the applications (V17)

No screen shows this in 0.7; it is worked here to prove the applications are enough. Each application of a payment or of a carried-in credit is split over the invoice's income and tax lines (less its credit notes) by largest remainder; a release turns its application's split around; applying credit counts on the day it is applied. Credit notes and the write-off move no money and count nothing. Money kept as credit, and the carried-in credit, is a customer deposit until applied. Receipts on carried-in invoices are shown apart, unsplit: they have no lines, and their income is in the accrual books of 2026.

| Application | Date | Invoice | From | Amount | Split |
|--:|---|---|---|--:|---|
| 1 | February 9 | 1041 | payment 1 | 660.00 | carried in 660.00 |
| 2 | February 9 | INV-1045 | payment 1 | 370.34 | 2200 2.99; 4010 330.00; 4030 37.35 |
| 3 | February 16 | 1043 | payment 2 | 165.00 | carried in 165.00 |
| 4 | February 18 | INV-1048 | CI-0001 | 330.00 | 4010 330.00 |
| 5 | February 20 | 1038 | payment 3 | 330.00 | carried in 330.00 |
| 6 | February 20 | 1044 | payment 3 | 495.00 | carried in 495.00 |
| 7 | March 3 | 1042 | payment 4 | 500.00 | carried in 500.00 |
| 9 | March 8 | INV-1047 | payment 5 | 195.01 | 4020 195.01 |
| 10 | March 10 | INV-1050 | payment 6 | 208.20 | 2200 3.20; 4010 165.00; 4030 40.00 |
| 11 | March 16 | INV-1048 | CI-0001 | (330.00) | 4010 (330.00) |
| 12 | March 18 | INV-1051 | payment 7 | 600.00 | 4010 600.00 |
| 13 | March 20 | INV-1052 | CI-0001 | 330.00 | 4010 330.00 |
| 14 | March 20 | INV-1052 | payment 3 | 175.00 | 4010 175.00 |
| 15 | April 10 | INV-1052 | payment 10 | 155.00 | 4010 155.00 |
| 17 | April 29 | INV-1046 | payment 12 | 400.00 | 4010 371.83; 4030 28.17 |
| 18 | April 30 | INV-1046 | payment 11 | 250.00 | 4010 232.39; 4030 17.61 |

Application 8 (CN-0001) and application 16 (the write-off) count nothing.

| | February | March | April | February to April |
|---|--:|--:|--:|--:|
| Income received: 4010 Tuning | 660.00 | 940.00 | 759.22 | 2,359.22 |
| Income received: 4020 Repairs and regulation | 0.00 | 195.01 | 0.00 | 195.01 |
| Income received: 4030 Parts sold | 37.35 | 40.00 | 45.78 | 123.13 |
| **Cash-basis income** | **697.35** | **1,175.01** | **805.00** | **2,677.36** |
| Sales tax received | 2.99 | 3.20 | 0.00 | 6.19 |
| Received on carried-in invoices | 1,650.00 | 500.00 | 0.00 | 2,150.00 |
| Change in customer deposits (credit) | (155.00) | (175.00) | 150.00 | (180.00) |
| of which the carried-in credit used | (330.00) | 0.00 | 0.00 | (330.00) |
| **Cash from customers** (bank lines of payments, refunds and their voids) | **2,195.34** | **1,503.21** | **955.00** | **4,653.55** |

February 4010: 330.00 (INV-1045) + 330.00 (INV-1048, from CI-0001) = 660.00. March 4010: (330.00) released + 600.00 + 330.00 + 175.00 + 165.00 = 940.00. April 4010: 155.00 + 371.83 + 232.39 = 759.22; 4030: 28.17 + 17.61 = 45.78. Carried-in receipts in February: 660.00 + 165.00 + 330.00 + 495.00 = 1,650.00.

Deposits: February, payment 3 kept 175.00 and CI-0001's 330.00 was used: 175.00 − 330.00 = (155.00). March, payment 3's 175.00 used: (175.00); the duplicate's 600.00 came in and was refunded (0.00); CI-0001's release and its use again cancel out. April, Hollis kept 300.00 + 100.00 and used 250.00: 150.00. Over the period (180.00): the 330.00 held on January 31 used, and 150.00 held on April 30.

Each column adds up: cash-basis income + tax received + carried-in receipts + the change in deposits = the cash from customers, which is read from the bank lines of the ledger, a second path. February: 697.35 + 2.99 + 1,650.00 − 155.00 = 2,195.34. April: 805.00 + 0.00 + 0.00 + 150.00 = 955.00. Every invoice paid in full by payments has received exactly its income and tax lines (INV-1047 after its credit note: labor only).

## What must not post

Not in the ledger; inputs for the engine's tests, each worked out from the state it is tried in (the books' lock, the documents and the credit at that moment). Each changes nothing.

| Attempt | Tried | Closed through then | Outcome | Rules broken |
|---|---|---|---|---|
| `issue-twice` | February 3, 2027 | December 31, 2026 | returns existing: INV-1045 |  |
| `payment-form-twice` | February 9, 2027 | December 31, 2026 | returns existing: payment 1 (J-0113) |  |
| `leftover-not-ticked` | February 20, 2027 | December 31, 2026 | refused | `leftover_not_kept_as_credit` |
| `journal-to-receivables` | March 1, 2027 | December 31, 2026 | refused | `journal_to_receivables` |
| `credit-note-over-invoice` | March 5, 2027 | December 31, 2026 | refused | `credit_note_over_invoice` |
| `over-open-balance` | March 8, 2027 | December 31, 2026 | refused | `application_over_open_balance` |
| `payment-before-the-credit-note` | March 8, 2027 | December 31, 2026 | refused | `application_over_open_balance` (on later dates only) |
| `void-while-credit-note` | March 8, 2027 | December 31, 2026 | refused | `credit_note_names_invoice` |
| `issue-into-closed` | March 14, 2027 | February 28, 2027 | refused | `date_in_closed_books` |
| `apply-credit-closed-date` | March 20, 2027 | February 28, 2027 | refused | `application_before_document_date`, `date_in_closed_books` |
| `refund-over-credit` | March 24, 2027 | February 28, 2027 | refused | `refund_over_credit` |
| `void-refunded-payment` | March 24, 2027 | February 28, 2027 | refused | `credit_below_zero` |
| `void-payment-before-its-refund` | March 24, 2027 | February 28, 2027 | refused | `credit_below_zero` (on later dates only) |
| `payment-into-closed` | April 16, 2027 | March 31, 2027 | refused | `date_in_closed_books` |
| `void-while-written-off` | April 29, 2027 | March 31, 2027 | refused | `write_off_stands` |
| `zero-total` | April 29, 2027 | March 31, 2027 | refused | `total_not_above_zero` |

"On later dates only": measured on its own date alone, the attempt breaks no rule; it is refused because the rule is also measured on every later date with something recorded (`measured_on_later_dates`). Every other attempt is refused on its own date too. The older attempts agree with this reading: each was already refused on its own date.

## The checks

`expectations.php` checks 1769 things and writes any that fail into `expected.json` (none do); the test fails if one does. In words:

- **The year is untouched.** The script posts the year's 112 entries again from `year.json` with its own code and compares 11,492 values with `../LarkspurYear/expected.json`: every entry, the lock changes, both year closes, the numbering, every trial balance, balance sheet, retained earnings, receivables and payables at the year's 14 dates, its 18 income statements, both general ledgers and the accounting equation on each of its 396 days. All equal.
- **Every entry balances** and the whole ledger of 141 entries sums to zero; each of the 29 new entries breaks no ledger rule when posted (two lines or more, none of 0.00, every receivables line naming a customer, nothing dated on or before the lock in force when it was posted, no source event posted twice).
- **Numbers** run J-0001 to J-0140 with no gap across the year and the period, INV-1045 to INV-1054 and CN-0001 with no gap, each taken only at issue; CI-0001 is on its own sequence.
- **Each document's entry carries exactly its totals** (worked back from the entry's lines); each line's amount is the same worked two ways (whole units exactly plus the rounded fraction); each tax is within half a cent of the exact product, a tie going up; each line made from an item keeps its account and taxable choice.
- **Receivables by customer** from the ledger equal open invoices less credit after every one of the 33 events and on every one of the 90 days from January 31 to April 30; every invoice's applied amount stays between zero and its total, and every payment's and credit note's between zero and its amount, after every event.
- **Every void restores every balance:** with each document and its void left out, every account and every customer's receivables are the same on every day from the void's date. And reversing any new entry on its own date leaves every later month end as if it had never been posted.
- **The accounting equation** holds on each of the 89 days from February 1 to April 30, 2027.
- **Every report agrees with another path:** each trial balance balances; each balance sheet balances and matches a walk through the entries by type; each period's net income equals the change in net assets; the three months add up to the period, and January with February and March to the quarter; aging totals equal receivables at each month end, customer by customer; each statement starts and ends at the ledger's receivables and each line is an entry's receivables line; each sales tax summary's net tax equals the movement of 2200 from documents; the cash basis adds up to the bank lines of payments and refunds; the general ledgers end at the trial balance.
- **The carried-in invoices less the carried-in credit** equal receivables by customer on January 31, 2027, from the ledger and from the year's `expected.json`.
- **Kept copies:** every customer has an address and an email ending in .test; every document keeps the customer's and the business's details as entered.
- **The tie rule is exercised:** a credit drawn on April 30 would come from a different payment in the other order of the two credits of April 29, and the cash-basis income by account would differ by a cent.
- **Each attempt that must not post** breaks exactly the rules it names, worked out from the state then, and changes nothing; the repeated issue returns INV-1045 and the repeated payment form returns payment 1. Each is also worked with its own date alone, and exactly the two attempts marked so are refused only when later dates count.

## Compared with the plan's own working

The plan's section L gives headline figures worked by hand for the plan. Worked again here from the documents:

| Figure | Plan | Here |
|---|--:|--:|
| New entries | J-0112 to J-0138 (27) | J-0112 to J-0140 (29) |
| Invoices and credit notes | INV-1045 to INV-1054, CN-0001 | INV-1045 to INV-1054, CN-0001 (and carried-in CI-0001) |
| Receivables, April 30 | 1,563.36 | 763.36 |
| of which Hollis | 1,364.80 | 564.80 |
| of which Okafor | 198.56 | 198.56 |
| Aging April 30: current / 31-60 / 61-90 / credit | 198.56 / 1,065.00 / 299.80 / 0.00 | 198.56 / 415.00 / 299.80 / (150.00) |
| Income Feb to Apr: 4010 / 4020 / 4030 | 2,910.00 / 368.35 / 203.25 | 2,910.00 / 368.35 / 203.25 |
| Bad debts | 194.83 | 194.83 |
| Net income Feb / Mar / Apr | 2,186.16 / 1,099.44 / 1.17 | 2,186.16 / 1,099.44 / 1.17 |
| Net income from these documents | 3,286.77 | 3,286.77 |
| Net tax: first quarter / April / together | 7.78 / 2.56 / 10.34 | 7.78 / 2.56 / 10.34 |
| Checking up | 3,845.77 | 4,645.77 |

The plan's figures were worked before the decisions of December 19, 2026. Every difference comes from Hollis's two payments of April 29 (300.00 and 500.00) and the credit applied on April 30: receivables 1,563.36 − 800.00 = 763.36, Hollis 1,364.80 − 800.00 = 564.80, 31 to 60 days 1,065.00 − 400.00 − 250.00 = 415.00, credit 300.00 + 100.00 − 250.00 = 150.00, checking 3,845.77 + 800.00 = 4,645.77. The carried-in 1038 and CI-0001 change no figure in this table. Every other figure agrees. Where the plan was silent or out of date order, this fixture chose and said so in its conventions: the close through February 28 is placed after the payments of March 3 to 10 (`order_of_the_closes`); the payment recorded to Westbrook by mistake is kept as credit, ticked, as nothing of Westbrook's was open; the plan names the input `documents.json`, here `invoicing.json`; and statements are worked for all five customers, not only Westbrook and Pinecrest.

## Questions for an accountant

In addition to the 15 in `../LarkspurYear/WORKED.md`. Taken from the plan's section L (1 to 9), from working the period (10 to 15) and from the decisions of December 19, 2026 (16 onwards):

1. **Customer credit on receivables.** Pinecrest's overpayment ($175.00, then $505.00 after a void), its carried-in credit ($330.00), Westbrook's duplicate payment ($600.00) and Hollis's $150.00 on April 30 are left as a balance below zero on that customer's receivables, inside total receivables, rather than on a separate customer-credit liability. Applying the credit later then posts nothing. Acceptable, or should credits be shown apart on the balance sheet (which a report could do later without changing any entry)?
2. **Tax once per invoice.** Sales tax is worked out once per invoice on the taxable lines' total and rounded half up (INV-1045: 37.35 × 8% = 2.988, so 2.99), not line by line. Acceptable?
3. **A written-off invoice's sales tax.** INV-1053's $194.83 is written off to Bad debts with its $1.59 of tax inside; the tax stays as charged and was paid over with the first quarter. Should a write-off instead reduce sales tax payable (where the state allows bad-debt relief), or is the tax rightly part of the bad debt?
4. **A discount line.** INV-1051's "Concert discount" of $60.00 is a line with a negative price on the same income account as the tuning, so the entry shows 4010 net at $600.00. Acceptable, or should discounts go to a separate account?
5. **Voiding an invoice from a closed month.** INV-1048 (February 18, in books closed through February 28) is voided by a reversal dated March 16: February keeps the $330.00 of income and March loses it. Acceptable, or would you rather reopen February?
6. **No undeposited funds.** Payments go straight into checking, each as its own deposit; several checks banked together would not match one bank deposit line. Acceptable for this size?
7. **Carried-in invoices.** The five open invoices (1038 from November, four from December) are entered as carried-in items that post nothing, matched to receivables by customer on January 31 after taking off the carried-in credit. Is that how you would bring open invoices across?
8. **A credit note's tax rate and period.** CN-0001 (March 5) takes its invoice's 8% and its tax lowers March's tax charged, although the invoice's tax was charged in February. Had the credit note come after April 1, it would still use 8%, not the 8.25% then in force. Acceptable?
9. **A refund of credit.** The duplicate $600.00 is refunded with an entry on receivables (up) and checking (down), out of the customer's credit. Acceptable?
10. **Payments on carried-in invoices on a cash basis.** $2,150.00 received on the carried-in invoices in February and March is shown apart and not split into income, because a carried-in invoice has no lines; on an accrual basis that income was in 2026. For a cash-basis view of 2027, how would you want those receipts treated?
11. **Credit applied later on a cash basis.** $175.00 of Pinecrest's February 20 check became income only when applied to INV-1052 on March 20; Hollis's $250.00 of April 29 counted on April 30. Is the date of application the right date for cash-basis income?
12. **Aging.** Due today is not overdue; the buckets are by days past due (1 to 30, 31 to 60, 61 to 90, over 90), and carried-in 1042, exactly 90 days past due on April 30, is in 61 to 90; a customer's credit is a column of its own. Acceptable?
13. **Exempt sales.** Hollis is exempt for every invoice issued after it was marked, with the note printed on each invoice; its taxable felts are reported as exempt sales, not as non-taxable. Is that the split you would expect on the summary?
14. **Voids in the sales tax summary.** A void lowers the tax of the period it is dated in, at the voided invoice's rate, even when the invoice's tax was charged (and perhaps paid over) in an earlier period. Here both voids fall in the same quarter as their invoices; would a later-quarter void need any other treatment?
15. **A payment recorded to the wrong customer.** It is voided (a reversal of checking and receivables) and recorded again to the right customer, rather than moved. Two entries a day apart for one check: acceptable?
16. **A month of negative sales tax.** March 2027's net sales tax is (0.31): 1.59 charged on INV-1053 less 1.90 on CN-0001, whose invoice's tax was charged in February. Anvil shows the month as it is. On a monthly return, is a negative month carried forward to the next month, set against the quarter, or claimed back, and how should a report show it?
17. **A carried-in credit.** The care home's check of December 22, 2026 (330.00) was a deposit for the winter visits, not payment of the November invoice 1038. It is entered as carried-in credit CI-0001, which posts nothing, beside 1038 left open; together they net to the care home's 495.00 of receivables on January 31. Is that how you would bring a deposit across, or should 1038 be shown paid by it?
18. **The carried-in credit on a cash basis.** CI-0001's 330.00 is counted as income when it is applied (to INV-1048 on February 18, released on March 16, applied to INV-1052 on March 20), as a payment kept as credit is. The money came in December 2026. For a cash-basis view, should it count in December 2026 as a deposit and in 2027 as income when applied, as here?
19. **Two credits of the same date.** Hollis's two payments of April 29 tie on date; the one recorded first is used first. It changes which payment shows the credit used and moves a cent between 4010 and 4030 on the cash basis. Acceptable, or would you rather the customer or the person choose?
20. **Credit and overdue invoices at once.** On April 30 Hollis has 150.00 of unapplied credit and 714.80 overdue (INV-1046 415.00 and 1042 299.80). Anvil leaves the credit unapplied until someone applies it. Should a statement or the aging prompt for it, or is it right to wait for the customer's word?
