# Recurring documents

Status: built, unreleased. The tables and the services beneath schedules have been tested on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub (December 2026: see [databases](databases.md#schedules-tables)). The pages came after that run and have been tested on SQLite only.

This page is for the owner of a small business who keeps the books and is not an accountant. It says how to have Anvil Books remind you of what comes round, the rent's bill or a customer's monthly invoice, and fill in its form; what to do with each date; what happens after a mistake; what is refused; and what schedules do not do. This page is not accounting advice: ask your accountant how your own books should be kept.

The examples are from the invented business the tests use, Larkspur Piano Service, which set up its schedules on December 1, 2027.

## The idea in one paragraph

A **schedule** says what is wanted again and how often: a bill, an expense, an invoice or a journal entry, every so many weeks or months. On its day the date is listed under Recurring › **Due**, and stays there until you answer it. There are two answers, **make it** or **skip** it, and a third when an expense you recorded already may be what was due: **this is the one**. **A schedule reminds you and fills in the form. Nothing is recorded, issued or posted until you do it,** and Anvil Books pays nobody and sends nothing.

## Setting one up

There are two ways:

- **Repeat this**, on the page of a bill, an expense, an invoice or a journal entry you wrote yourself. The new schedule is filled in from it, and the document does not change. Give it a name, say how often and from when, and check the rest. The button is not on a document that is void or was carried in, on an invoice while it is written off, on an entry you reversed by hand, or on an entry a document posted.
- **New schedule**, under Recurring › Schedules, from an empty form.

The form asks:

- **Name.** What it is called in the list of what is due, up to 120 characters: "Rent", "Hosting".
- **Every** so many weeks or months, from the **first date**. The first dates are written out below, so you can see that you mean the same thing; **Update dates** works them out again after a change.
- **An end, if it has one:** a last date, or a number of times. Not both. Leave both empty to go on until you retire the schedule. A number of times counts dates, however each was answered.
- **What to fill in:** the vendor or customer, the account it is paid from, the lines and the memo, as on the document's own form.

**Leave an amount empty when it changes from time to time.** The electricity bill is an example. The list then says "Asked for", and the form asks you for it each time.

**Save the schedule** records nothing in the books.

What differs each time is not kept on a schedule: a vendor's number on the bill, a check number, an invoice's number, the document's date. Neither is a note to the customer: an invoice's draft starts with the one in Settings › Invoicing, and you can change it there. What is owed when follows the vendor's or the customer's terms, as on any bill or invoice.

A first date may be in the past, back to the day the books start. Each date up to today is then listed as due.

**A date in "Reverse on" is not kept** on a journal entry's schedule. Each draft it makes can be given one by hand before you post it: see [accounting](accounting.md#journal).

**An insurance premium paid for a year** is a good use of a journal entry's schedule. Larkspur paid $642.00 for twelve months and put it on 1300 Prepaid insurance. A schedule for 12 times, at each month's end, moves $53.50 to 6020 Insurance, and the form says that 12 times $53.50 is $642.00 in all.

### The 29th, 30th and 31st

A month's dates are on the day of the first date. **A month that is too short takes its last day, and the next long one goes back to the day you chose,** because each date is counted from the first and not from the one before. Monthly from January 31, 2028 gives February 29, March 31 and April 30; from the 30th it gives February 29 and March 30. In a year that is not a leap year February's is the 28th. For the last day of every month, start on a 31st.

Weeks are counted in days from the first date: every 2 weeks from Friday, December 17 is always a Friday.

## What is due

Recurring › **Due** lists every date up to today that has no answer yet, the earliest first. A date you miss stays there. The list is worked out when you open the page. Nothing runs in the background and no scheduler has to be set up, so a computer that was switched off misses nothing.

Each line has the date, the schedule, what it makes and for whom, the amount (an invoice's before sales tax), and what you can do. Sometimes a line says more:

- **The due date is in closed books.** The document is offered dated the first open date. The schedule still counts the date it was due.
- **An expense may be the one.** See [This is the one](#this-is-the-one).
- **It can't be made:** an account, the vendor or the customer in the schedule was retired. The line says which, and has "Change the schedule" where "Make it" would be. Choose another one in the schedule, or bring the retired one back.
- **Due for the second time.** What the date was made into was voided or discarded.

**Other pages say it too.** Home has a line under To do, "3 recurring dates due". Over the list of invoices, of bills and of expenses, one line names what is due of that kind. Each leads to this list, and is not there when nothing is due.

### Make it

- **A bill or an expense** opens its own form, filled in and dated the due date. Change anything that was different this time, such as the amount, the date or the vendor's number; the schedule stays as it is. A question then shows what it will post, as for any bill or expense, and has a place for receipts.
- **An invoice** becomes a draft, and you are taken to it. It is dated the due date, which you can change. Check it and issue it as you would any draft. Its number comes when it is issued.
- **A journal entry** becomes a draft too, dated the due date. Check it and post it.

Each document is an ordinary one from then on. Its page says which schedule and date it was made from. A bill's or an expense's form left without recording leaves the date due; a draft answers it at once, also before you issue or post it.

Two windows, or a button pressed twice, make one document. The second is told that it was recorded already.

### This is the one

Sometimes the money is in the books before you answer the date: the bank showed Larkspur's hosting charge first, and it was recorded from the bank's line. Making it as well would count the cost twice.

When an expense has the same vendor and the same amount, dated within 7 days of the due date, the line names it and offers **This is the one**. The next page sets the date and the expense side by side. If you say yes, the date is answered with that expense. Nothing posts, and the expense does not change. An expense answers one date only, and the answer can't be taken back unless the expense is voided.

It is offered only for a schedule of a bill or an expense that has a vendor and an amount. You decide; nothing is linked by itself.

### Skip

**Skip** is for a date when nothing was wanted: the vendor did not charge, or you took no draw. You can give a reason, up to 500 characters. Nothing posts, and the schedule goes on.

**A skip is final.** It can't be taken back, and that date is never offered again. If it turns out you needed the document after all, record it on its own page.

## After a mistake

You put a document right on its own page, as always. What happens to the date depends on what it was made into:

| What you do | The date |
|---|---|
| Void the bill or the expense | is due again |
| "Void and copy" a bill or an expense | is due again until the copy is recorded, and then the copy answers it |
| Discard the invoice's draft | is due again |
| Void the invoice | is due again |
| "Void and copy to a new draft" of an invoice | is answered by the new draft |
| Discard a journal entry's draft | is due again |
| Reverse a journal entry that was posted | stays answered. If the cost still belongs there, post a new journal entry |

A date that is due again can be made, linked or skipped like any other. Its line says that it is due for the second time. When the schedule was retired meanwhile, no date of it comes back. Nor does one that a later change of the schedule left out.

On January 4, 2028 Larkspur voided January's rent, which had the wrong amount, and made it once more. The schedule's page lists the date twice: the void bill, and the one that stands.

## When you close a year

The [year close](accounting.md#close-the-books) names the dates up to the year's end that are still due. **They don't stop the close.** If one belongs in the year, make it first. After the close it is still due, and is offered dated the first open date.

**A draft does stop it.** An invoice or a journal entry made from a schedule and dated in the year must be issued, posted or discarded first. The page names the draft and its schedule. Closing the year changes no answer.

## A schedule's page

Recurring › **Schedules** lists them by name, with how often each comes, its next date and its amount. Retired ones are hidden unless you ask for them. A schedule's name opens its page: what it fills in, its next dates, every date so far with its answer, and what was changed and when.

### Changing one

**A change reaches every date not answered yet,** also those already due. The form names them. What was made, linked or skipped stays as it is. A bill's or an expense's form that was open before the change is recorded as it shows.

If the rent goes up from March, answer February's date first, and then change the amount. You can also leave the schedule as it is and type over one bill.

What a schedule makes can't be changed: a bill's schedule stays a bill's. Set up a new one.

### Retiring one

Retire a schedule for something that has stopped. No more dates come due, and **the dates that are due now are dropped, with no answer**. The question names them, so answer first those you still want. What the schedule made stays, and so does its page.

**A retired schedule is not brought back.** If it starts again, set up a new one; "Repeat this" on the last document fills it in.

## What posts, and when

A schedule posts nothing, and neither does answering a date with a draft, a link or a skip.

| What you do | What posts |
|---|---|
| Make a bill or an expense | its own entry, as [bills](bills.md#what-posts-and-when) and [expenses](expenses.md) say, on the document's date |
| Make an invoice | nothing until you issue the draft: see [invoicing](invoicing.md) |
| Make a journal entry | nothing until you post the draft |
| Set up, change or retire a schedule; link; skip | nothing |

## What Anvil Books refuses, and what to do

Nothing is recorded when something is refused, and what you typed is kept. The dates, amounts and names here are examples.

### On a schedule's form

Every reason is said at once, at its field where there is one.

| What | What it says | What to do |
|---|---|---|
| No name | "Give the schedule a name." | Type one you will know in the list. |
| How often is not a whole number | "Say how often: every so many weeks or months, a whole number from 1 to 99." | |
| No first date | "Give the first date." | |
| A first date before your books | "The books start on January 1, 2026. Give a first date on or after that." | |
| A last date before the first | "The last date, January 1, 2028, is before the first, February 1, 2028." | Check both dates. |
| A number of times that can't be | "The number of times is a whole number from 1 to 999. Leave it empty for no end." | |
| A last date and a number of times | "Give a last date or a number of times, not both." | Empty one of them. |
| A bill with no vendor | "Choose the vendor the bill is from." | |
| An amount, and a line without one | "A line's amount is empty, so leave the whole amount empty too, or give every line its amount." | |
| Lines with amounts, and no amount | "The lines add up to $60.00. Give that as the whole amount, or leave a line's amount empty to be asked each time." | |
| Lines that don't add up | "The lines add up to $60.00 and the whole amount is $61.00." | |
| A journal entry that doesn't balance | "The lines don't balance: debits are $53.50 and credits $53.00, a difference of $0.50." | |
| A change that would leave out a date you answered | "January 1, 2028 is answered already and would no longer be a date of this schedule, so the same time could be answered twice. Give a first date after January 1, 2028." | Do that, or retire the schedule and set up a new one. |
| A schedule changed in another window | "This schedule was changed in another tab or window. Nothing you sent was saved." | Look at it as it is now, and change it again. |
| A change of a retired schedule | "Hosting is retired, so it does not change. Make a new schedule instead." | |
| Retiring one that was changed meanwhile | "Rent was changed since you opened this page. Here it is as it is now." | Look at it, and choose Retire again. |

### On a date

The list of what is due is shown again with the reason over it, or the document's form with the reason at its field.

| What | What it says | What to do |
|---|---|---|
| An amount the schedule leaves empty was not typed | "Enter the amount of the expense. The schedule leaves it empty because it changes from time to time." | Type this time's amount. |
| A page open from before | "Nothing was made. The page you used was open from before. Its draft for December 15, 2027 was discarded, so that date is due again. Here is the list as it is now: choose "Make it" on it if you still want the invoice." | Use the list as it is now. |
| A date answered already | "January 1, 2028 of Rent is answered already: Bill 12 was made for it. If that is wrong, void Bill 12, and the date is due again." | Nothing, if that is the one. |
| A date still to come | "February 1, 2028 of Rent is not due yet. It can be answered from that day on." | Wait, or record the document on its own page and skip the date when it comes. |
| A date the schedule does not have | "January 2, 2028 is not one of the dates of Rent. Choose a date from what is due." | The schedule was changed since you opened the page: use the list. |
| A date of a retired schedule | "Hosting is retired, so nothing of it is due. Record the document by itself, or make a new schedule." | |
| Something the schedule names was retired | "It can't be made: 6050 Office supplies was retired on January 31, 2028. Choose another account in the schedule, or bring the account back." | |
| "This is the one" for an expense that is void | "Expense 8 is void, so it can't be the one." | Make the date, or skip it. |
| "This is the one" for an expense that answers another date | "Expense 34 answers December 29, 2027 of Hosting already, and an expense answers one date." | Make the date, or skip it. |
| A reason too long | "A reason is at most 500 characters." | |

"This is the one" is refused in the same way when the schedule was changed while its page was open, so that the expense no longer has its vendor, its amount or a date within 7 days.

What the document itself refuses, such as a number the vendor used before, is refused here in the same words: see [bills](bills.md#what-anvil-books-refuses-and-what-to-do), [expenses](expenses.md) and [invoicing](invoicing.md).

## What schedules do not do

- **Nothing is recorded, issued, posted, sent or paid by itself.** A date waits for you, however long.
- **No reminder by email,** and none before the day.
- **No vendor credit, payment, transfer or deposit on a schedule.** Only bills, expenses, invoices and journal entries.
- **No days, "last Friday" or "twice a month".** Weeks and months only. For the 1st and the 15th, set up two.
- **No amount worked out:** no yearly increase, and no share of anything.
- **No receipt kept on a schedule.** Add it to each document.
- **No date in "Reverse on" and no note to the customer kept on a schedule.** Give each to the draft.
- **No coming back.** A skip, a link and a retired schedule can't be undone.

## Who may do what

**Reading the books** opens the lists and every schedule's page. To set up a schedule, change or retire it, or answer one of its dates, a person needs the permission that writes the document it fills in: **recording expenses** for a bill or an expense, **sales** for an invoice, and **posting entries** for a journal entry. All of them belong to the owner; anyone else who signs in is refused.

## See also

[Bills](bills.md), [expenses](expenses.md), [invoicing](invoicing.md), [accounting](accounting.md), [databases](databases.md#schedules-tables) (the tables, for whoever runs the install).
