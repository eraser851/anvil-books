# Release process

Status: planned

This page will explain how a version of Anvil Books is made and published. Version numbers start at 0.1.0, and everything before 1.0 is pre-release. A release will be made only when its checklist is complete: the tests pass on SQLite, MySQL 8 and MariaDB 11.8, the style and forbidden-content checks pass, and the maintainer approves. Nothing is published without a tag that the maintainer creates by hand. Each release is planned to come with checksums (to confirm a download is intact) and a software bill of materials (a list of every library inside it), and the Windows installer is planned to be code-signed. The page will also describe how the changelog is kept and how security fixes are released. No release has been made yet.

See also: [CHANGELOG](../CHANGELOG.md), [upgrading](upgrade.md), [SECURITY](../SECURITY.md).
