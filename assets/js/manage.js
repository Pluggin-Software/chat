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
 *
 * Posts with fetch (csrf.js adds the X-CSRF-Token header to it, and every
 * form carries its token field too) as action=ajax, useclass=Chat. A
 * refusal's text is shown with textContent, never as markup. Never posts a
 * field named `id` (PostRouter would call the handler with that alone) or a
 * second `action` (it is the framework's: ajax_report_handle takes
 * `decision`).
 */
(function () {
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
}());
