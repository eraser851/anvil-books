# Sales tax

Status: built, unreleased. Sales tax on invoices is built with invoicing, for version 0.6, which is unreleased. It has been tested on SQLite, and on MySQL 8.0 and MariaDB 11.8 in CI on GitHub, where its tests first passed on December 21, 2026. Recording the tax paid over came later, with [expenses](expenses.md), and passed on all three on December 22, 2026.

This page says exactly what Anvil Books does about sales tax, and as plainly what it does not do. In one sentence: **Anvil Books works out sales tax at the rate you enter, on the lines you mark taxable, for customers you have not marked exempt. Whether that is right for your sales is for your state's rules or your accountant.** Nothing here is tax advice.

The examples are from the invented business the tests use, Larkspur Piano Service, which charges 8% from January 1, 2026 and 8.25% from April 1, 2027.

## What Anvil Books does not do

Anvil Books does not know which of your sales are taxable and does not look up rates. It handles one rate at a time: not tax by the customer's location, several jurisdictions, prices that include tax, use tax, tax on shipping, or tax recovered on bad debts. Paying the tax over is recorded with Record a payment; Anvil Books does not prepare, file or check a return.

The rate, which lines are taxable and which customers are exempt are yours to decide. Anvil Books does the arithmetic on what you tell it, keeps it with each invoice, and shows you the totals.

## The rate

Sales › Sales tax lists the rates. Each has a name (up to 60 characters, such as "Sales tax"), a rate, and the date it starts.

- **One rate is in force on any date:** the one with the latest start date on or before it. Two rates can't start on the same date.
- **A change of rate is a new rate from its start date.** Larkspur entered 8.25% from April 1, 2027 in March; invoices issued before April 1 kept 8%, and INV-1054, drafted March 30 and issued April 2, charged 8.25%.
- **An invoice uses the rate in force on its issue date, and keeps its own copy of it.** A credit note uses its invoice's rate, whatever the rate is on the credit note's date.
- A rate is above 0% and below 100%, to four places (8.875% is 8.875).
- **A rate an invoice was issued at can't change.** Any addition, change or removal that would change the rate in force on a date an invoice was issued is refused: "An invoice was issued at the rate in force on that date, so it can't change. Add a new rate from a later date instead." A rate no invoice used can be changed or removed.
- **A business that charges no sales tax sets no rate.** The Taxable choice on a line is then hidden, and nothing is charged.

## Taxable lines and exempt customers

- **A line is taxable or not.** You mark it, or the item it comes from does. A line not marked taxable is a non-taxable sale.
- **A customer is tax-exempt or not.** A tax-exempt customer is charged no tax on any line: their taxable lines are counted as **exempt sales**. The customer's exemption note (up to 200 characters, such as "Exemption certificate on file, January 2027") is printed on every invoice to them, and the invoice keeps a copy of it and of the exemption as they were when it was issued. Hollis Academy of Music is exempt in the example: INV-1046's $75.00 of taxable felts are exempt sales, and the invoice charges no tax. Someone who is not a customer yet can be marked too, on their contact's page under "Sales tax", so that an estimate for them shows no sales tax (see [estimates](estimates.md#who-it-is-for)). An estimate is no sale, exempt or not, and is not in the summary below.
- A taxable line for a customer who is not exempt needs a rate in force on the issue date; without one the invoice is not issued: "A line is taxable and no sales tax rate is in force on February 3, 2027. Add the rate under Sales › Sales tax, or mark the line not taxable."

## How the tax is worked out

The rules are written down and the same everywhere: on the draft, at issue, on the PDF and in the tests. Amounts are whole cents; nothing is a floating-point number.

1. **Each line's amount** is its quantity times its unit price, rounded to the cent, half away from zero: 2.25 hours × $86.67 = $195.0075, so $195.01.
2. **The taxable amount** is the taxable lines' amounts added up (zero for an exempt customer). It can't be below zero.
3. **The tax is worked out once for the whole invoice**, not line by line: the taxable amount times the rate, rounded to the cent, half away from zero.
   - INV-1045: $37.35 × 8% = $2.988, so **$2.99**.
   - INV-1053: $19.90 × 8% = $1.592, so **$1.59**.
   - INV-1054: $31.00 × 8.25% = $2.5575, so **$2.56**.
4. **The total** is the lines added up plus the tax.

The invoice shows the tax as "Sales tax 8% on $37.35". A discount is a line with a minus price; marked taxable, it lowers the taxable amount.

## Credit notes and the tax cap

A credit note's tax is its own taxable lines at the **invoice's** rate, worked out once and rounded half away from zero, with two limits:

- it is **never more than the invoice's tax not yet credited** by earlier credit notes;
- when the credit note takes **all of the invoice's taxable amount not yet credited**, its tax is **exactly the tax not yet credited**. So crediting the whole of an invoice, in one credit note or several, gives back exactly the tax it charged, never a cent more or less. The page marks this "Tax capped".

