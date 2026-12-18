# Larkspur Piano Service, 2026, worked by hand

> **SYNTHETIC.** Larkspur Piano Service, its owner, its customers and vendors, and every figure and event on this page are invented for Anvil Books' tests. Nothing is taken from any real business or person. Nothing here is accounting or tax advice.

Anvil Books' ledger fixture, written before any ledger code: the books of a one-person piano tuning and repair business from the day they move in from a spreadsheet, January 1, 2026, to January 31, 2027. It follows the framework plan's section L and its decisions F1 to F26 as approved on December 18, 2026. It is meant to be read by an accountant without reading any code: every entry is written out below in journal form, with a sentence saying what happened.

## What is in this folder

| File | What it holds |
|---|---|
| [year.json](year.json) | The input: the chart of accounts, the contacts, the business's own facts, the choices the plan left open ("conventions"), every entry in the order it is posted, the closes and the reopen, and 16 attempts that must not post. |
| [expectations.php](expectations.php) | Works out every expected figure from `year.json` alone, with no Books code and no framework: whole cents in PHP integers, no fractions anywhere. It also checks every invariant (below) and writes `expected.json`. |
| `expected.json` | What `expectations.php` writes: each entry with its number, the trial balance, balance sheet, retained earnings, receivables and payables by contact at every month end, the income statement for each month, quarter and the year, every account's ledger, and the accounting equation for each day. Not edited by hand. |
| `WORKED.md` | This page. |

```
php tests/Support/LarkspurYear/expectations.php          writes expected.json
php tests/Support/LarkspurYear/expectations.php --check  fails if expected.json is stale or a check fails
```

`tests/Feature/LarkspurYearExpectationsTest.php` runs the same comparison, checks the shape of `year.json` with code of its own, and holds the hand-worked figures below as written-out numbers.

## Words used here

Each is defined once, in plain words.

- **Account:** a named place where one kind of money is tracked (Checking, Workshop rent). **Chart of accounts:** the list of them, each with a code.
- **Entry:** one dated event in the books, with two or more **lines**; a line is one account and one amount. **Posting** an entry writes it into the books for good.
- **Debit and credit:** the two sides of every entry. Debits always equal credits, so the entry **balances**. An asset or an expense grows with a debit; a liability, equity or income grows with a credit. In the files an amount is one signed number, plus for a debit and minus for a credit; on this page they are two columns.
- **Normal side:** the side an account grows on. A **contra account** grows on the other side of its group: accumulated depreciation (an asset account that counts down) and owner's draws (an equity account that counts down).
- **Asset:** what the business owns or is owed. **Liability:** what it owes. **Equity:** what is left for the owner. **The accounting equation:** assets equal liabilities plus equity, on every day.
- **Income** (revenue): what the business earned. **Expense:** what it used up to earn it. **Net income:** income less expenses for a period (a loss if negative). **Cost of sales:** expenses that go with each sale (here, the parts used); **gross profit** is income less cost of sales.
- **Receivable:** money a customer owes for work already billed. **Payable:** money owed to a vendor for a bill already received.
- **Accrual basis:** income counts when the work is billed and expenses when they are incurred, not when money moves. This ledger is accrual.
- **Prepaid expense:** paid now for something used later; it is an asset until it is used. **Accrued expense:** used now but not yet billed; it is recorded as a liability until the bill comes.
- **Depreciation:** spreading the cost of a tool over the years it is used. **Accumulated depreciation** is the total spread so far.
- **Owner's capital:** money the owner puts into the business. **Owner's draws:** money the owner takes out for herself. Neither is income or expense.
- **Opening balance equity:** where the owner's stake lands when the books move in from somewhere else: the difference between the assets and the liabilities moved in.
- **Retained earnings:** the profit of earlier years that stayed in the business. Here it is **worked out on every report, never posted**: there is no closing entry.
- **Trial balance:** every account's balance on a date, in a Debit or a Credit column; the two columns must total the same. **General ledger:** one account's lines between two dates with the running balance. **Balance sheet:** assets, liabilities and equity on a date. **Income statement:** income and expenses over a period.
- **Reversal:** a new entry with every line of an earlier one turned around. It cancels the earlier entry without changing it; the earlier entry stays as it was, marked "reversed by".
- **Lock date ("closed through"):** nothing dated on or before it can be posted, and no reversal can be dated on or before it. An entry dated in closed books stays as it is, but it can still be reversed by a new entry dated after the lock date: an old mistake is corrected in open books, never by touching the closed period. **Closing** raises the lock date to a month end; **the year close** raises it to the year's last day after a short checklist; **reopening** lowers it, with a reason. Every change is kept.
- **Draft:** an entry still being written. It can be changed or thrown away, takes no number and is not in the books; posting it makes it an entry, and the draft stays behind, read-only, as the record of where the entry came from.
- **Source event:** what caused an entry, named by three things: the kind of document (here a draft, the opening balances, or an earlier entry being reversed), which one, and what happened to it (posted, reversed). Each source event posts at most once, so a double click or a repeated request cannot post the same thing twice: the second attempt gets back the entry already posted.
- **Fingerprint check:** each posted entry carries a fingerprint, a code worked out from its number, date, source, memo and lines together with the previous entry's fingerprint. The check works every fingerprint out again and compares; if any entry was changed outside the program (by a database tool or a bad restore, say), the codes no longer match and the check names the entry. It is evidence that nothing was altered, not a lock.

## The rules used

`expectations.php` lists them as B1 to B8 in its header:

- Every entry balances to the cent, has at least two lines and no line of $0.00; no line on an unknown or retired account. A line on receivables or payables names a contact (the fixture's own rule; see the choices below).
- Numbers are given when an entry posts, in posting order, with no gap: `OB-0001` for the opening entry, `J-0001` onwards for everything else.
- Nothing dated in closed books is posted, and no reversal is dated in closed books; an entry dated in closed books can be reversed by an entry dated after the lock date. Nothing but the opening entry is dated before January 1, 2026; once January 1, 2026 is closed, the opening entry is corrected only by ordinary entries.
- A balance on a date is the sum of the account's lines dated on or before it. Income and expense accounts count from the start of the fiscal year of the date (the fiscal year is the calendar year).
- Retained earnings on a date = whatever is posted to 3800 Retained earnings (nothing, here) + the net income of every earlier fiscal year. Net income this year is shown on its own line.
- Statements show each amount on its account's normal side; an amount in brackets is on the other side (accumulated depreciation, owner's draws, a loss).
- Receivables and payables by contact are the lines on 1200 and 2100, added up by the contact each line names.

### Choices the plan left open, assumed here

All of them are in `year.json` under `conventions` (or, for the business's own facts, `business.facts`), so a different answer is a change to one place and a re-run of the script.

- Neither sequence restarts each year, so the late December bill posted on January 22, 2027 is J-0111, after January 2027's J-0109 and J-0110. Padding is four digits, as the plan's example "J-0042". (`sequences`)
- Reversals take numbers from the journal sequence (`J-`); there is no separate reversal sequence. (`sequence_for_kind`)
- Entry ids are 1, 2, 3 ... in posting order (the opening entry 1). (`entry_ids`)
- Sources: the opening entry is (`opening`, 0, `posted`); a journal entry is (`journal_draft`, the draft's id, `posted`), drafts made in the order their entries post; a reversal is (`ledger_entry`, the reversed entry's id, `reversed`). (`sources`)
- An income or expense account's general ledger starts each fiscal year at zero, as its trial-balance figure does. (`ledger_income_and_expense_restart_each_fiscal_year`)
- Retained earnings' own general ledger shows only what is posted to it (nothing); the worked-out figure is on the trial balance and the balance sheet. (`retained_earnings_ledger`)
- Every report is drawn from the ledger as it finally stands: the reports as of December 31, 2026 include the late bill posted in 2027. The figures as the year was first closed are given only in "Closing the year". (`reports_drawn_from`)
- Receivables and payables by contact are the lines on 1200 and 2100 only; Northgate Savings Bank, named on the van loan's lines, is not a payable. (`role_accounts_by_contact`)
- **A rule of the fixture's own, not in the plan:** every line on receivables (1200) and payables (2100) names a contact, and a line there without one is refused (`contact_required`). The plan's list of refusals (section E) does not hold this rule; it is marked so the plan's owner can adopt it or drop it. (`contact_required_on_role_accounts`)
- Other lines may name a contact or not (rent names Cedar Lane Properties, fuel names Corliss Fuel and Auto); most checking and card lines name none. (`contacts_on_other_lines`)
- The lock date is read as the plan's section F now says it: nothing dated on or before it posts and no reversal is dated on or before it, but an entry dated in closed books can be reversed by an entry dated after it (March's card charges, J-0045, reversed by J-0054 in April). The opening entry is the exception once its date is closed. (`lock_date_and_reversals`)
- A retired account refuses any new line once retired, whatever the entry's date. (`retired_accounts`)
- A mistake is corrected on the day it is found: the reversal and the corrected entry are dated that day, not on the mistaken entry's date. (`corrections_dated`)
- The fixture closes the books each quarter (April 14, July 14 and October 14) and the year on January 12, 2027, as a person might; the plan requires only that a closed period refuses postings. (`closes`)
- The reopen lowers the lock to November 30, 2026 (the plan says only that it lowers it). (`reopen_closed_through`)
- The chart is the fixture's own 33 accounts, numbered in the plan's ranges. It is not the starter chart, which is still to be drawn up for Tony to read. Interest earned (8010) is income of the subtype "other income" and interest paid (8510) is an expense of the subtype "other expense", so both sit in the 8000s as the plan places other income and expense. (`chart`)
- The van is part of 1500 Tools and equipment at the move-in, as the plan's opening trial balance has no separate vehicle account. (`van_in_tools_and_equipment`)
- The refusal reasons have names chosen here; the plan gives them in words. `year.json` says each in a sentence: `fewer_than_two_lines`, `zero_amount`, `unbalanced`, `unknown_account`, `retired_account`, `before_books_start`, `date_in_closed_books`, `reversal_before_original`, `already_reversed`, `opening_entry_locked`, `not_a_month_end`, `reason_required`, `contact_required`. (`refusal_reasons`)
- A case that breaks two rules lists both, and the engine may give either. (`refusal_reasons_when_several_apply`)

## The business

Odile Brandt tunes and repairs pianos for choirs, a music school, a care home and families, from a rented workshop with one van. Its fiscal year is the calendar year, in US dollars. Its own facts, invented, are in `year.json` under `business.facts`:

- **Sales tax** of 8% is charged on parts only (tuning and repair labor are not taxed) and paid over each quarter, in the month after. Parts are priced in whole dollars, so the tax is always whole cents: no rounding is needed anywhere in the year.
- **The van loan:** $7,500.00 owed at the move-in, $350.00 a month, 6% a year worked monthly as the balance owed times 0.5%, half a cent rounded up; the rest of each payment reduces the balance.
- **Insurance:** $2,280.00 paid on January 5 for the calendar year, used up at $190.00 a month.
- **Depreciation**, straight line and monthly: the tools and equipment of the move-in $150.00 a month; the press bought March 10 for $2,400.00 over five years, $40.00 a month from April (the first full month after the purchase).
- **Utilities:** Cedar Lane Properties, the landlord, reads the workshop's meters and bills each month's utilities near the month's end; each bill is paid the next month with the rent. Each month therefore carries its own utilities: January $214.80, February $205.35, March $188.60, April $166.25, May $154.90, June $174.70, July $192.40, August $198.15, September $171.30, October $182.65, November $205.10, December $237.75; $2,291.95 for the year. June's bill comes late and is accrued at the month end; December's comes after the year is closed.

**The chart of accounts** (33 accounts; the ones with a role are the accounts the engine and later documents find without asking):

| Code | Account | Type | Subtype | Normal side | Role |
|---|---|---|---|---|---|
| 1010 | Checking | asset | bank | debit |  |
| 1020 | Savings | asset | bank | debit |  |
| 1050 | Undeposited funds | asset | other current asset | debit | undeposited funds |
| 1060 | Card processor clearing | asset | other current asset | debit | card processor clearing |
| 1200 | Accounts receivable | asset | receivable | debit | receivables |
| 1300 | Prepaid insurance | asset | other current asset | debit |  |
| 1500 | Tools and equipment | asset | fixed asset | debit |  |
| 1510 | Accumulated depreciation | asset | accumulated depreciation | credit (contra) |  |
| 2010 | Credit card | liability | credit card | credit |  |
| 2100 | Accounts payable | liability | payable | credit | payables |
| 2200 | Sales tax payable | liability | other current liability | credit | sales tax payable |
| 2300 | Accrued expenses | liability | other current liability | credit |  |
| 2700 | Van loan | liability | long term liability | credit |  |
| 3010 | Owner's capital | equity | owners equity | credit |  |
| 3020 | Owner's draws | equity | owners draws | debit (contra) |  |
| 3800 | Retained earnings | equity | retained earnings | credit | retained earnings |
| 3900 | Opening balance equity | equity | opening balance equity | credit | opening balance equity |
| 4010 | Tuning | income | income | credit |  |
| 4020 | Repairs and regulation | income | income | credit |  |
| 4030 | Parts sold | income | income | credit |  |
| 5010 | Parts used | expense | cost of sales | debit |  |
| 6010 | Workshop rent | expense | expense | debit |  |
| 6020 | Insurance | expense | expense | debit |  |
| 6030 | Van fuel and upkeep | expense | expense | debit |  |
| 6040 | Bank fees | expense | expense | debit |  |
| 6050 | Office supplies | expense | expense | debit |  |
| 6060 | Phone and internet | expense | expense | debit |  |
| 6065 | Workshop utilities | expense | expense | debit |  |
| 6070 | Advertising | expense | expense | debit |  |
| 6080 | Depreciation | expense | expense | debit |  |
| 6110 | Trade show fees (retired February 1, 2026, never used) | expense | expense | debit |  |
| 8010 | Interest earned | income | other income | credit |  |
| 8510 | Interest paid | expense | other expense | debit |  |

