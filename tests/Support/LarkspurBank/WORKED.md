# Larkspur Piano Service, August and September 2027: the bank fixture worked by hand

**SYNTHETIC.** Larkspur Piano Service, its owner, its customers, its vendors, its bank, every account number and every figure here are invented for Anvil Books' tests. Nothing is taken from a real business, bank or person.

This page works the figures of section L of the bank import plan (BOOKS_0.9_BANK_IMPORT_PLAN.md) by hand, from `bank.json`, the statement files in `files/` and the three fixtures it continues. It guards `expectations.php`: the month-end balances, receivables, net income, balance sheets and trial balance totals were worked before the script existed, and the script agrees to the cent. The day-by-day tables and the lists of numbers were written out beside the script's output; each sum is shown so that a reader can follow it. Money is in dollars here; `expected.json` has cents. Every balance is on the ledger's side: a card's balance is shown as owed.

**Every figure in the plan's section L agrees with this working.** A second derivation, made from the plan alone, reached the same figures. How the rest was read, and which ruling (R1 to R24) settles it, is in `CONVENTIONS.md`.

## Where the period starts: July 31, 2027

From the expenses fixture's trial balance of July 31, 2027 (58,140.20 each side):

| Account | July 31 |
|---|---|
| 1010 Checking | 4,897.65 |
| 1020 Savings | 4,585.13 |
| 1050 Undeposited funds | 0.00 |
| 1200 Accounts receivable | 1,113.36 (Hollis 914.80, Okafor 198.56) |
| 2010 Credit card | 125.00 owed |

The last entry is J-0173 (entry id 174). The books are closed through June 30, 2027. The script posts the year, the invoicing period and the expenses period again and compares 3,791, 776 and 2,627 of their figures with the three earlier `expected.json` files. It never uses those files to work a figure.

## The bank starts, August 2

| Account | Books, July 31 | Outstanding | Bank, July 31 |
|---|---|---|---|
| Checking | 4,897.65 | check 1205 of July 1, (850.00) | 4,897.65 + 850.00 = **5,747.65** |
| Savings | 4,585.13 | none | **4,585.13** |
| Card | 125.00 owed | none | **125.00 owed** |

Check 1205 is line 1 of J-0165 and becomes start item 1. Everything else up to entry id 174 is settled. A start at 5,747.66 is refused: 4,897.65 + 850.00 is a cent less.

## Numbers

- Entries: 23 new, J-0174 to J-0196 (entry ids 175 to 197): 20 dated in August, 3 in September.
- By kind: expense 10, vendor refund 1, transfer 1, invoice 2, customer payment 4, deposit 3 (one of them a return), reversal 2.
- Expenses table rows 22 to 32. Transfer 5. Voids 6 and 7. Invoices INV-1058 and INV-1059 (rows 19 and 20, drafts 15 and 16). Customer payments 15 to 18. Deposits 1 to 3.
- Imports 1 to 6 (one taken off). Bank lines 1 to 21 (20 that count). Matches 1 to 20 (one taken off). Statements 1 to 4. One rule.

## Every document and its entry

"Dr" is a debit, "Cr" a credit. The numbers follow the day each was recorded, not its date: what comes from the second file waits for September 1.

