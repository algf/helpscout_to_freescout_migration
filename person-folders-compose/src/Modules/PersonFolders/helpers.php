<?php
// Helpers for PersonFolders; see start.php.
namespace PersonFolders;

use App\Conversation;
use App\Folder;

const TYPE = 210;
const CUSTOM_FOLDER_TYPE = 200;

function listed($option, $mailbox)
{
    if (!$mailbox) return false;
    $emails = array_filter(array_map('trim', explode(',', strtolower((string) \Option::get($option, '')))));
    return in_array(strtolower($mailbox->email), $emails, true);
}

function enabled($mailbox) { return listed('personfolders.mailboxes', $mailbox); }

function isPersonFolder($folder) { return $folder && (int) $folder->type === TYPE; }

// One folder per assignable user; folders of users who lost access are removed. Runs when the sidebar is built, at
// most once per request per mailbox.
function sync($mailbox)
{
    static $done = [];
    if (isset($done[$mailbox->id])) return;
    $done[$mailbox->id] = true;

    $userIds = $mailbox->usersAssignable(false)->pluck('id')->map('intval')->all();
    $existing = Folder::where('mailbox_id', $mailbox->id)->where('type', TYPE)->get();
    foreach ($existing as $folder) {
        if (!in_array((int) $folder->user_id, $userIds, true)) $folder->delete();
    }
    $have = $existing->pluck('user_id')->map('intval')->all();
    foreach (array_diff($userIds, $have) as $userId) {
        $folder = new Folder();
        $folder->mailbox_id = $mailbox->id;
        $folder->type = TYPE;
        $folder->user_id = $userId;
        $folder->save();
        $folder->updateCountersNow();
    }
}

function query($folder)
{
    return Conversation::select('conversations.*')
        ->where('conversations.mailbox_id', $folder->mailbox_id)
        ->where('conversations.user_id', $folder->user_id)
        ->where('conversations.state', Conversation::STATE_PUBLISHED)
        ->whereIn('conversations.status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING]);
}

// Keep counts right when an assignment, status or state changes, including the previous assignee's folder.
function refresh($conversation, $extraUserIds = [])
{
    if (!$conversation || !enabled($conversation->mailbox)) return;
    $ids = array_filter(array_merge([(int) $conversation->user_id], array_map('intval', $extraUserIds)));
    foreach (Folder::where('mailbox_id', $conversation->mailbox_id)->where('type', TYPE)->whereIn('user_id', $ids)->get() as $folder) {
        $folder->updateCountersNow();
    }
}
