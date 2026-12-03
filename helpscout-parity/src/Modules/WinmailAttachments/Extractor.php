<?php

namespace Modules\WinmailAttachments;

use App\Attachment;
use App\Thread;

/**
 * Replaces a thread's winmail.dat with the real files inside it.
 * - Each file becomes a normal FreeScout attachment on the same thread.
 * - Signature and inline images ("cid:" references) are shown in the email body.
 * - winmail.dat is kept on disk but hidden (embedded flag), which also marks it as done.
 * Safe to run twice: a hidden winmail.dat is skipped.
 */
class Extractor
{
    public static function isWinmail($attachment)
    {
        return strtolower((string) $attachment->file_name) === 'winmail.dat'
            || stripos((string) $attachment->mime_type, 'ms-tnef') !== false;
    }

    /** Never let a decoding problem stop mail import. */
    public static function safeProcess($thread)
    {
        try {
            return self::process($thread);
        } catch (\Throwable $e) {
            \Helper::logException($e, '[WinmailAttachments]');
            return ['thread_id' => $thread ? $thread->id : null, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array report: thread_id, files [name, mime, size, inline], skipped reason
     */
    public static function process(Thread $thread, $dryRun = false)
    {
        $report = ['thread_id' => $thread->id, 'conversation_id' => $thread->conversation_id, 'files' => [], 'skipped' => null];
        $winmails = Attachment::where('thread_id', $thread->id)->get()->filter(function ($attachment) {
            return self::isWinmail($attachment) && !$attachment->embedded;
        });
        if ($winmails->isEmpty()) {
            $report['skipped'] = 'no unprocessed winmail.dat';
            return $report;
        }

        $existing = Attachment::where('thread_id', $thread->id)->get();
        $body = (string) $thread->body;
        $bodyChanged = false;
        $listedFile = false;

        foreach ($winmails as $winmail) {
            if (!$winmail->fileExists()) {
                $report['skipped'] = 'winmail.dat file missing on disk';
                continue;
            }
            $content = $winmail->getFileContents();
            $files = Tnef::extract($content);
            if (!$files) {
                if (Tnef::isTnef($content)) {
                    // Valid winmail.dat holding only Outlook's copy of the text: nothing to show, so hide it.
                    $report['skipped'] = 'no files inside (text only), hidden';
                    if (!$dryRun) { $winmail->embedded = true; $winmail->save(); }
                } else {
                    $report['skipped'] = 'not a readable winmail.dat, left visible';
                }
                continue;
            }
            foreach ($files as $file) {
                $inline = $file['content_id'] !== '' && (
                    strpos($body, 'cid:'.$file['content_id']) !== false
                );
                $report['files'][] = ['name' => $file['name'], 'mime' => $file['mime'], 'size' => strlen($file['data']), 'inline' => $inline];
                if ($dryRun) continue;

                // Already extracted by an earlier run (same name and size): reuse it.
                $attachment = $existing->first(function ($a) use ($file) {
                    $stored = str_replace(' ', '_', $file['name']);
                    return in_array($a->file_name, [$file['name'], $stored], true) && (int) $a->size === strlen($file['data']);
                });
                if (!$attachment) {
                    $attachment = Attachment::create(
                        $file['name'], $file['mime'], Attachment::detectType($file['mime']),
                        $file['data'], null, false, $thread->id
                    );
                    if (!$attachment) continue;
                }
                if ($inline) {
                    $url = $attachment->url();
                    $cid = $file['content_id'];
                    // Outlook leaves "[cid:...]" as text when the image was not part of the HTML.
                    $body = str_replace('[cid:'.$cid.']', '<img src="'.$url.'" alt="'.e($file['name']).'" style="max-width:100%">', $body);
                    $body = str_replace('cid:'.$cid, $url, $body);
                    $bodyChanged = true;
                    // Shown in the email body, so not listed again (no extra file card or paperclip).
                    if (!$attachment->embedded) { $attachment->embedded = true; $attachment->save(); }
                } else {
                    $listedFile = true;
                }
            }
            if (!$dryRun) {
                $winmail->embedded = true; // hide winmail.dat; marks it processed
                $winmail->save();
            }
        }

        if (!$dryRun) {
            if ($bodyChanged) $thread->body = $body;
            // Paperclip only when a real file is listed (winmail.dat and inline images are hidden).
            $thread->has_attachments = Attachment::where('thread_id', $thread->id)->where('embedded', false)->exists();
            $thread->save();
            $conversation = $thread->conversation;
            if ($conversation) {
                $threadIds = $conversation->threads()->pluck('id');
                $has = Attachment::whereIn('thread_id', $threadIds)->where('embedded', false)->exists();
                if ((bool) $conversation->has_attachments !== $has) { $conversation->has_attachments = $has; $conversation->save(); }
            }
        }

        return $report;
    }
}
