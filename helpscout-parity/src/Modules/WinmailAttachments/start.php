<?php
// Outlook sends attachments inside winmail.dat (TNEF). Unpack them as soon as an email is saved.
require_once __DIR__.'/Tnef.php';
require_once __DIR__.'/Extractor.php';

foreach (['conversation.created_by_customer', 'conversation.customer_replied'] as $event) {
    \Eventy::addAction($event, function ($conversation, $thread = null) {
        if ($thread) {
            \Modules\WinmailAttachments\Extractor::safeProcess($thread);
        }
    }, 5, 2);
}
