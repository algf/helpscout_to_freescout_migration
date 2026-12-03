<?php
// Help Scout look and feel. Presentation only: stylesheets, fonts and one small class hook.
// Deactivate the module to restore the stock FreeScout look instantly.
namespace HelpScoutTheme;

\Eventy::addFilter('stylesheets', function ($styles) {
    $base = \Module::getPublicPath('helpscouttheme');
    // After core and module styles, so equal-specificity rules resolve to the theme.
    $styles[] = $base.'/css/icons.css';
    $styles[] = $base.'/css/theme.css';
    return $styles;
}, 90, 1);

\Eventy::addAction('layout.head', function () {
    foreach (['400', '500', '700'] as $weight) {
        $href = asset('modules/helpscouttheme/fonts/hanken-grotesk-latin-'.$weight.'-normal.woff2');
        echo '<link rel="preload" as="font" type="font/woff2" crossorigin href="'.e($href).'">';
    }
}, 5, 0);

// Privacy mode (issue #135): hides message text and contact details for screenshots and screen sharing. The choice is
// kept in this browser; setting the class in <head> means a page never shows content before the mask applies.
\Eventy::addAction('layout.head', function () {
    echo '<script '.\Helper::cspNonceAttr().'>try{if(localStorage.getItem("hs-privacy")==="1")document.documentElement.classList.add("hs-privacy")}catch(e){}</script>';
}, 6, 0);
\Eventy::addAction('menu_right.user.after_profile', function () {
    echo '<li><a href="#" class="hs-privacy-toggle" role="button" aria-pressed="false"><i class="glyphicon glyphicon-eye-close" aria-hidden="true"></i> <span class="hs-privacy-label">Privacy mode</span></a></li>';
}, 20, 0);

// Saved drafts show who they go to, like a sent message (issue #136). Stock FreeScout renders no recipients for a
// draft, so a Cc could only be checked by opening Edit. No From alias means the draft sends from the mailbox address.
\Eventy::addAction('thread.after_header', function ($thread, $loop = null, $threads = null, $conversation = null, $mailbox = null) {
    if ($thread->type != \App\Thread::TYPE_MESSAGE || $thread->state != \App\Thread::STATE_DRAFT) return;
    $mailbox = $mailbox ?: optional($conversation)->mailbox;
    $lines = [
        __('From') => $thread->from ?: optional($mailbox)->email,
        __('To') => implode(', ', $thread->getToArray()),
        __('Cc') => implode(', ', $thread->getCcArray()),
        __('Bcc') => implode(', ', $thread->getBccArray()),
    ];
    $html = '';
    foreach ($lines as $label => $value) {
        if ($value) $html .= '<div><strong>'.e($label).':</strong> '.e($value).'</div>';
    }
    if ($html) echo '<div class="thread-recipients hs-draft-recipients">'.$html.'</div>';
}, 20, 5);

// Small presentation script (list header). Runs inside the layout's nonce'd script block.
\Eventy::addAction('javascript', function () {
    if (!\Helper::isPrint()) echo file_get_contents(__DIR__.'/Public/js/theme.js');
}, 50, 0);

// Andrew, 3 Dec 2026: one date column named for what it shows. In open folders FreeScout's "Waiting Since" is the time
// of the last email received or sent (last_reply_at). Closed, Drafts and Deleted keep their own titles.
\Eventy::addFilter('conversations_table.column_title_date', function ($title) {
    return $title === __('Waiting Since') ? 'Last activity' : $title;
}, 90, 1);

// Help Scout's navy for the mobile browser bar and installed web app.
\Eventy::addFilter('layout.theme_color', function () { return '#1c2674'; }, 20, 1);

// Pages get a stable class so settings screens can use the light page background.
\Eventy::addAction('body.class', function () {
    echo ' hs-theme';
    $route = \Route::currentRouteName() ?: '';
    if ($route === 'dashboard') echo ' hs-dashboard';
    if ($route && !in_array($route, ['mailboxes.view', 'mailboxes.view.folder', 'conversations.view', 'conversations.search', 'conversations.create', 'conversations.clone_ticket'], true)) {
        echo ' hs-page';
    }
}, 20, 0);
