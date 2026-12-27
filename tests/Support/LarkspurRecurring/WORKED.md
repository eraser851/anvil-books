# Larkspur Piano Service, December 2027 and January 2028: the recurring documents fixture worked by hand

**SYNTHETIC.** Larkspur Piano Service, its owner, its customers, its vendors, every document number and every figure here are invented for Anvil Books' tests. Nothing is taken from a real business, bank or person.

This page works section O of the plan (BOOKS_ROAD_AFTER_0.9_PLAN.md, Part 2) by hand, from `recurring.json` and the five fixtures it continues. It guards `expectations.php`: the story, the entries and their numbers, the ids, the month-end balances, assets, liabilities and equity, net income, what is owed and what vendors were paid were worked before the script existed, and the script agrees to the cent. The trial balance totals, the due list day by day and the year's income statement were written out beside the script's output; each sum is shown so that a reader can follow it, except the year's accounts one by one, which only the script works. Money is in dollars here; `expected.json` has cents. Every balance is at the end of the day.

**Every figure in the plan's section O agrees with this working.** Section O leaves several readings open; `CONVENTIONS.md` lists them, and which the owner ruled on December 27, 2026. None of them changes one of section O's figures.

## Where the period starts: November 30, 2027

| Account | November 30 |
|---|---|
| 1010 Checking | 1,638.51 |
| 1020 Savings | 4,586.28 |
| 2010 Credit card | 284.20 owed |
| 1200 Accounts receivable | 165.00 (Pinecrest, INV-1059, due September 3) |
| 1300 Prepaid insurance | 642.00 (all of Bill 9) |
| 2100 Accounts payable | 642.00 (Bill 9, Brightwater, due December 22) |
| 1500 Tools and equipment, less 1510 depreciation | 15,474.00 less 5,310.00 |
| 2700 Van loan | 3,313.38 |

221 entries, the last J-0220. The books are closed through October 31, 2027. Assets 17,195.79; liabilities 4,239.58; equity 12,956.21. Net income of 2027 so far (5,036.01). Hollis has an invoice open for 150.00 beside a credit of 150.00, as the bills fixture left it; nothing here touches it.

## Numbers

- Entries continue at J-0221, bills at Bill 10, bill payments at 9, expenses at 34, transfers at 6, voids at 10, customer payments at 20, bank imports at 8, bank lines at 23, matches at 22.
- Invoice drafts continue at 17 and journal drafts at 112; the next invoice is INV-1060.
- Schedules are 1 to 5: rent, hosting, insurance used, monthly tuning, owner's draw. Answers are 1 to 14.
- Checks from checking continue at 1212, one more than November 10's 1211.

## The five schedules and their dates

All are made on December 1, 2027.

| Schedule | Kind | Amount | How often | Dates |
|---|---|---|---|---|
| 1 Rent | bill, Cedar Lane, 6010 | 850.00 | monthly from Dec 1 | Dec 1, Jan 1, Feb 1, Mar 1 ... |
| 2 Hosting | expense on the card, Pellbrook, 6120 | 120.00 | monthly from Dec 29 | Dec 29, Jan 29, Feb 29, Mar 29 ... |
| 3 Insurance used | journal entry, 6020 and 1300 | 53.50 | monthly from Dec 31, 12 times | below |
| 4 Monthly tuning | invoice, Pinecrest, 4010 | 165.00 | monthly from Dec 15 | Dec 15, Jan 15, Feb 15, Mar 15 ... |
| 5 Owner's draw | expense from savings, 3020 | left empty, then 200.00 | every 2 weeks from Dec 17 | Dec 17, Dec 31, Jan 14, Jan 28, Feb 11 ... |

The insurance, 12 × 53.50 = 642.00, all of Bill 9:

| Time | Date | Prepaid after it |
|---|---|---|
| 1 | December 31, 2027 | 588.50 |
| 2 | January 31, 2028 | 535.00 |
| 3 | February 29, 2028 | 481.50 |
| 4 | March 31, 2028 | 428.00 |
| 5 | April 30, 2028 | 374.50 |
| 6 | May 31, 2028 | 321.00 |
| 7 | June 30, 2028 | 267.50 |
| 8 | July 31, 2028 | 214.00 |
| 9 | August 31, 2028 | 160.50 |
| 10 | September 30, 2028 | 107.00 |
| 11 | October 31, 2028 | 53.50 |
| 12 | November 30, 2028 | 0.00 |

Each date is worked from December 31. Worked from the date before, the fourth would be March 29. Only the first two are in the story.

