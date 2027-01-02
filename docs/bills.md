# Bills

Status: built, unreleased. Bills and their pages are built in the repository. The services that record, pay, credit and void bills have been tested on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub (December 27, 2026). The pages, and what the services gained with them, ran there on December 28, 2026, with no failure of their own.

This page is for the owner of a small business who keeps the books and is not an accountant. It says how to keep the bills your vendors send you: record them, pay them, put a mistake right, and see what you owe. It says what each step puts in the books, what Anvil Books refuses and what to do then, and what bills do not do. Money you pay on the spot is an expense: see [expenses](expenses.md). This page is not accounting advice: ask your accountant how your own books should be kept.

The examples are from the invented business the tests use, Larkspur Piano Service, which keeps its bills here from October 2, 2027.

## The idea in one paragraph

A **bill** is what a vendor asks you to pay, with the day it is due. Recording it posts one journal entry at once: the cost counts from the bill's date, and what you owe the vendor goes up. When you pay, you record a **bill payment**, which says which bills it pays; what you owe goes down, and the cost is not counted again. When a vendor takes something off, you record a **vendor credit**. What a payment or a credit has left over is **credit** the vendor holds for you, to use on another bill or to have paid back. Nothing recorded is ever edited: a mistake is put right by a **void**.

**Anvil Books sends nothing and pays nobody.** You pay in your own way, by check, card or bank transfer, and record here what you paid.

## Starting

### The start date

Bills begin on a day you choose, in Settings › Bills. The day your books start is offered. Until it is set, no bill can be recorded, and everything else works as it did before.

The start date:

- can't be before the books start, or in closed books;
- must be after every entry already on accounts payable, except the opening balances. If there is one, the page says its date;
- can be changed or emptied until the first bill, credit or payment is entered. From then on it is fixed.

**From the start date, accounts payable moves only through bills,** bill payments, vendor credits and their refunds. A journal entry, an expense, a vendor refund or a sales tax payment dated on or after it can't post there, and the forms no longer offer the account. Two things still can: the opening entry, and the reversal of an entry from before. A [bank rule](accounting.md#bank-rules) you made earlier that puts an expense on accounts payable stays, but recording from it is refused; change the rule.

### What you owed already

Bills still unpaid on the start date are entered in Settings › Bills › **Carried-in bills**, so they can be listed and paid like the others. Give the vendor, its number, the bill's date (before the start date), the due date, and **what is still owed**, not what the bill was for. Then **Add the bill**. A credit a vendor already held for you is entered in the same form with **Add a credit instead**.

A carried-in bill **posts nothing**. Your books hold the amount already, from the opening balances or an earlier journal entry. So it may be dated in closed books, and it has no lines.

**The check** under the form compares, vendor by vendor, what you carried in with what accounts payable held the day before the start date. A difference above zero means payables hold more, so a bill is still to be entered; below zero, less. It warns and stops nothing, but put it right before you go on: until then the total on What you owe will not equal your books.

On October 2 Larkspur owed Ashgrove Accounting $150.00 for September's bookkeeping, entered by journal entry on October 1. Bill 1, carried in, is for that $150.00, and the check then says every vendor matches.

A carried-in bill or credit is never changed and can't be voided. If you entered one by mistake, cancel it with its opposite: a carried-in credit of the same amount for a bill, used on that bill; or a carried-in bill for a credit.

### A vendor's terms

A vendor's contact form asks for its **payment terms, in days**, once bills have a start date: 0 to 365. They give a new bill its due date, which you can type over. 0 means due on receipt. Left empty, a bill is due on its own date. Keyline Parts Supply has 30. These are apart from the terms you give a customer.

## Recording a bill

Expenses › Bills › **New bill**. Give:

