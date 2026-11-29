/*
 * Chat: the manage screens' client (Chat 1.0.0) — Rooms, Settings, Reports
 * and Mutes (m~/manage/...). Registered by Chat::manage_render() on those
 * pages only. The lists' search, sort and paging are core's (ListView,
 * .es_livesearch); this file only posts the screens' writes:
 *
 *   ajax_room_save      the room form             → a new room opens; an edit goes to the Rooms list
 *   ajax_settings_save  the Settings form         → reload it, "Settings saved."
 *   ajax_report_handle  Remove message / Dismiss  → reload
 *   ajax_mute           the Mute someone form     → reload
 *   ajax_unmute         Lift                      → reload
 *   ajax_records_officer  Add / Revoke an officer → reload
 *   ajax_records_conversations  the Records export's conversation picker (a read)
 *
 * The Records export form itself is a plain POST (its answer is the
 * file); this file only fills its picker and stops it with nothing picked.
 *
 * Posts with fetch (csrf.js adds the X-CSRF-Token header to it, and every
 * form carries its token field too) as action=ajax, useclass=Chat. A
 * refusal's text is shown with textContent, never as markup. Never posts a
 * field named `id` (PostRouter would call the handler with that alone) or a
 * second `action` (it is the framework's: ajax_report_handle takes
 * `decision`).
 */
