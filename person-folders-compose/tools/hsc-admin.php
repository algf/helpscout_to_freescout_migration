<?php
// Admin helper run inside the FreeScout container:
//   php hsc-admin.php <root> <preflight|enable|disable> [mailbox-email] [hide-folder-names] [skip-user-emails]
// Names and emails are comma separated; an empty hide list hides every Custom Folder.
// preflight changes nothing. enable/disable only touch the modules and options rows named below.
[$self, $root, $cmd] = array_pad($argv, 3, null);
$email = strtolower(trim($argv[3] ?? ''));
$norm = function ($v) { return implode(',', array_values(array_filter(array_map('trim', explode(',', strtolower((string) $v)))))); };
$hide = $norm($argv[4] ?? '');
$skip = $norm($argv[5] ?? '');
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function out($s) { echo $s.PHP_EOL; }
$mods = ['personfolders', 'helpscoutcompose'];

if ($cmd === 'preflight' || $cmd === 'enable') {
    $mailbox = \App\Mailbox::whereRaw('LOWER(email) = ?', [$email])->first();
    if (!$mailbox) { out("STOP: no mailbox with address $email. Mailboxes: ".\App\Mailbox::pluck('email')->implode(', ')); exit(2); }
    out("Mailbox #{$mailbox->id} {$mailbox->name} <{$mailbox->email}>");
    $skipList = $skip === '' ? [] : explode(',', $skip);
    $hideList = $hide === '' ? [] : explode(',', $hide);
    $fmt = function ($u) { return $u->getFullName().' <'.$u->email.'>'; };
    $users = $mailbox->usersAssignable(false);
    $get = $users->reject(function ($u) use ($skipList) { return in_array(strtolower($u->email), $skipList, true); });
    $skipped = $users->filter(function ($u) use ($skipList) { return in_array(strtolower($u->email), $skipList, true); });
    out('Person folders will be created for: '.($get->map($fmt)->implode(', ') ?: 'nobody'));
    out('No folder (skipped): '.($skipped->map($fmt)->implode(', ') ?: 'nobody'));
    foreach (array_diff($skipList, $users->pluck('email')->map(function ($e) { return strtolower($e); })->all()) as $e) out("WARNING: skip address $e is not a user of this mailbox");
    $name = function ($f) { $m = is_array($f->meta) ? $f->meta : (json_decode($f->meta, true) ?: []); return (string) ($m['name'] ?? '?'); };
    $custom = \App\Folder::where('mailbox_id', $mailbox->id)->where('type', 200)->get();
    $isHidden = function ($f) use ($hideList, $name) { return !$hideList || in_array(strtolower(trim($name($f))), $hideList, true); };
    $label = function ($f) use ($name) { return '#'.$f->id.' '.$name($f); };
    out('Custom folders that will be HIDDEN (not deleted): '.($custom->filter($isHidden)->map($label)->implode(', ') ?: 'none'));
    out('Custom folders that STAY visible: '.($custom->reject($isHidden)->map($label)->implode(', ') ?: 'none'));
    $known = $custom->map(function ($f) use ($name) { return strtolower(trim($name($f))); })->all();
    foreach (array_diff($hideList, $known) as $n) out("WARNING: no custom folder called '$n' in this mailbox");
    out('Current option values: personfolders.mailboxes="'.\Option::get('personfolders.mailboxes', '').'" personfolders.hide_custom="'.\Option::get('personfolders.hide_custom', '').'" personfolders.hide_names="'.\Option::get('personfolders.hide_names', '').'" personfolders.skip_users="'.\Option::get('personfolders.skip_users', '').'"');
    foreach ($mods as $m) out("Module $m row: ".json_encode(\DB::table('modules')->where('alias', $m)->first()));
    if ($cmd === 'preflight') exit(0);
    foreach ($mods as $m) {
        \DB::table('modules')->updateOrInsert(['alias' => $m], ['active' => 1, 'activated' => 1]);
    }
    \Option::set('personfolders.mailboxes', $mailbox->email);
    \Option::set('personfolders.hide_custom', $mailbox->email);
    \Option::set('personfolders.hide_names', $hide);
    \Option::set('personfolders.skip_users', $skip);
    // Remove an existing folder for anyone now skipped; the sidebar creates the rest on next load.
    if ($skipList) {
        \App\Folder::where('mailbox_id', $mailbox->id)->where('type', 210)->whereIn('user_id', $skipped->pluck('id'))->delete();
    }
    out('ENABLED for '.$mailbox->email);
    exit(0);
}
if ($cmd === 'disable') {
    \DB::table('modules')->whereIn('alias', $mods)->update(['active' => 0]);
    \Option::remove('personfolders.mailboxes');
    \Option::remove('personfolders.hide_custom');
    \Option::remove('personfolders.hide_names');
    \Option::remove('personfolders.skip_users');
    // Person folders are only meaningful to the module; remove them so nothing orphaned shows.
    $n = \App\Folder::where('type', 210)->delete();
    out("DISABLED; removed $n person folders. Custom folders are visible again.");
    exit(0);
}
out('usage: php hsc-admin.php <root> <preflight|enable|disable> [mailbox-email] [hide-folder-names] [skip-user-emails]'); exit(1);
