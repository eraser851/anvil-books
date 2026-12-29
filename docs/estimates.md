# Estimates

Status: built, unreleased. Estimates are under **Sales › Estimates**: you can write one, issue it, download its PDF, record the answer, replace it, and copy it, or some of its lines, to an invoice. All of it has been tested on SQLite only.

This page is for the owner of a small business who keeps the books and is not an accountant. It says what an estimate is in Anvil Books, how to write and issue one, and how it becomes an invoice. It is not accounting advice: ask your accountant how your own books should be kept.

The examples are from the invented business the tests use, Larkspur Piano Service.

## The idea in one paragraph

An **estimate** is an offer: what the work would cost, for whom, and until when the offer stands. It looks like an invoice and is worked out like one, but **it is not in your books.** Nobody owes anything because of it, so it posts no entry, and no report changes when one is written or issued.

## What exists, and what does not

| Part | State |
|---|---|
| A draft: written, changed, previewed, discarded | Built |
| Issuing: the checks, the number, the figures and the PDF, with its download | Built |
| A contact who is neither a customer nor a vendor | Built, on the contact's page too |
| Checking the stored estimates (`php artisan anvil:documents:check`) | Built |
| The answer: accepted, declined, withdrawn | Built |
| Replacing an estimate with a changed one | Built |
| What an estimate reads: open, accepted, out of date and so on | Built |
| Copying an estimate, or some of its lines, to an invoice draft | Built |
| What is invoiced of an estimate, and what is left | Built, in the list and on the estimate's page |
| A new contact becoming a customer with the first invoice | Built. The draft says so before you issue it |
| An estimate's number on the page of the invoice draft made from it | Built. The invoice itself never names the estimate |
| A customer's estimates on the customer's page | Built. A contact who is not a customer yet has no such page: choose them in the list's filter |

Anvil Books does not send an estimate, and nobody can accept one online: you record the answer yourself.

## Where it is

