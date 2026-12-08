<?php
// Helpers for PersonFolders; see start.php.
namespace PersonFolders;

use App\Conversation;
use App\Folder;

const TYPE = 210;
const CUSTOM_FOLDER_TYPE = 200;

// Comma separated option value as a lower-case list.
function csv($option)
{
    return array_values(array_filter(array_map('trim', explode(',', strtolower((string) \Option::get($option, ''))))));
}

function listed($option, $mailbox)
{
    if (!$mailbox) return false;
    return in_array(strtolower($mailbox->email), csv($option), true);
}

// Users who get a folder: everyone who can be assigned email in the mailbox, minus personfolders.skip_users.
function folderUsers($mailbox)
{
    $skip = csv('personfolders.skip_users');
    return $mailbox->usersAssignable(false)->reject(function ($u) use ($skip) {
        return in_array(strtolower($u->email), $skip, true);
    })->values();
}

function customFolderName($folder)
{
    $meta = is_array($folder->meta) ? $folder->meta : (json_decode((string) $folder->meta, true) ?: []);
    return (string) ($meta['name'] ?? '');
}

// Custom Folders hidden in a mailbox: none unless listed in personfolders.hide_custom; then the folders named in
// personfolders.hide_names, or all of them when no names are given.
function hidesCustom($folder, $mailbox)
{
    if ((int) $folder->type !== CUSTOM_FOLDER_TYPE || !listed('personfolders.hide_custom', $mailbox)) return false;
    $names = csv('personfolders.hide_names');
    return !$names || in_array(strtolower(trim(customFolderName($folder))), $names, true);
}

function enabled($mailbox) { return listed('personfolders.mailboxes', $mailbox); }

function isPersonFolder($folder) { return $folder && (int) $folder->type === TYPE; }

// One folder per assignable user (see folderUsers); folders of users who lost access or were skipped are removed. Runs when the sidebar is built, at
// most once per request per mailbox.
function sync($mailbox)
{
    static $done = [];
    if (isset($done[$mailbox->id])) return;
    $done[$mailbox->id] = true;

    $userIds = folderUsers($mailbox)->pluck('id')->map(function ($v) { return (int) $v; })->all();
    $existing = Folder::where('mailbox_id', $mailbox->id)->where('type', TYPE)->get();
    foreach ($existing as $folder) {
        if (!in_array((int) $folder->user_id, $userIds, true)) $folder->delete();
    }
    $have = $existing->pluck('user_id')->map(function ($v) { return (int) $v; })->all();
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
