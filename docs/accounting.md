# Accounting

Status: partly built. The ledger and its pages work in the repository, unreleased. They have been tested on SQLite only, not yet on MySQL or MariaDB. Invoicing, payments, bills, bank statements and taxes are not built.

This page says what the ledger does, what each of its pages is for, each rule it keeps and each thing it refuses, in plain words, and what it does not do. It is not tax or accounting advice: ask your accountant how your own books should be kept.

## What the ledger does

The ledger is double-entry bookkeeping. Every change to your books is a **journal entry**: a date, a memo, and two or more lines, each on one account, with an amount in a Debit or a Credit column. In every entry the debits equal the credits.

- **Amounts are exact.** They are kept in whole cents, never as floating-point numbers, so totals add up to the cent. One currency, chosen at setup, and it never changes.
- **A posted entry never changes.** It is not edited and not deleted. A mistake is put right by a **reversal**: a new entry with every line turned around, dated on or after the original.
- **Numbers have no gaps.** Journal entries and reversals are numbered J-0001, J-0002 and so on; the opening entry is OB-0001. A number is never reused.
- **The books can be closed.** Closing through a date (the **lock date**) means nothing dated on or before it can be posted or reversed into. The year is closed after a checklist. Reopening lowers the lock date and needs a reason.
- **Retained earnings are worked out, never posted.** At the end of a fiscal year nothing is moved: no closing entry is written. Every report works out retained earnings (the net income of the years before) on its own date.
- **Each entry has a fingerprint,** chained to the one before. The ledger check works every fingerprint out again and names any entry that was changed outside the app (a database tool, a bad restore). It is evidence that nothing was altered, not a lock.
- **Every change is recorded** in the activity history: who posted, reversed, closed or reopened, and when.

The ledger's pages are the owner's: the first account made at setup. Anyone else who signs in sees Home and Settings, and gets "forbidden" on every page of the ledger.

## The pages

### Home

Before anything is posted, Home shows where the books stand (entries, accounts, the lock date) and three first steps: opening balances, contacts, and the first journal entry. Once entries are posted it shows the books at a glance: the lock date, the entries dated this month, the first bank account's balance, the ledger check's last result, who owes the business and whom it owes, and the three entries posted last.

### Journal

- **Entries** lists the entries posted between two dates (the month of the newest entry, unless you choose others), in date order, with a CSV download.
- **Drafts** lists the entries being written. A draft is not in the books until it is posted. A draft dated in a fiscal year stops that year from being closed, and the list says so.
- **New journal entry**: the date, a memo, and the lines (account, debit or credit, contact, line memo). The totals under the lines say whether they balance. **Post** posts it; **Save draft** keeps it as a draft; **Discard draft** deletes a draft (never a posted entry). With JavaScript the lines are added and removed in the page and the totals follow your typing; without it, "Add a line", "Remove line" and "Update totals" send the form back and it is drawn again, and nothing is saved until you choose Save draft or Post.
- **A posted entry** shows its number, date, memo, who posted it and when, its lines, and what reversed it, what it reverses, or which entry it was copied from.
- **Reverse**: choose the reversal's date and memo, and post it. **Reverse and copy** also copies the original lines into a new draft, so you can post the corrected entry.

### Accounts

- **Chart of accounts**: every account by type (assets, liabilities, equity, income, cost of sales, expenses, other income, other expenses) with its balance today in a Debit or Credit column. Retired accounts are listed, marked retired. When the chart is empty you can start the standard chart or import one.
- **New account** and **an account's page**: a code of 3 to 6 digits, a name, a type and subtype, and a description. Once an account has lines its type is fixed. The page shows the account's lines this fiscal year and its balances.
- **Retire** an account that is no longer used: it keeps its lines and history and takes no new lines. **Restore** brings it back.
- **Import a chart** from a CSV file: you see every row first, ready or refused, and nothing is added until every row is ready. **Download the chart** as CSV.
- **Opening balances**: see below.

### Contacts