// Core loads module scripts in <head>: wait for the page before looking for it.
function chatManageStart() {
    'use strict';

    var root = document.querySelector('[data-chat-manage]');
    if (!root || !window.fetch || !window.URLSearchParams) {
        return;
    }

    /** One write, answered with the handler's JSON ({ok, message?, redirect?}). */
    function call(method, data) {
        var body = new URLSearchParams();
        body.append('action', 'ajax');
        body.append('useclass', 'Chat');
        body.append('usemethod', method);
        (data || []).forEach(function (pair) {
            body.append(pair[0], pair[1]);
        });

        return fetch('/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Accept': 'application/json'},
            body: body
        }).then(function (response) {
            return response.json().catch(function () {
                return {ok: false, message: response.status === 401
                    ? "You've been signed out. Reload the page to sign in again."
                    : 'Something went wrong. Try again.'};
            });
        }, function () {
            return {ok: false, message: "That didn't reach the server. Check your connection and try again."};
        });
    }

    /** A form's fields as [name, value] pairs (role boxes post read_roles[] as PHP expects). */
    function fields(form) {
        var pairs = [];
        new FormData(form).forEach(function (value, name) {
            if (typeof value === 'string') {
                pairs.push([name, value]);
            }
        });
        return pairs;
    }

    /** A form's own error box, or (scope null: a list row's action) the page's. */
    function showError(scope, text) {
        var box = scope
            ? scope.querySelector('.chat-manage-error')
            : root.querySelector('.chat-manage-page-error');
        if (!box) {
            window.alert(text);
            return;
        }
        box.textContent = text || '';
        box.hidden = !text;
    }

    function busy(el, on) {
        if (el) {
            el.disabled = on;
            el.setAttribute('aria-busy', on ? 'true' : 'false');
        }
    }

    /**
     * Wires a form to its post (send: fields → the call's promise); success
     * goes to the answer's redirect, or reloads. Each call names its handler
     * literally, so RequestSurfaceTest can read which ones this file posts.
     */
    function bindForm(selector, send) {
        var form = root.querySelector(selector);
        if (!form) {
            return;
        }
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var button = form.querySelector('[type="submit"]');
            if (button && button.disabled) {
                return;
            }
            showError(form, '');
            busy(button, true);
            send(fields(form)).then(function (answer) {
                if (answer && answer.ok) {
                    if (answer.redirect) {
                        window.location.href = answer.redirect;
                    } else {
                        window.location.reload();
                    }
                    return;
                }
                busy(button, false);
                showError(form, (answer && answer.message) || 'That could not be saved. Try again.');
            });
        });
    }

    bindForm('.chat-manage-room-form', function (data) { return call('ajax_room_save', data); });
    bindForm('.chat-manage-settings-form', function (data) { return call('ajax_settings_save', data); });
    bindForm('.chat-manage-mute-form', function (data) { return call('ajax_mute', data); });
    bindForm('.chat-manage-officer-form', function (data) { return call('ajax_records_officer', data); });

    /* ---------------------------------------- the Records export's picker */

    var records = root.querySelector('.chat-records-form');
    if (records) {
        var q = records.querySelector('.chat-records-q');
        var matches = records.querySelector('.chat-records-matches');
        var picked = records.querySelector('.chat-records-picked');
        var chosen = records.querySelector('.chat-records-id');
        var timer = null;
        var asked = 0;

        var showMatches = function (list) {
            matches.replaceChildren();
            list.forEach(function (c) {
                var li = document.createElement('li');
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'chat-link-btn chat-records-match';
                b.setAttribute('role', 'option');
                b.setAttribute('data-conversation', String(c.id));
                b.textContent = c.label;
                li.appendChild(b);
                matches.appendChild(li);
            });
            if (!list.length && q.value.trim() !== '') {
                var none = document.createElement('li');
                none.className = 'chat-manage-help';
                none.textContent = 'No conversation matches.';
                matches.appendChild(none);
            }
            matches.hidden = matches.children.length === 0;
            q.setAttribute('aria-expanded', matches.hidden ? 'false' : 'true');
        };

        q.addEventListener('input', function () {
            clearTimeout(timer);
            var text = q.value.trim();
            if (text === '') {
                showMatches([]);
                return;
            }
            timer = setTimeout(function () {
                var mine = ++asked;
                call('ajax_records_conversations', [['q', text]]).then(function (answer) {
                    if (mine !== asked) {
                        return;
                    }
                    if (answer && answer.ok) {
                        showMatches(answer.conversations || []);
                    } else {
                        showError(records, (answer && answer.message) || 'That search did not work. Try again.');
                    }
                });
            }, 250);
        });

        matches.addEventListener('click', function (event) {
            var b = event.target.closest ? event.target.closest('.chat-records-match') : null;
            if (!b) {
                return;
            }
            chosen.value = b.getAttribute('data-conversation') || '';
            picked.textContent = 'Exporting: ' + b.textContent;
            showMatches([]);
            q.value = '';
            showError(records, '');
        });

        // a plain submit, so the answer can be the file; never one with nothing picked
        records.addEventListener('submit', function (event) {
            if (!chosen.value) {
                event.preventDefault();
                showError(records, 'Pick a conversation first.');
                q.focus();
            }
        });
    }

    // the list rows are replaced by every search, sort and page: delegate
    root.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('button') : null;
        if (!button || button.disabled) {
            return;
        }

        var request = null;
        if (button.classList.contains('chat-manage-report')) {
            var decision = button.getAttribute('data-decision');
            if (decision === 'remove' && !window.confirm('Remove this message for everyone?')) {
                return;
            }
            request = call('ajax_report_handle', [
                ['report_id', button.getAttribute('data-report-id') || '0'],
                ['decision', decision || '']
            ]);
        } else if (button.classList.contains('chat-manage-unmute')) {
            request = call('ajax_unmute', [['user_id', button.getAttribute('data-user-id') || '0']]);
        } else if (button.classList.contains('chat-manage-officer-revoke')) {
            if (!window.confirm('Stop ' + (button.getAttribute('data-name') || 'this person') + ' being a records officer?')) {
                return;
            }
            request = call('ajax_records_officer', [
                ['user_id', button.getAttribute('data-user-id') || '0'],
                ['decision', 'revoke']
            ]);
        }
        if (!request) {
            return;
        }

        busy(button, true);
        showError(null, '');
        request.then(function (answer) {
            if (answer && answer.ok) {
                window.location.reload();
                return;
            }
            busy(button, false);
            showError(null, (answer && answer.message) || 'That did not work. Try again.');
        });
    });
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', chatManageStart);
} else {
    chatManageStart();
}
