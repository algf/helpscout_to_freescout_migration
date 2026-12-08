<?php
// Mailbox settings save fix (Andrew, 8 Dec 2026).
//
// Core refuses to save a mailbox's settings whenever a user has the same email as the mailbox ("There is a user with
// such email. Users and mailboxes can not have the same email addresses."), even when the email was not changed.
// A personal mailbox (e.g. andrew@... with user andrew@...) could then never be saved. Core has no hook for that
// check, so this middleware handles the one request: a POST to mailbox/settings/{id} whose email is the mailbox's
// own, unchanged email. Inside a database transaction it gives that user a throwaway email, runs the normal save,
// then puts the real email back before committing. Other requests never see the change (it is never committed).
// Changing a mailbox TO a user's email is still refused by core, as before.
namespace PersonFolders;

class MailboxEmailGuard
{
    public function handle($request, \Closure $next)
    {
        if (!$request->isMethod('post') || !preg_match('#(^|/)mailbox/settings/(\d+)$#', $request->path(), $m)) {
            return $next($request);
        }
        $mailbox = \App\Mailbox::find((int) $m[2]);
        if (!$mailbox) {
            return $next($request);
        }
        $submitted = strtolower(trim((string) $request->input('email', $mailbox->email)));
        if ($submitted === '' || $submitted !== strtolower(trim((string) $mailbox->email))) {
            return $next($request);
        }
        $user = \DB::table('users')->whereRaw('LOWER(email) = ?', [$submitted])->first(['id', 'email']);
        if (!$user) {
            return $next($request);
        }
        $placeholder = 'mailbox-save-'.$user->id.'-'.bin2hex(random_bytes(6)).'@settings.invalid';
        \DB::beginTransaction();
        try {
            \DB::table('users')->where('id', $user->id)->update(['email' => $placeholder]);
            $response = $next($request);
        } finally {
            // Always restore inside the same transaction, then commit the save itself.
            \DB::table('users')->where('id', $user->id)->update(['email' => $user->email]);
            \DB::commit();
        }
        return $response;
    }
}