| Entry | Date | Recorded | Document | Lines |
|---|---|---|---|---|
| J-0174 | Aug 3 | Aug 3 | Expense 22, Cedar Lane, check 1206 | 1010 Cr 850.00; 6010 Dr 850.00 |
| J-0175 | Aug 4 | Aug 4 | INV-1058, Westbrook, 2 × 165.00 | 1200 Dr 330.00; 4010 Cr 330.00 |
| J-0176 | Aug 4 | Aug 4 | INV-1059, Pinecrest, 1 × 165.00 | 1200 Dr 165.00; 4010 Cr 165.00 |
| J-0177 | Aug 4 | Aug 4 | Payment 15, Hollis, check 7719, INV-1056 | 1050 Dr 350.00; 1200 Cr 350.00 |
| J-0178 | Aug 4 | Aug 4 | Payment 16, Okafor, check 431, INV-1054 | 1050 Dr 198.56; 1200 Cr 198.56 |
| J-0179 | Aug 5 | Aug 5 | Deposit 1 of payments 15 and 16 | 1010 Dr 548.56; 1050 Cr 350.00; 1050 Cr 198.56 |
| J-0180 | Aug 6 | Aug 6 | Expense 23, Pellbrook, card | 2010 Cr 120.00; 6120 Dr 120.00 |
| J-0181 | Aug 9 | Aug 9 | Expense 24, Fernhill, bank transfer | 1010 Cr 1,012.50; 6200 Dr 900.00; 6210 Dr 68.85; 6220 Dr 43.65 |
| J-0182 | Aug 10 | Aug 10 | Payment 17, Westbrook, check 2274, INV-1058 | 1010 Dr 330.00; 1200 Cr 330.00 |
| J-0183 | Aug 10 | Aug 10 | Payment 18, Pinecrest, check 51244, INV-1059 | 1010 Dr 165.00; 1200 Cr 165.00 |
| J-0184 | Aug 11 | Aug 11 | Expense 25, Keyline, card | 2010 Cr 64.20; 5010 Dr 64.20 |
| J-0185 | Aug 12 | Aug 12 | Expense 26, parking, from the bank's line by the rule | 1010 Cr 7.50; 6030 Dr 7.50 |
| J-0186 | Aug 18 | Aug 18 | Refund 27, Keyline, card, linked to Expense 25 | 2010 Dr 20.00; 5010 Cr 20.00 |
| J-0187 | Aug 20 | Aug 20 | Transfer 5, checking to card | 1010 Cr 125.00; 2010 Dr 125.00 |
| J-0188 | Aug 28 | Aug 28 | Expense 28, Ashgrove, check 1207 | 1010 Cr 120.00; 6100 Dr 120.00 |
| J-0189 | Aug 12 | Sep 1 | Expense 29, parking, from the bank's line by the rule | 1010 Cr 7.50; 6030 Dr 7.50 |
| J-0190 | Aug 16 | Sep 1 | Void 6 of payment 18, from the bank's line (reverses J-0183) | 1010 Cr 165.00; 1200 Dr 165.00 |
| J-0191 | Aug 16 | Sep 1 | Expense 30, Northgate, from the bank's line | 1010 Cr 15.00; 6040 Dr 15.00 |
| J-0192 | Aug 31 | Sep 1 | Expense 31, Northgate, from the bank's line | 1010 Cr 12.00; 6040 Dr 12.00 |
| J-0193 | Aug 31 | Sep 1 | Deposit 2, savings interest | 1020 Dr 1.15; 8010 Cr 1.15 |
| J-0194 | Sep 9 | Sep 10 | Void 7 of payment 15, from the bank's line (reverses J-0177) | 1050 Cr 350.00; 1200 Dr 350.00 |
| J-0195 | Sep 9 | Sep 10 | Return 3 of payment 15 | 1010 Cr 350.00; 1050 Dr 350.00 |
| J-0196 | Sep 9 | Sep 10 | Expense 32, Northgate, from the bank's line | 1010 Cr 15.00; 6040 Dr 15.00 |

Count of August's dates: J-0174 to J-0193 is 193 − 174 + 1 = 20. September's: 3.

## Checking, both sides, day by day

The books start at 4,897.65 and the bank at 5,747.65. The last column is the money lines the bank has not shown by that day; the bank's balance is the books' less that.

