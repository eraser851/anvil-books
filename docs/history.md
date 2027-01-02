# The history of your books

Status: built, unreleased. Everything on this page has been tested on SQLite only: the history pages have not run on MySQL or MariaDB yet (see [databases](databases.md)).

This page is for the owner of the business. It says what the history shows, how to narrow it, and what it never shows.

The examples are from the invented business the tests use, Larkspur Piano Service.

## Where it is

**Settings**, then **History**. It lists what was recorded and changed in the books: when, what happened, and who was signed in. The newest is first, with 25 changes on a page; **Older changes** and **Newer changes** lead on.

Anvil Books has kept this record from the first day of your books, so what happened before this page existed is listed too. Nothing on the page can be edited or removed.

## Finding a change

- **What** narrows the list to one kind: invoices and credit notes, estimates, money received, expenses and bills, transfers and journal, bank, accounts and contacts, settings and security, or checks of the books (the ledger check, and the check of stored documents and files, each time its button in Settings › About was used).
- **From** and **To** are the days on which something was recorded, in the time zone of your settings. Both days count, and each can be used alone. This is not the date on the document: an invoice dated March 1 and issued on March 3 is under March 3.
- **Show everything** takes all of it off again.

When the list is narrowed, its heading says how many changes there are: "6 changes to invoices and credit notes in March 2028". If "From" is after "To", the page says so and lists nothing.

Where to look for a few things that could be in two places:

| Looking for | Choose |
|---|---|
| a schedule, or a date of it that was answered | what the schedule makes: invoices, expenses and bills, or transfers and journal |
| a receipt added or removed | what the receipt is kept with |
| credit applied, a refund to a customer, a payment voided | Money received |
| a write-off, a carried-in invoice | Invoices and credit notes |
| closing and reopening the books | Transfers and journal |
| items, sales tax rates, your business details, your password | Settings and security |

## One change, opened

Choose what happened to open it. The page says when and who in full, and has a link to what the change is about while that can still be opened.

- **Before and after** is shown when something was there before: each thing that changed, as it was and as it became. Only what changed is shown.
- **What was recorded** is shown when something was new.
- **Recorded with it** lists what Anvil Books recorded in the same step, such as a contact who became a customer because an invoice was issued to them. Those have no line of their own in the list, so one thing you did is one line, and they are not in the filter of their own kind either.

## Names, and things that are gone

A contact, an account or an item is called by **the name it has today**, also in a line from before it was renamed. Where the record itself holds a name, such as the two names of a rename, or something that was deleted, the line says that one.

A draft that was issued or posted leads to what it became. A draft that was deleted has no link, and its line still says what was recorded.

Something recorded by an earlier version may say less than it would today. If a record was made by a later version than the one you run, its line says that this version has no words for it; the record is kept.

## Who it was

The full name of whoever was signed in, as it is today. **Nobody signed in** means it was not done by someone on a page: for example a password reset from the computer's own menu.

## What is never shown

- **A password.** The history says that one was changed or reset, and nothing of the old or the new.
- **A full account number.** At most its last four digits are shown, also where a bank's own words or a file's name hold a long number.
- **The app's own codes,** such as the fingerprints it checks files with.

What you typed yourself is shown as you typed it, such as a memo or a note. Do not type a password there.

## Who may see it

Whoever may **read the books**, which is the owner. Opening these pages changes nothing and is not itself recorded.

What is not in the history: signing in and out, a wrong password, searches, looking at pages, backups, updates, and a check run from the command line.

## How long it takes

On a made-up history of ten years, with 67,044 records, a page took between 0.01 and 0.15 seconds after the first, and the very last of some 1,900 pages 0.3 seconds, with at most 32 MB of memory, on one developer's computer with SQLite (January 1, 2027). It has not been timed on MySQL, on MariaDB or on a small server.

## See also

- [Searching](searching.md), [accounting](accounting.md) and the [security model](security-model.md)
