<?php
// Repair existing emails whose files are stuck inside winmail.dat.
//   php Modules/WinmailAttachments/repair.php            report only (default, changes nothing)
//   php Modules/WinmailAttachments/repair.php --apply    unpack and save
//   --conversation=ID    limit to one conversation
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require_once __DIR__.'/Tnef.php';
require_once __DIR__.'/Extractor.php';

$args = getopt('', ['apply', 'conversation:']);
$apply = isset($args['apply']);
$only = isset($args['conversation']) ? (int) $args['conversation'] : null;

$query = \App\Attachment::where('embedded', false)
    ->where(function ($q) {
        $q->whereRaw('LOWER(file_name) = ?', ['winmail.dat'])->orWhere('mime_type', 'like', '%ms-tnef%');
    });
if ($only) {
    $query->whereIn('thread_id', \App\Thread::where('conversation_id', $only)->pluck('id'));
}
$threadIds = $query->pluck('thread_id')->unique()->values();

$totals = ['threads' => 0, 'files' => 0, 'inline' => 0, 'skipped' => 0, 'errors' => 0];
foreach ($threadIds as $threadId) {
    $thread = \App\Thread::find($threadId);
    if (!$thread) continue;
    $totals['threads']++;
    try {
        $report = \Modules\WinmailAttachments\Extractor::process($thread, !$apply);
    } catch (\Throwable $e) {
        $totals['errors']++;
        echo "#{$thread->conversation_id} thread {$thread->id}: ERROR ".$e->getMessage()."\n";
        continue;
    }
    if (!$report['files']) $totals['skipped']++;
    $names = [];
    foreach ($report['files'] as $file) {
        $totals['files']++;
        if ($file['inline']) $totals['inline']++;
        $names[] = $file['name'].($file['inline'] ? ' (inline)' : '').' '.round($file['size'] / 1024).' KB';
    }
    echo "#{$thread->conversation_id} thread {$thread->id}: ".($names ? implode('; ', $names) : 'skipped: '.$report['skipped'])."\n";
}
echo ($apply ? 'APPLIED' : 'REPORT ONLY (use --apply to save)').': '.json_encode($totals)."\n";
