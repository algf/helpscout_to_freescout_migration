<?php
// Admin helper run inside the FreeScout container: php hsc-admin.php <root> <preflight|enable|disable> [mailbox-email]
// preflight changes nothing. enable/disable only touch the modules and options rows named below.
[$self, $root, $cmd] = array_pad($argv, 3, null);
$email = strtolower(trim($argv[3] ?? ''));
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function out($s) { echo $s.PHP_EOL; }
$mods = ['personfolders', 'helpscoutcompose'];

if ($cmd === 'preflight' || $cmd === 'enable') {
    $mailbox = \App\Mailbox::whereRaw('LOWER(email) = ?', [$email])->first();
    if (!$mailbox) { out("STOP: no mailbox with address $email. Mailboxes: ".\App\Mailbox::pluck('email')->implode(', ')); exit(2); }
    out("Mailbox #{$mailbox->id} {$mailbox->name} <{$mailbox->email}>");
    out('Person folders will be created for: '.$mailbox->usersAssignable(false)->map(function ($u) { return $u->getFullName().' <'.$u->email.'>'; })->implode(', '));
    $custom = \App\Folder::where('mailbox_id', $mailbox->id)->where('type', 200)->get();
    out('Custom folders that will be HIDDEN (not deleted): '.($custom->map(function ($f) { $m = is_array($f->meta) ? $f->meta : (json_decode($f->meta, true) ?: []); return '#'.$f->id.' '.($m['name'] ?? '?'); })->implode(', ') ?: 'none'));
    out('Current option values: personfolders.mailboxes="'.\Option::get('personfolders.mailboxes', '').'" personfolders.hide_custom="'.\Option::get('personfolders.hide_custom', '').'"');
    foreach ($mods as $m) out("Module $m row: ".json_encode(\DB::table('modules')->where('alias', $m)->first()));
    if ($cmd === 'preflight') exit(0);
    foreach ($mods as $m) {
        \DB::table('modules')->updateOrInsert(['alias' => $m], ['active' => 1, 'activated' => 1]);
    }
    \Option::set('personfolders.mailboxes', $mailbox->email);
    \Option::set('personfolders.hide_custom', $mailbox->email);
    out('ENABLED for '.$mailbox->email);
    exit(0);
}
if ($cmd === 'disable') {
    \DB::table('modules')->whereIn('alias', $mods)->update(['active' => 0]);
    \Option::remove('personfolders.mailboxes');
    \Option::remove('personfolders.hide_custom');
    // Person folders are only meaningful to the module; remove them so nothing orphaned shows.
    $n = \App\Folder::where('type', 210)->delete();
    out("DISABLED; removed $n person folders. Custom folders are visible again.");
    exit(0);
}
out('usage: php hsc-admin.php <root> <preflight|enable|disable> [mailbox-email]'); exit(1);
