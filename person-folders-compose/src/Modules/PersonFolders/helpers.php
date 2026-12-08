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

// Open/closed mode (personfolders.open_closed = 1): conversations are only open or closed. Pending becomes open,
// and the Pending, Snoozed and Drafts folders leave the sidebar.
function openClosed() { return (string) \Option::get('personfolders.open_closed', '') === '1'; }

const DRAFTS_TYPE = 30;
const SNOOZED_TYPE = 180;
const VIEW_TYPE = 201;

// Sidebar folders removed in open/closed mode. Drafts stays while the viewer has an unsent new email (a draft
// conversation) in the mailbox, which has nowhere else to show; reply drafts open with their conversation.
function hiddenByOpenClosed($folder, $mailbox)
{
    $type = (int) $folder->type;
    if ($type === SNOOZED_TYPE) return true;
    if ($type === VIEW_TYPE) {
        $meta = is_array($folder->meta) ? $folder->meta : (json_decode((string) $folder->meta, true) ?: []);
        return ($meta['crockd_view'] ?? '') === 'pending';
    }
    if ($type === DRAFTS_TYPE) {
        static $hasNewDraft = [];
        $user = auth()->user();
        if (!$user) return true;
        if (!isset($hasNewDraft[$mailbox->id])) {
            $hasNewDraft[$mailbox->id] = Conversation::where('mailbox_id', $mailbox->id)->where('state', Conversation::STATE_DRAFT)
                ->where('created_by_user_id', $user->id)->exists();
        }
        return !$hasNewDraft[$mailbox->id];
    }
    return false;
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
