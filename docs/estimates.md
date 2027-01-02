# Estimates

Status: built, unreleased. Everything on this page has been tested on SQLite only: nothing of estimates has run on MySQL or MariaDB yet (see [databases](databases.md#estimates-tables)).

This page is for the owner of a small business who keeps the books and is not an accountant. It says what an estimate is in Anvil Books and what it is not, how to write, issue and send one, what to record when the customer answers, how to change an offer, how it becomes an invoice, what is refused, and what estimates do not do. It is not accounting advice: ask your accountant how your own books should be kept.

The examples are from the invented business the tests use, Larkspur Piano Service.

## The idea in one paragraph

An **estimate** is an offer: what the work would cost, for whom, and until when the offer stands. It looks like an invoice and is worked out like one, but **it is not in your books.** Nobody owes anything because of it, so it posts no entry, and no report changes when one is written, issued, answered or replaced, or when its lines are copied to an invoice draft. Your books change when you issue an invoice, and by exactly what that invoice says.

## Where it is

**Sales › Estimates** lists your drafts and every issued estimate, newest first. Each line has the number, who it is for, the date, the day it is good until, the total, [what it reads](#what-it-reads), and **"Left, before tax"**: [what of it is not invoiced yet](#what-is-left), or "None" when it can't be invoiced because it was declined, withdrawn or replaced. You can filter the list by status, by contact and by date. Click a draft to go on with it.

**A customer's page** lists that customer's estimates too, the latest 20, in a list of their own. They are in no figure on that page and not on the customer's statement, because nothing is owed on an offer. **New estimate** there opens the form with the customer chosen. A contact who is not a customer yet has no such page: choose them in the list's filter.

## Who it is for

An estimate is for a contact. **The contact need not be a customer.** Someone who asks what a job would cost has bought nothing yet, so a contact may be left neither a customer nor a vendor. They are in the list of contacts, and are not offered where a customer or a vendor is chosen, until you mark them one. Writing or issuing an estimate does not make anyone a customer.

A retired contact gets no new estimate.

The form lists your customers first, and then the others under **Not customers yet**. For someone who is not in the list, the form links to **Add a contact**: add them there first, then choose them here. (Sales › Customers › Add a customer always makes a customer.)

**If they are tax-exempt,** a town hall for example, mark them so before you issue the estimate. On the page of a contact who is not a customer, **Change sales tax** opens a form with the Tax-exempt box and a note of up to 200 characters. It does not make them a customer, and the mark stays when they become one. For a customer the button is **Change terms and tax**.

## A draft

**New estimate,** on the list, opens the form. A draft may be unfinished. It has a contact, a date (today's, unless you give another), an optional date it is **good until**, an introduction above the lines, the lines, and notes and terms below them. The lines are an invoice's: an item or a description, a quantity, a price, an income account and whether the line is taxable. Nothing but the date is filled in for you: no good-until date, and not the note your invoices start with.

- **Save draft** keeps what is there. **Update totals** works the figures out again, and saves too.
- **Preview PDF** shows the estimate as it would look, marked "Draft, not issued". It is not kept.
- A long description goes on to further lines as you see it. It is one text: a line break typed in it becomes a space.
- A form sent twice makes one draft.
- A page opened before the draft was changed elsewhere can't save over that change.
- **Discard draft** throws away a draft that is not issued. The history keeps what it was.

## Issuing it

**Issue** saves the draft and then asks. The page says the number the estimate will take, who it is for and the total. Nothing is issued until you press the button there, **Issue as EST-0001**.

Issuing gives the estimate its number and its PDF, and from then on it never changes. A changed offer is [a new estimate](#replacing-it).

- **The number** is the next of its own series, `EST-0001`, and is taken when the estimate is issued. A draft has none. A number is never used twice, and a refusal uses none.
- **The same draft issued twice** gives the first estimate again.
- **The figures** are an invoice's: each line rounded to the cent, and sales tax worked out once on the taxable lines together. An invoice of the same lines, for the same customer and with the same date, comes to the same cent.
- **The sales tax rate is the one in force on the estimate's own date,** not on the day you issue it. EST-0006 is dated February 28, 2028 and was issued on March 7, when the rate had gone up from 8.25% to 8.5%: it shows 8.25%. An invoice for the work will use the rate on the invoice's own date, and the PDF says so.
- **A tax-exempt contact,** customer or not, is shown no sales tax. The PDF says "Tax-exempt customer." and gives the note.
- **Closed books don't matter to it.** An estimate may be dated in a closed month, or before invoicing started, because nothing is posted.

It keeps its own copy of the contact's name, address, email and exemption and of your business's name, address, phone and email, as they are on the day it is issued.

### What an issue is refused for

Nothing is issued and no number is used, and all the reasons are given at once. The draft is saved, so nothing you typed is lost.

| What | What it says | What to do |
|---|---|---|
| Nobody is chosen | "Choose who the estimate is for." | |
| The contact is retired | "Fennimore Dance Studio is retired, so it takes no new estimate. Restore the contact first." | |
| No date | "The estimate needs a date." | |
| Good until a day before its own date | "The good-until date, March 30, 2028, is before the estimate's date, March 31, 2028." | Give a later one, or leave it empty. The same day is allowed. |
| No lines | "The estimate has no lines. Add at least one." | |
| A line without words | "Line 1 needs a description." | |
| A quantity of zero or less | "Line 1's quantity must be above zero." | For a discount, give the price a minus sign. |
| A line without a price | "Line 1 has no unit price." | Give it one, or remove the line. |
| An account that is retired, or not an income account | "Line 1 names 4090 Rentals. Choose an income account that is not retired." | |
| A taxable discount larger than what is taxable | "The taxable lines add up to less than zero." | Correct the lines. |
| A taxable line, and no sales tax rate on the estimate's date | "Line 1 is taxable, and no sales tax rate is in force on December 31, 2025. Add the rate under Sales, Sales tax, or untick Taxable on line 1." | |
| A total of nothing or less | "The total is $0.00. An estimate must be for more than $0.00: change or remove the "Tuning" line, or discard the draft." | |
| The estimate it is to replace was replaced already | "EST-0001 was replaced by EST-0002 already. To change the offer again, replace EST-0002." | Discard this draft. |
| A line of the estimate it is to replace is invoiced | "A line of EST-0002 is on INV-1064, so it is not replaced. For more work, write a new estimate." | |
| It was changed in another window since you opened it | "This draft was changed in another tab or window. Nothing you sent was saved." | Look at it as it is now. |
| The PDF can't be made | "The estimate's PDF could not be made, so the estimate was not issued and no number was used." | Try again. If it goes on, ask whoever runs the install. |

An estimate that replaces another is for the same contact, so its draft is not saved for anyone else.

## An estimate's page

Click a number in the list to open the estimate. Its page shows the offer as it was issued, every answer recorded, each line with the invoice it is on, what is invoiced and left, and what can happen next: **Record an answer**, **Make an invoice** and **Replace**. Where one can't be done, the page says why. A replaced estimate offers none of them and names the newer one.

### The PDF

It is made once, when the estimate is issued, and kept. **Download PDF** and **Print** give that stored file, checked against the checksum the estimate keeps, and it is never made again. If the file is missing or was changed, the page says "The stored PDF of EST-0001 is missing or has changed." and offers no download: put the file back from a backup.

It is headed "Estimate", with the number, who it is for, the date, the good-until date when there is one, the introduction, the lines, the total, the notes and the terms. When a line is charged sales tax it says: "An invoice for this work uses the sales tax rate on the invoice's own date." It says nothing of an amount due or a due date, because nothing is owed.

### Sending it

**Anvil Books sends nothing.** Download the PDF and attach it to an email of your own. **Copy message** has a subject and a text ready for it, with the number, the total and the day the offer is good until.

## The answer

When the customer answers, you record it with **Record an answer** on the estimate's page. Choose **accepted**, **declined**, or **withdrawn** when you take the offer back; give the date it came, and a note if you like, such as "By phone"; and press **Record the answer**. It is recorded at once, with no question first, since a later answer can put it right. Nothing goes into the books, and the customer is not told.

- **A later answer can be recorded over an earlier one.** The one recorded last counts, whatever date it has. The earlier ones are kept.
- **An offer that ran out can still be accepted.** EST-0005 was good until March 3, 2028, and the dance studio said yes on March 9.
- **The same form sent twice** records one answer.
- **Closed books don't matter to it,** since nothing is posted.

### What an answer is refused for

| What | What it says | What to do |
|---|---|---|
| A date before the estimate's own | "The answer's date, March 19, 2028, is before the date of EST-0007, March 20, 2028." | Give the day it came. The estimate's own date is allowed. |
| No date | "The answer needs a date." | |
| No answer chosen | "Choose the answer: accepted, declined or withdrawn." | |
| A long note | "The note is at most 500 characters." | |
| The estimate was replaced | "EST-0001 was replaced by EST-0002, so it takes no answer. Record the answer on EST-0002." | |

A date after today is not refused, and the answer counts from the moment it is recorded.

## Replacing it

An issued estimate never changes, so a changed offer is a new estimate that names the old one. **Replace,** on the old one's page, starts its draft and opens the form. The draft starts with what the old one says: who it is for, the introduction, the lines, the notes and the terms. The date is today's, and the good-until date is empty.

- **The old estimate reads replaced from the moment the new one is issued,** not when its draft is made. Until then the old offer stands and can be answered. If you discard the draft, nothing has changed.
- **An estimate is replaced once.** To change the offer again, replace the newer one.
- **It is for the same contact.** An offer to someone else is a new estimate of its own.
- **An answered estimate can be replaced,** whatever the answer was, and so can one that ran out.
- **One with a line on an invoice or an invoice draft can't be.** For more work, write a new estimate. Once that draft is discarded, or that invoice is void, it can be replaced again.
- A replaced estimate takes no answer and is not copied to an invoice. It keeps its number and its PDF.

EST-0001, for 1,026.40, was too dear for Pinecrest. EST-0002, with cheaper parts, for 983.10, replaced it on February 7, 2028.

## What it reads

An estimate reads one of six words. The word is worked out each time and never stored. The first of these that fits is the one:

| It reads | When |
|---|---|
| Replaced | A newer estimate took its place. Its number is given |
| Accepted, Declined or Withdrawn | That is the answer recorded last |
| Out of date | It has no answer, and its good-until date has passed. The offer stands on that day itself, and is out of date from the next |
| Open | None of these. Without a good-until date an estimate never runs out |

## To an invoice

When the work is done, or a part of it, you copy the estimate to an **invoice draft**: the whole of it, or the lines you choose. **Make an invoice,** on the estimate's page, lists its lines. Every line that is not invoiced yet is ticked for you, and a line that is says where it is. Take the tick off what you don't want yet, and choose **Make the invoice draft**. The draft opens, a draft like any other: you can change it or discard it, and nothing is in your books until you [issue it](invoicing.md#invoices).

- **The draft's page says which estimate it was copied from,** with a link, and so does the question before you issue it. Only you see that. The invoice, its page and its PDF never name the estimate.
- **The draft is dated today,** and starts with the note your invoices start with. Each line has the item, description, quantity, price, account and taxable choice it has on the estimate. The estimate's introduction, notes and terms are not copied.
- **Sales tax is worked out again,** at the rate in force on the invoice's own date.
- **An estimate that is open, accepted or out of date can be copied.** One that was declined or withdrawn can't, until you record a new answer, and a replaced one can't at all.
- **The same form sent twice** gives the first draft again.

### What counts as invoiced

A line counts as invoiced **from the moment it is copied to a draft,** so that nobody invoices it a second time while the first draft waits. It stops counting when that draft is discarded, or when the invoice it became is void: then the line is left again.

- **It counts whole, at the estimate's own amount.** The estimate for the dance studio, EST-0005, has labor of 173.34. The invoice charges 130.01, because the work took less time. The line is invoiced all the same, and nothing of it is left.
- **It counts whatever you do to the line in the draft,** also when you take it off the draft or put another in its place. To leave a line for later, discard the draft and copy the others.
- **"Void and copy to a new draft" keeps it.** The new draft is the corrected invoice, so the line is on that one. Discard that draft, and the line is left: copy it from the estimate again. A "Void and copy" sent again then, from an old window, is refused.

### Taking a line again

A line that is invoiced already is refused, so that no line is invoiced twice by mistake. When you mean it, such as the same parts for a third piano, you tick **"Take a line again that is invoiced already".** The page has that tick only when a line is invoiced already. The line then shows on both invoices, and **counts once** in what is invoiced of the estimate.

### What is left

**The rest** is the estimate's total before tax, less the lines that count as invoiced. What is only on invoice drafts is said apart. EST-0002, for 960.00 before tax, was invoiced in two parts: on February 11, 2028 the parts, 280.00, were on INV-1062 and 680.00 was left; on February 25 the labor was invoiced too and nothing was left.

The rest is a figure to plan with. It is nothing that anyone owes, and it is in no report. When a discount is all that is left, it is below zero and stands in brackets.

### A new contact becomes a customer

An estimate can be for someone who is [not a customer yet](#who-it-is-for). **Issuing the first invoice copied from it makes them one,** and the history says by which invoice. The draft's page and the question before you issue it both say that it will. The copy alone does not, and neither does changing the draft. When the invoice is refused, they stay what they were. A void later does not take it back.

This is only for an invoice copied from an estimate of theirs. An invoice you write by hand for someone who is not a customer is refused, as before: mark the contact a customer first.

### What a copy is refused for

Nothing is written, and all the reasons are given at once.

| What | What it says | What to do |
|---|---|---|
| No line is chosen | "Choose at least one line." | |
| A line that is invoiced already | ""Hammers and dampers, per piano" is on INV-1062 already. Leave it out, or tick "Take a line again that is invoiced already"." | |
| The estimate was declined or withdrawn | "EST-0003 was declined, so it is not copied to an invoice. Record a new answer first." | |
| The estimate was replaced | "EST-0001 was replaced by EST-0002, so it is not copied to an invoice. Make the invoice from EST-0002." | |
| A line that is not the estimate's | "A line chosen is not a line of EST-0007." | Open the page again and choose there. |
| A page open from before, whose draft was discarded | "The invoice draft this form made was discarded. To copy the lines again, open the estimate and choose them there." | |

## What estimates do not do

- **No email,** and no page where a customer accepts. You send the PDF and record the answer yourself.
- **Nothing in the books.** An estimate is in no report, no balance and no statement, and there is no total of what you have on offer.
- **No deposit.** An estimate asks for no money in advance. Record what a customer pays ahead as [a payment kept as credit](invoicing.md#payments).
- **No invoice by itself.** An accepted estimate becomes one only when you copy it and issue the draft.
- **No part of a line.** A line is copied whole; change the amount in the draft.
- **No change to an issued estimate.** Replace it.
- **No reminder** when an offer runs out. The list shows it as out of date.

## Who may do what

**Reading the books** opens the list, every estimate's page and its PDF. To write, issue, answer, replace or copy one, a person needs the permission for **sales**. Both belong to the owner; anyone else who signs in is refused.

## Checking them

"Check stored documents and files" in Settings › About, and the command `php artisan anvil:documents:check`, have a part for estimates. It checks that each one's figures are what its lines add up to, that no number is used twice or left out, that its stored PDF is there and unchanged, and that one issued draft names it. It checks too that each answer belongs to an estimate, is not dated before it and was not recorded after it was replaced, and that an estimate was replaced once at most, by one for the same contact. Of the lines copied to invoices it checks that each is an estimate's, that none is on more drafts and invoices than it was copied times, that no estimate was replaced while a line of it stands on one, and that a contact an invoice made a customer has that invoice. It says nothing while there is no estimate.

## See also

- [Invoicing](invoicing.md) and [sales tax](sales-tax.md)
- [Estimates' tables](databases.md#estimates-tables), for the technical reader