## Every document and its entry

Dr raises an asset or a cost, Cr raises a debt or income. "Recorded" is given when it is not the entry's own date.

| Entry | Date | Recorded | Document | Lines |
|---|---|---|---|---|
| J-0221 | Dec 1 | | Bill 10, Cedar Lane, due Dec 1 | 2100 Cr 850.00; 6010 Dr 850.00 |
| J-0222 | Dec 1 | | Bill payment 9, Cedar Lane, check 1212, Bill 10 | 1010 Cr 850.00; 2100 Dr 850.00 |
| none | Dec 15 | | Invoice draft 17, discarded the same day | nothing posts |
| J-0223 | Dec 15 | Dec 17 | INV-1060 from draft 18, Pinecrest, due Jan 14 | 1200 Dr 165.00; 4010 Cr 165.00 |
| J-0224 | Dec 22 | | Bill payment 10, Brightwater, check 1213, Bill 9 | 1010 Cr 642.00; 2100 Dr 642.00 |
| J-0225 | Dec 28 | Dec 29 | Expense 34, Pellbrook, from bank line 23 | 2010 Cr 120.00; 6120 Dr 120.00 |
| J-0226 | Dec 31 | | Journal draft 113, December's bookkeeping | 6100 Dr 150.00; 2300 Cr 150.00 |
| J-0227 | Jan 1 | Dec 31 | its reversal, posted ahead | 6100 Cr 150.00; 2300 Dr 150.00 |
| J-0228 | Dec 17 | Jan 3 | Expense 35, the draw of December 17 | 1020 Cr 150.00; 3020 Dr 150.00 |
| J-0229 | Jan 1 | Jan 3 | Bill 11, Cedar Lane, a mistake | 2100 Cr 950.00; 6010 Dr 950.00 |
| J-0230 | Jan 4 | | Void 10 of Bill 11 | 2100 Dr 950.00; 6010 Cr 950.00 |
| J-0231 | Jan 1 | Jan 4 | Bill 12, Cedar Lane, due Jan 1 | 2100 Cr 850.00; 6010 Dr 850.00 |
| J-0232 | Jan 4 | | Transfer 6, savings to checking | 1020 Cr 1,200.00; 1010 Dr 1,200.00 |
| J-0233 | Jan 4 | | Bill payment 11, Cedar Lane, check 1214, Bill 12 | 1010 Cr 850.00; 2100 Dr 850.00 |
| J-0234 | Jan 8 | | Bill 13, Ashgrove, due Jan 8 | 2100 Cr 150.00; 6100 Dr 150.00 |
| J-0235 | Dec 31 | Jan 10 | Journal draft 112, December's insurance | 6020 Dr 53.50; 1300 Cr 53.50 |
| J-0236 | Jan 1 | Jan 14 | Expense 36, the draw of December 31 | 1020 Cr 200.00; 3020 Dr 200.00 |
| J-0237 | Jan 14 | | Expense 37, the draw of January 14 | 1020 Cr 200.00; 3020 Dr 200.00 |
| J-0238 | Jan 15 | Jan 17 | INV-1061 from draft 19, Pinecrest, due Feb 14 | 1200 Dr 165.00; 4010 Cr 165.00 |
| J-0239 | Jan 20 | | Payment 20, Pinecrest, check 51602, INV-1059 and INV-1060 | 1010 Dr 330.00; 1200 Cr 330.00 |
| J-0240 | Jan 31 | | Journal draft 114, January's insurance | 6020 Dr 53.50; 1300 Cr 53.50 |

20 entries: 4 bills, 3 bill payments, 4 expenses, 2 invoices, 1 customer payment, 1 transfer, 3 journal entries and 2 reversals. 221 + 20 = 241 entries.

## Every answer

