<?php
// Staging seed: synthetic people and emails only.
// The tests sign in as the staging admin (user 1): name it Alex Owner, alex@test.local.
require (getenv('FS_ROOT') ?: '/var/www/html').'/vendor/autoload.php';
$app = require (getenv('FS_ROOT') ?: '/var/www/html').'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\{Mailbox, User, Customer, Conversation, Thread, Attachment, Folder};

$alex = User::find(1);
function mkuser($first, $last, $email) {
    $u = User::where('email', $email)->first() ?: new User();
    $u->first_name = $first; $u->last_name = $last; $u->email = $email; $u->password = bcrypt('Passw0rd!');
    $u->role = User::ROLE_USER; $u->status = User::STATUS_ACTIVE; $u->save(); return $u;
}
$rae = mkuser('Rae', 'Tester', 'rae@team.test');
$mimi = mkuser('Mimi', 'Ng', 'mimi@team.test');

$m = Mailbox::where('email', 'alex@inbox.test')->first() ?: new Mailbox();
$m->name = 'Alex'; $m->email = 'alex@inbox.test';
$m->out_method = Mailbox::OUT_METHOD_SMTP; $m->out_server = '127.0.0.1'; $m->out_port = 1025; $m->out_encryption = Mailbox::OUT_ENCRYPTION_NONE;
$m->save();

$m->users()->sync([$alex->id, $rae->id, $mimi->id]);
$m->syncPersonalFolders();

// Category folders standing in for the live Custom Folders (type 200).
foreach (['Agency', 'Retail', 'Property', 'Childcare'] as $name) {
    if (!Folder::where('mailbox_id', $m->id)->where('type', 200)->where('meta', 'like', "%$name%")->exists()) {
        $f = new Folder(); $f->mailbox_id = $m->id; $f->type = 200; $f->meta = ['name' => $name]; $f->save();
    }
}

