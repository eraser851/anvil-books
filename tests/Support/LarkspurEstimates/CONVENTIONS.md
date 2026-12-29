# How the estimates fixture reads the plan

**SYNTHETIC.** This page belongs to the estimates fixture. It lists every place where Part 2 of BOOKS_ROAD_AFTER_0.9_PLAN.md (0.13, sections P and Q) left a figure, a date, an order, a row or a refusal open, and how the fixture reads it. "G" numbers are the plan's decisions. "The fixture's own convention" means no ruling is needed. Each is stated once in `estimates.json` under `conventions`, by the key named here.

**Ruled December 28, 2026** marks a place where two reasonable readings give different figures, rows or refusals, and the owner chose one: each time the first of the two, on which the fixture was built. None changes one of section Q's own figures.

## Ruled December 28, 2026: what an owner would see

| Key | Ruled | The other reading, and what it would change |
|---|---|---|
| `what_counts_as_invoiced` | **(1)** A line counts from the moment it is copied to an invoice draft, until that draft is discarded or its invoice is void. How much of it is on a draft is said apart. Section P: "follows the draft to its invoice", "a discarded draft no longer counts". | Only issued invoices count. Then the parts can be taken a second time while they are on draft 21, with no tick: that attempt is no longer refused. After each copy "invoiced so far" stays as it was until the invoice is issued: 0.00, not 280.00, after the copy of February 11. |
| `amount_invoiced_so_far` | **(2)** The estimate's own amounts: a line taken is taken whole, whatever is typed over in the invoice draft. | The invoice's own amounts. EST-0005 then reads 175.01 invoiced and 43.33 left, in place of 218.34 and 0.00, though the work is done and nothing more will be invoiced. `expected.json` gives this figure too, as `invoiced_in_fact_before_tax`. |
| `line_taken_again` | **(3)** A line taken again with the tick is shown twice and counted once. | Counted each time: on February 26 EST-0002 reads 1,240.00 invoiced of 960.00, and the rest is (280.00) until the draft is discarded. |
| `new_contact` | **(4)** A contact may be neither a customer nor a vendor. Section P: a contact "that is not a customer yet". Today the app refuses such a contact ("Mark ... a customer, a vendor or both."), so this rule of the contacts changes. | The rule stays, and a new contact is marked a customer when it is added. Then the village hall is a customer though it never bought anything, and "becomes one with the first invoice, not before" has a meaning only for a vendor. No figure changes. |
| `new_customer` | **(5)** The contact becomes a customer when the first invoice is issued. | When the lines are copied to the draft: the dance studio is a customer before its invoice is issued, and stays one if the draft is discarded. No figure changes. |
| `invoicing_without_an_answer` | **(6)** An estimate with no answer, or out of date, may be copied to an invoice. A declined or withdrawn one may not until a new answer is recorded. | Only an accepted one may be: every copy in this story is of an accepted estimate, so nothing here changes, but work agreed by a nod needs one more step. Or any may be: the attempts on EST-0003 and EST-0006 are no longer refused. |
| `replacing_once_invoiced` | **(7)** An estimate with a line on an invoice or an invoice draft is not replaced. | It may be: then the new estimate's draft for EST-0002 is taken, and nothing says that its parts are invoiced already. That attempt is no longer refused. |
| `replacing` | **(8)** A replaced estimate takes no answer, is not copied to an invoice and is not replaced again. An answered one may be replaced. | An old offer can still be answered or invoiced after a new one: the three attempts on EST-0001 after EST-0002 are no longer refused, and one piece of work could be invoiced from both. |

## Ruled December 28, 2026: small ones

| Key | Ruled | The other reading, and what it would change |
|---|---|---|
| `answers` | **(9)** The answer recorded last counts. | The one with the latest date counts. No estimate here has two answers, so nothing changes. |
| `good_until` | **(10)** The offer stands on its last day and is out of date from the next. | Out of date on the day itself: EST-0004 on February 28 and EST-0005 on March 3. |
| `what_is_checked_at_issue` | **(11)** A good-until date before the estimate's date is refused, as an invoice's due date is; none at all is allowed. | It is taken, and the estimate is out of date from the start: that attempt is no longer refused. |
| `copying` | **(12)** The invoice draft is dated the day it is copied, takes the install's note, and does not name the estimate. The estimate's introduction, notes and terms stay behind. | They are copied, or the invoice says "Estimate EST-0002". Only words change. |
| `tax_shown` | **(13)** The sentence about the invoice's rate is there only when tax is shown. | On every estimate: EST-0004's PDF has it too. |
| `replacing` | **(14)** The old estimate reads replaced when the new one is issued. | When its draft is made: an offer still standing would read replaced by one the customer has not seen, and a discarded draft would have to give it back. |
| `the_tick` | **(15)** The tick is one for the form and is not kept. | A column on the link says it was given. One row here has it. |

