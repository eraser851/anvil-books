# Expenses

Status: built, unreleased. Expenses and their pages are built in the repository. Recording and voiding expenses, vendor refunds, sales tax payments and transfers, their receipts and their pages have been tested on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub (December 22, 2026).

This page is for the owner of a small business who keeps the books and is not an accountant. It says how money paid out is recorded in Anvil Books, what each record puts in the books, what Anvil Books refuses and what to do then, and what it does not do. Paying sales tax over is part of [sales tax](sales-tax.md). This page is not accounting advice: ask your accountant how your own books should be kept. Nothing here is tax advice.

The examples are from the invented business the tests use, Larkspur Piano Service, which records its expenses here from May 1, 2027.

## The idea in one paragraph

An **expense** is money that left one of your bank or card accounts: who was paid, on what date, from which account, and one or more lines that say what it was for. Recording it posts one journal entry at once. Money a vendor gives back is a **refund**. Money moved between two of your own accounts is a **transfer**, and paying the card from the bank is one. Sales tax paid over to the state is a **sales tax payment**. Nothing recorded is ever edited: a mistake is put right by a **void**, and an expense can be voided and copied in one step, so you correct the copy. A **receipt** can be kept with any of them.

There is no draft of an expense, and no bill waiting to be paid: you record money when it is paid.

## Recording an expense

Expenses › **New expense**. Give:

- **The date** it was paid, and the bank or card account it was **paid from**. On a card, the date is the day of the charge, not the day you pay the card.
- **The vendor.** It may be left out, as when you take money out for yourself. A contact who is not marked a vendor is marked one when the expense is recorded.
- **How it was paid and a reference,** both optional: check, debit card, card, bank transfer, cash or other, and a check number, say (up to 100 characters). They are labels only. Anvil Books pays nothing and sends nothing.
- **The amount** that left the account, and a memo if you want one (up to 500 characters).
- **The lines:** an account, an amount and an optional memo for each (up to 255 characters). An expense has 1 to 100 lines.

Larkspur's fuel on May 7, 2027 is as short as an expense gets: $62.40 to Corliss Fuel and Auto on the card, one line on 6030 Van fuel and upkeep.

### Several lines

One payment often covers several things. Give each its own line. **The lines must add up to the amount exactly**; the form shows what is left to place, and **Update totals** (or Enter) works it out again. A line may be a minus, for something given back on the same receipt, but never $0.00.

- On July 6, 2027 Larkspur's payroll service took $1,012.50: wages $900.00 on 6200, payroll taxes $68.85 on 6210, and its fee of $43.65 on 6220. Anvil Books does no payroll; it records the figures the service gives you.
- On July 12 Keyline Parts Supply charged $125.00: hammer shanks $140.00, less $15.00 for a returned core. Both lines are on 5010.

### A line that is not an expense

A line may be on an account that is not an expense. The form says so under the line, for example "1500 Tools and equipment is an asset: this line is not an expense." It is allowed because it is often right; the note is there so you see it. Such a line does not lower your profit on the day you pay.

- **An asset** is something you bought and still have. On May 10 one card charge of $418.60 at Keyline was a tool of $349.00, on 1500, and parts of $69.60, on 5010. Whether a purchase is an asset or an expense is a question for your accountant.
- **A liability** is something you owed. Larkspur's loan payment of $350.00 on June 2 was $18.23 of interest on 8510, which is an expense, and $331.77 on 2700, which lowers the loan. The bank's statement gives you the split; Anvil Books does not work it out.
- **Equity** is the owner's own share. On May 28 the owner took out $2,000.00: one line on 3020 Owner's draws, with no vendor. Money you put in is not recorded here; it stays a journal entry.

Some accounts can't be on a line, because something else keeps them right: your bank and card accounts (use a transfer), accounts receivable (invoicing moves it), sales tax payable (use the sales tax payment), and the accounts the books keep for themselves, such as retained earnings.

### One question, then it is recorded

