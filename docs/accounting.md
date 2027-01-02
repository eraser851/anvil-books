# Accounting

Status: partly built. The ledger, invoicing, expenses and their pages are built in the repository and unreleased. Invoicing is described for an owner in [invoicing](invoicing.md), its sales tax in [sales tax](sales-tax.md), money paid out in [expenses](expenses.md) and vendors' bills in [bills](bills.md), which also have their refusals; this page describes each page, and the refusals of the ledger and invoicing. They have been tested on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub, where the ledger's and invoicing's tests first passed on December 21, 2026; what of expenses has been tested there is in [databases](databases.md). Bank statements are built with their pages, under [Bank](#bank), ([databases](databases.md#what-only-a-server-shows) says what has run on MySQL and MariaDB): the [bank start](#the-bank-start), [bringing in the bank's lines](#bringing-in-the-banks-lines), [matching](#matching), [recording from a bank line](#recording-from-a-bank-line) (a payment the bank returned included), [bank rules](#bank-rules), [reconciling a statement](#reconciling-a-statement) and [deposits](#undeposited-funds-and-deposits). Vendor bills are built with their pages, under [Expenses](#expenses). What comes round is built with its pages, under Recurring, and described in [recurring documents](recurring.md); those pages, and "Reverse on" on the journal's, are tested on SQLite only. Tax returns are not built.

This page says what the ledger does, what each of its pages is for, each rule it keeps and each thing it refuses, in plain words, and what it does not do. It is not tax or accounting advice: ask your accountant how your own books should be kept.

## What the ledger does

The ledger is double-entry bookkeeping. Every change to your books is a **journal entry**: a date, a memo, and two or more lines, each on one account, with an amount in a Debit or a Credit column. In every entry the debits equal the credits.

- **Amounts are exact.** They are kept in whole cents, never as floating-point numbers, so totals add up to the cent. One currency, chosen at setup, and it never changes.
- **A posted entry never changes.** It is not edited and not deleted. A mistake is put right by a **reversal**: a new entry with every line turned around, dated on or after the original.
- **Numbers have no gaps.** Journal entries and reversals are numbered J-0001, J-0002 and so on; the opening entry is OB-0001. A number is never reused.
- **The books can be closed.** Closing through a date (the **lock date**) means nothing dated on or before it can be posted or reversed into. The year is closed after a checklist. Reopening lowers the lock date and needs a reason.
- **Years close in order.** A year can be closed only once every year before it is closed. A plain close through a month end never passes the last day of a fiscal year that has not had its year close, so no year is locked without its checklist.
- **Retained earnings are worked out, never posted.** At the end of a fiscal year nothing is moved: no closing entry is written. Every report works out retained earnings (the net income of the years before) on its own date.
- **Each entry has a fingerprint,** chained to the one before: a SHA-256 over the entry, its lines and the fingerprint of the entry before it. The ledger check works every fingerprint out again and names any entry that was changed outside the app (a database tool, a bad restore). It is evidence, not a lock. Someone with access to the database who changes an entry and then writes every later fingerprint again, in order, is not detected by the chain. The check also does not stop a change: it finds it afterwards.
- **Every change is recorded** in the activity history: who posted, reversed, closed or reopened, and when. Settings › History shows it: see [history](history.md).

The ledger's pages are the owner's: the first account made at setup. Anyone else who signs in sees Home and Settings, and gets "forbidden" on every page of the ledger.

## The pages

A box at the top of every page searches all of them: see [searching](searching.md).

### Home

Before anything is posted, Home shows where the books stand (entries, accounts, the lock date) and three first steps: opening balances, contacts, and the first journal entry. Once entries are posted, it goes from what waits, to the figures, to the lists. At the top it offers New expense and New journal entry and, once invoicing is in use (its start date is set, or an invoice exists), New invoice and Record a payment; and, once bills have a start date, New bill.

**To do** lists what waits for you, each line saying what and how much, with one link to the place that deals with it:

- the ledger check found a problem;
- the bank's lines that are not matched yet, once an account has a [bank start](#the-bank-start);
- payments not paid in, once one has waited more than 14 days, with a link to [what waits](#undeposited-funds-and-deposits);
- the invoices overdue, how many and how much;
- the bills overdue, how many and how much, once bills have a start date;
- the [recurring dates due](recurring.md#what-is-due), how many;
- the bills due in the next 7 days, how many and how much;
- each card with something owed on it, with Pay this card;
- invoice drafts not issued, and journal drafts not posted.

A line is there only while there is something to do. When nothing is, one line says so. While the owner is reminded about backups, that reminder stands above the list.

**The figures**, on today's date: the first bank account's balance; **Owed to you** (once invoicing is in use, with how much is overdue and any credits taken off), which leads to Receivables; **You owe**, what is owed on payables, which leads to Vendors (once bills have a start date, what is owed on them, with how much is overdue and any credits taken off, which leads to What you owe); and, once an expense is recorded, the money out this month and last. A line under them gives the lock date, a card with nothing owed on it, and the ledger check's last result (left out when there is exactly one card account).

**The lists**: the day each bank account is reconciled through, once one has a bank start; the five invoices most overdue, the longest overdue first, each linked to its invoice and its customer; and the three entries posted last. Until the first invoice is issued, Home also says "No invoices yet" and how to write one. Someone who may not read the books sees none of this, only the first steps without their buttons.

### Sales

Sales is second in the rail. Its tabs are Invoices, Estimates, Customers, Receivables, Items and Sales tax. Until the invoicing start date is set (Settings › Invoicing), every Sales page says so in one sentence and links to it: nothing can be issued or carried in before then.

- **Invoices** lists every invoice, newest first: its number, customer, issue and due dates, total, its **open balance** (what is still owed: the total less what has been paid, credited or written off) on today's date, and one status, the first that applies of void, written off, paid, overdue, part paid and open. Drafts are listed too, with no number. Filter by status, customer and issue dates. Void invoices are hidden unless you tick "Show void invoices"; then their figures are struck through and count nothing. A carried-in invoice keeps the number it had in your old books.
- **New invoice**: the customer, the issue date (today), the payment terms (the customer's, or the default) and the due date they give, and the lines: an item (optional: choosing one fills the line), a description, a quantity, a unit price, the income account, and Taxable (shown once a sales tax rate exists). A discount is a line with a minus price. Each line's amount and the totals are worked out by Anvil Books when the draft is saved: each line rounded to the cent, then the tax once on the taxable lines added up. "Add a line", "Remove line" and "Update totals" save the draft and draw it again; nothing needs JavaScript. **Preview PDF** opens the invoice as it would print, with a draft band; **Save draft** keeps it; **Discard draft** deletes it. A draft has no number and posts nothing.
- **Issue** saves the draft and, when nothing stops it, asks first: "Issue as INV-1045", and that an issued invoice can't be changed. Issuing gives the number, posts the entry (receivables up, income and sales tax up) and stores the PDF. Pressing Issue twice issues once.
- **An invoice's page** shows the invoice as issued: the customer, dates, terms, the entry that posted it, who issued it and when, the lines and totals and the open balance today. "Paid, credited and written off" lists what has been applied to it, with each release (a void, an undone write-off) in brackets. **Download PDF** and **Print** give the PDF stored when it was issued, which is never made again; **Copy message** shows a subject and message ready to paste into your own email with the PDF. A void invoice says when, by which entry and why it was voided and what became the customer's credit; a written-off one says when, to which account and why. If the stored PDF is missing or has changed (after an incomplete restore, say), the page says so and Download and Print are off until the file is put back from a backup; `php artisan anvil:documents:check` checks every stored document.
- **Estimates** lists the offers you have written, with what each reads and what is left to invoice of it. An estimate is not in the books. Its page has **Make an invoice**, which copies the lines you choose to an invoice draft. They have [a page of their own](estimates.md).
- **Customers** lists each customer with what they owe, how much of it is overdue, their unused credit and their oldest due date, today; each name opens the customer's page. A customer is a contact marked as one; its address, email and phone stay on the contact's page, which links to the customer's page.
- **A customer's page** shows, on today's date, what it owes (open on its invoices), how much of that is overdue, its credit (paid in, not yet applied) and its oldest due date, and whether it is tax-exempt. It offers New invoice, New estimate, Record a payment, Apply credit, Refund credit and Statement; one that can't be used now says "not available" and why, in the words its form would use. Its open invoices are listed, the oldest due first, 50 to a page, with their days past due; then its latest 20 [estimates](estimates.md), which are in none of these figures; then its latest 20 invoices (with a link to all of them on the invoices list), payments, credit notes and refunds, newest first, each linked to its page. A list with nothing in it is not shown; for a customer with nothing recorded at all, one line says so, with why an action can't be used, if one can't. Applying credit returns to this page.
- **Receivables** shows, on the date you choose (today unless you choose another), what is owed, how much of it is overdue and the customers' credit, then the **aging**: each customer's open balances by days past due (current, 1 to 30, 31 to 60, 61 to 90, over 90), its credit in brackets and its total, and the totals. A line under it says the total equals 1200 Accounts receivable on that date, or names the difference and the customers it is in. Each open invoice is listed with its age, the earliest due first, 50 to a page. **Download CSV** gives the aging by customer and the account's balance. With nothing owed and no credit it says "Nobody owes you anything". It prints as a report does.
- **Statement** (from a customer's page): one customer and two dates. It shows the balance the day before the first date, each invoice, payment, credit note, refund, write-off and void between the dates with the balance after it, and the balance on the last date; a balance in brackets is credit the customer holds. Applying credit or a payment to an invoice moves no balance, so it is listed apart ("What paid which invoice"). **Download PDF** and **Print** make the statement as a PDF when asked; it is not stored. **A customer's form** (Add a customer, or "Change terms and tax" on the contact's page) has the contact's name, email, phone and billing address, its own payment terms (empty for the default, 0 for due on receipt), and Tax-exempt with a note of up to 200 characters printed on every invoice to it. A contact who is not a customer can be marked tax-exempt too, for an estimate: "Change sales tax" on their page opens the same form, where only a customer's payment terms can change.
- **Items** are what you sell, saved so a line is filled in one choice: a name, a description, a unit price (empty for "priced each time"), the income account and Taxable. A line keeps its own copy, so changing an item changes no invoice. An item can be retired (no longer offered) and brought back.
- **Sales tax** lists the rates, each with the date it starts and until when it is in force. A change of rate is a new rate from its start date; an invoice uses the rate in force on its issue date. A rate entered by mistake can be removed while no invoice was issued at it. Anvil Books handles one rate at a time and does not look up rates or prepare a return. Nothing here is tax advice.
- **The sales tax summary** (on the Sales tax tab): for the dates you choose (this quarter so far unless you choose others), at each rate, the taxable, exempt and non-taxable sales and the tax charged, as the invoices charged them, less credit notes and less voids, then the net. Invoices count by their issue date; credit notes and voids by their own date, at the figures and rate of the invoice they lower. Over more than one month it also shows each month's net. A month whose net tax is below zero (a credit note or a void that gave back more tax than its invoices charged) is shown in brackets with a sentence saying so; whether to carry it to the next return is for your state's rules or your accountant. The **account check** compares the net tax with what moved 2200 Sales tax payable in the same dates: it moved by the invoices, credit notes and voids by the same amount, less what the sales tax payments dated in them paid over (listed under **Paid over**), and anything else that moved it (tax paid over by a journal entry, say) is named, with its entry. **Download CSV** gives the summary by rate, by month and the account check.
- **Record a payment** (on Sales, on a customer's page, and on an invoice's page, which fills in its customer and open balance): the customer, the date received, the amount, the method (a label only: nothing is charged), a reference such as a check number, the account it was received into, and a memo. It is received into a bank account, or into undeposited funds when you will pay it in later with others ([deposits](#undeposited-funds-and-deposits)); no other account is offered or taken. The customer's open invoices are listed, the oldest due first, and the amount is filled into them oldest first; every amount can be typed over, and **Update totals** (or Enter) draws the form again with the sums. A payment can pay several invoices, part of one, or more than is owed: what is left over is kept as the customer's credit only when "Keep $X as credit" is ticked for that amount; if the amounts change after it was ticked, it is asked again. A customer who owes nothing is told "No open invoices: the payment will be kept as credit." Sent twice, it records one payment.
- **A payment's page**: the customer, date, amount, method, account and entry; what it paid, with credit applied later and releases (a void of an invoice it paid) in brackets, refunds drawn from it, and what is left as credit. **Download receipt** and **Print receipt** make the receipt from the payment as recorded; it is not stored, and says the day it was made. **Void payment** is offered unless its void would leave the customer's credit below zero (its credit was refunded, say); then the reason is said instead.
- **Apply credit** (from a customer's page or an invoice's): the customer's credit on the date, credit by credit (a payment kept as credit, a credit note, a carried-in credit), and their open invoices to apply it to, the oldest credit used first. Nothing posts. With no credit the page says so and offers Record a payment; with no open invoice it offers Refund credit.
- **Refund credit** pays credit back: the date, the amount (at most the credit), the method, the reference and the bank account it is paid from. Before it is recorded one question says what it posts (receivables up for the customer, the bank down). A refund's page names the credits it drew from and offers its void.
- **Credit note** (on an invoice's page) lowers what is owed on that one invoice, for a change after the fact: the date, a reason printed on it, and lines typed as an invoice's are. The totals are worked out by Anvil Books when you choose Update totals, at the invoice's own rate; when it takes all of the invoice's taxable amount not yet credited, its tax is exactly the tax not yet credited ("Tax capped"). A credit note larger than the invoice (with any earlier ones) is refused, on its line. Issuing asks first, naming its number, then posts it, stores its PDF and applies it to the invoice at once; anything over the open balance is the customer's credit. A credit note's page has its lines, where its credit went, its stored PDF and its void. A carried-in credit has the same page, without lines or PDF.
- **Write off** gives up on an invoice's whole open balance, to an expense account (6090 Bad debts unless you choose another), with a reason; the sales tax in it stays as charged. Before it is recorded one question says what it posts. While it stands the invoice takes no payment, credit, credit note or void; **Undo the write-off** reverses it, and the invoice is owed again from the undo's date.
- **Void** cancels an invoice, a credit note, a payment or a refund by a reversal of its entry, dated today or later and in open books, with a reason. The form shows what the void does to the customer's credit, and one question says what it posts before it is recorded; a void is final. A voided invoice keeps its number and PDF, and anything paid or credited on it becomes the customer's credit. **Void and copy to a new draft** voids an invoice and opens a new draft with the same customer and lines. An invoice a credit note names, or one with a write-off standing, can't be voided until that is voided or undone first.
- **An invoice's page** offers, under "Paying, crediting, correcting", Record a payment, Apply credit, Credit note, Void, Void and copy to a new draft and Write off. Each is a button when it is allowed on today's date; when it is not, the page says "not available" and why, in the words the form would use. A void invoice offers nothing; while a write-off stands, only its undo. In "Paid, credited and written off", each payment and credit note is a link to its page.
- **Every one of these forms** says every reason it was refused at once, tied to its field, keeps what you typed, and records once if sent twice. A void, a write-off and its undo, a refund and a credit note ask once, on a page of their own, before anything is recorded.

### Expenses

Expenses is under Sales in the rail. Its tabs are Expenses, Bills, What you owe, Vendors, Transfers and Year totals. Bills and What you owe need a start date in Settings › Bills. How to use these pages, and what each record puts in the books, is in [expenses](expenses.md) and [bills](bills.md); this is what each page shows.

- **Expenses** lists expenses, vendor refunds and sales tax payments, newest first, 50 to a page, for this month unless you choose other dates: date, document, vendor, the account it was paid from or into, the account or accounts of its lines, its receipts and its amount. Filter by vendor, account, bank or card account, kind (payments of bills and vendor credits refunded among them, once bills have a start date) and No receipt; Show voids adds the void documents, which count for nothing. Under the list are the total of every page and the total from or into each bank and card account. When a document of these dates was voided after them, a note says why the income statement differs. **Download CSV** gives the list as filtered, a row for each line. Before the first expense the page says "No expenses yet" and how to record one.
- **New expense**: the date, the account it was paid from, the vendor (optional), how it was paid, a reference, the amount, a memo and the lines. Choosing a vendor starts the first line on its default account. A line on an account that is not an expense says so. "Add a line", "Remove line" and "Update totals" draw the form again; nothing needs JavaScript. After a line is added or removed the focus is on the line that is there now. One question then shows the entry it will post and offers a place for receipts, and nothing is recorded before you say yes.
- **A document's page** (an expense, a refund, a sales tax payment or a transfer) shows it as recorded, the entry that posted it, its receipts and those taken off, and its void. An expense also shows the refunds linked to it and what is left to refund, and the expense it is a copy of, or that copies it. It offers Void, on an expense also Record a refund and Void and copy, and a field to add a receipt; one that can't be used says why.
- **Record a refund**: a vendor's refund, linked to one of that vendor's expenses or to none.
- **Void** (and **Void and copy**, for an expense): the date and the reason, then one question. A void is final.
- **Bills** lists the bills, newest first, 50 to a page: the vendor and its number, the bill date, the due date, the total, what is owed today and one status. Filter by status, vendor and dates; Show void bills adds the void ones. **Download CSV** gives a row for each line, and **Download payments** what each bill payment settled. It offers New bill, Record bill payments and Record a vendor credit. Without a start date it says so and links to Settings › Bills.
- **A bill's page** shows it as recorded, the entry that posted it, what has paid or credited it, what is owed, its receipts and its void. It offers Record a payment, Record a vendor credit, taking an amount off, Void and Void and copy; one that can't be used says why. **A bill payment, a vendor credit** and **a refund of a credit** each have a page of the same kind, with what they were used on and what is left as credit.
- **What you owe** shows, for today or any date, what each vendor is owed by days past due, the credit it holds, and each open bill, with a CSV file. A line under the table says the total equals accounts payable, or names the difference and what it comes from.
- **Vendors** lists the vendors with their default account, what each was paid this calendar year and last, and what each is owed on payables, with a CSV file. A vendor's own page has its documents for the dates you choose, void ones marked, and their totals by account; once bills have a start date, also what it is owed, the credit it holds, and its bills, payments and credits.
- **Transfers** lists the money moved between your own accounts. **Transfer** records one; **Pay this card** is a transfer to a card, filled in with what the card was owed on the date you choose.
- **A card's page** (from the chart of accounts, from Home, and from a transfer to it) shows what the card is owed today and was owed at the last month end, when it was last paid, and its lines with the balance after each.
- **Year totals** gives what each vendor was paid in a calendar year, by bank and by card, from the documents only, with a CSV file. It makes no tax form and does not say which vendors need one.
- **Record a payment** under Sales tax records sales tax paid over: see [sales tax](sales-tax.md#what-posts).

### Bank

- **Accounts** lists each bank and card account. Before any has a [bank start](#the-bank-start) it says what a start is and offers the first one. After that it shows how many of the bank's lines are to match, the bank's last balance, and the day the account is reconciled through. The bank's last balance is the bank start's balance and every bank line since; a card's is what is owed.
- **Start an account** asks for the date, the bank's balance on it, and what the bank had not shown yet, ticked in a list of the newest month's lines (a button shows the earlier months). Old items are added one at a time. Update the sums works everything out and keeps nothing. The start's own page shows it afterwards, and takes it off after a question.
- **Import a file** reads one file for one account, asks only what the file leaves open, and shows every line in its group before anything comes in. See [bringing in the bank's lines](#bringing-in-the-banks-lines).
- **Type a line** is for a statement on paper. If a line like it is already here, it asks whether this is a second one.
- **Imports** lists every file and typed line. An import's page shows what came in and what was left out, and takes the whole import off, with a reason, while none of its lines is matched.
- **An account's bank lines** are in three lists: To match, Matched (with what each is matched to in the books, and how), and All lines, with the bank's running balance and a CSV file. **Reconcile** opens its next statement.
- **To match** puts what is suggested beside each of the bank's lines: something in your books, with why, and Confirm; two possible answers, each with its own Confirm; or what a [bank rule](#bank-rules) suggests, with Record it and Change it first. A line with nothing beside it offers Choose by hand and Record as. **Confirm these** and **Record these** take up to 100 at once, after one question, with every line ticked to begin with.
- **Choose by hand** lists the bank's lines on one side and your books' on the other. Tick what goes together. Update the sums adds up both sides, and Match these does it when they are equal. A button shows earlier and later lines.
- **A match's page** shows both sides, how it was made and by whom, and takes it off after a question.
- **Record as** opens the form for what the line is, with the amount and the account fixed. One question shows the entry it will post, and says so when something already in your books agrees with the line. When a line was recorded by hand, the page after it offers to remember it as a rule.
- **The bank returned this payment** (on a line of money out) lists the payments of that amount to choose from, and asks one question that shows both entries. On a line of money in, once bills have a start date, it lists your own bill payments of that amount from the same account; the one you choose is voided on the line's date and its bills are owed again.
- **Rules** lists the bank rules in the order they are read, with Up and Down, and makes, changes and removes them.
- **Deposits** lists what was paid in, and payments the bank took back, newest first. **New deposit** ticks the payments that wait and takes other lines, such as a fee typed with a minus; Update the totals adds them up, and one question shows the entry before anything is recorded. A deposit's page shows what it holds and its bank line, and offers its void, or says why it can't be voided. **The waiting list** shows what is in undeposited funds, the oldest first; the Bank page shows the sum.
- **Reconcile** asks for the statement's end date and closing balance. The working page then shows what is left to do, the difference and where to look for it, and why your books differ from the bank. It keeps nothing: leave it and come back when you like. When nothing is left, one question finishes the statement. See [reconciling a statement](#reconciling-a-statement).
- **A finished statement's page** is its report, with a CSV file, and prints as a report from your browser. What was recorded since is beside it, and is not printed. The latest one of an account can be undone from there, with a reason.

The general ledger of a bank or card account, its details under Accounts and a card's page say where it stands with the bank: the bank's last balance, what is outstanding, and the day it is reconciled through. Close the books lists each account's day beside the month ends you can close. Closing does not wait for it.

An expense, a refund, a transfer, a sales tax payment, a customer's payment and a journal entry each say on their own page which of the bank's lines they are matched to, with a link, once their account has a bank start.

A run of 12 to 19 digits in the bank's words, such as a card's number, is shown with its last four digits only, on every page and in the CSV file.

### Journal

- **Entries** lists the entries posted between two dates (the month of the newest entry, unless you choose others), in date order, with a CSV download.
- **Drafts** lists the entries being written. A draft is not in the books until it is posted. A draft dated in a fiscal year stops that year from being closed, and the list says so.
- **New journal entry**: the date, a memo, and the lines (account, debit or credit, contact, line memo). The totals under the lines say whether they balance. **Post** posts it (with a date in "Reverse on", after one question: see below); **Save draft** keeps it as a draft; **Discard draft** deletes a draft (never a posted entry). With JavaScript the lines are added and removed in the page and the totals follow your typing; without it, "Add a line", "Remove line" and "Update totals" send the form back and it is drawn again, and nothing is saved until you choose Save draft or Post. Each new-entry form carries a key of its own, and the draft it makes keeps that key, so the same form sent twice (a double click, or two requests at the same moment) makes one draft and posts once.
- **A posted entry** shows its number, date, memo, who posted it and when, its lines, and what reversed it, what it reverses, or which entry it was copied from. **Repeat this** opens a new [schedule](recurring.md) filled from it. It is offered on an entry you wrote yourself, one posted with "Reverse on" too, and not on a reversal, an entry reversed by hand, the opening entry, or an entry a document posted. The date in "Reverse on" is not kept on the schedule.
- **Reverse**: choose the reversal's date and memo, and post it. **Reverse and copy** also copies the original lines into a new draft, so you can post the corrected entry.
- **Reverse on**, beside the memo on a draft: a later date on which the entry is turned around again. Leave it empty for an ordinary entry. It is for a cost that belongs in this month while its bill comes in the next. December's bookkeeping is $150.00 and its bill comes in January: a draft dated December 31 debits the expense and credits Accrued expenses, with January 1 in "Reverse on". The entry puts the cost in December, the reversal takes it out of January, and the bill puts it back when it comes, so it counts once.
  - **One question comes first.** With a date in "Reverse on", Post saves the draft and shows both entries, line by line, each under its own date. **Post both** posts them; **Back to the draft** posts nothing. A draft without the date posts at once. When something stops the two, the draft's form is shown again with the reason at its field and there is no question; if it came up after the question was opened, the question's page says it in place of the button.
  - **What posts:** two entries at once, or neither: yours, and its reversal with every line turned around, dated the day in "Reverse on". They have two numbers in a row, and each one's page names the other and says that they were posted together. The second is in the books from the moment you post, though its date may still be to come: a report up to a day before it does not count it. Nothing is left to remember and nothing runs later.
  - **Both are final.** The entry counts as reversed from the start, so it can't be reversed again, before that date or after it. If the cost turns out different, post a new entry for the difference.
  - The books can be closed between the two dates once both are posted. Until then the draft stops the year it is dated in from closing, like any draft.

### Accounts

- **Chart of accounts**: every account under its type (assets, liabilities, equity, income, expenses), with its subtype (bank, cost of sales, other income and the rest) and its balance today in a Debit or Credit column. Retired accounts are listed, marked retired. When the chart is empty you can start the standard chart or import one.
- **New account** and **an account's page**: a code of 3 to 6 digits, a name, a type and subtype, and a description. Once an account has lines its type is fixed. The page shows the account's lines this fiscal year and its balances.
- **Retire** an account that is no longer used: it keeps its lines and history and takes no new lines. **Restore** brings it back.
- **Import a chart** from a CSV file: you see every row first, ready or refused, and nothing is added until every row is ready. **Download the chart** as CSV.
- **Opening balances**: see below.

### Contacts

The customers and vendors: a name, whether each is a customer, a vendor, both or neither, and an email address, phone, address and note. The list shows what each owes the business or is owed. A contact's page shows the lines that name it, newest first, 50 to a page; what they owe and the form are above them on every page. A vendor's has one field more, its default account: the account the first line of a new expense to it starts with. A contact can be retired and restored.

A contact who is neither is someone who has not bought or sold anything yet, such as a person who asked what a job would cost. They are in this list and are not offered where a customer or a vendor is chosen, or on a line of a journal entry, until they are marked one. Issuing the first invoice copied from an [estimate](estimates.md) for them marks them a customer; the invoice draft says so before you issue it. In the list their kind reads "Neither". Untick both boxes on a contact's form to make one neither; **Add a customer**, under Sales, always makes a customer. In an estimate's form they are offered under "Not customers yet".

### Opening balances

The **opening entry** carries every balance from before your books start, as one entry dated on your **start date** (usually the first day of a fiscal year). Nothing else can be dated before it.

- Enter it **on a form** (one line per account with a balance, on its side), or **import a trial balance** from a CSV file (account code or name, debit, credit, and the contact for receivables and payables), which is matched to your chart and shown before anything posts.
- When the lines don't balance, the page shows the difference and asks: **put it in Opening balance equity** (a line is added, named on the entry and on the balance sheet), or **correct the lines**. Correcting is the default; the difference is never put anywhere without your choice.
- **Correcting it:** while the start date is in open books, the opening entry can be corrected: it is reversed and the corrected one is entered in its place. Once the books are closed through the start date, an opening balance is corrected with an ordinary journal entry.

### Reports

All the reports have the same controls (a date, or a range), a CSV download, and no currency symbol in their tables. A statement shows each amount on its account's normal side; an amount on the other side is in brackets.

- **Trial balance**: every account's balance on a date, in a Debit or a Credit column; the two columns total the same. Income and expense accounts count from the start of the fiscal year. Retained earnings are worked out and marked so.
- **General ledger**: every line on one account between two dates, with the balance before, after each line, and at the end. An income or expense account starts again at zero in a new fiscal year.
- **Balance sheet**: assets, liabilities and equity on a date, grouped by subtype, with retained earnings and this year's net income worked out; assets equal liabilities plus equity.
- **Income statement**: income, cost of sales (and gross profit), expenses, other income and other expenses between two dates, and the net income.
- **By contact**: receivables and payables by contact on a date (what is due, and when, is on Receivables and on What you owe); each total equals its account on the trial balance. A customer's credit (an overpayment) is in brackets.

If the last ledger check found a problem, every report says so first, names the entry, and links to the check.

### Close the books

The lock date, every close and reopen with its reason, closing through a month end, the year close, and reopening. A month end can be closed once it has passed. The page offers only the month ends up to the end of the first fiscal year that is not closed. The last day of a fiscal year is closed only by the **year close**, and years close in order, the earliest first. The year close runs a checklist first:

1. the trial balance balances on the year's last day;
2. no draft is dated in the year: no journal draft that is not posted, and no invoice draft that is not issued;
3. the opening entry exists;
4. the ledger check passes.

A draft made from a [schedule](recurring.md) is a draft like any other: the page names it, and the schedule it was made from.

Once bills have a start date, the page also says how many are open at the year's end. Once there is a schedule, it says which recurring dates up to the year's end are still due. Neither stops anything, and neither is kept with the close.

Over the button that closes the year stand its net income and the retained earnings from the next year's first day: the net income of every year up to and including this one, as the balance sheet of that day shows them.

If a check fails the page says which and why, and links to what to fix. **Reopen** lowers the lock date to an earlier month end, or to nothing closed, with a reason that is kept with the change. Nothing in the ledger changes when you close or reopen.

### Settings

- **General** shows the currency, the fiscal year's first month (fixed once anything is posted), and the books' start date.
- **Invoicing** has the payment terms and the note for new invoices, the next number of invoices (INV-), credit notes (CN-) and carried-in credits (CI-), and the **invoicing start date**. A number only moves forward: to continue the numbers of your old books, set it once before the first invoice. The start date is offered as the books' start date; it can change until the first invoice, credit or payment is entered, and is fixed, and shown as fixed, from then on. From that date receivables move only through invoices, credit notes, payments, refunds and write-offs.
- **Carried-in items** (from Settings › Invoicing): the invoices and credits from before the start date that are still open, entered one by one with their old number, dates and what is still owed, so they can be paid and aged. They post nothing (the opening balances already hold them) and are never changed. The page checks, customer by customer, that the carried-in invoices less the carried-in credits equal what receivables hold for them on the day before the start, and shows the difference until it is zero.
- **Bills** has the **payables start date**, for whoever records expenses. It can change until the first bill, credit or payment is entered, and is fixed from then on. From that date payables move only through bills, bill payments, vendor credits and their refunds. **Carried-in bills**, from there, are the bills and credits still open from before it; they post nothing, and the page checks them against payables, vendor by vendor. See [bills](bills.md#starting).
- **About** has "Checks of your books", two of them. The **ledger check**: its last result, the entries and the whole ledger's debits and credits it read, and "Check the ledger now". The button keeps each result as a line of the activity history, and About and the reports show the newest one. Home puts one that found a problem first under To do, and shows one that passed unless there is exactly one card account. On a server, `php artisan anvil:ledger:check` runs the same check; the command only reads and keeps nothing, so its result is not shown on the pages. **Stored documents and files**: that every stored PDF and attached file is there and unchanged, and that invoices, credit notes, bills, schedules and estimates agree with their lines and with what was recorded about them. It shows the last result, how many of each were checked, and each problem in plain words with a link to the document. "Check stored documents and files" runs it, changes nothing, and keeps the result in the [history](history.md); `php artisan anvil:documents:check` is the same check on a server. Its result is shown on About and in the history only, not on Home or the reports. Run both after restoring a backup: see [backup and restore](backup-restore.md#checking-the-ledger-after-a-restore).

## The bank start

It is given, shown and taken off on its own pages, under [Bank](#bank).

A bank start says from which day Anvil Books compares a bank or card account with the bank, and what the bank's balance was on that day. Without one there would be no way to tell which of your earlier entries the bank has already shown. It posts nothing and changes no balance. Each account has its own.

You give three things: the **date**, the **bank's balance** on it (for a card, what is owed), and what was **outstanding**: what is in your books by that day but not yet in the bank, such as a check nobody has cashed.

- **The check.** The books' balance on the date, less what was outstanding, must be the bank's balance to the cent. A check not cashed is money out, a minus, so taking it away raises the figure: $4,897.65 in the books and a check of $850.00 outstanding make a bank balance of $5,747.65. If the two differ, the start is refused and the difference is said: "The bank's balance is $0.01 more than it comes to: 4,897.65 in the books and 850.00 outstanding make 5,747.65. Look for a balance read a day early or late, or a check or deposit not ticked."
- **Outstanding items** are ticked among the account's own lines up to the date.
- **Old items** are typed: a check or deposit from before your books began, which is inside the opening balance and so has no line of its own. Each has its date (on or before the day the books start), an amount (a minus for a check) and, if you like, its number.
- **What is settled.** Every other line of the account that was in the books when the start was given, and is dated on or before it, is settled: the bank had it, and it is never asked about again. A line dated later is not settled. Neither is one you post later with an earlier date: it shows as outstanding, so it can't slip by unseen.
- **Taking it off.** A wrong start is taken off, with a reason if you like, and another given. That is refused while a bank line of the account is matched or one of its statements is reconciled. The start and its removal both stay in the records.
- **While it stands, the account stays a bank or card account in use.** The chart refuses to retire the account, and to change it into anything but a bank or card account, until the start is taken off.

It is refused when the account is not a bank or card account, is retired, or has a start already; when the date is after today or before the books start; when the balance can't be read; when something ticked is not on the account by that date; when an old item has no date or amount, or is dated after the books start; and with more than 1,000 outstanding items. A start may be dated in closed books, since it posts nothing. The same form sent twice gives one start.

`php artisan anvil:ledger:check` works out every bank start again from the entries, and names one that no longer agrees.

## Bringing in the bank's lines

This is Import a file, Type a line and Imports, under [Bank](#bank).

**What is kept of a file.** The file itself is not kept. While you are between the steps it waits in the data folder (`bank-import`), encrypted with the app's key, where only the person who chose it can go on with it. It is left out of exports and backups. It goes when its lines are brought in, when you cancel, or after 24 hours. Your answers on the way travel in the pages' own forms and are kept nowhere else until lines come in. The import keeps the file's name, size and fingerprint, its dates and the bank's balance, and every line in the bank's own words.

A statement file from your bank (CSV, OFX or QFX) is read for one bank or card account, which must have a [bank start](#the-bank-start). The lines are the bank's word, kept to compare your books with: bringing them in posts nothing and changes no balance.

- **What is asked first,** only when the file leaves it open: which column is which in a CSV file, and whether its dates put the day or the month first; which account, when an OFX or QFX file holds several; "Is this the account ending 4410?", once for each account; and, when a card's purchases may be written above zero, which way its signs go. A CSV file's answers are kept for the account and used again while the headings stay the same.
- **Then every line is shown in one of five groups,** and nothing is brought in until you say so:
  - **New:** ticked. Untick one to leave it out; it is new again the next time.
  - **Looks like a line already here:** the same date and amount as a line of the account, but other words, or from the other kind of file (OFX and QFX lines carry the bank's own id; CSV and typed lines do not). A line here that the file has as well is not compared: two real lines of $5.00 on one day both come in. Not ticked. Tick it if it is a second, real line.
  - **Already here:** left out. Lines exactly alike are counted: if the file has two parking charges of $7.50 on one day and one is here, one is new. "Import anyway" brings one in all the same.
  - **On or before the bank start,** and **inside a reconciled statement:** left out, and no tick brings them in.
- **The same file twice adds nothing,** and neither does a file that overlaps the last one.
- **A file is taken whole or not at all.** An amount or a date that can't be read is named with its line, and nothing comes in. So is a file in another currency, a card's file given for a bank account, a file of another of your accounts, a PDF, a web page, a file cut short, or one over 5 MB or 20,000 lines.
- **Typed lines.** Without a file, up to 100 lines at a time can be typed from the statement: date, words, amount and check number. They are grouped in the same way. One dated after today, on or before the bank start, or inside a reconciled statement is refused.
- **Taking an import off,** with a reason: all its lines at once, and the file can then be brought in again. It is refused while one of its lines is matched or on a reconciled statement. The rows stay in the records, marked as taken off. A line is never edited or deleted.
- **If you give a later bank start,** lines already brought in and dated on or before it are kept but no longer count: they are not offered for matching and are in no statement. A file that holds them again still calls them already here.
- **What is kept.** The file is not. While you answer its questions it waits, encrypted, for at most a day ([configuration](configuration.md#the-data-folder)). Of the account's number only the last four digits are kept, with a fingerprint that recognizes it; a file named by the account's number is kept under a name with the last four only. If you said yes to the wrong account, the number can be forgotten, and the next file is asked about again. That fingerprint works on this install only: after a restore on another computer, each account's next OFX or QFX file asks once more which account it is, and until then a file given for the wrong account of the same kind is not caught.

## Matching

A match is your word that a line of the bank's is something in your books. It posts nothing and changes no balance. Anvil Books suggests matches and never makes one by itself: you confirm each, or a list of them at once.

**What a match is.** On one side are the bank's lines; on the other, lines of the same account in your books, or items that were outstanding at its [bank start](#the-bank-start). The two sides must be equal to the cent. So one line of the bank's can be one entry, or a deposit of several payments, and two lines of the bank's can be one payroll. The bank's lines may also stand alone when they add up to $0.00, such as a mistake of the bank's and its correction.

**Lines in your books alone** can be matched to each other too, two or more of them, when they add up to $0.00: something entered wrongly and the entry that put it right, or a document and its void, neither of which the bank ever saw. You must say why, and the reason is kept with the match. It moves no figure; it says that nothing is still to come from the bank for them.

**What is suggested** for a line of the bank's:

- Something in the books of the **same amount, dated within 7 days** of it, before or after.
- With the **same check number** on both, up to 180 days. Two check numbers that differ are never suggested for each other, whatever the amount: check 1205 is not check 1206. You may still match them by hand. The number is read from expenses and refunds paid by check, and from the old items of the bank start.
- When no one entry agrees, a **group**: all the payments you recorded from customers on one day, or two to four entries within 7 days. Only when one group adds up, and no other. The other way too: two to four lines of the bank's for one entry.
- **Two answers are shown as two,** and none is put first. Two parking charges alike and two expenses alike are also offered as two for two, since either pairing is as true.
- A document and its void, both still unmatched, are left out: together they are nothing, and the bank never saw them. You may match the two to each other by hand, with a reason. Lines in your books alone are never suggested.

**Confirming several at once.** Only a suggestion whose lines have no other answer may be in the list. Each is checked and made on its own, so if one is refused the others stand, and you are told which.

**Taking a match off.** Its lines can then be matched again. A reason is asked only when the match was made together with what it recorded, which stays in your books. Both the match and its removal stay in the records.

**What is refused,** and nothing is written:

- An account with no bank start, or one that is not a bank or card account in use.
- Two sides that differ, even by a cent. The difference is said.
- Lines of two accounts in one match, or more than 500 lines.
- Lines in your books alone with no reason, that do not add up to $0.00, or fewer than two of them.
- A line that is matched already, on either side. Take that match off first.
- A line of the bank's that does not count: its import was taken off, or it is dated on or before the bank start.
- Something that was already at the bank when the bank start was given. An item that was outstanding then is chosen from the start's items.
- A form opened before a match of the same line was taken off: "The bank's line of August 2, 2027 for −$850.00 has changed since you opened the form". Look at the line again.
- Taking off a match that is on a reconciled statement. A match of lines in your books alone is on it when all of them are dated by the statement's end and it was made before the statement was finished.

The same form sent twice makes one match. While a match stands, the import and the bank start it rests on can't be taken off. `php artisan anvil:ledger:check` reads every match again.

## Recording from a bank line

Often the bank shows something that is not in your books yet: a fee, a parking charge, a customer who paid by transfer. You record it from the bank's line, and the line is matched to it in the same step.

**What a line can be recorded as.** Money out: an expense, a transfer, a sales tax payment or a refund to a customer. Money in: a vendor's refund, a transfer, a customer's payment with the invoices it pays, or a deposit. Once bills have a start date, money out can also be a [bill payment](bills.md#at-the-bank), with the bills it pays, and money in a vendor's credit refunded. Each is the same document as when you record it on its own page, with the same rules and the same entry.

- **The amount and the account are the bank's** and can't be changed on the way. A form that says another amount is refused: "The bank's line is for $42.00, and the form says another amount. Record what the bank shows; a difference, such as a fee, is a line of its own."
- **The date starts as the bank's.** You may give an earlier one, such as the day you wrote the check, never a later one: "The bank's line is of May 6, 2027. Give that date or an earlier one." When the bank's date is in closed books, the date is the first open one.
- **Of a transfer, only this account's side is matched.** The other side waits for the other account's own line.
- **All or nothing.** If anything is refused, neither the document nor the match is written. The same form sent twice records once.
- **A mistake** is put right in two steps: take the match off, with a reason, then void the document. The line can then be recorded again.

### Why a void is refused once the bank has it

A document or a journal entry that is matched to the bank's line is something that happened at the bank, and a void would say it did not. So the void, and the reversal of a journal entry, is refused:

| What you see | What to do |
|---|---|
| "This is matched to the bank's line of August 20, 2027. Take the match off first." | If the match is wrong, take it off; then void. |
| "This is on the statement reconciled through August 31, 2027. It cannot be voided." | If that statement is the latest, it can be [undone](#undoing-a-statement) first. If only the account was wrong, record a journal entry that moves the amount from the one account to the other: the bank is not touched. If the bank returned a customer's payment or a bill payment, record that from the bank's own line, below. |
| "This was already at the bank when the bank start of July 31, 2027 was given. It cannot be voided while that start stands." | Record a journal entry that puts it right, or take the bank start off, void, and give the start again. |

This holds for expenses, vendor refunds, sales tax payments, transfers, bill payments, vendors' refunds of a credit, customers' payments, refunds, deposits and plain journal entries alike, and for the opening entry once a bank start counts on it. A payment that waits in undeposited funds has no line at the bank; its deposit holds it.

### A payment the bank returned

A customer's check was paid in, and days later the bank takes the money back because it did not hold. The bank shows a line of money out for it. From that line you pick the payment. Its amount must be the line's, and it must have gone into that account. Then, in one step:

- **The payment is voided on the bank's date,** so what it paid is owed again from that day. The reason kept is "The bank returned this payment."
- **The bank's line is matched** to the money going back out.
- **If the payment had waited in undeposited funds,** a **return** is recorded too. The void puts the payment back in undeposited funds, and the return takes it from there out of the bank, so undeposited funds holds nothing of it. The deposit stays as it was, since the bank did receive it, and still lists the payment.

The day the payment came in stays true: its match, and a statement finished since, are not touched. The bank's fee for it is a line of its own: record it as an expense. If the customer pays again, that is a new payment.

It is refused for a payment that is void already, one that is in no deposit that stands ("by the books it never reached the bank"), one that went into another account, and a line dated before the deposit; and whenever the payment's void would be: in closed books, or when its credit was refunded since. **A return is not voided,** and while there is one its deposit can't be voided either. If you picked the wrong line, take the match off, with a reason: the void and the return stand, and the right line can be matched to them.

**A bill payment the bank sent back** is recorded the same way, from a line of money in: a check to a vendor that did not clear, for example. The bill payment is voided on the bank's date, its bills are owed again from that day, and the line is matched to the void: see [bills](bills.md#a-payment-that-came-back).

## Bank rules

The bank writes the same words for the same things every month. A rule says what a line with certain words should be recorded as: "When the description contains NORTHGATE PARKING and money goes out, suggest an expense on 6030 Van fuel and upkeep, memo Parking." **A rule only suggests; you record.** Nothing goes into your books until you say so, line by line or for a list you have looked at.

**What a rule says.**

- **Which lines:** one bank or card account, or all of them; words the description contains, starts with, or is exactly, where capitals and extra spaces make no difference; money in, money out, or either; and, if you want, one exact amount.
- **What to suggest:** an expense (money out), a vendor's refund (money in) or a transfer (either way), with the vendor, the account and the memo. With no memo, the bank's own words are used. A refund needs its vendor, and a transfer has none.

**The first rule that fits speaks.** Your rules are in an order you choose, and a new one is last. Put the narrow ones above the wide ones. You are told which rule spoke and why.

- **What is in your books already comes first.** A line that agrees with something there is offered as a match, and no rule speaks for it, so nothing is recorded twice.
- **The amount, the account and the date are the bank's,** as whenever you record from its line. You can change the rest before you record it.
- **Several at once.** You can record the whole list in one go. Each line is recorded by itself: if one can't be, for example because someone matched it meanwhile, the others are recorded and you are told which one was not and why. The same list sent twice records once.
- **Never again on what you undid.** If you take off the match of something a rule suggested, that rule is not offered for that line again. The next rule that fits may be.
- **When a vendor or an account was retired,** the rule still speaks, and says why it can't be recorded. Change the rule, or restore what was retired.

**Changing a rule changes nothing recorded.** You can change a rule, move it or remove it at any time, and the history keeps each change. What you see is what you record, also when someone changes the rule in between. If two people move rules at the same time, the second is told to look at the list again.

**"Remember this."** After you record a line by hand, a rule can be filled in from it: this account, the bank's words, the way the money went, and what you recorded. Shorten the words to what stays the same each month. Nothing is kept until you save it. It is not offered for an expense of several lines, or for a kind no rule suggests.

## Reconciling a statement

Reconciling is checking, once a month, that your books and the bank tell the same story. It finds what a month hides: a check nobody cashed, a fee nobody recorded, something entered twice. It posts nothing and changes no balance, so it works in closed books too.

You take the bank's statement and give two things from it: its **end date** and its **closing balance** (for a card, what is owed). The statement can be finished when two things are true:

- **Every line of the bank's up to the end date is matched.** What has nothing in your books yet is recorded from its line first.
- **The bank's balance at the start and all its lines since come to the closing balance, to the cent.**

If they come to something else, the statement is not finished and the difference is said. There is no button that makes a difference go away. Look for a line missing here, one brought in twice, or an end date or closing balance read wrongly. When a file of the bank's gives its balance for a day, that day is where to look first.

**Why your books' balance is another figure.** Usually it differs from the bank's, and every cent of that is listed:

- **Outstanding:** in your books by the end date, and not yet at the bank. Checking on August 31, 2027 was $3,626.71 in the books and $3,746.71 at the bank, because a check of $120.00 was not cashed. It stays on the list, statement after statement, until the bank shows it.
- **On the other side of the end date:** a match of which one side is dated by the end date and the other after it, such as a fee the bank took on August 31 and you recorded on September 1.
- **A document and its void** that the bank never saw are left out together, since they come to nothing. Lines in your books that you matched to each other are left out when all of them are dated by the end date.

**Statements go forward.** Each ends after the one before it, and the first after the bank start; none ends after today. A month with no line of the bank's can be finished like any other.

### What a finished statement holds

- Its matches can't be taken off, and what is matched can't be voided ([why](#why-a-void-is-refused-once-the-bank-has-it)).
- No line of the bank's dated in it can be brought in or typed, and an import with a line in it can't be taken off.
- The account's bank start can't be taken off.

Everything else goes on as before. You can record something late with a date inside the statement: the statement does not change, and its report lists it apart, as recorded since.

**The report** shows the two balances and what lies between them, what was outstanding, and every line of the bank's on the statement with what it is in your books and the balance after it. It is worked out again each time it is asked for and says the same as on the day you finished, whatever you matched, voided or recorded later. It can be had as a CSV file. A long number in the bank's words, such as a card's, shows its last four digits only.

### Undoing a statement

The latest finished statement of an account can be undone, with a reason. To undo an earlier one, undo the later ones first, from the last back. Nothing is posted and **its matches stay**; they are only unlocked, so you can take off the wrong one, put it right, and finish the statement again. That is a new statement: the one undone, and why, stays in the records. Its report is not shown any more, because what it was made of may have changed; its figures are kept.

It is refused with no reason, and while a later statement of the account is finished. The same form sent twice finishes one statement. `php artisan anvil:ledger:check` works out every finished statement again.

## Undeposited funds and deposits

Checks and cash often wait in a drawer and go to the bank together, and the bank then shows one amount. **Undeposited funds** is the account for money received and not yet in the bank. Choose it as "Received into" when you record a customer's payment, instead of a bank account; nothing else can use it as a place money goes or comes from: not a refund, an expense, a transfer, a bank start or a statement.

A **deposit** is what went into the bank as one amount: a date, a bank or card account, the payments it holds, and any other lines, such as a fee taken out of it (below zero). It may hold no payment at all: savings interest is a deposit with one line. On August 5, 2027 Larkspur paid in two checks that had waited a day, $350.00 and $198.56: Deposit 1, of $548.56, which is the one line the bank shows.

- **What it posts:** the bank account up by the whole; undeposited funds down by each payment, one line each; then the other lines. When everything is paid in, undeposited funds is $0.00. On any day its balance is the payments that waited then, plus whatever else was posted to it, such as a journal entry, which is named.
- **The other lines** may be on the accounts an expense's lines may, and no others ([expenses](expenses.md)). A deposit names no vendor, so a line can't be on accounts payable: record what a vendor gave back as a refund.
- **A payment is in one deposit at a time,** also when two people make one at once. It must have been received into undeposited funds, not be void, and be dated on or before the deposit.
- **A wrong deposit is voided whole,** with a date and a reason, and its payments wait again from that day. It is never edited. One of them can go into a new deposit dated on or after the void.
- **A payment in a deposit is not voided before the deposit is.** "Payment 15 is in deposit 1, which stands. Void the deposit first, then void the payment."
- **While payments wait, the account stays what it is.** The chart refuses to give the role "undeposited funds" to another account, or to make its account a bank or card account, until every payment in it is deposited or void: "2 customers' payments are waiting in 1050 Undeposited funds, so the role stays with it. Deposit them, or void them, first."
- **What waits** is listed oldest first, with how many days. Home says so when a payment has waited more than 14 days.

A deposit is refused with nothing in it, when it comes to $0.00 or less, in closed books or before the books start, and with more than 500 payments or 100 other lines. The same form sent twice makes one deposit.

A payment that the bank returns after its deposit is recorded [from the bank's line](#a-payment-the-bank-returned), and while there is one, its deposit can't be voided. `php artisan anvil:ledger:check` compares every deposit with its entry, line for line, and names a payment that is in two.

## The rules, and what is refused

Each refusal writes nothing and says what to do. In the words the pages use:

| What | What you see |
|---|---|
| An entry whose debits and credits differ | "The lines don't balance: debits are $25.00 and credits $24.00, a difference of $1.00." The line on the short side is marked. |
| Fewer than two lines | "An entry needs at least two lines." |
| A line of 0.00 | "Line 2 is 0.00. Enter an amount, or remove the line." |
| A line with a debit and a credit | "Line 2 has a debit and a credit. Give one of them, or split it into two lines." |
| A line with no account | "Line 2 names no account. Choose one." |
| An amount or a date that can't be read | The line and its field are named, and nothing is saved. |
| A line on accounts receivable or payable with no contact | "Line 2 is on 2100 Accounts payable and names no vendor. Choose the vendor." (the opening entry and the CSV trial balance included) |
| A line on accounts receivable dated on or after the invoicing start date, once one is set | "Receivables move only through invoices, credit notes, payments, refunds and write-offs. From February 1, 2027 a journal entry can't post to 1200 Accounts receivable: write an invoice for Westbrook Community Choir instead." Before that date, and the opening entry, post as before; reversing an entry dated before it is allowed. |
| A line on accounts payable dated on or after the payables start date, once one is set | "Payables move only through bills, bill payments, vendor credits and their refunds. From October 2, 2027 a journal entry can't post to 2100 Accounts payable: record a bill of Keyline Parts Supply instead." The same exceptions hold. |
| A retired account | "6110 Trade show fees was retired on February 1, 2026. Choose another account." |
| A date on or before the lock date | "The books are closed through March 31, 2026. Date the entry after March 31, 2026, or reopen the books first." with a link to reopen them ("reopen the year" when the lock date is the last day of a fiscal year). |
| A date before the books' start date | "The books start on January 1, 2026. Only the opening entry can be dated before then. Date the entry on or after it." |
| A draft changed in another window since you opened it | "This draft was changed somewhere else after you opened it, so nothing was saved." The draft is shown as it is now. |
| Posting a draft that was changed in another window after its question was opened | "This draft was changed somewhere else meanwhile, so nothing was posted. It is shown below as it is now: check it, then choose Post again." |
| The same form sent twice (a double click) | It posts once; the second says "This was posted already, as J-0001. Nothing new was posted." |
| A reversal dated in closed books | "The books are closed through March 31, 2026. Date the reversal after March 31, 2026." |
| A reversal dated before its original | "A reversal can't be dated before the entry it reverses (dated March 12, 2026)." |
| Posting a draft whose "Reverse on" is the entry's own date or before it | "The entry is dated December 31, 2027, so it can't be reversed on December 30, 2027. Give a later date in "Reverse on", or leave it empty." It stands at "Reverse on". Neither entry is posted. The draft can be saved that way. |
| Posting a draft with "Reverse on" when either date is in closed books | It is refused as an entry dated in closed books is, and neither entry is posted. When both dates are, the second is said at "Reverse on": "The date in "Reverse on" is in closed books too. Give one after December 31, 2027, or reopen the year first." |
| Reversing an entry twice | "J-0014 has been reversed already. An entry is reversed once." |
| Reversing the opening entry once its date is closed | The page says the opening entry can't be reversed now, and to correct an opening balance with an ordinary journal entry dated in open books. |
| An account code already used | "Code 6050 is already 6050 Office supplies. Each code is used once." |
| Retiring an account with a balance | "Savings wasn't retired. It has a balance of $6,085.13 on January 31, 2027. Move the balance to another account with a journal entry, then retire it." |
| Voiding a payment that is in a deposit | "Payment 15 is in deposit 1, which stands. Void the deposit first, then void the payment." |
| Voiding or reversing what is matched to the bank's line | "This is matched to the bank's line of August 20, 2027. Take the match off first." The first words lead to the match. See [why](#why-a-void-is-refused-once-the-bank-has-it). |
| Voiding or reversing what is on a reconciled statement | "This is on the statement reconciled through August 31, 2027. It cannot be voided." with a link to the match. |
| Voiding or reversing what was at the bank before the bank start | "This was already at the bank when the bank start of July 31, 2027 was given. It cannot be voided while that start stands." |
| Retiring an account that has a bank start | "1020 Savings has a bank start, dated April 30, 2027. Take the bank start off first, then retire it." |
| Making an account that has a bank start something other than a bank or card account | "1020 Savings has a bank start, dated April 30, 2027, so it stays a bank or card account. Take the bank start off first." |
| Changing the type of an account that has lines | The type is shown, read-only. |
| A second opening entry | There is one opening entry; it is corrected, not added to. |
| Closing a month that has not ended, or not later than the lock date | The page says which. |
| Closing past the last day of a fiscal year that is not closed | The page says the date is after the last day of a fiscal year that is not closed: close the year first, which runs its checklist. |
| Closing a year while an earlier year is open | The page names the earlier year: close it first, which runs its checklist. |
| Closing a year whose checklist fails | "The year wasn't closed." and the check that failed. |
| Reopening without a reason | "Give a reason for reopening. It is kept with the change." |
| Issuing an invoice with no lines | "The invoice has no lines. Add at least one." |
| An invoice whose total is $0.00 or less | "The total is $0.00. An invoice must be for more than $0.00: change or remove the "Goodwill" line, or discard the draft." The line is marked. |
| An invoice dated in closed books | "The books are closed through February 28, 2027, so an invoice can't be dated February 20, 2027. Date it after February 28, 2027." and "No number was used: INV-1045 is still the next." |
| A taxable line with no sales tax rate in force on the date | "Line 2 is taxable, and no sales tax rate is in force on February 3, 2027. Add the rate under Sales, Sales tax, or untick Taxable on line 2." |
| Issuing before the invoicing start date is set | "Invoicing has no start date yet, so no invoice can be issued. Set it in Settings, Invoicing." with a link. |
| A draft changed in another tab | "This draft was changed in another tab or window". Nothing sent was saved; the draft is shown as it is now. |
| Issuing a draft twice | "This draft was issued already, as INV-1045. Nothing new was issued and no number was used." |
| Moving an invoice number back | "Invoice numbers are given once and never again: INV-1054 was given on April 2, 2027, so the next number can be 1055 or higher." |
| Changing the invoicing start date once a document exists | The date is shown, fixed. |
| A carried-in invoice dated on or after the start date | "Invoicing starts on February 1, 2027: a carried-in invoice is from before it, so date it January 31, 2027 or earlier." |
| Removing a sales tax rate an invoice was issued at | "An invoice dated February 3, 2027 was issued at the rate in force then, so that rate can't change. Add a new rate from a later date instead." |
| Reversing an entry posted by an invoice, a credit note, a payment, a refund or a write-off | The entry's page says which document posted it and that it is corrected from there, and offers no Reverse. The ledger itself refuses it too: "J-0133 was posted by invoice INV-1054, so it is corrected from the document: void it there." ("undo it there" for a write-off), and a void's reversal is not reversed either. |
| A payment applied over an invoice's open balance | "INV-1047's open balance is $195.01 on March 8, 2027 or later: credit note CN-0001 lowered it on March 5, 2027. $220.71 is $25.70 more." The row says "More than the open balance, $195.01, by $25.70." |
| A payment larger than what it applies, with Keep as credit not ticked | "The payment is $175.00 more than the invoices it applies to. Tick "Keep $175.00 as credit", or change the amounts." |
| A payment, credit, refund, credit note, write-off or void dated in closed books | "The books are closed through March 31, 2027, so a payment can't be dated March 30, 2027. Date it after March 31, 2027." (each form in its own words) |
| Applying credit when the customer has no open invoice | "Apply credit needs an open invoice, and the customer has none." |
| Applying or refunding more than the credit | "Hollis Academy of Music's credit on April 30, 2027 is $150.00. A refund can be at most the credit." When something dated later already uses part of it: "Westbrook Community Choir's credit on March 25, 2027 is $300.00, and only $213.33 can be refunded on that date: the rest is taken by something dated later (credit applied, a refund or a void). A refund can be at most $213.33." With none: "Westbrook Community Choir has no credit on April 30, 2027." |
| A credit note larger than its invoice | "Its total, $260.01, is more than INV-1047's total, $220.71." and that a credit note, with any earlier ones, can be at most the invoice's total. The line is marked. |
| A credit note, write-off or void with no reason | "Give the reason for the credit note. It is printed on it." ("for the write-off", "for the void") |
| Voiding an invoice a credit note names | "Credit note CN-0001 names INV-1047. Void the credit note first, then void the invoice." |
| Voiding, crediting or paying an invoice with a write-off standing | "A write-off of INV-1053 stands (April 28, 2027). Undo the write-off first." |
| Voiding a payment whose credit was refunded | The page says the void would leave the customer's credit below zero, and to void the refund first. |
| Issuing or saving a new invoice with nothing in it | "Choose the customer." and "The invoice has no lines. Add at least one." Nothing is saved. |
| The same payment, credit, refund, credit note, write-off or void sent twice | It is recorded once; the page says "This form was sent already." and nothing new was recorded. |
| Retiring a customer that owes something or holds credit | "Hollis Academy of Music wasn't retired. It owes $714.80 on April 30, 2027, on invoice 1042 and INV-1046. It holds $150.00 of credit too. Apply its credit or refund it, record its payments, or write off what can't be collected, then retire it." (only the parts that apply) |
| A date on Receivables, a statement or the sales tax summary that can't be read, or a "from" after the "to" | The form is shown again with what was typed and the sentence on its field, such as: "As of" isn't a date Anvil Books can read. Choose a date, such as April 30, 2027. Or: "From" is after "To": April 30, 2027 comes after February 1, 2027. Choose a "from" on or before the "to". Nothing else is shown until it is put right. |

## What it does not do

- No bank feeds, no tax returns, payroll, budgets, or more than one currency. These are later versions.
- No sales tax return: the summary shows what the invoices charged and checks it against the account, and that is all. Anvil Books does not know which of your sales are taxable, does not look up rates, and handles one rate at a time (not tax by the customer's location, several jurisdictions, prices that include tax, use tax, tax on shipping, or tax recovered on bad debts). Paying the tax over is recorded with Record a payment; Anvil does not prepare, file or check a return.
- No reminders or dunning, no interest or late fees, and no statements sent: a statement is a PDF you send yourself.
- No emailing: an invoice's message is copied into your own email, with the PDF attached by you.
- No editing or deleting a posted entry, ever; and no closing entries.
- No automatic posting: nothing is posted except by the owner choosing it: Post on a journal entry, the opening entry and a reversal each on its own page, and a document when it is issued, recorded or voided. One choice can write two entries: a journal entry with a date in "Reverse on" posts its reversal at the same moment, dated ahead. Nothing is posted later by itself when that date comes.
- It does not decide how your transactions should be recorded, which accounts you need, or what your taxes are. It is not tax or accounting advice.
- It has been tested on SQLite. Its tests for MySQL and MariaDB, the database guard pack (see [databases](databases.md#guard-packs)) and two requests at the same moment first passed on December 21, 2026, for the ledger and for invoicing, in a CI run on GitHub; they run nowhere else. Expenses passed there on December 22, 2026, the services for bills on December 27, 2026, and the pages for bills on December 28, 2026, with what is beneath schedules and "Reverse on"; the pages of schedules and of "Reverse on" have not run there. It is not released.

## An install from an earlier version

An install set up with version 0.5 or before is not sent through setup again, and nothing is written to it. It reads as US dollars, with a fiscal year that starts in January, and it has no chart of accounts. The Accounts page then offers the standard chart or an import. The fiscal year's first month can be changed in Settings › General until the first entry is posted. The currency cannot be changed. See [upgrading](upgrade.md).
