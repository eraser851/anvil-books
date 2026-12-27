# Larkspur Piano Service, October and November 2027: the bills fixture worked by hand

**SYNTHETIC.** Larkspur Piano Service, its owner, its customers, its vendors, every document number and every figure here are invented for Anvil Books' tests. Nothing is taken from a real business, bank or person.

This page works the figures of section K of the vendor bills plan (BOOKS_ROAD_AFTER_0.9_PLAN.md, Part 2) by hand, from `bills.json` and the four fixtures it continues. It guards `expectations.php`: the entries, ids, applications, balances, net income, what is owed and the November 30 balance sheet were worked before the script existed, and the script agrees to the cent. The trial balance totals, the October 31 balance sheet and the year's figures in "What vendors were paid" were written out beside the script's output; each sum is shown so that a reader can follow it, except the year's, which only the script works. Money is in dollars here; `expected.json` has cents. Every balance is at the end of the day.

**Every figure in the plan's section K agrees with this working, but for two rows a ruling changed.** The owner ruled on six readings the plan left open on December 26, 2026; `CONVENTIONS.md` lists them. By ruling 2 a payment run pays by the vendor's name, so Ashgrove has check 1208 and J-0201 and Cedar Lane 1209 and J-0202, the other way round from the plan's table as first written. No amount, balance or total changed.

## Where the period starts: September 30, 2027

| Account | September 30 |
|---|---|
| 1010 Checking | 3,261.71 |
| 1020 Savings | 4,586.28 |
| 2010 Credit card | 164.20 owed |
| 1200 Accounts receivable | 1,079.80 (Hollis 914.80, Pinecrest 165.00) |
| 2100 Accounts payable | 0.00 |
| 1500 Tools and equipment, less 1510 depreciation | 15,349.00 less 5,310.00 |
| 2700 Van loan | 3,313.38 |

197 entries, the last J-0196. The books are closed through June 30, 2027. Assets 3,261.71 + 4,586.28 + 1,079.80 + 15,349.00 - 5,310.00 = 18,966.79; liabilities 164.20 + 3,313.38 = 3,477.58; equity 15,489.21.

## Numbers

- Entries continue at J-0197, bills start at Bill 1, vendor credits at 1, bill payments at 1.
- The carried-in bill is Bill 1. It has no lines and no entry.
- Voids continue at 8 (seven before), expenses at 33, customer payments at 19, the journal draft is 111, the typed bank line is import 7 and bank line 22, and its match is 21.
- Vendor terms, entered October 2: Keyline 30 days, Corliss 14, Brightwater 30. The others have none, so their bills are due on their own date.

## Every document and its entry

Dr raises an asset or a cost, Cr raises a debt. A bill puts its total on payables first; a payment puts its money line first.