Before anything is recorded, one page asks "Record this expense?" and shows the entry it will post, line by line. You can go back to the form as you typed it, or choose receipts to keep with the expense and record it. It then takes the next number and posts. The same form sent twice records one expense.

**What it posts.** The account it was paid from goes down by the amount (what a card is owed goes up), and each line's account moves by its own amount, in your order. The vendor is named on every line. Expense 4, Keyline's $418.60 above, is entry J-0144.

Expenses, refunds and sales tax payments share one run of numbers, so Larkspur has Expense 6, Refund 7 and Expense 8. Transfers have their own: Transfer 1, Transfer 2.

**A recorded document never changes.** There is no edit and no delete, for the same reason a posted entry has none: a figure you gave to your accountant or read in a report stays the figure. If something is wrong, void it.

## A bill you pay later

There are two ways to keep what you owe. One is Bills, which lists each bill with its due date and what is owed on it. The other is to go on without it, as described after it here.

### With Bills

Set the start date in Settings, Bills. From that date on, payables move only through bills: an expense can't pay what is on 2100 Accounts payable. Enter there what was already owed on that date, each bill as "carried in". Then, under Expenses, Bills:

- **Record a bill** when it comes. The cost counts from the bill's date, not from the day you pay it.
- **Record a bill payment** when you pay one vendor, from the bill's page. It can pay several bills, part of one, or more than is owed; the rest is kept as a credit with the vendor only when you tick it. **Record bill payments** records payments to several vendors at once, one for each: tick the bills, each is paid in full, and the next page asks for the check numbers. Anvil Books pays nobody and sends nothing: you record what you pay yourself.
- **Record a vendor credit** when a vendor takes something off: parts returned, a price lowered. For a bill, it lowers what is owed on it at once, and what is over is left as credit. A credit is used on another bill with **Use the credit**, or paid back to you with **Record a refund of it**.
- **Put right a mistake.** An amount put on the wrong bill is taken off with "Take ... off": the bill is owed it again, it is left as credit, and nothing posts. A wrong payment, credit or refund is voided, as [below](#void); what a payment or a credit had paid is owed again from the day of the void.

**What you owe**, the tab beside Bills, adds up every open bill for today or any date, by vendor and by how late it is, with what each vendor holds of yours as a minus, and says whether the total equals 2100 Accounts payable. A vendor's page and Home show the same for one vendor and for today.

When the payment is on your bank's statement first, record it from there: **Record as**, **Bill payment** on the bank's line. If you record an expense for a vendor with an open bill, a notice asks whether it pays that bill, so that the cost is not counted twice. It stops nothing.

These pages are new, and have had no release yet.

### Without Bills

Leave the start date empty, and nothing here changes: Anvil Books does not list what you must pay or when. What you owe can still be in the books, on 2100 Accounts payable, which is kept by vendor. There are three cases.

**The bill was already in your opening balances.** When you pay it, put a line of the expense on 2100 and choose the vendor. The expense was counted in the year the bill was for, so paying it is not an expense again. On May 3, 2027 Larkspur wrote check 1201 to Cedar Lane Properties for $1,087.75: May's rent of $850.00 on 6010, and December's utilities bill of $237.75 on 2100. After it Cedar Lane was owed nothing.

**A bill arrives and you want it in the month it arrived.** Record a [journal entry](accounting.md#journal) dated that month: the expense account in Debit, 2100 in Credit, with the vendor as the contact on the payables line. When you pay, record an expense with its line on 2100 and the same vendor, as above. The first puts the cost in the right month; the second clears what you owe.

**You only want to count it when you pay it.** Record nothing when the bill comes. Record the expense when you pay, on the expense account. This is simpler, but until you pay, the books don't show that you owe it.

Do one or the other for a bill, never both. A bill recorded by journal entry and then paid with a line on the expense account is counted twice. The Vendors page shows what each vendor is owed on payables; after paying, it should read zero.

## Correcting a mistake

### Void

Open the document and choose **Void**. Give the date of the void and the reason (up to 500 characters). One question says what it will do, and then it posts an entry that turns every line around. The document keeps its number and its receipts, stays in the books marked void, and counts for nothing in the lists and totals.

- **The date** is on or after the document's own date, and after the date the books are closed through. A document in a closed month can be voided: the closed month keeps its figures, and the void lowers the month it is dated.
- **A void is final.** It can't be undone. If you void the wrong one, record it again.
- **An expense with a linked refund can't be voided** while the refund stands. Void the refund first.
- **What the bank has can't be voided** while it is matched to the bank's line: take the match off first. On a reconciled statement, or from before the account's bank start, it stays; a journal entry puts right what was wrong about it. See [why](accounting.md#why-a-void-is-refused-once-the-bank-has-it).

A document's journal entry can't be reversed on its own from the journal: the void does it, so the two never disagree.

### Void and copy

For an expense that is nearly right, **Void and copy** voids it and opens the expense form filled from it. Change what was wrong and record it: the copy is a new expense with a new number, and each names the other. The voided expense's receipts are offered, ticked, to be kept with the copy too. If you leave the form without recording, the void stands and there is no copy.

The copy keeps the date of the voided expense when that date is in open books. When it is in closed books, the copy is dated today.

- **In an open month:** Larkspur put $75.10 of van upkeep on 6050 Office supplies on June 3 (Expense 13). On June 4 it was voided and copied; Expense 14, dated June 3, is on 6030.
- **In a closed month:** $48.00 of fuel on May 26 (Expense 8) was the owner's own. May was closed by the time this was noticed, so the void and the copy are both dated July 2; Expense 18 is on 3020 Owner's draws. May's figures did not change.

Refunds, transfers and sales tax payments have Void only. Record the right one from an empty form.

## Vendor refunds

Money a vendor gives back is recorded with **Record a refund**, on the Expenses page, on a vendor's page, or on the expense itself: the date, the vendor (always needed), the bank or card account it went **into**, the amount and the lines. Put the lines on the accounts the purchase was on, so the refund lowers them. A refund is not income.

A refund can be **linked** to the expense it gives back, or not. A linked refund:

- is from the same vendor, and names an expense that is not void;
- is dated on or after the expense;
- is at most what is left of the expense after its other refunds.

On May 24 Keyline took back the parts it had charged on May 10: Refund 7, $69.60 into the card account, linked to Expense 4. A further refund of Expense 4 could be up to $349.00. With no link, such as for a year-end rebate, there is no limit, because there is nothing to compare it with.

A credit on the same receipt as a purchase is not a refund: make it a minus line of the expense.

## Transfers and paying the card

Expenses › Transfers › **Transfer** moves money between two of your own bank or card accounts. It has a date, From, To, an amount, and an optional reference and memo. It has no vendor and no lines, changes no profit, and is not in the expenses list or its totals. On June 15 Larkspur moved $1,500.00 from savings to checking.

**Paying the card is a transfer, not an expense.** Each charge was recorded as an expense on the day it was made. Recording the payment as an expense too would count the same money twice.

**Pay this card** is a transfer with the card filled in as To. Choose a date for the balance, usually your statement's closing date, and **Update totals** fills the amount with what the card was owed on that day. You can type another amount. On July 26 Larkspur paid $175.35, the balance of June 30; on July 31 the card was owed $125.00, July's charge from Keyline.

Every card account has a page (from its page in the chart of accounts, or from Home) with what it is owed today, what it was owed at the last month end, when it was last paid, and its lines.

## Paying the sales tax over

Sales tax you collected was never yours, so handing it over is not an expense. Use Sales › Sales tax › **Record a payment**: the tax collected lowers 2200 Sales tax payable, and anything else in the payment, such as tax you did not collect or a penalty, goes on lines of its own as your cost. Larkspur's payment of July 15 was $6.69: $5.04 collected from April to June, and $1.65 it had not collected. It is Tax payment 21, in the expenses list with the others. See [sales tax](sales-tax.md#what-posts).

## Receipts

A document can have up to **10 receipts**: expenses, refunds, sales tax payments and transfers. Choose them on the last step of a new expense, or add them later on the document's page. A void document can still take one.

- **Kinds:** PDF, JPEG, PNG and WebP. Anvil Books looks at what the file holds, not only at its name, and refuses a file whose name says another kind.
- **Size:** up to 10 MB for one file. The files chosen on the last step of a new expense share 10 MB; add the rest on its page. A file within a few kilobytes of 10 MB can be stopped by the limit on every upload.
- **Pictures are drawn again before they are kept,** so the place a phone photo was taken and the camera's details are not stored. What the picture shows is unchanged. This needs PHP's gd extension; without it, only PDFs can be added.
- **A PDF is kept exactly as it came,** with whatever details it holds.
- **The same file added twice** to one document is kept once.
- **If one file chosen with a new expense is refused, nothing is recorded.** Choose the files again and send the form again.

**Removing a receipt takes it off the document; it does not delete the file.** The document says what was taken off, when, by whom and why, if you gave a reason. The file can no longer be opened from Anvil Books, but it stays in the data folder and in every backup. Don't add a file you would need erased.

**Receipts are not encrypted by Anvil Books.** They are in the `receipts` folder of the data folder, protected by whatever protects that folder; [the security model](security-model.md) says more. They are part of every backup, and a backup is encrypted. Each file's fingerprint is checked every time it is opened. If a file is missing or has changed, the page says so and never replaces it: [backup and restore](backup-restore.md#checking-the-documents-after-a-restore) says how to check them all.

A receipt is kept to be looked at. Anvil Books does not read it, so the figures are the ones you type.

## Vendors

A vendor is a contact marked as one. A contact can be both a customer and a vendor.

**The default account** is on the contact's form. When you choose that vendor on a new expense, the first line starts on that account, if the line has none yet; you can always change it. Larkspur's Cedar Lane Properties has 6010 Workshop rent, and Keyline Parts Supply 5010 Parts used.

Expenses › **Vendors** lists each vendor with its default account, what it was paid this calendar year and last, and what it is owed on payables. A vendor's name opens its page: its documents for the dates you choose, void ones marked, and their totals by account.

A vendor you no longer use can be retired. It takes no new expense, but it can still give a refund, and its history stays.

## The list and its total

**Expenses** lists expenses, refunds and sales tax payments, newest first, 50 to a page, for this month unless you choose other dates. You can also choose a vendor, an account, the bank or card account, a kind, or only those with **No receipt**. A refund counts as a minus. Void documents are hidden unless you tick **Show voids**, and never count.

The total is of every page, by the account the money left or went into as well. With an account chosen, a split document is still listed whole, so the list also says what its lines on that account come to.

### Why the list and the income statement can differ

Three things are in one and not in the other:

- **Lines that are not expenses.** Paying off a loan, an old bill or the owner's draw is money out, so it is in the list; it is not on the income statement.
- **Journal entries.** One that records an expense is on the income statement and not in the list.
- **A document voided later.** The list leaves it out of its own month. The income statement keeps it in that month and lowers the month the void is dated.

May 2027 at Larkspur shows the last. The list's total is $4,366.10, without the $48.00 of fuel that was voided on July 2. The income statement for May still has the $48.00, in the $110.40 on 6030; July's shows 6030 at $48.00 below zero. The list says this under its total, and names the document. For the profit of a month, use the income statement.

Home shows the list's total for this month and last month as money out. A card with something owed on it is under Home's To do, with Pay this card.

## Year totals

Expenses › **Year totals** gives what you paid each vendor in a calendar year, split into what was paid by bank and by card. For 2027, to July 31:

| Vendor | By bank | By card | Total |
|---|---|---|---|
| Ashgrove Accounting | 450.00 | 0.00 | 450.00 |
| Brindlewick Revenue Office | 6.69 | 0.00 | 6.69 |
| Cedar Lane Properties | 2,787.75 | 0.00 | 2,787.75 |
| Corliss Fuel and Auto | 75.10 | 62.40 | 137.50 |
| Fernhill Payroll Services | 1,012.50 | 0.00 | 1,012.50 |
| Keyline Parts Supply | 284.95 | 529.35 | 814.30 |
| Northgate Savings Bank | 362.00 | 0.00 | 362.00 |
| Pellbrook Hosting | 0.00 | 240.00 | 240.00 |
| No vendor | 2,000.00 | 48.00 | 2,048.00 |
| Total | 6,978.99 | 879.75 | 7,858.74 |

**Counted:** expenses and sales tax payments, by the date they were paid, whatever their lines are on. So a bill from last year paid this year is in this year: Cedar Lane's $2,787.75 has December's $237.75 in it. A refund lowers its vendor's total in the year of the refund.

**Not counted:** void documents, transfers, and anything recorded by journal entry. Larkspur paid January's rent by journal entry, before it recorded expenses here, so that rent is not in Cedar Lane's total. The page says: "Payments made by journal entry are not counted, because the documents are the record."

**A total can still change.** Voiding a document lowers the year of the document, even when the void is dated in a later year. If you gave a total to someone, look at it again after such a void.

The page also says: "These are totals of what you recorded as paid. Some businesses use them to decide which vendors get a year-end information return; which ones do is a question for your accountant. Nothing here is tax advice." Anvil Books does not decide that, holds no tax numbers and makes no form.

## The CSV files

Three pages have **Download CSV**. Each file opens in a spreadsheet, and text that a spreadsheet could take for a formula is written so that it stays text.

- **Expenses,** as filtered on the page, oldest first, one row for each line of each document: `Date, Id, Kind, Reference, Vendor, Paid from, Account code, Account name, Line amount, Line memo, Receipt count, Void date`. A refund's lines are a minus. With voids shown, their rows keep their amounts, so leave out the rows with a void date to get the list's total.
- **Vendors:** `Vendor, Default account, Paid in 2027, Paid in 2026, Payables owed`, with the years of the day you download it.
- **Year totals:** `Year, Vendor, By bank, By card, Total`, with a last row of totals.

Transfers and a single vendor's page have no CSV file.

## Dates and closed books

A document can't be dated on or before the date the books are closed through, or before the books' start. To correct a closed month, void the document with a date in open books. The books can also be reopened, with a reason ([close the books](accounting.md#close-the-books)), but a change made there alters figures you may already have used.

## What Anvil Books refuses, and what to do

Every reason is said at once, next to its field, and what you typed is kept (a browser can't keep chosen files). Nothing is recorded. The amounts and names here are examples; the dates are as Larkspur's books stand on July 31, 2027, closed through June 30.

| What | What it says | What to do |
|---|---|---|
| Lines that don't add up | "The lines add up to $449.99, $0.01 less than the payment of $450.00. Change a line, or the amount, so they agree." | |
| A line of nothing | "Line 2 is $0.00. A line may be a minus, but never $0.00: remove line 2, or give it an amount." | |
| A line on a bank or card account | "1020 Savings is one of your own money accounts. Use Transfer to move money between your own accounts." | See [transfers](#transfers-and-paying-the-card). |
| A line on receivables | "1200 Accounts receivable holds what customers owe, which moves only through invoicing." | To pay a customer back, refund their credit under Sales. |
| A line on sales tax payable | "2200 Sales tax payable moves only by invoices and by a sales tax payment, so the sales tax summary stays whole. Pay the $450.00 with Record a payment under Sales, Sales tax." | |
| A line on a retired account | "6110 Trade show fees was retired on February 1, 2026 and takes no new lines. Choose another account." | Or restore the account. |
| A payables line with no vendor | "Line 1 is on 2100 Accounts payable, which is kept by vendor. Choose the vendor whose bill this pays." | |
| A date in closed books | "The books are closed through June 30, 2027, so an expense can't be dated June 30, 2027. Date it on a day after June 30, 2027, or reopen June first." | See [closed books](#dates-and-closed-books). |
| An expense to a retired vendor | "Fernhill Payroll Services is retired, so it takes no new expense. Restore it first, or choose another vendor." | |
| A refund with no vendor | "Choose the vendor the refund came from." | |
| A linked refund that is too large | "Expense 4 is $418.60, and $69.60 of it is refunded already. A refund of it can be at most $349.00; $400.00 is $51.00 more." | Link only the part that belongs to it. |
| A linked refund dated too early | "Expense 20 is dated July 12, 2027, so a refund of it can't be dated July 5, 2027. Date it on or after that." | |
| More sales tax than was collected | "Sales tax payable holds $0.00 on July 31, 2027; $1.00 of this payment is more. Put it on a line below if it is tax you did not collect." | |
| A transfer to the same account | "From and To are both 1010 Checking. A transfer moves money between two different accounts: choose another in To." | |
| A void with no reason | "Give the reason for the void." | |
| A void before the document | "Expense 20 is dated July 12, 2027. Date the void on or after it." | |
| A void of a refunded expense | "Refund 7 (May 24, 2027, $69.60) refunds Expense 4. Void the refund first, then void the expense." | |
| A void of what is matched to the bank's line | "This is matched to the bank's line of August 20, 2027. Take the match off first." | The first words lead to the match. |
| A void of what is on a reconciled statement | "This is on the statement reconciled through August 31, 2027. It cannot be voided." | See [why](accounting.md#why-a-void-is-refused-once-the-bank-has-it). |
| A void of what was at the bank before the bank start | "This was already at the bank when the bank start of July 31, 2027 was given. It cannot be voided while that start stands." | |
| A receipt that is another kind of file | "receipt.pdf is named as a PDF, but its contents are plain text. A receipt is a PDF, JPEG, PNG or WebP file." | |
| A receipt that is too large | "scan.pdf is 12.0 MB. A receipt is at most 10 MB." | Scan it again at a lower quality. |
| One receipt too many | "Expense 20 has 10 receipts, the most a document keeps. Remove one first." | |

## Who may do what

Two permissions cover expenses. **Reading the books** opens the lists, every document, its receipts, the totals and the CSV files. **Recording expenses** is needed for every form and every change: new expenses, refunds, transfers and sales tax payments, voids, and adding or removing a receipt. A vendor's name and default account are changed with the permission for contacts. All three belong to the owner; Anvil Books has no separate role for a bookkeeper. Anyone else who signs in is refused.

## What expenses does not do

- **Bills are not finished:** they can be recorded, listed with their due dates and voided, and not paid or credited; no reminders, no aging of payables. See [a bill you pay later](#a-bill-you-pay-later).
- **No purchase orders.**
- **No bank or card import, rules or matching to a statement.** You enter each payment.
- **No payments.** Anvil Books records a payment you made; it moves no money and prints no checks.
- **No recurring expenses.** Rent is entered each month.
- **No mileage.**
- **No reading of receipts,** and none by email. No draft of an expense.
- **No billing an expense on to a customer.** Put it on an invoice yourself.
- **No payroll and no loan schedule.** You split a payment into lines from the figures you are given.
- **No tax forms,** and no decision about which vendors need one.
- **No sales tax worked out on what you buy.** The line is what you paid, tax included, unless you split it.
- **One currency.**

## For whoever runs the install

- Expenses, refunds, sales tax payments, transfers, their lines, receipts and voids are kept in tables that are never updated or deleted (see [databases](databases.md#expenses-tables)).
- `php artisan anvil:documents:check` checks every receipt's stored file, and `php artisan anvil:ledger:check` the ledger. Both only read. Run them after a restore or an import.

## See also

[Sales tax](sales-tax.md), [accounting](accounting.md#expenses) (each Expenses page), [invoicing](invoicing.md), [backup and restore](backup-restore.md), [security model](security-model.md), [databases](databases.md#expenses-tables).
