<?php
// Give existing no-subject emails the first line of their message as subject.
//   php Modules/SubjectFallback/repair.php           report only (default)
//   php Modules/SubjectFallback/repair.php --apply   save
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require_once __DIR__.'/Subject.php';
$apply = isset(getopt('', ['apply'])['apply']);
$count = 0; $set = 0;
\App\Conversation::where(function ($q) { $q->whereNull('subject')->orWhere('subject', ''); })
    ->where('state', \App\Conversation::STATE_PUBLISHED)->orderBy('id')
    ->chunk(200, function ($conversations) use ($apply, &$count, &$set) {
        foreach ($conversations as $conversation) {
            $count++;
            $subject = \Modules\SubjectFallback\Subject::apply($conversation, null, !$apply);
            if ($subject !== '') $set++;
            echo "#{$conversation->id}: ".($subject !== '' ? $subject : '(no text found)')."\n";
        }
    });
echo ($apply ? 'APPLIED' : 'REPORT ONLY (use --apply to save)').": $set of $count conversations\n";
