# Security policy

Anvil Books will handle financial records, so security reports are taken seriously, even at this early stage.

## Supported versions

None yet. Anvil Books is a pre-release scaffold, and no version has been released. There is nothing to patch for users today.

Once releases exist, the plan is to support the latest minor release (for example, the newest 0.x or 1.x line) and to list it here. Older lines will be named as unsupported.

## How to report a problem

Please report privately. Do not open a public issue, pull request or discussion for a security problem.

Use GitHub's private vulnerability reporting:

1. Open this repository on GitHub.
2. Choose the **Security** tab.
3. Choose **Report a vulnerability**, and fill in the form.

Only the maintainers can see what you send. If you do not see a "Report a vulnerability" button, private reporting is not switched on yet. In that case, write to the project's contact address (`CONTACT-ADDRESS-NOT-SET` until the first public release; it is kept in `contact.email` in [product.json](product.json)) and say only "I need a private way to report a security problem", with no details, and a maintainer will arrange one. Do not put the details in a public issue.

Helpful details to include:

- what you found and where (the page, file or feature);
- the steps to reproduce it;
- what an attacker could do with it;
- the version or commit you tested, your platform, and your database (SQLite, MySQL or MariaDB);
- a suggested fix, if you have one.

Please use made-up data in your tests. Do not look at, change or keep anyone else's data, and do not send us real financial records.

## What to expect

These are targets, not guarantees. This is a small project, and we will tell you if we need more time.

| Step | Target |
|---|---|
| We confirm we received your report | within 7 days |
| We tell you whether we can reproduce it, and how serious we think it is | within 14 days |
| A fix, or a clear plan for one, for a confirmed problem | within 90 days of your report, and sooner for serious ones |
| Public disclosure | after a fix is released, or at 90 days at the latest, unless we agree a different date with you |

We will keep you updated, and we will credit you in the advisory if you want to be named.

## How we publish

When a problem is confirmed and fixed, we publish it as a GitHub Security Advisory on this repository. The advisory says which versions are affected, which version fixes it, and how to protect yourself. The fix is also noted in the [changelog](CHANGELOG.md).

## No bug bounty

We cannot pay for reports. There is no bug bounty. We are still grateful, and we will say thank you in public if you wish.

## What counts as a security problem

Examples: signing in without permission; seeing or changing another person's data; breaking the strict Content Security Policy (for instance, getting a script to run from inside a page); getting an AI feature to post, finalize, send, pay, void or delete anything on its own; making money amounts come out wrong on purpose; secrets leaking into logs or backups; and anything that makes the app contact another site without being asked.

Problems that are not security issues (a typo, a layout bug, a missing feature) belong in a normal issue.
