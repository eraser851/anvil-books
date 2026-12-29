# Larkspur Piano Service, February and March 2028: the estimates fixture worked by hand

**SYNTHETIC.** Larkspur Piano Service, its owner, its customers, its vendors, every document number and every figure here are invented for Anvil Books' tests. Nothing is taken from a real business, bank or person.

This page works section Q of the plan (BOOKS_ROAD_AFTER_0.9_PLAN.md, Part 2) by hand, from `estimates.json` and the six fixtures it continues. It guards `expectations.php`: the story, the estimates' figures, the entries and their numbers, the month-end balances and net income were worked before the script was run, and the script agrees to the cent. The figures of EST-0003 and EST-0004, the sales tax table and the balance sheets' totals were written out beside the script's output; each sum is shown. The trial balances' totals only the script works. Money is in dollars here; `expected.json` has cents. Every balance is at the end of the day.

**Every figure in the plan's section Q agrees with this working.** Sections P and Q leave several readings open. `CONVENTIONS.md` lists them, and which the owner ruled on December 28, 2026. None changes one of section Q's figures.

## Where the period starts: January 31, 2028

| Account | January 31 |
|---|---|
| 1010 Checking | 826.51 |
| 1020 Savings | 2,836.28 |
| 2010 Credit card | 404.20 owed |
| 1200 Accounts receivable | 165.00 (Pinecrest, INV-1061, due February 14) |
| 1300 Prepaid insurance | 535.00 |
| 2100 Accounts payable | 150.00 (Bill 13, Ashgrove) |
| 2200 Sales tax payable | 0.00 |
| 2700 Van loan | 3,313.38 |

241 entries, the last J-0240. The books are closed through December 31, 2027. Assets 14,526.79; liabilities 3,867.58; equity 10,659.21. Net income of 2028 so far (738.50). Hollis has an invoice open for 150.00 beside a credit of 150.00, as before; nothing here touches it.

## Numbers

- Estimates start at EST-0001. Estimate drafts, answers and the links to invoice drafts start at 1.
- Entries continue at J-0241, invoices at INV-1062 (row 23), invoice drafts at 20, journal drafts at 115, bills at Bill 14, bill payments at 12, transfers at 7, voids at 11, customer payments at 21, schedule answers at 15.
- Checks from checking continue at 1215.

## The seven estimates

Labor and tuning are not taxable; parts are. The tax is worked once, on the taxable lines together.

| Estimate | For | Date | Good until | Lines | Tax | Total |
|---|---|---|---|---|---|---|
| EST-0001 | Pinecrest | Feb 3 | Mar 4 | labor 2 × 340.00 = 680.00; parts 2 × 160.00 = 320.00 | 320.00 × 8.25% = 26.40 | 1,026.40 |
| EST-0002 | Pinecrest | Feb 7 | Mar 8 | labor 680.00; parts 2 × 140.00 = 280.00 | 280.00 × 8.25% = 23.10 | 983.10 |
| EST-0003 | Oxbrindle Village Hall | Feb 9 | Mar 10 | tuning 165.00; labor 3 × 86.67 = 260.01; parts 24.00 | 24.00 × 8.25% = 1.98 | 450.99 |
| EST-0004 | Hollis, tax-exempt | Feb 14 | Feb 28 | tuning 2 × 165.00 = 330.00; parts 40.00 | exempt, 0.00 | 370.00 |
| EST-0005 | Fennimore Dance Studio | Feb 18 | Mar 3 | labor 2 × 86.67 = 173.34; parts 45.00 | 45.00 × 8.25% = 3.7125, so 3.71 | 222.05 |
| EST-0006 | Okafor | Feb 28 | Mar 29 | labor 1.5 × 86.67 = 130.005, so 130.01; parts 62.00 | 62.00 × 8.25% = 5.115, so 5.12 | 197.13 |
| EST-0007 | Lindqvist | Mar 20 | Apr 19 | labor 240.00; parts 15.00 and 15.00 | 30.00 × 8.5% = 2.55 | 272.55 |