| Entry | Date | Document | Lines |
|---|---|---|---|
| J-0197 | Oct 1 | Journal entry, Ashgrove's September bookkeeping | 6100 Dr 150.00; 2100 Cr 150.00 |
| none | Oct 2 | Payables start date October 2 | nothing posts |
| none | Oct 2 | Bill 1, Ashgrove, carried in, dated Oct 1, 150.00 | nothing posts |
| J-0198 | Oct 4 | Bill 2, Cedar Lane, due Oct 10 | 2100 Cr 850.00; 6010 Dr 850.00 |
| J-0199 | Oct 6 | Bill 3, Keyline, due Nov 5 | 2100 Cr 312.40; 5010 Dr 187.40; 1500 Dr 125.00 |
| J-0200 | Oct 8 | Payment 19, Hollis, check 7731 | 1010 Dr 914.80; 1200 Cr 914.80 |
| J-0201 | Oct 8 | Bill payment 1, Ashgrove, check 1208, Bill 1 | 1010 Cr 150.00; 2100 Dr 150.00 |
| J-0202 | Oct 8 | Bill payment 2, Cedar Lane, check 1209, Bill 2 | 1010 Cr 850.00; 2100 Dr 850.00 |
| J-0203 | Oct 14 | Vendor credit 1, Keyline, for Bill 3 | 2100 Dr 46.80; 5010 Cr 46.80 |
| J-0204 | Oct 18 | Bill 4, Keyline, due Nov 17 | 2100 Cr 96.25; 5010 Dr 96.25 |
| J-0205 | Oct 20 | Bill 5, Corliss, due Nov 3 | 2100 Cr 268.00; 6030 Dr 268.00 |
| J-0206 | Oct 25 | Bill payment 3, Corliss, part of Bill 5 | 1010 Cr 100.00; 2100 Dr 100.00 |
| J-0207 | Oct 29 | Expense 33, Pellbrook, card | 2010 Cr 120.00; 6120 Dr 120.00 |
| J-0208 | Oct 29 | Bill 6, Pellbrook, a mistake, due Oct 29 | 2100 Cr 120.00; 6120 Dr 120.00 |
| J-0209 | Nov 3 | Bill payment 4, Keyline, check 1210, Bills 3 and 4 and 38.15 kept | 1010 Cr 400.00; 2100 Dr 400.00 |
| J-0210 | Nov 5 | Void 8 of Bill 6 | 2100 Dr 120.00; 6120 Cr 120.00 |
| J-0211 | Nov 8 | Bill 7, Keyline, due Dec 8 | 2100 Cr 88.15; 5010 Dr 88.15 |
| J-0212 | Nov 10 | Bill 8, Cedar Lane, due Nov 10 | 2100 Cr 850.00; 6010 Dr 850.00 |
| J-0213 | Nov 10 | Bill payment 5, Cedar Lane, check 1211, Bill 8 | 1010 Cr 850.00; 2100 Dr 850.00 |
| J-0214 | Nov 12 | Bill payment 6, Corliss, from savings, Bill 5 | 1020 Cr 168.00; 2100 Dr 168.00 |
| J-0215 | Nov 12 | Void 9 of Bill payment 6 | 1020 Dr 168.00; 2100 Cr 168.00 |
| J-0216 | Nov 12 | Bill payment 7, the copy of Bill payment 6, Corliss, from checking, Bill 5 | 1010 Cr 168.00; 2100 Dr 168.00 |
| J-0217 | Nov 15 | Vendor credit 2, Keyline, a rebate | 2100 Dr 30.00; 5010 Cr 30.00 |
| J-0218 | Nov 18 | Credit refund 1, Keyline | 1010 Dr 30.00; 2100 Cr 30.00 |
| J-0219 | Nov 22 | Bill payment 8, Keyline, from the bank's line, Bill 7 | 1010 Cr 50.00; 2100 Dr 50.00 |
| J-0220 | Nov 22 | Bill 9, Brightwater, due Dec 22 | 2100 Cr 642.00; 1300 Dr 642.00 |

That is 24 entries: 197 + 24 = 221. The vendor is named on every line of a bill, a credit, a payment and a refund of a credit.

## Day by day

- **October 1.** Odile still books a bill the old way: 150.00 on payables, by a journal entry. Payables: Ashgrove 150.00.
- **October 2.** She sets the start date. On the day before it, October 1, payables hold Ashgrove 150.00 and nothing else. She carries in Bill 1 for 150.00. Carried in 150.00, on the books 150.00, difference 0.00 for every vendor.
- **October 4 and 6.** Bills 2 and 3: 187.40 + 125.00 = 312.40. Payables 150.00 + 850.00 + 312.40 = 1,312.40.
- **October 8.** Hollis pays 914.80, so checking is 3,261.71 + 914.80 = 4,176.51. The run ticks Bill 1 and Bill 2: 150.00 + 850.00 = 1,000.00, two vendors, paid by name: Ashgrove by check 1208, then Cedar Lane by check 1209. Checking 3,176.51. Bill 3 is left: payables 312.40.
- **October 14.** Strings go back: 46.80 comes off Bill 3. 312.40 - 46.80 = 265.60.
- **October 18, 20, 25.** Bill 4 for 96.25; Bill 5 for 268.00, of which 100.00 is paid: 168.00 left. Checking 3,076.51.
- **October 29.** The host charges the card 120.00, and by mistake its bill is entered too. October's hosting is counted twice: 240.00.
- **November 3.** Check 1210 for 400.00. Bills 3 and 4 come to 265.60 + 96.25 = 361.85, and 400.00 - 361.85 = 38.15 is kept as a credit with Keyline.
- **November 4.** October is closed, in one step from June 30.
- **November 5.** Bill 6 is voided. October is closed, so the void is dated November 5 and lowers November's hosting to -120.00.
- **November 8.** Bill 7 for 88.15. The 38.15 is used on it, which posts nothing: 88.15 - 38.15 = 50.00 left.
- **November 10.** November's rent is a bill and is paid the same day, check 1211.
- **November 12.** The rest of Bill 5, 168.00, is paid from savings by mistake. The void puts savings back to 4,586.28 and Bill 5 is owed 168.00 again; the copy pays it from checking and names Bill payment 6 as the payment it copies.
- **November 15 and 18.** A rebate of 30.00 is a credit for no bill; Keyline sends it as money three days later.
- **November 22.** The bank's line of 50.00 to Keyline is recorded as a payment of the rest of Bill 7 and matched to the line. Bill 9, insurance for a year from December 1, is 642.00 on prepaid insurance.