1050 Undeposited funds and 1060 Card processor clearing hold their roles and are never used in this year, so no report shows them.

**Contacts:** customers Westbrook Community Choir, Hollis Academy of Music, Tamsin Okafor, Ravi and Mei Lindqvist, Pinecrest Senior Living; vendors Keyline Parts Supply, Cedar Lane Properties, Brightwater Mutual, Northgate Savings Bank, Corliss Fuel and Auto.

## The opening balance sheet, January 1, 2026

The spreadsheet's balances at the end of 2025 become one opening entry, OB-0001, dated January 1, 2026: the books' start date. Receivables and payables are split by contact. What is left after the assets and liabilities is the owner's stake, put in opening balance equity.

**OB-0001** · January 1, 2026 · Opening balances moved in from the spreadsheet

The books move in: every balance on the spreadsheet at the end of 2025 becomes one opening entry.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 18,240.55 |  |  |
| 1020 Savings | 10,000.00 |  |  |
| 1200 Accounts receivable | 2,150.00 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 1,265.00 |  | Tamsin Okafor |
| 1500 Tools and equipment | 12,600.00 |  |  |
| 1510 Accumulated depreciation |  | 3,150.00 |  |
| 2010 Credit card |  | 1,284.37 |  |
| 2100 Accounts payable |  | 642.10 | Keyline Parts Supply |
| 2200 Sales tax payable |  | 311.48 |  |
| 2700 Van loan |  | 7,500.00 | Northgate Savings Bank |
| 3900 Opening balance equity |  | 31,367.60 |  |
| **Total** | **44,255.55** | **44,255.55** | |

The opening trial balance is the plan's, unchanged: $44,255.55 each side. As a balance sheet:

| | Amount |
|---|--:|
| **Assets** | |
| Bank: 1010 Checking | 18,240.55 |
| Bank: 1020 Savings | 10,000.00 |
| Receivables: 1200 Accounts receivable | 3,415.00 |
| Fixed assets: 1500 Tools and equipment | 12,600.00 |
| Accumulated depreciation: 1510 Accumulated depreciation | (3,150.00) |
| **Total assets** | **41,105.55** |
| **Liabilities** | |
| Credit card: 2010 Credit card | 1,284.37 |
| Payables: 2100 Accounts payable | 642.10 |
| Other current liabilities: 2200 Sales tax payable | 311.48 |
| Long-term liabilities: 2700 Van loan | 7,500.00 |
| **Total liabilities** | **9,737.95** |
| **Equity** | |
| Opening balance equity: 3900 Opening balance equity | 31,367.60 |
| Retained earnings (worked out) | 0.00 |
| Net income this year | 0.00 |
| **Total equity** | **31,367.60** |
| **Liabilities plus equity** | **41,105.55** |

Assets $41,105.55 = liabilities $1,284.37 + $642.10 + $311.48 + $7,500.00 = $9,737.95, plus equity $31,367.60. Owed by customers: Westbrook Community Choir $2,150.00 and Tamsin Okafor $1,265.00; owed to Keyline Parts Supply $642.10.

## January 2026

January clears what was owed at the move-in: Keyline's bill, the card, the last quarter of 2025's sales tax, and both customers' balances. It shows work on account with a parts line and sales tax (J-0004), a cash sale (J-0008), a loan payment split into interest and principal (J-0007), insurance paid for the year as a prepaid asset (J-0002), the landlord's first monthly utilities bill on account (J-0013) and the month-end adjustments (J-0017).

**J-0001** · January 2, 2026 · Workshop rent, January

Odile pays January's workshop rent by check.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 1010 Checking |  | 850.00 |  |
| **Total** | **850.00** | **850.00** | |

**J-0002** · January 5, 2026 · Insurance for 2026, paid for the year

The year's liability and equipment insurance is paid in advance: it is an asset (prepaid insurance) until each month uses its twelfth.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1300 Prepaid insurance | 2,280.00 |  | Brightwater Mutual |
| 1010 Checking |  | 2,280.00 |  |
| **Total** | **2,280.00** | **2,280.00** | |

**J-0003** · January 8, 2026 · Paid Keyline's December bill

The parts bill owed at the move-in is paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2100 Accounts payable | 642.10 |  | Keyline Parts Supply |
| 1010 Checking |  | 642.10 |  |
| **Total** | **642.10** | **642.10** | |

**J-0004** · January 9, 2026 · Westbrook Community Choir: three pianos tuned, one hammer repair

Work on account: three tunings, a repair and parts, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 826.80 |  | Westbrook Community Choir |
| 4010 Tuning |  | 495.00 |  |
| 4020 Repairs and regulation |  | 240.00 |  |
| 4030 Parts sold |  | 85.00 |  |
| 2200 Sales tax payable |  | 6.80 |  |
| **Total** | **826.80** | **826.80** | |

**J-0005** · January 12, 2026 · Paid the December card statement

The card balance at the move-in is paid in full.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2010 Credit card | 1,284.37 |  |  |
| 1010 Checking |  | 1,284.37 |  |
| **Total** | **1,284.37** | **1,284.37** | |

**J-0006** · January 14, 2026 · Westbrook Community Choir paid its December invoice

A customer pays a balance from before the move-in.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 2,150.00 |  |  |
| 1200 Accounts receivable |  | 2,150.00 | Westbrook Community Choir |
| **Total** | **2,150.00** | **2,150.00** | |

**J-0007** · January 15, 2026 · Van loan payment, January

The van loan payment is split into interest (an expense) and principal (less owed).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 8510 Interest paid | 37.50 |  | Northgate Savings Bank |
| 2700 Van loan | 312.50 |  | Northgate Savings Bank |
| 1010 Checking |  | 350.00 |  |
| **Total** | **350.00** | **350.00** | |

**J-0008** · January 16, 2026 · Ravi and Mei Lindqvist: tuning and a string, paid on the spot

A cash sale: paid at the door, so nothing is owed.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 208.20 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 165.00 |  |
| 4030 Parts sold |  | 40.00 |  |
| 2200 Sales tax payable |  | 3.20 |  |
| **Total** | **208.20** | **208.20** | |

**J-0009** · January 20, 2026 · Sales tax for October to December 2025

The sales tax collected in the last quarter of 2025 is paid over to the state.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2200 Sales tax payable | 311.48 |  |  |
| 1010 Checking |  | 311.48 |  |
| **Total** | **311.48** | **311.48** | |

**J-0010** · January 22, 2026 · Tamsin Okafor paid her November invoice

The second balance from before the move-in is paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 1,265.00 |  |  |
| 1200 Accounts receivable |  | 1,265.00 | Tamsin Okafor |
| **Total** | **1,265.00** | **1,265.00** | |

**J-0011** · January 23, 2026 · Keyline Parts Supply: strings, hammers and felts

A vendor bill on account: parts used on jobs, owed to the vendor.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 5010 Parts used | 318.40 |  |  |
| 2100 Accounts payable |  | 318.40 | Keyline Parts Supply |
| **Total** | **318.40** | **318.40** | |

**J-0012** · January 26, 2026 · Card charges, January

Fuel and the phone bill go on the credit card.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 142.85 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 2010 Credit card |  | 232.84 |  |
| **Total** | **232.84** | **232.84** | |

**J-0013** · January 27, 2026 · Cedar Lane Properties: workshop utilities, January

The landlord reads the workshop's meters and bills the month's utilities: a vendor bill on account, paid next month with the rent.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities | 214.80 |  |  |
| 2100 Accounts payable |  | 214.80 | Cedar Lane Properties |
| **Total** | **214.80** | **214.80** | |

**J-0014** · January 28, 2026 · Hollis Academy of Music: six practice-room pianos tuned

Work on account with no parts, so no sales tax.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 990.00 |  | Hollis Academy of Music |
| 4010 Tuning |  | 990.00 |  |
| **Total** | **990.00** | **990.00** | |

**J-0015** · January 30, 2026 · Owner's draw, January

Odile takes her monthly pay out of the business: a draw, not an expense.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 2,000.00 |  |
| **Total** | **2,000.00** | **2,000.00** | |

**J-0016** · January 31, 2026 · Checking account fee, January

The bank's monthly fee.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 1010 Checking |  | 12.00 |  |
| **Total** | **12.00** | **12.00** | |

**J-0017** · January 31, 2026 · Month end: insurance used and depreciation, January

One twelfth of the prepaid insurance is used up, and the month's depreciation is recorded.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 150.00 |  |  |
| 1510 Accumulated depreciation |  | 150.00 |  |
| **Total** | **340.00** | **340.00** | |

**Trial balance, January 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 14,133.80 |  |
| 1020 Savings | 10,000.00 |  |
| 1200 Accounts receivable | 1,816.80 |  |
| 1300 Prepaid insurance | 2,090.00 |  |
| 1500 Tools and equipment | 12,600.00 |  |
| 1510 Accumulated depreciation |  | 3,300.00 |
| 2010 Credit card |  | 232.84 |
| 2100 Accounts payable |  | 533.20 |
| 2200 Sales tax payable |  | 10.00 |
| 2700 Van loan |  | 7,187.50 |
| 3020 Owner's draws | 2,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 1,650.00 |
| 4020 Repairs and regulation |  | 240.00 |
| 4030 Parts sold |  | 125.00 |
| 5010 Parts used | 318.40 |  |
| 6010 Workshop rent | 850.00 |  |
| 6020 Insurance | 190.00 |  |
| 6030 Van fuel and upkeep | 142.85 |  |
| 6040 Bank fees | 12.00 |  |
| 6060 Phone and internet | 89.99 |  |
| 6065 Workshop utilities | 214.80 |  |
| 6080 Depreciation | 150.00 |  |
| 8510 Interest paid | 37.50 |  |
| **Totals** | **44,646.14** | **44,646.14** |

The month: income 2,015.00, parts used 318.40, expenses 1,649.64, other income 0.00, interest paid 37.50: **net income 9.46**. Balance sheet: assets 37,340.60 = liabilities 7,963.54 + equity 29,377.06.

Owed by customers (receivables by contact): Westbrook Community Choir 826.80; Hollis Academy of Music 990.00; total 1,816.80.

Owed to vendors (payables by contact): Keyline Parts Supply 318.40; Cedar Lane Properties 214.80; total 533.20.

## February 2026

February has the **mistake and its correction**: on February 12 a fuel charge of $64.18 was posted to 6050 Office supplies (J-0022). On February 26 it is reversed (J-0029, every line turned around; J-0022 itself is unchanged and is marked "reversed by J-0029") and posted again to 6030 Van fuel and upkeep (J-0030). Office supplies end the month at $46.75, the printer paper alone. Hollis Academy of Music is billed $1,479.64 for new hammers (J-0023); it will pay in two parts. January's utilities bill is paid with February's rent (J-0018).

**J-0018** · February 2, 2026 · Workshop rent, February, and January's utilities bill

February's rent, and January's utilities bill paid with it to the same landlord.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 2100 Accounts payable | 214.80 |  | Cedar Lane Properties |
| 1010 Checking |  | 1,064.80 |  |
| **Total** | **1,064.80** | **1,064.80** | |

**J-0019** · February 9, 2026 · Paid Keyline's January bill

The vendor bill of January 23 is paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2100 Accounts payable | 318.40 |  | Keyline Parts Supply |
| 1010 Checking |  | 318.40 |  |
| **Total** | **318.40** | **318.40** | |

**J-0020** · February 10, 2026 · Hollis Academy of Music paid its January invoice

A customer pays an invoice of this year.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 990.00 |  |  |
| 1200 Accounts receivable |  | 990.00 | Hollis Academy of Music |
| **Total** | **990.00** | **990.00** | |

**J-0021** · February 11, 2026 · Paid the January card statement

The card's January charges are paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2010 Credit card | 232.84 |  |  |
| 1010 Checking |  | 232.84 |  |
| **Total** | **232.84** | **232.84** | |

