# Larkspur Piano Service, May to July 2027: the expenses fixture worked by hand

**SYNTHETIC.** Larkspur Piano Service, its owner, its customers, its vendors and every figure here are invented for Anvil Books' tests. Nothing is taken from a real business or person.

This page works the figures of section M of the expenses plan (BOOKS_0.8_EXPENSES_PLAN.md) by hand, from `expenses.json` and the two fixtures it continues. It is written apart from `expectations.php`: the script's figures were compared with these only after both were done, and they agree to the cent. Money is in dollars here; `expected.json` has cents.

## Where the period starts: April 30, 2027

From the invoicing fixture's trial balance of April 30, 2027 (56,741.52 each side), the accounts this period moves:

| Account | April 30 |
|---|---|
| 1010 Checking | 9,348.20 |
| 1020 Savings | 6,085.13 |
| 1200 Accounts receivable | 763.36 (Hollis 564.80, Okafor 198.56) |
| 1500 Tools and equipment | 15,000.00 |
| 2010 Credit card | 239.29 owed |
| 2100 Accounts payable | 522.70 owed (Keyline 284.95, Cedar Lane 237.75) |
| 2200 Sales tax payable | 2.56 owed (April's tax on INV-1054) |
| 2700 Van loan | 3,645.15 owed |
| 3010 Owner's capital | 3,000.00 |
| 3020 Owner's draws | 24,500.00 |

The script checks every figure up to April 30 against the two earlier `expected.json` files (the year's 112 entries, invoicing's 29 entries, its trial balances, balance sheets, income statements, ledgers, sales tax summaries, receivables by day and documents). It compares 3,839 of the year's figures and 3,113 of invoicing's. It never uses them to work a figure.

## Setup on May 1

Six expense accounts are added: 6100 Legal and accounting fees, 6120 Website and software, 6200 Wages, 6210 Payroll taxes, 6220 Payroll service fees, 7010 Taxes and licenses. Four vendors are added: Ashgrove Accounting, Pellbrook Hosting, Fernhill Payroll Services, Brindlewick Revenue Office. Default accounts: Cedar Lane 6010, Corliss 6030, Keyline 5010, Ashgrove 6100, Pellbrook 6120.

## Numbers

- Entries: 33 new, J-0141 to J-0173 (entry ids 142 to 174). The journal sequence runs J-0001 to J-0173 with no gap.
- By kind: expense 19, vendor refund 1, sales tax payment 1, transfer 4, reversal 2, invoice 3, customer payment 2, journal 1.
- The expenses table: 21 rows. 19 expenses (two of them copies after voids), 1 refund (row 7), 1 tax payment (row 21).
- Transfers 1 to 4. Voids: rows 4 and 5 of the voids table (rows 1 to 3 are invoicing's). Receipts 1 to 3.
- Invoices INV-1055 to INV-1057 (invoice rows 16 to 18, drafts 12 to 14). Customer payments rows 13 and 14. The journal entry is journal draft 110.

## Every document and its entry

"Dr" is a debit, "Cr" a credit. The vendor is named on every line of an expense's, refund's or tax payment's entry, the money line included. Line 1 is always the money line.

| Entry | Date | Document | Lines |
|---|---|---|---|
| J-0141 | May 3 | Expense 1, Cedar Lane, check 1201, 1,087.75 | 1010 Cr 1,087.75; 6010 Dr 850.00; 2100 Dr 237.75 |
| J-0142 | May 5 | Expense 2, Keyline, check 1202, 284.95 | 1010 Cr 284.95; 2100 Dr 284.95 |
| J-0143 | May 7 | Expense 3, Corliss, card, 62.40 | 2010 Cr 62.40; 6030 Dr 62.40 |
| J-0144 | May 10 | Expense 4, Keyline, card, 418.60, receipt 1 (PDF) | 2010 Cr 418.60; 1500 Dr 349.00; 5010 Dr 69.60 |
| J-0145 | May 12 | Expense 5, Pellbrook, card, 120.00 (receipt 2 the next day) | 2010 Cr 120.00; 6120 Dr 120.00 |
| J-0146 | May 14 | Transfer 1, 1010 to 2010, 239.29 | 1010 Cr 239.29; 2010 Dr 239.29 |
| J-0147 | May 18 | INV-1055, Westbrook, 362.48 | 1200 Dr 362.48 (Westbrook); 4010 Cr 330.00; 4030 Cr 30.00; 2200 Cr 2.48 |
| J-0148 | May 20 | Expense 6, Ashgrove, check 1203, 450.00, receipt 3 (JPEG, cleaned) | 1010 Cr 450.00; 6100 Dr 450.00 |
| J-0149 | May 24 | Refund 7 from Keyline, card, 69.60, linked to Expense 4 | 2010 Dr 69.60; 5010 Cr 69.60 |
| J-0150 | May 26 | Expense 8, Corliss, card, 48.00 | 2010 Cr 48.00; 6030 Dr 48.00 |
| J-0151 | May 28 | Expense 9, no vendor, bank transfer, 2,000.00 | 1010 Cr 2,000.00; 3020 Dr 2,000.00 |
| J-0152 | May 31 | Expense 10, Northgate, other, 12.00 | 1010 Cr 12.00; 6040 Dr 12.00 |
| J-0153 | Jun 1 | Expense 11, Cedar Lane, check 1204, 850.00 | 1010 Cr 850.00; 6010 Dr 850.00 |
| J-0154 | Jun 1 | Payment 13 from Westbrook, check 2261, 362.48 to INV-1055 | 1010 Dr 362.48; 1200 Cr 362.48 (Westbrook) |
| J-0155 | Jun 2 | Expense 12, Northgate, bank transfer, 350.00 | 1010 Cr 350.00; 8510 Dr 18.23; 2700 Dr 331.77 |
| J-0156 | Jun 3 | Expense 13, Corliss, debit card, 75.10 | 1010 Cr 75.10; 6050 Dr 75.10 |
| J-0157 | Jun 4 | Void 4 of Expense 13 (reverses J-0156) | 1010 Dr 75.10; 6050 Cr 75.10 |
| J-0158 | Jun 3 | Expense 14, Corliss, debit card, 75.10, copied from Expense 13 | 1010 Cr 75.10; 6030 Dr 75.10 |
| J-0159 | Jun 10 | INV-1056, Hollis (exempt), 350.00 | 1200 Dr 350.00 (Hollis); 4010 Cr 330.00; 4030 Cr 20.00 |
| J-0160 | Jun 14 | Expense 15, Pellbrook, card, 120.00 | 2010 Cr 120.00; 6120 Dr 120.00 |
| J-0161 | Jun 15 | Transfer 2, 1020 to 1010, 1,500.00 | 1020 Cr 1,500.00; 1010 Dr 1,500.00 |
| J-0162 | Jun 18 | Expense 16, Keyline, card, 55.35 | 2010 Cr 55.35; 5010 Dr 55.35 |
| J-0163 | Jun 20 | Transfer 3, 1010 to 2010, 579.40 | 1010 Cr 579.40; 2010 Dr 579.40 |
| J-0164 | Jun 22 | INV-1057, Pinecrest, 660.00 | 1200 Dr 660.00 (Pinecrest); 4010 Cr 660.00 |
| J-0165 | Jul 1 | Expense 17, Cedar Lane, check 1205, 850.00 | 1010 Cr 850.00; 6010 Dr 850.00 |
| J-0166 | Jul 2 | Void 5 of Expense 8 (reverses J-0150) | 2010 Dr 48.00; 6030 Cr 48.00 |
| J-0167 | Jul 2 | Expense 18, no vendor, card, 48.00, copied from Expense 8 | 2010 Cr 48.00; 3020 Dr 48.00 |
| J-0168 | Jul 6 | Expense 19, Fernhill, bank transfer, 1,012.50 | 1010 Cr 1,012.50; 6200 Dr 900.00; 6210 Dr 68.85; 6220 Dr 43.65 |
| J-0169 | Jul 8 | Payment 14 from Pinecrest, check 51207, 660.00 to INV-1057 | 1010 Dr 660.00; 1200 Cr 660.00 (Pinecrest) |
| J-0170 | Jul 12 | Expense 20, Keyline, card, 125.00 | 2010 Cr 125.00; 5010 Dr 140.00; 5010 Cr 15.00 |
| J-0171 | Jul 15 | Tax payment 21, Brindlewick, April 1 to June 30, bank transfer Q2-2027, 6.69 | 1010 Cr 6.69; 2200 Dr 5.04; 7010 Dr 1.65 |
| J-0172 | Jul 20 | Journal entry: the owner puts in 1,000.00 | 1010 Dr 1,000.00; 3010 Cr 1,000.00 |
| J-0173 | Jul 26 | Transfer 4, 1010 to 2010, 175.35 | 1010 Cr 175.35; 2010 Dr 175.35 |

The three invoices, by 0.7's rules:

- INV-1055: 2 × 165.00 = 330.00 tuning; 30.00 parts, taxable. Tax 30.00 × 8.25% = 2.475, half away from zero, 2.48. Total 362.48. Due June 17 (30 days).
- INV-1056: 2 × 165.00 = 330.00; 20.00 parts. Hollis is exempt, so the 20.00 is an exempt sale and there is no tax. Total 350.00.
- INV-1057: 4 × 165.00 = 660.00, no taxable line. Total 660.00.

The loan payment: 3,645.15 × 0.5% = 18.22575, so 18.23 interest; 350.00 − 18.23 = 331.77 principal. The owner typed this split; the fixture only checks that the lines add up.

## Checking, savings, the card and payables, day by day

Checking 1010 from 9,348.20:

| Date | Movement | Balance |
|---|---|---|
| May 3 | −1,087.75 | 8,260.45 |
| May 5 | −284.95 | 7,975.50 |
| May 14 | −239.29 | 7,736.21 |
| May 20 | −450.00 | 7,286.21 |
| May 28 | −2,000.00 | 5,286.21 |
| May 31 | −12.00 | **5,274.21** |
| Jun 1 | −850.00 + 362.48 | 4,786.69 |
| Jun 2 | −350.00 | 4,436.69 |
| Jun 3 | −75.10 (Expense 13) − 75.10 (Expense 14, dated June 3) | 4,286.49 |
| Jun 4 | +75.10 (void of Expense 13) | 4,361.59 |
| Jun 15 | +1,500.00 | 5,861.59 |
| Jun 20 | −579.40 | **5,282.19** |
| Jul 1 | −850.00 | 4,432.19 |
| Jul 6 | −1,012.50 | 3,419.69 |
| Jul 8 | +660.00 | 4,079.69 |
| Jul 15 | −6.69 | 4,073.00 |
| Jul 20 | +1,000.00 | 5,073.00 |
| Jul 26 | −175.35 | **4,897.65** |

Savings 1020: 6,085.13 − 1,500.00 on June 15 = 4,585.13.

The card 2010, owed, from 239.29:

| Date | Movement | Owed |
|---|---|---|
| May 7 | +62.40 | 301.69 |
| May 10 | +418.60 | 720.29 |
| May 12 | +120.00 | 840.29 |
| May 14 | −239.29 (paid) | 601.00 |
| May 24 | −69.60 (refund) | 531.40 |
| May 26 | +48.00 | **579.40** (May 31) |
| Jun 14 | +120.00 | 699.40 |
| Jun 18 | +55.35 | 754.75 |
| Jun 20 | −579.40 (paid) | **175.35** (June 30) |
| Jul 2 | −48.00 (void) + 48.00 (copy) | 175.35 |
| Jul 12 | +125.00 | 300.35 |
| Jul 26 | −175.35 (paid) | **125.00** (July 31) |

Each card payment is the balance owed at the last month end: 239.29 of April 30, 579.40 of May 31, 175.35 of June 30 (`pay_this_card`).

Payables 2100: 522.70 − 237.75 (May 3, Cedar Lane) − 284.95 (May 5, Keyline) = 0.00 from May 5. Tools 1500: 15,000.00 + 349.00 = 15,349.00. Van loan 2700: 3,645.15 − 331.77 = 3,313.38. Capital 3010: 3,000.00 + 1,000.00 = 4,000.00. Draws 3020: 24,500.00 + 2,000.00 + 48.00 = 26,548.00.

Receivables 1200: 763.36; +362.48 on May 18 = 1,125.84 (May 31); −362.48 on June 1; +350.00 on June 10; +660.00 on June 22 = 1,773.36 (June 30); −660.00 on July 8 = 1,113.36 (July 31: Hollis 564.80 + 350.00 = 914.80; Okafor 198.56).

Sales tax payable 2200: 2.56 + 2.48 on May 18 = 5.04, until July 15; then 5.04 − 5.04 = 0.00.

## Income statements

| | May | June | July | May to July |
|---|---|---|---|---|
| 4010 Tuning | 330.00 | 990.00 | — | 1,320.00 |
| 4030 Parts | 30.00 | 20.00 | — | 50.00 |
| **Income** | 360.00 | 1,010.00 | 0.00 | 1,370.00 |
| 5010 Parts used | 69.60 − 69.60 = 0.00 | 55.35 | 140.00 − 15.00 = 125.00 | 180.35 |
| 6010 Workshop rent | 850.00 | 850.00 | 850.00 | 2,550.00 |
| 6030 Van fuel and upkeep | 62.40 + 48.00 = 110.40 | 75.10 | −48.00 (the void) | 137.50 |
| 6040 Bank fees | 12.00 | — | — | 12.00 |
| 6050 (wrong line and its void) | — | 75.10 − 75.10 = 0.00 | — | 0.00 |
| 6100 Legal and accounting | 450.00 | — | — | 450.00 |
| 6120 Website and software | 120.00 | 120.00 | — | 240.00 |
| 6200 Wages | — | — | 900.00 | 900.00 |
| 6210 Payroll taxes | — | — | 68.85 | 68.85 |
| 6220 Payroll service fees | — | — | 43.65 | 43.65 |
| 7010 Taxes and licenses | — | — | 1.65 | 1.65 |
| **Expenses** | 1,542.40 | 1,045.10 | 1,816.15 | 4,403.65 |
| 8510 Interest paid | — | 18.23 | — | 18.23 |
| **Net income** | **−1,182.40** | **−108.68** | **−1,941.15** | **−3,232.23** |

Check: −1,182.40 − 108.68 − 1,941.15 = −3,232.23. And 1,370.00 − 180.35 − 4,403.65 − 18.23 = −3,232.23.

The second quarter (April 1 to June 30): April's 1.17 from invoicing, plus May and June: 1.17 − 1,182.40 − 108.68 = −1,289.91.

## Trial balances and balance sheets

Debits equal credits: May 31 **56,921.41**, June 30 **57,195.59**, July 31 **58,140.20**.

May 31, debits: 5,274.21 + 6,085.13 + 1,125.84 + 15,349.00 + 26,500.00 (draws) + 1,700.00 (rent, Jan and May) + 110.40 + 12.00 + 194.83 + 450.00 + 120.00 = 56,921.41.

The year to July 31: income 4,230.00 + 368.35 + 253.25 = 4,851.60; costs and expenses 180.35 + 3,400.00 + 137.50 + 12.00 + 194.83 + 450.00 + 240.00 + 900.00 + 68.85 + 43.65 + 1.65 + 18.23 = 5,647.06; net income this year −795.46.

The balance sheet of July 31:

- Assets: 4,897.65 + 4,585.13 + 1,113.36 + 15,349.00 − 5,310.00 (depreciation) = **20,635.14**.
- Liabilities: card 125.00 + van loan 3,313.38 = **3,438.38** (payables and sales tax 0.00).
- Equity: capital 4,000.00 − draws 26,548.00 + opening balance equity 31,367.60 + retained earnings 9,172.62 + net income this year −795.46 = **17,196.76**.
- 3,438.38 + 17,196.76 = 20,635.14.

## The expenses list, money out, and the CSV

Voids are hidden: a void document and its void are both left out. A refund counts minus.

| | May | June | July |
|---|---|---|---|
| Documents listed | 9 (Expenses 1 to 6, 9, 10 and Refund 7) | 5 (11, 12, 14, 15, 16) | 5 (17 to 21) |
| Voids hidden | Expense 8 | Expense 13 | none |
| **Total (money out)** | **4,366.10** | **1,450.45** | **2,042.19** |

May by vendor: Cedar Lane 1,087.75; Keyline 284.95 + 418.60 − 69.60 = 633.95; Corliss 62.40; Pellbrook 120.00; Ashgrove 450.00; Northgate 12.00; no vendor 2,000.00. Sum 4,366.10. By paid from: 1010 3,834.70; 2010 531.40.

June by vendor: Cedar Lane 850.00; Corliss 75.10; Keyline 55.35; Northgate 350.00; Pellbrook 120.00. By account: 6010 850.00, 6030 75.10, 5010 55.35, 8510 18.23, 2700 331.77, 6120 120.00. By paid from: 1010 1,275.10; 2010 175.35.

July by vendor: Cedar Lane 850.00; Fernhill 1,012.50; Keyline 125.00; Brindlewick 6.69; no vendor 48.00. By account: 6010 850.00; 6200 900.00; 6210 68.85; 6220 43.65; 5010 125.00; 2200 5.04; 7010 1.65; 3020 48.00. By paid from: 1010 1,869.19; 2010 173.00.

May to July: 4,366.10 + 1,450.45 + 2,042.19 = 7,858.74. The CSV has one row per line of all 21 documents (28 lines), voids shown with their dates; its rows not void add up to 7,858.74.

## Paid to vendors, 2027 (January 1 to July 31)

From documents not void only. There are none before May 1, so 2026 is empty, and January's rent (a journal entry) is not counted.

| Vendor | By bank | By card | Total |
|---|---|---|---|
| Ashgrove Accounting | 450.00 | | 450.00 |
| Brindlewick Revenue Office | 6.69 | | 6.69 |
| Cedar Lane Properties | 1,087.75 + 850.00 + 850.00 = 2,787.75 | | 2,787.75 |
| Corliss Fuel and Auto | 75.10 | 62.40 | 137.50 |
| Fernhill Payroll Services | 1,012.50 | | 1,012.50 |
| Keyline Parts Supply | 284.95 | 418.60 − 69.60 + 55.35 + 125.00 = 529.35 | 814.30 |
| Northgate Savings Bank | 12.00 + 350.00 = 362.00 | | 362.00 |
| Pellbrook Hosting | | 240.00 | 240.00 |
| No vendor | 2,000.00 | 48.00 | 2,048.00 |
| **Total** | **6,978.99** | **879.75** | **7,858.74** |

## Vendor pages, May 1 to July 31

- Keyline: 1500 349.00; 2100 284.95; 5010 69.60 − 69.60 + 55.35 + 140.00 − 15.00 = 180.35; total 814.30. Payables owed 0.00.
- Cedar Lane: 6010 2,550.00; 2100 237.75; total 2,787.75.
- Corliss: 6030 62.40 + 75.10 = 137.50 (Expenses 8 and 13 shown void).
- Northgate: 6040 12.00; 8510 18.23; 2700 331.77; total 362.00.
- Pellbrook 6120 240.00; Ashgrove 6100 450.00; Fernhill 6200 900.00, 6210 68.85, 6220 43.65; Brindlewick 2200 5.04, 7010 1.65.
- Brightwater has no document in the period.

## The sales tax summary

**April 1 to June 30 (the second quarter).** One rate, 8.25%. Invoices: April's INV-1054 (taxable 31.00, non-taxable 165.00, tax 2.56); INV-1055 (taxable 30.00, non-taxable 330.00, tax 2.48); INV-1056 (exempt 20.00, non-taxable 330.00); INV-1057 (non-taxable 660.00). Taxable 61.00, exempt 20.00, non-taxable 1,485.00, **tax 5.04**. No credit note, no void. Paid over in the quarter: none (the payment is dated July 15). Other entries: J-0137, the 7.78 of the first quarter paid on April 20 by journal entry. 2200 moved 5.04 − 7.78 = −2.74, from 7.78 owed on March 31 to **5.04** on June 30.

**July.** No tax charged. Paid over: Tax payment 21, July 15, 5.04 (with 1.65 on 7010; total 6.69). 2200 moves −5.04, to 0.00.

**April 1 to July 31.** Tax 5.04; paid over 5.04; other entries −7.78; 2200 from 7.78 to 0.00.

**The account check on July 31,** from the books' start: tax charged by invoicing's documents 2.99 + 1.90 + 3.20 − 3.20 + 3.20 + 1.59 − 1.90 + 2.56 + 2.48 = 12.82; less paid over 5.04; plus other entries (the opening entry and the year's journal entries, each named) −7.78; 12.82 − 5.04 − 7.78 = 0.00, the balance of 2200.

The attempt to put all 6.69 on 2200 is refused: on July 15, 2200 holds 5.04, and 6.69 is 1.65 more.

## Every attempt that must not post

Each changes nothing. For each, the script also applies it anyway, in its head, and finds exactly the rule named broken (the entry would not balance, a line would be zero, a payables line would have no contact, a money account would get a second line, receivables or sales tax payable would move by a document the reports cannot name, 2200 would go below zero, a refund would be more than its expense, a reversal would fall in closed books or reverse twice).

| Attempt | Done on | Outcome |
|---|---|---|
| The Pellbrook receipt form sent twice | May 13 | returns receipt 2 |
| The same PDF attached to Expense 5 again | May 13 | returns receipt 2 |
| A text file named receipt.pdf | May 13 | refused: `receipt_kind` |
| A 12 MB scan on Expense 4 | May 13 | refused: `receipt_too_large` |
| Ashgrove's 450.00 with its line at 449.99 | May 20 | refused: `lines_not_equal_amount` |
| Ashgrove's fee on 6110, retired February 1, 2026 | May 20 | refused: `retired_account` |
| Keyline refund of 500.00 linked to Expense 4 (418.60) | May 24 | refused: `refund_over_expense` |
| Voiding Expense 4 while Refund 7 links to it | May 24 | refused: `refund_names_expense` |
| April's 2.56 of tax on a line on 2200 | May 31 | refused: `account_not_allowed_on_expense` (tax_form) |
| A line on 1200 | May 31 | refused: `account_not_allowed_on_expense` (receivables) |
| A line on 1010 in an expense from 1010 | May 31 | refused: `account_not_allowed_on_expense` (transfer) |
| Paid from 6040 Bank fees | May 31 | refused: `account_not_money` |
| A payables line with no vendor | May 31 | refused: `payables_needs_vendor` |
| A second line of 0.00 | May 31 | refused: `zero_line` |
| Voiding Expense 13 again, another reason | Jun 4 | refused: `already_void` |
| The same void asked again | Jun 4 | returns void 4 (J-0157) |
| A fuel charge dated May 30, entered June 9 | Jun 9 | refused: `date_in_closed_books` (through May 31) |
| The Pellbrook form sent twice | Jun 14 | returns Expense 15 (J-0160) |
| A transfer from 1010 to 1010 | Jun 15 | refused: `transfer_same_account` |
| Voiding Expense 8 dated May 31 | Jul 2 | refused: `date_in_closed_books` (through May 31) |
| The tax payment's 6.69 all on 2200 | Jul 15 | refused: `tax_payment_over_payable` |

21 attempts: 17 refused, 4 return what the first made.

## What the script checks besides the figures

- Every entry balances, has two lines or more and none of zero; the whole ledger sums to zero.
- Each document's entry is worked back to the document: the money line first and the only line on a bank or card account, then the form's lines in order, the vendor on every line, the source, kind and date.
- Each void turns every line around; each void restores every account, by contact, on every day from its date to July 31.
- Voiding any of the period's 30 document entries (all but the two reversals and the journal entry), on its own date or on July 31, leaves every account as the books without it.
- On each of the 92 days from May 1 to July 31, each of 1010, 1020 and 2010 moves by exactly its documents and J-0172.
- Receivables by customer equal open invoices less credit after every event and at each month end.
- The equation holds on every day; the trial balances balance; the balance sheets agree with a second path entry by entry; each income statement's net income is the change in net assets.
- The sales tax summary's account check agrees for each period and at each month end.
- Paid to vendors agrees with the money lines of the entries; each vendor page agrees with the ledger lines naming the vendor.

The total is 1,724 checks.

## Choices the plan left open

Each is said once in `expenses.json` under `conventions`, by the key in brackets.

1. **Ids.** One expenses table for the three kinds, so "Expense 14", "Refund 7" and "Tax payment 21" share one sequence. Voids continue invoicing's table at row 4. A refused attempt uses no id. Tests should find documents by key (`document_ids`).
2. **Entry numbers** continue the J- sequence after J-0140 (`entry_numbers`), every kind in the journal sequence (`sequence_for_kind`).
3. **Sources**: (expense, id, paid), (vendor_refund, id, refunded), (sales_tax_payment, id, paid), (transfer, id, made); a void is (ledger_entry, entry id, reversed) (`sources`).
4. **Memos.** The plan gives no wording. Patterns such as "Expense 14, Corliss Fuel and Auto, debit card" (`memos`), with method labels such as "bank transfer" (`method_labels`).
5. **Line order.** Money line first, then the form's lines unnetted; a tax payment's 2200 line first among its lines (`line_order`).
6. **Vendor on lines.** On every line, the money line too (`vendor_on_lines`).
7. **Line memos** copied to ledger lines; the money line carries none (`line_memos`).
8. **Two events on one day** are done in the table's order; a close comes after the day's event (`order_within_a_day`).
9. **Void and copy.** Void first, then copy. The copy keeps the date when open and takes the day when closed (`void_and_copy`).
10. **Request keys** are the event keys here. A void asked again the same way returns the first; the same file twice returns the first receipt (`request_keys`).
11. **Receipts.** Kind read from bytes and agreeing with the name; 10 MB; 10 a document; pictures cleaned; gd assumed present; the Pellbrook PDF attached the next day (`receipts`).
12. **Allowed accounts** on lines and as paid from (`allowed_accounts`).
13. **The tax payment.** Paid over not above 2200 on the date; listed under "Paid over" by its own date (`sales_tax_payment`).
14. **The summary's account check** reads from the books' start, every other entry named (`sales_tax_summary`).
15. **The list's totals** hide voids whatever their dates; the CSV shows them (`expenses_list`).
16. **Money out** is the list's total for a month (`money_out`).
17. **Paid to vendors** counts documents only, by bank and by card, "No vendor" last (`paid_to_vendors`).
18. **Vendor pages** show totals by account, documents, payables owed, default account (`vendor_pages`).
19. **Card payments** pay the balance owed at a month end (`pay_this_card`).
20. **Money accounts by day** move by documents and named journal entries only (`money_accounts_by_day`).
21. **New accounts** are added on May 1 (`new_accounts`).
22. **Invoicing in the period** follows 0.7 unchanged (`invoicing_in_the_period`).
23. **The closes** are where the plan's table puts them; July stays open (`the_closes`).
24. **Nothing else happens** in the period: no depreciation, no other bills (`the_new_period_only`).
25. **Reason names** are those of the plan's framework asks where it names them (`refusal_reasons`). An attempt breaking several rules lists them all (`refusal_reasons_when_several_apply`).

Where the plan and its rules disagree:

- **"Paid over (July)" in the second quarter.** Section M asks for the second quarter's summary "with its paid over (July)". Section F says the summary lists payments dated in the range. The payment is dated July 15, outside April to June. By section F, the second quarter shows no payment; the fixture adds July and April to July as periods, where the payment shows.
- **The retired 6110 line.** Section C's reasons have no name for a retired account; the ledger's `retired_account` is used.
- **A zero line.** The fixture uses `zero_line`, as the plan's lines rule; the ledger's own name is `zero_amount`.

## Questions for the accountant

1. **A bill paid in May recorded as a payables line on the expense, with no bill document.** Cedar Lane's December utilities bill of 237.75 sat on 2100. On May 3 one check of 1,087.75 paid it and May's rent: 850.00 to 6010 and 237.75 to 2100. Keyline's 284.95 was paid alone on May 5. Payables are 0.00 from May 5. Is a line on payables, with the vendor named, enough until bills exist?
2. **A void of a closed-month expense lowering the month of the void.** Corliss's 48.00 of May 26 was personal. May was closed, so the void is dated July 2. May keeps the 48.00 of fuel (May's net income stays −1,182.40) and July's fuel is −48.00. Is this the right way, or should May be reopened?
3. **A personal charge on the business card corrected to owner's draws.** The copy of July 2 puts the 48.00 on 3020 Owner's draws, no vendor, still on the card. Draws are 26,548.00 on July 31. Is that how the accountant wants it?
4. **Tax on a sale where none was collected, as an expense in the month paid.** The agency says Hollis's certificate does not cover parts, so 8.25% of INV-1056's 20.00 parts is owed: 1.65. It is paid on July 15 with the 5.04 collected, and put on 7010 Taxes and licenses in July. Should it go to the month of the sale (June) instead?
5. **Year totals per vendor counting a prior-year bill paid this year, and the tax agency.** Paid to vendors in 2027 counts Cedar Lane's and Keyline's December 2026 bills (237.75 and 284.95), paid in May, and lists Brindlewick Revenue Office at 6.69. Is "paid in the year" the right count for the year-end vendor forms, and should the tax agency be left out of them?
6. **A loan split typed by the owner rather than from a schedule.** Northgate's 350.00 on June 2 is split as interest 18.23 (3,645.15 × 0.5%) and principal 331.77, typed by hand. Is a typed split acceptable, or should Books keep the loan's schedule?
7. **A tool bought on a card split from parts in one charge.** Keyline's 418.60 on May 10: a 349.00 key-leveling tool to 1500 Tools and equipment and 69.60 of parts to 5010, later refunded. Is 349.00 worth putting on the balance sheet, or should a small tool be an expense?
8. **The fixture's three months with no spending left as they are.** February to April 2027 have no rent, fuel or other bills, because the invoicing fixture recorded only sales. The fixture leaves them so and adds nothing back. Is that acceptable for a test, given April's net income is 1.17?
