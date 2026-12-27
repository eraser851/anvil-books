# How the bills fixture reads the plan

**SYNTHETIC.** This page belongs to the bills fixture. It lists every place where Part 2 of BOOKS_ROAD_AFTER_0.9_PLAN.md (0.11, sections A to K) left a figure, a date, a sign, an order or an identity open, and how the fixture reads it. "G" numbers are the plan's decisions, approved December 26, 2026. "The fixture's own convention" means no ruling was needed. Each is stated once in `bills.json` under `conventions`, by the key named here.

**Ruled December 26, 2026** marks a place where two reasonable readings give different figures, rows or refusals, and the owner chose one. Only ruling 2 changes section K's table as first written, in two rows: Ashgrove and Cedar Lane change places on checks 1208 and 1209 and on J-0201 and J-0202. No amount, balance or total depends on any of the six.

## Ruled December 26, 2026

| Key | Ruled | The other reading, and what it would change |
|---|---|---|
| `terms_and_due_dates` | **Ruled December 26, 2026 (1).** A bill of a vendor with no terms is due on its own date, so Bill 1 is due October 1 and Bill 6 October 29. | Typed later dates, or a default of 30 days: Bill 6's 120.00 is "not due" on October 31 and not "1 to 30 days late", and Home's late bill that day is gone. No total changes. |
| `payment_run` | **Ruled December 26, 2026 (2).** A run pays vendor by vendor in the order of the vendors' names, the order the page shows: the contacts' names compared without case, ties by contact id. Ashgrove Accounting comes before Cedar Lane Properties. | By contact id, as the fixture was first built and as the plan's table first had it: Cedar Lane comes first, so J-0201 with J-0202, checks 1208 with 1209, payments 1 with 2 and applications 1 with 2 change places. |
| `customer_payment` | **Ruled December 26, 2026 (3).** Hollis's 914.80 is applied oldest due first, 299.80 + 415.00 + 200.00, though it holds a credit; INV-1056 stays open for 150.00 beside a credit of 150.00. | The credit is used on INV-1056 first, and the payment clears the three: 299.80 + 415.00 + 200.00 again, with one more application and nothing open. Entries and receivables are the same. |
| `void_and_copy` | **Ruled December 26, 2026 (4).** A corrected copy of a bill payment remembers the payment it copies, in a nullable `copied_from` as a bill's: Bill payment 7's row names Bill payment 6, and every other is empty. | No column, as section I first had it: nothing in the rows says that Bill payment 7 is a copy. |
| `money_out` | **Ruled December 26, 2026 (5).** A refund of a vendor's credit lowers money out, as a vendor refund does: November's is 1,438.00. | It is left out: November's money out is 1,468.00 and not 1,438.00. |
| `check_numbers` | **Ruled December 26, 2026 (6).** The number suggested is one more than the number of the check dated latest from that account, of any kind; if several share that latest date, the largest number among them. So 1208 and 1209, 1210, 1211. | One more than the largest number ever used on the account: 1303, because of the customer's refund by check 1302 on March 24. One more than the largest used for money out to a vendor, as the fixture was first built: the same four numbers. |

## Numbers, sources and words

| Key | Read here as | From |
|---|---|---|
| `document_ids` | New tables start at 1, older ones continue; the carried-in bill is Bill 1. | Section K's own numbers |
| `entry_numbers` | One sequence, in the order of recording. | Section K: J-0197 to J-0220 |
| `sequence_for_kind` | The four new kinds take the journal sequence. | Section H |
| `sources` | The four sources of section H; none for a carried-in bill. | Section H |
| `memos` | Wording for the four kinds and their labels. | The fixture's own convention, after the expenses fixture |
| `request_keys` | The event's key; a run's payments have the run's key and the vendor's; a bank line's has the bank plan's text. | Sections I and J |
| `vendor_numbers` | Invented. | The fixture's own convention |

## Lines

| Key | Read here as | From |
|---|---|---|
| `line_order` | Payables first on a bill and a credit, the money first on a payment and a refund; a payment has one payables line. | Section H |
| `vendor_on_lines` | On every line of the new kinds. | Section H |
| `line_memos` | Copied from the form's line; none on the money and payables lines. | The fixture's own convention, after the expenses fixture |
| `allowed_accounts` | An expense's accounts, less payables. | G7 |

## Days and order

| Key | Read here as | From |
|---|---|---|
| `days_things_are_done` | On the date each carries, but for Bill 1: dated October 1, entered October 2. | The fixture's own convention |
| `order_within_a_day` | The order of section K's table. | Section K |
| `the_close` | November 4, through October 31, in one step from June 30. | Section K says November 4; one step because no close came between |
| `the_new_period_only` | Nothing the table does not list. | Section K's net income |

## Bills, payments and credits

| Key | Read here as | From |
|---|---|---|
| `same_number_twice` | Trimmed, without case; void bills and bills with no number left out. | G12; the comparison is the fixture's own convention |
| `payables_start` | Fixed once a bill exists; payables then move only through these documents. | G4 |
| `carried_in` | Owed from its own date; compared with the ledger on the day before the start. | Section E |
| `check_numbers` (what counts) | Void checks count, by the date the check carries; a number that is not all digits does not, and neither does a check that puts money in. | The fixture's own convention; no void check, and no such number, is in the story |
| `methods` | Bank transfer where the plan names none; "other" from the bank's line. | The fixture's own convention; a check for Corliss would break 1210 and 1211 |
| `leftover_and_credits` | A credit on payables, held by the payment. | G8; question 1 for the accountant |
| `vendor_credits` | Lowers its lines' accounts on its own date; those on one bill never above its total. | Section C; question 2 for the accountant |
| `applications` | Dated, never below nothing left on any later date. | Section I |
| `voids` | A payment's or credit's void releases what it settled; a bill with something applied is not voided. | G13; question 3 for the accountant |
| `bank_line` | One typed line; nothing else of October and November is at the bank yet. | The fixture's own convention |

## What is shown

| Key | Read here as | From |
|---|---|---|
| `owed_and_aging` | Late from the day after the due date; credits in a column apart. | Section G |
| `home` | Due from today to seven days from today. | The fixture's own convention; the one bill on the edge (Bill 4, on November 10) is paid by then |
| `paid_to_vendors` | A payment counts whole on its day; a refunded credit takes its amount off. | Section G |
| `open_bill_notice` | The vendor's open bills on the form's date. | Section F |

## Attempts and questions

| Key | Read here as | From |
|---|---|---|
| `refusal_reasons` | The fixture's own names; a test maps them to the app's. | The fixture's own convention |
| `refusal_reasons_when_several_apply` | Every broken rule is listed; each attempt here breaks one. | The fixture's own convention |
| `accountants_questions` | Built as the plan recommends; `WORKED.md` lists what another answer changes. | Section K and the plan's questions 1 to 3 |
