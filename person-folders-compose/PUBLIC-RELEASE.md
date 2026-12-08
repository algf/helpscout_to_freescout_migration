# FreeScout person folders and Help Scout style sending

This release overlay adds per-person folders and makes replying and forwarding work like Help Scout. It builds on the 3 December Help Scout parity release (`helpscout-parity/`) and replaces that release's `composer.js`. It is not a standalone installation. **Status: tested on staging, not yet deployed.**

## Changes

- **Person folders (new module `PersonFolders`).** Each person with access to a configured mailbox gets a sidebar folder, after Assigned. It lists the open and pending conversations assigned to them; the count is open conversations, like Mine. Folders follow the mailbox's users, so a new teammate appears without code changes. Custom Folders (type 200, such as tag-based category folders) can be hidden for the same mailbox, either all of them or only the ones named in `personfolders.hide_names`; nothing is deleted. Accounts listed in `personfolders.skip_users` (for example automation accounts) get no folder.
- **Forward one message (new module `HelpScoutCompose` + `composer.js`).** Every received or sent message has a Forward link beside its date and a "Forward this message" item in its menu. The email carries that message and its attachments only, as in Help Scout. The toolbar Forward still forwards the whole conversation. The composer says which ("Forwarding one message (Quinn, 6 Dec, 2:10pm)" or "the whole conversation"). One forward at a time: starting a second one while a forward is open or parked shows a clear message. Forward drafts remember their message, and the Forward note in the timeline says what was forwarded.
- **Who gets the email.** The To line always shows in a reply, read-only when the customer has one address (FreeScout hid it). The Cc row is always shown and pre-filled from the thread; Bcc stays behind a link unless used. A line above Send states the recipients ("Sending to … · Cc … · Bcc …"). Every message in the timeline shows From (customer messages), To, Cc and Bcc.
- **Fix: forward drafts saved the wrong recipient.** In a conversation with two or more customer addresses, the hidden reply To picker was posted with a forward, so a saved forward draft took the customer as its recipient. Reopening and sending it emailed the customer, not the person typed. The picker is now disabled while forwarding.
- **Fix: Edit on a saved draft.** The draft loaded into a composer that stayed collapsed, so Edit appeared to do nothing. Edit now opens the editor.
- **Load-once guard.** `freescout:clear-cache` includes module `start.php` files twice in one process. Both new modules keep their functions in `helpers.php` (`require_once`) and register hooks once.

## Settings

Options table, each a comma-separated list of mailbox email addresses:

| Option | Effect |
|---|---|
| `personfolders.mailboxes` | Mailboxes that show person folders |
| `personfolders.hide_custom` | Mailboxes whose Custom Folders are hidden |

`tools/hsc-admin.php <root> preflight <mailbox-email>` reports, without changing anything, who will get folders and which folders will be hidden. `enable` switches both modules on and sets both options for that mailbox; `disable` switches them off, clears the options and removes person folders.

## Release overlay

Nine files: one replaced, eight new.

| Installed file | SHA-256 |
|---|---|
| `Modules/ConversationComposer/Resources/assets/composer.js` | `7bb09ece29bf25723ed0cd872091950ddb8df79fa0e92ce3bbf744484195e137` |
| `Modules/HelpScoutCompose/compose.css` | `819a144f21da0ac16fdefeefc4bb17cf5f5ff5e22d1428f3aa428616bcdc1fff` |
| `Modules/HelpScoutCompose/compose.js` | `8e2c6da178d71ed20db0b6e602929b7e31e155b58132a905afd1a091fa63ab58` |
| `Modules/HelpScoutCompose/helpers.php` | `b994340417590b19478e80909b51ff02db5f279605948c567ac77f65773cb8d6` |
| `Modules/HelpScoutCompose/module.json` | `dc4a59960fcb3aff12c07c4ea682ff99babed57c7da82fac7bc5b2c7e66b933d` |
| `Modules/HelpScoutCompose/start.php` | `89f9b1e1da3286b19f79752cb6161c848fb8e2f67bf435d7a4060a185fa41ad1` |
| `Modules/PersonFolders/helpers.php` | `387ff2e1023a50e2aea9ae1e71ca6f083c986328fb6c74e07856aa9827ea1994` |
| `Modules/PersonFolders/module.json` | `97b71bf25f6acfecaa8332e2e8acd0e260c25535ae8bbd3a6519a9071b61db84` |
| `Modules/PersonFolders/start.php` | `63dc3afb3e6d302a19b48140a975bee7b471f52f1ab3477ba2bca9a50eafaed1` |

`composer.js` replaces the 3 December file (`7347aaeb9a425ecd2ccebd92497b0b64d12904771f7044fa5c3f00fb84bf2406`). Check the installed file has that hash before replacing it; if not, merge first.

Install: back up the replaced file, copy `src/Modules/` into `Modules/`, run `tools/hsc-admin.php` with `preflight`, then `enable`, then clear the FreeScout cache and run `php artisan queue:restart`. The running queue worker keeps the old code until it restarts, so forwards it sends before then would still carry the whole conversation. Undo: `disable`, restore the backed-up `composer.js`, remove the two module folders, clear the cache and restart the queue.

## Tests

`tests/staging/` is the browser suite used on a local FreeScout 1.8.254 with the HelpScoutTheme and ConversationComposer overlays, synthetic data (`seed.php`) and a local SMTP catcher. The logins in those files are for local test users only.

- `ux.js before|after`: 21 checks. Person folders and counts; reply To, Cc and send summary; reply with Cc and Bcc, read from the captured email (Bcc goes as a separate copy); To on every timeline message; forwarding one message (the email holds that message and its two attachments only); forwarding the whole conversation (all messages, all three attachments); forward draft kept through mode switches, reload and Edit, then sent; phone width (390px). Result: 21 of 21 after; person folders, send summary, To on every message and single-message forward fail before.
- `bugs.js before|after`: To on a single-address reply, the forward draft recipient, and Edit on a saved draft. All three fail before and pass after.
- Install and undo through `tools/hsc-admin.php` were run end to end on staging.

Not covered: a forwardee's reply threading back, real provider sending, interaction with the private CrockdHelpScoutFolders, UnSub and MailArrival modules, and the F shortcut.
