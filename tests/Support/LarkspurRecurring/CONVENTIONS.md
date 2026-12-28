# How the recurring documents fixture reads the plan

**SYNTHETIC.** This page belongs to the recurring documents fixture. It lists every place where Part 2 of BOOKS_ROAD_AFTER_0.9_PLAN.md (0.12, sections L to O) left a figure, a date, an order, a row or a refusal open, and how the fixture reads it. "G" numbers are the plan's decisions. "The fixture's own convention" means no ruling is needed. Each is stated once in `recurring.json` under `conventions`, by the key named here.

**Ruled December 27, 2026** marks a place where two reasonable readings give different figures, rows or refusals, and the owner chose one: each time the first of the two, on which the fixture was built. None changes one of section O's own figures.

## Ruled December 27, 2026

| Key | Ruled | The other reading, and what it would change |
|---|---|---|
| `skip` | **(1)** A skip is final. Section N allows a second attempt only after a void or a discarded draft. | A skip can be taken back: the draw of January 28 could be made after it, and that attempt is no longer refused. A row that takes back a skip has no place in section N's table. |
| `old_window` | **(2)** A window still open on a first attempt whose draft was discarded is refused: the attempt is used, and there is no document to answer with. | It makes a new draft as attempt 2: draft 18 and answer 3 are then made on December 15 by a window the person had forgotten. No entry changes. |
| `attempts_numbered` | **(3)** The first attempt is 1. | From 0, as for a bank line: every attempt is one lower and every key worked from it is another. Nothing else changes. |
| `year_close_checklist` | **(4)** How many dates are still due is said on the page beside the checklist, as the number of open bills is. The four stored items stay. | A fifth stored item: the close of 2027 keeps a count of 1. Tests of the ledger say there are exactly four, and earlier closes have no such item. |
| `bill_9` | **(5)** Paid in full on December 22, its due date, by check 1213. Section O does not say. | Left open: on December 31 checking is 788.51 and payables 642.00, December's money out is 1,120.00, one bill is open at the close, January's rent has check 1213, and every number after J-0223 is one lower. Net income is the same. |
| `changing_a_schedule` | **(6)** A change reaches every date not answered yet, also one already due: "touches only what is not yet made". | Only dates after the change: the draws of December 31 and January 14 still ask for an amount on January 14. With 200.00 typed, no figure changes. |
| `linking` | **(7)** An expense that another date already names is not offered again. | It is offered: one charge could answer two dates, and a month's cost would be missing without a word. Nothing in this story changes. |

Ruling 8 is under "Schedules and their dates" (`retiring_a_schedule`). Ruling 9 is about two places that are **not in the story**; they are named under "Not read here".

## Numbers, sources and words

| Key | Read here as | From |
|---|---|---|
| `document_ids` | The new tables start at 1, older ones continue. | The earlier fixtures |
| `entry_numbers` | One sequence, in the order of recording. | The ledger |
| `sources` | Each document's own source; nothing new. | Section N |
| `memos` | The older patterns; the automatic reversal has the ledger's own words for one with no memo. | Section M: "Reversal unchanged" |
| `request_keys` | The first 32 characters of the SHA-256 of a text with the schedule, the due date and the attempt. | Section N says from what; the text is the fixture's own convention, after the bank's |
| `line_order` | As for every document of its kind. | The earlier fixtures |
| `contacts_on_lines` | As for every document of its kind; Ashgrove on both lines of the accrual. | The earlier fixtures; the accrual's is the fixture's own convention |

## Schedules and their dates