EST-0006 is issued on March 7, after the new rate began on March 1. Its own date is February 28, so it has 8.25%. At 8.5% its tax would be 5.27.

An eighth draft, for the choir, is begun on March 27 and has no lines and no good-until date. It is still a draft on March 31.

What became of each:

| Estimate | What is done with it | Reads on March 31 |
|---|---|---|
| EST-0001 | replaced on February 7 | replaced by EST-0002 |
| EST-0002 | accepted by phone February 10; parts on INV-1062, labor on INV-1064 | accepted; nothing left |
| EST-0003 | declined, dated February 16, recorded February 17 | declined |
| EST-0004 | no answer | out of date since February 29 |
| EST-0005 | out of date since March 4; accepted March 9; all on INV-1065 | accepted; nothing left |
| EST-0006 | withdrawn March 13 | withdrawn |
| EST-0007 | accepted March 20; all on INV-1067, which is void since March 22 | accepted; 270.00 left |

On its last day an offer still stands: EST-0004 reads open on February 28 and out of date on February 29, EST-0005 open on March 3 and out of date on March 4.

## From estimate to invoice

| Copied | From | Lines | Invoice draft | It becomes |
|---|---|---|---|---|
| Feb 10 | EST-0002 | both | 20 | nothing: discarded |
| Feb 11 | EST-0002 | parts | 21 | INV-1062: 280.00 + 23.10 = 303.10 |
| Feb 25 | EST-0002 | labor | 23 | INV-1064: 680.00, no tax |
| Feb 26 | EST-0002 | parts again, with the tick | 24 | nothing: discarded |
| Mar 10 | EST-0005 | both | 25 | INV-1065 |
| Mar 20 | EST-0007 | all three | 27 | INV-1067: 272.55, void on March 22 |

303.10 + 680.00 = 983.10, the total of EST-0002. Invoice drafts 22 and 26 are the monthly tuning.

EST-0005 as copied on March 10 is 218.34 before tax, with tax at 8.5%: 3.825, so 3.83, together 222.17. On the draft the labor is typed over to an hour and a half: 130.01. The invoice is 130.01 + 45.00 + 3.83 = **178.84**. The estimate keeps its 222.05 and its 8.25%.

EST-0007 and INV-1067 have the same lines and the same date, and agree to the cent. Tax is worked once for each document. With each part on an invoice of its own, 15.00 × 8.5% = 1.275 is 1.28 twice, 2.56, a cent more than the estimate's 2.55.

What each estimate says of itself, before tax:

| After | Estimate | Invoiced so far | Of it on drafts | The rest |
|---|---|---|---|---|
| whole copied, Feb 10 | EST-0002 | 960.00 | 960.00 | 0.00 |
| draft discarded, Feb 10 | EST-0002 | 0.00 | 0.00 | 960.00 |
| parts copied, Feb 11 | EST-0002 | 280.00 | 280.00 | 680.00 |
| INV-1062, Feb 11 | EST-0002 | 280.00 | 0.00 | 680.00 |
| labor copied, Feb 25 | EST-0002 | 960.00 | 680.00 | 0.00 |
| INV-1064, Feb 25 | EST-0002 | 960.00 | 0.00 | 0.00 |
| parts again, Feb 26 | EST-0002 | 960.00 | 0.00 | 0.00 |
| that draft discarded, Feb 26 | EST-0002 | 960.00 | 0.00 | 0.00 |
| INV-1065, Mar 10 | EST-0005 | 218.34 | 0.00 | 0.00 |
| INV-1067, Mar 20 | EST-0007 | 270.00 | 0.00 | 0.00 |
| its void, Mar 22 | EST-0007 | 0.00 | 0.00 | 270.00 |

## Every document and its entry

Dr raises an asset or a cost, Cr raises a debt or income. Every entry is recorded on its own date. No estimate has one.

