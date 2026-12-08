<?php
// Open/closed cleanup, run inside the FreeScout container:
//   php openclosed.php <root> preview              shows exactly what apply would change; changes nothing
//   php openclosed.php <root> apply <log.json>     changes the data, writes everything it changed to <log.json>
//   php openclosed.php <root> undo <log.json>      puts every row in <log.json> back as it was
// What apply does, in every mailbox:
//   1. Open or pending conversations assigned to a disabled Help Scout history placeholder (…@migration.invalid) go
//      to the active user with the same name, when that user can be assigned in the mailbox.
//   2. Pending conversations: updated in the last 30 days become open, older ones become closed.
//   3. Drafts untouched for 14 days are deleted (new-email drafts and reply drafts). Their rows are kept in the log;
//      their attachment files are left in place so undo restores them whole.
//   4. Mailbox "status after reply" is set to Closed where it is Pending.
//   5. The Snooze module is turned off (only when nothing is snoozed) and personfolders.open_closed is set to 1.
// Rows are changed with plain queries, so no workflow, notification or webhook fires.
[$self, $root, $cmd, $log] = array_pad($argv, 4, null);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Conversation as C;
use App\Folder;
use App\Mailbox;
use App\Thread;
use App\User;

const RECENT_DAYS = 30;
const STALE_DRAFT_DAYS = 14;

function out($s = '') { echo $s.PHP_EOL; }
function short($s, $n = 60) { $s = trim(preg_replace('/\s+/', ' ', (string) $s)); return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s; }

// The folder a conversation belongs in, by Conversation::updateFolder's rules, from a mailbox's folder ids.
function folderFor($mailboxFolders, $status, $userId)
{
    if ((int) $status === C::STATUS_CLOSED) return $mailboxFolders[Folder::TYPE_CLOSED] ?? null;
    return $userId ? ($mailboxFolders[Folder::TYPE_ASSIGNED] ?? null) : ($mailboxFolders[Folder::TYPE_UNASSIGNED] ?? null);
}

function plan()
{
    $now = now();
    $p = ['reassign' => [], 'skipped' => [], 'status' => [], 'drafts_new' => [], 'drafts_reply' => [], 'mailboxes' => [], 'snoozed' => 0];

    // 1. Placeholder users to their active namesakes.
    $placeholders = User::where('email', 'like', '%@migration.invalid')->where('status', '!=', User::STATUS_ACTIVE)->get();
    $active = User::where('status', User::STATUS_ACTIVE)->get();
    foreach (Mailbox::all() as $mb) {
        $assignable = $mb->usersAssignable(false)->pluck('id')->map(function ($v) { return (int) $v; })->all();
        foreach ($placeholders as $ph) {
            $rows = C::where('mailbox_id', $mb->id)->where('state', C::STATE_PUBLISHED)->whereIn('status', [C::STATUS_ACTIVE, C::STATUS_PENDING])
                ->where('user_id', $ph->id)->get(['id', 'user_id', 'status', 'folder_id', 'subject']);
            if (!$rows->count()) continue;
            $twin = $active->first(function ($u) use ($ph, $assignable) {
                return strcasecmp(trim($u->getFullName()), trim($ph->getFullName())) === 0 && in_array((int) $u->id, $assignable, true);
            });
            if (!$twin) { $p['skipped'][] = [$mb, $ph, $rows->count()]; continue; }
            foreach ($rows as $c) $p['reassign'][] = ['id' => $c->id, 'mailbox' => $mb->id, 'from' => $ph->id, 'to' => $twin->id, 'label' => $ph->getFullName()];
        }
    }

    // 2. Pending to open (recent) or closed (older).
    foreach (C::where('state', C::STATE_PUBLISHED)->where('status', C::STATUS_PENDING)->orderBy('mailbox_id')->orderByDesc('updated_at')->get() as $c) {
        $recent = $c->updated_at && $c->updated_at->gte($now->copy()->subDays(RECENT_DAYS));
        $p['status'][] = ['id' => $c->id, 'mailbox' => $c->mailbox_id, 'to' => $recent ? C::STATUS_ACTIVE : C::STATUS_CLOSED, 'updated' => (string) $c->updated_at, 'subject' => $c->subject];
    }

    // 3. Stale drafts.
    $cut = $now->copy()->subDays(STALE_DRAFT_DAYS);
    foreach (C::where('state', C::STATE_DRAFT)->where('updated_at', '<', $cut)->get() as $c) {
        $p['drafts_new'][] = ['id' => $c->id, 'mailbox' => $c->mailbox_id, 'updated' => (string) $c->updated_at, 'subject' => $c->subject];
    }
    foreach (Thread::where('state', Thread::STATE_DRAFT)->where('updated_at', '<', $cut)
        ->whereIn('conversation_id', C::where('state', C::STATE_PUBLISHED)->select('id'))->get() as $t) {
        $p['drafts_reply'][] = ['id' => $t->id, 'conversation' => $t->conversation_id, 'updated' => (string) $t->updated_at, 'text' => strip_tags((string) $t->body)];
    }

    // 4. Status after reply.
    foreach (Mailbox::all() as $mb) {
        if ((int) $mb->ticket_status === C::STATUS_PENDING) $p['mailboxes'][] = ['id' => $mb->id, 'email' => $mb->email, 'from' => $mb->ticket_status];
    }

    // 5. Snooze.
    if (\Schema::hasColumn('conversations', 'snoozed_until')) {
        $p['snoozed'] = C::whereNotNull('snoozed_until')->where('snoozed_until', '>', $now)->where('state', C::STATE_PUBLISHED)->count();
    }
    return $p;
}

