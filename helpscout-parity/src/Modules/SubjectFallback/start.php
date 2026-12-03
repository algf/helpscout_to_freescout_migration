<?php
require_once __DIR__.'/Subject.php';

\Eventy::addAction('conversation.created_by_customer', function ($conversation, $thread = null) {
    try {
        \Modules\SubjectFallback\Subject::apply($conversation, $thread);
    } catch (\Throwable $e) {
        \Helper::logException($e, '[SubjectFallback]');
    }
}, 6, 2);