| Entry | Date | Document | Lines |
|---|---|---|---|
| J-0241 | Feb 1 | Transfer 7, savings to checking | 1020 Cr 1,000.00; 1010 Dr 1,000.00 |
| J-0242 | Feb 1 | Bill 14, Cedar Lane, February's rent | 2100 Cr 850.00; 6010 Dr 850.00 |
| J-0243 | Feb 1 | Bill payment 12, check 1215, Bill 14 | 1010 Cr 850.00; 2100 Dr 850.00 |
| J-0244 | Feb 8 | Bill payment 13, Ashgrove, check 1216, Bill 13 | 1010 Cr 150.00; 2100 Dr 150.00 |
| J-0245 | Feb 11 | INV-1062, Pinecrest, the parts | 1200 Dr 303.10; 4030 Cr 280.00; 2200 Cr 23.10 |
| J-0246 | Feb 15 | INV-1063, Pinecrest, the monthly tuning | 1200 Dr 165.00; 4010 Cr 165.00 |
| J-0247 | Feb 21 | Payment 21, Pinecrest, INV-1061 and INV-1062 | 1010 Dr 468.10; 1200 Cr 468.10 |
| J-0248 | Feb 25 | INV-1064, Pinecrest, the labor | 1200 Dr 680.00; 4020 Cr 680.00 |
| J-0249 | Feb 29 | Journal draft 115, February's insurance | 6020 Dr 53.50; 1300 Cr 53.50 |
| J-0250 | Mar 1 | Bill 15, Cedar Lane, March's rent | 2100 Cr 850.00; 6010 Dr 850.00 |
| J-0251 | Mar 1 | Bill payment 14, check 1217, Bill 15 | 1010 Cr 850.00; 2100 Dr 850.00 |
| J-0252 | Mar 10 | INV-1065, Fennimore | 1200 Dr 178.84; 4020 Cr 130.01; 4030 Cr 45.00; 2200 Cr 3.83 |
| J-0253 | Mar 15 | INV-1066, Pinecrest, the monthly tuning | 1200 Dr 165.00; 4010 Cr 165.00 |
| J-0254 | Mar 17 | Payment 22, Pinecrest, INV-1063 and INV-1064 | 1010 Dr 845.00; 1200 Cr 845.00 |
| J-0255 | Mar 20 | INV-1067, Lindqvist | 1200 Dr 272.55; 4020 Cr 240.00; 4030 Cr 30.00; 2200 Cr 2.55 |
| J-0256 | Mar 22 | Void 11 of INV-1067 | 1200 Cr 272.55; 4020 Dr 240.00; 4030 Dr 30.00; 2200 Dr 2.55 |
| J-0257 | Mar 24 | Payment 23, Fennimore, INV-1065 | 1010 Dr 178.84; 1200 Cr 178.84 |
| J-0258 | Mar 31 | Journal draft 116, March's insurance | 6020 Dr 53.50; 1300 Cr 53.50 |

18 entries: 1 transfer, 2 bills, 3 bill payments, 6 invoices, 3 customer payments, 2 journal entries and 1 reversal. 241 + 18 = 259 entries.

## The reports before and after each event

This is the centre of the fixture. Before and after each of the 53 events, ten reports are drawn on the event's day and on March 31: the trial balance, the balance sheet, retained earnings, the income statement of the quarter, receivables by customer, payables by vendor, receivables by age, what is owed by age, the sales tax summary of the quarter, and the general ledger of the quarter.

- **30 events are an estimate's:** 8 drafts made, 1 changed, 7 issued, 5 answers, 6 copies to an invoice draft, 1 change of such a draft and 2 discards. After each, all ten are what they were.
- 23 are not. 18 of them post one entry each, and change the reports. The other five post nothing: two tuning invoices and two insurance entries made as drafts from their schedules, and the new tax rate.

On February 10 EST-0002 is accepted for 983.10, copied whole to an invoice draft, and the draft is discarded. Receivables are 165.00 before and after each of the three. The first change is INV-1062 on February 11: receivables 468.10, sales tax owed 23.10.

## Balances

