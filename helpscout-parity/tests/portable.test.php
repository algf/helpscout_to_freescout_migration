<?php
// Portable checks for the 3 Dec 2026 release. Run: php helpscout-parity/tests/portable.test.php
// Needs only PHP 8 with mbstring. All data is synthetic.
require __DIR__.'/../src/Modules/WinmailAttachments/Tnef.php';
require __DIR__.'/../src/Modules/SubjectFallback/Subject.php';

use Modules\WinmailAttachments\Tnef;
use Modules\SubjectFallback\Subject;

$failures = 0; $checks = 0;
function check($label, $ok) { global $failures, $checks; $checks++; if (!$ok) { $failures++; echo "FAIL $label\n"; } }

// Build an Outlook-style winmail.dat: a PDF with a Unicode long name and an inline PNG with a content ID.
function attr($level, $id, $data) { $sum = 0; foreach (str_split($data) as $c) $sum += ord($c); return chr($level).pack('V', $id).pack('V', strlen($data)).$data.pack('v', $sum & 0xFFFF); }
function pad4($s) { return $s.str_repeat("\0", (4 - strlen($s) % 4) % 4); }
function str8($id, $s) { $s .= "\0"; return pack('v', 0x001E).pack('v', $id).pack('V', 1).pack('V', strlen($s)).pad4($s); }
function uni($id, $s) { $u = mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')."\0\0"; return pack('v', 0x001F).pack('v', $id).pack('V', 1).pack('V', strlen($u)).pad4($u); }
function tnef(array $files) {
    $t = pack('V', 0x223E9F78).pack('v', 1);
    $t .= attr(1, 0x00089006, pack('V', 0)); // a message-level attribute, ignored
    foreach ($files as [$name, $short, $mime, $cid, $data]) {
        $t .= attr(2, 0x00069002, str_repeat("\0", 14)).attr(2, 0x00018010, $short."\0").attr(2, 0x0006800F, $data);
        $props = [uni(0x3707, $name), str8(0x370E, $mime)];
        if ($cid) $props[] = str8(0x3712, '<'.$cid.'>');
        $t .= attr(2, 0x00069005, pack('V', count($props)).implode('', $props));
    }
    return $t;
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$bin = tnef([
    ['Insurance certificate & cover 2026.pdf', 'CERTIF~1.PDF', 'application/pdf', '', "%PDF-1.4\n% test\n"],
    ['logo.png', 'LOGO.PNG', 'image/png', 'logo-cid-1', $png],
]);

check('recognises TNEF', Tnef::isTnef($bin));
check('rejects other files', !Tnef::isTnef("%PDF-1.4"));
$files = Tnef::extract($bin);
check('two files', count($files) === 2);
check('long Unicode name, last letter intact', ($files[0]['name'] ?? '') === 'Insurance certificate & cover 2026.pdf');
check('PDF bytes', ($files[0]['data'] ?? '') === "%PDF-1.4\n% test\n");
check('PDF type', ($files[0]['mime'] ?? '') === 'application/pdf');
check('no content ID on the PDF', ($files[0]['content_id'] ?? 'x') === '');
check('PNG content ID without brackets', ($files[1]['content_id'] ?? '') === 'logo-cid-1');
check('PNG bytes', ($files[1]['data'] ?? '') === $png);
check('truncated file gives no error', is_array(Tnef::extract(substr($bin, 0, 60))));
check('text-only TNEF has no files', Tnef::extract(pack('V', 0x223E9F78).pack('v', 1).attr(1, 0x00089006, pack('V', 0))) === []);
check('unsafe names are cleaned', Tnef::safeName('..\\..\\evil.pdf') === 'evil.pdf');

// Subject fallback: first real line, skipping greetings and sign-offs, at most 80 characters.
check('first line', Subject::fromBody('<div>Insurance certificate</div><div><br></div><div>Warm Regards,</div>') === 'Insurance certificate');
check('skips greeting', Subject::fromBody('<p>Hi Andrew,</p><p>Can you please help?</p>') === 'Can you please help?');
check('skips sign-off first', Subject::fromBody('<p>Warm Regards,</p><p>Sam</p>') === 'Sam');
check('decodes entities and spaces', Subject::fromBody('<p>&nbsp;</p><p>Fish &amp; chips</p>') === 'Fish & chips');
$long = Subject::fromBody('<p>'.str_repeat('word ', 30).'</p>');
check('long line cut at a word with an ellipsis', mb_strlen($long) <= 81 && substr($long, -3) === '…');
check('no text gives empty', Subject::fromBody('<p> </p>') === '');
check('ignores style blocks', Subject::fromBody('<style>p{color:red}</style><p>Real text</p>') === 'Real text');

echo ($failures ? "FAILED $failures of $checks" : "PASS $checks checks")."\n";
exit($failures ? 1 : 0);