| No. | Schedule | Due date | Attempt | Answer | Names | Recorded |
|---|---|---|---|---|---|---|
| 1 | Rent | Dec 1 | 1 | made | Bill 10 | Dec 1 |
| 2 | Monthly tuning | Dec 15 | 1 | made | invoice draft 17, discarded | Dec 15 |
| 3 | Monthly tuning | Dec 15 | 2 | made | invoice draft 18 | Dec 17 |
| 4 | Hosting | Dec 29 | 1 | linked | Expense 34 | Dec 29 |
| 5 | Insurance used | Dec 31 | 1 | made | journal draft 112 | Dec 31 |
| 6 | Owner's draw | Dec 17 | 1 | made | Expense 35 | Jan 3 |
| 7 | Rent | Jan 1 | 1 | made | Bill 11, void | Jan 3 |
| 8 | Rent | Jan 1 | 2 | made | Bill 12 | Jan 4 |
| 9 | Owner's draw | Dec 31 | 1 | made | Expense 36, dated Jan 1 | Jan 14 |
| 10 | Owner's draw | Jan 14 | 1 | made | Expense 37 | Jan 14 |
| 11 | Monthly tuning | Jan 15 | 1 | made | invoice draft 19 | Jan 17 |
| 12 | Owner's draw | Jan 28 | 1 | skipped, no reason | nothing | Jan 31 |
| 13 | Hosting | Jan 29 | 1 | skipped, "The website was given up in December." | nothing | Jan 31 |
| 14 | Insurance used | Jan 31 | 1 | made | journal draft 114 | Jan 31 |

Twelve dates came due and each has one answer that stands; two of them have a first answer that does not.

## The due list on each day Odile opens it

| Day | On opening | At the end of the day |
|---|---|---|
| Dec 1 | nothing: no schedule yet | nothing; Rent Dec 1 stood on it until it was made |
| Dec 15 | Monthly tuning Dec 15 | Monthly tuning Dec 15, attempt 2 |
| Dec 17 | Monthly tuning Dec 15; Draw Dec 17 | Draw Dec 17 |
| Dec 22 | Draw Dec 17 | Draw Dec 17 |
| Dec 29 | Draw Dec 17; Hosting Dec 29 | Draw Dec 17 |
| Dec 31 | Draw Dec 17; Insurance Dec 31; Draw Dec 31 | Draw Dec 17; Draw Dec 31 |
| Jan 3 | Draw Dec 17; Draw Dec 31; Rent Jan 1 | Draw Dec 31 |
| Jan 4 | Draw Dec 31 | Draw Dec 31 |
| Jan 8 | Draw Dec 31 | Draw Dec 31 |
| Jan 10 | Draw Dec 31 | Draw Dec 31, now offered dated January 1 |
| Jan 14 | Draw Dec 31, dated January 1; Draw Jan 14 | nothing |
| Jan 17 | Monthly tuning Jan 15 | nothing |
| Jan 20 | nothing | nothing |
| Jan 31 | Draw Jan 28; Hosting Jan 29, repair 6120; Insurance Jan 31 | nothing |

- **December 29.** Once the card's line is recorded, the hosting line says that Expense 34, dated December 28, may be the one: the same vendor and amount, one day apart.
- **January 4.** Rent January 1 is on the list again from the void until the bill is made a second time.
- The draw's amount is empty until January 14 and 200.00 from then on, for the two dates already due too.

## Balances

| | November 30 | December 31 | January 31 |
|---|---|---|---|
| Checking | 1,638.51 | 146.51 | 826.51 |
| Savings | 4,586.28 | 4,436.28 | 2,836.28 |
| Card owed | 284.20 | 404.20 | 404.20 |
| Receivables | 165.00 | 330.00 | 165.00 |
| Prepaid insurance | 642.00 | 588.50 | 535.00 |
| Payables | 642.00 | 0.00 | 150.00 |
| 2300, accrued | 0.00 | 150.00 | 0.00 |

- Checking: 1,638.51 - 850.00 - 642.00 = 146.51; then + 1,200.00 - 850.00 + 330.00 = 826.51.
- Savings: 4,586.28 - 150.00 = 4,436.28; then - 200.00 - 1,200.00 - 200.00 = 2,836.28.
- Card: 284.20 + 120.00 = 404.20. Prepaid: 642.00 - 53.50 - 53.50 = 535.00.
- Receivables: 165.00 + 165.00 = 330.00; then + 165.00 - 330.00 = 165.00.
- On December 31 as Odile saw it that evening, savings had 150.00 more and prepaid insurance 53.50 more: the draw of December 17 and the insurance were recorded in January. Every figure here is from the books as they finally stand.

## Net income

| Account | December | January |
|---|---|---|
| 4010 Tuning | 165.00 | 165.00 |
| 6010 Workshop rent | 850.00 | 850.00 |
| 6020 Insurance | 53.50 | 53.50 |
| 6100 Legal and accounting fees | 150.00 | 0.00 (150.00 less 150.00) |
| 6120 Website and software | 120.00 | 0.00 |
| **Net income** | **(1,008.50)** | **(738.50)** |

January's rent is 950.00 - 950.00 + 850.00. The year 2027: (5,036.01) - 1,008.50 = (6,044.51).