| | Jan 31 | Feb 29 | Mar 31 |
|---|---|---|---|
| Checking | 826.51 | 1,294.61 | 1,468.45 |
| Savings | 2,836.28 | 1,836.28 | 1,836.28 |
| Credit card, owed | 404.20 | 404.20 | 404.20 |
| Receivables | 165.00 | 845.00 | 165.00 |
| Prepaid insurance | 535.00 | 481.50 | 428.00 |
| Payables | 150.00 | 0.00 | 0.00 |
| Sales tax owed | 0.00 | 23.10 | 26.93 |

- Checking in February: 826.51 + 1,000.00 − 850.00 − 150.00 + 468.10 = 1,294.61. In March: − 850.00 + 845.00 + 178.84 = 1,468.45.
- Receivables in February: 165.00 + 303.10 + 165.00 + 680.00 − 468.10 = 845.00. In March: + 178.84 + 165.00 + 272.55 − 845.00 − 272.55 − 178.84 = 165.00, INV-1066.
- Sales tax: 23.10, then + 3.83 + 2.55 − 2.55 = 26.93.

## Net income

| | February | March |
|---|---|---|
| 4010 Tuning | 165.00 | 165.00 |
| 4020 Repairs | 680.00 | 130.01 |
| 4030 Parts | 280.00 | 45.00 |
| 6010 Rent | (850.00) | (850.00) |
| 6020 Insurance | (53.50) | (53.50) |
| Net income | **221.50** | **(563.49)** |

The quarter: (738.50) + 221.50 − 563.49 = (1,080.49).

## The balance sheets

| | Jan 31 | Feb 29 | Mar 31 |
|---|---|---|---|
| Assets | 14,526.79 | 14,621.39 | 14,061.73 |
| Liabilities | 3,867.58 | 3,740.68 | 3,744.51 |
| Equity | 10,659.21 | 10,880.71 | 10,317.22 |

- February: assets + 468.10 − 1,000.00 + 680.00 − 53.50 = + 94.60; liabilities − 150.00 + 23.10 = − 126.90; equity + 221.50.
- March: assets + 173.84 − 680.00 − 53.50 = − 559.66; liabilities + 3.83; equity − 563.49.

## Sales tax

| | Rate | Taxable | Not taxable | Tax |
|---|---|---|---|---|
| February: INV-1062, 1063, 1064 | 8.25% | 280.00 | 845.00 | 23.10 |
| March: INV-1065, 1066, 1067 | 8.5% | 75.00 | 535.01 | 6.38 |
| March: void of INV-1067 | 8.5% | (30.00) | (240.00) | (2.55) |
| March, net | 8.5% | 45.00 | 295.01 | 3.83 |

The quarter's tax is 26.93, what 2200 holds. EST-0004's exempt parts are in no column: it is not an invoice.

## The close of February, and the year's checklist

February is closed on March 6, through February 29. A draft of EST-0006 dated in February is open then, and stops nothing. The estimate is issued the next day with its date of February 28. An invoice dated February 29 is refused on March 10.

On March 31 the checklist of the year 2028 would count no draft: every invoice and journal draft is issued, posted or discarded. EST-0004 has no answer and the choir's draft is open, and neither is counted.

## What is still due

The rent, the insurance and the tuning are answered on their days. The owner's draws of February 11 and 25 and March 10 and 24 are not. They are the due list of March 31, and nothing is recorded for them. The first two are offered on March 1, as February is closed.

## What must be refused, and what is answered with the first result

| Attempt | After | Outcome |
|---|---|---|
| The new estimate's form sent twice | the first draft | the same draft 1 |
| The draft saved from a page opened before the parts were priced | its change | refused: it was changed elsewhere |
| EST-0001 issued twice | EST-0001 | the same EST-0001; no number is used |
| EST-0001 changed | EST-0001 | refused: it is issued |
| EST-0001 accepted with a date of February 2 | EST-0001 | refused: the answer is before the estimate |
| EST-0001 accepted | EST-0002 | refused: it is replaced |
| EST-0001 copied to an invoice | EST-0002 | refused: it is replaced |
| EST-0001 replaced a second time | EST-0002 | refused: it is replaced |
| The acceptance sent twice | the answer | the same answer 1 |
| The copy of the parts sent twice | the copy | the same draft 21, and no tick is asked |
| The parts taken again, in a new form | the copy | refused: they are on draft 21 |
| The parts taken again | INV-1062 | refused: they are on INV-1062 |
| Both lines taken | INV-1062 | refused: one of them is on INV-1062 |
| No line chosen | INV-1062 | refused |
| EST-0002 replaced | INV-1062 | refused: a line of it is invoiced |
| An estimate good until a day before its date | INV-1062 | refused |
| EST-0003 copied to an invoice | its answer | refused: it is declined |
| The dance studio's invoice dated February 29 | the changed draft | refused: February is closed; the studio is still no customer |
| One line of EST-0006 copied to an invoice | its answer | refused: it is withdrawn |
| The choir's draft issued | the draft | refused: it has no lines |

