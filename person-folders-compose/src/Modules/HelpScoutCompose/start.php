<?php
// Help Scout style sending (Andrew, 8 Dec 2026, after the BOQ thread):
// 1. Forward any single message from its "..." menu or the Forward link on the message. The email carries that message
//    and its attachments only, as Help Scout does. Forward in the toolbar still forwards the whole conversation.
// 2. The composer always shows who the email goes to, with a "Sending to" summary next to Send.
// 3. Every sent and received message shows its To, Cc and Bcc in the timeline.
// Works with ConversationComposer (Reply / Note / Forward modes), which this module's script extends.
namespace HelpScoutCompose;

// FreeScout can include a module's start.php more than once per process (freescout:clear-cache does).
// Helpers live in helpers.php (require_once); hooks register once.
if (defined('HELP_SCOUT_COMPOSE_STARTED')) return;
define('HELP_SCOUT_COMPOSE_STARTED', true);
require_once __DIR__.'/helpers.php';

use App\Conversation;
use App\Thread;

// Remember the chosen message on the forward draft and on the Forward note, so a draft reopened later still forwards
// only that message. An empty field never clears it.
\App\Thread::saving(function ($thread) {
    if (\Helper::isConsole() || (int) $thread->subtype !== Thread::SUBTYPE_FORWARD || !$thread->conversation_id) return;
    $chosen = requestedThread($thread->conversation_id);
    if ($chosen) $thread->setMeta(META, $chosen->id);
});

// The new outgoing conversation's message points at the chosen message.
\Eventy::addAction('send_reply.before_save_forwarded_thread', function ($forwarded, $request) {
    $note = Thread::find($forwarded->getMetaFw(Thread::META_FORWARD_PARENT_THREAD_ID));
    $id = $note ? (int) $note->getMeta(META) : 0;
    if (!$id && ($chosen = requestedThread($forwarded->getMetaFw(Thread::META_FORWARD_PARENT_CONVERSATION_ID)))) $id = $chosen->id;
    if ($id) $forwarded->setMeta(META, $id);
}, 20, 2);

// Email body: our message plus the chosen message only (core would add the whole earlier conversation).
\Eventy::addFilter('email.reply_to_customer.threads', function ($threads, $conversation, $mailbox = null) {
    $own = $threads->first(function ($t) use ($conversation) { return (int) $t->conversation_id === (int) $conversation->id; });
    $id = $own ? (int) $own->getMeta(META) : 0;
    if (!$id || !$own->isForwarded()) return $threads;
    return $threads->filter(function ($t) use ($conversation, $id) {
        return (int) $t->conversation_id === (int) $conversation->id || (int) $t->id === $id;
    })->values();
}, 20, 3);

// Forward entry in each message's "..." menu.
\Eventy::addAction('thread.menu', function ($thread) {
    if (!forwardable($thread) || optional($thread->conversation)->isChat()) return;
    echo '<li><a href="#" class="hsc-forward-thread" data-thread-id="'.(int) $thread->id.'" data-label="'.e(personLabel($thread)).'" role="button">'.e(__('Forward this message')).'</a></li>';
}, 5, 1);

// Visible Forward link beside each message's date, and the To line for every message.
\Eventy::addAction('thread.info.prepend', function ($thread) {
    if (!forwardable($thread) || optional($thread->conversation)->isChat() || \Helper::isPrint()) return;
    echo '<a href="#" class="hsc-forward-thread hsc-forward-link" data-thread-id="'.(int) $thread->id.'" data-label="'.e(personLabel($thread)).'" title="'.e(__('Forward this message')).'" aria-label="'.e(__('Forward this message')).'"><i class="glyphicon glyphicon-share-alt" aria-hidden="true"></i><span>'.e(__('Forward')).'</span></a>';
}, 20, 1);