$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
function conv($m, $subject, $customerEmail, $customerName, $userId, $status, $threads) {
    $customer = Customer::create($customerEmail, ['first_name' => explode(' ', $customerName)[0], 'last_name' => explode(' ', $customerName)[1] ?? '']);
    $c = new Conversation();
    $c->type = Conversation::TYPE_EMAIL; $c->subject = $subject; $c->mailbox_id = $m->id;
    $c->customer_id = $customer->id; $c->customer_email = $customerEmail; $c->status = $status;
    $c->state = Conversation::STATE_PUBLISHED; $c->user_id = $userId; $c->source_via = Conversation::PERSON_CUSTOMER;
    $c->source_type = Conversation::SOURCE_TYPE_EMAIL; $c->preview = mb_substr(strip_tags($threads[0]['body']), 0, 200);
    $c->created_by_customer_id = $customer->id; $c->threads_count = 0;
    $c->last_reply_at = $threads[count($threads)-1]['at']; $c->created_at = $threads[0]['at'];
    $c->save();
    $cc = [];
    foreach ($threads as $i => $t) {
        $th = new Thread();
        $th->conversation_id = $c->id; $th->type = $t['type']; $th->status = $status; $th->state = Thread::STATE_PUBLISHED;
        $th->body = $t['body']; $th->first = $i === 0;
        $th->source_via = $t['type'] == Thread::TYPE_CUSTOMER ? Thread::PERSON_CUSTOMER : Thread::PERSON_USER;
        $th->source_type = $t['type'] == Thread::TYPE_CUSTOMER ? Thread::SOURCE_TYPE_EMAIL : Thread::SOURCE_TYPE_WEB;
        $th->created_at = $t['at']; $th->updated_at = $t['at'];
        if ($t['type'] == Thread::TYPE_CUSTOMER) {
            $from = Customer::create($t['from'], ['first_name' => $t['name'] ?? '']);
            $th->customer_id = $from->id; $th->created_by_customer_id = $from->id; $th->from = $t['from'];
        } else {
            $th->created_by_user_id = $t['user']; $th->user_id = $userId; $th->customer_id = $customer->id;
        }
        $th->setTo($t['to'] ?? []); $th->setCc($t['cc'] ?? []);
        if (!empty($t['cc'])) $cc = $t['cc'];
        $th->save();
        foreach ($t['files'] ?? [] as $name => $content) {
            Attachment::create($name, 'application/pdf', null, $content, null, false, $th->id);
            $th->has_attachments = true; $th->save(); $c->has_attachments = true;
        }
    }
    $c->setCc($cc);
    $c->threads_count = count($threads);
    $c->updateFolder(); $c->save();
    return $c;
}
$d = function ($s) { return \Carbon\Carbon::parse($s, 'Australia/Sydney')->setTimezone('UTC'); };
$C = Thread::TYPE_CUSTOMER; $M = Thread::TYPE_MESSAGE; $N = Thread::TYPE_NOTE;
if (!Conversation::where('subject', 'BOQ for 12 Smith St')->exists()) {
    conv($m, 'BOQ for 12 Smith St', 'bob@builder.test', 'Bob Builder', $rae->id, Conversation::STATUS_ACTIVE, [
        ['type' => $C, 'at' => $d('2026-12-05 09:02'), 'from' => 'bob@builder.test', 'name' => 'Bob', 'to' => ['alex@inbox.test'], 'cc' => ['qs@quantity.test'],
            'body' => '<p>Hi Alex, first cut of the BOQ attached. Kitchen joinery is still provisional.</p><p>Bob</p>', 'files' => ['BOQ-v1.pdf' => $pdf]],
        ['type' => $M, 'at' => $d('2026-12-05 11:30'), 'user' => 1, 'to' => ['bob@builder.test'], 'cc' => ['qs@quantity.test'],
            'body' => '<p>Thanks Bob. Can you split electrical out as its own line?</p>'],
        ['type' => $C, 'at' => $d('2026-12-06 14:10'), 'from' => 'qs@quantity.test', 'name' => 'Quinn', 'to' => ['alex@inbox.test'], 'cc' => ['bob@builder.test', 'pm@site.test'],
            'body' => '<p>Alex, revised BOQ v2 with electrical split out. Total is now $412,300.</p><p>Quinn (QS)</p>', 'files' => ['BOQ-v2.pdf' => $pdf, 'electrical-schedule.pdf' => $pdf]],
        ['type' => $N, 'at' => $d('2026-12-06 15:00'), 'user' => $rae->id, 'body' => '<p>v2 is the one for the bank. Need to send it to Mimi for the valuer.</p>'],
        ['type' => $C, 'at' => $d('2026-12-07 08:45'), 'from' => 'bob@builder.test', 'name' => 'Bob', 'to' => ['alex@inbox.test'], 'cc' => ['qs@quantity.test', 'pm@site.test'],
            'body' => '<p>Any feedback on v2? We need sign-off by Friday.</p>'],
    ]);
    conv($m, 'Kiln service booking', 'jo@kilns.test', 'Jo Kiln', $alex->id, Conversation::STATUS_ACTIVE, [
        ['type' => $C, 'at' => $d('2026-12-07 10:00'), 'from' => 'jo@kilns.test', 'to' => ['alex@inbox.test'], 'body' => '<p>Can we book the kiln service for next week?</p>']]);
    conv($m, 'Enrolment question', 'parent@family.test', 'Pat Parent', $mimi->id, Conversation::STATUS_ACTIVE, [
        ['type' => $C, 'at' => $d('2026-12-07 12:00'), 'from' => 'parent@family.test', 'to' => ['alex@inbox.test'], 'body' => '<p>Is there a place for Term 1?</p>']]);
    conv($m, 'Valuation access', 'val@valuers.test', 'Val Uer', $mimi->id, Conversation::STATUS_PENDING, [
        ['type' => $C, 'at' => $d('2026-12-07 13:00'), 'from' => 'val@valuers.test', 'to' => ['alex@inbox.test'], 'body' => '<p>Need access on Thursday.</p>']]);
    conv($m, 'Old invoice', 'acct@supplier.test', 'Acct Supplier', $mimi->id, Conversation::STATUS_CLOSED, [
        ['type' => $C, 'at' => $d('2026-12-01 09:00'), 'from' => 'acct@supplier.test', 'to' => ['alex@inbox.test'], 'body' => '<p>Paid, thanks.</p>']]);
    conv($m, 'New enquiry', 'new@lead.test', 'Nia Lead', null, Conversation::STATUS_ACTIVE, [
        ['type' => $C, 'at' => $d('2026-12-08 08:00'), 'from' => 'new@lead.test', 'to' => ['alex@inbox.test'], 'body' => '<p>Do you run weekend classes?</p>']]);
}
$m->updateFoldersCounters();
echo "mailbox {$m->id}\n";