- **The vendor.** Choosing it starts the first line on its default account and fills the due date from its terms. A contact not marked a vendor is marked one when the bill is recorded.
- **The vendor's number,** as printed on the bill, if it has one (up to 100 characters).
- **The amount, the bill date and the due date.** The cost counts on the bill date.
- **A memo,** if you want one (up to 500 characters).
- **The lines:** what the bill is for, 1 to 100 of them, each an account, an amount and an optional memo. They must add up to the amount exactly. A line may be a minus, never $0.00. A line may be on an asset, such as a tool you will keep; it may not be on accounts payable, on a bank or card account, or on the accounts an [expense's line](expenses.md#a-line-that-is-not-an-expense) can't name.

One question then shows the entry it will post, and takes receipts: the bill itself, scanned, if you like. Receipts can also be added later on the bill's page, up to 10, under [the same rules as an expense's](expenses.md#receipts). The same form sent twice records one bill.

Larkspur's Bill 3, of October 6, is Keyline's number K-30418 for $312.40: $187.40 of strings and tuning pins on 5010 Parts used, and a tool of $125.00 on 1500. By Keyline's terms it is due November 5. "Bill 3" is Anvil Books' own number; K-30418 is Keyline's.

**The same number twice** is most often the same bill twice. If the vendor has another bill with that number, the form stops and names it. Capitals make no difference, a carried-in bill counts and a void one does not. If it really is another bill, tick "This is another bill with the number K-30418" and record it.

## Paying

### One vendor

**Record a payment,** on the bill's page or the vendor's page, opens Record a bill payment. Give the date, the amount, the bank or card account it was **paid from**, and how you paid. A check number or other reference and a memo are optional.

The vendor's open bills are listed, the oldest due first, and the amount is filled into them in that order. When you come from a bill's page, that bill is filled first. Change any amount: one payment can pay several bills, or part of one.

- **Part of a bill.** On October 25 Larkspur paid $100.00 of Bill 5, Corliss Fuel and Auto's $268.00 for a van repair. The bill then says Part paid, with $168.00 owed.
- **More than the bills.** The rest is kept only if you tick "Keep the rest, $38.15, as a credit with Keyline Parts Supply". On November 3 Larkspur's check 1210 to Keyline was for $400.00: $265.60 for Bill 3, $96.25 for Bill 4, and $38.15 kept.
- **Before there is a bill.** With no open bill, the whole payment is kept as credit in the same way: money paid in advance.

One question shows what will be recorded before anything is.

**Check numbers.** When the method is Check, the next number is suggested: one more than the number of the check dated latest from that account. Expenses, sales tax payments, bill payments and refunds to customers paid by check all count, void ones too. Type over it if your check says another. A number already used on the account is pointed out, not refused.

### Several vendors at once

**Record bill payments,** on Bills and on What you owe, records payments made on one day, from one account, by one method. Tick the bills you paid. **A ticked bill is paid in full**; for part of a bill, or to keep a rest as credit, record one payment instead.

The next page shows one payment for each vendor, by name, each with its check number, which you can change, and what the account holds before and after. When you say yes, each payment is recorded on its own. If one is refused, because its bill was paid in another window for example, the others stand. The result page names each payment, and each vendor whose payment was not recorded and why. If you had written that check, keep it back. The reasons are shown there right after the run only; the payments themselves stay in your books.

On October 8 Larkspur ticked Bill 1 and Bill 2: check 1208 to Ashgrove Accounting for $150.00, and check 1209 to Cedar Lane Properties for $850.00.

## Vendor credits

A **vendor credit** is a bill turned around: a vendor takes something off because you sent parts back, a price was lowered, or you earned a rebate. **Record a vendor credit** asks for the vendor, its number, the date, the amount and the lines. Put the lines on the accounts the purchase was on, so the credit lowers them. It can have receipts, as a bill can.

- **For a bill.** It lowers what is owed on that bill at once. If less than the credit is owed, the rest is kept as credit. The credits for one bill can't come to more than the bill. A bill already paid can still have one. On October 14 Keyline took $46.80 off Bill 3 for strings sent back: Vendor credit 1.
- **For no bill.** All of it is kept as credit. On November 15 Keyline gave a rebate of $30.00: Vendor credit 2.

### Using a credit

What a vendor holds for you, from a credit or from a payment with something left, pays another bill with **Use the credit**. Give an amount for each bill; the oldest credit is used first. The date is on or after the bill's and the credit's. It is recorded at once, with no question, because **nothing posts**: your books already show the lower total, and only which bill it pays is new. On November 8 the $38.15 left of check 1210 went to Bill 7, of $88.15, which left $50.00 owed on it.

### Taking an amount off a bill

If a payment or a credit was put on the wrong bill, choose **Take $38.15 off Bill 7**, on the page of the payment or the credit, or **Take off** on the bill's page. Give the date and the reason. The bill is owed the amount again from that date, and it is kept as credit, ready to be used on the right one. Nothing posts, and the payment or the credit itself stands.

### When the vendor pays a credit back

**Record a refund of it** records money a vendor sent back out of the credit it holds: the date, the amount, the account it came into and how it was paid. It can be at most what the vendor holds, and the oldest credit is used first. On November 18 Keyline sent the $30.00 rebate to checking.

This is not the same as a [vendor refund](expenses.md#vendor-refunds), which gives back money you paid with an expense.

## Putting a mistake right

### Void

Open the bill, the payment, the credit or the refund and choose **Void**. Give a date and a reason (up to 500 characters). One question says what it will do. The void posts an entry that turns every line around; the document stays listed, marked void, with its number and who voided it. A void is final.

The date is on or after the document's own, and after the date the books are closed through. A document in a closed month can be voided: that month keeps its figures, and the void counts in the month it is dated. Larkspur recorded Pellbrook Hosting's $120.00 for October as Bill 6, though the card had been charged already. October was closed by the time this was noticed, so the void is dated November 5.

What a void does beyond its entry:

- **A payment or a credit:** what it had put on bills comes off them, and they are **owed again from the void's date**. Any credit left of it is gone.
- **A refund of a credit:** the vendor holds the credit again.

### Void and copy

For a bill, a payment or a credit that is nearly right, **Void and copy** voids it and opens the form filled from it. Change what was wrong and record it: the copy is a new document, and each names the other. If you leave the form, the void stands and there is no copy. A refund of a credit has Void only.

The question says which date the copy will have:

- A **bill's** copy keeps the bill's date.
- The copy of a **payment or a credit** that was on a bill is dated the day of the void when that is later, because until then the void one still counts on the bill. Otherwise it keeps its own date.
- Where that date is in closed books, the copy is dated today.

You can change the date on the form. On November 12 Larkspur recorded $168.00 to Corliss from savings, though it was paid from checking. It was voided and copied the same day, and the copy says 1010 Checking.

### When a void is refused

- **A bill with something on it.** Take each payment or credit off, or void it, then void the bill. The page names them.
- **A date too early.** A payment or a credit can't be voided on a day before the last time something of it was put on a bill or taken off one. A bill can't be voided before the last day something was on it.
- **A credit the vendor paid back.** Void the refund first, and date this void on or after that one.
- **What the bank has.** A payment or a refund matched to the bank's line can't be voided until the match is taken off. On a reconciled statement, or from before the account's bank start, it stays: see [why](accounting.md#why-a-void-is-refused-once-the-bank-has-it). If the bank sent the payment back, record that instead, [below](#a-payment-that-came-back).
- **A carried-in bill or credit.** It has no entry to turn around.

## At the bank

**A payment you recorded first** is suggested beside the bank's line, and you confirm it, as with any [match](accounting.md#matching).

**A payment you see at the bank first** is recorded from the line: **Record as** › **Bill payment**, on a line of money out. The amount and the account are the bank's. The vendor is filled in when the bank's words name exactly one vendor and it has an open bill. No check number is suggested here, since the bank's line has the real one. On November 22 the bank showed $50.00 to Keyline; recording it paid the rest of Bill 7 and matched the line in one step. Money in can be recorded as **Vendor credit refunded** in the same way.

**The notice of an open bill.** Paying a bill with an expense would count its cost twice. So when you record an expense for a vendor with an open bill, or the bank's line names one, a notice says what is open and leads to the bill payment. It stops nothing: if the expense is for something else, go on.

No bank rule can record a bill payment.

### A payment that came back

If the bank put a payment back, it shows a line of money in. From that line choose **The bank returned this payment**. It lists your bill payments of exactly that amount from that account. The one you choose is voided on the line's date, its bills are owed again from that day, and the line is matched. A fee the bank took is a line of its own: record it as an expense.

A check you stopped before it reached the bank has no line there. Void the payment.

## Seeing what you owe

- **Bills** lists every bill, newest first, 50 to a page: its due date, its total, what is owed on it and one status. The status is the first that applies of void, paid, overdue, part paid and open. A bill is **overdue** from the day after its due date. Choose a status, a vendor or dates. Void bills are hidden unless you ask for them.
- **What you owe** shows, for today or any date, what each vendor is owed by how far past due it is: not due, 1 to 30 days, 31 to 60, 61 to 90, and over 90. What a vendor holds for you is a column of its own, in brackets. Each open bill is listed below. On November 10, 2027 Larkspur owed $218.00: $168.00 to Corliss, 7 days past due, and $50.00 to Keyline, not due.
- **A vendor's page** says what it is owed, less the credit it holds, and lists its bills, payments and credits, and its expenses. Its totals by account are what you bought in the dates shown, paid or not.
- **Home** has a line for overdue bills and one for bills due in the next 7 days, today included.
- **The expenses list** shows money out, so a bill is not in it until it is paid. A payment is marked "Payment of bills"; it names no account of its own, so it is left out when you choose one. A credit refunded is a minus.
- **Year totals** count bill payments in the year they were paid, whatever year the bill is from, less credits refunded.
- **Closing a year** says how many bills are open at its end. That stops nothing.

A vendor you still owe, or that holds credit for you, can't be retired. A retired vendor takes no new bill; one it already has can still be paid, credited and voided.

### When the total is not what payables hold

What you owe adds up your bills and compares the total with accounts payable in the ledger. They should be equal. When they are not, the page says why:

- **The date is before the start date.** Only the ledger knows what you owed then. This is expected.
- **The carried-in bills don't match.** Something is missing or too much among them, or an entry from before the start date was reversed since. The page names the vendors and leads to the check. Carry in what is missing, or cancel what is too much with its opposite.
- **Neither.** The records and the ledger have come apart, which should not happen. Choose **Check stored documents and files** in Settings › About, which names where (on a server, `php artisan anvil:documents:check` does the same).

### The CSV files

- **Bills** › Download CSV: the list as filtered, a row for each line of each bill: `Bill, Vendor, Vendor's number, Bill date, Due date, Account code, Account name, Line amount, Line memo, Bill total, Owed, Status, Void date`. The bill's total and what is owed are not to be added up from every row.
- **Bills** › Download payments: a row for each bill a payment settles, and one for what is left as credit: `Date, Payment, Vendor, Paid from, Method, Reference, Payment amount, Settles, Vendor's number, Amount settled, Memo, Void date`. It follows the dates and Show void bills, not the status or the vendor.
- **What you owe** › Download CSV: the table by vendor on the date shown, with the totals and what accounts payable holds.

## What posts, and when

| What you record | Accounts payable, under the vendor | The other side | Dated |
|---|---|---|---|
| A bill | up by its total | each line's account up by its amount | the bill's date |
| A bill payment | down | the bank account down, or what the card is owed up | the day it was paid |
| A vendor credit | down by its total | each line's account down by its amount | the credit's date |
| A refund of a credit | up | the bank account up, or what the card is owed down | the day it came in |
| A void of any of these | turned around | turned around | the void's date |

Nothing posts when you set the start date or terms, carry something in, use a credit, take an amount off a bill, or add a receipt. The entries are numbered with the journal's, and are corrected only from their document. See [accounting](accounting.md).

## What Anvil Books refuses, and what to do

Every reason is said at once, next to its field, and what you typed is kept. Nothing is recorded. The amounts and names here are examples.

| What | What it says | What to do |
|---|---|---|
| A bill before there is a start date | "Bills have no start date yet, so nothing can be recorded or carried in. It is set in Settings, Bills." | Choose [the start date](#the-start-date). |
| A bill dated before the start date | "Bills start on October 2, 2027. Date the bill on or after it, or enter what was owed before as a carried-in bill." | See [what you owed already](#what-you-owed-already). |
| A due date before the bill's | "The due date, October 1, 2027, is before the bill's date, October 6, 2027." | Check both dates on the bill. |
| A number used before | "Bill 3 from Keyline Parts Supply already has the number K-30418. Check the number, or tick that this is another bill." | If it is the same bill, leave the form: it is recorded already. |
| A bill from a retired vendor | "Fernhill Payroll Services is retired, so it takes no new bill. Restore it first, or choose another vendor." | Restore it on its contact page. |
| A line on accounts payable | "2100 Accounts payable holds what you owe vendors, and the bill's total goes there by itself. A bill's line says what the bill is for." | Choose the cost's own account. |
| A line on a bank or card account | "1010 Checking is one of your own money accounts. A bill's line says what the bill is for; the account is chosen when you record its payment." | Choose the cost's own account. |
| More on a bill than it is owed | "Bill 5 is owed $168.00 on October 31, 2027. $200.00 is $32.00 more." | Put less on it, and keep the rest as credit if you did pay more. |
| A rest that was not ticked | "The payment is $38.15 more than it applies. Tick to keep it as credit, or change the amounts." | Tick it only if you did pay that much. |
| A run with nothing ticked | "Tick at least one bill to pay." | |
| A refund of more than is held | "Keyline Parts Supply's credit on November 18, 2027 is $30.00. The refund of $40.00 is $10.00 more." | Record what it holds. If the vendor sent more than that, ask what the rest is for. |
| A void of a bill with something on it | "Bill payment 4 ($265.60) is applied to Bill 3. Take it off or void it first, then void the bill." | See [taking an amount off a bill](#taking-an-amount-off-a-bill). |
| A void of a credit that was paid back | "The vendor paid back some of Vendor credit 2: Credit refund 1 ($30.00, November 18, 2027). Void that refund first, then void Vendor credit 2." | |
| A journal entry on payables | "Payables move only through bills, bill payments, vendor credits and their refunds. From October 2, 2027 a journal entry can't post to 2100 Accounts payable: record a bill of Keyline Parts Supply instead." | |
| Retiring a vendor you owe | "Keyline Parts Supply wasn't retired. It is owed $50.00 on November 10, 2027, on Bill 7. Record what is paid, then retire it." | |

A date in closed books is refused as [an expense's](expenses.md#dates-and-closed-books) is.

## What bills do not do

- **No payment is made or sent.** Anvil Books moves no money, prints no checks, and makes no file for a bank.
- **No bill is found for you.** There is no bank feed, no inbox for bills, and nothing reads a scanned one. You type it.
- **No draft of a bill, and no approval step.** A bill is recorded or it is not.
- **No bill recorded by itself.** For one that comes round, such as the rent's, a [schedule](recurring.md) reminds you and fills in the form; you record it. "Void and copy" is for mistakes, not for next month's bill.
- **No purchase orders,** and no count of stock.
- **No reminders by email.** Home, Bills and What you owe say what is due.
- **No early-payment discount and no late fee** worked out. If a vendor takes something off, record a vendor credit; a fee it charges is a bill, or a line of one.
- **No part of a bill in a run.** Record one payment for that.
- **No cost spread over months.** A year's insurance goes on a prepaid account if you put it there, and moving a share of it each month is a journal entry you make.
- **No sales tax worked out on what you buy,** no tax forms, and nothing filed.
- **One currency.**

## Who may do what

**Reading the books** opens the lists, every document, its receipts and the CSV files. **Recording expenses** is needed for every form and every change, and for Settings › Bills. A vendor's terms are changed with the permission for contacts. All of them belong to the owner; anyone else who signs in is refused.

## See also

[Expenses](expenses.md), [accounting](accounting.md#expenses) (each page), [the bank](accounting.md#bank), [databases](databases.md#bills-tables) (the tables, for whoever runs the install), [backup and restore](backup-restore.md).