\Eventy::addAction('thread.after_recipients', function ($thread) {
    $lines = '';
    if ($thread->type == Thread::TYPE_CUSTOMER && $thread->from) $lines .= '<div class="hsc-line" data-hsc="From"><strong>'.e(__('From')).':</strong> '.e($thread->from).'</div>';
    if ($to = $thread->getToArray()) $lines .= '<div class="hsc-line" data-hsc="To"><strong>'.e(__('To')).':</strong> '.e(implode(', ', $to)).'</div>';
    echo $lines;
    // Forward notes say which message went.
    if ($thread->isForward() && ($id = (int) $thread->getMeta(META)) && ($fwd = Thread::find($id))) {
        echo '<div class="hsc-forwarded-what"><strong>'.e(__('Forwarded')).':</strong> <a href="#thread-'.$id.'">'.e(__('message from')).' '.e(personLabel($fwd)).'</a></div>';
    } elseif ($thread->isForward()) {
        echo '<div class="hsc-forwarded-what"><strong>'.e(__('Forwarded')).':</strong> '.e(__('whole conversation')).'</div>';
    }
}, 20, 1);

// Saved forward drafts: tell the composer which message they forward.
\Eventy::addAction('thread.after_header', function ($thread) {
    if ((int) $thread->state !== Thread::STATE_DRAFT || (int) $thread->subtype !== Thread::SUBTYPE_FORWARD) return;
    $id = (int) $thread->getMeta(META);
    $fwd = $id ? Thread::find($id) : null;
    echo '<span class="hidden hsc-draft-forward" data-draft-id="'.(int) $thread->id.'" data-thread-id="'.($fwd ? $id : '').'" data-label="'.e($fwd ? personLabel($fwd) : '').'"></span>';
}, 30, 1);

// Data the composer script needs: the conversation's customer and the attachment endpoint.
\Eventy::addAction('reply_form.after', function ($conversation) {
    $customer = $conversation->customer;
    $data = [
        'customer' => trim((optional($customer)->getFullName(true) ?: '').' <'.$conversation->customer_email.'>'),
        'customerEmail' => (string) $conversation->customer_email,
        'messages' => $conversation->threads()->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE])->where('state', Thread::STATE_PUBLISHED)->count(),
        'attachmentsUrl' => route('helpscoutcompose.attachments'),
    ];
    echo '<script type="application/json" id="hsc-data">'.str_replace('</', '<\/', json_encode($data)).'</script>';
}, 20, 1);

\Eventy::addAction('layout.head', function () {
    if (!auth()->check() || \Helper::isPrint()) return;
    echo '<style nonce="'.e(\Helper::cspNonce()).'">'.file_get_contents(__DIR__.'/compose.css').'</style>';
}, 20, 0);
\Eventy::addAction('javascript', function () {
    if (!auth()->check() || \Helper::isPrint()) return;
    echo file_get_contents(__DIR__.'/compose.js');
}, 105, 0);

// Copies of one message's attachments for a forward, in the same shape as core's load_attachments.
\Route::group(['middleware' => ['web', 'auth', 'roles'], 'roles' => ['user', 'admin'], 'prefix' => \Helper::getSubdirectory()], function () {
    \Route::post('/help-scout-compose/forward-attachments', function (\Illuminate\Http\Request $request) {
        $thread = Thread::find((int) $request->input('thread_id'));
        $user = auth()->user();
        if (!forwardable($thread) || !$thread->conversation || !$user->can('view', $thread->conversation)) {
            return response()->json(['status' => 'error', 'msg' => __('Not enough permissions')]);
        }
        $attachments = [];
        if ($thread->has_attachments) {
            foreach ($thread->attachments as $attachment) {
                $copy = $attachment->duplicate();
                if (!$copy) continue;
                $copy->user_id = $user->id;
                $copy->save();
                $attachments[] = ['id' => encrypt($copy->id), 'name' => $copy->file_name, 'size' => $copy->size, 'url' => $copy->url()];
            }
        }
        return response()->json(['status' => 'success', 'data' => ['attachments' => $attachments]]);
    })->name('helpscoutcompose.attachments');
});