function show($p)
{
    $by = function ($rows, $key) { return collect($rows)->groupBy($key)->map->count()->all(); };
    out('== 1. Conversations moved from old Help Scout accounts to the real person');
    foreach (collect($p['reassign'])->groupBy(function ($r) { return $r['mailbox'].'|'.$r['label'].'|'.$r['from'].'|'.$r['to']; }) as $k => $rows) {
        [$mb, $label, $from, $to] = explode('|', $k);
        out("  mailbox $mb: {$rows->count()} from old $label (#$from) to $label (#$to)");
    }
    if (!$p['reassign']) out('  none');
    foreach ($p['skipped'] as [$mb, $ph, $n]) out("  LEFT AS IS, mailbox {$mb->id}: $n with old {$ph->getFullName()} (#{$ph->id}): no active namesake who can be assigned there");
    out();
    out('== 2. Pending conversations: last '.RECENT_DAYS.' days become OPEN, older become CLOSED');
    foreach (collect($p['status'])->groupBy('mailbox') as $mb => $rows) {
        out("  mailbox $mb: ".$rows->where('to', C::STATUS_ACTIVE)->count().' open, '.$rows->where('to', C::STATUS_CLOSED)->count().' closed');
        foreach ($rows as $r) out('    '.($r['to'] === C::STATUS_ACTIVE ? 'OPEN  ' : 'CLOSE ').substr($r['updated'], 0, 10)." #{$r['id']} ".short($r['subject']));
    }
    if (!$p['status']) out('  none');
    out();
    out('== 3. Drafts untouched for '.STALE_DRAFT_DAYS.'+ days, deleted (kept in the undo log)');
    foreach ($p['drafts_new'] as $r) out("  new email, mailbox {$r['mailbox']}, ".substr($r['updated'], 0, 10)." #{$r['id']} ".short($r['subject']));
    foreach ($p['drafts_reply'] as $r) out('  reply in conversation #'.$r['conversation'].', '.substr($r['updated'], 0, 10).': '.short($r['text'], 50));
    if (!$p['drafts_new'] && !$p['drafts_reply']) out('  none');
    out();
    out('== 4. Status after reply set to Closed');
    foreach ($p['mailboxes'] as $r) out("  mailbox {$r['id']} {$r['email']}: was Pending");
    if (!$p['mailboxes']) out('  already Closed or Keep current everywhere');
    out();
    out('== 5. Snooze module off, open/closed mode on');
    out('  snoozed right now: '.$p['snoozed'].($p['snoozed'] ? ' (STOP: apply refuses while anything is snoozed)' : ''));
    out();
    out('Totals: '.count($p['reassign']).' reassigned, '.collect($p['status'])->where('to', C::STATUS_ACTIVE)->count().' pending->open, '
        .collect($p['status'])->where('to', C::STATUS_CLOSED)->count().' pending->closed, '.count($p['drafts_new']).' new-email drafts and '
        .count($p['drafts_reply']).' reply drafts deleted, '.count($p['mailboxes']).' mailbox settings');
}

