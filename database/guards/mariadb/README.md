# MariaDB guard pack

Status: the guard pack of the ledger, invoicing, expenses and the bank tables, optional. Its tests need a MariaDB server and run only in CI on GitHub: files `0001` to `0005` first passed there on December 21, 2026. Files `0006` and `0007`, for expenses, first passed there on December 22, 2026. Files `0008` and `0009`, for the bank tables, have never been run on a server, so they are untested there.

- `0001_ledger_insert_only.sql`: triggers that refuse any UPDATE or DELETE on `ledger_entries` and `ledger_lines`. Inserting is untouched, so the shared import and a backup restore still work. TRUNCATE and DROP TABLE fire no trigger, so they are not stopped; an application's database user should not have those privileges.
- `0002_ledger_checks.sql`: two CHECK constraints, a ledger line's amount is never zero (`ledger_lines_amount_not_zero`) and an account's code is 3 to 6 digits (`ledger_accounts_code_digits`). Each is added only if the table does not have it yet.
- `0003_invoicing_insert_only.sql`: the same triggers on the nine tables of issued documents: `invoices`, `invoice_lines`, `credit_notes`, `credit_note_lines`, `customer_payments`, `customer_refunds`, `write_offs`, `applications` and `voids`. An issued document is voided by a new row, never changed or deleted.
- `0004_invoicing_checks.sql`: four CHECK constraints, a sales tax rate is from 1 to 999,999 millionths (`sales_tax_rates_rate_range`), an issued invoice's or credit note's line is never zero (`invoice_lines_amount_not_zero`, `credit_note_lines_amount_not_zero`) and a customer payment is above zero (`customer_payments_amount_above_zero`). Each is added only if the table does not have it yet.
- `0005_settlement_records_insert_only.sql`: the same triggers on the two settlement records added with payments: `credit_applications` (one row per "Apply credit" form) and `refund_draws` (the credit a refund drew from).
- `0006_expenses_insert_only.sql`: the same triggers on the five tables of expenses: `expenses` (vendor refunds and sales tax payments included), `expense_lines`, `transfers`, `receipts` and `receipt_removals`. A recorded expense or transfer is voided by a new row, and a receipt is removed by one.
- `0007_expenses_checks.sql`: four CHECK constraints, an expense is above zero (`expenses_amount_above_zero`), its line is never zero (`expense_lines_amount_not_zero`), and a transfer is above zero and between two different accounts (`transfers_amount_above_zero`, `transfers_accounts_differ`). Each is added only if the table does not have it yet.
- `0008_bank_insert_only.sql`: the same triggers on thirteen of the bank tables: `bank_starts`, `bank_start_items`, `bank_start_removals`, `bank_imports`, `bank_import_removals`, `bank_lines`, `bank_matches`, `bank_match_lines`, `bank_match_removals`, `reconciliations`, `reconciliation_undos`, `deposits` and `deposit_lines`. The settings `bank_accounts` and `bank_rules` may change and have none.
- `0009_bank_checks.sql`: ten CHECK constraints. An outstanding item is a money line or an old item with its date, never both (`bank_start_items_line_or_old_item`); a match's line is a bank line, a money line or a start's item, one of the three (`bank_match_lines_one_of_three`); an import's six counts add up to the file's lines and it brought in at least one (`bank_imports_counts_add_up`, `bank_imports_brings_in_a_line`); a statement's closing balance is the books' less outstanding plus straddling (`reconciliations_figures_agree`); a deposit is above zero (`deposits_amount_above_zero`); and no item, bank line, match's line or deposit's line is zero (`bank_start_items_amount_not_zero`, `bank_lines_amount_not_zero`, `bank_match_lines_amount_not_zero`, `deposit_lines_amount_not_zero`). Each is added only if the table does not have it yet.

The application keeps every one of these rules itself and never depends on the pack. Creating triggers may need the `TRIGGER` privilege, and on a server with binary logging, `SUPER` or `log_bin_trust_function_creators`; a host that does not grant them can run without the pack.

This folder is for optional safeguards that only MariaDB understands: SQL files with triggers (rules the database enforces itself) and CHECK constraints. They are a second line of defense behind the rules in the application code. Ordinary migrations never contain them, because ordinary migrations must work the same on SQLite, MySQL and MariaDB.

How it works:

- A guard pack is never applied by `php artisan migrate`. You apply it on purpose with `php artisan anvil:guards:apply`, on a connection that uses the `mariadb` driver (`DB_CONNECTION=mariadb`).
- The command applies the `*.sql` files in this folder in name order. Number them with leading zeros, such as `0001_name.sql`, because names are compared character by character.
- Each file is sent to the server whole, so it can hold several statements and a trigger body that contains semicolons. Do not use the `DELIMITER` command.
- Write each file so that running it again is safe, for example `DROP TRIGGER IF EXISTS` before `CREATE TRIGGER`.
- On SQLite the command does nothing. It never runs SQL from this folder on any engine except MariaDB, and it never runs SQL from the MySQL folder on MariaDB.
- A file in this folder must be valid for MariaDB 11.8 and for no other engine. Put SQL that only MySQL accepts in `../mysql/`.

More: [Databases](../../../docs/databases.md).