| Key | Read here as | From |
|---|---|---|
| `schedule_rows` | The columns of section N. A vendor's own bill number is not kept: it is typed each time. | Section N |
| `made_from` | Told for the story only; no column holds it. | Section N has none |
| `date_rule` | The day of the first date, or the month's last; weeks by days; a number of times counts dates and not documents. | Section L; what a time is, is the fixture's own convention |
| `due_list` | By due date, then by schedule. A date before the schedule was made is due as well. | Section L: "the dates up to today with no answer yet"; the order is the fixture's own convention |
| `document_date` | The due date, whatever the day; the first open date when that is closed, and the occurrence keeps its due date. | Section L |
| `amount_left_empty` | Typed on the form; it is the whole amount and its one line's. | Section L |
| `retiring_a_schedule` | It lists nothing more. **Ruled December 27, 2026 (8):** retiring makes the next version, as a change does, so an old page cannot change a retired schedule. | Section N: "retired at", and "a version, so an old page cannot undo a newer change"; the other reading leaves the version as it was, and nothing else changes |
| `retired_account` | The date is listed with what to repair, making it is refused, skipping it is taken. | Section L |

## Answers

| Key | Read here as | From |
|---|---|---|
| `answers` | One row each; for an invoice or a journal entry it names the draft and is not changed when that is issued or posted. | Section N: insert-only, "written with the draft" |
| `same_date_in_two_windows` | The second is answered with the first's document, a void one too. | Section N; the ruling for bills that a form sent again gives its first result |
| `void_and_due_again` | A new row with the next attempt. | Section N |

## The reversing entry and the close

| Key | Read here as | From |
|---|---|---|
| `reversing_entry` | "Reverse on" the entry's own day is refused; two entries in one transaction, or neither. Of the two dates only the entry's can be in closed books alone. | Section M and N: "after the entry's date", "both dates must be in open books" |
| `the_accrual` | One journal draft, not a schedule, recorded on December 31. | Section O |
| `the_close` | January 10, in one step from October 31, with no closing entry. | Section O; the year fixture |

## The story

| Key | Read here as | From |
|---|---|---|
| `bills_and_payments` | December's and January's rent are paid the day they are recorded; Ashgrove's bill stays open. | The fixture's own convention |
| `rent_typed_over` | 950.00 on the form alone, and a void on January 4. | The fixture's own convention: section O asks for a void and the date due again |
| `customer_payment` | Oldest due first. | The bills fixture's ruling 3 |
| `bank_line` | Typed by hand and recorded as an expense. | Section O: "recorded from the bank" |
| `days_things_are_done` | Said by each event. | The earlier fixtures |
| `order_within_a_day` | The order of the events. | The earlier fixtures |
| `what_the_story_adds` | Each added event and what needs it. | The fixture's own convention |
| `the_new_period_only` | Nothing else happens. | Section O: "from these alone" |

## What is shown

| Key | Read here as | From |
|---|---|---|
| `owed_and_aging` | The columns of the bills and the invoicing fixtures. | Those fixtures |
| `money_out` | Schedules, skips and links count nothing. | Section N: nothing new posts |
| (the general ledger) | The one range here runs from December into January, so an income or cost account starts again at zero on January 1, 2028, as the app's general ledger shows a new fiscal year. Corrected December 27, 2026, when the replay through the services showed the first working had run those balances on; 24 running balances changed and no amount. | `docs/accounting.md`: "starts again at zero in a new fiscal year" |
| `accountants_questions` | Built as question 9 recommends. | The plan's question 9 |
| `refusal_reasons` | The fixture's own names. | The earlier fixtures |
| `refusal_reasons_when_several_apply` | Each attempt breaks one rule. | The earlier fixtures |

## Not read here

- **"Void and copy" of a document made from a schedule. Ruled December 27, 2026 (9):** the copy answers the date as its next attempt. The void makes the date due again, and the copy is a document like it; unless the copy answered the date, it would stand on the due list and could be made twice. The fixture voids without a copy.
- **A journal entry made from a schedule and then reversed. Ruled December 27, 2026 (9):** the date stays answered, and the page says so. An entry is not voided, and section N names only a void and a discarded draft. The fixture reverses no such entry.
- **Whether a draft with a wrong "Reverse on" can be saved.** The attempts here are attempts to post it.