function folderIds()
{
    $ids = [];
    foreach (Folder::whereIn('type', [Folder::TYPE_UNASSIGNED, Folder::TYPE_ASSIGNED, Folder::TYPE_CLOSED, Folder::TYPE_DRAFTS])->get() as $f) {
        $ids[$f->mailbox_id][(int) $f->type] = $f->id;
    }
    return $ids;
}

function recount()
{
    foreach (Folder::whereIn('mailbox_id', Mailbox::pluck('id'))->get() as $f) $f->updateCountersNow();
}

if ($cmd === 'preview') { show(plan()); exit(0); }

if ($cmd === 'apply') {
    if (!$log) { out('usage: apply <log.json>'); exit(1); }
    if (file_exists($log)) { out("STOP: $log already exists"); exit(1); }
    $p = plan();
    if ($p['snoozed']) { out('STOP: '.$p['snoozed'].' conversations are snoozed; nothing changed.'); exit(1); }
    $folders = folderIds();
    $undo = ['made' => (string) now(), 'conversations' => [], 'threads_deleted' => [], 'conversations_deleted' => [], 'conversation_folder_deleted' => [],
        'mailboxes' => [], 'modules' => [], 'options' => []];
    $touched = collect($p['reassign'])->pluck('id')->merge(collect($p['status'])->pluck('id'))->unique()->values()->all();
    foreach (DB::table('conversations')->whereIn('id', $touched)->get(['id', 'user_id', 'status', 'folder_id', 'closed_at', 'closed_by_user_id']) as $c) {
        $undo['conversations'][] = (array) $c;
    }
    foreach (DB::table('modules')->where('alias', 'snooze')->get() as $m) $undo['modules'][] = (array) $m;
    $undo['options']['personfolders.open_closed'] = \Option::get('personfolders.open_closed', null);
    // Write the log before changing anything, so a failure part-way can still be undone.
    $write = function () use (&$undo, $log) { file_put_contents($log, json_encode($undo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); };
    $write();

    DB::transaction(function () use ($p, $folders, &$undo, $write) {
        $now = now();
        $state = [];
        foreach ($undo['conversations'] as $c) $state[$c['id']] = $c;
        foreach ($p['reassign'] as $r) $state[$r['id']]['user_id'] = $r['to'];
        foreach ($p['status'] as $r) $state[$r['id']]['status'] = $r['to'];
        foreach ($state as $id => $c) {
            $mb = DB::table('conversations')->where('id', $id)->value('mailbox_id');
            $set = ['user_id' => $c['user_id'], 'status' => $c['status'], 'folder_id' => folderFor($folders[$mb] ?? [], $c['status'], $c['user_id']) ?: $c['folder_id']];
            if ((int) $c['status'] === C::STATUS_CLOSED && empty($c['closed_at'])) $set['closed_at'] = $now;
            DB::table('conversations')->where('id', $id)->update($set);
        }

        // Drafts: back up, then delete. Attachment rows and files stay so undo is complete.
        $newIds = collect($p['drafts_new'])->pluck('id')->all();
        if ($newIds) {
            $undo['conversations_deleted'] = DB::table('conversations')->whereIn('id', $newIds)->get()->map(function ($r) { return (array) $r; })->all();
            $undo['threads_deleted'] = DB::table('threads')->whereIn('conversation_id', $newIds)->get()->map(function ($r) { return (array) $r; })->all();
            $undo['conversation_folder_deleted'] = DB::table('conversation_folder')->whereIn('conversation_id', $newIds)->get()->map(function ($r) { return (array) $r; })->all();
        }
        $replyIds = collect($p['drafts_reply'])->pluck('id')->all();
        if ($replyIds) {
            $undo['threads_deleted'] = array_merge($undo['threads_deleted'], DB::table('threads')->whereIn('id', $replyIds)->get()->map(function ($r) { return (array) $r; })->all());
        }
        $write();
        if ($newIds) {
            DB::table('conversation_folder')->whereIn('conversation_id', $newIds)->delete();
            DB::table('threads')->whereIn('conversation_id', $newIds)->delete();
            DB::table('conversations')->whereIn('id', $newIds)->delete();
        }
        if ($replyIds) {
            $convs = DB::table('threads')->whereIn('id', $replyIds)->pluck('conversation_id')->unique()->all();
            DB::table('threads')->whereIn('id', $replyIds)->delete();
            // A conversation with no draft left leaves the Drafts folder.
            $draftFolderIds = Folder::where('type', Folder::TYPE_DRAFTS)->pluck('id')->all();
            $stillDraft = DB::table('threads')->whereIn('conversation_id', $convs)->where('state', Thread::STATE_DRAFT)->pluck('conversation_id')->unique()->all();
            $gone = array_values(array_diff($convs, $stillDraft));
            if ($gone) {
                $links = DB::table('conversation_folder')->whereIn('conversation_id', $gone)->whereIn('folder_id', $draftFolderIds);
                $undo['conversation_folder_deleted'] = array_merge($undo['conversation_folder_deleted'], (clone $links)->get()->map(function ($r) { return (array) $r; })->all());
                $write();
                $links->delete();
            }
        }

        foreach ($p['mailboxes'] as $r) {
            $undo['mailboxes'][] = ['id' => $r['id'], 'ticket_status' => $r['from']];
            DB::table('mailboxes')->where('id', $r['id'])->update(['ticket_status' => C::STATUS_CLOSED]);
        }
        DB::table('modules')->where('alias', 'snooze')->update(['active' => 0]);
        \Option::set('personfolders.open_closed', '1');
        $write();
    });
    recount();
    out('APPLIED. Undo log: '.$log);
    show($p);
    exit(0);
}

if ($cmd === 'undo') {
    if (!$log || !is_file($log)) { out('usage: undo <log.json> (file not found)'); exit(1); }
    $u = json_decode(file_get_contents($log), true);
    DB::transaction(function () use ($u) {
        foreach ($u['conversations'] as $c) {
            DB::table('conversations')->where('id', $c['id'])->update(array_diff_key($c, ['id' => 1]));
        }
        foreach ($u['conversations_deleted'] as $r) if (!DB::table('conversations')->where('id', $r['id'])->exists()) DB::table('conversations')->insert($r);
        foreach ($u['threads_deleted'] as $r) if (!DB::table('threads')->where('id', $r['id'])->exists()) DB::table('threads')->insert($r);
        foreach ($u['conversation_folder_deleted'] as $r) {
            if (!DB::table('conversation_folder')->where('conversation_id', $r['conversation_id'])->where('folder_id', $r['folder_id'])->exists()) DB::table('conversation_folder')->insert($r);
        }
        foreach ($u['mailboxes'] as $m) DB::table('mailboxes')->where('id', $m['id'])->update(['ticket_status' => $m['ticket_status']]);
        foreach ($u['modules'] as $m) DB::table('modules')->where('alias', $m['alias'])->update(['active' => $m['active']]);
        foreach ($u['options'] as $name => $value) {
            if ($value === null) \Option::remove($name); else \Option::set($name, $value);
        }
    });
    recount();
    out('UNDONE from '.$log.': '.count($u['conversations']).' conversations restored, '.count($u['threads_deleted']).' draft threads and '
        .count($u['conversations_deleted']).' draft conversations put back.');
    exit(0);
}

out('usage: php openclosed.php <root> preview | apply <log.json> | undo <log.json>');
exit(1);
