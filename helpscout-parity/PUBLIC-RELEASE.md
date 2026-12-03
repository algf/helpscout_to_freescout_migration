# FreeScout Help Scout parity and Outlook attachments release

This release overlay makes the conversation view work like Help Scout and fixes attachments sent from Outlook. It is not a standalone installation or a complete set of modules. It was deployed on 3 December 2026.

## Changes

- **Outlook attachments (new module `WinmailAttachments`).** Outlook can pack every attachment into one `winmail.dat` file (TNEF). Help Scout and Gmail unpack it; FreeScout stored the wrapper, so PDFs and signature images could not be opened. A pure-PHP TNEF reader now unpacks each new customer email when it is saved (`conversation.created_by_customer` and `conversation.customer_replied`): every file becomes a normal attachment, signature and inline images replace their `cid:` references in the body, and `winmail.dat` is hidden. A `winmail.dat` that holds only Outlook's copy of the text is hidden too; one that cannot be read stays visible. Errors are logged and never stop mail import. `repair.php` unpacks existing emails: it only reports unless run with `--apply`, and a second run changes nothing.
- **Subject fallback (new module `SubjectFallback`).** An email that arrives with no subject takes the first line of its message, skipping greetings and sign-offs (at most 80 characters). `repair.php` does the same for existing conversations, report first.
- **Conversation view.** On wide screens the subject sits in the toolbar with the actions on the right. The right panel is three cards: Overview (Status, Assigned to, Client and Tags, one row each), Customer, and Conversations (one line each with its date, read from the customer's conversation list, and "View all"). Attachments show as cards at the top of each message, images as thumbnails. A pencil beside the customer name renames the customer in place through the existing profile form, then reads the name back to confirm. Phones keep their layout.
- **Forward.** A Forward button sits in the toolbar after Note, Forward is first in the More menu, and the Keyboard Shortcuts module's `F` key works again (it skipped menus the composer marks as inactive).
- **Editor on click.** The reply editor is prepared as before but stays closed, showing Reply, Note and Forward buttons, until one is clicked (or R, N, F, or Jump to reply). It stays open when a draft exists; a discard returns to the buttons.
- **Sidebar and list.** Settings and New conversation sit side by side at the bottom left of the mailbox sidebar, and the settings menu opens upwards. The list's "Waiting Since" column is named "Last activity" (it shows the last email received or sent); Closed, Drafts and Deleted keep their titles.
- **Conversation link in the address bar.** While the inbox reader shows a conversation, the address bar holds its link (`/conversation/<id>`, the same as Copy link) and follows the next and previous arrows; Back to inbox and the browser back button return to the list address. Deployed separately the same day.
- **Reply footer.** Status and Assign to match the secondary buttons, with the chevron inside the right edge.
- **Encoded Unsubscribe headers.** `List-Unsubscribe` values written as RFC 2047 encoded words (seen from a SendGrid newsletter) are decoded before the links are read. This fix was written on 1 October and first released here.
- **Stylesheet fix.** FreeScout's CSS compressor drops a closing brace after an `@supports` block nested in `@media`, so every rule after the 23 November phone rule applied only on phones. That rule is back at the end of the file with a warning.

## Release overlay

Sixteen installed files (seven replaced, nine new). Two public copies differ from the installed files in comment wording only (internal references removed).

| Installed file | Live SHA-256 | Public copy |
|---|---|---|
| `Modules/ConversationComposer/Resources/assets/composer.css` | `c55adf588406ab1f735e6717038dd157555c97e597de304fcf929172336179c8` | identical |
| `Modules/ConversationComposer/Resources/assets/composer.js` | `7347aaeb9a425ecd2ccebd92497b0b64d12904771f7044fa5c3f00fb84bf2406` | identical |
| `Modules/HelpScoutTheme/Public/css/theme.css` | `e98ffd2c1cb3ee52b347071b06cfa4213531742c85f94331d8027ea2da77b73e` | comment wording differs |
| `Modules/HelpScoutTheme/Public/js/theme.js` | `6a1507cb42a0f47c3eeb540e359bd0839c5bbaf30241e4096468475a02b4c1cb` | identical |
| `Modules/InboxNavigation/navigation.js` | `00da79f92c7d3451022b70299f0112b84af6e72b7eea2338739739c34c26d58e` | identical |
| `Modules/HelpScoutTheme/start.php` | `27d3c9f592af6a8993cf5690214768db48d315064a5a9e335add9f17a02909d2` | identical |
| `Modules/SubjectFallback/Subject.php` | `1414ee7c4c38f7d7f5edb3e744e0bcfbdbe89db693ac2955a1c23cd163abbbad` | identical |
| `Modules/SubjectFallback/module.json` | `ce0730bab5376ce03192b721fee3a658af70f3a06287e8804f2bae5020af245c` | identical |
| `Modules/SubjectFallback/repair.php` | `09da88b1a21c205cc4315f69be81e98ccddd4cf731f8a3717b9d861406540eb8` | identical |
| `Modules/SubjectFallback/start.php` | `8eb4dc39aaf3e2b322989ebe49ecaaa27d585730cf9d973b7191a302852a89c7` | identical |
| `Modules/UnSub/Services/UnsubscribeHeaders.php` | `63635044c42294d26859bff3972b23af483820e7c961f1f1de3bf054982bc7af` | comment wording differs |
| `Modules/WinmailAttachments/Extractor.php` | `05366d76e3498e56fd442e102032a7e1b841771f590fce5399a79ddb9f127d4f` | identical |
| `Modules/WinmailAttachments/Tnef.php` | `2ded8415c6973a966fb4e5bbeccd8ab352b5a869e994768a6c498f60f5afa18d` | identical |
| `Modules/WinmailAttachments/module.json` | `ef4fb5f1fda7276c8776de4f5985e8f571938c486ad440c0385f0d6622c0976e` | identical |
| `Modules/WinmailAttachments/repair.php` | `d59755bd30cef98ca29132ba27264029f0d3bd6ca10a769030cf895df1180ef6` | identical |
| `Modules/WinmailAttachments/start.php` | `57caa7e7f2594687b05864b8e639d5299c16ecd548a173606b3624b4f49d26f2` | identical |

Copy the files into `Modules/`, then switch on the two new modules (`active` and `activated` in the modules table, or Manage > Modules) and clear the FreeScout cache. Back up the replaced files first. The composer change touches the same files as any per-message Forward work, so combine them before installing both.

## Tests

- `php helpscout-parity/tests/portable.test.php`: the TNEF reader (Unicode names, content IDs, truncated and text-only files, unsafe names) and the subject rules. PHP 8 with mbstring; synthetic data only.
- The browser suite that covers the view, Forward, editor, sidebar, rename and the full unpack-on-arrival path runs in the private staging harness and is not part of this repository.