**Sales › Estimates** lists your drafts and every issued estimate, newest first. Each line has the number, who it is for, the date, the day it is good until, the total, [what it reads](#what-it-reads), and **"Left, before tax"**: [what of it is not invoiced yet](#what-is-left), or "None" when it can't be invoiced because it was declined, withdrawn or replaced. You can filter the list by status, by contact and by date.

Click a number to open the estimate. Its page shows the offer as it was issued, the answers recorded, each line with the invoice it is on, and what you can do next: **Record an answer**, **Make an invoice** and **Replace**. A button that doesn't apply is not there, and where that may surprise you the page says why. **Download PDF** and **Print** give the stored file.

**A customer's page** lists that customer's estimates too, the latest 20, in a list of their own. They are in no figure on that page and not on the customer's statement, because nothing is owed on an offer. **New estimate** there opens the form with the customer chosen.

**To send it,** download the PDF and attach it to an email of your own. **Copy message** has a subject and a text ready for it. Anvil Books sends nothing.

## Who it is for

An estimate is for a contact. **The contact need not be a customer.** Someone who asks what a job would cost has bought nothing yet, so a contact may be left neither a customer nor a vendor. They are in the list of contacts, and are not offered where a customer or a vendor is chosen, until you mark them one. Writing or issuing an estimate does not make anyone a customer.

A retired contact gets no new estimate.

The form lists your customers first, and then the others under **Not customers yet**. For someone who is not in the list, the form links to **Add a contact**: add them there first, then choose them here. (Sales › Customers › Add a customer always makes a customer.)

## A draft

**New estimate,** on the list, opens the form. A draft may be unfinished. It has a contact, a date (today's, unless you give another), an optional date it is **good until**, an introduction above the lines, the lines, and notes and terms below them. The lines are an invoice's: an item or a description, a quantity, a price, an income account and whether the line is taxable. Nothing but the date is filled in for you: no good-until date, and not the note your invoices start with.

- **Save draft** keeps what is there, and **Update totals** works the figures out again.
- **Preview PDF** shows the estimate as it would look, marked "Draft, not issued". It is not kept.
- A long description goes on to further lines as you see it. It is one text: a line break typed in it becomes a space.
- A form sent twice makes one draft.
- A page opened before the draft was changed elsewhere can't save over that change.
- A draft that is not issued can be discarded. The history keeps what it was.

## Issuing it

**Issue** first asks: the page says the number the estimate will take, who it is for and the total. Nothing is written until you confirm.

Issuing gives the estimate its number and its PDF, and from then on it never changes. A changed offer is [a new estimate](#replacing-it).

- **The number** is the next of its own series, `EST-0001`, and is taken when the estimate is issued. A draft has none. A number is never used twice, and a refusal uses none.
- **The same draft issued twice** gives the first estimate again.
- **The figures** are an invoice's: each line rounded to the cent, half a cent upward, and sales tax worked out once on the taxable lines together.
- **The sales tax rate is the one in force on the estimate's own date,** not on the day you issue it. EST-0006 is dated February 28, 2028 and was issued on March 7, when the rate had gone up from 8.25% to 8.5%: it shows 8.25%. An invoice for the work will use the rate on the invoice's own date, and the PDF says so.
- **A tax-exempt customer** is shown no sales tax, and the PDF says why.
- **Closed books don't matter to it.** An estimate may be dated in a closed month, or before invoicing started, because nothing is posted.

It keeps its own copy of the contact's name, address and email and of your business's name and address, as they are on the day it is issued.

### What is refused

Nothing is written when an estimate is refused, and all the reasons are given at once.

| What is wrong | What to do |
|---|---|
| Nobody is chosen, or the contact is retired | Choose who it is for, or restore the contact |
| No date | Give it one |
| The good-until date is before the estimate's date | Give a later one, or leave it empty. The same day is allowed |
| No lines, or a line with no description, no quantity or a quantity of zero or less, no price, or an amount of $0.00 | Finish the line, or take it off |
| A line's account is not an income account, or is retired | Choose another |
| The taxable lines come to less than zero together | Correct the lines |
| A line is taxable and no sales tax rate is in force on the estimate's date | Add the rate under Sales › Sales tax, or mark the line not taxable |
| The total is $0.00 or less | An estimate asks for more than nothing |
| The estimate it is to replace was replaced already | Replace the newer one |
| A line of the estimate it is to replace is on an invoice or an invoice draft | Write a new estimate for the further work, or discard the draft first |
| It is to replace an estimate for another contact | Write a new estimate for that contact |
| The draft was changed since you opened it | Look at it as it is now |
| The PDF can't be made | Nothing was issued and no number was used |

## The PDF

It is made once, when the estimate is issued, and kept. When the stored file is missing or was changed, the estimate's page says so and offers no download: put the file back from a backup. What is read later is that file, checked against the checksum the estimate keeps; it is never made again. It is headed "Estimate", with the number, who it is for, the date, the good-until date when there is one, the introduction, the lines, the total, the notes and the terms. When a line is charged sales tax it says: "An invoice for this work uses the sales tax rate on the invoice's own date." It says nothing of an amount due or a due date, because nothing is owed.

## The answer

When the customer answers, you record it with **Record an answer** on the estimate's page: **accepted**, **declined**, or **withdrawn** when you take the offer back. It has the date it came, and a note if you like, such as "By phone". It is recorded at once, with no question first, since a later answer can put it right. Nothing goes into the books, and the customer is not told.

- **A later answer can be recorded over an earlier one.** The one recorded last counts, whatever date it has. The earlier ones are kept.
- **An offer that ran out can still be accepted.** EST-0005 was good until March 3, 2028, and the dance studio said yes on March 9.
- **The same form sent twice** records one answer.
- **Closed books don't matter to it,** since nothing is posted.

Nothing is written when an answer is refused:

| What is wrong | What to do |
|---|---|
| The answer's date is before the estimate's date | Give the day it came. The estimate's own date is allowed |
| No date, or one that is not a date | Give one |
| The answer is none of the three | Choose one |
| The note is longer than 500 characters | Shorten it |
| The estimate was replaced | Record the answer on the newer estimate |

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
- **"Void and copy to a new draft" keeps it.** The new draft is the corrected invoice, so the line is on that one. Discard that draft, and the line is left.

### Taking a line again

A line that is invoiced already is refused, so that no line is invoiced twice by mistake. When you mean it, such as the same parts for a third piano, you tick **"Take a line again that is invoiced already".** The page has that tick only when a line is invoiced already. The line then shows on both invoices, and **counts once** in what is invoiced of the estimate.

### What is left

**The rest** is the estimate's total before tax, less the lines that count as invoiced. What is only on invoice drafts is said apart. EST-0002, for 960.00 before tax, was invoiced in two parts: on February 11, 2028 the parts, 280.00, were on INV-1062 and 680.00 was left; on February 25 the labor was invoiced too and nothing was left.

The rest is a figure to plan with. It is nothing that anyone owes, and it is in no report. It can be read as it stood at the end of any day.

### A new contact becomes a customer

An estimate can be for someone who is [not a customer yet](#who-it-is-for). **Issuing the first invoice copied from it makes them one,** and the history says by which invoice. The draft's page and the question before you issue it both say that it will. The copy alone does not, and neither does changing the draft. When the invoice is refused, they stay what they were. A void later does not take it back.

This is only for an invoice copied from an estimate of theirs. An invoice you write by hand for someone who is not a customer is refused, as before: mark the contact a customer first.

### What a copy is refused for

Nothing is written when a copy is refused, and all the reasons are given at once.

| What is wrong | What to do |
|---|---|
| No line is chosen | Choose at least one |
| A line is on an invoice or an invoice draft already | Leave it out, or tick "Take a line again that is invoiced already" |
| The estimate was declined or withdrawn | Record a new answer first |
| The estimate was replaced | Copy the newer one |
| A line chosen is not one of the estimate's | Choose from the estimate's own lines |
| The form was sent before, and the draft it made was discarded | Open the estimate and choose the lines there again |

## Checking them

`php artisan anvil:documents:check` has a part for estimates. It checks that each one's figures are what its lines add up to, that no number is used twice or left out, that its stored PDF is there and unchanged, and that one issued draft names it. It checks too that each answer belongs to an estimate, is not dated before it and was not recorded after it was replaced, and that an estimate was replaced once at most, by one for the same contact. Of the lines copied to invoices it checks that each is an estimate's, that none is on more drafts and invoices than it was copied times, that no estimate was replaced while a line of it stands on one, and that a contact an invoice made a customer has that invoice. It says nothing while there is no estimate.

## See also

- [Invoicing](invoicing.md) and [sales tax](sales-tax.md)
- [Estimates' tables](databases.md#estimates-tables), for the technical reader
