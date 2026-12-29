# Estimates

Status: being built, unreleased. The tables and the services that write a draft, issue an estimate, keep the answer to it and replace it exist, and have been tested on SQLite only. **There is no page yet, so estimates can't be used:** nothing in the menu, no address, no button. Turning one into invoices is not built.

This page is for the owner of a small business who keeps the books and is not an accountant. It says what an estimate is in Anvil Books and what the part that exists does. It is not accounting advice: ask your accountant how your own books should be kept.

The examples are from the invented business the tests use, Larkspur Piano Service.

## The idea in one paragraph

An **estimate** is an offer: what the work would cost, for whom, and until when the offer stands. It looks like an invoice and is worked out like one, but **it is not in your books.** Nobody owes anything because of it, so it posts no entry, and no report changes when one is written or issued.

## What exists, and what does not

| Part | State |
|---|---|
| A draft: written, changed, discarded | Built, as a service, with no page |
| Issuing: the checks, the number, the figures and the PDF | Built, as a service, with no page |
| A contact who is neither a customer nor a vendor | Built, on the contact's page too |
| Checking the stored estimates (`php artisan anvil:documents:check`) | Built |
| The answer: accepted, declined, withdrawn | Built, as a service, with no page |
| Replacing an estimate with a changed one | Built, as a service, with no page |
| What an estimate reads: open, accepted, out of date and so on | Built, as a service, with no page |
| Turning an estimate, or some of its lines, into an invoice | Not built |
| Pages, and downloading the PDF | Not built |

Anvil Books does not send an estimate, and nobody can accept one online: you record the answer yourself.

## Who it is for

An estimate is for a contact. **The contact need not be a customer.** Someone who asks what a job would cost has bought nothing yet, so a contact may be left neither a customer nor a vendor. They are in the list of contacts, and are not offered where a customer or a vendor is chosen, until you mark them one. Writing or issuing an estimate does not make anyone a customer.

A retired contact gets no new estimate.

## A draft

A draft may be unfinished. It has a contact, a date (today's, unless you give another), an optional date it is **good until**, an introduction above the lines, the lines, and notes and terms below them. The lines are an invoice's: an item or a description, a quantity, a price, an income account and whether the line is taxable. Nothing but the date is filled in for you: no good-until date, and not the note your invoices start with.

- A form sent twice makes one draft.
- A page opened before the draft was changed elsewhere can't save over that change.
- A draft that is not issued can be discarded. The history keeps what it was.

## Issuing it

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
| It is to replace an estimate for another contact | Write a new estimate for that contact |
| The draft was changed since you opened it | Look at it as it is now |
| The PDF can't be made | Nothing was issued and no number was used |

## The PDF

It is made once, when the estimate is issued, and kept. What is read later is that file, checked against the checksum the estimate keeps; it is never made again. It is headed "Estimate", with the number, who it is for, the date, the good-until date when there is one, the introduction, the lines, the total, the notes and the terms. When a line is charged sales tax it says: "An invoice for this work uses the sales tax rate on the invoice's own date." It says nothing of an amount due or a due date, because nothing is owed.

## The answer

When the customer answers, you record it: **accepted**, **declined**, or **withdrawn** when you take the offer back. It has the date it came, and a note if you like, such as "By phone". Nothing goes into the books, and the customer is not told.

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

An issued estimate never changes, so a changed offer is a new estimate that names the old one. Its draft starts with what the old one says: who it is for, the introduction, the lines, the notes and the terms. The date is today's, and the good-until date is empty.

- **The old estimate reads replaced from the moment the new one is issued,** not when its draft is made. Until then the old offer stands and can be answered. If you discard the draft, nothing has changed.
- **An estimate is replaced once.** To change the offer again, replace the newer one.
- **It is for the same contact.** An offer to someone else is a new estimate of its own.
- **An answered estimate can be replaced,** whatever the answer was, and so can one that ran out.
- A replaced estimate takes no answer. It keeps its number and its PDF.

EST-0001, for 1,026.40, was too dear for Pinecrest. EST-0002, with cheaper parts, for 983.10, replaced it on February 7, 2028.

## What it reads

An estimate reads one of six words. The word is worked out each time and never stored. The first of these that fits is the one:

| It reads | When |
|---|---|
| Replaced | A newer estimate took its place. Its number is given |
| Accepted, Declined or Withdrawn | That is the answer recorded last |
| Out of date | It has no answer, and its good-until date has passed. The offer stands on that day itself, and is out of date from the next |
| Open | None of these. Without a good-until date an estimate never runs out |

## Checking them

`php artisan anvil:documents:check` has a part for estimates. It checks that each one's figures are what its lines add up to, that no number is used twice or left out, that its stored PDF is there and unchanged, and that one issued draft names it. It checks too that each answer belongs to an estimate, is not dated before it and was not recorded after it was replaced, and that an estimate was replaced once at most, by one for the same contact. It says nothing while there is no estimate.

## See also

- [Invoicing](invoicing.md) and [sales tax](sales-tax.md)
- [Estimates' tables](databases.md#estimates-tables), for the technical reader
