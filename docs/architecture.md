# Architecture

Status: planned

This page will describe how the code of Anvil Books is organized, for people who want to read or change it. The project is a Laravel application (Laravel is a popular PHP framework) with pages built from Blade templates, assets built with Vite, and hand-written CSS. Shared code starts as three internal packages inside this repository: `packages/core` (money, accounting and the audit trail), `packages/ui` (the look and the themes) and `packages/platform` (setup, the data folder and updating). The folders exist now as a scaffold, but the descriptions of what they will hold are plans. The page will also cover the database layer, how money is calculated, and where the rules in CONTRIBUTING.md are enforced. Nothing on this page is built yet.

See also: [databases](databases.md), [security model](security-model.md), [CONTRIBUTING](../CONTRIBUTING.md).
