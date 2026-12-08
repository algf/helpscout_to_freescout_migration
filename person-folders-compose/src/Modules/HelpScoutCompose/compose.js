/* Help Scout style recipients and per-message Forward. See start.php. */
(function () {
    'use strict';
    function data() {
        var node = document.getElementById('hsc-data');
        try { return node ? JSON.parse(node.textContent) : null; } catch (e) { return null; }
    }
    function text(node) { return (node && node.textContent || '').replace(/\s+/g, ' ').trim(); }
    function values(select) {
        if (!select) return [];
        return Array.prototype.filter.call(select.options, function (o) { return o.selected && o.value; })
            .map(function (o) { return o.value; });
    }

    // Timeline: keep the native line where FreeScout shows one, otherwise ours, so every message shows To.
    function timeline() {
        document.querySelectorAll('.thread-recipients').forEach(function (box) {
            ['From', 'To'].forEach(function (label) {
                var ours = box.querySelector('.hsc-line[data-hsc="' + label + '"]');
                if (!ours) return;
                var native = Array.prototype.some.call(box.children, function (child) {
                    if (child === ours || child.classList.contains('hsc-line')) return false;
                    var strong = child.querySelector('strong');
                    return strong && text(strong).replace(':', '') === label;
                });
                if (native) ours.remove();
            });
        });
    }

    function composer() {
        var block = document.querySelector('.conv-reply-block.cc-composer');
        var info = data();
        if (!block || !info) return;
        var $ = window.jQuery;
        var form = block.querySelector('.form-reply');
        var toRow = block.querySelector('.conv-recipient-to');
        var ccRow = (block.querySelector('#cc') || {}).closest ? block.querySelector('#cc').closest('.form-group') : null;
        var bccRow = block.querySelector('#bcc') ? block.querySelector('#bcc').closest('.form-group') : null;

        // To is always visible in a reply. With one customer address FreeScout hides it, so show it read-only.
        var fixedTo = null;
        if (toRow && !block.querySelector('#to')) {
            fixedTo = document.createElement('div');
            fixedTo.className = 'hsc-fixed-to';
            fixedTo.textContent = info.customer;
            toRow.querySelector('.conv-reply-field').prepend(fixedTo);
        }

        // Summary beside Send: exactly who receives this email.
        var summary = document.createElement('div');
        summary.className = 'hsc-summary';
        summary.setAttribute('role', 'status');
        summary.setAttribute('aria-live', 'polite');
        var bottom = block.querySelector('.btn-reply-submit');
        // Its own full-width line above the Status / Assign / Send row.
        var anchor = bottom ? bottom.closest('#editor_bottom_toolbar') || bottom.closest('.btn-group') || bottom.parentNode : form;
        anchor.parentNode.insertBefore(summary, anchor);

        function forwardTarget() { var f = form.querySelector('[name="hsc_forward_thread_id"]'); return f ? f.value : ''; }

        function update() {
            var mode = block.dataset.ccMode || 'reply';
            var hidden = block.classList.contains('hidden') || block.classList.contains('cc-collapsed');
            block.classList.toggle('hsc-reply', mode === 'reply');
            // Also covers a forward draft reopened with Edit: the reply To picker must not post with a forward.
            var toSelect = block.querySelector('#to');
            if (toSelect) toSelect.disabled = mode === 'forward';
            if (toRow && mode === 'reply') toRow.classList.remove('hidden');
            if (fixedTo) fixedTo.hidden = mode !== 'reply';
            // Cc is always on show for emails; Bcc stays behind the Cc/Bcc link unless it has addresses.
            if (ccRow && mode !== 'note') ccRow.classList.remove('hidden');
            if (bccRow && values(block.querySelector('#bcc')).length) bccRow.classList.remove('hidden');
            var toggler = block.querySelector('.cc-toggler');
            if (toggler) {
                var link = toggler.querySelector('#toggle-cc');
                if (link) link.textContent = 'Bcc';
                toggler.classList.toggle('hidden', !!(bccRow && !bccRow.classList.contains('hidden')));
            }

            // Saved forward drafts reopen knowing which message they carry.
            var draftId = (form.querySelector('[name="thread_id"]') || {}).value;
            if (mode === 'forward' && draftId) {
                var marker = document.querySelector('.hsc-draft-forward[data-draft-id="' + draftId + '"]');
                var field = form.querySelector('[name="hsc_forward_thread_id"]');
                if (marker && field && marker.dataset.threadId && !field.value) {
                    field.value = marker.dataset.threadId;
                    if (window.ccComposer) window.ccComposer.labelFor(marker.dataset.threadId, marker.dataset.label);
                }
            }

            var line = '';
            if (mode === 'note') {
                line = 'Internal note: no email is sent.';
            } else {
                var to = mode === 'forward' ? values(block.querySelector('#to_email'))
                    : [block.querySelector('#to') ? text(block.querySelector('#to').selectedOptions[0]) : info.customer];
                var cc = values(block.querySelector('#cc')), bcc = values(block.querySelector('#bcc'));
                if (!to.length) line = mode === 'forward' ? 'Add who to forward this to.' : '';
                else {
                    line = (mode === 'forward' ? 'Forwarding to ' : 'Sending to ') + to.join(', ');
                    if (cc.length) line += ' · Cc ' + cc.join(', ');
                    if (bcc.length) line += ' · Bcc ' + bcc.join(', ');
                }
                if (mode === 'forward') {
                    line += forwardTarget() ? ' · This message only, with its attachments' : ' · The whole conversation (' + info.messages + ' messages)';
                }
            }
            summary.textContent = line;
            summary.hidden = hidden || !line;
        }
        new MutationObserver(update).observe(block, { attributes: true, attributeFilter: ['class', 'data-cc-mode'] });
        if ($) $(block).on('change', 'select,input', update);
        form.addEventListener('input', update);
        setInterval(update, 1500); // select2 tag entry does not always fire change.
        update();
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest('.hsc-forward-thread');
        if (!link || !window.ccComposer) return;
        event.preventDefault();
        var menu = link.closest('.dropdown.open');
        if (menu) menu.classList.remove('open');
        window.ccComposer.forwardMessage(link.dataset.threadId, link.dataset.label);
    });

    function start() { timeline(); setTimeout(composer, 50); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