**J-0022** · February 12, 2026 · Fuel, Corliss Fuel and Auto · reversed by J-0029

A mistake: a fuel charge on the card is posted to Office supplies instead of Van fuel and upkeep.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6050 Office supplies | 64.18 |  | Corliss Fuel and Auto |
| 2010 Credit card |  | 64.18 |  |
| **Total** | **64.18** | **64.18** | |

**J-0023** · February 13, 2026 · Hollis Academy of Music: recital grand, new hammers fitted

A large repair on account, with parts and sales tax; it will be paid in two parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 1,479.64 |  | Hollis Academy of Music |
| 4020 Repairs and regulation |  | 1,120.00 |  |
| 4030 Parts sold |  | 333.00 |  |
| 2200 Sales tax payable |  | 26.64 |  |
| **Total** | **1,479.64** | **1,479.64** | |

**J-0024** · February 16, 2026 · Van loan payment, February

The loan payment, interest and principal.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 8510 Interest paid | 35.94 |  | Northgate Savings Bank |
| 2700 Van loan | 314.06 |  | Northgate Savings Bank |
| 1010 Checking |  | 350.00 |  |
| **Total** | **350.00** | **350.00** | |

**J-0025** · February 18, 2026 · Pinecrest Senior Living: two pianos tuned, a felt replaced

Work on account for a new customer.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 345.12 |  | Pinecrest Senior Living |
| 4010 Tuning |  | 330.00 |  |
| 4030 Parts sold |  | 14.00 |  |
| 2200 Sales tax payable |  | 1.12 |  |
| **Total** | **345.12** | **345.12** | |

**J-0026** · February 20, 2026 · Westbrook Community Choir paid its January invoice

A customer pays an invoice of this year.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 826.80 |  |  |
| 1200 Accounts receivable |  | 826.80 | Westbrook Community Choir |
| **Total** | **826.80** | **826.80** | |

**J-0027** · February 24, 2026 · Card charges, February

Fuel, the phone bill and printer paper on the card.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 131.40 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6050 Office supplies | 46.75 |  |  |
| 2010 Credit card |  | 268.14 |  |
| **Total** | **268.14** | **268.14** | |

**J-0028** · February 25, 2026 · Cedar Lane Properties: workshop utilities, February

The month's utilities bill, on account.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities | 205.35 |  |  |
| 2100 Accounts payable |  | 205.35 | Cedar Lane Properties |
| **Total** | **205.35** | **205.35** | |

**J-0029** · February 26, 2026 · Reverses the fuel charge posted to Office supplies · reverses J-0022

The mistake is cancelled by a reversal: a new entry with every line turned around. The original stays as it was.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6050 Office supplies |  | 64.18 | Corliss Fuel and Auto |
| 2010 Credit card | 64.18 |  |  |
| **Total** | **64.18** | **64.18** | |

**J-0030** · February 26, 2026 · Fuel, Corliss Fuel and Auto (corrected)

The same charge posted again, to the right account.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 64.18 |  | Corliss Fuel and Auto |
| 2010 Credit card |  | 64.18 |  |
| **Total** | **64.18** | **64.18** | |

**J-0031** · February 27, 2026 · Keyline Parts Supply: hammer shanks and a set of bass strings

A vendor bill on account.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 5010 Parts used | 412.60 |  |  |
| 2100 Accounts payable |  | 412.60 | Keyline Parts Supply |
| **Total** | **412.60** | **412.60** | |

**J-0032** · February 27, 2026 · Owner's draw, February

The monthly draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 2,000.00 |  |
| **Total** | **2,000.00** | **2,000.00** | |

**J-0033** · February 28, 2026 · Checking account fee, February

The bank's monthly fee.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 1010 Checking |  | 12.00 |  |
| **Total** | **12.00** | **12.00** | |

**J-0034** · February 28, 2026 · Month end: insurance used and depreciation, February

Insurance used and depreciation.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 150.00 |  |  |
| 1510 Accumulated depreciation |  | 150.00 |  |
| **Total** | **340.00** | **340.00** | |

**Trial balance, February 28, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 11,972.56 |  |
| 1020 Savings | 10,000.00 |  |
| 1200 Accounts receivable | 1,824.76 |  |
| 1300 Prepaid insurance | 1,900.00 |  |
| 1500 Tools and equipment | 12,600.00 |  |
| 1510 Accumulated depreciation |  | 3,450.00 |
| 2010 Credit card |  | 332.32 |
| 2100 Accounts payable |  | 617.95 |
| 2200 Sales tax payable |  | 37.76 |
| 2700 Van loan |  | 6,873.44 |
| 3020 Owner's draws | 4,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 1,980.00 |
| 4020 Repairs and regulation |  | 1,360.00 |
| 4030 Parts sold |  | 472.00 |
| 5010 Parts used | 731.00 |  |
| 6010 Workshop rent | 1,700.00 |  |
| 6020 Insurance | 380.00 |  |
| 6030 Van fuel and upkeep | 338.43 |  |
| 6040 Bank fees | 24.00 |  |
| 6050 Office supplies | 46.75 |  |
| 6060 Phone and internet | 179.98 |  |
| 6065 Workshop utilities | 420.15 |  |
| 6080 Depreciation | 300.00 |  |
| 8510 Interest paid | 73.44 |  |
| **Totals** | **46,491.07** | **46,491.07** |

The month: income 1,797.00, parts used 412.60, expenses 1,739.67, other income 0.00, interest paid 35.94: **net income (391.21)**. Balance sheet: assets 34,847.32 = liabilities 7,861.47 + equity 26,985.85.

Owed by customers (receivables by contact): Hollis Academy of Music 1,479.64; Pinecrest Senior Living 345.12; total 1,824.76.

Owed to vendors (payables by contact): Keyline Parts Supply 412.60; Cedar Lane Properties 205.35; total 617.95.

## March 2026