| Day | In the books | Books | At the bank | Bank | Outstanding |
|---|---|---|---|---|---|
| Jul 31 | | 4,897.65 | | 5,747.65 | (850.00) check 1205 |
| Aug 2 | | 4,897.65 | −850.00 | 4,897.65 | 0.00 |
| Aug 3 | −850.00 | 4,047.65 | | 4,897.65 | (850.00) check 1206 |
| Aug 5 | +548.56 | 4,596.21 | −850.00 | 4,047.65 | 548.56 the deposit |
| Aug 6 | | 4,596.21 | +548.56 | 4,596.21 | 0.00 |
| Aug 9 | −1,012.50 | 3,583.71 | | 4,596.21 | (1,012.50) payroll |
| Aug 10 | +330.00 + 165.00 | 4,078.71 | −968.85 − 43.65 | 3,583.71 | 495.00 two payments |
| Aug 11 | | 4,078.71 | +495.00 | 4,078.71 | 0.00 |
| Aug 12 | −7.50 − 7.50 | 4,063.71 | −7.50 − 7.50 | 4,063.71 | 0.00 |
| Aug 16 | −165.00 − 15.00 | 3,883.71 | −165.00 − 15.00 | 3,883.71 | 0.00 |
| Aug 20 | −125.00 | 3,758.71 | −125.00 | 3,758.71 | 0.00 |
| Aug 28 | −120.00 | 3,638.71 | | 3,758.71 | (120.00) check 1207 |
| Aug 31 | −12.00 | **3,626.71** | −12.00 | **3,746.71** | **(120.00)** |
| Sep 2 | | 3,626.71 | −120.00 | 3,626.71 | 0.00 |
| Sep 9 | −350.00 − 15.00 | **3,261.71** | −350.00 − 15.00 | **3,261.71** | **0.00** |

The bank's own running balances in the three CSV files are these: 4,071.21 in the first file on August 12 (one parking charge of two), 3,746.71 at the end of the second, 3,261.71 at the end of September's.

The twelve August lines sum to −2,000.94: 5,747.65 − 2,000.94 = 3,746.71.

## The card and savings

The card, owed, from 125.00:

| Day in the books | Movement | Owed | Bank's day |
|---|---|---|---|
| Aug 6 | +120.00 Pellbrook | 245.00 | Aug 6 |
| Aug 11 | +64.20 Keyline | 309.20 | Aug 12 |
| Aug 18 | −20.00 refund | 289.20 | Aug 19 |
| Aug 20 | −125.00 paid | **164.20** | Aug 20 |

Savings: 4,585.13 + 1.15 = **4,586.28**. Nothing moves either account in September.

## Undeposited funds

Aug 4: 350.00 + 198.56 = 548.56. Aug 5: 548.56 − 548.56 = 0.00. September 9: the void takes out 350.00 and the return puts it back, 0.00. So it holds 548.56 at the end of August 4 only.

By its parts on September 30: received 548.56, less voided 350.00, less deposited 548.56, plus returned 350.00 = 0.00.

## Receivables