CN-0001 in the example takes a $23.80 taxable part off INV-1047, at the invoice's 8%: $1.90, which is all of INV-1047's tax ($23.80 was its whole taxable amount).

For an exempt customer a credit note charges no tax back, as their invoice charged none.

## What posts

- **An invoice** posts its tax as one credit line on the account with the sales tax payable role (2200 Sales tax payable in the example), when there is any tax.
- **A credit note** posts its tax back: a debit on the same account.
- **A void** turns its document's whole entry around, the tax line included, dated the void's date.
- **A write-off leaves the tax as charged.** The whole open balance, tax inside, goes to the bad debts expense; nothing goes back to sales tax payable. Whether tax on a bad debt can be recovered is for your state's rules or your accountant; Anvil Books does not do it.
- **Paying the tax over** is recorded as a sales tax payment to the tax agency, for the dates it covers. The tax you collected and pay over lowers sales tax payable, and can be at most what that account holds on the payment's date. Tax you did not collect, a penalty or interest goes on other lines, to accounts you choose: it is the business's own expense. Larkspur pays the second quarter of 2027 on July 15: $5.04 of tax collected, and $1.65 it never collected, on 7010 Taxes and licenses; $6.69 out of checking. Sales › Sales tax › **Record a payment** starts with the last whole quarter, or the dates the summary shows when you chose them and they are over, and fills in the tax charged in them, unless a payment already covers any of those dates. A payment recorded by mistake is voided.
- **A journal entry to sales tax payable** is still allowed, for an adjustment, or for tax paid over before payments were recorded here: Larkspur paid the first quarter's $7.78 over on April 20 with one (J-0137). The summary names it as another entry.

## The sales tax summary

Sales › Sales tax shows the summary for the dates you choose (this quarter so far unless you choose others).

**By rate**, for invoices, credit notes and voids:

- **Taxable sales:** lines marked taxable, to customers not marked exempt.
- **Exempt sales:** taxable lines to tax-exempt customers.
- **Non-taxable sales:** lines not marked taxable.
- **Tax charged:** what each document charged.

The columns are what the invoices issued in the dates charged, **less credit notes** dated in them, **less voids** dated in them, and the **net**. Invoices count by their issue date. A credit note counts by its own date, at its invoice's rate. A void counts by its own date, at the figures and rate of what it voids, whatever that document's date: voiding a February invoice in March lowers March. A voided credit note gives its tax back again, so it counts as a minus among the voids and raises the net. Carried-in invoices charged no tax in Anvil Books and are left out. Write-offs are not in the summary.

**By month**, when the dates span more than one month: each month's net. **A month whose net tax is below zero** (a credit note or a void that gave back more tax than that month's invoices charged) is shown in brackets and marked "Below zero"; for a whole range below zero the summary says "Net tax is below zero for these dates: (0.31)." In the example, March 2027 nets to (0.31): CN-0001 gave back 1.90 of tax that INV-1047 charged in February, more than the 1.59 that INV-1053 charged in March. It is shown as it is; whether to carry it to the next return is for your state's rules or your accountant. An amount in brackets lowers the tax owed (tax paid over, or tax given back); a plain amount raises it.

**Paid over** lists the sales tax payments dated in the dates you chose: the agency, the dates each covers, the tax paid over, its other lines and its total. **A payment counts by the date it was paid,** not by the dates it covers: Larkspur's payment of July 15 for April to June is in July's summary, not the second quarter's. A void of a payment counts by the void's own date, as a line of its own in brackets.

**The account check** compares the net tax with what moved the sales tax payable account in the same dates, and says what the account held before them and on the last of them: charged by documents, less paid over, plus other entries.

- what the invoices, credit notes and voids moved it by, which should be the net tax: then the page says "Sales tax payable moved by the same amount from invoicing.";
- less what the sales tax payments in the dates paid over;
- every other entry that moved it, each named with its number, date and memo (tax paid over by a journal entry, say, or an opening balance dated in the range);
- what it moved in all, and the difference between the net tax and what invoicing moved it by (zero when they agree).

For the first quarter of 2027 in the example the net tax is 7.78, invoicing moved the account by 7.78, and J-0110 (January 20, 2027, the last quarter of 2026 paid over) is named as another entry. For April, J-0137, which pays the first quarter over, is named.

**Download CSV** gives the same as a file: one row per rate and figure for the whole range (columns Dates, Rate, Figure, Invoices, Less credit notes, Less voids, Net), the same for each month, then the account check's rows, with one for each sales tax payment.

## The wording

Anvil Books' pages, its PDFs and this page say what Anvil Books worked out and nothing more: never that your sales tax is right, settled or finished, and never what your state expects of you. A test reads every invoicing page, the PDF layouts, every expense page, this page, the invoicing page and the expenses page, and fails on words that would promise more. Nothing here is tax advice.

## See also

[Invoicing](invoicing.md), [expenses](expenses.md#paying-the-sales-tax-over), [accounting](accounting.md#sales) (the Sales tax page), [databases](databases.md#invoicings-tables).