## The balance sheets

| | December 31 | January 31 |
|---|---|---|
| Checking and savings | 4,582.79 | 3,662.79 |
| Receivables | 330.00 | 165.00 |
| Prepaid insurance | 588.50 | 535.00 |
| Tools less depreciation | 10,164.00 | 10,164.00 |
| **Assets** | **15,665.29** | **14,526.79** |
| Card | 404.20 | 404.20 |
| Payables | 0.00 | 150.00 |
| 2300 | 150.00 | 0.00 |
| Van loan | 3,313.38 | 3,313.38 |
| **Liabilities** | **3,867.58** | **3,867.58** |
| **Equity** | **11,797.71** | **10,659.21** |

Equity moves by net income and the draws: 12,956.21 - 1,008.50 - 150.00 = 11,797.71; 11,797.71 - 738.50 - 400.00 = 10,659.21.

The trial balance is 59,230.55 on each side on December 31: November's 59,437.55, less 1,492.00 and 150.00 out of checking and savings and 53.50 of prepaid, and more by 165.00 of receivables, 150.00 of draws, 850.00, 53.50, 150.00 and 120.00 of costs. On January 31 it is 47,838.29: 826.51 + 2,836.28 + 165.00 + 535.00 + 15,474.00 + 27,098.00 of draws + 850.00 + 53.50. It is lower because the costs of 2027 are no longer on it.

## The close of 2027

- **Refused on January 10:** journal draft 112, made from the insurance schedule, is dated December 31. One draft is dated in the year.
- **Closed the same day,** once it is posted, through December 31, 2027, in one step from October 31.
- **No closing entry is written.** The books hold 236 entries, the last J-0235; the trial balance is 59,230.55 on each side; the year's net income is (6,044.51).
- **Beside the four checks** the page says that one date of the year is still due, the draw of December 31, and that no bill is open. Neither stops the close.
- **After it,** retained earnings are 9,172.62 - 6,044.51 = 3,128.11, every income and cost account starts at nothing on January 1, and a document dated in 2027 is refused. The draw of December 31 is offered dated January 1.

## What is owed

| | December 31 | January 3 | January 31 |
|---|---|---|---|
| What Larkspur owes | nothing | Cedar Lane 1,800.00, 2 days late: Bill 11 for 950.00 and Bill 12 for 850.00 | Ashgrove 150.00, 23 days late (Bill 13, due January 8) |

January 3 shows both rent bills: both are dated January 1, and the void is dated January 4.

| Receivables | December 31 | January 31 |
|---|---|---|
| Pinecrest | INV-1059 165.00, 119 days late (over 90); INV-1060 165.00, not due | INV-1061 165.00, not due (February 14) |
| Hollis | INV-1056 150.00, over 90 days late, less a credit of 150.00 | the same |
| **Total** | **330.00** | **165.00** |

## What vendors were paid, and money out

- December: rent 850.00, Brightwater 642.00, Pellbrook 120.00 on the card, a draw 150.00: 1,762.00.
- January: rent 850.00 and draws 400.00: 1,250.00.
- The year 2027: 12,720.44 to November 30 + 1,762.00 = 14,482.44, of it 1,283.95 by card. Cedar Lane 5,337.75 + 850.00 = 6,187.75; Brightwater 642.00; Pellbrook 480.00 + 120.00 = 600.00; no vendor 2,063.00 + 150.00 = 2,213.00. The others are as on November 30.
- The year 2028 to January 31: Cedar Lane 850.00, no vendor 400.00: 1,250.00.

A link and a skip count nothing, and the void bill is not in it.

## What must be refused, and what is answered with the first result