1,113.36 on July 31; +330.00 + 165.00 (the invoices) = 1,608.36; −350.00 − 198.56 (August 4) = 1,059.80; −330.00 − 165.00 (August 10) = 564.80; +165.00 (Pinecrest's void, August 16) = **729.80** on August 31. September 9: +350.00 = **1,079.80**.

| Customer | July 31 | August 31 | September 30 |
|---|---|---|---|
| Hollis | 914.80 | 914.80 − 350.00 = 564.80 | 564.80 + 350.00 = 914.80 |
| Okafor | 198.56 | 0.00 | 0.00 |
| Westbrook | 0.00 | 330.00 − 330.00 = 0.00 | 0.00 |
| Pinecrest | 0.00 | 165.00 − 165.00 + 165.00 = 165.00 | 165.00 |

INV-1056 is open for 350.00 again from September 9, INV-1059 for 165.00 from August 16.

## Section L's table, derived again

| | August 31, 2027 | September 30, 2027 | The plan |
|---|---|---|---|
| Checking, books | 3,626.71 | 3,261.71 | agrees |
| Checking, bank | 3,746.71 | 3,261.71 | agrees |
| Outstanding | check 1207, 120.00 | none | agrees |
| Card owed, books and bank | 164.20 | 164.20 (no statement) | agrees |
| Savings, books and bank | 4,586.28 | 4,586.28 (no statement) | agrees |
| Undeposited funds | 0.00 | 0.00 | agrees |
| Receivables | 729.80 (Hollis 564.80, Pinecrest 165.00) | 1,079.80 (Hollis 914.80, Pinecrest 165.00) | agrees |

## The files, and which lines are new

| Reading | Lines | New | Already here | Looks alike |
|---|---|---|---|---|
| 1. `checking-aug-a.csv`, August 12 | 7 | 7 | 0 | 0 |
| the same again | 7 | 0 | 7 | 0 |
| 2. `checking-aug-b.csv`, September 1 | 6 | 5 | 1 | 0 |
| the same again | 6 | 0 | 6 | 0 |
| 3. `checking-aug.qfx`, after it | 12 | 0 | 0 | 12 |
| 4. `card-aug.ofx` | 4 | 4 | 0 | 0 |
| the same again | 4 | 0 | 4 | 0 |
| 5. `checking-sep.csv` | 3 | 3 | 0 | 0 |
| 6. `card-reversed.ofx`, signs turned, before file 4 | 4 | 4 | 0 | 0 |
| the same, after file 4 | 4 | 0 | 4 | 0 |
| `card-aug.ofx` with the refund unticked, before file 4 | 4 | 3, and 1 left out by the person | 0 | 0 |
| 7. `reused-id.ofx` | 2 | 2, one flagged | 0 | 0 |
| 2 once more, after August is finished | 6 | 0 | 6 | 0 |

Every reading has six counts (R6): the three above, on or before the start, inside a reconciled statement, and left out by the person. The last three are 0 in all of these but the one shown. The six add up to the file's lines.

**A line left out by the person.** On a copy: the card's file with the refund of 20.00 unticked is 3 + 1 = 4, and 3 lines come in. Given again, the 3 are here and the refund is still new: 1 + 3 = 4. Then all 4 are here. It is worked beside the story so that file 4's own count stays 4 new.

**The accounts' keys (R5).** Checking is confirmed as the account ending 4410 when the QFX is read, and its key is kept though none of the twelve lines comes in and no import row is written. The card is confirmed as 2216 when the reversed file is read, before its own. Savings has no file and no key.

**The parking.** The first file has the identity (August 12, −7.50, northgate parking, no check) once and the books hold it 0 times: 1 − 0 = 1 new. The second has it twice and the books hold it once: 2 − 1 = 1 new, ordinal 2. Given again, 2 − 2 = 0.

**The QFX.** Its lines have bank ids, the CSV's have none, so no identity is here. Each of the twelve has the date and amount of a line that is, so each looks alike. The two parking lines each look like both.

**All cuts of August.** The twelve lines can be cut into a first file ending after any line and a second beginning at or before that point in 13 × 14 ÷ 2 = 91 ways. 90 bring in the month exactly. The other is the plan's stated limit: the first ends after the first parking line and the second begins with only the second. It leaves 11 lines.

## The matches

| Match | Bank side | Books side | Sum |
|---|---|---|---|
| 1, taken off | line 1 (check 1205) | J-0174 (check 1206) | (850.00) |
| 2 | line 1 | start item 1 | (850.00) |
| 3 | line 2 | J-0174 | (850.00) |
| 4 | line 3 | J-0179 | 548.56 |
| 5, two to one | lines 4 and 5: (968.85) + (43.65) | J-0181 | (1,012.50) |
| 6, one to two | line 6 | J-0182 and J-0183: 330.00 + 165.00 | 495.00 |
| 7 and 8, recorded by the rule | lines 7 and 8 | J-0185, J-0189 | (7.50) each |
| 9, returned | line 9 | J-0190, the void | (165.00) |
| 10 and 12, recorded | lines 10 and 12 | J-0191, J-0192 | (15.00), (12.00) |
| 11 | line 11 | J-0187 line 1 | (125.00) |
| 13 to 16, the card | lines 13 to 16 | J-0180, J-0184, J-0186, J-0187 line 2 | (120.00), (64.20), 20.00, 125.00 |
| 17, savings | line 18 | J-0193 | 1.15 |
| 18 | line 19 | J-0188, check 1207 | (120.00) |
| 19, returned | line 20 | J-0195, the return | (350.00) |
| 20, recorded | line 21 | J-0196 | (15.00) |

19 stand: 12 matched, 5 recorded, 2 returned. Bank line 17 (1.14, mistyped) went with its import. All 20 lines that count are matched, and so is every bank or card line of the 23 entries.

## The statements

Condition 1 is that every bank line up to the end date is matched. Condition 2 is the start plus the bank's lines. The last sum is why the books differ.

**Checking, August 31, finished September 1:** 12 lines, all matched. 5,747.65 − 2,000.94 = 3,746.71, the closing balance. 3,746.71 = 3,626.71 − (−120.00) + 0.00. Last entry id 193 (J-0192).

**Card, August 31:** 4 lines. −125.00 − 39.20 = −164.20; typed as 164.20 owed. −164.20 = −164.20 − 0.00. Last entry id 193.

**Savings, August 31:** 1 line. 4,585.13 + 1.15 = 4,586.28 = the books. Last entry id 194 (J-0193).

**Checking, September 30, finished October 1:** 15 lines from the start, 3 of them September's. 5,747.65 − 2,000.94 − 485.00 = 3,261.71 = the books. Nothing outstanding. Last entry id 197 (J-0196).

August's statement worked again after Hollis's return: the void and the return are ids 195 and 196, after its last entry id 193, and are dated in September. Its deposit of 548.56 is still matched. Check 1207 is matched now, but to a line of September 2, so on August 31 it is still outstanding. Nothing changes.

**No match in this story straddles an end date** (R1), so the last term of section I's equation is 0.00 in all four statements and on every day. Four cases are worked on copies of August's statement for checking, each with one more match:

| Added | Bank | Books | Outstanding | Straddling |
|---|---|---|---|---|
| 5.00 out at the bank August 30, in the books September 2 | 3,741.71 | 3,626.71 | (120.00) | (5.00) − 0.00 = (5.00) |
| 5.00 out in the books August 31; at the bank 3.00 August 31 and 2.00 September 1 | 3,743.71 | 3,621.71 | (120.00) | (3.00) − (5.00) = 2.00 |
| 10.00 and (10.00) in the books alone, August 29 and 30, with a reason (R13a) | 3,746.71 | 3,626.71 | (120.00), the pair off the list | 0.00 |
| 10.00 August 29 and (10.00) September 2, the same | 3,746.71 | 3,636.71 | (120.00) + 10.00 = (110.00) | 0.00 |

Bank = books − outstanding + straddling: 3,626.71 + 120.00 − 5.00 = 3,741.71; 3,621.71 + 120.00 + 2.00 = 3,743.71; 3,626.71 + 120.00 = 3,746.71; 3,636.71 + 110.00 = 3,746.71.

## The reports

Income statements:

| | August | September |
|---|---|---|
| 4010 Tuning | 330.00 + 165.00 = 495.00 | |
| 5010 Parts used | 64.20 − 20.00 = 44.20 | |
| 6010 Workshop rent | 850.00 | |
| 6030 Van fuel and upkeep (the parking) | 15.00 | |
| 6040 Bank fees | 15.00 + 12.00 = 27.00 | 15.00 |
| 6100 Legal and accounting | 120.00 | |
| 6120 Website and software | 120.00 | |
| 6200, 6210, 6220 payroll | 900.00 + 68.85 + 43.65 = 1,012.50 | |
| **Expenses** | 2,144.50 | 15.00 |
| 8010 Interest earned | 1.15 | |
| **Net income** | 495.00 − 44.20 − 2,144.50 + 1.15 = **−1,692.55** | **−15.00** |

The year so far: −795.46 − 1,692.55 = −2,488.01 on August 31; −2,503.01 on September 30.

Balance sheets:

- August 31. Assets 3,626.71 + 4,586.28 + 729.80 + 15,349.00 − 5,310.00 = **18,981.79**. Liabilities 164.20 + 3,313.38 = **3,477.58**. Equity 17,196.76 − 1,692.55 = **15,504.21**. 3,477.58 + 15,504.21 = 18,981.79.
- September 30. Assets 3,261.71 + 4,586.28 + 1,079.80 + 15,349.00 − 5,310.00 = **18,966.79**. Liabilities 3,477.58. Equity 15,504.21 − 15.00 = **15,489.21**. 3,477.58 + 15,489.21 = 18,966.79.

Trial balances: August 31, debits 3,626.71 + 4,586.28 + 729.80 + 15,349.00 + 26,548.00 (draws) + 224.55 + 4,250.00 + 152.50 + 39.00 + 194.83 + 570.00 + 360.00 + 1,800.00 + 137.70 + 87.30 + 1.65 + 18.23 = **58,675.55**. Credits 5,310.00 + 164.20 + 3,313.38 + 4,000.00 + 9,172.62 + 31,367.60 + 4,725.00 + 368.35 + 253.25 + 1.15 = **58,675.55**. September moves 365.00 out of checking, 350.00 into receivables and 15.00 into fees, all debits: 58,675.55 again.

## Attempts that are refused, left out, or answered with the first result

Each changes nothing. For each, the script also applies it anyway, in its head, and finds exactly the rule named broken. (A file's faults are found a second time by plain marks in its text.)

| Attempt | Done on | Outcome |
|---|---|---|
| Checking's start at 5,747.66 | Aug 2 | refused: `start_does_not_agree` |
| Reversing J-0172 of July 20, settled at the start | Aug 2 | refused: `entry_settled` (R19) |
| The start, the deposit and the import forms sent twice | Aug 2, 5, 12 | return start 1, Deposit 1, import 1 |
| Voiding Hollis's payment while Deposit 1 stands | Aug 5 | refused: `payment_in_deposit` |
| A sign-in page saved as .ofx | Aug 12 | refused: `file_is_a_web_page` |
| An investment-only OFX | Aug 12 | refused: `file_investments_only` |
| A file in Canadian dollars | Aug 12 | refused: `file_other_currency` |
| A PDF renamed .csv | Aug 12 | refused: `file_is_a_pdf` |
| An OFX with a sign-on error | Aug 12 | refused: `file_sign_on_error` |
| A file of 5,242,881 bytes, made by the test | Aug 12 | refused: `file_too_large` |
| 12.345 on line 4 | Aug 12 | refused: `amount_not_read`, line 4 |
| The card's statement given for checking, before any file of the card's | Aug 12 | refused: `file_of_another_kind` (R7) |
| Line 2 to check 1206 while match 1 holds it | Aug 12 | refused: `money_line_matched` |
| Line 1 to check 1205 while match 1 holds it | Aug 12 | refused: `bank_line_matched` |
| An expense form for line 1 opened before match 1 came off | Aug 12 | refused: `line_changed` (its attempt 0, the line's 1) |
| The right match for line 1, on a match form opened before match 1 came off | Aug 12 | refused: `line_changed` (R11) |
| Line 1 to check 1205 by its ledger line, not the start's item | Aug 12 | refused: `start_item_by_its_line` (R12) |
| Line 2 to June's rent, 850.00, settled at the start | Aug 12 | refused: `money_line_settled` (R12) |
| Match 1 taken off twice; match 2's form twice; the parking form twice | Aug 12 | return removal 1, match 2, Expense 26 with match 7 |
| Voiding August's rent while matched | Aug 12 | refused: `entry_matched` |
| Taking off import 1 | Aug 12 | refused: `import_has_a_match` |
| Checking's QFX given for savings | Sep 1 | refused: `file_of_another_account` |
| Checking's QFX given for the card | Sep 1 | refused: `file_of_another_kind` (R7) |
| Pinecrest's return form twice | Sep 1 | returns void 6 |
| Finishing August with the month's fee unmatched | Sep 1 | refused: `bank_line_unmatched` |
| Closing at 3,746.72 | Sep 1 | refused: `closing_balance_differs` |
| The statement's form twice | Sep 1 | returns statement 1 |
| A statement ending August 15 at 4,063.71 | Sep 1 | refused: `end_date_not_later` |
| A second statement ending August 31 | Sep 1 | refused: `end_date_not_later` (R2) |
| Taking off match 4 inside the finished statement | Sep 1 | refused: `match_reconciled` |
| Voiding August's rent once reconciled | Sep 1 | refused: `entry_reconciled` |
| Reversing J-0172 again, now under a finished statement | Sep 1 | refused: `entry_settled`, the same answer (R19) |
| A line dated August 24 typed after August is finished | Sep 1 | refused: `date_in_reconciled_statement` (R8) |
| `reused-id.ofx`, two lines dated August 24, after August is finished | Sep 1 | left out: 2 lines inside a reconciled statement, 0 new, no row (R8, R5) |
| The card's statement given for checking, the card's key now kept | Sep 1 | refused: `file_of_another_kind` (R7) |
| The card's (120.00) to checking's check 1207, (120.00) | Sep 1 | refused: `another_account` |
| 1.14 at the bank to 1.15 in the books | Sep 1 | refused: `sides_not_equal` |
| The mistyped import taken off twice | Sep 1 | returns removal 1 |
| Hollis's return form twice | Sep 10 | returns void 7 and Return 3 |
| Voiding Deposit 1 while Hollis's return stands | Sep 10 | refused twice over: `deposit_has_return` (R15), `entry_reconciled` |
| Voiding Return 3 | Sep 10 | refused twice over: `return_not_voided` (R15), `entry_matched` |
| Undoing August once September is finished | Oct 1 | refused: `not_the_latest_statement` |

46 attempts: 35 refused, 1 left out, 10 return what the first made.

## What the script checks besides the figures

- After every event: every standing match has equal sides on one account; no line is in two; undeposited funds is its waiting payments; receivables by customer are the documents'; importing, matching and finishing posted nothing; every finished statement worked again says what it said.
- On each of the 62 days from July 31 to September 30, for each of the three accounts, the bank's balance is the books' less outstanding.
- Each file's running balance follows its amounts and equals the balance worked here; the QFX has the CSV files' dates and amounts; the reversed file is the card's turned; PHP's own XML reader finds the same lines in the XML files.
- Each returned payment leaves receivables as if it had never been paid, and undeposited funds unchanged.
- The equation holds on every day, the trial balances and balance sheets balance, and net income is the change in net assets.

The total is 1,552 checks.

## Choices the plan left open

Each is said once in `bank.json` under `conventions`, by the key in brackets. `CONVENTIONS.md` says which ruling settles it, or that it is the fixture's own.

1. **Ids** continue the older tables; the new tables start at 1 (`document_ids`).
2. **Entry numbers** follow the day of recording, not the date (`entry_numbers`), all in the journal sequence (`sequence_for_kind`).
3. **When things are done**: August 2, 12, September 1, 10 and October 1 (`days_things_are_done`), and the order within a day (`order_within_a_day`).
4. **Sources and memos** of deposits and returns (`sources`), (`memos`).
5. **Lines of a deposit** and of a return (`deposit_lines`).
6. **What a form opened from a line starts with** (`recording_defaults`).
7. **The interest** is recorded, then matched (`interest_is_matched`).
8. **Request keys** and T12's text (`request_keys`).
9. **The start's** items, order and last entry id (`bank_start`).
10. **Reading files** (`file_reading`), CSV answers (`csv_answers`), OFX fields (`ofx_reading`).
11. **The bank's words** (`bank_descriptions`).
12. **Identity** and its hash (`identity`), counting (`counting`), look-alikes (`looks_alike`), a reused id (`id_used_before`), and the groups in order (`groups_of_lines`).
13. **An import with nothing new** writes no row (`nothing_new`); what a row keeps (`import_rows`).
14. **The account's key** (`account_key`), and turned signs (`reversed_signs`).
15. **A card number in a description** (`long_digit_runs`).
16. **Typed lines** and the mistyped one (`typed_lines`).
17. **The crossed rents** (`crossed_rents`).
18. **The rule** (`rule`).
19. **The door** for a returned payment (`returned_payment`), and what undeposited funds adds up from (`undeposited_funds`).
20. **Outstanding against straddling** (`outstanding_and_straddling`), and the statement's figures (`reconciliation`).
21. **What is held**, and by which name (`what_is_held`); the journal entry the statement covers (`journal_entry_covered`).
22. **Files read beside the story** (`side_readings`), and the refused samples (`refused_samples`).
23. **Checks' numbers and splits** (`payment_details`).
24. **No closes** (`the_closes`), and nothing else happens (`the_new_period_only`).
25. **Reason names** (`refusal_reasons`), and several at once (`refusal_reasons_when_several_apply`).
