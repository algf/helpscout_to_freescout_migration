<?php
// Person folders (Andrew, 8 Dec 2026): like Help Scout's teammate views, each person who can be assigned email in a
// mailbox gets a sidebar folder listing the open and pending conversations assigned to them. Folders follow the
// mailbox's users, so a new teammate appears without code changes.
//
// Settings (Options table), each a comma separated list of mailbox email addresses:
//   personfolders.mailboxes    mailboxes that show person folders
//   personfolders.hide_custom  mailboxes whose Custom Folders (type 200, e.g. the tag-based category folders) are
//                              hidden. Nothing is deleted: clear the setting to bring them back.
//   personfolders.hide_names   optional folder names to hide (e.g. Fiveways,Crockd); empty hides every Custom Folder
//   personfolders.skip_users   optional user emails that get no person folder (e.g. automation accounts)
// Deactivating the module hides person folders everywhere and restores everything else.
namespace PersonFolders;

// FreeScout can include a module's start.php more than once per process (freescout:clear-cache does).
// Helpers live in helpers.php (require_once); hooks register once.
if (defined('PERSON_FOLDERS_STARTED')) return;
define('PERSON_FOLDERS_STARTED', true);
require_once __DIR__.'/helpers.php';

use App\Conversation;
use App\Folder;

\Eventy::addFilter('mailbox.folders.public_types', function ($types) {
    $types[] = TYPE;
    return $types;
}, 20, 1);

// Sidebar: person folders sit after Assigned, alphabetical; custom folders hidden where configured.
\Eventy::addFilter('mailbox.folders', function ($folders, $mailbox = null) {
    if (!$mailbox) return $folders;
    if (!enabled($mailbox)) {
        return $folders->reject(function ($f) { return isPersonFolder($f); })->values();
    }
    if (!\Helper::isConsole()) {
        $before = $folders->where('type', TYPE)->count();
        sync($mailbox);
        if ($before !== Folder::where('mailbox_id', $mailbox->id)->where('type', TYPE)->count() || !$before) {
            // Re-read so new folders appear on this page load.
            $user = auth()->user();
            $folders = $mailbox->folders()->where(function ($q) use ($user) {
                $q->whereIn('type', array_merge(Folder::$public_types, [TYPE]))
                    ->orWhere(function ($q2) use ($user) {
                        $q2->whereIn('type', Folder::$personal_types)->where('user_id', optional($user)->id);
                    });
            })->get();
        }
    }
    $folders = $folders->reject(function ($f) use ($mailbox) { return hidesCustom($f, $mailbox); });
    $names = \App\User::whereIn('id', $folders->where('type', TYPE)->pluck('user_id'))->get()->keyBy('id');
    return $folders->sortBy(function ($f) use ($names) {
        $type = (int) $f->type;
        // Native order, with person folders slotted between Assigned (40) and Closed (60).
        if ($type === TYPE) {
            $u = $names[$f->user_id] ?? null;
            return sprintf('%05d-%s', 50, strtolower($u ? $u->getFullName() : ''));
        }
        return sprintf('%05d-', $type);
    })->values();
}, 20, 2);

\Eventy::addFilter('folder.type_name', function ($name, $folder) {
    if (!isPersonFolder($folder)) return $name;
    $user = \App\User::find($folder->user_id);
    return $user ? $user->getFullName() : 'Former teammate';
}, 20, 2);

\Eventy::addFilter('folder.type_icon', function ($icon, $folder) {
    return isPersonFolder($folder) ? 'user' : $icon;
}, 20, 2);

// Same order as Mine: open first, then latest activity.
\Eventy::addFilter('folder.conversations_order_by', function ($order, $type) {
    return (int) $type === TYPE ? [['status' => 'asc'], ['last_reply_at' => 'desc']] : $order;
}, 20, 2);

\Eventy::addFilter('folder.conversations_query', function ($query, $folder, $userId = null) {
    if (!isPersonFolder($folder)) return $query;
    $q = query($folder);
    // Users limited to their own conversations only see their own person folder's contents.
    $user = auth()->user();
    if ($user && !\Helper::isConsole() && $user->canSeeOnlyAssignedConversations() && (int) $folder->user_id !== (int) $user->id) {
        $q->whereRaw('1 = 0');
    }
    return $q;
}, 20, 3);

// Count shown in the sidebar = open conversations (Help Scout style); total includes pending.
\Eventy::addFilter('folder.update_counters', function ($handled, $folder) {
    if (!isPersonFolder($folder)) return $handled;
    $folder->active_count = query($folder)->where('conversations.status', Conversation::STATUS_ACTIVE)->count();
    $folder->total_count = query($folder)->count();
    $folder->save();
    return true;
}, 20, 2);

\Eventy::addFilter('conversation.is_in_folder_allowed', function ($allowed, $folder, $conversation) {
    if (!isPersonFolder($folder)) return $allowed;
    return (int) $conversation->user_id === (int) $folder->user_id && (int) $conversation->mailbox_id === (int) $folder->mailbox_id;
}, 20, 3);

\Eventy::addAction('conversation.user_changed', function ($conversation, $user = null, $prevUserId = null) {
    refresh($conversation, [$prevUserId]);
}, 20, 3);
foreach (['conversation.status_changed', 'conversation.state_changed', 'conversation.deleted', 'conversation.moved'] as $event) {
    \Eventy::addAction($event, function ($conversation) { refresh($conversation); }, 20, 1);
}