March has the **owner putting money in** ($3,000.00, J-0037, owner's capital, not income), a **tool bought** ($2,400.00, J-0038, a fixed asset, not an expense), a **part payment** (Hollis pays $800.00 of $1,479.64, J-0041) and an **overpayment** (Pinecrest pays $400.00 on an invoice of $345.12, J-0043), which leaves Pinecrest with a credit of $54.88: its receivable is shown in brackets until May's invoice uses it. March's card charges (J-0045) carry a mistake no one sees yet: the $120.00 directory listing is posted to 6050 Office supplies instead of 6070 Advertising, so March's statements show it there.

**J-0035** · March 2, 2026 · Workshop rent, March, and February's utilities bill

March's rent, with February's utilities bill.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 2100 Accounts payable | 205.35 |  | Cedar Lane Properties |
| 1010 Checking |  | 1,055.35 |  |
| **Total** | **1,055.35** | **1,055.35** | |

**J-0036** · March 6, 2026 · Tamsin Okafor: sticking keys repaired, new key bushings

Work on account with parts and sales tax.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 515.00 |  | Tamsin Okafor |
| 4020 Repairs and regulation |  | 380.00 |  |
| 4030 Parts sold |  | 125.00 |  |
| 2200 Sales tax payable |  | 10.00 |  |
| **Total** | **515.00** | **515.00** | |

**J-0037** · March 9, 2026 · Odile puts money in for the new press

The owner puts her own money into the business: owner's capital, not income.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 3,000.00 |  |  |
| 3010 Owner's capital |  | 3,000.00 |  |
| **Total** | **3,000.00** | **3,000.00** | |

**J-0038** · March 10, 2026 · Bought a key-bushing and hammer press

A tool bought for the business is a fixed asset, not an expense: it is depreciated over five years from April.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1500 Tools and equipment | 2,400.00 |  | Keyline Parts Supply |
| 1010 Checking |  | 2,400.00 |  |
| **Total** | **2,400.00** | **2,400.00** | |

**J-0039** · March 11, 2026 · Paid the February card statement

The card's February charges, the corrected fuel charge among them, are paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2010 Credit card | 332.32 |  |  |
| 1010 Checking |  | 332.32 |  |
| **Total** | **332.32** | **332.32** | |

**J-0040** · March 12, 2026 · Paid Keyline's February bill

The vendor bill of February 27 is paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2100 Accounts payable | 412.60 |  | Keyline Parts Supply |
| 1010 Checking |  | 412.60 |  |
| **Total** | **412.60** | **412.60** | |

**J-0041** · March 13, 2026 · Hollis Academy of Music paid part of the recital grand invoice

A part payment: the rest stays owed.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 800.00 |  |  |
| 1200 Accounts receivable |  | 800.00 | Hollis Academy of Music |
| **Total** | **800.00** | **800.00** | |

**J-0042** · March 16, 2026 · Van loan payment, March

The loan payment, interest and principal.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 8510 Interest paid | 34.37 |  | Northgate Savings Bank |
| 2700 Van loan | 315.63 |  | Northgate Savings Bank |
| 1010 Checking |  | 350.00 |  |
| **Total** | **350.00** | **350.00** | |

**J-0043** · March 17, 2026 · Pinecrest Senior Living paid $400.00 against its February invoice

An overpayment: the customer paid more than it owed, so it now has a credit with the business.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 400.00 |  |  |
| 1200 Accounts receivable |  | 400.00 | Pinecrest Senior Living |
| **Total** | **400.00** | **400.00** | |

**J-0044** · March 20, 2026 · Westbrook Community Choir: four pianos tuned before the spring concert, a pedal fixed

Work on account with no parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 810.00 |  | Westbrook Community Choir |
| 4010 Tuning |  | 660.00 |  |
| 4020 Repairs and regulation |  | 150.00 |  |
| **Total** | **810.00** | **810.00** | |

**J-0045** · March 24, 2026 · Card charges, March · reversed by J-0054

Fuel, the phone bill and a listing in the community-music directory on the card. A mistake no one sees yet: the listing ($120.00) is posted to 6050 Office supplies instead of 6070 Advertising. It is found in April, after the first quarter is closed.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 156.20 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6050 Office supplies | 120.00 |  |  |
| 2010 Credit card |  | 366.19 |  |
| **Total** | **366.19** | **366.19** | |

**J-0046** · March 25, 2026 · Cedar Lane Properties: workshop utilities, March

The month's utilities bill, on account.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities | 188.60 |  |  |
| 2100 Accounts payable |  | 188.60 | Cedar Lane Properties |
| **Total** | **188.60** | **188.60** | |

**J-0047** · March 26, 2026 · Keyline Parts Supply: tuning pins and center pins

A vendor bill on account.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 5010 Parts used | 276.30 |  |  |
| 2100 Accounts payable |  | 276.30 | Keyline Parts Supply |
| **Total** | **276.30** | **276.30** | |

**J-0048** · March 27, 2026 · Owner's draw, March

The monthly draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 2,000.00 |  |
| **Total** | **2,000.00** | **2,000.00** | |

**J-0049** · March 31, 2026 · Checking account fee, March

The bank's monthly fee.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 1010 Checking |  | 12.00 |  |
| **Total** | **12.00** | **12.00** | |

**J-0050** · March 31, 2026 · Savings interest, January to March

The savings account earns interest: other income.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1020 Savings | 24.93 |  |  |
| 8010 Interest earned |  | 24.93 |  |
| **Total** | **24.93** | **24.93** | |

**J-0051** · March 31, 2026 · Month end: insurance used and depreciation, March

Insurance used and depreciation (the press starts next month).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 150.00 |  |  |
| 1510 Accumulated depreciation |  | 150.00 |  |
| **Total** | **340.00** | **340.00** | |

**Trial balance, March 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 9,610.29 |  |
| 1020 Savings | 10,024.93 |  |
| 1200 Accounts receivable | 1,949.76 |  |
| 1300 Prepaid insurance | 1,710.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 3,600.00 |
| 2010 Credit card |  | 366.19 |
| 2100 Accounts payable |  | 464.90 |
| 2200 Sales tax payable |  | 47.76 |
| 2700 Van loan |  | 6,557.81 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 6,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 2,640.00 |
| 4020 Repairs and regulation |  | 1,890.00 |
| 4030 Parts sold |  | 597.00 |
| 5010 Parts used | 1,007.30 |  |
| 6010 Workshop rent | 2,550.00 |  |
| 6020 Insurance | 570.00 |  |
| 6030 Van fuel and upkeep | 494.63 |  |
| 6040 Bank fees | 36.00 |  |
| 6050 Office supplies | 166.75 |  |
| 6060 Phone and internet | 269.97 |  |
| 6065 Workshop utilities | 608.75 |  |
| 6080 Depreciation | 450.00 |  |
| 8010 Interest earned |  | 24.93 |
| 8510 Interest paid | 107.81 |  |
| **Totals** | **50,556.19** | **50,556.19** |

The month: income 1,315.00, parts used 276.30, expenses 1,756.79, other income 24.93, interest paid 34.37: **net income (727.53)**. Balance sheet: assets 34,694.98 = liabilities 7,436.66 + equity 27,258.32.

Owed by customers (receivables by contact): Westbrook Community Choir 810.00; Hollis Academy of Music 679.64; Tamsin Okafor 515.00; Pinecrest Senior Living (54.88); total 1,949.76.

Owed to vendors (payables by contact): Keyline Parts Supply 276.30; Cedar Lane Properties 188.60; total 464.90.

## April 2026

From April each month is entered as five summary entries, as a person moving from a spreadsheet might: payments received (22nd), card charges with the month's parts and utilities bills (26th), everything paid from checking (28th), work billed (the last day), and the month-end adjustments. **"Paid from checking, April" (J-0057) is the entry with lines across four account types:** its nine lines are rent, interest and the bank fee (expenses), the loan, the card, Keyline and Cedar Lane (liabilities), the draw (equity) and checking (an asset). The first quarter's sales tax, $47.76, is paid on April 20 (J-0052). The books were closed through March 31 on April 14.

April also has the **correction of a closed month**: on April 24, reading the first quarter's income statement, Odile finds March's directory listing under Office supplies. March is closed, so J-0045 cannot be touched and no reversal may be dated in March; instead it is reversed by J-0054, dated April 24 in open books, and posted again with the listing on 6070 Advertising (J-0055). March's statements keep the mistake; April carries the correction (Office supplies (120.00), Advertising 120.00), the card's balance never moves, and net income for March and April is the same as if the listing had been posted right.

**J-0052** · April 20, 2026 · Sales tax for January to March

The quarter's sales tax collected is paid over.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2200 Sales tax payable | 47.76 |  |  |
| 1010 Checking |  | 47.76 |  |
| **Total** | **47.76** | **47.76** | |

**J-0053** · April 22, 2026 · Payments received, April

Customers pay what they were billed the month before, and Hollis pays the rest of the recital grand invoice.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 2,004.64 |  |  |
| 1200 Accounts receivable |  | 810.00 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 515.00 | Tamsin Okafor |
| 1200 Accounts receivable |  | 679.64 | Hollis Academy of Music |
| **Total** | **2,004.64** | **2,004.64** | |

**J-0054** · April 24, 2026 · Reverses March's card charges: the directory listing was posted to Office supplies · reverses J-0045

Reading the first quarter's income statement after the close, Odile finds the March listing under Office supplies. March is closed, so the March entry stays as it is; it is reversed by a new entry dated today, in open books.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep |  | 156.20 | Corliss Fuel and Auto |
| 6060 Phone and internet |  | 89.99 |  |
| 6050 Office supplies |  | 120.00 |  |
| 2010 Credit card | 366.19 |  |  |
| **Total** | **366.19** | **366.19** | |

**J-0055** · April 24, 2026 · Card charges, March (corrected)

March's card charges posted again, the listing to 6070 Advertising: the correction lands in April, the month it was found.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 156.20 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6070 Advertising | 120.00 |  |  |
| 2010 Credit card |  | 366.19 |  |
| **Total** | **366.19** | **366.19** | |

**J-0056** · April 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, April

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 148.60 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 2010 Credit card |  | 238.59 |  |
| 5010 Parts used | 298.75 |  |  |
| 2100 Accounts payable |  | 298.75 | Keyline Parts Supply |
| 6065 Workshop utilities | 166.25 |  |  |
| 2100 Accounts payable |  | 166.25 | Cedar Lane Properties |
| **Total** | **703.59** | **703.59** | |

**J-0057** · April 28, 2026 · Paid from checking, April

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 32.79 |  | Northgate Savings Bank |
| 2700 Van loan | 317.21 |  | Northgate Savings Bank |
| 2010 Credit card | 366.19 |  |  |
| 2100 Accounts payable | 276.30 |  | Keyline Parts Supply |
| 2100 Accounts payable | 188.60 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 4,043.09 |  |
| **Total** | **4,043.09** | **4,043.09** | |

**J-0058** · April 30, 2026 · Work billed, April

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 660.00 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 1,604.40 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 165.00 |  | Tamsin Okafor |
| 1200 Accounts receivable | 527.60 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 1,980.00 |  |
| 4020 Repairs and regulation |  | 680.00 |  |
| 4030 Parts sold |  | 275.00 |  |
| 2200 Sales tax payable |  | 22.00 |  |
| **Total** | **2,957.00** | **2,957.00** | |

**J-0059** · April 30, 2026 · Month end: insurance used and depreciation, April

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, April 30, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 7,524.08 |  |
| 1020 Savings | 10,024.93 |  |
| 1200 Accounts receivable | 2,902.12 |  |
| 1300 Prepaid insurance | 1,520.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 3,790.00 |
| 2010 Credit card |  | 238.59 |
| 2100 Accounts payable |  | 465.00 |
| 2200 Sales tax payable |  | 22.00 |
| 2700 Van loan |  | 6,240.60 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 8,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 4,620.00 |
| 4020 Repairs and regulation |  | 2,570.00 |
| 4030 Parts sold |  | 872.00 |
| 5010 Parts used | 1,306.05 |  |
| 6010 Workshop rent | 3,400.00 |  |
| 6020 Insurance | 760.00 |  |
| 6030 Van fuel and upkeep | 643.23 |  |
| 6040 Bank fees | 48.00 |  |
| 6050 Office supplies | 46.75 |  |
| 6060 Phone and internet | 359.96 |  |
| 6065 Workshop utilities | 775.00 |  |
| 6070 Advertising | 120.00 |  |
| 6080 Depreciation | 640.00 |  |
| 8010 Interest earned |  | 24.93 |
| 8510 Interest paid | 140.60 |  |
| **Totals** | **53,210.72** | **53,210.72** |

The month: income 2,935.00, parts used 298.75, expenses 1,646.84, other income 0.00, interest paid 32.79: **net income 956.62**. Balance sheet: assets 33,181.13 = liabilities 6,966.19 + equity 26,214.94.

Owed by customers (receivables by contact): Westbrook Community Choir 660.00; Hollis Academy of Music 1,604.40; Tamsin Okafor 165.00; Ravi and Mei Lindqvist 527.60; Pinecrest Senior Living (54.88); total 2,902.12.

Owed to vendors (payables by contact): Keyline Parts Supply 298.75; Cedar Lane Properties 166.25; total 465.00.

## May 2026

May is a plain summary month.

**J-0060** · May 22, 2026 · Payments received, May

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 2,957.00 |  |  |
| 1200 Accounts receivable |  | 660.00 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 1,604.40 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 165.00 | Tamsin Okafor |
| 1200 Accounts receivable |  | 527.60 | Ravi and Mei Lindqvist |
| **Total** | **2,957.00** | **2,957.00** | |

**J-0061** · May 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, May

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 171.25 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6050 Office supplies | 38.40 |  |  |
| 2010 Credit card |  | 299.64 |  |
| 5010 Parts used | 342.10 |  |  |
| 2100 Accounts payable |  | 342.10 | Keyline Parts Supply |
| 6065 Workshop utilities | 154.90 |  |  |
| 2100 Accounts payable |  | 154.90 | Cedar Lane Properties |
| **Total** | **796.64** | **796.64** | |

**J-0062** · May 28, 2026 · Paid from checking, May

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 31.20 |  | Northgate Savings Bank |
| 2700 Van loan | 318.80 |  | Northgate Savings Bank |
| 2010 Credit card | 238.59 |  |  |
| 2100 Accounts payable | 298.75 |  | Keyline Parts Supply |
| 2100 Accounts payable | 166.25 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 3,915.59 |  |
| **Total** | **3,915.59** | **3,915.59** | |

**J-0063** · May 31, 2026 · Work billed, May

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 574.80 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 495.00 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 856.20 |  | Pinecrest Senior Living |
| 1200 Accounts receivable | 947.80 |  | Tamsin Okafor |
| 4010 Tuning |  | 1,320.00 |  |
| 4020 Repairs and regulation |  | 1,030.00 |  |
| 4030 Parts sold |  | 485.00 |  |
| 2200 Sales tax payable |  | 38.80 |  |
| **Total** | **2,873.80** | **2,873.80** | |

**J-0064** · May 31, 2026 · Month end: insurance used and depreciation, May

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, May 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 6,565.49 |  |
| 1020 Savings | 10,024.93 |  |
| 1200 Accounts receivable | 2,818.92 |  |
| 1300 Prepaid insurance | 1,330.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 3,980.00 |
| 2010 Credit card |  | 299.64 |
| 2100 Accounts payable |  | 497.00 |
| 2200 Sales tax payable |  | 60.80 |
| 2700 Van loan |  | 5,921.80 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 10,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 5,940.00 |
| 4020 Repairs and regulation |  | 3,600.00 |
| 4030 Parts sold |  | 1,357.00 |
| 5010 Parts used | 1,648.15 |  |
| 6010 Workshop rent | 4,250.00 |  |
| 6020 Insurance | 950.00 |  |
| 6030 Van fuel and upkeep | 814.48 |  |
| 6040 Bank fees | 60.00 |  |
| 6050 Office supplies | 85.15 |  |
| 6060 Phone and internet | 449.95 |  |
| 6065 Workshop utilities | 929.90 |  |
| 6070 Advertising | 120.00 |  |
| 6080 Depreciation | 830.00 |  |
| 8010 Interest earned |  | 24.93 |
| 8510 Interest paid | 171.80 |  |
| **Totals** | **56,048.77** | **56,048.77** |

The month: income 2,835.00, parts used 342.10, expenses 1,696.54, other income 0.00, interest paid 31.20: **net income 765.16**. Balance sheet: assets 31,759.34 = liabilities 6,779.24 + equity 24,980.10.

Owed by customers (receivables by contact): Westbrook Community Choir 574.80; Hollis Academy of Music 495.00; Tamsin Okafor 947.80; Pinecrest Senior Living 801.32; total 2,818.92.

Owed to vendors (payables by contact): Keyline Parts Supply 342.10; Cedar Lane Properties 154.90; total 497.00.

## June 2026

June has the **accrued expense**: June's utilities were used but Cedar Lane Properties' bill has not come by the month end, so on June 30 the meter reading's $174.70 is recorded as an expense against 2300 Accrued expenses (J-0070). Pinecrest's $54.88 credit is used: it pays $801.32 of May's $856.20 (J-0065). Savings interest for the quarter, $25.12.

**J-0065** · June 22, 2026 · Payments received, June

Customers pay what they were billed the month before; Pinecrest uses its credit from March.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 2,818.92 |  |  |
| 1200 Accounts receivable |  | 574.80 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 495.00 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 801.32 | Pinecrest Senior Living |
| 1200 Accounts receivable |  | 947.80 | Tamsin Okafor |
| **Total** | **2,818.92** | **2,818.92** | |

**J-0066** · June 26, 2026 · Card charges and Keyline's parts bill, June

The month's card charges and parts bill, both owed, not yet paid. Cedar Lane's utilities bill for June has not come.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 162.10 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 2010 Credit card |  | 252.09 |  |
| 5010 Parts used | 268.40 |  |  |
| 2100 Accounts payable |  | 268.40 | Keyline Parts Supply |
| **Total** | **520.49** | **520.49** | |

**J-0067** · June 28, 2026 · Paid from checking, June

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 29.61 |  | Northgate Savings Bank |
| 2700 Van loan | 320.39 |  | Northgate Savings Bank |
| 2010 Credit card | 299.64 |  |  |
| 2100 Accounts payable | 342.10 |  | Keyline Parts Supply |
| 2100 Accounts payable | 154.90 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 4,008.64 |  |
| **Total** | **4,008.64** | **4,008.64** | |

**J-0068** · June 30, 2026 · Work billed, June

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 1,761.00 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 495.00 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 165.00 |  | Ravi and Mei Lindqvist |
| 1200 Accounts receivable | 330.00 |  | Pinecrest Senior Living |
| 4010 Tuning |  | 2,310.00 |  |
| 4020 Repairs and regulation |  | 360.00 |  |
| 4030 Parts sold |  | 75.00 |  |
| 2200 Sales tax payable |  | 6.00 |  |
| **Total** | **2,751.00** | **2,751.00** | |

**J-0069** · June 30, 2026 · Savings interest, April to June

Interest earned on savings.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1020 Savings | 25.12 |  |  |
| 8010 Interest earned |  | 25.12 |  |
| **Total** | **25.12** | **25.12** | |

**J-0070** · June 30, 2026 · Accrued: workshop utilities, June, not yet billed · reversed by J-0072

An accrued expense: June's utilities were used but Cedar Lane's bill has not come, so the expense is recorded now, at the meter reading's amount, against a liability (accrued expenses).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities | 174.70 |  |  |
| 2300 Accrued expenses |  | 174.70 |  |
| **Total** | **174.70** | **174.70** | |

**J-0071** · June 30, 2026 · Month end: insurance used and depreciation, June

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, June 30, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 5,375.77 |  |
| 1020 Savings | 10,050.05 |  |
| 1200 Accounts receivable | 2,751.00 |  |
| 1300 Prepaid insurance | 1,140.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 4,170.00 |
| 2010 Credit card |  | 252.09 |
| 2100 Accounts payable |  | 268.40 |
| 2200 Sales tax payable |  | 66.80 |
| 2300 Accrued expenses |  | 174.70 |
| 2700 Van loan |  | 5,601.41 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 12,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 8,250.00 |
| 4020 Repairs and regulation |  | 3,960.00 |
| 4030 Parts sold |  | 1,432.00 |
| 5010 Parts used | 1,916.55 |  |
| 6010 Workshop rent | 5,100.00 |  |
| 6020 Insurance | 1,140.00 |  |
| 6030 Van fuel and upkeep | 976.58 |  |
| 6040 Bank fees | 72.00 |  |
| 6050 Office supplies | 85.15 |  |
| 6060 Phone and internet | 539.94 |  |
| 6065 Workshop utilities | 1,104.60 |  |
| 6070 Advertising | 120.00 |  |
| 6080 Depreciation | 1,020.00 |  |
| 8010 Interest earned |  | 50.05 |
| 8510 Interest paid | 201.41 |  |
| **Totals** | **58,593.05** | **58,593.05** |

The month: income 2,745.00, parts used 268.40, expenses 1,668.79, other income 25.12, interest paid 29.61: **net income 803.32**. Balance sheet: assets 30,146.82 = liabilities 6,363.40 + equity 23,783.42.

Owed by customers (receivables by contact): Westbrook Community Choir 495.00; Hollis Academy of Music 1,761.00; Ravi and Mei Lindqvist 165.00; Pinecrest Senior Living 330.00; total 2,751.00.

Owed to vendors (payables by contact): Keyline Parts Supply 268.40; total 268.40.

## July 2026

July 1, the accrual is **reversed** (J-0072): the expense comes out of July and the liability goes. When June's bill arrives on July 8 (J-0073, on account to Cedar Lane) it lands in July and cancels the reversal, so June's $174.70 stays in June, where it belongs, and July carries only its own bill, $192.40 ($174.70 - $174.70 + $192.40). June's bill is paid with July's rent (J-0077). The second quarter's sales tax is paid July 20 (J-0074). The books were closed through June 30 on July 14.

**J-0072** · July 1, 2026 · Reverses June's accrued utilities · reverses J-0070

The accrual is reversed on the first day of the new month, so the bill, when it comes, is not counted twice.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities |  | 174.70 |  |
| 2300 Accrued expenses | 174.70 |  |  |
| **Total** | **174.70** | **174.70** | |

**J-0073** · July 8, 2026 · Cedar Lane Properties: workshop utilities, June

June's utilities bill arrives late, on account, and is paid with July's rent.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities | 174.70 |  |  |
| 2100 Accounts payable |  | 174.70 | Cedar Lane Properties |
| **Total** | **174.70** | **174.70** | |

**J-0074** · July 20, 2026 · Sales tax for April to June

The quarter's sales tax collected is paid over.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2200 Sales tax payable | 66.80 |  |  |
| 1010 Checking |  | 66.80 |  |
| **Total** | **66.80** | **66.80** | |

**J-0075** · July 22, 2026 · Payments received, July

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 2,751.00 |  |  |
| 1200 Accounts receivable |  | 1,761.00 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 495.00 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 165.00 | Ravi and Mei Lindqvist |
| 1200 Accounts receivable |  | 330.00 | Pinecrest Senior Living |
| **Total** | **2,751.00** | **2,751.00** | |

**J-0076** · July 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, July

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 139.75 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 2010 Credit card |  | 229.74 |  |
| 5010 Parts used | 515.90 |  |  |
| 2100 Accounts payable |  | 515.90 | Keyline Parts Supply |
| 6065 Workshop utilities | 192.40 |  |  |
| 2100 Accounts payable |  | 192.40 | Cedar Lane Properties |
| **Total** | **938.04** | **938.04** | |

**J-0077** · July 28, 2026 · Paid from checking, July

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 28.01 |  | Northgate Savings Bank |
| 2700 Van loan | 321.99 |  | Northgate Savings Bank |
| 2010 Credit card | 252.09 |  |  |
| 2100 Accounts payable | 268.40 |  | Keyline Parts Supply |
| 2100 Accounts payable | 174.70 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 3,907.19 |  |
| **Total** | **3,907.19** | **3,907.19** | |

**J-0078** · July 31, 2026 · Work billed, July

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 165.00 |  | Tamsin Okafor |
| 1200 Accounts receivable | 706.80 |  | Pinecrest Senior Living |
| 1200 Accounts receivable | 2,541.20 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 165.00 |  |
| 4020 Repairs and regulation |  | 2,330.00 |  |
| 4030 Parts sold |  | 850.00 |  |
| 2200 Sales tax payable |  | 68.00 |  |
| **Total** | **3,413.00** | **3,413.00** | |

**J-0079** · July 31, 2026 · Month end: insurance used and depreciation, July

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, July 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 4,152.78 |  |
| 1020 Savings | 10,050.05 |  |
| 1200 Accounts receivable | 3,413.00 |  |
| 1300 Prepaid insurance | 950.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 4,360.00 |
| 2010 Credit card |  | 229.74 |
| 2100 Accounts payable |  | 708.30 |
| 2200 Sales tax payable |  | 68.00 |
| 2700 Van loan |  | 5,279.42 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 14,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 8,415.00 |
| 4020 Repairs and regulation |  | 6,290.00 |
| 4030 Parts sold |  | 2,282.00 |
| 5010 Parts used | 2,432.45 |  |
| 6010 Workshop rent | 5,950.00 |  |
| 6020 Insurance | 1,330.00 |  |
| 6030 Van fuel and upkeep | 1,116.33 |  |
| 6040 Bank fees | 84.00 |  |
| 6050 Office supplies | 85.15 |  |
| 6060 Phone and internet | 629.93 |  |
| 6065 Workshop utilities | 1,297.00 |  |
| 6070 Advertising | 120.00 |  |
| 6080 Depreciation | 1,210.00 |  |
| 8010 Interest earned |  | 50.05 |
| 8510 Interest paid | 229.42 |  |
| **Totals** | **62,050.11** | **62,050.11** |

The month: income 3,345.00, parts used 515.90, expenses 1,664.14, other income 0.00, interest paid 28.01: **net income 1,136.95**. Balance sheet: assets 29,205.83 = liabilities 6,285.46 + equity 22,920.37.

Owed by customers (receivables by contact): Tamsin Okafor 165.00; Ravi and Mei Lindqvist 2,541.20; Pinecrest Senior Living 706.80; total 3,413.00.

Owed to vendors (payables by contact): Keyline Parts Supply 515.90; Cedar Lane Properties 192.40; total 708.30.

## August 2026

August has the **transfer** from savings to checking, $4,000.00 (J-0080): money moving between two of the business's own accounts, neither income nor expense.

**J-0080** · August 3, 2026 · Moved money from savings to checking

A transfer between two of the business's own accounts: no income, no expense.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 4,000.00 |  |  |
| 1020 Savings |  | 4,000.00 |  |
| **Total** | **4,000.00** | **4,000.00** | |

**J-0081** · August 22, 2026 · Payments received, August

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 3,413.00 |  |  |
| 1200 Accounts receivable |  | 165.00 | Tamsin Okafor |
| 1200 Accounts receivable |  | 706.80 | Pinecrest Senior Living |
| 1200 Accounts receivable |  | 2,541.20 | Ravi and Mei Lindqvist |
| **Total** | **3,413.00** | **3,413.00** | |

**J-0082** · August 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, August

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 158.30 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6050 Office supplies | 52.15 |  |  |
| 2010 Credit card |  | 300.44 |  |
| 5010 Parts used | 301.25 |  |  |
| 2100 Accounts payable |  | 301.25 | Keyline Parts Supply |
| 6065 Workshop utilities | 198.15 |  |  |
| 2100 Accounts payable |  | 198.15 | Cedar Lane Properties |
| **Total** | **799.84** | **799.84** | |

**J-0083** · August 28, 2026 · Paid from checking, August

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 26.40 |  | Northgate Savings Bank |
| 2700 Van loan | 323.60 |  | Northgate Savings Bank |
| 2010 Credit card | 229.74 |  |  |
| 2100 Accounts payable | 515.90 |  | Keyline Parts Supply |
| 2100 Accounts payable | 192.40 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 4,150.04 |  |
| **Total** | **4,150.04** | **4,150.04** | |

**J-0084** · August 31, 2026 · Work billed, August

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 2,649.60 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 330.00 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 495.00 |  | Pinecrest Senior Living |
| 4010 Tuning |  | 2,805.00 |  |
| 4020 Repairs and regulation |  | 540.00 |  |
| 4030 Parts sold |  | 120.00 |  |
| 2200 Sales tax payable |  | 9.60 |  |
| **Total** | **3,474.60** | **3,474.60** | |

**J-0085** · August 31, 2026 · Month end: insurance used and depreciation, August

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, August 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 7,415.74 |  |
| 1020 Savings | 6,050.05 |  |
| 1200 Accounts receivable | 3,474.60 |  |
| 1300 Prepaid insurance | 760.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 4,550.00 |
| 2010 Credit card |  | 300.44 |
| 2100 Accounts payable |  | 499.40 |
| 2200 Sales tax payable |  | 77.60 |
| 2700 Van loan |  | 4,955.82 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 16,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 11,220.00 |
| 4020 Repairs and regulation |  | 6,830.00 |
| 4030 Parts sold |  | 2,402.00 |
| 5010 Parts used | 2,733.70 |  |
| 6010 Workshop rent | 6,800.00 |  |
| 6020 Insurance | 1,520.00 |  |
| 6030 Van fuel and upkeep | 1,274.63 |  |
| 6040 Bank fees | 96.00 |  |
| 6050 Office supplies | 137.30 |  |
| 6060 Phone and internet | 719.92 |  |
| 6065 Workshop utilities | 1,495.15 |  |
| 6070 Advertising | 120.00 |  |
| 6080 Depreciation | 1,400.00 |  |
| 8010 Interest earned |  | 50.05 |
| 8510 Interest paid | 255.82 |  |
| **Totals** | **65,252.91** | **65,252.91** |

The month: income 3,465.00, parts used 301.25, expenses 1,740.59, other income 0.00, interest paid 26.40: **net income 1,396.76**. Balance sheet: assets 28,150.39 = liabilities 5,833.26 + equity 22,317.13.

Owed by customers (receivables by contact): Westbrook Community Choir 330.00; Hollis Academy of Music 2,649.60; Pinecrest Senior Living 495.00; total 3,474.60.

Owed to vendors (payables by contact): Keyline Parts Supply 301.25; Cedar Lane Properties 198.15; total 499.40.

## September 2026

September bills more work than any other month: $5,055.00 of tuning, repairs and parts in "Work billed, September" (J-0089), which makes it the best month of the year.

**J-0086** · September 22, 2026 · Payments received, September

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 3,474.60 |  |  |
| 1200 Accounts receivable |  | 2,649.60 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 330.00 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 495.00 | Pinecrest Senior Living |
| **Total** | **3,474.60** | **3,474.60** | |

**J-0087** · September 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, September

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 176.45 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6070 Advertising | 120.00 |  |  |
| 2010 Credit card |  | 386.44 |  |
| 5010 Parts used | 462.80 |  |  |
| 2100 Accounts payable |  | 462.80 | Keyline Parts Supply |
| 6065 Workshop utilities | 171.30 |  |  |
| 2100 Accounts payable |  | 171.30 | Cedar Lane Properties |
| **Total** | **1,020.54** | **1,020.54** | |

**J-0088** · September 28, 2026 · Paid from checking, September

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 24.78 |  | Northgate Savings Bank |
| 2700 Van loan | 325.22 |  | Northgate Savings Bank |
| 2010 Credit card | 300.44 |  |  |
| 2100 Accounts payable | 301.25 |  | Keyline Parts Supply |
| 2100 Accounts payable | 198.15 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 4,011.84 |  |
| **Total** | **4,011.84** | **4,011.84** | |

**J-0089** · September 30, 2026 · Work billed, September

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 3,832.80 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 928.60 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 165.00 |  | Tamsin Okafor |
| 1200 Accounts receivable | 165.00 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 1,980.00 |  |
| 4020 Repairs and regulation |  | 2,620.00 |  |
| 4030 Parts sold |  | 455.00 |  |
| 2200 Sales tax payable |  | 36.40 |  |
| **Total** | **5,091.40** | **5,091.40** | |

**J-0090** · September 30, 2026 · Savings interest, July to September

Interest earned on savings.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1020 Savings | 19.87 |  |  |
| 8010 Interest earned |  | 19.87 |  |
| **Total** | **19.87** | **19.87** | |

**J-0091** · September 30, 2026 · Month end: insurance used and depreciation, September

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, September 30, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 6,878.50 |  |
| 1020 Savings | 6,069.92 |  |
| 1200 Accounts receivable | 5,091.40 |  |
| 1300 Prepaid insurance | 570.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 4,740.00 |
| 2010 Credit card |  | 386.44 |
| 2100 Accounts payable |  | 634.10 |
| 2200 Sales tax payable |  | 114.00 |
| 2700 Van loan |  | 4,630.60 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 18,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 13,200.00 |
| 4020 Repairs and regulation |  | 9,450.00 |
| 4030 Parts sold |  | 2,857.00 |
| 5010 Parts used | 3,196.50 |  |
| 6010 Workshop rent | 7,650.00 |  |
| 6020 Insurance | 1,710.00 |  |
| 6030 Van fuel and upkeep | 1,451.08 |  |
| 6040 Bank fees | 108.00 |  |
| 6050 Office supplies | 137.30 |  |
| 6060 Phone and internet | 809.91 |  |
| 6065 Workshop utilities | 1,666.45 |  |
| 6070 Advertising | 240.00 |  |
| 6080 Depreciation | 1,590.00 |  |
| 8010 Interest earned |  | 69.92 |
| 8510 Interest paid | 280.60 |  |
| **Totals** | **70,449.66** | **70,449.66** |

The month: income 5,055.00, parts used 462.80, expenses 1,799.74, other income 19.87, interest paid 24.78: **net income 2,787.55**. Balance sheet: assets 28,869.82 = liabilities 5,765.14 + equity 23,104.68.

Owed by customers (receivables by contact): Westbrook Community Choir 928.60; Hollis Academy of Music 3,832.80; Tamsin Okafor 165.00; Ravi and Mei Lindqvist 165.00; total 5,091.40.

Owed to vendors (payables by contact): Keyline Parts Supply 462.80; Cedar Lane Properties 171.30; total 634.10.

## October 2026

The third quarter's sales tax is paid October 20. The books were closed through September 30 on October 14.

**J-0092** · October 20, 2026 · Sales tax for July to September

The quarter's sales tax collected is paid over.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2200 Sales tax payable | 114.00 |  |  |
| 1010 Checking |  | 114.00 |  |
| **Total** | **114.00** | **114.00** | |

**J-0093** · October 22, 2026 · Payments received, October

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 5,091.40 |  |  |
| 1200 Accounts receivable |  | 3,832.80 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 928.60 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 165.00 | Tamsin Okafor |
| 1200 Accounts receivable |  | 165.00 | Ravi and Mei Lindqvist |
| **Total** | **5,091.40** | **5,091.40** | |

**J-0094** · October 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, October

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 181.20 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 2010 Credit card |  | 271.19 |  |
| 5010 Parts used | 388.15 |  |  |
| 2100 Accounts payable |  | 388.15 | Keyline Parts Supply |
| 6065 Workshop utilities | 182.65 |  |  |
| 2100 Accounts payable |  | 182.65 | Cedar Lane Properties |
| **Total** | **841.99** | **841.99** | |

**J-0095** · October 28, 2026 · Paid from checking, October

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 23.15 |  | Northgate Savings Bank |
| 2700 Van loan | 326.85 |  | Northgate Savings Bank |
| 2010 Credit card | 386.44 |  |  |
| 2100 Accounts payable | 462.80 |  | Keyline Parts Supply |
| 2100 Accounts payable | 171.30 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 4,232.54 |  |
| **Total** | **4,232.54** | **4,232.54** | |

**J-0096** · October 31, 2026 · Work billed, October

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 495.00 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 1,067.20 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 879.20 |  | Pinecrest Senior Living |
| 1200 Accounts receivable | 1,076.40 |  | Tamsin Okafor |
| 4010 Tuning |  | 1,650.00 |  |
| 4020 Repairs and regulation |  | 1,290.00 |  |
| 4030 Parts sold |  | 535.00 |  |
| 2200 Sales tax payable |  | 42.80 |  |
| **Total** | **3,517.80** | **3,517.80** | |

**J-0097** · October 31, 2026 · Month end: insurance used and depreciation, October

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, October 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 7,623.36 |  |
| 1020 Savings | 6,069.92 |  |
| 1200 Accounts receivable | 3,517.80 |  |
| 1300 Prepaid insurance | 380.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 4,930.00 |
| 2010 Credit card |  | 271.19 |
| 2100 Accounts payable |  | 570.80 |
| 2200 Sales tax payable |  | 42.80 |
| 2700 Van loan |  | 4,303.75 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 20,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 14,850.00 |
| 4020 Repairs and regulation |  | 10,740.00 |
| 4030 Parts sold |  | 3,392.00 |
| 5010 Parts used | 3,584.65 |  |
| 6010 Workshop rent | 8,500.00 |  |
| 6020 Insurance | 1,900.00 |  |
| 6030 Van fuel and upkeep | 1,632.28 |  |
| 6040 Bank fees | 120.00 |  |
| 6050 Office supplies | 137.30 |  |
| 6060 Phone and internet | 899.90 |  |
| 6065 Workshop utilities | 1,849.10 |  |
| 6070 Advertising | 240.00 |  |
| 6080 Depreciation | 1,780.00 |  |
| 8010 Interest earned |  | 69.92 |
| 8510 Interest paid | 303.75 |  |
| **Totals** | **73,538.06** | **73,538.06** |

The month: income 3,475.00, parts used 388.15, expenses 1,695.84, other income 0.00, interest paid 23.15: **net income 1,367.86**. Balance sheet: assets 27,661.08 = liabilities 5,188.54 + equity 22,472.54.

Owed by customers (receivables by contact): Westbrook Community Choir 495.00; Hollis Academy of Music 1,067.20; Tamsin Okafor 1,076.40; Pinecrest Senior Living 879.20; total 3,517.80.

Owed to vendors (payables by contact): Keyline Parts Supply 388.15; Cedar Lane Properties 182.65; total 570.80.

## November 2026

November is a plain summary month.

**J-0098** · November 22, 2026 · Payments received, November

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 3,517.80 |  |  |
| 1200 Accounts receivable |  | 495.00 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 1,067.20 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 879.20 | Pinecrest Senior Living |
| 1200 Accounts receivable |  | 1,076.40 | Tamsin Okafor |
| **Total** | **3,517.80** | **3,517.80** | |

**J-0099** · November 26, 2026 · Card charges, Keyline's parts bill and Cedar Lane's utilities bill, November

The month's card charges, parts bill and utilities bill, all owed, not yet paid.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 166.85 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 6050 Office supplies | 27.60 |  |  |
| 2010 Credit card |  | 284.44 |  |
| 5010 Parts used | 255.60 |  |  |
| 2100 Accounts payable |  | 255.60 | Keyline Parts Supply |
| 6065 Workshop utilities | 205.10 |  |  |
| 2100 Accounts payable |  | 205.10 | Cedar Lane Properties |
| **Total** | **745.14** | **745.14** | |

**J-0100** · November 28, 2026 · Paid from checking, November

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 21.52 |  | Northgate Savings Bank |
| 2700 Van loan | 328.48 |  | Northgate Savings Bank |
| 2010 Credit card | 271.19 |  |  |
| 2100 Accounts payable | 388.15 |  | Keyline Parts Supply |
| 2100 Accounts payable | 182.65 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,000.00 |  |  |
| 1010 Checking |  | 4,053.99 |  |
| **Total** | **4,053.99** | **4,053.99** | |

**J-0101** · November 30, 2026 · Work billed, November

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 1,037.40 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 1,320.00 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 330.00 |  | Pinecrest Senior Living |
| 1200 Accounts receivable | 287.00 |  | Ravi and Mei Lindqvist |
| 4010 Tuning |  | 2,640.00 |  |
| 4020 Repairs and regulation |  | 275.00 |  |
| 4030 Parts sold |  | 55.00 |  |
| 2200 Sales tax payable |  | 4.40 |  |
| **Total** | **2,974.40** | **2,974.40** | |

**J-0102** · November 30, 2026 · Month end: insurance used and depreciation, November

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**Trial balance, November 30, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 7,087.17 |  |
| 1020 Savings | 6,069.92 |  |
| 1200 Accounts receivable | 2,974.40 |  |
| 1300 Prepaid insurance | 190.00 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,120.00 |
| 2010 Credit card |  | 284.44 |
| 2100 Accounts payable |  | 460.70 |
| 2200 Sales tax payable |  | 47.20 |
| 2700 Van loan |  | 3,975.27 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 22,000.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 17,490.00 |
| 4020 Repairs and regulation |  | 11,015.00 |
| 4030 Parts sold |  | 3,447.00 |
| 5010 Parts used | 3,840.25 |  |
| 6010 Workshop rent | 9,350.00 |  |
| 6020 Insurance | 2,090.00 |  |
| 6030 Van fuel and upkeep | 1,799.13 |  |
| 6040 Bank fees | 132.00 |  |
| 6050 Office supplies | 164.90 |  |
| 6060 Phone and internet | 989.89 |  |
| 6065 Workshop utilities | 2,054.20 |  |
| 6070 Advertising | 240.00 |  |
| 6080 Depreciation | 1,970.00 |  |
| 8010 Interest earned |  | 69.92 |
| 8510 Interest paid | 325.27 |  |
| **Totals** | **76,277.13** | **76,277.13** |

The month: income 2,970.00, parts used 255.60, expenses 1,731.54, other income 0.00, interest paid 21.52: **net income 961.34**. Balance sheet: assets 26,201.49 = liabilities 4,767.61 + equity 21,433.88.

Owed by customers (receivables by contact): Westbrook Community Choir 1,037.40; Hollis Academy of Music 1,320.00; Ravi and Mei Lindqvist 287.00; Pinecrest Senior Living 330.00; total 2,974.40.

Owed to vendors (payables by contact): Keyline Parts Supply 255.60; Cedar Lane Properties 205.10; total 460.70.

## December 2026

December ends the year. Its net income includes December's utilities bill ($237.75, J-0111), which came late: it is dated December 31, 2026 but posted January 22, 2027 after the year was reopened (see "Closing the year" below). The draw is $2,500.00.

**J-0103** · December 22, 2026 · Payments received, December

Customers pay what they were billed the month before.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1010 Checking | 2,974.40 |  |  |
| 1200 Accounts receivable |  | 1,037.40 | Westbrook Community Choir |
| 1200 Accounts receivable |  | 1,320.00 | Hollis Academy of Music |
| 1200 Accounts receivable |  | 330.00 | Pinecrest Senior Living |
| 1200 Accounts receivable |  | 287.00 | Ravi and Mei Lindqvist |
| **Total** | **2,974.40** | **2,974.40** | |

**J-0104** · December 26, 2026 · Card charges and Keyline's parts bill, December

The month's card charges and parts bill, both owed, not yet paid. Cedar Lane's utilities bill for December has not come.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6030 Van fuel and upkeep | 149.30 |  | Corliss Fuel and Auto |
| 6060 Phone and internet | 89.99 |  |  |
| 2010 Credit card |  | 239.29 |  |
| 5010 Parts used | 284.95 |  |  |
| 2100 Accounts payable |  | 284.95 | Keyline Parts Supply |
| **Total** | **524.24** | **524.24** | |

**J-0105** · December 28, 2026 · Paid from checking, December

Everything paid from checking this month in one entry: rent, the van loan (interest and principal), last month's card statement, last month's parts bill, last month's utilities bill, the bank fee and the owner's draw.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 8510 Interest paid | 19.88 |  | Northgate Savings Bank |
| 2700 Van loan | 330.12 |  | Northgate Savings Bank |
| 2010 Credit card | 284.44 |  |  |
| 2100 Accounts payable | 255.60 |  | Keyline Parts Supply |
| 2100 Accounts payable | 205.10 |  | Cedar Lane Properties |
| 6040 Bank fees | 12.00 |  | Northgate Savings Bank |
| 3020 Owner's draws | 2,500.00 |  |  |
| 1010 Checking |  | 4,457.14 |  |
| **Total** | **4,457.14** | **4,457.14** | |

**J-0106** · December 31, 2026 · Work billed, December

Every invoice of the month in one entry: what each customer owes, by kind of work, with sales tax on the parts.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1200 Accounts receivable | 660.00 |  | Westbrook Community Choir |
| 1200 Accounts receivable | 799.80 |  | Hollis Academy of Music |
| 1200 Accounts receivable | 495.00 |  | Pinecrest Senior Living |
| 1200 Accounts receivable | 165.00 |  | Tamsin Okafor |
| 4010 Tuning |  | 1,815.00 |  |
| 4020 Repairs and regulation |  | 240.00 |  |
| 4030 Parts sold |  | 60.00 |  |
| 2200 Sales tax payable |  | 4.80 |  |
| **Total** | **2,119.80** | **2,119.80** | |

**J-0107** · December 31, 2026 · Savings interest, October to December

Interest earned on savings.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 1020 Savings | 15.21 |  |  |
| 8010 Interest earned |  | 15.21 |  |
| **Total** | **15.21** | **15.21** | |

**J-0108** · December 31, 2026 · Month end: insurance used and depreciation, December

Insurance used and depreciation (the tools of the move-in $150.00, the press $40.00).

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6020 Insurance | 190.00 |  |  |
| 1300 Prepaid insurance |  | 190.00 |  |
| 6080 Depreciation | 190.00 |  |  |
| 1510 Accumulated depreciation |  | 190.00 |  |
| **Total** | **380.00** | **380.00** | |

**J-0111** · December 31, 2026 · Cedar Lane Properties: workshop utilities, December · posted January 22, 2027

A late bill: December's utilities were not accrued, and the bill came after 2026 was closed. It belongs to December 2026, so the year is reopened with a reason, the bill is posted, and the year is closed again.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6065 Workshop utilities | 237.75 |  |  |
| 2100 Accounts payable |  | 237.75 | Cedar Lane Properties |
| **Total** | **237.75** | **237.75** | |

**Trial balance, December 31, 2026.** Income and expense accounts show the year to date.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 5,604.43 |  |
| 1020 Savings | 6,085.13 |  |
| 1200 Accounts receivable | 2,119.80 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,310.00 |
| 2010 Credit card |  | 239.29 |
| 2100 Accounts payable |  | 522.70 |
| 2200 Sales tax payable |  | 52.00 |
| 2700 Van loan |  | 3,645.15 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 19,305.00 |
| 4020 Repairs and regulation |  | 11,255.00 |
| 4030 Parts sold |  | 3,507.00 |
| 5010 Parts used | 4,125.20 |  |
| 6010 Workshop rent | 10,200.00 |  |
| 6020 Insurance | 2,280.00 |  |
| 6030 Van fuel and upkeep | 1,948.43 |  |
| 6040 Bank fees | 144.00 |  |
| 6050 Office supplies | 164.90 |  |
| 6060 Phone and internet | 1,079.88 |  |
| 6065 Workshop utilities | 2,291.95 |  |
| 6070 Advertising | 240.00 |  |
| 6080 Depreciation | 2,160.00 |  |
| 8010 Interest earned |  | 85.13 |
| 8510 Interest paid | 345.15 |  |
| **Totals** | **78,288.87** | **78,288.87** |

The month: income 2,115.00, parts used 284.95, expenses 1,719.04, other income 15.21, interest paid 19.88: **net income 106.34**. Balance sheet: assets 23,499.36 = liabilities 4,459.14 + equity 19,040.22.

Owed by customers (receivables by contact): Westbrook Community Choir 660.00; Hollis Academy of Music 799.80; Tamsin Okafor 165.00; Pinecrest Senior Living 495.00; total 2,119.80.

Owed to vendors (payables by contact): Keyline Parts Supply 284.95; Cedar Lane Properties 237.75; total 522.70.

## Closing the year

| When | What | Closed through |
|---|---|---|
| April 14, 2026 | Closed | March 31, 2026 |
| July 14, 2026 | Closed | June 30, 2026 |
| October 14, 2026 | Closed | September 30, 2026 |
| January 12, 2027 | Year 2026 closed, after the checklist: the trial balance balances, no draft is dated in 2026, the opening entry exists, the fingerprint check passes | December 31, 2026 |
| January 22, 2027 | Year 2026 reopened. Reason: "Cedar Lane Properties' utilities bill for December 2026 arrived after the year was closed." | November 30, 2026 |
| January 22, 2027 | Year 2026 closed, after the checklist: the trial balance balances, no draft is dated in 2026, the opening entry exists, the fingerprint check passes | December 31, 2026 |

At the first year close, after J-0108, 2026's net income was 9,410.37 (trial balance 78,051.12 each side). Two January 2027 entries were then posted (J-0109 and J-0110, below). On January 21 December's late utilities bill, dated December 31, 2026, was **refused**: the books were closed through December 31. On January 22 the year was reopened to November 30 with the reason above, the bill posted as J-0111, and the year closed again; 2026's net income became 9,172.62 = 9,410.37 - 237.75. Nothing else changed: there is no closing entry to undo or redo.

**What must not post.** These are not in the ledger; they are inputs for the engine's tests, each with the state it is tried in:

| Tried | What | Closed through then | Result |
|---|---|---|---|
| January 20, 2026 | Dated before the books' start date (the opening entry's date); only the opening entry may be. | nothing closed | Refused: before_books_start |
| March 10, 2026 | A reversal is dated on or after the entry it reverses. | nothing closed | Refused: reversal_before_original |
| February 26, 2026 | One reversal per entry. | nothing closed | Refused: already_reversed |
| April 20, 2026 | Dated on the lock date itself (closed through March 31): on or before it is refused. | March 31, 2026 | Refused: date_in_closed_books |
| April 20, 2026 | A reversal may not be dated in closed books (the February card charges reversed with a March date); the same reversal dated after the lock date would post, as March's card charges are reversed on April 24. | March 31, 2026 | Refused: date_in_closed_books |
| April 20, 2026 | Once the start date is in closed books the opening entry is corrected by ordinary journal entries, never reversed. | March 31, 2026 | Refused: opening_entry_locked |
| April 21, 2026 | Out of balance by $1.00. | March 31, 2026 | Refused: unbalanced |
| April 21, 2026 | One line cannot balance. | March 31, 2026 | Refused: fewer_than_two_lines or unbalanced |
| April 21, 2026 | Balanced, but a line of $0.00. | March 31, 2026 | Refused: zero_amount |
| April 21, 2026 | Account 6999 is not in the chart. | March 31, 2026 | Refused: unknown_account |
| April 21, 2026 | 6110 Trade show fees was retired on February 1, 2026 with nothing posted to it. | March 31, 2026 | Refused: retired_account |
| April 21, 2026 | A line on 2100 Accounts payable names no vendor. This refusal is the fixture's own rule (conventions, contact_required_on_role_accounts), not one of the plan's. | March 31, 2026 | Refused: contact_required |
| April 21, 2026 | The same source event (the draft of January 9's Westbrook invoice, posted) sent again, as a double click or a retried request would: the entry already posted is returned and nothing is written, no number taken. | March 31, 2026 | Returns J-0004; nothing written |
| June 2, 2026 | The books close through the end of a month only. | March 31, 2026 | Refused: not_a_month_end |
| January 21, 2027 | The year is closed through December 31, 2026: the late bill is refused until the year is reopened. | December 31, 2026 | Refused: date_in_closed_books |
| January 21, 2027 | Reopening needs a reason. | December 31, 2026 | Refused: reason_required |

## 2026: the year-end statements

**Income statement, January 1 to December 31, 2026:**

| | Amount |
|---|--:|
| **Income** | |
| 4010 Tuning | 19,305.00 |
| 4020 Repairs and regulation | 11,255.00 |
| 4030 Parts sold | 3,507.00 |
| Total income | 34,067.00 |
| **Cost of sales** | |
| 5010 Parts used | 4,125.20 |
| Total cost of sales | 4,125.20 |
| **Gross profit** | **29,941.80** |
| **Expenses** | |
| 6010 Workshop rent | 10,200.00 |
| 6020 Insurance | 2,280.00 |
| 6030 Van fuel and upkeep | 1,948.43 |
| 6040 Bank fees | 144.00 |
| 6050 Office supplies | 164.90 |
| 6060 Phone and internet | 1,079.88 |
| 6065 Workshop utilities | 2,291.95 |
| 6070 Advertising | 240.00 |
| 6080 Depreciation | 2,160.00 |
| Total expenses | 20,509.16 |
| **Other income** | |
| 8010 Interest earned | 85.13 |
| Total other income | 85.13 |
| **Other expenses** | |
| 8510 Interest paid | 345.15 |
| Total other expenses | 345.15 |
| **Net income** | **9,172.62** |

By month and quarter (net income):

| Month | Income | Parts used | Expenses | Other income | Interest paid | Net income |
|---|--:|--:|--:|--:|--:|--:|
| January | 2,015.00 | 318.40 | 1,649.64 | 0.00 | 37.50 | 9.46 |
| February | 1,797.00 | 412.60 | 1,739.67 | 0.00 | 35.94 | (391.21) |
| March | 1,315.00 | 276.30 | 1,756.79 | 24.93 | 34.37 | (727.53) |
| April | 2,935.00 | 298.75 | 1,646.84 | 0.00 | 32.79 | 956.62 |
| May | 2,835.00 | 342.10 | 1,696.54 | 0.00 | 31.20 | 765.16 |
| June | 2,745.00 | 268.40 | 1,668.79 | 25.12 | 29.61 | 803.32 |
| July | 3,345.00 | 515.90 | 1,664.14 | 0.00 | 28.01 | 1,136.95 |
| August | 3,465.00 | 301.25 | 1,740.59 | 0.00 | 26.40 | 1,396.76 |
| September | 5,055.00 | 462.80 | 1,799.74 | 19.87 | 24.78 | 2,787.55 |
| October | 3,475.00 | 388.15 | 1,695.84 | 0.00 | 23.15 | 1,367.86 |
| November | 2,970.00 | 255.60 | 1,731.54 | 0.00 | 21.52 | 961.34 |
| December | 2,115.00 | 284.95 | 1,719.04 | 15.21 | 19.88 | 106.34 |
| **2026-Q1** | 5,127.00 | 1,007.30 | 5,146.10 | 24.93 | 107.81 | (1,109.28) |
| **2026-Q2** | 8,515.00 | 909.25 | 5,012.17 | 25.12 | 93.60 | 2,525.10 |
| **2026-Q3** | 11,865.00 | 1,279.95 | 5,204.47 | 19.87 | 79.19 | 5,321.26 |
| **2026-Q4** | 8,560.00 | 928.70 | 5,146.42 | 15.21 | 64.55 | 2,435.54 |
| **2026** | 34,067.00 | 4,125.20 | 20,509.16 | 85.13 | 345.15 | 9,172.62 |

Each month carries its own utilities, so each month and quarter stands on its own. Losses in February and March only: winter is quiet.

**Trial balance, December 31, 2026** (after the late bill):

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 5,604.43 |  |
| 1020 Savings | 6,085.13 |  |
| 1200 Accounts receivable | 2,119.80 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,310.00 |
| 2010 Credit card |  | 239.29 |
| 2100 Accounts payable |  | 522.70 |
| 2200 Sales tax payable |  | 52.00 |
| 2700 Van loan |  | 3,645.15 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |  |
| 3900 Opening balance equity |  | 31,367.60 |
| 4010 Tuning |  | 19,305.00 |
| 4020 Repairs and regulation |  | 11,255.00 |
| 4030 Parts sold |  | 3,507.00 |
| 5010 Parts used | 4,125.20 |  |
| 6010 Workshop rent | 10,200.00 |  |
| 6020 Insurance | 2,280.00 |  |
| 6030 Van fuel and upkeep | 1,948.43 |  |
| 6040 Bank fees | 144.00 |  |
| 6050 Office supplies | 164.90 |  |
| 6060 Phone and internet | 1,079.88 |  |
| 6065 Workshop utilities | 2,291.95 |  |
| 6070 Advertising | 240.00 |  |
| 6080 Depreciation | 2,160.00 |  |
| 8010 Interest earned |  | 85.13 |
| 8510 Interest paid | 345.15 |  |
| **Totals** | **78,288.87** | **78,288.87** |

**Balance sheet, December 31, 2026:**

| | Amount |
|---|--:|
| **Assets** | |
| Bank: 1010 Checking | 5,604.43 |
| Bank: 1020 Savings | 6,085.13 |
| Receivables: 1200 Accounts receivable | 2,119.80 |
| Fixed assets: 1500 Tools and equipment | 15,000.00 |
| Accumulated depreciation: 1510 Accumulated depreciation | (5,310.00) |
| **Total assets** | **23,499.36** |
| **Liabilities** | |
| Credit card: 2010 Credit card | 239.29 |
| Payables: 2100 Accounts payable | 522.70 |
| Other current liabilities: 2200 Sales tax payable | 52.00 |
| Long-term liabilities: 2700 Van loan | 3,645.15 |
| **Total liabilities** | **4,459.14** |
| **Equity** | |
| Owner's equity: 3010 Owner's capital | 3,000.00 |
| Owner's draws: 3020 Owner's draws | (24,500.00) |
| Opening balance equity: 3900 Opening balance equity | 31,367.60 |
| Retained earnings (worked out) | 0.00 |
| Net income this year | 9,172.62 |
| **Total equity** | **19,040.22** |
| **Liabilities plus equity** | **23,499.36** |

Owed by customers (receivables by contact): Westbrook Community Choir 660.00; Hollis Academy of Music 799.80; Tamsin Okafor 165.00; Pinecrest Senior Living 495.00; total 2,119.80.

Owed to vendors (payables by contact): Keyline Parts Supply 284.95; Cedar Lane Properties 237.75; total 522.70.

Equity worked out: opening balance equity $31,367.60 + owner's capital $3,000.00 - owner's draws $24,500.00 (11 × $2,000.00 + $2,500.00) + net income this year $9,172.62 = $19,040.22. Retained earnings are $0.00: the books started on January 1, 2026, so there is no earlier year in them.

Some year-end figures by hand: the van loan is $7,500.00 less twelve principal payments, $3,645.15 (the interest, $345.15, is the twelve payments of $350.00 less the principal $3,854.85). Tools and equipment $12,600.00 + $2,400.00 = $15,000.00; accumulated depreciation $3,150.00 + 3 × $150.00 + 9 × $190.00 = $5,310.00. Prepaid insurance $2,280.00 - 12 × $190.00 = $0.00. Sales tax payable $52.00 is the fourth quarter's 8% of $650.00 of parts. The card owes December's charges, $239.29. Payables are Keyline's December bill, $284.95, and Cedar Lane's December utilities, $237.75.

## Retained earnings, worked out (no closing entry)

Many systems close a year by posting an entry that empties every income and expense account into retained earnings. Books does not (decision F10): retained earnings are worked out whenever a report is drawn.

- **On December 31, 2026:** retained earnings = posted to 3800 ($0.00) + net income of earlier years (none: the books start in 2026) = **$0.00**; net income this year = **$9,172.62**.
- **On January 1, 2027** (and every day of 2027): retained earnings = $0.00 + 2026's net income $9,172.62 = **$9,172.62**. Net income this year starts again at $0.00.
- **On January 31, 2027:** retained earnings **$9,172.62**; net income this year **(850.00)**, January's rent. The trial balance shows 3800 Retained earnings with a credit of $9,172.62, although nothing was ever posted to it, and shows only January 2027's income and expense; so it still balances.
- 2026's income statement, read in 2027, still shows 2026's own income and expenses: nothing was moved out of them.
- Reopening 2026 to post the late bill changed no entry but the bill itself; retained earnings in 2027 follow by themselves.
- The moved-in equity stays in opening balance equity ($31,367.60), owner's capital and owner's draws stay on their own lines; none of them is folded into retained earnings. Whether an accountant would rather split the moved-in figure, or fold the year's draws into capital, is a question below.

## January 2027

The year is closed, then two entries of the new year post:

**J-0109** · January 4, 2027 · Workshop rent, January 2027 · posted January 13, 2027

The first entry of the new year.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 6010 Workshop rent | 850.00 |  | Cedar Lane Properties |
| 1010 Checking |  | 850.00 |  |
| **Total** | **850.00** | **850.00** | |

**J-0110** · January 20, 2027 · Sales tax for October to December 2026

The last quarter of 2026's sales tax is paid over in the new year.

| Account | Debit | Credit | Contact |
|---|--:|--:|---|
| 2200 Sales tax payable | 52.00 |  |  |
| 1010 Checking |  | 52.00 |  |
| **Total** | **52.00** | **52.00** | |

**Trial balance, January 31, 2027.** Income and expense accounts show January 2027 only; retained earnings are worked out.

| Account | Debit | Credit |
|---|--:|--:|
| 1010 Checking | 4,702.43 |  |
| 1020 Savings | 6,085.13 |  |
| 1200 Accounts receivable | 2,119.80 |  |
| 1500 Tools and equipment | 15,000.00 |  |
| 1510 Accumulated depreciation |  | 5,310.00 |
| 2010 Credit card |  | 239.29 |
| 2100 Accounts payable |  | 522.70 |
| 2700 Van loan |  | 3,645.15 |
| 3010 Owner's capital |  | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |  |
| 3800 Retained earnings |  | 9,172.62 |
| 3900 Opening balance equity |  | 31,367.60 |
| 6010 Workshop rent | 850.00 |  |
| **Totals** | **53,257.36** | **53,257.36** |

**Balance sheet, January 31, 2027:**

| | Amount |
|---|--:|
| **Assets** | |
| Bank: 1010 Checking | 4,702.43 |
| Bank: 1020 Savings | 6,085.13 |
| Receivables: 1200 Accounts receivable | 2,119.80 |
| Fixed assets: 1500 Tools and equipment | 15,000.00 |
| Accumulated depreciation: 1510 Accumulated depreciation | (5,310.00) |
| **Total assets** | **22,597.36** |
| **Liabilities** | |
| Credit card: 2010 Credit card | 239.29 |
| Payables: 2100 Accounts payable | 522.70 |
| Long-term liabilities: 2700 Van loan | 3,645.15 |
| **Total liabilities** | **4,407.14** |
| **Equity** | |
| Owner's equity: 3010 Owner's capital | 3,000.00 |
| Owner's draws: 3020 Owner's draws | (24,500.00) |
| Opening balance equity: 3900 Opening balance equity | 31,367.60 |
| Retained earnings (worked out) | 9,172.62 |
| Net income this year | (850.00) |
| **Total equity** | **18,190.22** |
| **Liabilities plus equity** | **22,597.36** |

Owed by customers (receivables by contact): Westbrook Community Choir 660.00; Hollis Academy of Music 799.80; Tamsin Okafor 165.00; Pinecrest Senior Living 495.00; total 2,119.80.

Owed to vendors (payables by contact): Keyline Parts Supply 284.95; Cedar Lane Properties 237.75; total 522.70.

December's invoices are still owed and the card, Keyline's December bill and Cedar Lane's late bill are still unpaid on January 31: only two January entries are in the fixture, enough to show the new year.

## The checks

`expectations.php` checks 984 things and writes any that fail into `expected.json` (none do); the test fails if one does. In words:

- **Every entry balances:** each of the 112 entries' lines add up to zero, there are at least two, and none is $0.00. **The whole ledger sums to zero:** its 467 lines' debits and credits are each $192,804.18.
- **The accounting equation holds on every day** from January 1, 2026 to January 31, 2027 (396 days), with equity as the balance sheet shows it: posted equity, retained earnings worked out, and net income this year.
- **Each reversal restores every balance:** with J-0022 and its reversal J-0029, with J-0045 and its reversal J-0054, and with J-0070 and its reversal J-0072, every account's balance on every day from the reversal's date to January 31, 2027 equals a ledger in which neither entry was posted. And for every one of the 112 entries, reversing it on its own date leaves every balance at every later month end as if it had never been posted. At least one entry dated in closed books is reversed by an entry dated in open books (J-0045 by J-0054).
- **Numbers** run OB-0001 and J-0001 to J-0111 with no gap and no repeat, in posting order. No source event posts twice.
- **No entry is dated in closed books** when it posts, none but the opening entry is before January 1, 2026, and each close raises the lock to a month end; the reopen lowers it and has a reason. At both year closes the checklist is true of the ledger as it then stood.
- **Every report agrees with itself:** each trial balance's columns are equal, each balance sheet balances, receivables and payables by contact add up to their accounts, and each account's ledger ends at its trial balance figure.
- **A second path agrees with the first:** walking the entries one by one and adding each entry's effect on assets, liabilities, equity, income and expense gives, at every report date, the balance sheet's assets and liabilities and the year's income less expense, worked account by account. Each period's net income equals the change in assets less liabilities and posted equity over the period, worked from the balance sheet side without the income statement. The twelve months and the four quarters each add up to the year. Retained earnings on January 1, 2027 equal 2026's net income.
- **The business's own facts hold:** every sale's tax is exactly 8% of its parts; each sales tax payment is what was collected in the quarter before (the move-in's $311.48 in January); each of the twelve loan payments' interest is the balance owed times 0.5%, half a cent up; prepaid insurance is used up at $190.00 a month to $0.00; each month's depreciation is the business's rule; each month's utilities are that month's bill. Every line names an account in the chart, and every line on receivables and payables names a contact.
- **Each attempt that must not post** breaks exactly the rules it names, worked out from the state it is tried in, and the repeated source event finds J-0004.

## The second check

A throwaway script, written apart from `expectations.php` and sharing none of its code, walked `year.json` a different way (by entry key, turning each reversal's original around itself, adding by the first digit of the account code rather than by type) and worked out again: 2026's net income $9,172.62, income and interest earned together $34,152.13, all expenses together $24,979.51, receivables and payables by contact at December 31, 2026, checking on January 31, 2027 ($4,702.43), the ledger's total debits ($192,804.18), and the December 31, 2026 trial balance account by account. It agreed on every figure.

Then a stronger one: a fresh agent, given only `year.json` and the plan's rules, worked the year again with code of its own before reading this page or `expected.json`, and the two were compared field by field. On the first version of the fixture it agreed on all 3,591 compared figures. Its findings (each month carrying its own utilities, every open choice written down in `year.json`, a reversal of a closed entry from open books, the words defined above) were then acted on, and it was run again on the fixture as it now stands, its derivation unchanged and one line of its comparison changed (a count of entries it had written in as a number, 105, now read from its own derivation): it agreed on all 3,720 compared figures. Then an accountant reads this page.

## Questions for an accountant

Taken from the plan (its decision F10 and its sections L and Risks), and from working the year:

1. **Retained earnings with no closing entry.** Books never posts a year-end closing entry. On any date, retained earnings are shown as what was posted to the retained earnings account plus the net income of every earlier fiscal year, and "net income this year" is its own line. On January 31, 2027 the trial balance therefore shows 3800 Retained earnings at $9,172.62 although nothing was posted to it, and income and expense accounts show January 2027 only. Is that an acceptable presentation, for the trial balance and the balance sheet alike?
2. **The moved-in equity.** The owner's stake at the move-in, $31,367.60, stays in opening balance equity for good, on its own line. Should it instead be split between owner's capital and earlier years' retained earnings (and if so, when: at the move-in, or at the first year end)?
3. **Owner's draws and capital at the year end.** The year's draws ($24,500.00) and the money put in ($3,000.00) stay on their own lines into 2027 rather than being folded into capital. For a one-person business, is that what you would expect to see, or should the balance sheet fold them into one owner's equity figure at each year end (worked out, as retained earnings are)?
4. **A customer's credit.** Pinecrest Senior Living overpaid by $54.88 in March. It is shown as a negative receivable for that customer (in brackets) until May's invoice uses it, inside total receivables. Is that acceptable at this size, or should a credit balance be shown as a liability?
5. **The accrual and its reversal.** June's utilities bill had not come by June 30, so June's utilities ($174.70, the meter reading's amount) are accrued on June 30 and the accrual reversed on July 1; the bill of July 8 lands in July and cancels the reversal there, leaving July with its own bill only. Is this the treatment you would use?
6. **The late bill.** December's utilities bill ($237.75) arrived after 2026 was closed and had not been accrued. The fixture reopens the year, posts it on December 31, 2026 and closes again. Would you rather post it in January 2027 at that size, or accrue it at the year end in the first place?
7. **Mistakes corrected by reversal.** A wrong entry is never changed: it is reversed by a new entry and posted again. The fixture dates the reversal and the corrected entry on the day the mistake was found, not the original date: February 26 for the fuel charge of February 12, and April 24 for March's directory listing, found after March was closed, so March's own statements keep the mistake and April carries the correction. Acceptable?
8. **Depreciation.** Straight line, monthly; a tool bought mid-month starts depreciating in the first full month after (the press bought March 10 starts in April). Acceptable as a written rule?
9. **The van and the loan.** The van is inside 1500 Tools and equipment at the move-in, and the whole loan is a long-term liability. Should the van be its own account, and should the part of the loan due within twelve months be shown as a current liability?
10. **Sales tax** is recorded when the work is billed (accrual) and paid each quarter; the year-end payable ($52.00) is the fourth quarter's. Any concern?
11. **Signs on the reports.** A balance on its normal side is a plain amount; on the other side it is in the other column (trial balance) or in brackets (statements, which also bracket the contra accounts and a loss). Is anything there that would mislead you?
12. **Textbook treatment.** The plan relies on ordinary treatment for each kind of entry: work on account, a cash sale, part and over-payments, vendor bills, the credit card, prepaid insurance, the accrual and its reversal, depreciation, loan interest and principal, owner's capital and draws, a transfer, sales tax. Is any of them, as written out above, not how you would record it?
13. **Loan interest by the month.** Each payment's interest is the balance owed times 0.5%, a month's interest whatever the payment date. The payments move from the 15th and 16th (January to March) to the 28th (April to December), so 43 days pass between the March and April payments while April's interest is still one month's; and no interest is accrued for the last three days of December, after the December 28 payment. A lender's statement, worked by the day, would therefore not agree to the cent. Is that acceptable for a small business's books, and what would you expect instead?
14. **Savings interest by the quarter.** Interest earned on savings is recorded once a quarter, on the quarter's last day, not accrued month by month, so the first two months of each quarter carry none. Is that acceptable at this size?
15. **Rent and bank fees expensed when paid, and contacts on some lines only.** Rent and the bank fee are expensed when paid, inside the combined monthly "Paid from checking" entries (January to March in entries of their own), not from a bill on account. Those combined entries name a contact on some lines and not others: rent, the loan and the bank fee name Cedar Lane Properties and Northgate Savings Bank, and the bills paid name their vendors, but the card payment, the draw and the checking line name none, so "everything paid to a vendor" cannot be read from the lines alone. Is either a concern?