## Numbers and rows

| Key | Read here as | From |
|---|---|---|
| `as_before` | Everything that is not an estimate follows the earlier fixtures. | The earlier fixtures |
| `document_ids` | The new tables start at 1, older ones continue. | The earlier fixtures |
| `estimate_numbers` | EST-, four digits, never starting again; taken at issue. | Section P: "EST-0001", `Sequences::define`; the four digits and no yearly start are an invoice's |
| `drafts` | An invoice draft's rules: unfinished is allowed, a version, a form key. An issued draft stays and names its estimate. | Section P: "as an invoice's" |
| `links` | One row for each line copied, with its place in the draft as it was copied. | Section P: `estimate_invoicings` |
| `same_form_twice` | The first result again. An answer has a key of its own for it, which section P does not list. | As everywhere in the books |
| `refusal_reasons` | The fixture's names. | The fixture's own convention |
| `refusal_reasons_when_several_apply` | Every rule broken is listed; each attempt here breaks one. | The earlier fixtures |

## What an estimate says

| Key | Read here as | From |
|---|---|---|
| `estimate_date` | The draft's, also in closed books. | Section P: "Lock date does not apply" |
| `kept_copies` | As they stand on the day it is issued. | Section P; the day is an invoice's |
| `tax_sentence` | "An invoice for this work uses the sales tax rate on the invoice's own date." | The meaning is section P's; the words are the fixture's own until the mockup is approved |
| `pdf` | Text and no checksum; the forms of an invoice's PDF. | Section P says what is stored; the rest is the fixture's own convention |
| `status_words` | Replaced, then the latest answer, then out of date, then open. An estimate that is declined, withdrawn or replaced still shows what is left of it. | Section P's words; the order is the fixture's own convention |

## The story

| Key | Read here as | From |
|---|---|---|
| `schedules_left_running` | Rent made and paid, insurance made and posted, tuning made and issued, each on its day. The four draws are not answered and stay due. | Section L: nothing is recorded by itself. The fixture's own convention: the rent and the insurance are real costs of these months, and the draws show a date that waits |
| `rate_change` | 8.5% from March 1, entered on February 24. | Section P: the rate in force on the estimate's date, and the invoice's on its own; a rate that never changes shows neither |
| `the_close` | February, on March 6. | Section P: the lock date does not apply |
| `year_close_checklist` | Read on March 31, 2028; no year is closed. | Section P: an open estimate or draft never blocks a year close |
| `days_things_are_done` | The day each event says. | The earlier fixtures |
| `order_within_a_day` | The order of the events. | The earlier fixtures |
| `what_the_story_adds` | What section Q does not name, with the rule each shows. | Section P |
| `the_new_period_only` | Nothing else happens. | The earlier fixtures |

Section Q gives no dates, no descriptions, no quantities and no good-until dates; those in the story are the fixture's own. Its labor of 680.00 is 2 × 340.00 and its parts are 2 × 160.00, then 2 × 140.00. Section Q does not say when EST-0002's invoices are paid, nor that they are.

## What is shown

| Key | Read here as | From |
|---|---|---|
| `reports_unchanged` | Ten reports, before and after every event, on its day and on March 31. | Section Q names six; payables, retained earnings, what is owed by age and the general ledger are added |
| `sales_tax_summary` | As the invoicing fixture's; a void on its own date. | The invoicing fixture |
| `owed_and_aging` | As before. | The earlier fixtures |

## Not read here

These are in section P's reach and not in the story, so the fixture says nothing about them: an answer dated in the future; declining an estimate after a part of it is invoiced; replacing a declined or withdrawn estimate; a replacement for another contact; copied lines removed from the invoice draft or put in another order (the link holds the place at the copy, so what it then names has to be decided); the void of an invoice whose lines were then taken again; "Void and copy" of an invoice that came from an estimate; two processes copying the same line at one moment; an estimate sent by email.
