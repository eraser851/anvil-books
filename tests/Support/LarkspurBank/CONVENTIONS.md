# How the bank fixture reads the plan

**SYNTHETIC.** This page belongs to the bank fixture. It lists every place where sections B to M of the bank import plan (BOOKS_0.9_BANK_IMPORT_PLAN.md) left a figure, a date, a sign, an order or an identity open, and how the fixture reads it. "R" numbers are the plan's rulings of December 23, 2026. "The fixture's own convention" means no ruling was needed. Each is stated once in `bank.json` under `conventions`, by the key named here.

**No figure of section L was changed by any ruling.** Two derivations reached all of them.

## The statement's figures

1. **Outstanding and straddling** (`outstanding_and_straddling`). **R1.** Outstanding is every money line dated by the end date, in an entry up to the stored last entry id, that no bank line dated by the end date is matched to. Straddling is, for each match the bank shows by the end date, its bank lines by then less its money lines by then. Check 1207 stays outstanding in August's statement after September 2. Two things the ruling's sentence leaves out are read into it here, since the equation fails without them:
   - a line settled at the bank start is not outstanding, though it is in no match;
   - a start's item stands for its money line, on both sides of the rule.
2. **Money lines alone that sum to zero** (`outstanding_and_straddling`). **R13a**, which takes them off the outstanding list. R1 alone would keep them on it, since such a match has no bank line. Here they are off when every line is dated by the end date and is in an entry up to the last entry id; otherwise the lines dated by the end date stay on. The totals are the same either way when the pair is wholly inside.
3. **The story has no straddling match.** **R1** gives step 12 a test of its own. Four small cases are worked on copies of August's statement, under `formula_cases` in `expected.json`: two that straddle and two of R13a.
4. **Condition 2 is worked from the bank start** (`reconciliation`). **R3.**
5. **An end date equal to the last is refused.** **R2.** Attempt `end-date-the-same`.

## Imports

6. **Groups, in order** (`groups_of_lines`). **R4.** August's file given again after August is finished is already here, not locked.
7. **Nothing brought in, no row** (`nothing_new`). **R5.**
8. **The account's key and last four** (`account_key`). **R5**: kept when the person confirms the account. Checking has 4410 from the QFX, of which nothing comes in; the card has 2216 from the reversed file, read first; savings has none. How the key is made is **R24**, step 7: `expected.json` holds a plain SHA-256 only to show which account has one, and a test must not compare it.
9. **Six counts** (`import_rows`). **R6.** The sixth, left out by the person, is 0 in the story. The case is a side reading, `card-one-unticked`: the card's file with the refund unticked, 3 new and 1 left out; on a copy the three come in, the file is given again and the refund comes in. It is a side reading so that file 4 keeps section L's count of 4.
10. **The kind of statement** (`refused_samples`). **R7.** The card's statement is refused for checking before and after the card's key is known, and a bank statement is refused for the card. The hash refusal is shown by checking's own QFX given for savings, the other bank account. No sample file was added.
11. **A line inside a finished statement** (`refused_samples`). **R8.** `reused-id.ofx`, two lines of August 24, given after August is finished: both left out, nothing new, no row. The same kind of line typed by hand is refused.
12. **Counting** (`counting`). Section D; which of two alike is new is the fixture's own convention: the first in the file's order is the one already here, and the new one takes the next ordinal.
13. **Look-alikes** (`looks_alike`) **and a reused id** (`id_used_before`). **R9.**
14. **CSV answers** (`csv_answers`), **and reading** (`file_reading`, `ofx_reading`). **R10.** 12.345 is on row 4 of the file, the heading counted. The first and the September files read both ways, so their date order is asked.
15. **Identity's text** (`identity`). The fixture's own convention: the plan names what is in it, not how it is joined. A test compares which lines are new, not the hash.
16. **Signs** (`reversed_signs`). The fixture's own convention: the file's balance is turned with its lines, and the reversed file is new before the card's file and already here after it.
17. **Side readings** (`side_readings`). **R22.** The only thing one leaves behind is a confirmed account (R5).
18. **Typed lines** (`typed_lines`). The fixture's own convention: the interest is first typed as 1.14, so that a group a cent off can be tried, then taken off and typed again.
19. **Long digit runs** (`long_digit_runs`). Section B; which line holds one is the fixture's own convention.
20. **The bank's words** (`bank_descriptions`) and the card's bank days (August 6, 12, 19 and 20). The fixture's own convention.