20 attempts: 16 refused, 4 answered with the first result. None writes a row or uses a number.

## What each PDF says

`expected.json` gives it as text for the seven estimates, under `pdfs`. EST-0001's: "Estimate", EST-0001; Larkspur Piano Service, 14 Larkspur Lane, Brindlewick; to Pinecrest Senior Living, 1 Pinecrest Drive, Oxbrindle; February 3, 2028; good until March 4, 2028; the introduction; the two lines, the parts marked taxable; subtotal 1,000.00; "Sales tax 8.25% on $320.00", 26.40; "An invoice for this work uses the sales tax rate on the invoice's own date."; total $1,026.40; the notes and the terms. EST-0004's has "Sales tax: exempt", 0.00 and the exemption's note, and not the sentence. None says an amount due. Each is made once.

## What the story does not hold

An answer recorded over an earlier one; an answer dated in the future; an estimate declined after a part of it is invoiced; a declined or withdrawn estimate replaced; a replacement for another contact; an issued estimate with no good-until date; an invoice draft whose copied lines are removed or put in another order before it is issued; one line on two issued invoices; a contact who is a vendor asked for an estimate and invoiced; a retired contact; an estimate with nothing taxable; an estimate draft discarded; an estimate sent by email; two people copying the same line at one moment.

## Choices the plan left open

Each is said once in `estimates.json` under `conventions`, by the key in brackets. `CONVENTIONS.md` says why, and which the owner ruled on December 28, 2026.

1. **Everything that is not an estimate** is as before (`as_before`). **Ids** (`document_ids`) and **numbers** (`estimate_numbers`).
2. **Drafts** (`drafts`) and what is checked when one is issued (`what_is_checked_at_issue`).
3. **The dates**: the estimate's (`estimate_date`) and good until (`good_until`).
4. **What is kept** on the estimate (`kept_copies`), its tax (`tax_shown`), the sentence about it (`tax_sentence`) and the PDF (`pdf`).
5. **Answers** (`answers`) and the words an estimate reads (`status_words`).
6. **A changed offer** (`replacing`), and once a line is invoiced (`replacing_once_invoiced`).
7. **To an invoice**: with no answer (`invoicing_without_an_answer`), what is copied (`copying`), the links (`links`).
8. **What is invoiced so far**: what counts (`what_counts_as_invoiced`), how much (`amount_invoiced_so_far`), a line taken again (`line_taken_again`) and its tick (`the_tick`).
9. **A contact who is neither** a customer nor a vendor (`new_contact`), and when one becomes a customer (`new_customer`).
10. **A form sent again** (`same_form_twice`).
11. **The reports around each event** (`reports_unchanged`), the sales tax summary (`sales_tax_summary`), and what is owed by age (`owed_and_aging`).
12. **What the recurring fixture leaves running** (`schedules_left_running`).
13. **The close** of February (`the_close`) and the year's checklist (`year_close_checklist`).
14. **The new rate** (`rate_change`).
15. **When things are done** (`days_things_are_done`) and the order within a day (`order_within_a_day`).
16. **What was added to section Q's story** (`what_the_story_adds`), and that nothing else happens (`the_new_period_only`).
17. **Reasons** for refusing (`refusal_reasons`), and when several apply (`refusal_reasons_when_several_apply`).