| After | On | Attempt | Result |
|---|---|---|---|
| Bill 10 is made | Dec 1 | The same date in a second window | Bill 10 |
| | Dec 1 | The same date skipped | `date_answered` |
| Bill 10 is paid | Dec 1 | January's rent | `date_not_due_yet` |
| Draft 17 is made | Dec 15 | The same date in a second window | invoice draft 17 |
| Draft 17 is discarded | Dec 15 | The first window again | `attempt_is_over` |
| December's hosting is linked | Dec 29 | "This is the one" sent twice | answer 4 |
| | Dec 29 | The date made as well | `date_answered` |
| Draft 112 is made | Dec 31 | The accrual reversed on December 30 | `reverse_on_not_after_entry` |
| | Dec 31 | The accrual reversed on December 31 | `reverse_on_not_after_entry` |
| The accrual is posted | Dec 31 | Post pressed twice | J-0226 and J-0227 |
| | Jan 3 | The draw with no amount | `amount_not_above_zero` |
| Bill 11 is voided | Jan 4 | The first window of January's rent again | Bill 11, void |
| Bill 13 is recorded | Jan 8 | The accrual reversed again by hand | `already_reversed` |
| | Jan 10 | The year closed | `checklist_failed` |
| The year is closed | Jan 10 | An entry of December 31 reversed on February 1 | `date_in_closed_books`; neither posts |
| The draw is changed | Jan 14 | The draw of December 31 kept on that date | `date_in_closed_books` |
| | Jan 14 | The draw changed from a page of version 1 | `schedule_changed_elsewhere` |
| The draw of January 28 is skipped | Jan 31 | The skip sent twice | answer 12 |
| | Jan 31 | The skipped date made | `date_answered` |
| | Jan 31 | January's hosting made on the retired 6120 | `retired_account` |
| The hosting schedule is retired | Jan 31 | The insurance for January 30 | `not_a_schedule_date` |

21 attempts: 15 refused and 6 answered with the first result. None writes anything or takes a number or an id.

## The accountant's question

Question 9 of the plan is open, and the figures are built as it recommends. Another answer would change these and no others.

1. **The accrual's reversal on the first of the next month.** Were it reversed when the bill comes, January 8: J-0227 is recorded and numbered then, so J-0228 to J-0233 are one number lower, and from January 1 to 7 liabilities and the cost on 6100 are 150.00 higher. December 31 and January 31 are the same.
2. **Insurance by equal months.** By days, December 1, 2027 to November 30, 2028 is 366 days: December takes 642.00 × 31 / 366 = 54.38 and the two months together 108.75, so January takes 54.37 and prepaid insurance is 533.25 on January 31. Net income is then (1,009.38) and (739.37). A schedule with one amount could not make it.

## What the story does not hold

Rules of sections L to N that no event or attempt here shows, so that a test needs a case of its own: a last date; a number of times used up; a yearly bill (every 12 months); a retired contact; an expense seven days from the due date and one eight days from it; two expenses that may both be the one; a bill's schedule linked to an expense; a linked expense voided, and the date due again; an issued invoice made from a schedule voided; a journal entry made from a schedule and then reversed; "Void and copy" of a document made from a schedule; a schedule retired while a date is due; a change of the first date or of how often; a draft with "Reverse on" saved and edited before it is posted; a reversing entry whose first date is still open and whose books are closed before it is posted; the same date made by two people at one moment.

## Choices the plan left open

Each is said once in `recurring.json` under `conventions`, by the key in brackets. `CONVENTIONS.md` says why, and which the owner ruled on December 27, 2026.

1. **Ids** (`document_ids`), **entry numbers** in the order of recording (`entry_numbers`), **sources** (`sources`) and **memos** (`memos`).
2. **Lines**: their order (`line_order`) and the contact on them (`contacts_on_lines`).
3. **What a schedule keeps** (`schedule_rows`), and what it was made from (`made_from`).
4. **The dates** (`date_rule`), the due list (`due_list`) and the date a document takes (`document_date`).
5. **An amount left empty** (`amount_left_empty`).
6. **The answers** (`answers`), their attempts (`attempts_numbered`), their keys (`request_keys`), two windows (`same_date_in_two_windows`) and an old one (`old_window`).
7. **When a date is due again** (`void_and_due_again`), and that a skip is final (`skip`).
8. **"This is the one"** (`linking`).
9. **Changing** a schedule (`changing_a_schedule`) and **retiring** one (`retiring_a_schedule`); a retired account (`retired_account`).
10. **The reversing entry** (`reversing_entry`) and the accrual of the story (`the_accrual`).
11. **Bill 9** is paid on the day it is due (`bill_9`); the other bills and their payments (`bills_and_payments`), and the rent typed over (`rent_typed_over`).
12. **Pinecrest's payment** (`customer_payment`) and **the bank's line** (`bank_line`).
13. **When things are done** (`days_things_are_done`) and the order within a day (`order_within_a_day`).
14. **The close** (`the_close`) and what its checklist keeps (`year_close_checklist`).
15. **What is owed**, late and in which column (`owed_and_aging`), and money out (`money_out`).
16. **What was added to section O's story** (`what_the_story_adds`), and that nothing else happens (`the_new_period_only`).
17. **The accountant's question** (`accountants_questions`).
18. **Reasons** for refusing (`refusal_reasons`), and when several apply (`refusal_reasons_when_several_apply`).
