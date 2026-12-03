<?php

namespace Modules\SubjectFallback;

/** First line of the message text, used when an email arrives with no subject (Andrew, 3 Dec 2026). */
class Subject
{
    public static function fromBody($html)
    {
        $html = preg_replace('/<(style|script|head)[^>]*>.*?<\/\1>/is', ' ', (string) $html);
        $html = preg_replace('/<\s*(br|\/p|\/div|\/li|\/tr|\/h\d)\b[^>]*>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $line));
            if (mb_strlen($line) < 2) continue;
            // Skip greetings and sign-offs ("Hi Andrew,", "Warm Regards,").
            if (preg_match('/^(hi|hello|hey|dear|good (morning|afternoon|evening)|warm regards|kind regards|best regards|regards|thanks|thank you|cheers|sent from|get outlook)\b/iu', $line)) continue;
            if (mb_strlen($line) > 80) {
                $cut = mb_substr($line, 0, 80);
                $space = mb_strrpos($cut, ' ');
                $line = ($space > 40 ? mb_substr($cut, 0, $space) : $cut).'…';
            }
            return $line;
        }
        return '';
    }

    /** Sets the subject when it is empty. Returns the new subject, or '' when nothing changed. */
    public static function apply($conversation, $thread = null, $dryRun = false)
    {
        if (!$conversation || trim((string) $conversation->subject) !== '') return '';
        $thread = $thread ?: $conversation->threads()->whereIn('type', [\App\Thread::TYPE_CUSTOMER, \App\Thread::TYPE_MESSAGE])->orderBy('id')->first();
        if (!$thread) return '';
        $subject = self::fromBody($thread->body);
        if ($subject === '') return '';
        if (!$dryRun) {
            $conversation->subject = $subject;
            $conversation->save();
        }
        return $subject;
    }
}
