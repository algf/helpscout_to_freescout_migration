<?php
namespace Modules\MailArrival;
final class Version
{
    public static function forMailbox($id)
    {
        if (
            !in_array((int) $id, [1, 2, 3], true) ||
            !\Schema::hasTable('mail_arrival_versions')
        ) {
            return '0';
        }
        return (string) (\DB::table('mail_arrival_versions')
            ->where('mailbox_id', (int) $id)
            ->value('version') ?:
        0);
    }
    public static function bump($id)
    {
        \DB::statement(
            'INSERT INTO mail_arrival_versions (mailbox_id, version) VALUES (?, 1) ON DUPLICATE KEY UPDATE version=version+1',
            [(int) $id]
        );
    }
    // Sync heartbeat for the inbox status pill. Written by run.php after each
    // poll; never allowed to break a poll.
    // $backlog: the poll filled its whole batch, so more mail is still waiting.
    public static function markSync($id, $ok, $backlog = false)
    {
        try {
            \DB::table('options')->updateOrInsert(
                ['name' => 'mail_arrival_sync_' . ($ok ? 'ok' : 'fail') . '_' . (int) $id],
                ['value' => (string) time()]
            );
            if ($ok) {
                \DB::table('options')->updateOrInsert(
                    ['name' => 'mail_arrival_sync_backlog_' . (int) $id],
                    ['value' => $backlog ? (string) time() : '0']
                );
            }
        } catch (\Throwable $e) {
        }
    }
    public static function syncInfo($id)
    {
        $read = function ($kind) use ($id) {
            try {
                $v = \DB::table('options')
                    ->where('name', 'mail_arrival_sync_' . $kind . '_' . (int) $id)
                    ->value('value');
            } catch (\Throwable $e) {
                $v = null;
            }
            return $v !== null && ctype_digit((string) $v) ? (int) $v : null;
        };
        return ['synced_at' => $read('ok'), 'failed_at' => $read('fail'), 'backlog_at' => $read('backlog') ?: null, 'server_now' => time()];
    }
}