## Matching and recording

21. **Request keys and attempts** (`request_keys`). **R11.** A form sent twice returns the first result, and a removal needs no key. Every match form carries each line's attempt; an old expense form and an old match form are both refused. T12's text, `bank-line|{id}|{kind}|{attempt}`, is the fixture's own convention.
22. **Settled lines and start items in a match** (`bank_start`). **R12.** Attempts `settled-line-in-a-match` and `start-item-by-its-line`.
23. **The crossed rents** (`crossed_rents`). **R13**: check numbers 1205 and 1206 differ, so the pair is not suggested; it is made by hand, by mistake, and put right. It gives the "matched twice" and "earlier attempt" cases.
24. **The interest** (`interest_is_matched`). The fixture's own convention: recorded with the deposit form, then matched. The entry is the same if it is recorded from the line; the match would then be `recorded`.
25. **What a form from a line starts with** (`recording_defaults`), **and the rule** (`rule`). The fixture's own convention for the method, the memo, the fees' vendor and the rule's memo.

## Deposits, returns and voids

26. **A deposit's lines** (`deposit_lines`). **R14** for the return, **R17** for the accounts of other lines. One line a payment in id order, and no contact, are the fixture's own convention.
27. **The returned payment** (`returned_payment`), **and undeposited funds** (`undeposited_funds`). **R14** and **R16**: the void, then the return, both on the bank's date; Deposit 1 stands and still lists the payment. The void's reason is the fixture's own convention.
28. **Deposit 1 while its return stands, and the return itself, are not voided** (`refusal_reasons_when_several_apply`). **R15.** In this story each attempt breaks a second rule too: Deposit 1 is on a finished statement, and the return is matched. So a service that lacked R15 would still refuse both. Step 10 needs a test where R15 is the only reason: a return whose match was taken off (R18), and a deposit not yet matched.
29. **What is held** (`what_is_held`). **R19** and **R20.** A settled line has one answer before and after a statement.
30. **"A journal entry the statement covers"** (`journal_entry_covered`). **R23**: J-0172, tried before and after.

## Numbers, dates and details

31. **Order of recording** (`entry_numbers`, `days_things_are_done`, `order_within_a_day`). **R21.** The working days (August 2 and 12, September 1 and 10, October 1) and the order on September 1 are the fixture's own convention.
32. **Everything else is the fixture's own convention:** ids (`document_ids`); sources from the plan's section M, with the J- sequence and memo patterns (`sources`, `sequence_for_kind`, `memos`); check numbers, invoice lines and the payroll split (`payment_details`); no close and nothing else in the two months (`the_closes`, `the_new_period_only`); the reasons' names (`refusal_reasons`), which a test maps to the app's own.

## Not in the expected figures

**Suggestions** are left to step 8 (R24). The story holds these cases: check 1205, 32 days old, with its number (one suggestion, R13); two payments on August 10 for one bank line; the payroll run for two bank lines.

## Cases the story does not hold

Each is a test of its step:

- an old item typed at a start; a start taken off; a line on or before the bank start (steps 6 and 7);
- a UTF-16 file; an OFX file with two accounts; "Import anyway"; a ticked look-alike; a file partly inside a finished statement, whose other lines come in; an account not confirmed (step 7);
- bank lines alone that sum to zero; money lines alone that sum to zero, through the service (step 8);
- a deposit with a fee as a minus line; a voided deposit (step 9);
- a journal entry matched inside a statement (R23); R15 as the only reason; taking off the match a return made (R18) (step 10);
- a straddling match (R1); a document and its void both unmatched; an entry "recorded since"; an undone statement (step 12).