## What was applied to what

| Row | Bill | From | Amount | Date |
|---|---|---|---|---|
| 1 | Bill 1 | Bill payment 1 | 150.00 | Oct 8 |
| 2 | Bill 2 | Bill payment 2 | 850.00 | Oct 8 |
| 3 | Bill 3 | Vendor credit 1 | 46.80 | Oct 14 |
| 4 | Bill 5 | Bill payment 3 | 100.00 | Oct 25 |
| 5 | Bill 3 | Bill payment 4 | 265.60 | Nov 3 |
| 6 | Bill 4 | Bill payment 4 | 96.25 | Nov 3 |
| 7 | Bill 7 | Bill payment 4 | 38.15 | Nov 8 |
| 8 | Bill 8 | Bill payment 5 | 850.00 | Nov 10 |
| 9 | Bill 5 | Bill payment 6 | 168.00 | Nov 12 |
| 10 | Bill 5 | Bill payment 6, release of row 9 | (168.00) | Nov 12 |
| 11 | Bill 5 | Bill payment 7 | 168.00 | Nov 12 |
| 12 | Bill 7 | Bill payment 8 | 50.00 | Nov 22 |

Credit refund 1 draws 30.00 from Vendor credit 2. Bill payment 4 is used up: 265.60 + 96.25 + 38.15 = 400.00.

## The check numbers suggested

One more than the number of the check dated latest from the account, of any kind; of several on that date, the largest number. The checks from checking before October, by date: 1302 on March 24 (the refund to a customer), 1201 on May 3, 1202 on May 5, 1203 on May 20, 1204 on June 1, 1205 on July 1, 1206 on August 3 and 1207 on August 28.

| Form | The check dated latest | Suggested |
|---|---|---|
| The run, October 8 | 1207, August 28 | 1208, and 1209 for the second payment |
| Bill payment 4, November 3 | 1208 and 1209, October 8; the larger is 1209 | 1210 |
| Bill payment 5, November 10 | 1210, November 3 | 1211 |

One more than the largest number ever used would be 1303, because of the customer's refund.

## What each vendor is owed, on every day something changes

| End of | Open bills | Credit held | Payables |
|---|---|---|---|
| Oct 1 | Bill 1 150.00 | | 150.00 |
| Oct 4 | Bill 1 150.00, Bill 2 850.00 | | 1,000.00 |
| Oct 6 | the same, Bill 3 312.40 | | 1,312.40 |
| Oct 8 | Bill 3 312.40 | | 312.40 |
| Oct 14 | Bill 3 265.60 | | 265.60 |
| Oct 18 | Bill 3 265.60, Bill 4 96.25 | | 361.85 |
| Oct 20 | the same, Bill 5 268.00 | | 629.85 |
| Oct 25 | Bills 3 and 4 361.85, Bill 5 168.00 | | 529.85 |
| Oct 29 | the same, Bill 6 120.00 | | 649.85 |
| Nov 3 | Bill 5 168.00, Bill 6 120.00 | Keyline 38.15 | 249.85 |
| Nov 5 | Bill 5 168.00 | Keyline 38.15 | 129.85 |
| Nov 8 | Bill 5 168.00, Bill 7 50.00 | | 218.00 |
| Nov 10 | the same | | 218.00 |
| Nov 12 | Bill 7 50.00 | | 50.00 |
| Nov 15 | Bill 7 50.00 | Keyline 30.00 | 20.00 |
| Nov 18 | Bill 7 50.00 | | 50.00 |
| Nov 22 | Bill 9 642.00 | | 642.00 |

## What you owe

| | Not due | 1 to 30 days late | Credits | Total |
|---|---|---|---|---|
| October 31 | 529.85 (Keyline 361.85, Corliss 168.00) | 120.00 (Pellbrook, Bill 6, 2 days) | 0.00 | **649.85** |
| November 10 | 50.00 (Keyline, Bill 7) | 168.00 (Corliss, Bill 5, 7 days) | 0.00 | **218.00** |
| November 30 | 642.00 (Brightwater, Bill 9) | 0.00 | 0.00 | **642.00** |

