# Searching your books

Status: built, unreleased. Everything on this page has been tested on SQLite only: nothing of the search has run on MySQL or MariaDB yet (see [databases](databases.md)).

This page is for the owner of the business. It says what the search looks at, what it does not, and how it reads what you type.

The examples are from the invented business the tests use, Larkspur Piano Service.

## Where it is

**Search the books** is a box at the top of every page, beside the business's name. On a phone it has a line of its own under the menu. Type, and press Enter or the button. The page that opens is **Search**: it has the same box, two dates you may leave empty, and under them what was found. There the box at the top is left out, because the page has its own.

The address of the page holds what you searched for, so you can go back to it or keep it as a bookmark. See [who sees it](#who-may-search-and-what-is-kept).

## What you can type

- **An amount,** such as `178.84`, `$1,200`, `850` or `(75.50)`. It is found exactly, to the cent, whichever side it is on: a minus sign or brackets make no difference. It is looked for as a document's **total**, and as **one line** of a document or of its entry. Lines are never added together for you, and a unit price, a subtotal or an estimate's sales tax is not searched. Zero is not looked for.
- **A number,** whole or in part: `INV-1062`, `1062`, `Bill 15`, `J-0098`, a check number, or the vendor's own number on a bill. An invoice's number also finds the payments and credit notes put to it.
- **A name,** or part of one. It finds the contact, and every document and entry that names them.
- **Words:** from a memo, a line's memo or description, an estimate's introduction, the reason of a credit note or a write-off, or the reason a document was voided.

What you type is looked for as **one piece**, in one place at a time: `piano tuning` finds "Piano tuning, spring visit", and not a document with "tuning" on one line and "piano" on another. An amount is looked for as words too, so `1062` finds both INV-1062 and anything of $1,062.00.

**Capitals, accents, curly quotes and extra spaces make no difference,** in what you type or in the books. `dvorak` finds "Dvořák", and `Dvořák` finds "Dvorak". A letter that is not a plain one with a mark (ø, ß, æ, ł) is only itself: `strasse` does not find "Straße". Signs such as `%`, `_` and `*` are only themselves.

You can search for up to 200 characters. If what you typed is longer, the page says so and searches for nothing; the first 200 stay in the box.

## Between two dates

Each date can be used alone, and both days count. A result is kept by the document's own date. Contacts have no date, so none is listed while a date is set; **All dates** takes both off. If "From" is after "To", the page says so at "From" and nothing is searched.

## What you see

**Contacts** come first, in alphabetical order, each a customer, a vendor, both, or just a contact. They are counted apart: "3 results and 1 contact". Retired contacts are listed too.

Then the results, grouped: invoices, estimates, credit notes, money received, refunds, write-offs, expenses, bills, vendor credits, bill payments, transfers, deposits and journal entries. In each group the newest is first. Each line has the number, which opens the document, its date, who it was with and what it was for, its total, and **where it was found**:

| It says | What matched |
|---|---|
| Total 178.84 | the document's or the entry's total |
| A line of 178.84 | one line of it |
| Number | its number or name, the vendor's own number, or the number of its entry |
| Check or reference number | the one typed on a payment, a refund, an expense or a transfer |
| Invoice number | an invoice this payment or credit note was put to, also when it was taken off again |
| Name | who it was with, or someone named on a line of its entry |
| Words in it | a memo, a description, an introduction or a reason |

A document that matches in several places is listed once, with the first of these. A document and its journal entry are one result too, listed as the document.

**Void** and **Reversed** are said beside the number. Nothing is hidden because it was voided. The entry that reverses another is found only by its own whole number. An estimate says what it reads today, such as Accepted or Out of date.

There are 25 results on a page, and a group can go on to the next; then it says how many of it are on this one.

## What is not searched

- Drafts, [schedules](recurring.md) and their dates, and bank lines, bank rules and statements.
- Accounts, items and settings.
- A contact's email, phone, address and note. Only the name is.
- Receipts and the text inside files.
- An estimate's notes and terms, the note printed on invoices, a note on an estimate's answer, ways of paying and due dates.
- The sentence Anvil Books writes by itself on a document's entry, such as "Transfer 1, from Checking to Credit card". The memo you type on a journal entry is searched.
- The reason typed when a journal entry was reversed.

Two things that may surprise you: a deposit that held a check is not found by the customer's name unless its entry names them, and a payment found by an invoice's number shows the whole payment, not the part put to that invoice.

## Who may search, and what is kept

The search is for whoever may **read the books**, which is the owner. Anyone else who signs in has no box, and the page refuses them.

Searching changes nothing in your books. What you type is in no log of Anvil Books and not in the history. It is in the page's address, so your browser remembers it, and a web server of your own, if it writes down the addresses it is asked for, writes it down too. If a search for an amount fails because of an error, the amount, and any dates, may be in the error's line in the application log.

## How long it takes

The search reads the books anew each time and keeps no index. On made-up books of ten years, with 20,260 documents, 20,800 journal entries and 55,032 ledger lines, a search took 0.1 to 0.3 seconds and 32 MB of memory on one developer's computer, with SQLite (January 1, 2027). It has not been timed on MySQL, on MariaDB or on a small server.

## See also

- [Accounting](accounting.md), [invoicing](invoicing.md), [expenses](expenses.md), [bills](bills.md) and [estimates](estimates.md)
