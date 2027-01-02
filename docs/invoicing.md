# Invoicing

Status: built, unreleased. Invoicing and its pages are built in the repository with the ledger, for version 0.6, which is unreleased. They have been tested on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub, where their tests first passed on December 21, 2026.

This page is for the owner of a small business who bills customers with Anvil Books, and for whoever looks after the install. It says how invoicing works from the first setting to a written-off invoice, what each step puts in the books, what Anvil Books refuses and what to do then, and what it does not do. Each page is described in [accounting](accounting.md#sales); sales tax has [a page of its own](sales-tax.md). This page is not accounting advice: ask your accountant how your own books should be kept. Nothing here is tax advice.

The examples are from the invented business the tests use, Larkspur Piano Service, which starts invoicing on February 1, 2027.

## The idea in one paragraph

An invoice is written as a **draft**, which can change and puts nothing in the books. **Issuing** it makes it final: it takes its number, posts one journal entry, and its PDF is made and stored. From then on it never changes. Money a customer pays is a **payment**, which lowers what they owe; it pays one or several invoices, and what it does not pay is kept as the customer's **credit**, to be applied to a later invoice or refunded. A mistake on an issued invoice is put right by a **void** (it is cancelled as if it had not been issued) or a **credit note** (it owes less). An invoice that will never be paid is **written off**. Every one of these is a new record; nothing already recorded is edited or deleted.

## Setting it up

### The invoicing start date

Settings › Invoicing has the **invoicing start date**, the day from which you invoice in Anvil Books. Until it is set, nothing can be issued, received, refunded, written off or carried in; each of those says "Set the invoicing start date in Settings › Invoicing first." The form offers the books' start date.

- It can't be before the books' start, or on or before the date the books are closed through.
- It must be after every journal entry line on accounts receivable other than the opening entry's. From the start date receivables move only through invoices, credit notes, payments, refunds and write-offs, so a journal entry on receivables dated on or after it is refused: "A journal entry on receivables is dated March 1, 2027. From the invoicing start date receivables move only through invoices, credit notes, payments, refunds and write-offs, so start invoicing after March 1, 2027."
- It can be changed until the first invoice, credit note, payment, refund, write-off or carried-in item exists. After that it is fixed: "Invoicing started on February 1, 2027 and documents exist, so the start date is fixed."

From that date a journal entry can't post to accounts receivable: "Receivables move only through invoices, credit notes, payments, refunds and write-offs. From February 1, 2027 a journal entry can't post to 1200 Accounts receivable: write an invoice for Westbrook Community Choir instead." Before it, and the opening entry, post as before. This keeps receivables and the documents in step: what each customer owes in the ledger is always their open invoices less their credit.

### Carried-in invoices and credits

When you move in from other books, your customers already owe you for invoices written there, and some may hold credit. Enter those on **Carried-in items** (from Settings › Invoicing), one by one:

- **A carried-in invoice:** the customer, its number in your old books (up to 24 characters), its issue and due dates, and the amount still owed on it.
- **A carried-in credit:** the customer, the date, the amount, and an optional note of where it came from. It takes the next number of its own series, CI-0001 onward.

Both are dated before the invoicing start date ("Invoicing starts on February 1, 2027: a carried-in invoice is from before it, so date it January 31, 2027 or earlier."). **They post nothing**: your opening balances or earlier journal entries already hold them on receivables. A carried-in invoice takes payments, credit and a write-off, ages like any invoice, and appears on statements; it has no lines, no tax and no PDF, so it takes no credit note and no void. A carried-in credit is used like any credit.

Each old number is carried in once. The same number entered again with the same customer, dates and amount (a form sent twice) gives the first one back; with anything different it is refused: "Invoice 1042 was carried in already, for Hollis Academy of Music, $799.80 owed, issued December 31, 2026. Each old number is carried in once."

**The check.** The page compares, customer by customer, the carried-in invoices less the carried-in credits with what accounts receivable holds for that customer on the day before the start date, and shows the difference for each until it is zero. A difference above zero means receivables hold more than you carried in (an invoice not entered yet); below zero, less. Until every difference is zero, a customer's open invoices and credit will not match what the ledger says they owe.

**A carried-in item can't be changed, deleted or withdrawn.** One entered by mistake is cancelled by its opposite, which posts nothing either: a mistaken carried-in invoice by a carried-in credit for the same amount applied to it, and a mistaken carried-in credit by a carried-in invoice that it is applied to. Both stay in the history. Do not write off a carried-in invoice entered by mistake: a write-off posts, and would take from receivables an amount the ledger never held.

### Numbers

Invoices are numbered INV-0001 onward, credit notes CN-0001 onward and carried-in credits CI-0001 onward, four digits, not started again each year. A number is given only when a document is issued (never to a draft), once, and never reused, so each series has no gaps; a void invoice keeps its number.

Settings › Invoicing shows the next number of each and lets you **move it forward**, to continue the numbers of your old books (Larkspur set it to 1045, after its last old invoice, 1044). It never moves back to or below a number already given: "Invoice numbers are given once and never again: INV-1054 was given on April 2, 2027, so the next number can be 1055 or higher." You never type an invoice's number yourself. The prefixes are fixed.

### Terms and the note

- **Payment terms** for a customer with none of their own: net 30 until you change it. Terms are a whole number of days from 0 (due on receipt) to 365. A customer can have their own; an invoice takes the customer's, or this default, and works out the due date from the issue date. The due date can be changed on the draft, but not to before the issue date.
- **The note on new invoices**: printed on every new invoice (for example how to pay). Each draft starts with it and can change it; an issued invoice keeps the note it was issued with. Statements print it too, as it is on the day they are made.

### Customers

A customer is a contact marked as one. Its name, billing address, email and phone are the contact's. Invoicing adds three things, on the customer's form:

- its own **payment terms** (left empty: the install's default; 0: due on receipt);
- **tax-exempt**, for a customer you charge no sales tax (a school with a certificate, say);
- **the exemption's note**, up to 200 characters, printed on every invoice to that customer ("Exemption certificate on file, January 2027"). A note on a customer not marked tax-exempt is refused: clear the note when the exemption ends.

**Tax-exempt is not for customers only.** Any contact can be marked, so that [an estimate](estimates.md#who-it-is-for) for someone who has bought nothing yet, such as a town hall, shows no sales tax. The page of a contact who is not a customer says under "Sales tax" whether they are tax-exempt or charged, and **Change sales tax** there opens the same form. Leave Customer unticked, and they stay what they are. Payment terms are a customer's only: other terms for anyone else are refused, and nothing on the form is saved. Taking the Customer mark off leaves the exemption as it is.

Every issued invoice keeps its own copy of the customer's billing name, address, email, exemption and note, so a later change of the customer changes no issued invoice.

**Retiring a customer.** A retired customer takes no new invoice ("Westbrook Community Choir is retired, so it takes no new invoice. Restore the customer first."), and stays on every report. It can still pay, have credit applied and be refunded, so what is open can be settled. A customer who owes something or holds credit isn't retired: The refusal starts "Hollis Academy of Music wasn't retired.", says what the customer owes on the date and on which invoices, and the credit it holds, and ends with what to do, such as "Apply its credit or refund it, record its payments, or write off what can't be collected, then retire it."

### Items

Items are what you sell, saved so a line is filled in one choice: a name (up to 120 characters), a description, a unit price ($0.00 for an item priced each time, typed on the line), the income account it is sold to, and whether it is taxable. Choosing an item on a line copies all of that into the line, which keeps its own copy: changing, retiring or deleting an item never changes an invoice. A unit price is $0.00 or more (a discount is a line typed with a minus price, not an item). An item named on a draft or a document can't be deleted ("The item is on a draft or an invoice, so it can't be deleted. Retire it instead."); a retired item is no longer offered and can be brought back.

## Invoices

### The draft

A new invoice is a draft: the customer, the issue date (today unless you change it), the terms and due date, the lines, the note printed on the invoice and a private memo that is not printed. Each line has an item (optional), a description, a quantity, a unit price, an income account and Taxable. A long description goes on to further lines as you see it, and is one text: a line break typed in it becomes a space. A draft can also be copied from an [estimate](estimates.md#to-an-invoice): its page then names the estimate, and the invoice never does.

- A quantity is above zero, with at most 10 digits before the point and 4 after (2.25 hours). A unit price is in cents and may be below zero, for a discount.
- Each line's amount is its quantity times its unit price, rounded to the cent, half away from zero: 2.25 × $86.67 = $195.0075, so $195.01. The sales tax is worked out once for the whole invoice: see [sales tax](sales-tax.md#how-the-tax-is-worked-out).
- The totals on the page are worked out by Anvil Books when the draft is saved ("Update totals"), never by the browser.
- A draft may be incomplete, and may be dated in closed books; only issuing refuses that. It has no number and posts nothing.
- A draft opened in two tabs is caught: the second save says the draft was changed somewhere else, and nothing it sent is saved.
- **Preview PDF** shows the invoice as it would print, marked "Draft, not issued" on every page. It is made when asked and not stored.
- **Discard draft** deletes the draft; the history keeps a line that it existed.
- At most 200 lines; a line or a total is at most $999,999,999,999.99.

### Issuing

**Issue** asks first, naming the number it will take, and says that an issued invoice can't be changed. Then, all at once or not at all:

1. the draft is checked: a customer who is not retired, at least one line, no line of $0.00, each line's account an income account in the chart and not retired, quantities above zero, a total above $0.00, taxable lines not adding up to less than zero, a rate in force on the issue date when a line is taxable for a customer who is not exempt, a due date on or after the issue date, and an issue date after the date the books are closed through, not before the books' start and not before the invoicing start date;
2. the next number is taken;
3. the invoice is written with copies of everything that must not change later: the customer's billing details and exemption, the business's name, address, phone and email, the sales tax rate in force on the issue date, every line and total;
4. the entry is posted (below);
5. the PDF is made from the issued invoice and stored.

If anything fails, nothing is written and no number is used. "The invoice's PDF could not be made, so the invoice was not issued and no number was used." Pressing Issue twice (a double click, a page sent again) issues once: "This draft was issued already, as INV-1045. Nothing new was issued and no number was used."

### What issuing posts

One journal entry, dated the issue date, numbered in the journal's own series (J-0112, say) and shown beside the invoice's number ("J-0112 · Invoice INV-1045"):

| Line | Amount |
|---|---|
| Accounts receivable, naming the customer | debit: the invoice's total |
| Each income account on the lines | credit: its lines added up (an account whose lines add up to zero gets no line) |
| Sales tax payable | credit: the tax, when there is any |

For INV-1045 (two tunings at $165.00, and key bushings for $37.35, taxable at 8%): receivables up $370.34 for Westbrook Community Choir, 4010 up $330.00, 4030 up $37.35 and 2200 Sales tax payable up $2.99. A discount line nets into its own income account.

### An issued invoice never changes

An issued invoice, its lines, its entry and its stored PDF are never changed and never deleted, by any page, command or update. That is what makes an invoice you sent and the books you keep agree years later. To put something right:

- **A mistake** (the wrong customer, a price typed wrong, an invoice issued twice): **void** it. **Void and copy to a new draft** voids it and opens a new draft with the same customer and lines, ready to correct and issue under a new number; the copy is dated today and works its due date out again from the terms. The draft is made with the void and never after it: for an invoice that is void already, make a new invoice, or, if it came from an estimate, copy the estimate's lines again.
- **A change after the fact** (a part returned, a price lowered, part of the work not done): a **credit note** on the invoice.

### Copy message

Anvil Books sends no email. An issued invoice's page has **Download PDF**, **Print** and **Copy message**, which shows a subject and a short message to paste into your own email, with the PDF you attach yourself:

> Invoice INV-1045 from Larkspur Piano Service
>
> Hello,
>
> Here is invoice INV-1045 for $370.34, due March 5, 2027. The PDF is attached.

followed by the invoice's own note and the name of the person who issued it and the business's name. It is made from the invoice's own copies, so a later change of the business's name or the default note leaves it as it was. A carried-in invoice has no PDF and no message.

## Getting paid

### Payments

**Record a payment**: the customer, the date received, the amount, the method (check, cash, card, bank transfer or other: a label only, nothing is charged), a reference such as a check number, the account it went into (a bank-type account, which can be a cash box kept as one) and a memo. The customer's open invoices are listed, the oldest due first, and the amount is filled into them oldest first; every amount can be typed over.

- A payment can pay several invoices, part of one, or more than is owed. Nothing is applied to an invoice beyond its open balance, and the amounts applied add up to no more than the payment.
- **What is left over is kept as the customer's credit only when you tick "Keep $X as credit"**, so a mistyped extra zero never becomes credit nobody meant: "The payment is $175.00 more than the invoices it applies to. Tick "Keep $175.00 as credit", or change the amounts."
- A customer who owes nothing can pay ahead: the whole payment is kept as credit.

**It posts** one entry dated the payment's date: the bank-type account up by the amount, accounts receivable down by it for the customer. Applying it to invoices posts nothing more: the payment lowered what the customer owes when it came in, whatever it pays.

A payment's page lists what it paid, the credit it left and any refund drawn from it, and offers **Download receipt** and **Print receipt**. A receipt is made from the payment as recorded, when you ask; it is not stored, says the day it was made ("Made on ...") and may look different after a change of logo.

### Credit

A customer's **credit** is money received or credited and not yet applied to an invoice: a payment kept as credit, the part of a credit note larger than what was owed, what a void released, a carried-in credit. In the ledger it is a balance below zero on that customer's receivables, so a customer with credit and no open invoice owes less than nothing.

- **Apply credit** (from the customer's page or an invoice's) applies it to chosen open invoices, on a date. Nothing posts. The oldest credit is used first: by its date, then the one recorded first; Anvil Books records which payment or credit note each amount came from.
- **Refund credit** pays credit back, from a bank-type account: the date, the amount (at most the credit), the method and the reference. It posts accounts receivable up for the customer and the bank down. It cannot refund what is not credit.

Credit is measured on the date of the change **and every later date**: credit that a later refund or application already uses can't be used again on an earlier date. The sentence says how much can be used: "Westbrook Community Choir's credit on March 25, 2027 is $300.00, and only $213.33 can be refunded on that date: the rest is taken by something dated later (credit applied, a refund or a void). A refund can be at most $213.33." The open balance of an invoice is measured the same way.

### Write-offs

**Write off** gives up on the **whole** open balance of one invoice (issued or carried in), on a date, to an expense account (the one with the bad debts role, 6090 Bad debts in the example, unless you choose another expense account), with a reason. You don't type the amount: it is what is open on the date. It posts the expense account up and accounts receivable down for the customer. **The sales tax inside it stays as charged**: nothing goes back to sales tax payable (see [what posts](sales-tax.md#what-posts)).

While a write-off stands, the invoice takes no payment, applied credit, credit note or void. **Undo the write-off** is a reversal of its entry, dated on or after the write-off and in open books, with a reason; from the undo's date the invoice is owed again. A partial write-off is not offered.

## Voids

A void cancels a document by a **reversal** of its entry: a new entry with every line turned around. You date it (today unless you change it): on or after the document's date and after the date the books are closed through. So a document dated in closed books is voided by an entry dated in open books: the closed months keep their figures, and the void counts in the month it is dated. A void needs a reason, asks once before it is recorded, and is final. The voided document keeps its number and its stored PDF, and its page says when it was voided, by which entry ("Reversed by J-0127") and why.

What each void does:

| Void of | What it posts | What it releases |
|---|---|---|
| An invoice | The issue entry turned around: receivables, income and sales tax all back down | Everything paid or credited on it becomes the customer's credit again, dated the void's date. |
| A credit note | Its entry turned around: the customer owes again what it took off | What it applied comes off the invoices it paid, which are owed again. |
| A payment | Its entry turned around: the bank down, receivables back up | What it paid is owed again on those invoices from the void's date; what it left as credit is gone. |
| A refund | Its entry turned around | The credit it paid back is the customer's again from the void's date. |
| A write-off (Undo) | Its entry turned around | The invoice is owed again from the undo's date. |

A void is refused when it would leave something inconsistent; see the table below. Each order is the same: undo or void the later thing first (the write-off before the invoice, the credit note before its invoice, the refund before the payment whose credit it paid back).

A payment recorded by mistake (the wrong customer, the wrong amount) is voided and recorded again. Once a payment or a refund is matched to the bank's line, its void is refused until the match is off, and one on a reconciled statement or from before the bank start is not voided at all while those stand: see [why a void is refused once the bank has it](accounting.md#why-a-void-is-refused-once-the-bank-has-it). A check the bank returned is another matter: it is recorded [from the bank's own line](accounting.md#a-payment-the-bank-returned), which voids the payment on the bank's date. A carried-in item has no entry and can't be voided (see [carried-in items](#carried-in-invoices-and-credits)).

## Credit notes

A **credit note** lowers what is owed on one issued invoice that is not void, for a change after the fact. It has no draft: it is written in one form (the date, a reason printed on it, and lines as an invoice's) and issued at once, after one question naming its number. It takes the invoice's customer, exemption and sales tax rate (the rate the invoice was issued at, whatever the rate is now).

- Its total, with the invoice's other credit notes, can be at most the invoice's total.
- Its tax is its taxable lines at the invoice's rate, worked out once and rounded half away from zero, never more than the invoice's tax not yet credited; and when it takes all of the invoice's taxable amount not yet credited, its tax is exactly the tax not yet credited ("Tax capped"), so a full credit gives back the exact tax charged.
- It is dated on or after the invoice and in open books.
- **It posts** each income account down by its lines, sales tax payable down by its tax, and accounts receivable down by its total for the customer.
- It is applied to its invoice at once, up to the invoice's open balance; anything over is the customer's credit.
- Its PDF is made and stored as an invoice's is.

CN-0001 in the example: a part ($23.80, taxable) returned on INV-1047, tax at the invoice's 8% $1.90, total $25.70, applied to INV-1047.

## Reading what is owed

- **Open balance:** an invoice's total less everything applied to it (payments, credit, credit notes, a write-off) on a date; nothing is owed on a void invoice from its void's date.
- **Status** is worked out, never stored: Draft, Open, Part paid, Overdue, Paid, Written off, Void.
- **Overdue** means past the due date with something open. An invoice due today is not overdue; it is overdue from the next day.
- **Aging** (Sales › Receivables, on any date): each customer's open balances by days past due (current, 1 to 30, 31 to 60, 61 to 90, over 90), their credit as its own column, and the total, which equals accounts receivable on that date; the page says so, or names the difference. Download CSV gives it as a file.
- **A customer's page** shows what they owe, how much of it is overdue, their credit and their oldest due date, with what can be done next. Their [estimates](estimates.md) are listed apart, and count in none of these.
- **A statement** (from the customer's page): one customer and two dates, with the balance before, every invoice, payment, credit note, refund, write-off and void between them with the balance after each, and the balance at the end; a balance in brackets is credit the customer holds. The PDF carries your business's name, address, phone and email as they are today, and the note of Settings › Invoicing (how to pay you) in a box at the end, when there is one. It is made as a PDF when you ask, not stored, and says the day it was made.
- **Home**, once invoicing is in use, says what is owed to you, how much of it is overdue and any credits taken off, puts the invoices overdue under To do, and lists the five most overdue.

## The stored PDF

Each issued invoice and credit note has its PDF made once, when it is issued, and stored in the **documents** store, a folder of the [data folder](configuration.md#the-data-folder) where each file is named by the SHA-256 of its bytes. The document keeps that SHA-256. **Download PDF** and **Print** send the stored file after checking its bytes against it.

**It is never made again**: no page, command or update draws an issued document a second time. So a later change of logo, address, phone, email or layout changes only documents issued after it, and the PDF you sent is the PDF you have. Statements and receipts are different: they are made when asked and not stored.

**Your phone and email** are printed under the address on invoices, credit notes, [estimates](estimates.md) and statements, the phone first, each only if you gave one in Settings › Branding. An invoice, a credit note or an estimate keeps what there was on the day it was issued; those issued before the two existed have neither. A receipt for a payment has the name and the address only. The message to copy does not name them.

**"Missing or changed."** If the stored file is gone, or its bytes no longer match the SHA-256 kept at issue (after a restore from an incomplete backup, or a file changed outside Anvil Books), the document's page says "The stored PDF of INV-1045 is missing or has changed." and Download and Print are off. Anvil Books does not make a new one, because a new one would not be the document you sent. Put the file back from a backup (see [backup and restore](backup-restore.md#putting-back-one-file-from-a-backup)).

**Checking every document.** Choose **Check stored documents and files** in Settings › About, which says what it found in plain words and keeps the result in the [history](history.md). Or, on the command line, from the install's folder:

```
php artisan anvil:documents:check
```

It reads every issued invoice and credit note, checks that its stored PDF is there and matches its SHA-256, and that its totals are what its lines add up to by the rules above. It only reads, so it is safe at any time. A pass is one line starting with `PASS:` (exit 0); receipts kept with expenses, when there are any, have a line of their own. Each fault is a line such as `FAULT (pdf_missing): INV-1045: its stored PDF is missing from the documents store.` (the others are `pdf_changed`, `totals_differ` and `line_amount_differs`), then a line starting with `FAIL:` (exit 1). Carried-in items have no PDF and are not counted.

## What Anvil Books refuses, and what to do

Every refusal writes nothing, keeps what you typed, names every reason at once, tied to its field where there is one, and says what to do. The same form sent twice records once: "This form was sent already." The words below are the app's own; a page may name the line, the invoice or the date.

| When | What you see | What to do |
|---|---|---|
| Anything before the invoicing start date is set | "Set the invoicing start date in Settings › Invoicing first." (Issuing says "Invoicing has no start date yet, so no invoice can be issued. Set it in Settings, Invoicing.") | Set it. |
| A document dated in closed books | "The books are closed through March 31, 2027, so a payment can't be dated March 30, 2027. Date it after March 31, 2027." (each form in its own words) | Date it after, or reopen the books (Close the books), with a reason. |
| A document dated before the invoicing start date | "Invoicing starts on February 1, 2027. Date it on or after that." | Before that date it belongs in the opening balances or a carried-in item. |
| Issuing a draft with no customer | "Choose the customer." | Choose one. |
| A retired customer on a new invoice | "Westbrook Community Choir is retired, so it takes no new invoice. Restore the customer first." | Restore the customer on the contact's page. |
| No lines | "The invoice has no lines. Add at least one." | |
| A line of $0.00, or with no price | "Line 2 is $0.00. Give it a quantity and a price, or remove it." | |
| A quantity of zero or below, or one that can't be read | "Line 2's quantity must be above zero." / "A quantity is a number with at most 10 digits before the point and 4 after." | |
| A line on an account that is not income | "Choose an income account that is in the chart and not retired." | |
| A total of $0.00 or less (a discount as large as the work) | "The invoice's total is $0.00 or less. An invoice asks for more than nothing." | Change the lines, or discard the draft. |
| Taxable lines adding up to less than zero | "The taxable lines add up to less than zero." | Make a taxable discount no larger than the taxable lines, or mark it not taxable. |
| A taxable line and no rate in force on the issue date | "A line is taxable and no sales tax rate is in force on February 3, 2027. Add the rate under Sales › Sales tax, or mark the line not taxable." | Add the rate from its start date, or untick Taxable. |
| A due date before the issue date | "The due date, February 1, 2027, is before the issue date, February 3, 2027." | |
| No account holds the receivables, or the sales tax payable, role | "No account holds the receivables role, so the invoice has nowhere to post what is owed." | Give the role to an account in Accounts. |
| The draft changed in another tab | The page says the draft was changed somewhere else; nothing sent was saved. | Look at it as it is now, and change it again. |
| The PDF can't be made | "The invoice's PDF could not be made, so the invoice was not issued and no number was used." | Try again; if it goes on, the person who runs the install should look at the application log. |
| A payment's leftover without the tick | "The payment is $175.00 more than the invoices it applies to. Tick "Keep $175.00 as credit", or change the amounts." | Tick it, or apply more. |
| More applied than a payment | "The amounts applied add up to $1,100.00, $100.00 more than the payment of $1,000.00." | |
| More applied than an invoice's open balance | "INV-1047's open balance is $195.01 on March 8, 2027 or later: credit note CN-0001 lowered it on March 5, 2027. $220.71 is $25.70 more." | Apply at most the open balance; keep the rest as credit. |
| Applied before an invoice's date | "INV-1052 is dated March 20, 2027: nothing can be applied to it before that." | |
| An account for money that is not bank-type | "Choose a bank-type account: the money goes into or comes out of a bank account or a cash box kept as one." | Mark the account's subtype bank, or choose another. |
| Applying or refunding more credit than there is | "Pinecrest Senior Living's credit on February 21, 2027 is $105.00. The amounts applied add up to $106.00, $1.00 more than that." / "Westbrook Community Choir has no credit on April 30, 2027." | Apply or refund at most the credit; for credit taken by something dated later, date it later or change that first. |
| Apply credit for a customer with nothing open | "Apply credit needs an open invoice: Westbrook Community Choir has none." | Keep the credit, or refund it. |
| A credit note larger than the invoice | "Its total, $260.01, is more than INV-1047's total, $220.71. A credit note, with any earlier ones on the invoice, can be at most the invoice's total." | |
| A credit note dated before its invoice | "INV-1047 is dated February 12, 2027. Date the credit note on or after it." | |
| A credit note on a carried-in invoice | "1042 is a carried-in invoice: it has no lines or entry in Anvil Books, so it takes no credit note. Apply credit to it, or write it off." | |
| Anything on a void invoice | "INV-1048 was voided on March 16, 2027, so nothing can be applied to it." | Use the corrected invoice. |
| A payment, credit, credit note or void on an invoice with a write-off standing | "A write-off of INV-1053 stands (April 28, 2027). Undo the write-off first." | Undo the write-off. |
| Voiding an invoice a credit note names | "Credit note CN-0001 names INV-1047. Void the credit note first, then void the invoice." | |
| Voiding a payment that is in a bank deposit | "Payment 15 is in deposit 1, which stands. Void the deposit first, then void the payment." | |
| Voiding a payment or a refund that is matched to the bank's line | "This is matched to the bank's line of August 20, 2027. Take the match off first." | Take the match off, or, if the bank returned the payment, record that from the bank's line. |
| Voiding a payment or a refund that is on a reconciled statement | "This is on the statement reconciled through August 31, 2027. It cannot be voided." | See [why](accounting.md#why-a-void-is-refused-once-the-bank-has-it). |
| A void that would leave credit below zero | "Voiding it would leave Westbrook Community Choir's credit at −$600.00: $600.00 of it was refunded on March 24, 2027 (refund 1, J-0131). Void the refund first." | Void what used the credit first: the refund, or the invoice it was applied to. |
| A void dated before the document, or before something applied to or from it | "INV-1047 is dated February 12, 2027. Date the void on or after it." / "Something applied to or from INV-1047 is dated March 8, 2027. Date the void on or after it." | |
| Voiding a document twice | "It is void already; a document is voided once." | |
| "Void and copy to a new draft" of an invoice that is void already, from an old window or a form sent again once its draft was discarded | "INV-1048 was voided already, on March 16, 2027 by J-0127, so no copy of it was made." | Make a new invoice instead, or, if it came from an estimate, copy the estimate's lines again. |
| Voiding a carried-in item | "1042 was carried in: it has no entry in Anvil Books, so there is nothing to void." | See [carried-in items](#carried-in-invoices-and-credits). |
| No reason for a void, credit note or write-off | "Give the reason for the void." | |
| Writing off an invoice with nothing open | "INV-1047's open balance is $0.00 on April 30, 2027 or later: there is nothing to write off." | |
| A write-off dated before the invoice or its last payment | "Something was applied to INV-1046 on April 29, 2027. Date the write-off on or after it." (for a write-off dated April 28) | |
| A write-off to an account that is not an expense | "Choose an expense account that is in the chart and not retired." | |
| Reversing an invoicing document's entry from the journal | "The entry was posted by a document, so it is corrected from the document: void it there." | Void (or undo) the document. |
| A journal entry on receivables from the start date | "Receivables move only through invoices, credit notes, payments, refunds and write-offs. From February 1, 2027 a journal entry can't post to 1200 Accounts receivable: write an invoice for Westbrook Community Choir instead." | Use the document that fits. |
| Moving a next number back | "Invoice numbers are given once and never again: INV-1054 was given on April 2, 2027, so the next number can be 1055 or higher." | |
| Changing the start date once documents exist | "Invoicing started on February 1, 2027 and documents exist, so the start date is fixed." | |
| A carried-in item on or after the start date, or an old number twice | See [carried-in items](#carried-in-invoices-and-credits). | |
| Changing or removing a sales tax rate an invoice used | "An invoice was issued at the rate in force on that date, so it can't change. Add a new rate from a later date instead." | |
| Retiring a customer who owes or holds credit | See [customers](#customers). | |
| Deleting an item a draft or invoice names | "The item is on a draft or an invoice, so it can't be deleted. Retire it instead." | |

## What invoicing does not do

- **No email.** Nothing is sent from Anvil Books; Copy message gives you text to paste into your own email, and you attach the PDF. No reminders, no "sent" record.
- **No invoice issued by itself.** For one that comes round, a [schedule](recurring.md) makes the draft when you ask it to; you issue it.
- **No reminders, late fees or interest, online payment links, card processing, or a portal for customers.**
- **No partial write-offs**, a returned (bounced) payment is [recorded from the bank's line](accounting.md#a-payment-the-bank-returned), or voided when the account has no bank start; no card processor fees or payouts.
- **No deposits under Sales:** a payment can be received into undeposited funds, and its page then says that it waits, or which deposit it was paid in with. Paying several in together is under [Bank](accounting.md#undeposited-funds-and-deposits), and so is [matching](accounting.md#matching) to a bank statement.
- **No cash-basis report.** The records needed for one are kept (what paid which invoice, and when); the report is not built.
- **One currency**, one invoice layout (with your logo and accent), US Letter paper only. No custom layouts, attachments on invoices, time tracking or projects.
- **One owner.** No separate roles for sales or payments.
- **No CSV import of open items**: carried-in items are entered one by one.
- **No withdrawing a carried-in item**, and no editing of anything issued.
- **Sales tax** is minimal; see [what Anvil Books does not do about sales tax](sales-tax.md#what-anvil-books-does-not-do).
- Settings › About shows the last run of its own button, "Check stored documents and files", and not of the command `anvil:documents:check`, which keeps nothing.

## For whoever runs the install

- Issued invoices, credit notes, payments, refunds, write-offs, voids and applications are kept in tables that are never updated or deleted. The models refuse it, a check script refuses code that would do it, and on MySQL and MariaDB the optional guard pack refuses it in the database too (see [databases](databases.md#guard-packs)).
- The stored PDFs are in the `documents` folder of the data folder, up to 10 MB each. They are part of every backup and export: [backup and restore](backup-restore.md#checking-the-documents-after-a-restore) says what to check after a restore.
- `php artisan anvil:documents:check` and `php artisan anvil:ledger:check` only read; run both after a restore or an import, and whenever you want to know the books are whole.

## See also

[Accounting](accounting.md#sales) (each Sales page), [sales tax](sales-tax.md), [expenses](expenses.md), [backup and restore](backup-restore.md), [databases](databases.md#invoicings-tables).