Nothing is more than 30 days late. Each total is payables on that day's trial balance. Home says: on October 31, 2 bills of 433.60 due in seven days (168.00 + 265.60) and 1 late of 120.00; on November 10, 1 late of 168.00; on November 30, nothing.

## Balances

- Checking, October 31: 3,261.71 + 914.80 - 850.00 - 150.00 - 100.00 = **3,076.51**.
- Checking, November 30: 3,076.51 - 400.00 - 850.00 - 168.00 + 30.00 - 50.00 = **1,638.51**.
- Savings: 4,586.28 - 168.00 + 168.00 = **4,586.28**.
- Card: 164.20 + 120.00 = **284.20** owed, both month ends.
- Receivables: 1,079.80 - 914.80 = **165.00**, Pinecrest.
- Tools and equipment: 15,349.00 + 125.00 = **15,474.00**. Prepaid insurance: **642.00** on November 30.

## The reports

| | October | November |
|---|---|---|
| 5010 Parts used | 187.40 - 46.80 + 96.25 = 236.85 | 88.15 - 30.00 = 58.15 |
| 6010 Workshop rent | 850.00 | 850.00 |
| 6030 Van fuel and upkeep | 268.00 | |
| 6100 Legal and accounting fees | 150.00 | |
| 6120 Website and software | 120.00 + 120.00 = 240.00 | (120.00) |
| **Net income** | **(1,744.85)** | **(788.15)** |

There is no income in either month. For the year to September 30 net income was (2,503.01); to October 31 (4,247.86); to November 30 (5,036.01).

| Balance sheet | October 31 | November 30 |
|---|---|---|
| Checking | 3,076.51 | 1,638.51 |
| Savings | 4,586.28 | 4,586.28 |
| Receivables | 165.00 | 165.00 |
| Prepaid insurance | | 642.00 |
| Tools and equipment, less depreciation | 10,164.00 | 10,164.00 |
| **Assets** | **17,991.79** | **17,195.79** |
| Card | 284.20 | 284.20 |
| Payables | 649.85 | 642.00 |
| Van loan | 3,313.38 | 3,313.38 |
| **Liabilities** | **4,247.43** | **4,239.58** |
| **Equity** | 15,489.21 - 1,744.85 = **13,744.36** | 13,744.36 - 788.15 = **12,956.21** |

Trial balance, a side. September 30: 58,675.55. On the debit side October adds 1,744.85 of costs and 125.00 of tools and takes off 185.20 of checking and 914.80 of receivables, 769.85 in all; on the credit side the card adds 120.00 and payables 649.85, 769.85. October 31: **59,445.40**. In November checking falls 1,438.00, prepaid insurance rises 642.00 and costs 788.15, a fall of 7.85; payables fall from 649.85 to 642.00, the same 7.85. November 30: **59,437.55**.

## What vendors were paid

| Vendor | Payments that stand | Refunded of a credit |
|---|---|---|
| Cedar Lane Properties | 850.00 + 850.00 = 1,700.00 | |
| Keyline Parts Supply | 400.00 + 50.00 = 450.00 | 30.00 |
| Corliss Fuel and Auto | 100.00 + 168.00 = 268.00 | |
| Ashgrove Accounting | 150.00 | |
| **Together** | **2,568.00** | **30.00** |

The payment of 168.00 from savings is void and does not count. October 1,100.00, November 1,468.00. Money out: October 1,100.00 + 120.00 (the card) = 1,220.00; November 1,468.00 - 30.00 = 1,438.00. For the year to November 30 the script adds the expenses, refunds and tax payments counted in the expenses fixture's way: 12,720.44.

## What must be refused, and what is answered with the first result

17 attempts are refused, each for one reason; 8 forms are sent twice and answered with what the first made. None writes anything.

| Attempt | Why |
|---|---|
| A journal entry, an expense and a vendor refund with a line on 2100, dated October 5 | payables move only through bills |
| The start date changed after bills exist | it is fixed |
| Bill 4 typed with Bill 3's number, not ticked | the same number twice |
| A bill's line on 2100, and one on 1010 | the account is not allowed |
| 96.25 with a line of 96.24 | the lines do not add up |
| A second credit for Bill 3, of 265.61 | 46.80 + 265.61 = 312.41, above 312.40 |
| A payment to Corliss of Keyline's Bill 4 | another vendor's bill |
| Check 1210 without the tick | 400.00 is 38.15 more than 361.85 |
| Bill 3 voided on November 3 | Vendor credit 1 and Bill payment 4 are applied to it |
| A bill dated October 30, entered November 4 | October is closed |
| Bill 7 voided with the date November 7 | before the bill |
| The 38.15 used again on a new form | nothing is left of it |
| Bill payment 8 voided | the bank's line is matched to it |
| Brightwater retired | it is owed 642.00 |

