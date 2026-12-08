(function () {
    'use strict';
    function start() {
        var $ = window.jQuery;
        var root = document.getElementById('conv-layout-main');
        var block = document.querySelector('.conv-reply-block');
        if (!$ || !root || !block || block.dataset.composerReady ||
            document.body.classList.contains('print') ||
            (typeof isChatMode === 'function' && isChatMode())) return;
        block.dataset.composerReady = 'true';
        block.classList.add('cc-composer');
        block.setAttribute('aria-label', 'Conversation composer');
        var form = block.querySelector('.form-reply');
        var modes = {}, busy = false;
        // Andrew, 8 Dec 2026: Forward can carry one message (chosen from that message) or the whole conversation.
        // The hidden field names the message; empty means the whole conversation. HelpScoutCompose reads it.
        if (!form.querySelector('[name="hsc_forward_thread_id"]')) {
            var target = document.createElement('input');
            target.type = 'hidden'; target.name = 'hsc_forward_thread_id'; target.value = '';
            form.appendChild(target);
        }
        var forwardLabels = {};
        function forwardTarget(state) { return String(state ? (state.values.hsc_forward_thread_id || '') : (field('hsc_forward_thread_id').val() || '')); }
        function forwardName(id) { return id ? 'one message (' + (forwardLabels[id] || 'selected message') + ')' : 'the whole conversation'; }
        var bar = document.createElement('div');
        bar.className = 'cc-mode-bar';
        bar.innerHTML = '<div class="cc-modes" role="group" aria-label="Message type">' +
            '<button type="button" data-cc-mode="reply" aria-pressed="false">Reply</button>' +
            '<button type="button" data-cc-mode="note" aria-pressed="false">Note</button>' +
            '<button type="button" data-cc-mode="forward" class="cc-collapsed-only" aria-pressed="false">Forward</button></div>' +
            '<span class="cc-mode-hint" role="status"></span>';
        block.prepend(bar);
        var hint = bar.querySelector('.cc-mode-hint');
        // Andrew, 3 Dec 2026: like Help Scout, the editor stays closed until Reply, Note or Forward is clicked.
        // The form is still prepared underneath, so drafts, modes and sending work exactly as before.
        function hasDraft() {
            return !!(field('body').val() || field('thread_id').val() || block.querySelector('.attachment-loaded'));
        }
        function collapse() { if (!hasDraft()) block.classList.add('cc-collapsed'); }
        function expand() { block.classList.remove('cc-collapsed'); }
        function mode() { return block.classList.contains('conv-forward-block') ? 'forward' : block.classList.contains('conv-note-block') ? 'note' : 'reply'; }
        function field(name) { return $(form).find('[name="' + name + '"]'); }
        function capture() {
            var values = {};
            $(form).find('input,select,textarea').not('[type="file"],[name="_token"]').each(function () {
                if (this.name && !this.closest('.attachments-upload')) values[this.name] = $(this).val();
            });
            values.body = $('#body').summernote('code');
            return { values: values, attachments: null, changed: fs_reply_changed };
        }
        function paint() {
            var current = mode();
            bar.querySelectorAll('button').forEach(function (button) {
                button.setAttribute('aria-pressed', String(button.dataset.ccMode === current));
                button.disabled = busy;
            });
            hint.textContent = busy ? 'Saving…' : current === 'note' ? 'Internal note · Only your team' : current === 'forward' ? 'Forwarding ' + forwardName(forwardTarget()) : 'Reply to customer';
            block.dataset.ccMode = current;
            block.dataset.ccNativeMode = field('is_note').val() ? 'note' : 'reply';
        }
        function keepAtBottom() {
            if (root.lastElementChild !== block) root.appendChild(block);
        }
        keepAtBottom();
        // The timeline can append newly loaded messages. Keep the original editor after them.
        new MutationObserver(keepAtBottom).observe(root, { childList: true });
        new MutationObserver(function () {
            // Native discard clears the body and hides the editor. Reopen an empty
            // composer, without restoring the discarded mode or its draft id.
            if (!busy && block.classList.contains('hidden') && !field('body').val() &&
                !$('.conv-action-block').not(block).filter(':visible').length) {
                delete modes[mode()];
                field('thread_id').val('');
                $(block).find('.attachments-upload').empty().append($('<ul>'));
                block.classList.remove('hidden');
                collapse();
            }
            paint();
        }).observe(block, { attributes: true, attributeFilter: ['class'] });
        function waitForSave() {
            return new Promise(function (resolve, reject) {
                var deadline = Date.now() + 15000;
                function check() {
                    if (!fs_processing_save_draft && !$.active) return resolve();
                    if (Date.now() > deadline) return reject(new Error('Draft is still saving. Try again shortly.'));
                    setTimeout(check, 50);
                }
                check();
            });
        }
        async function park() {
            if (upload_in_progress || fs_processing_send_reply) throw new Error('Wait for the current upload or send to finish.');
            await waitForSave();
            // Flush the native debounced change before saving this mode.
            if (fs_editor_change_timeout && fs_editor_change_timeout !== -1) {
                clearTimeout(fs_editor_change_timeout);
                fs_editor_change_timeout = null;
                fs_reply_changed = true;
            }
            if (mode() === 'note') {
                rememberNote();
            } else if (fs_reply_changed && (field('body').val() || field('thread_id').val() || block.querySelector('.attachment-loaded'))) {
                saveDraft(false, true, true);
                await waitForSave();
                if (fs_reply_changed) throw new Error('Draft could not be saved. Your text is still here.');
            }
            var state = capture();
            state.attachments = $(block).find('.attachments-upload').children().detach();
            modes[mode()] = state;
        }
        function restore(target) {
            var state = modes[target];
            if (!state) {
                state = capture();
                state.values.body = '';
                state.values.thread_id = '';
                state.values.saved_reply_id = '';
                state.values.subtype = '';
                state.values.conv_history = '';
                state.values.status = field('status').attr(target === 'note' ? 'data-note-status' : 'data-reply-status');
                state.values.user_id = target === 'note' ? String(getConvData('user_id')) : field('user_id').find('[data-default="true"]').val();
                state.changed = false;
                state.attachments = null;
            }
            block.classList.remove('hidden', 'conv-note-block', 'conv-forward-block');
            block.classList.toggle('conv-note-block', target === 'note');
            block.classList.toggle('conv-forward-block', target === 'forward');
            Object.keys(state.values).forEach(function (name) {
                if (name !== 'body') field(name).val(state.values[name]).trigger('change.select2');
            });
            field('is_note').val(target === 'note' ? '1' : '');
            if (target !== 'forward') field('hsc_forward_thread_id').val('');
            $(block).find('.attachments-upload').empty().append(state.attachments || $('<ul>'));
            setReplyBody(state.values.body);
            if (fs_editor_change_timeout && fs_editor_change_timeout !== -1) clearTimeout(fs_editor_change_timeout);
            fs_editor_change_timeout = null;
            fs_reply_changed = state.changed;
            // The reply To picker must not be submitted with a forward: core would save it as the forward's recipient.
            $('#to').toggleClass('hidden', target === 'forward').prop('disabled', target === 'forward');
            $('#to_email').toggleClass('hidden parsley-exclude', target !== 'forward').next('.select2').toggle(target === 'forward');
            $('.conv-action').addClass('inactive');
            $(target === 'note' ? '.conv-add-note' : '.conv-reply').removeClass('inactive');
            paint();
        }
        function loadMessageAttachments(id) {
            var data = document.getElementById('hsc-data');
            var url = data && JSON.parse(data.textContent).attachmentsUrl;
            if (!url) return;
            fsAjax({ thread_id: id }, url, function (response) {
                if (response && response.status === 'success') {
                    showAttachments(response.data);
                    // Saving now stops the copies multiplying, as core does for a whole-conversation forward.
                    saveDraft(false, true);
                } else showAjaxResult(response);
            }, true);
        }
        async function switchMode(target, forwardEvent, threadId) {
            if (busy) return;
            var retarget = false;
            if (target === 'forward') {
                // One forward at a time, like Help Scout: a forward that is open or parked keeps its target.
                var wanted = String(threadId || '');
                var existing = mode() === 'forward' && !block.classList.contains('hidden') ? forwardTarget() : modes.forward ? forwardTarget(modes.forward) : null;
                if (existing !== null && existing !== wanted) {
                    var started = mode() === 'forward' ? hasDraft() : true;
                    if (started) {
                        showFloatingAlert('error', 'You are already forwarding ' + forwardName(existing) + '. Send or discard that forward first.');
                        if (mode() !== 'forward') switchMode('forward', forwardEvent, existing);
                        return;
                    }
                    // Nothing written yet: drop the empty forward and start one for the new target.
                    delete modes.forward;
                    retarget = true;
                }
                if (wanted && threadId && arguments[3]) forwardLabels[wanted] = arguments[3];
            }
            if (!retarget && target === mode() && !block.classList.contains('hidden')) {
                field('is_note').val(target === 'note' ? '1' : '');
                paint();
                $('#body').summernote('focus');
                block.scrollIntoView({ block: 'nearest' });
                return;
            }
            busy = true;
            paint();
            $('#body').summernote('disable');
            try {
                if (!(retarget && mode() === 'forward')) await park();
                if (target === 'forward' && (!modes.forward || retarget)) {
                    delete modes.forward;
                    var one = String(threadId || '');
                    block.classList.add('hidden');
                    var upload = $(block).find('.attachments-upload');
                    upload.append($('<ul>'));
                    // Core loads every attachment in the conversation once per page; a single message loads its own.
                    upload.toggleClass('forward-attachments-loaded', !!one);
                    setReplyBody('');
                    fs_reply_changed = false;
                    forwardConversation(forwardEvent);
                    $('#to').prop('disabled', true);
                    field('hsc_forward_thread_id').val(one);
                    if (one) loadMessageAttachments(one);
                    await waitForSave();
                } else restore(target);
            } catch (error) {
                hint.textContent = error.message;
                busy = false;
                bar.querySelectorAll('button').forEach(function (button) { button.disabled = false; });
                $('#body').summernote('enable');
                return;
            }
            busy = false;
            paint();
            $('#body').summernote('enable');
            $('#body').summernote('focus');
            block.scrollIntoView({ block: 'nearest' });
        }
        // Capture before FreeScout's native handlers, which deliberately refuse mode switching.
        document.addEventListener('click', function (event) {
            // The composer container also has data-cc-mode. Only mode buttons
            // may intercept clicks; Send and the editor controls stay native.
            var button = event.target.closest('button[data-cc-mode],.conv-reply,.conv-add-note,.conv-forward,.switch-to-note');
            if (!button) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            expand();
            // Forward (pill, toolbar or F) returns to the forward in progress, whatever it carries; with none open it
            // forwards the whole conversation. Only a message's own Forward link picks a single message.
            var keep = (button.dataset.ccMode === 'forward' || button.classList.contains('conv-forward')) ? (mode() === 'forward' && !block.classList.contains('hidden') ? forwardTarget() : modes.forward ? forwardTarget(modes.forward) : '') : '';
            switchMode(button.dataset.ccMode || ((button.classList.contains('conv-add-note') || button.classList.contains('switch-to-note')) ? 'note' : button.classList.contains('conv-forward') ? 'forward' : 'reply'), event, keep);
        }, true);
        window.ccComposer = {
            forwardMessage: function (id, label) { expand(); switchMode('forward', null, String(id), label); },
            labelFor: function (id, label) { if (id && label) forwardLabels[String(id)] = label; paint(); },
            mode: mode,
            paint: paint
        };
        // Edit on a saved draft loads it into this editor: open it (it stayed collapsed, so Edit looked dead).
        // Bubble phase, after core has started loading the draft; the reply block is shown by core once it arrives.
        document.addEventListener('click', function (event) {
            if (!event.target.closest('.edit-draft-trigger')) return;
            expand();
            setTimeout(paint, 0);
        });
        // Refuse submission if another module changes the native mode behind the
        // visible toggle, or a switch is still in progress.
        if (typeof fsAddFilter === 'function') fsAddFilter('conversation.can_submit', function (allowed) {
            var matches = (mode() === 'note') === !!field('is_note').val();
            if (busy || !matches) {
                showFloatingAlert('error', 'Message mode is changing. Select Reply or Note again before sending.');
                return false;
            }
            return allowed;
        });
        // Existing restored notes/drafts take precedence over automatic opening.
        if (block.classList.contains('hidden') && !new URLSearchParams(location.search).has('show_draft')) {
            var x = window.scrollX, y = window.scrollY, focused = document.activeElement;
            prepareReplyForm();
            showReplyForm();
            // Initialisation is not an edit, including conversations with a To selector.
            if (!field('body').val()) {
                if (fs_editor_change_timeout && fs_editor_change_timeout !== -1) clearTimeout(fs_editor_change_timeout);
                fs_editor_change_timeout = null;
                fs_reply_changed = false;
            }
            if (focused && focused !== document.body) focused.focus({ preventScroll: true });
            else if (document.activeElement) document.activeElement.blur();
            $('html,body').stop(true);
            // FreeScout replaces window.scrollTo with an element-based helper.
            var scroller = document.scrollingElement || document.documentElement;
            scroller.scrollLeft = x;
            scroller.scrollTop = y;
            collapse();
        }
        paint();
    }
    // Cmd+Enter (Ctrl+Enter on Windows) only sends. FreeScout core sends on it, but the editor (Summernote) also maps
    // it to "insert horizontal rule", so every message sent that way gained a line. Editors share this keyMap object.
    function dropRule(keyMap) {
        if (!keyMap) return;
        if (keyMap.mac) delete keyMap.mac['CMD+ENTER'];
        if (keyMap.pc) delete keyMap.pc['CTRL+ENTER'];
    }
    function sendKeyOnly() {
        var $ = window.jQuery;
        if (!$ || !$.summernote) return;
        dropRule($.summernote.options && $.summernote.options.keyMap);
        // Editors created before this ran may hold their own copy of the options.
        document.querySelectorAll('.note-editor').forEach(function (editor) {
            var context = editor.previousElementSibling && $(editor.previousElementSibling).data('summernote');
            if (context && context.options) dropRule(context.options.keyMap);
        });
    }
    sendKeyOnly();
    document.addEventListener('focusin', function (event) {
        if (event.target.classList && event.target.classList.contains('note-editable')) sendKeyOnly();
    });
    // Pasted images. The editor only checks the first clipboard item, so a screenshot works but an image copied from a
    // browser, Slack, Mail or Finder (text or HTML first, then the image) was silently dropped. Upload those the same
    // way as a screenshot. Text copied from Excel or Word also carries a picture of itself; that stays a text paste.
    function pastedImages(clipboard) {
        var items = clipboard && clipboard.items ? Array.prototype.slice.call(clipboard.items) : [];
        var first = items[0];
        if (!first || (first.kind === 'file' && first.type.indexOf('image/') === 0)) return [];
        var files = items.filter(function (item) { return item.kind === 'file' && item.type.indexOf('image/') === 0; })
            .map(function (item) { return item.getAsFile(); }).filter(Boolean);
        if (!files.length) return [];
        var html = clipboard.getData('text/html');
        if (html) {
            var copy = document.createElement('div');
            copy.innerHTML = html;
            return !copy.textContent.trim() && copy.querySelector('img') ? files : [];
        }
        var text = clipboard.getData('text/plain').trim();
        return !text || files.some(function (file) { return file.name === text; }) ? files : [];
    }
    document.addEventListener('paste', function (event) {
        var node = event.target.nodeType === 1 ? event.target : event.target.parentElement;
        var editable = node && node.closest('.note-editable');
        var editor = editable && editable.closest('.note-editor');
        if (!editor || !editor.previousElementSibling || editor.previousElementSibling.id !== 'body' ||
            typeof editorSendFile !== 'function' || (typeof convIsChat === 'function' && convIsChat())) return;
        var files = pastedImages(event.clipboardData);
        if (!files.length) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        files.forEach(function (file) { editorSendFile(file, undefined, true); });
    }, true);
    // Runs after the page's native initReplyForm/initConversation calls.
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { sendKeyOnly(); setTimeout(start, 0); });
    else setTimeout(start, 0);
})();
