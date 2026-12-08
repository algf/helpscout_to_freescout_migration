<?php
// Helpers for HelpScoutCompose; see start.php.
namespace HelpScoutCompose;

use App\Conversation;
use App\Thread;

const META = 'hsc_forward_thread_id';
const FIELD = 'hsc_forward_thread_id';

function forwardable($thread)
{
    return $thread && in_array((int) $thread->type, [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE], true)
        && (int) $thread->state === Thread::STATE_PUBLISHED && !$thread->isForward();
}

function personLabel($thread)
{
    $name = $thread->type == Thread::TYPE_CUSTOMER
        ? optional($thread->customer_cached)->getFullName(true)
        : optional($thread->created_by_user_cached)->getFullName();
    $tz = optional(auth()->user())->timezone ?: config('app.timezone');
    return trim(($name ?: $thread->from ?: 'message').', '.$thread->created_at->copy()->setTimezone($tz)->format('j M, g:ia'));
}

// The message being forwarded, if the request names one that belongs to this conversation.
function requestedThread($conversationId)
{
    $id = (int) request()->input(FIELD);
    if (!$id) return null;
    $thread = Thread::find($id);
    return $thread && (int) $thread->conversation_id === (int) $conversationId && forwardable($thread) ? $thread : null;
}