Sent twice: the form of Bill 3, of the run (both payments come back), of Vendor credit 1, of Bill payment 4, of Bill 6's void, of the use of the 38.15, of Credit refund 1, and the form opened from the bank's line.

## The accountant's three questions

The figures are built as the plan recommends. Another answer would change these and no others.

1. **A payment's rest kept as a credit on payables.** Were it an advance, an asset: Bill payment 4 has a third line of 38.15, payables from November 3 to 7 are 38.15 higher (288.00 on November 3, 168.00 on November 5) and assets the same amount higher; using it on November 8 needs an entry of its own, so every number after J-0211 moves by one and the last is J-0221. October 31, November 10 and November 30 keep their balances. If an unused vendor credit were an asset too, payables from November 15 to 17 are 50.00 and not 20.00, with more entries again.
2. **A vendor credit lowers the purchase's account on the credit's date.** Were it another account: 5010 is 283.65 in October and 88.15 in November, and that account takes 46.80 and 30.00 the other way. Net income is the same while the account is on the income statement. Were it the purchase's date: Vendor credit 1 is for a bill of the same month, so only its day changes, and Vendor credit 2 is for no bill.
3. **A bill voided after its month closed lowers the open month.** Were October reopened and the void dated in it: October's net income is (1,624.85) and November's (908.15); on October 31 payables are 529.85 and equity 13,864.36. November 30's balance sheet is the same.

## What the story does not hold

Rules of sections A to J that no event or attempt here shows, so that a test needs a case of its own: "This is another bill" ticked; a void bill's number used again; one payment refused inside a run while the other stands; several payments for one bank line; a bill payment returned by the bank; a use of a credit taken off by hand; a carried-in credit; a start date refused because of an earlier line on payables or the lock; a bill dated before the start date; a minus line; a payment to a vendor for no bill at all; a refund of a credit voided; a vendor retired while it holds a credit; a bill more than 30 days late.

## Choices the plan left open

Each is said once in `bills.json` under `conventions`, by the key in brackets. `CONVENTIONS.md` says why, and which six were ruled December 26, 2026.

1. **Ids** continue the older tables; the new tables start at 1 (`document_ids`).
2. **Entry numbers** follow the order of recording (`entry_numbers`), all in the journal sequence (`sequence_for_kind`).
3. **Sources and memos** (`sources`), (`memos`).
4. **Lines**: their order (`line_order`), the vendor on each (`vendor_on_lines`), their memos (`line_memos`).
5. **When things are done** (`days_things_are_done`) and the order within a day (`order_within_a_day`).
6. **Request keys** (`request_keys`).
7. **Terms and due dates** (`terms_and_due_dates`): a vendor with no terms is due on the bill's own date; ruled December 26, 2026.
8. **The vendors' numbers** are invented (`vendor_numbers`), and when two are the same (`same_number_twice`).
9. **Accounts** a bill's line may use (`allowed_accounts`).
10. **The start date** (`payables_start`) and what is carried in (`carried_in`).
11. **The payment run** and its order (`payment_run`): by the vendor's name; ruled December 26, 2026.
12. **Check numbers** suggested (`check_numbers`): one more than the check dated latest; ruled December 26, 2026. The methods of the other payments (`methods`).
13. **Credits**: a payment's rest (`leftover_and_credits`), a vendor credit (`vendor_credits`), and the dates of what is applied (`applications`).
14. **Voids** (`voids`) and the corrected copy (`void_and_copy`): it names the payment it copies; ruled December 26, 2026.
15. **Hollis's payment** (`customer_payment`): oldest due first; ruled December 26, 2026.
16. **The bank's line** (`bank_line`).
17. **The close** (`the_close`).
18. **What is owed**, late and in which column (`owed_and_aging`), and on Home (`home`).
19. **What vendors were paid** (`paid_to_vendors`) and money out (`money_out`): a refund of a credit lowers it; ruled December 26, 2026.
20. **The notice** of open bills (`open_bill_notice`).
21. **Nothing else** of the business happens (`the_new_period_only`).
22. **The accountant's questions** (`accountants_questions`).
23. **Reasons** for refusing (`refusal_reasons`), and when several apply (`refusal_reasons_when_several_apply`).
