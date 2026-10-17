# Install on Windows

Status: planned

This page will explain how to install the Anvil Books desktop app on Windows. The plan is a folder that you start with a click: it runs on your own computer, listens only to that computer (so nobody else on your network can reach it), and keeps your data in a folder inside your user profile. The folder holds the program that serves the app (the official FrankenPHP release), the PHP files it needs, a `php.ini`, and an `app` folder with Anvil Books itself. Windows does not get a single file, because the Windows build of that program comes with PHP's own library files. Two ways to get the folder are planned: a signed installer, and a portable ZIP that needs no installation and no administrator rights. The page will also cover starting at sign-in, updating, and removing the app while keeping your data. Nothing on this page is built yet.

What happens when you start it: a small launcher script prepares your data folder (it creates the folders the app writes to, an empty SQLite database file and a private application key, and brings the database up to date), starts the server in the background, waits for it to answer, and opens the app in its own window. Each step is safe to repeat, so the launcher does the same at every start, and it writes what it did to a log file in the data folder. In the launcher and the build notes, the program's name is written without `.exe`; the launcher adds that itself.

Until the releases are signed (planned for a later version), Windows SmartScreen is expected to warn the first time you run the program.

That the official FrankenPHP release runs this kind of app from a folder was verified in the October 16 Windows trial. The launcher and server settings in the templates were changed afterwards and have not been tried. See the [open verification items](../../build/desktop/README.md#open-verification-items).

Templates: planned; not built or tested. The build templates are in [`build/desktop/`](../../build/desktop/README.md): the [Inno Setup script](../../build/desktop/windows/installer.iss.template), the [launcher](../../build/desktop/windows/launcher.ps1.template), the [`php.ini`](../../build/desktop/windows/php.ini.template), the [server configuration](../../build/desktop/Caddyfile.template) and the [start file for the portable ZIP](../../build/desktop/windows/start.cmd.template). The folder layout is described under [The Windows folder](../../build/desktop/README.md#the-windows-folder).

See also: [documentation index](../README.md), [upgrading](../upgrade.md), [backup and restore](../backup-restore.md).