The customers and vendors: a name, whether each is a customer, a vendor or both, and an email address, phone, address and note. The list shows what each owes the business or is owed. A contact's page shows the lines that name it. A contact can be retired and restored.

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
- **By contact**: receivables and payables by contact on a date; each total equals its account on the trial balance. A customer's credit (an overpayment) is in brackets.

If the last ledger check found a problem, every report says so first, names the entry, and links to the check.

### Close the books

The lock date, every close and reopen with its reason, closing through a month end, the year close, and reopening. A month end can be closed once it has passed. The last day of a fiscal year is closed only by the **year close**, which runs a checklist first:

1. the trial balance balances on the year's last day;
2. no draft is dated in the year;
3. the opening entry exists;
4. the ledger check passes.

If a check fails the page says which and why, and links to what to fix. **Reopen** lowers the lock date to an earlier month end, or to nothing closed, with a reason that is kept with the change. Nothing in the ledger changes when you close or reopen.

### Settings

- **General** shows the currency, the fiscal year's first month (fixed once anything is posted), and the books' start date.
- **About** has the ledger check: its last result, the entries and the whole ledger's debits and credits it read, and "Check the ledger now". On a server, `php artisan anvil:ledger:check` runs the same check (it only reads; the page keeps its result).

## The rules, and what is refused

Each refusal writes nothing and says what to do. In the words the pages use:

| What | What you see |
|---|---|
| An entry whose debits and credits differ | "The lines don't balance: debits are $25.00 and credits $24.00, a difference of $1.00." The line on the short side is marked. |
| Fewer than two lines | The entry needs at least two lines. |
| A line of 0.00 | "Line 2 is 0.00. Enter an amount, or remove the line." |
| A line with a debit and a credit | "Line 2 has a debit and a credit. Give one of them, or split it into two lines." |
| A line with no account, or an amount that is not one | The line and its field are named. |
| A line on accounts receivable or payable with no contact | "Line 2 is on 2100 Accounts payable and names no vendor. Choose the vendor." (the opening entry and the CSV trial balance included) |
| A retired account | "6110 Trade show fees was retired on February 1, 2026. Choose another account." |
| A date on or before the lock date | "The books are closed through March 31, 2026." with a link to reopen them. |
| A date before the books' start date | The entry must be dated on or after the start date. |
| A draft changed in another window since you opened it | Your page is not saved over the other change; the draft is shown as it is now. |
| The same form sent twice (a double click) | It posts once; the second says "This was posted already, as J-0001. Nothing new was posted." |
| A reversal dated before its original, or in closed books | "The books are closed through March 31, 2026. Date the reversal after March 31, 2026." |
| Reversing an entry twice | An entry is reversed once. |
| An account code already used | "Code 6050 is already 6050 Office supplies. Each code is used once." |
| Retiring an account with a balance | "Savings wasn't retired. It has a balance of $6,085.13 on January 31, 2027. Move the balance to another account with a journal entry, then retire it." |
| Changing the type of an account that has lines | The type is shown, read-only. |
| A contact that is neither a customer nor a vendor | "Mark Brightwater Mutual a customer, a vendor or both." |
| A second opening entry | There is one opening entry; it is corrected, not added to. |
| Closing a month that has not ended, or not later than the lock date | The page says which. |
| Closing past the last day of a fiscal year that is not closed | Close the year first, which runs its checklist. |
| Closing a year whose checklist fails | "The year wasn't closed." and the check that failed. |
| Reopening without a reason | "Give a reason for reopening. It is kept with the change." |

## What it does not do

- No invoices, payments, bills, bank feeds or statement matching, sales tax, payroll, budgets, or other currencies. These are later versions.
- No editing or deleting a posted entry, ever; and no closing entries.
- No automatic posting: nothing is posted except by the owner choosing Post (or the opening entry and a reversal, each on its own page).
- It does not decide how your transactions should be recorded, which accounts you need, or what your taxes are. It is not tax or accounting advice.
- It has not yet been tested on MySQL or MariaDB, and it is not released.
