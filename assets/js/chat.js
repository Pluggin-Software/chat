/*
 * Chat: the page client (Chat 1.0.0).
 *
 * One IIFE, no framework. Everything the server sends is put on the page as
 * text (textContent, createTextNode); nothing from the server ever goes
 * through innerHTML. Every request is a POST through PostRouter
 * (action=ajax, useclass=Chat) with jQuery, whose XHR csrf.js already signs
 * with X-CSRF-Token. A request never carries a field named "id": PostRouter
 * would call the handler with that value alone, so ids travel as
 * conversation_id / up_to_id / before_id.
 *
 * The poll: every boot.poll_ms while the tab is visible, asking the open
 * conversation for messages newer than state.after and ones changed since
 * state.since, and the side list each time. A failure backs off
 * 3 -> 6 -> 12 -> 30 s and says "Reconnecting…"; the first success resets it
 * and, because the poll asks from the newest id held, catches up.
 *
 * Typing (1.2.0) rides the same poll: `typing` says main or thread while
 * that composer was typed in within the last poll and a bit (typingNow()),
 * `stop` once after it no longer is, and each answer's `typing` names who
 * else is typing, drawn under the composer by showTyping().
 */
// Core loads module scripts in <head>: wait for the page before looking for it.
function chatStart($) {
    'use strict';

    var root = document.querySelector('.chat[data-chat]');
    var bootEl = document.getElementById('chat-boot');
    if (!root || !bootEl || !$) {
        return;
    }

    var boot = {};
    try {
        boot = JSON.parse(bootEl.textContent || '{}');
    } catch (e) {
        return;
    }

    var BACKOFF = [3000, 6000, 12000, 30000];
    var NEAR_BOTTOM = 80;
    var GROUP_GAP_MS = 5 * 60 * 1000;
    var URL_SPLIT = /(\bhttps?:\/\/[^\s<]+)/;
    var MENTION_TOKEN = /@\[([^\]]{1,80})\]\(user:(\d+)\)/g;

    // The fixed set of eight reactions (Reactions::ALLOWED on the server,
    // in the same order): the picker shows all eight, a pill only the ones
    // with a count.
    var REACTIONS = [
        {emoji: '👍', label: 'thumbs up'},
        {emoji: '❤️', label: 'heart'},
        {emoji: '😂', label: 'laughing'},
        {emoji: '🎉', label: 'party'},
        {emoji: '😮', label: 'surprised'},
        {emoji: '😢', label: 'sad'},
        {emoji: '🙏', label: 'thank you'},
        {emoji: '👀', label: 'eyes'}
    ];

    var state = {
        open: 0,          // the open conversation, 0 for none
        gen: 0,           // bumped by every open and close; an answer asked under another gen is dropped
        loading: false,   // ajax_open is in flight
        after: 0,         // the newest message id held
        since: '',        // the server_time of the last answer
        oldest: 0,        // the oldest top-level id held (for "Load earlier")
        hasEarlier: false,
        loadingEarlier: false,
        conv: null,       // the open conversation's header
        list: [],
        failures: 0,
        timer: null,
        polling: false,
        stopped: false,
        pendingSeq: 0,

        // the thread pane: threadId is the open parent's message id, 0 for
        // none; threadGen is bumped by every thread open and close so a late
        // ajax_thread or poll answer for a closed or since-reopened thread is
        // dropped the same way gen drops a stale conversation answer
        threadId: 0,
        threadGen: 0,
        threadLoading: false,
        threadAfter: 0,
        threadSince: '',
        threadOldest: 0,
        threadHasEarlier: false,
        threadLoadingEarlier: false,

        // Who's online: off for good when the site has presence off
        // (boot.presence_on). online holds the ids the last answer named,
        // onlineMeHidden whether I chose "Appear offline".
        presenceOn: !!boot.presence_on,
        online: {},
        onlineMeHidden: !!boot.me_hidden,

        // Typing: when each composer last took a keystroke that left text in
        // it (ms, 0 for not typing), and the conversation the last poll told
        // the server I was typing in (0 for none), so the next can say stop
        typedAt: {main: 0, thread: 0},
        typingIn: 0
    };

    // the last message object drawn for each id, so Edit can put the real
    // body (already opened and mention-rendered) back in the composer
    // without scraping it out of the DOM. Shared by the main log and the
    // thread pane: a message id is unique across the whole page.
    var byId = {};

    var el = {
        rooms: root.querySelector('[data-list="rooms"]'),
        directs: root.querySelector('[data-list="directs"]'),
        browse: root.querySelector('[data-list="browse"]'),
        roomsEmpty: root.querySelector('[data-empty="rooms"]'),
        onlineNow: root.querySelector('[data-online-now]'),
        onlineList: root.querySelector('[data-list="online"]'),
        presenceItem: root.querySelector('[data-list-menu="presence"]'),
        directsEmpty: root.querySelector('[data-empty="directs"]'),
        moreRooms: root.querySelector('.chat-more-rooms'),
        title: root.querySelector('.chat-title'),
        topic: root.querySelector('.chat-topic'),
        menu: root.querySelector('.chat-menu'),
        menuBtn: root.querySelector('.chat-menu-btn'),
        menuItems: root.querySelector('.chat-menu-items'),
        empty: root.querySelector('.chat-empty'),
        log: root.querySelector('.chat-log'),
        messages: root.querySelector('.chat-messages'),
        earlier: root.querySelector('.chat-load-earlier'),
        compose: root.querySelector('.chat-compose'),
        body: root.querySelector('.chat-compose textarea'),
        send: root.querySelector('.chat-send'),
        note: root.querySelector('.chat-compose-note'),
        typing: root.querySelector('.chat-compose .chat-typing'),
        status: root.querySelector('.chat-status'),
        dialog: root.querySelector('.chat-dialog'),
        q: root.querySelector('.chat-start-q'),
        matches: root.querySelector('.chat-start-matches'),
        chips: root.querySelector('.chat-chips'),
        go: root.querySelector('.chat-start-go'),
        dialogNote: root.querySelector('.chat-dialog-note'),
        listMenuBtn: root.querySelector('.chat-list-menu-btn'),
        listMenuItems: root.querySelector('.chat-list-menu-items'),
        blockedDialog: root.querySelector('.chat-blocked-dialog'),
        blockedList: root.querySelector('.chat-blocked-list'),
        blockedEmpty: root.querySelector('.chat-blocked-empty'),
        blockedClose: root.querySelector('.chat-blocked-close'),
        membersItem: root.querySelector('[data-menu="members"]'),
        membersDialog: root.querySelector('.chat-members-dialog'),
        membersList: root.querySelector('.chat-members-list'),
        membersEmpty: root.querySelector('.chat-members-empty'),
        membersClose: root.querySelector('.chat-members-close'),
        exportDialog: root.querySelector('.chat-export-dialog'),
        exportForm: root.querySelector('.chat-export-form'),
        exportTitle: root.querySelector('#chat-export-title'),
        exportHelp: root.querySelector('.chat-export-help'),
        exportNote: root.querySelector('.chat-export-form .chat-dialog-note'),
        exportCancel: root.querySelector('.chat-export-cancel'),
        searchQ: root.querySelector('.chat-search-q'),
        listSections: root.querySelector('[data-list-sections]'),
        searchResults: root.querySelector('[data-search-results]'),
        searchItems: root.querySelector('[data-list="search"]'),
        searchEmpty: root.querySelector('[data-empty="search"]'),
        mentionList: root.querySelector('#chat-mention-list'),
        attach: root.querySelector('.chat-attach'),
        fileInput: root.querySelector('.chat-file-input'),
        uploads: root.querySelector('.chat-uploads'),

        thread: root.querySelector('.chat-thread'),
        threadBack: root.querySelector('.chat-thread-back'),
        threadClose: root.querySelector('.chat-thread-close'),
        threadLog: root.querySelector('.chat-thread-log'),
        threadParent: root.querySelector('.chat-thread-parent'),
        threadReplies: root.querySelector('.chat-thread-replies'),
        threadEarlier: root.querySelector('.chat-thread-load-earlier'),
        threadCompose: root.querySelector('.chat-thread-compose'),
        threadBody: root.querySelector('.chat-thread-compose textarea'),
        threadSend: root.querySelector('.chat-thread-send'),
        threadNote: root.querySelector('.chat-thread-compose-note'),
        threadTyping: root.querySelector('.chat-thread-compose .chat-thread-typing'),
        threadMentionList: root.querySelector('#chat-thread-mention-list'),
        threadAttach: root.querySelector('.chat-thread-attach'),
        threadFileInput: root.querySelector('.chat-thread-file-input'),
        threadUploads: root.querySelector('.chat-thread-uploads')
    };

    var MAX_UPLOAD_BYTES = (parseInt(boot.max_upload_mb, 10) || 10) * 1024 * 1024;

    /* ------------------------------------------------------------ requests */

    function call(method, data) {
        var options = {
            url: (boot.links && boot.links.post) || '/',
            type: 'POST',
            dataType: 'json',
            cache: false,
            // Chat answers a 401 itself (signedOut()); core's global
            // ajaxError handler would send the page to / first
            global: false
        };
        // a file goes as multipart form data (csrf.js still adds the token header)
        if (!(window.FormData && data instanceof window.FormData)) {
            options.data = $.extend({action: 'ajax', useclass: 'Chat', usemethod: method}, data || {});
        } else {
            data.append('action', 'ajax');
            data.append('useclass', 'Chat');
            data.append('usemethod', method);
            options.data = data;
            options.processData = false;
            options.contentType = false;
        }
        return $.ajax(options);
    }

    /** The refusal text the server sent, or a fallback. */
    function refusal(xhr, fallback) {
        var r = xhr && xhr.responseJSON;
        return (r && typeof r.message === 'string' && r.message) ? r.message : fallback;
    }

    function signedOut() {
        state.stopped = true;
        clearTimeout(state.timer);
        setStatus("You've been signed out. Reload the page to sign in again.");
    }

    function setStatus(text) {
        el.status.textContent = text || '';
        el.status.hidden = !text;
    }

    /* ---------------------------------------------------------------- poll */

    function delay() {
        if (state.failures === 0) {
            return boot.poll_ms || 3000;
        }
        return BACKOFF[Math.min(state.failures, BACKOFF.length) - 1];
    }

    function schedule(ms) {
        clearTimeout(state.timer);
        if (state.stopped || document.hidden) {
            return;
        }
        state.timer = setTimeout(poll, ms);
    }

    function poll() {
        if (state.polling || state.stopped) {
            return;
        }
        state.polling = true;

        // while a conversation is still opening, ask only for the list
        var asked = state.loading ? 0 : state.open;
        var gen = state.gen;
        // while a thread is still opening (or none is), ask nothing for it
        var askedThread = (!state.loading && !state.threadLoading) ? state.threadId : 0;
        var tgen = state.threadGen;

        var typing = typingNow(asked, askedThread);

        call('ajax_poll', {
            conversation_id: asked,
            after_id: state.after,
            since: state.since,
            thread_id: askedThread,
            thread_after_id: state.threadAfter,
            thread_since: state.threadSince,
            typing: typing
        })
            .done(function (r) {
                recovered();
                // before the list, so its dots are drawn from this answer
                applyOnline(r.online);
                if (r.list) {
                    renderList(r.list);
                }
                // reopened (even the same one) or closed since: the log was redrawn
                if (asked !== 0 && gen === state.gen) {
                    if (r.more) {
                        // a full reload redraws the thread pane too (openConversation()
                        // closes it); reopen the same one once the reload lands, so a
                        // busy conversation never silently bumps someone out of it
                        openConversation(asked, true, 0, askedThread);
                        return;
                    }
                    merge(r.messages || [], r.changed || []);
                    state.since = r.server_time || state.since;
                    markReadIfLooking();
                    showTyping(el.typing, r.typing);

                    // the thread's own gen: closed or reopened mid-request, drop it
                    if (askedThread && tgen === state.threadGen && r.thread) {
                        if (r.thread.more) {
                            openThread(askedThread);
                        } else {
                            threadMerge(r.thread.messages || [], r.thread.changed || []);
                            state.threadSince = r.thread_server_time || state.threadSince;
                            showTyping(el.threadTyping, r.thread.typing);
                        }
                    }
                }
            })
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                } else if (xhr.status === 403 && asked !== 0) {
                    recovered();
                    if (gen === state.gen) {
                        closeConversation(refusal(xhr, ''));
                    }
                } else {
                    state.failures++;
                    setStatus('Reconnecting…');
                }
            })
            .always(function () {
                state.polling = false;
                schedule(delay());
            });
    }

    /**
     * What this poll tells the server about my typing: `thread` or `main`
     * when that composer took text within one poll interval and two seconds,
     * `stop` once after I was typing (in the conversation still open), ''
     * otherwise. Nothing while I appear offline (the server would refuse
     * the mark anyway).
     */
    function typingNow(asked, askedThread) {
        var fresh = (boot.poll_ms || 3000) + 2000;
        var now = Date.now();
        var typing = '';
        if (asked && !state.onlineMeHidden) {
            if (askedThread && now - state.typedAt.thread < fresh) {
                typing = 'thread';
            } else if (now - state.typedAt.main < fresh) {
                typing = 'main';
            }
        }
        if (typing === '' && state.typingIn && state.typingIn === asked) {
            typing = 'stop';
        }
        state.typingIn = (typing === 'main' || typing === 'thread') ? asked : 0;
        return typing;
    }

    /** "Ada is typing…", "Ada and Ben are typing…", "Several people are typing…", or nothing. */
    function showTyping(node, names) {
        var text = '';
        names = names || [];
        if (names.length === 1) {
            text = names[0] + ' is typing…';
        } else if (names.length === 2) {
            text = names[0] + ' and ' + names[1] + ' are typing…';
        } else if (names.length > 2) {
            text = 'Several people are typing…';
        }
        if (node && node.textContent !== text) {
            node.textContent = text;
        }
    }

    function recovered() {
        if (state.failures > 0) {
            state.failures = 0;
            setStatus('');
        }
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            clearTimeout(state.timer);
        } else {
            clearTimeout(state.timer);
            poll();
        }
    });

    /* ----------------------------------------------------------- the list */

    function conversationUrl(cid) {
        return String(boot.links.conversation || '').replace(/\/$/, '') + '/' + cid;
    }

    function renderList(list) {
        state.list = list;
        var rooms = document.createDocumentFragment();
        var directs = document.createDocumentFragment();
        var nRooms = 0;
        var nDirects = 0;

        list.forEach(function (c) {
            if (c.kind === 'room') {
                rooms.appendChild(listItem(c));
                nRooms++;
            } else {
                directs.appendChild(listItem(c));
                nDirects++;
            }
        });

        el.rooms.replaceChildren(rooms);
        el.directs.replaceChildren(directs);
        el.roomsEmpty.hidden = nRooms > 0;
        el.directsEmpty.hidden = nDirects > 0;
    }

    function listItem(c) {
        var li = document.createElement('li');
        var a = document.createElement('a');
        a.className = 'chat-list-link';
        a.href = conversationUrl(c.id);
        a.setAttribute('data-conversation', String(c.id));
        if (c.id === state.open) {
            a.classList.add('is-open');
            a.setAttribute('aria-current', 'true');
        }
        // nothing to flag on the one I'm looking at (markReadIfLooking() catches the server up)
        var unread = (c.id === state.open && !document.hidden) ? 0 : c.unread;
        if (unread > 0) {
            a.classList.add('is-unread');
        }
        if (c.muted) {
            a.classList.add('is-muted');
        }

        var mark = document.createElement('span');
        mark.className = 'chat-list-mark';
        mark.setAttribute('aria-hidden', 'true');
        mark.textContent = c.kind === 'room' ? '#' : '';
        a.appendChild(mark);

        var name = document.createElement('span');
        name.className = 'chat-list-name';
        name.textContent = c.name || 'Conversation';
        a.appendChild(name);
        if (c.kind === 'dm' && c.partner_id) {
            name.setAttribute('data-presence-user', String(c.partner_id));
            setDot(name);
        }

        if (c.muted) {
            var m = document.createElement('i');
            m.className = 'fa-solid fa-bell-slash chat-list-muted';
            m.setAttribute('aria-hidden', 'true');
            a.appendChild(m);
        }

        if (unread > 0) {
            var badge = document.createElement('span');
            badge.className = c.kind === 'room' ? 'chat-badge' : 'chat-dot';
            badge.textContent = c.kind === 'room' ? (unread > 99 ? '99+' : String(unread)) : '';
            var sr = document.createElement('span');
            sr.className = 'chat-sr';
            sr.textContent = unread + ' unread';
            badge.appendChild(sr);
            a.appendChild(badge);
        }

        li.appendChild(a);
        return li;
    }

    function listEntry(cid) {
        for (var i = 0; i < state.list.length; i++) {
            if (state.list[i].id === cid) {
                return state.list[i];
            }
        }
        return null;
    }

    root.addEventListener('click', function (e) {
        var link = e.target.closest('.chat-list-link[data-conversation]');
        if (!link || e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1) {
            return;
        }
        e.preventDefault();
        if (link.closest('[data-list="browse"]')) {
            rejoin(parseInt(link.getAttribute('data-conversation'), 10));
        } else {
            openConversation(parseInt(link.getAttribute('data-conversation'), 10), false);
        }
    });

    /* --------------------------------------------------------- More rooms */

    el.moreRooms.addEventListener('click', function () {
        var opening = el.browse.hidden;
        el.moreRooms.setAttribute('aria-expanded', opening ? 'true' : 'false');
        if (!opening) {
            el.browse.hidden = true;
            return;
        }
        call('ajax_browse_rooms', {}).done(function (r) {
            var items = document.createDocumentFragment();
            (r.rooms || []).forEach(function (c) {
                items.appendChild(listItem(c));
            });
            if (!(r.rooms || []).length) {
                var none = document.createElement('li');
                none.className = 'chat-list-none';
                none.textContent = 'No other rooms.';
                items.appendChild(none);
            }
            el.browse.replaceChildren(items);
            el.browse.hidden = false;
        });
    });

    /* -------------------------------------------------------------- search */

    var searchTimerResults = null;
    var searchSeqResults = 0;

    el.searchQ.addEventListener('input', function () {
        clearTimeout(searchTimerResults);
        var q = el.searchQ.value.trim();
        if (q === '') {
            el.searchResults.hidden = true;
            el.listSections.hidden = false;
            el.searchItems.replaceChildren();
            el.searchEmpty.hidden = true;
            return;
        }
        el.listSections.hidden = true;
        el.searchResults.hidden = false;
        searchTimerResults = setTimeout(function () { runSearch(q); }, 250);
    });

    function runSearch(q) {
        var ticket = ++searchSeqResults;
        call('ajax_search', {q: q}).done(function (r) {
            if (ticket !== searchSeqResults) {
                return;
            }
            renderSearchResults(r.results || []);
        });
    }

    function renderSearchResults(results) {
        var items = document.createDocumentFragment();
        results.forEach(function (m) {
            var li = document.createElement('li');
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'chat-search-match';
            b.setAttribute('data-search-conversation', String(m.conversation_id));
            b.setAttribute('data-search-message', String(m.id));

            var where = document.createElement('span');
            where.className = 'chat-search-match-where';
            where.textContent = (m.conversation_kind === 'room' ? '#' : '') + (m.conversation_name || 'Conversation');
            b.appendChild(where);

            var body = document.createElement('span');
            body.className = 'chat-search-match-body';
            body.textContent = (m.name || '') + ': ' + (m.deleted ? 'This message was deleted.' : m.body);
            b.appendChild(body);

            li.appendChild(b);
            items.appendChild(li);
        });
        el.searchItems.replaceChildren(items);
        el.searchEmpty.hidden = results.length > 0;
    }

    el.searchItems.addEventListener('click', function (e) {
        var b = e.target.closest('[data-search-message]');
        if (!b) {
            return;
        }
        openConversation(
            parseInt(b.getAttribute('data-search-conversation'), 10),
            false,
            parseInt(b.getAttribute('data-search-message'), 10)
        );
    });

    function rejoin(cid) {
        call('ajax_rejoin', {conversation_id: cid}).done(function (r) {
            el.browse.hidden = true;
            el.moreRooms.setAttribute('aria-expanded', 'false');
            renderList(r.list || []);
            openConversation(cid, false);
        });
    }

    /* ------------------------------------------------- open and close */

    /**
     * reopenThread: a thread id to reopen once this load lands (poll()'s
     * r.more passes the thread that was open before the forced reload, so
     * a busy conversation reloading mid-poll does not silently bump
     * someone out of the thread they had open).
     */
    function openConversation(cid, keepUrl, aroundId, reopenThread) {
        if (!cid) {
            return;
        }
        aroundId = aroundId || 0;
        reopenThread = reopenThread || 0;
        var gen = ++state.gen;
        state.loading = true;
        state.open = cid;
        state.after = 0;
        state.since = '';
        state.oldest = 0;
        state.hasEarlier = false;
        state.conv = null;
        state.typedAt.main = 0;
        showTyping(el.typing, []);
        mainComposer.cancelEdit();
        mainComposer.closeMentionList();
        mainComposer.clearUploads();
        closeThread();

        var known = listEntry(cid);
        el.title.textContent = known ? known.name : el.title.textContent;
        el.topic.textContent = known ? known.topic : '';
        el.messages.replaceChildren();
        el.empty.hidden = true;
        el.log.hidden = false;
        el.compose.hidden = false;
        el.note.textContent = '';
        el.earlier.hidden = true;
        root.classList.add('chat--open');
        markOpenInList();

        if (!keepUrl && window.history && history.pushState) {
            history.pushState({chat: cid}, '', conversationUrl(cid));
        }

        call('ajax_open', {conversation_id: cid, around_id: aroundId})
            .done(function (r) {
                if (gen !== state.gen) {
                    return;
                }
                state.loading = false;
                showHeader(r.conversation);
                var top = (r.messages || []).filter(isTop);
                top.forEach(function (m) {
                    if (!findMessage(m.id)) {
                        el.messages.appendChild(messageNode(m));
                    }
                });
                state.after = maxId(r.messages || []);
                state.oldest = top.length ? top[0].id : 0;
                state.hasEarlier = !!r.has_earlier;
                el.earlier.hidden = !state.hasEarlier;
                state.since = r.server_time || '';
                regroup();
                if (aroundId) {
                    scrollToMessage(aroundId);
                } else {
                    scrollToEnd();
                }
                if (r.list) {
                    renderList(r.list);
                }
                if (reopenThread) {
                    openThread(reopenThread);
                } else if (window.matchMedia && !window.matchMedia('(max-width: 720px)').matches && !el.body.disabled) {
                    el.body.focus();
                }
            })
            .fail(function (xhr) {
                if (gen !== state.gen) {
                    return;
                }
                state.loading = false;
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                closeConversation(refusal(xhr, "That conversation couldn't be opened — try again"));
            });
    }

    /** Back to nothing open; text says why, when there is a reason. */
    function closeConversation(text, fromHistory) {
        state.gen++;
        state.loading = false;
        state.open = 0;
        state.conv = null;
        state.after = 0;
        state.since = '';
        state.typedAt.main = 0;
        showTyping(el.typing, []);
        mainComposer.cancelEdit();
        mainComposer.closeMentionList();
        mainComposer.clearUploads();
        closeThread();
        root.classList.remove('chat--open');
        el.title.textContent = '';
        el.topic.textContent = '';
        el.menu.hidden = true;
        el.log.hidden = true;
        el.compose.hidden = true;
        el.messages.replaceChildren();
        el.empty.hidden = false;
        var p = el.empty.querySelector('p');
        p.textContent = text || 'Pick a conversation, or use + to message someone.';
        markOpenInList();
        if (!fromHistory && window.history && history.pushState && location.pathname !== boot.links.index) {
            history.pushState({chat: 0}, '', boot.links.index);
        }
    }

    function showHeader(c) {
        state.conv = c;
        el.title.textContent = c.name || 'Conversation';
        el.topic.textContent = c.topic || '';
        el.topic.hidden = !c.topic;
        el.menu.hidden = false;
        setMuteLabel();
        if (el.membersItem) {
            // a dm has nobody to remove (can_moderate there is a chat-admin-only
            // special case with no roster to act on — Use Block instead)
            el.membersItem.hidden = !(c.can_moderate && c.kind !== 'dm');
        }
        mainComposer.applyPostability(c);
        threadComposer.applyPostability(c);
        // a refused Export… post drew this page again: open the dialog as it was
        if (boot.export_retry && boot.export_retry.conversation_id === c.id) {
            var retry = boot.export_retry;
            boot.export_retry = null;
            openExportDialog(c.id, retry);
        }
    }

    function markOpenInList() {
        Array.prototype.forEach.call(root.querySelectorAll('.chat-list-link'), function (a) {
            var on = parseInt(a.getAttribute('data-conversation'), 10) === state.open;
            a.classList.toggle('is-open', on);
            if (on) {
                a.setAttribute('aria-current', 'true');
            } else {
                a.removeAttribute('aria-current');
            }
        });
    }

    window.addEventListener('popstate', function () {
        var base = String(boot.links.conversation || '').replace(/\/$/, '') + '/';
        var path = location.pathname;
        var cid = path.indexOf(base) === 0 ? parseInt(path.slice(base.length), 10) : 0;
        if (cid > 0) {
            openConversation(cid, true);
        } else if (state.open) {
            closeConversation('', true);
        }
    });

    root.querySelector('.chat-back').addEventListener('click', function () {
        closeConversation('');
    });

    el.threadBack.addEventListener('click', function () {
        closeThread();
    });
    el.threadClose.addEventListener('click', function () {
        closeThread();
    });

    /* --------------------------------------------------------- messages */

    function isTop(m) {
        return !m.parent_id;
    }

    function maxId(messages) {
        var n = state.after;
        messages.forEach(function (m) {
            n = Math.max(n, m.id);
        });
        return n;
    }

    function findMessage(mid) {
        return el.messages.querySelector('[data-message-id="' + String(parseInt(mid, 10)) + '"]');
    }

    function nearBottom() {
        return el.log.scrollHeight - el.log.scrollTop - el.log.clientHeight < NEAR_BOTTOM;
    }

    function scrollToEnd() {
        el.log.scrollTop = el.log.scrollHeight;
    }

    /** Scrolls a search result's message into view and briefly highlights it. */
    function scrollToMessage(mid) {
        var node = findMessage(mid);
        if (!node) {
            scrollToEnd();
            return;
        }
        node.scrollIntoView({block: 'center'});
        node.classList.add('chat-msg--highlight');
        setTimeout(function () {
            node.classList.remove('chat-msg--highlight');
        }, 2000);
    }

    /**
     * New messages go at the end (before any still sending); changed ones
     * replace what the page holds. Thread replies are not drawn in the main
     * log; their parent comes back changed with its new reply count — and,
     * when that parent is the open thread's own, the pane's parent slot is
     * redrawn too, so someone else's edit, delete or reaction to it shows
     * there without waiting for the thread to be closed and reopened.
     */
    function merge(fresh, changed) {
        var stick = nearBottom();
        var firstPending = el.messages.querySelector('.chat-msg--pending');

        changed.concat(fresh).forEach(function (m) {
            state.after = Math.max(state.after, m.id);
            if (!isTop(m)) {
                return;
            }
            var have = findMessage(m.id);
            if (have) {
                have.replaceWith(messageNode(m));
            } else if (m.id > state.oldest || state.oldest === 0) {
                el.messages.insertBefore(messageNode(m), firstPending);
                if (state.oldest === 0) {
                    state.oldest = m.id;
                }
            }
            if (state.threadId === m.id) {
                renderThreadParent(m);
            }
        });

        regroup();
        if (stick && fresh.length) {
            scrollToEnd();
        }
    }

    function markReadIfLooking() {
        var entry = listEntry(state.open);
        if (document.hidden || !entry || !(entry.unread > 0)) {
            return;
        }
        var cid = state.open;
        call('ajax_mark_read', {conversation_id: cid, up_to_id: state.after}).done(function () {
            var e = listEntry(cid);
            if (e) {
                e.unread = 0;
                renderList(state.list);
            }
        });
    }

    /**
     * A message as DOM nodes, every value from the server set as text.
     * opts.thread is true for a node drawn inside the thread pane (a reply,
     * or the thread's own parent shown there): it gets no reply-count row
     * and no "Reply in thread" menu item — a reply cannot itself be
     * threaded, and the parent is already the thread you are looking at.
     */
    function messageNode(m, opts) {
        opts = opts || {};
        if (m.id) {
            byId[m.id] = m;
        }

        var li = document.createElement('li');
        li.className = 'chat-msg' + (m.user_id === boot.me ? ' chat-msg--mine' : '');
        li.setAttribute('data-message-id', String(m.id));
        li.setAttribute('data-user', String(m.user_id));
        li.setAttribute('data-created', m.created || '');
        li.setAttribute('data-name', m.name || '');

        var head = document.createElement('div');
        head.className = 'chat-msg-head';
        var who = document.createElement('span');
        who.className = 'chat-msg-name';
        who.textContent = m.name;
        head.appendChild(who);
        var when = document.createElement('time');
        when.className = 'chat-msg-time';
        when.dateTime = m.created || '';
        when.textContent = timeLabel(m.created);
        head.appendChild(when);
        if (m.id && !m.deleted) {
            head.appendChild(messageMenu(m, opts));
        }
        li.appendChild(head);

        var body = document.createElement('div');
        body.className = 'chat-msg-body';
        if (m.deleted) {
            body.classList.add('chat-msg-body--gone');
            body.textContent = 'This message was deleted.';
        } else {
            fillText(body, m.body, m.mentions || []);
            if (m.edited) {
                var ed = document.createElement('span');
                ed.className = 'chat-msg-edited';
                ed.textContent = ' (edited)';
                body.appendChild(ed);
            }
        }
        li.appendChild(body);

        if (!m.deleted && m.attachments && m.attachments.length) {
            li.appendChild(filesNode(m.attachments));
        }

        if (m.id && !m.deleted) {
            li.appendChild(reactionsNode(m));
        }

        if (!opts.thread && m.reply_count > 0) {
            li.appendChild(repliesNode(m));
        }

        return li;
    }

    /** "3 replies" (or "1 reply") plus the last reply's time, opening the thread. */
    function repliesNode(m) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'chat-msg-replies';
        btn.setAttribute('data-msg-action', 'thread');
        var link = document.createElement('span');
        link.className = 'chat-msg-replies-link';
        link.textContent = m.reply_count === 1 ? '1 reply' : m.reply_count + ' replies';
        btn.appendChild(link);
        if (m.last_reply_at) {
            var when = document.createElement('span');
            when.className = 'chat-msg-replies-time';
            when.textContent = timeLabel(m.last_reply_at);
            btn.appendChild(when);
        }
        return btn;
    }

    /**
     * The per-message ⋯ menu: Reply in thread on a top-level message shown
     * outside the thread pane, Edit and Delete on my own messages, Delete
     * for a moderator on anyone's, and Block / Report on someone else's —
     * never window.confirm(), a small inline bar asks instead
     * (confirmOnMessage() / reportOnMessage()).
     */
    function messageMenu(m, opts) {
        opts = opts || {};
        var mine = m.user_id === boot.me;
        var canModerate = !!(state.conv && state.conv.can_moderate);

        var wrap = document.createElement('div');
        wrap.className = 'chat-msg-menu';

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'chat-icon-btn chat-msg-menu-btn';
        btn.title = 'More';
        btn.setAttribute('aria-label', 'More');
        btn.setAttribute('aria-haspopup', 'true');
        btn.setAttribute('aria-expanded', 'false');
        var icon = document.createElement('i');
        icon.className = 'fa-solid fa-ellipsis';
        icon.setAttribute('aria-hidden', 'true');
        btn.appendChild(icon);
        wrap.appendChild(btn);

        var items = document.createElement('ul');
        items.className = 'chat-msg-menu-items';
        items.setAttribute('role', 'menu');
        items.hidden = true;

        if (!opts.thread && !m.parent_id) {
            items.appendChild(msgMenuItem('thread', 'Reply in thread'));
        }
        if (mine) {
            items.appendChild(msgMenuItem('edit', 'Edit'));
        }
        if (mine || canModerate) {
            items.appendChild(msgMenuItem('delete', 'Delete'));
        }
        if (!mine) {
            items.appendChild(msgMenuItem('block', 'Block ' + (m.name || 'this person')));
            items.appendChild(msgMenuItem('report', 'Report'));
        }
        wrap.appendChild(items);

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            var opening = items.hidden;
            closeAllMsgMenus();
            items.hidden = !opening;
            btn.setAttribute('aria-expanded', opening ? 'true' : 'false');
        });

        return wrap;
    }

    function msgMenuItem(action, label) {
        var li = document.createElement('li');
        li.setAttribute('role', 'none');
        var b = document.createElement('button');
        b.type = 'button';
        b.setAttribute('role', 'menuitem');
        b.setAttribute('data-msg-action', action);
        b.textContent = label;
        li.appendChild(b);
        return li;
    }

    function closeAllMsgMenus() {
        // root, not el.messages: a menu can be open in the thread pane too
        Array.prototype.forEach.call(root.querySelectorAll('.chat-msg-menu-items'), function (ul) {
            ul.hidden = true;
        });
        Array.prototype.forEach.call(root.querySelectorAll('.chat-msg-menu-btn'), function (b) {
            b.setAttribute('aria-expanded', 'false');
        });
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.chat-msg-menu')) {
            closeAllMsgMenus();
        }
    });

    /**
     * One message-menu click handler for both logs. inThread is true when
     * the click came from inside the thread pane (its replies, or the
     * thread's own parent slot), which answers Edit through threadComposer
     * instead of mainComposer and never answers "thread" (that item is
     * never drawn there — messageMenu()'s own opts.thread check).
     */
    function handleMsgAction(e, inThread) {
        var action = e.target.closest('[data-msg-action]');
        if (!action) {
            return;
        }
        e.stopPropagation();
        var li = action.closest('.chat-msg');
        var mid = parseInt(li.getAttribute('data-message-id'), 10);
        var uid = parseInt(li.getAttribute('data-user'), 10);
        var name = li.getAttribute('data-name') || 'this person';
        closeAllMsgMenus();

        var kind = action.getAttribute('data-msg-action');
        if (kind === 'thread') {
            openThread(mid);
        } else if (kind === 'edit') {
            (inThread ? threadComposer : mainComposer).startEdit(byId[mid]);
        } else if (kind === 'delete') {
            confirmOnMessage(li, 'Delete this message?', 'Delete', function () {
                deleteMessage(mid);
            });
        } else if (kind === 'block') {
            confirmOnMessage(li, 'Block ' + name + '? They will not be able to message you.', 'Block', function () {
                blockPerson(uid, name, action);
            });
        } else if (kind === 'unblock') {
            unblockPerson(uid, name, action);
        } else if (kind === 'report') {
            reportOnMessage(li, mid);
        }
    }

    el.messages.addEventListener('click', function (e) {
        handleMsgAction(e, false);
    });
    el.threadLog.addEventListener('click', function (e) {
        handleMsgAction(e, true);
    });

    /** A small bar in the message itself, never window.confirm(). */
    function confirmOnMessage(li, text, actionLabel, onConfirm) {
        // root, not el.messages: the same bar pattern is used in the thread pane
        Array.prototype.forEach.call(root.querySelectorAll('.chat-msg-confirm'), function (bar) {
            bar.remove();
        });

        var bar = document.createElement('div');
        bar.className = 'chat-msg-confirm';
        var span = document.createElement('span');
        span.textContent = text;
        bar.appendChild(span);
        var yes = document.createElement('button');
        yes.type = 'button';
        yes.className = 'chat-link-btn chat-msg-confirm-yes';
        yes.textContent = actionLabel;
        bar.appendChild(yes);
        var no = document.createElement('button');
        no.type = 'button';
        no.className = 'chat-link-btn chat-msg-confirm-no';
        no.textContent = 'Cancel';
        bar.appendChild(no);

        yes.addEventListener('click', function (e) {
            e.stopPropagation();
            bar.remove();
            onConfirm();
        });
        no.addEventListener('click', function (e) {
            e.stopPropagation();
            bar.remove();
        });

        li.appendChild(bar);
    }

    /** Report's own inline bar: an optional reason, then Send — never window.confirm(). */
    function reportOnMessage(li, mid) {
        Array.prototype.forEach.call(root.querySelectorAll('.chat-msg-confirm'), function (bar) {
            bar.remove();
        });

        var bar = document.createElement('div');
        bar.className = 'chat-msg-confirm chat-msg-report';

        var label = document.createElement('label');
        label.className = 'chat-sr';
        label.setAttribute('for', 'chat-report-reason-' + mid);
        label.textContent = 'Reason (optional)';
        bar.appendChild(label);

        var input = document.createElement('input');
        input.type = 'text';
        input.id = 'chat-report-reason-' + mid;
        input.className = 'chat-report-reason';
        input.placeholder = 'Reason (optional)';
        input.maxLength = 500;
        bar.appendChild(input);

        var send = document.createElement('button');
        send.type = 'button';
        send.className = 'chat-link-btn chat-msg-confirm-yes';
        send.textContent = 'Send';
        bar.appendChild(send);

        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'chat-link-btn chat-msg-confirm-no';
        cancel.textContent = 'Cancel';
        bar.appendChild(cancel);

        send.addEventListener('click', function (e) {
            e.stopPropagation();
            send.disabled = true;
            reportMessage(mid, input.value, bar);
        });
        cancel.addEventListener('click', function (e) {
            e.stopPropagation();
            bar.remove();
        });

        li.appendChild(bar);
        input.focus();
    }

    function reportMessage(mid, reason, bar) {
        call('ajax_report', {message_id: mid, reason: reason || ''})
            .done(function () {
                bar.remove();
                setStatus('Thanks — this was reported.');
                setTimeout(function () { setStatus(''); }, 4000);
            })
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                bar.remove();
                setStatus(refusal(xhr, "That report couldn't be sent"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    /* ----------------------------------------------------------- delete */

    /**
     * Deletes a message wherever it lives — the main log, the thread pane's
     * replies, or (as the open thread's own parent) both. Shared by the
     * main log's menu and the thread pane's: the request and the update are
     * the same either way, only where the menu was opened differs.
     */
    function deleteMessage(mid) {
        if (mainComposer.isEditing(mid)) {
            mainComposer.cancelEdit();
        }
        if (threadComposer.isEditing(mid)) {
            threadComposer.cancelEdit();
        }
        call('ajax_delete', {message_id: mid})
            .done(function (r) {
                if (r.message) {
                    updateMessageEverywhere(r.message);
                }
            })
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "That message couldn't be deleted"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    /**
     * Puts a freshly-saved or freshly-deleted message back wherever it is
     * drawn: the main log (if it is there), the open thread's parent slot
     * (if this is that thread's parent), and the thread's own replies list
     * (if it is a reply shown there) — any, all, or none of the three.
     */
    function updateMessageEverywhere(m) {
        byId[m.id] = m;

        var mainNode = findMessage(m.id);
        if (mainNode) {
            mainNode.replaceWith(messageNode(m));
            regroup();
        }
        if (state.threadId === m.id) {
            renderThreadParent(m);
        }
        var replyNode = threadFindMessage(m.id);
        if (replyNode) {
            replyNode.replaceWith(messageNode(m, {thread: true}));
            threadRegroup();
        }
    }

    /** button is this message's Block menu item, flipped to Unblock on success (click again to undo). */
    function blockPerson(uid, name, button) {
        call('ajax_block', {user_id: uid})
            .done(function () {
                if (button && button.isConnected) {
                    button.setAttribute('data-msg-action', 'unblock');
                    button.textContent = 'Unblock ' + name;
                }
                setStatus(name + ' is blocked.');
                setTimeout(function () { setStatus(''); }, 4000);
            })
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "That person couldn't be blocked"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    function unblockPerson(uid, name, button) {
        call('ajax_unblock', {user_id: uid})
            .done(function () {
                if (button && button.isConnected) {
                    button.setAttribute('data-msg-action', 'block');
                    button.textContent = 'Block ' + name;
                }
                setStatus(name + ' is unblocked.');
                setTimeout(function () { setStatus(''); }, 4000);
            })
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "That person couldn't be unblocked"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    /** A message's files: pictures drawn inline, anything else a download link. */
    function filesNode(files) {
        var ul = document.createElement('ul');
        ul.className = 'chat-msg-files';
        files.forEach(function (f) {
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = fileUrl(f.id);
            if (f.is_image) {
                li.className = 'chat-msg-image';
                a.target = '_blank';
                a.rel = 'noopener';
                var img = document.createElement('img');
                img.src = fileUrl(f.id);
                img.loading = 'lazy';
                img.alt = f.name || 'Picture';
                a.appendChild(img);
            } else {
                a.className = 'chat-msg-file';
                a.setAttribute('download', f.name || '');
                var icon = document.createElement('i');
                icon.className = 'fa-solid fa-paperclip';
                icon.setAttribute('aria-hidden', 'true');
                a.appendChild(icon);
                var name = document.createElement('span');
                name.textContent = f.name || 'File';
                a.appendChild(name);
                var size = document.createElement('span');
                size.className = 'chat-msg-file-size';
                size.textContent = sizeLabel(f.size);
                a.appendChild(size);
            }
            li.appendChild(a);
            ul.appendChild(li);
        });
        return ul;
    }

    function fileUrl(id) {
        var base = (boot.links && boot.links.file) || (String(boot.links.index).replace(/\/$/, '') + '/m~/file');
        return base.replace(/\/$/, '') + '/' + encodeURIComponent(String(id));
    }

    function sizeLabel(bytes) {
        var n = Number(bytes) || 0;
        if (n < 1024) {
            return n + ' B';
        }
        if (n < 1024 * 1024) {
            return Math.round(n / 1024) + ' KB';
        }
        return (Math.round(n / 1024 / 1024 * 10) / 10) + ' MB';
    }

    /* ------------------------------------------------------- reactions */

    /**
     * A message's reaction pills plus the "add a reaction" button that
     * opens a small picker of the eight allowed emoji. The button shows on
     * hover/focus (chat.css) and is always shown on a touch device.
     */
    function reactionsNode(m) {
        var wrap = document.createElement('div');
        wrap.className = 'chat-msg-reactions';

        var canReact = !!(state.conv && state.conv.can_post);
        var counts = m.reactions || {};
        var mine = m.my_reactions || [];
        REACTIONS.forEach(function (r) {
            var n = counts[r.emoji] || 0;
            if (n > 0) {
                wrap.appendChild(reactionPill(r, n, mine.indexOf(r.emoji) !== -1, canReact));
            }
        });

        var addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'chat-icon-btn chat-msg-react-btn';
        addBtn.title = 'Add a reaction';
        addBtn.setAttribute('aria-label', 'Add a reaction');
        addBtn.setAttribute('aria-haspopup', 'true');
        addBtn.setAttribute('aria-expanded', 'false');
        addBtn.disabled = !canReact;
        var icon = document.createElement('i');
        icon.className = 'fa-regular fa-face-smile';
        icon.setAttribute('aria-hidden', 'true');
        addBtn.appendChild(icon);
        wrap.appendChild(addBtn);

        var picker = document.createElement('div');
        picker.className = 'chat-react-picker';
        picker.setAttribute('role', 'menu');
        picker.hidden = true;
        REACTIONS.forEach(function (r) {
            picker.appendChild(reactionPickerItem(r));
        });
        wrap.appendChild(picker);

        addBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            var opening = picker.hidden;
            closeAllReactionPickers();
            picker.hidden = !opening;
            addBtn.setAttribute('aria-expanded', opening ? 'true' : 'false');
        });

        return wrap;
    }

    function reactionPill(r, n, mine, canReact) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'chat-reaction-pill' + (mine ? ' is-mine' : '');
        b.disabled = !canReact;
        b.setAttribute('data-react-emoji', r.emoji);
        b.setAttribute('aria-pressed', mine ? 'true' : 'false');
        b.setAttribute('aria-label', r.label + ', ' + n + (n === 1 ? ' reaction' : ' reactions') + (mine ? ', yours' : ''));
        var e = document.createElement('span');
        e.className = 'chat-reaction-emoji';
        e.textContent = r.emoji;
        b.appendChild(e);
        var count = document.createElement('span');
        count.className = 'chat-reaction-count';
        count.textContent = String(n);
        b.appendChild(count);
        return b;
    }

    function reactionPickerItem(r) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'chat-react-picker-item';
        b.setAttribute('role', 'menuitem');
        b.setAttribute('data-react-emoji', r.emoji);
        b.setAttribute('aria-label', r.label);
        b.title = r.label;
        b.textContent = r.emoji;
        return b;
    }

    function closeAllReactionPickers() {
        // root, not el.messages: a picker can be open in the thread pane too
        Array.prototype.forEach.call(root.querySelectorAll('.chat-react-picker'), function (p) {
            p.hidden = true;
        });
        Array.prototype.forEach.call(root.querySelectorAll('.chat-msg-react-btn'), function (b) {
            b.setAttribute('aria-expanded', 'false');
        });
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.chat-msg-reactions')) {
            closeAllReactionPickers();
        }
    });

    function handleReactionClick(e) {
        var btn = e.target.closest('[data-react-emoji]');
        if (!btn || btn.disabled) {
            return;
        }
        e.stopPropagation();
        var li = btn.closest('.chat-msg');
        var mid = li ? parseInt(li.getAttribute('data-message-id'), 10) : 0;
        if (!mid) {
            return;
        }
        var emoji = btn.getAttribute('data-react-emoji');
        closeAllReactionPickers();
        toggleReaction(mid, emoji);
    }

    el.messages.addEventListener('click', handleReactionClick);
    el.threadLog.addEventListener('click', handleReactionClick);

    /**
     * Optimistic: the pill moves at once, then the request reconciles it
     * with the server's own counts (or, on failure, puts back what was
     * there before).
     */
    function toggleReaction(mid, emoji) {
        var m = byId[mid];
        if (!m || !state.conv || !state.conv.can_post) {
            return;
        }
        var prevCounts = m.reactions || {};
        var prevMine = m.my_reactions || [];

        var mine = prevMine.slice();
        var counts = $.extend({}, prevCounts);
        var i = mine.indexOf(emoji);
        if (i === -1) {
            mine.push(emoji);
            counts[emoji] = (counts[emoji] || 0) + 1;
        } else {
            mine.splice(i, 1);
            counts[emoji] = Math.max(0, (counts[emoji] || 0) - 1);
            if (!counts[emoji]) {
                delete counts[emoji];
            }
        }
        applyReactions(mid, counts, mine);

        call('ajax_react', {message_id: mid, emoji: emoji})
            .done(function (r) {
                applyReactions(mid, r.counts || {}, r.mine || []);
            })
            .fail(function (xhr) {
                applyReactions(mid, prevCounts, prevMine);
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "That reaction couldn't be saved"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    /**
     * Redraws one message's reaction row in place, without touching the
     * rest of it — wherever that message is drawn (main log, the open
     * thread's parent slot, its replies list), the same as
     * updateMessageEverywhere() but for the one row a reaction touches.
     */
    function applyReactions(mid, counts, mine) {
        var m = byId[mid];
        if (!m) {
            return;
        }
        m.reactions = counts;
        m.my_reactions = mine;

        var mainLi = findMessage(mid);
        if (mainLi) {
            replaceReactionsNode(mainLi, m);
        }
        if (state.threadId === mid) {
            renderThreadParent(m);
        }
        var replyLi = threadFindMessage(mid);
        if (replyLi) {
            replaceReactionsNode(replyLi, m);
        }
    }

    function replaceReactionsNode(li, m) {
        var old = li.querySelector('.chat-msg-reactions');
        var fresh = reactionsNode(m);
        if (old) {
            old.replaceWith(fresh);
        } else {
            li.appendChild(fresh);
        }
    }

    /** What I just typed, shown at once until the server answers. */
    function pendingNode(text) {
        var names = [];
        var shown = text.replace(MENTION_TOKEN, function (all, label) {
            names.push(label);
            return '@' + label;
        });
        var draft = {user_id: boot.me, name: 'You', body: shown, mentions: names,
            created: new Date().toISOString(), reply_count: 0};
        draft.id = 0;
        var li = messageNode(draft);
        li.classList.add('chat-msg--pending');
        li.removeAttribute('data-message-id');
        li.setAttribute('data-pending', String(++state.pendingSeq));
        var note = document.createElement('div');
        note.className = 'chat-msg-sending';
        note.textContent = 'sending…';
        li.appendChild(note);
        return li;
    }

    /**
     * Text into nodes: links made links (split on URL_SPLIT, so a URL never
     * passes through innerHTML), each @Name the server named marked.
     */
    function fillText(target, text, mentions) {
        String(text).split(URL_SPLIT).forEach(function (part, i) {
            if (part === '') {
                return;
            }
            if (i % 2 === 1) {
                // trailing punctuation belongs to the sentence, not the link
                var tail = (part.match(/[.,!?;:)\]'"]+$/) || [''])[0];
                var href = tail ? part.slice(0, -tail.length) : part;
                var a = document.createElement('a');
                a.href = href;
                a.rel = 'noopener noreferrer nofollow';
                a.target = '_blank';
                a.textContent = href;
                target.appendChild(a);
                if (tail) {
                    target.appendChild(document.createTextNode(tail));
                }
            } else {
                fillMentions(target, part, mentions);
            }
        });
    }

    function fillMentions(target, text, mentions) {
        var marks = mentions.filter(Boolean).map(function (n) {
            return '@' + n;
        }).sort(function (a, b) {
            return b.length - a.length;
        });
        var rest = text;
        while (rest !== '' && marks.length) {
            var at = -1;
            var mark = '';
            marks.forEach(function (candidate) {
                var i = rest.indexOf(candidate);
                if (i !== -1 && (at === -1 || i < at)) {
                    at = i;
                    mark = candidate;
                }
            });
            if (at === -1) {
                break;
            }
            if (at > 0) {
                target.appendChild(document.createTextNode(rest.slice(0, at)));
            }
            var span = document.createElement('span');
            span.className = 'chat-mention';
            span.textContent = mark;
            target.appendChild(span);
            rest = rest.slice(at + mark.length);
        }
        if (rest !== '') {
            target.appendChild(document.createTextNode(rest));
        }
    }

    function timeLabel(iso) {
        var d = iso ? new Date(iso) : null;
        if (!d || isNaN(d.getTime())) {
            return '';
        }
        var time = d.toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'});
        if (d.toDateString() === new Date().toDateString()) {
            return time;
        }
        return d.toLocaleDateString([], {month: 'short', day: 'numeric'}) + ', ' + time;
    }

    /** A run of messages from one person within a few minutes shows its name once. */
    function regroup() {
        var prev = null;
        Array.prototype.forEach.call(el.messages.children, function (li) {
            var same = prev
                && prev.getAttribute('data-user') === li.getAttribute('data-user')
                && Math.abs(Date.parse(li.getAttribute('data-created')) - Date.parse(prev.getAttribute('data-created'))) < GROUP_GAP_MS;
            li.classList.toggle('chat-msg--cont', !!same);
            prev = li;
        });
    }

    /* ---------------------------------------------------- load earlier */

    function loadEarlier() {
        if (!state.open || !state.hasEarlier || state.loadingEarlier || !state.oldest) {
            return;
        }
        state.loadingEarlier = true;
        var cid = state.open;
        var gen = state.gen;
        var height = el.log.scrollHeight;
        var top = el.log.scrollTop;

        call('ajax_history', {conversation_id: cid, before_id: state.oldest})
            .done(function (r) {
                if (gen !== state.gen) {
                    return;
                }
                var page = (r.messages || []).filter(isTop);
                var nodes = document.createDocumentFragment();
                page.forEach(function (m) {
                    if (!findMessage(m.id)) {
                        nodes.appendChild(messageNode(m));
                    }
                });
                el.messages.insertBefore(nodes, el.messages.firstChild);
                if (page.length) {
                    state.oldest = page[0].id;
                }
                state.hasEarlier = !!r.has_earlier;
                el.earlier.hidden = !state.hasEarlier;
                regroup();
                // keep what was on screen where it was
                el.log.scrollTop = el.log.scrollHeight - height + top;
            })
            .always(function () {
                state.loadingEarlier = false;
            });
    }

    el.log.addEventListener('scroll', function () {
        if (el.log.scrollTop < NEAR_BOTTOM) {
            loadEarlier();
        }
    });
    el.earlier.addEventListener('click', loadEarlier);

    /* ------------------------------------------------------------ thread */

    /** Only within the thread pane's own replies list — never the main log. */
    function threadFindMessage(mid) {
        return el.threadReplies.querySelector('[data-message-id="' + String(parseInt(mid, 10)) + '"]');
    }

    function maxThreadId(messages) {
        var n = state.threadAfter;
        messages.forEach(function (m) {
            n = Math.max(n, m.id);
        });
        return n;
    }

    function threadNearBottom() {
        return el.threadLog.scrollHeight - el.threadLog.scrollTop - el.threadLog.clientHeight < NEAR_BOTTOM;
    }

    function threadScrollToEnd() {
        el.threadLog.scrollTop = el.threadLog.scrollHeight;
    }

    /** A run of replies from one person within a few minutes shows its name once, same rule as the main log. */
    function threadRegroup() {
        var prev = null;
        Array.prototype.forEach.call(el.threadReplies.children, function (li) {
            var same = prev
                && prev.getAttribute('data-user') === li.getAttribute('data-user')
                && Math.abs(Date.parse(li.getAttribute('data-created')) - Date.parse(prev.getAttribute('data-created'))) < GROUP_GAP_MS;
            li.classList.toggle('chat-msg--cont', !!same);
            prev = li;
        });
    }

    /** The parent, drawn like any message (its own menu, reactions, files — just no reply-count row or "Reply in thread"). */
    function renderThreadParent(m) {
        byId[m.id] = m;
        el.threadParent.replaceChildren(messageNode(m, {thread: true}));
    }

    /**
     * Opens the thread pane for message id mid (a top-level message in the
     * open conversation): draws what is already known of it at once, then
     * asks ajax_thread for the parent and its replies. gen is the main
     * conversation's generation and tgen this thread's own — captured
     * before the request, checked when it answers, so closing the
     * conversation, or closing or reopening this thread, drops a late
     * answer instead of drawing it.
     */
    function openThread(mid) {
        if (!state.open || !mid) {
            return;
        }
        closeThread();

        var gen = state.gen;
        var tgen = ++state.threadGen;
        var cid = state.open;
        state.threadId = mid;
        state.threadLoading = true;
        state.threadAfter = 0;
        state.threadSince = '';
        state.threadOldest = 0;
        state.threadHasEarlier = false;

        var known = byId[mid];
        if (known) {
            renderThreadParent(known);
        }
        if (state.conv) {
            threadComposer.applyPostability(state.conv);
        }
        root.classList.add('chat--thread-open');
        el.thread.hidden = false;

        call('ajax_thread', {conversation_id: cid, message_id: mid})
            .done(function (r) {
                if (gen !== state.gen || tgen !== state.threadGen) {
                    return;
                }
                state.threadLoading = false;
                if (r.parent) {
                    renderThreadParent(r.parent);
                }
                var replies = r.replies || [];
                replies.forEach(function (reply) {
                    if (!threadFindMessage(reply.id)) {
                        el.threadReplies.appendChild(messageNode(reply, {thread: true}));
                    }
                });
                state.threadAfter = maxThreadId(replies);
                state.threadOldest = replies.length ? replies[0].id : 0;
                state.threadHasEarlier = !!r.has_earlier;
                el.threadEarlier.hidden = !state.threadHasEarlier;
                state.threadSince = r.server_time || '';
                threadRegroup();
                threadScrollToEnd();
            })
            .fail(function (xhr) {
                if (gen !== state.gen || tgen !== state.threadGen) {
                    return;
                }
                state.threadLoading = false;
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                closeThread();
                setStatus(refusal(xhr, "That thread couldn't be opened"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    /** Back to no thread open; harmless to call when none is. */
    function closeThread() {
        if (!state.threadId) {
            return;
        }
        state.threadGen++;
        state.threadId = 0;
        state.threadLoading = false;
        state.threadAfter = 0;
        state.threadSince = '';
        state.threadOldest = 0;
        state.threadHasEarlier = false;
        state.threadLoadingEarlier = false;
        threadComposer.cancelEdit();
        threadComposer.closeMentionList();
        threadComposer.clearUploads();
        root.classList.remove('chat--thread-open');
        el.thread.hidden = true;
        el.threadParent.replaceChildren();
        el.threadReplies.replaceChildren();
        el.threadNote.textContent = '';
        state.typedAt.thread = 0;
        showTyping(el.threadTyping, []);
    }

    /** New and changed replies from the poll's thread portion, same shape as merge(). */
    function threadMerge(fresh, changed) {
        var stick = threadNearBottom();

        changed.concat(fresh).forEach(function (m) {
            state.threadAfter = Math.max(state.threadAfter, m.id);
            var have = threadFindMessage(m.id);
            if (have) {
                have.replaceWith(messageNode(m, {thread: true}));
            } else if (m.id > state.threadOldest || state.threadOldest === 0) {
                el.threadReplies.appendChild(messageNode(m, {thread: true}));
                if (state.threadOldest === 0) {
                    state.threadOldest = m.id;
                }
            }
        });

        threadRegroup();
        if (stick && fresh.length) {
            threadScrollToEnd();
        }
    }

    function threadLoadEarlier() {
        if (!state.threadId || !state.threadHasEarlier || state.threadLoadingEarlier || !state.threadOldest) {
            return;
        }
        state.threadLoadingEarlier = true;
        var mid = state.threadId;
        var cid = state.open;
        var gen = state.gen;
        var tgen = state.threadGen;
        var height = el.threadLog.scrollHeight;
        var top = el.threadLog.scrollTop;

        call('ajax_thread', {conversation_id: cid, message_id: mid, before_id: state.threadOldest})
            .done(function (r) {
                if (gen !== state.gen || tgen !== state.threadGen) {
                    return;
                }
                var page = r.replies || [];
                var nodes = document.createDocumentFragment();
                page.forEach(function (m) {
                    if (!threadFindMessage(m.id)) {
                        nodes.appendChild(messageNode(m, {thread: true}));
                    }
                });
                el.threadReplies.insertBefore(nodes, el.threadReplies.firstChild);
                if (page.length) {
                    state.threadOldest = page[0].id;
                }
                state.threadHasEarlier = !!r.has_earlier;
                el.threadEarlier.hidden = !state.threadHasEarlier;
                threadRegroup();
                // keep what was on screen where it was
                el.threadLog.scrollTop = el.threadLog.scrollHeight - height + top;
            })
            .always(function () {
                state.threadLoadingEarlier = false;
            });
    }

    el.threadLog.addEventListener('scroll', function () {
        if (el.threadLog.scrollTop < NEAR_BOTTOM) {
            threadLoadEarlier();
        }
    });
    el.threadEarlier.addEventListener('click', threadLoadEarlier);

    /* --------------------------------------------------- composer helpers */

    /**
     * The "@word" ending right at the caret, only when it starts at the
     * beginning of the text or right after whitespace — never inside a
     * word, so "name@example.com" or "@Bentley" mid-type never opens it.
     * Shared by both composers (each passes its own textarea).
     */
    function mentionQueryAt(body, pos) {
        var before = body.value.slice(0, pos);
        var m = before.match(/(?:^|\s)@([A-Za-z][A-Za-z'-]{0,39})$/);
        if (!m) {
            return null;
        }
        return {start: pos - m[1].length - 1, query: m[1]};
    }

    /** Regex-escape one piece of text so it can go inside a RegExp literal. */
    function escapeRegExp(s) {
        return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    /**
     * "@Name" -> "@[Name](user:id)" for every name a composer's mentionMap
     * knows, so the composer can keep showing plain text while the server
     * still gets the token it needs to record the mention. Longest names
     * first (so "Ben Franklin" is not left as a dangling "@Ben" +
     * "Franklin" once "Ben" is also a known name), and only a whole name —
     * "@Ben" does not match inside "@Bentley" — never a bare "@" with
     * nothing recognized after it.
     */
    function applyMentionTokens(text, map) {
        var names = Object.keys(map).sort(function (a, b) {
            return b.length - a.length;
        });
        var result = text;
        names.forEach(function (name) {
            var id = map[name];
            if (!id || !name) {
                return;
            }
            var re = new RegExp('@' + escapeRegExp(name) + '(?![A-Za-z0-9])', 'g');
            result = result.replace(re, '@[' + name + '](user:' + id + ')');
        });
        return result;
    }

    /**
     * Builds one composer — its own mentionMap, @-completion state and
     * chosen-but-not-sent uploads, so each composer has exactly one of
     * each by construction, never shared and never mixed up between the
     * main one and the thread pane's. Both are built by this one factory;
     * only their elements, where they append a sent message, how they find
     * an already-drawn one, and parentId() (0 for the main composer, the
     * open thread's id for the other) differ.
     *
     * opts: {compose, body, send, note, uploadsEl, mentionList, attach,
     * fileInput, list, findNode(mid), regroup(), scrollToEnd(), active(),
     * parentId(), nodeOpts, sendLabel, placeholder, failMessage}.
     */
    function makeComposer(opts) {
        var body = opts.body;
        var sendBtn = opts.send;
        var note = opts.note;
        var uploadsEl = opts.uploadsEl;
        var mentionListEl = opts.mentionList;
        var nodeOpts = opts.nodeOpts || {};

        var editing = 0;
        var mentionMap = {};
        var mention = {active: false, start: -1, end: -1, query: '', items: [], activeIndex: -1, seq: 0, timer: null};
        var uploads = [];
        var uploadSeq = 0;

        function autosize() {
            body.style.height = 'auto';
            body.style.height = Math.min(body.scrollHeight, 200) + 'px';
        }

        /* ---- @-completion ---- */

        function checkMention() {
            if (!opts.active() || body.disabled || body.selectionStart !== body.selectionEnd) {
                closeMentionList();
                return;
            }
            var hit = mentionQueryAt(body, body.selectionStart);
            if (!hit) {
                closeMentionList();
                return;
            }
            mention.active = true;
            mention.start = hit.start;
            mention.end = body.selectionStart;
            mention.query = hit.query;
            clearTimeout(mention.timer);
            mention.timer = setTimeout(fetchMentionMatches, 250);
        }

        function fetchMentionMatches() {
            if (!mention.active) {
                return;
            }
            var ticket = ++mention.seq;
            var cid = state.open;
            call('ajax_members', {conversation_id: cid, q: mention.query}).done(function (r) {
                if (ticket !== mention.seq || !mention.active || cid !== state.open) {
                    return;
                }
                renderMentionList(r.people || []);
            });
        }

        function renderMentionList(people) {
            mention.items = people;
            mention.activeIndex = people.length ? 0 : -1;
            mentionListEl.replaceChildren();
            if (!people.length) {
                mentionListEl.hidden = true;
                body.setAttribute('aria-expanded', 'false');
                return;
            }
            var items = document.createDocumentFragment();
            people.forEach(function (p, i) {
                var li = document.createElement('li');
                li.setAttribute('role', 'option');
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'chat-mention-item' + (i === 0 ? ' is-active' : '');
                b.setAttribute('data-mention-person', String(p.id));
                b.setAttribute('data-mention-name', p.name);
                b.textContent = p.name;
                li.appendChild(b);
                items.appendChild(li);
            });
            mentionListEl.replaceChildren(items);
            mentionListEl.hidden = false;
            body.setAttribute('aria-expanded', 'true');
        }

        function moveMentionActive(delta) {
            if (!mention.items.length) {
                return;
            }
            mention.activeIndex = (mention.activeIndex + delta + mention.items.length) % mention.items.length;
            Array.prototype.forEach.call(mentionListEl.querySelectorAll('.chat-mention-item'), function (b, i) {
                b.classList.toggle('is-active', i === mention.activeIndex);
            });
        }

        /** Replaces the typed "@word" with "@Name " (plain text) and records the mapping for send/save to tokenize. */
        function pickMention(id, name) {
            var text = body.value;
            var insert = '@' + name + ' ';
            body.value = text.slice(0, mention.start) + insert + text.slice(mention.end);
            var caret = mention.start + insert.length;
            body.setSelectionRange(caret, caret);
            mentionMap[name] = id;
            closeMentionList();
            autosize();
            body.focus();
        }

        function closeMentionList() {
            mention.active = false;
            mention.items = [];
            mention.activeIndex = -1;
            clearTimeout(mention.timer);
            mentionListEl.hidden = true;
            mentionListEl.replaceChildren();
            body.setAttribute('aria-expanded', 'false');
        }

        mentionListEl.addEventListener('click', function (e) {
            var b = e.target.closest('[data-mention-person]');
            if (!b) {
                return;
            }
            pickMention(parseInt(b.getAttribute('data-mention-person'), 10), b.getAttribute('data-mention-name'));
        });

        /* ---- edit ---- */

        function startEdit(m) {
            if (!m || body.disabled) {
                return;
            }
            closeMentionList();
            editing = m.id;
            mentionMap = {};
            var ids = m.mention_ids || {};
            Object.keys(ids).forEach(function (name) {
                mentionMap[name] = ids[name];
            });
            body.value = m.body;
            autosize();
            body.focus();
            sendBtn.textContent = 'Save';
            note.textContent = 'Editing — Esc to cancel';
        }

        function isEditing(mid) {
            return editing === mid;
        }

        function cancelEdit() {
            if (!editing) {
                return;
            }
            editing = 0;
            mentionMap = {};
            body.value = '';
            autosize();
            sendBtn.textContent = opts.sendLabel;
            note.textContent = '';
        }

        function saveEdit() {
            closeMentionList();
            var mid = editing;
            var tokenized = applyMentionTokens(body.value, mentionMap);
            sendBtn.disabled = true;

            call('ajax_edit', {message_id: mid, body: tokenized})
                .done(function (r) {
                    if (r.message) {
                        updateMessageEverywhere(r.message);
                    }
                    cancelEdit();
                })
                .fail(function (xhr) {
                    if (xhr.status === 401) {
                        signedOut();
                        return;
                    }
                    note.textContent = refusal(xhr, "Your edit couldn't be saved — try again");
                })
                .always(function () {
                    sendBtn.disabled = false;
                });
        }

        /* ---- uploads ---- */

        opts.attach.addEventListener('click', function () {
            if (!opts.active() || opts.attach.disabled) {
                return;
            }
            opts.fileInput.click();
        });

        opts.fileInput.addEventListener('change', function () {
            var files = Array.prototype.slice.call(opts.fileInput.files || []);
            opts.fileInput.value = '';
            files.forEach(uploadFile);
        });

        function uploadFile(file) {
            var cid = state.open;
            if (!cid || !opts.active()) {
                return;
            }
            // over PHP's own limit the post arrives empty, so say it here first,
            // in the server's own words (Attachments::too_big())
            if (file.size > MAX_UPLOAD_BYTES) {
                note.textContent = 'That file is over ' + (parseInt(boot.max_upload_mb, 10) || 10) + ' MB.';
                return;
            }
            note.textContent = '';

            var entry = {key: ++uploadSeq, aid: 0, name: file.name, size: file.size, chip: null};
            entry.chip = uploadChip(entry);
            uploads.push(entry);
            uploadsEl.appendChild(entry.chip);
            showUploads();

            var form = new window.FormData();
            form.append('conversation_id', String(cid));
            form.append('file', file, file.name);

            call('ajax_upload', form)
                .done(function (r) {
                    if (cid !== state.open || uploads.indexOf(entry) === -1) {
                        return;
                    }
                    if (!r || !r.attachment) {
                        dropUpload(entry);
                        note.textContent = "The file didn't arrive — try again.";
                        return;
                    }
                    entry.aid = r.attachment.id;
                    entry.name = r.attachment.name;
                    entry.size = r.attachment.size;
                    var fresh = uploadChip(entry);
                    entry.chip.replaceWith(fresh);
                    entry.chip = fresh;
                })
                .fail(function (xhr) {
                    if (cid !== state.open || uploads.indexOf(entry) === -1) {
                        return;
                    }
                    dropUpload(entry);
                    if (xhr.status === 401) {
                        signedOut();
                        return;
                    }
                    note.textContent = refusal(xhr, "The file didn't arrive — try again.");
                });
        }

        /** A chip: the name, the size (or "uploading…"), and × to take it off. */
        function uploadChip(entry) {
            var li = document.createElement('li');
            li.className = 'chat-upload' + (entry.aid ? '' : ' chat-upload--busy');
            var name = document.createElement('span');
            name.className = 'chat-upload-name';
            name.textContent = entry.name;
            name.title = entry.name;
            li.appendChild(name);
            var size = document.createElement('span');
            size.className = 'chat-upload-size';
            size.textContent = entry.aid ? sizeLabel(entry.size) : 'uploading…';
            li.appendChild(size);
            var x = document.createElement('button');
            x.type = 'button';
            x.className = 'chat-upload-remove';
            x.setAttribute('aria-label', 'Remove ' + entry.name);
            x.title = 'Remove';
            x.textContent = '×';
            x.addEventListener('click', function () {
                dropUpload(entry);
                body.focus();
            });
            li.appendChild(x);
            return li;
        }

        function dropUpload(entry) {
            var i = uploads.indexOf(entry);
            if (i !== -1) {
                uploads.splice(i, 1);
            }
            if (entry.chip) {
                entry.chip.remove();
            }
            showUploads();
        }

        function clearUploads() {
            uploads = [];
            uploadsEl.replaceChildren();
            showUploads();
        }

        function showUploads() {
            uploadsEl.hidden = uploads.length === 0;
        }

        function uploadsBusy() {
            return uploads.some(function (u) { return !u.aid; });
        }

        /* ---- GIFs (only when the server says they're on) ---- */

        // The browser never contacts GIPHY: results come from ajax_gif_search
        // with previews served through Chat (rout_gif_preview), and a pick
        // is fetched and stored by the server (ajax_gif_pick), then sent
        // like any message with one attachment.
        var gif = {btn: null, pop: null, q: null, grid: null, note: null, seq: 0, timer: null, last: '', picking: false};

        if (boot.gifs_on) {
            gif.btn = document.createElement('button');
            gif.btn.type = 'button';
            gif.btn.className = 'chat-icon-btn chat-gif-btn';
            gif.btn.title = 'Add a GIF';
            gif.btn.setAttribute('aria-label', 'Add a GIF');
            gif.btn.setAttribute('aria-haspopup', 'dialog');
            gif.btn.setAttribute('aria-expanded', 'false');
            gif.btn.textContent = 'GIF';
            opts.attach.after(gif.btn);
            opts.compose.classList.add('chat-compose--gifs');

            gif.pop = document.createElement('div');
            gif.pop.className = 'chat-gif-pop';
            gif.pop.setAttribute('role', 'dialog');
            gif.pop.setAttribute('aria-label', 'Search GIFs');
            gif.pop.hidden = true;

            gif.q = document.createElement('input');
            gif.q.type = 'search';
            gif.q.className = 'chat-gif-q';
            gif.q.placeholder = 'Search GIFs';
            gif.q.setAttribute('aria-label', 'Search GIFs');
            gif.q.autocomplete = 'off';
            gif.q.maxLength = 50;
            gif.pop.appendChild(gif.q);

            gif.grid = document.createElement('ul');
            gif.grid.className = 'chat-gif-grid';
            gif.grid.setAttribute('aria-label', 'GIFs');
            gif.pop.appendChild(gif.grid);

            gif.note = document.createElement('p');
            gif.note.className = 'chat-gif-note';
            gif.note.setAttribute('role', 'status');
            gif.note.textContent = 'Type to search.';
            gif.pop.appendChild(gif.note);

            var credit = document.createElement('p');
            credit.className = 'chat-gif-credit';
            credit.textContent = 'Powered by GIPHY';
            gif.pop.appendChild(credit);

            opts.compose.appendChild(gif.pop);

            gif.btn.addEventListener('click', function (e) {
                e.stopPropagation();
                if (gif.pop.hidden) {
                    openGif();
                } else {
                    closeGif();
                }
            });

            gif.q.addEventListener('input', function () {
                clearTimeout(gif.timer);
                gif.timer = setTimeout(searchGifs, 300);
            });

            gif.pop.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    closeGif();
                    gif.btn.focus();
                } else if (e.key === 'Enter' && e.target === gif.q) {
                    // never the form's submit (that would send the message)
                    e.preventDefault();
                    clearTimeout(gif.timer);
                    searchGifs();
                }
            });

            gif.grid.addEventListener('click', function (e) {
                var b = e.target.closest('[data-gif-token]');
                if (b) {
                    pickGif(b.getAttribute('data-gif-token'), b.getAttribute('data-gif-title') || '');
                }
            });

            document.addEventListener('click', function (e) {
                if (!gif.pop.hidden && !gif.pop.contains(e.target) && e.target !== gif.btn) {
                    closeGif();
                }
            });
        }

        function openGif() {
            if (!gif.pop || !opts.active() || gif.btn.disabled) {
                return;
            }
            closeMentionList();
            gif.pop.hidden = false;
            gif.btn.setAttribute('aria-expanded', 'true');
            gif.q.focus();
        }

        function closeGif() {
            if (!gif.pop) {
                return;
            }
            clearTimeout(gif.timer);
            gif.seq++;
            gif.pop.hidden = true;
            gif.btn.setAttribute('aria-expanded', 'false');
        }

        function searchGifs() {
            var q = gif.q.value.trim();
            if (q === gif.last && gif.grid.children.length) {
                return;
            }
            var ticket = ++gif.seq;
            if (q === '') {
                gif.last = '';
                gif.grid.replaceChildren();
                gif.note.textContent = 'Type to search.';
                return;
            }
            gif.note.textContent = 'Searching…';
            call('ajax_gif_search', {q: q})
                .done(function (r) {
                    if (ticket !== gif.seq) {
                        return;
                    }
                    gif.last = q;
                    renderGifs(r.results || []);
                })
                .fail(function (xhr) {
                    if (ticket !== gif.seq) {
                        return;
                    }
                    if (xhr.status === 401) {
                        signedOut();
                        return;
                    }
                    gif.note.textContent = refusal(xhr, "GIFs couldn't be searched — try again.");
                });
        }

        function renderGifs(results) {
            var items = document.createDocumentFragment();
            results.forEach(function (g) {
                var li = document.createElement('li');
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'chat-gif-item';
                b.setAttribute('data-gif-token', g.token);
                b.setAttribute('data-gif-title', g.title || '');
                b.title = g.title || 'GIF';
                var img = document.createElement('img');
                img.src = g.preview;
                img.alt = g.title || 'GIF';
                img.loading = 'lazy';
                if (g.width > 0 && g.height > 0) {
                    img.width = g.width;
                    img.height = g.height;
                }
                b.appendChild(img);
                li.appendChild(b);
                items.appendChild(li);
            });
            gif.grid.replaceChildren(items);
            gif.note.textContent = results.length ? '' : 'No GIFs found.';
        }

        /** Stored on the server, then sent at once as a message of its own. */
        function pickGif(token, title) {
            var cid = state.open;
            var parentId = opts.parentId();
            // one pick at a time per composer: a second click while one is pending is ignored
            if (!cid || !opts.active() || gif.btn.disabled || gif.picking) {
                return;
            }
            gif.picking = true;
            closeGif();
            note.textContent = '';
            var pending = pendingNode('');
            opts.list.appendChild(pending);
            opts.regroup();
            opts.scrollToEnd();

            function failed(xhr, fallback) {
                gif.picking = false;
                pending.remove();
                if (xhr && xhr.status === 401) {
                    signedOut();
                    return;
                }
                if (cid === state.open && opts.parentId() === parentId) {
                    note.textContent = refusal(xhr, fallback);
                }
            }

            call('ajax_gif_pick', {conversation_id: cid, token: token, title: title})
                .done(function (r) {
                    if (!pending.isConnected) {
                        gif.picking = false;
                        return;
                    }
                    if (!r || !r.attachment) {
                        failed(null, "That GIF couldn't be sent — try again.");
                        return;
                    }
                    call('ajax_send', {conversation_id: cid, body: '', parent_id: parentId, attachment_ids: [r.attachment.id]})
                        .done(function (s) {
                            gif.picking = false;
                            if (!pending.isConnected) {
                                return;
                            }
                            if (s.message && !opts.findNode(s.message.id)) {
                                pending.replaceWith(messageNode(s.message, nodeOpts));
                            } else {
                                pending.remove();
                            }
                            opts.regroup();
                        })
                        .fail(function (xhr) {
                            failed(xhr, "That GIF couldn't be sent — try again.");
                        });
                })
                .fail(function (xhr) {
                    failed(xhr, "That GIF couldn't be sent — try again.");
                });
        }

        /* ---- send ---- */

        function send() {
            var text = body.value;
            if (!opts.active() || body.disabled) {
                return;
            }
            if (editing) {
                if (text.trim() !== '') {
                    saveEdit();
                }
                return;
            }
            if (text.trim() === '' && uploads.length === 0) {
                return;
            }
            if (uploadsBusy()) {
                note.textContent = 'Wait for the file to finish uploading.';
                return;
            }
            closeMentionList();
            var sending = uploads.slice();
            var attachmentIds = sending.map(function (u) { return u.aid; });
            clearUploads();
            var cid = state.open;
            var parentId = opts.parentId();
            var tokenized = applyMentionTokens(text, mentionMap);
            var pending = pendingNode(tokenized);
            opts.list.appendChild(pending);
            opts.regroup();
            opts.scrollToEnd();
            body.value = '';
            note.textContent = '';
            autosize();
            mentionMap = {};
            // ajax_send clears the server's mark; typingIn stays, so the next
            // poll says stop too, in case one already in flight marked it again
            state.typedAt[opts.typingKey] = 0;

            call('ajax_send', {conversation_id: cid, body: tokenized, parent_id: parentId, attachment_ids: attachmentIds})
                .done(function (r) {
                    if (!pending.isConnected) {
                        return;
                    }
                    if (r.message && !opts.findNode(r.message.id)) {
                        pending.replaceWith(messageNode(r.message, nodeOpts));
                    } else {
                        pending.remove();
                    }
                    opts.regroup();
                })
                .fail(function (xhr) {
                    pending.remove();
                    if (xhr.status === 401) {
                        signedOut();
                        return;
                    }
                    if (cid === state.open && opts.parentId() === parentId) {
                        if (body.value === '') {
                            body.value = text;
                            autosize();
                        }
                        // the files are still unsent on the server: put their chips back
                        sending.forEach(function (u) {
                            if (uploads.indexOf(u) === -1) {
                                u.chip = uploadChip(u);
                                uploads.push(u);
                                uploadsEl.appendChild(u.chip);
                            }
                        });
                        showUploads();
                        note.textContent = refusal(xhr, opts.failMessage);
                    }
                });
        }

        /* ---- wiring ---- */

        opts.compose.addEventListener('submit', function (e) {
            e.preventDefault();
            send();
        });

        body.addEventListener('keydown', function (e) {
            if (mention.active && !mentionListEl.hidden) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    moveMentionActive(1);
                    return;
                }
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    moveMentionActive(-1);
                    return;
                }
                if (e.key === 'Enter') {
                    e.preventDefault();
                    var picked = mention.items[mention.activeIndex];
                    if (picked) {
                        pickMention(picked.id, picked.name);
                    }
                    return;
                }
                if (e.key === 'Escape') {
                    e.preventDefault();
                    closeMentionList();
                    return;
                }
            }
            if (e.key === 'Escape' && editing) {
                e.preventDefault();
                cancelEdit();
            } else if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                send();
            }
        });

        body.addEventListener('input', function () {
            autosize();
            checkMention();
            // an edit of a sent message is not "typing"; emptying the box stops it
            state.typedAt[opts.typingKey] = (!editing && body.value.trim() !== '') ? Date.now() : 0;
        });

        ['keyup', 'click'].forEach(function (type) {
            body.addEventListener(type, function (e) {
                if (type === 'keyup' && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].indexOf(e.key) === -1) {
                    return;
                }
                checkMention();
            });
        });

        document.addEventListener('click', function (e) {
            if (!opts.compose.contains(e.target)) {
                closeMentionList();
            }
        });

        return {
            startEdit: startEdit,
            isEditing: isEditing,
            cancelEdit: cancelEdit,
            closeMentionList: closeMentionList,
            clearUploads: function () {
                clearUploads();
                closeGif();
            },
            applyPostability: function (c) {
                body.disabled = !c.can_post;
                sendBtn.disabled = !c.can_post;
                opts.attach.disabled = !c.can_post;
                if (gif.btn) {
                    gif.btn.disabled = !c.can_post;
                    if (!c.can_post) {
                        closeGif();
                    }
                }
                body.placeholder = c.can_post ? opts.placeholder : '';
                if (!editing) {
                    note.textContent = c.can_post ? '' : (c.post_note || '');
                }
            }
        };
    }

    var mainComposer = makeComposer({
        compose: el.compose,
        body: el.body,
        send: el.send,
        note: el.note,
        uploadsEl: el.uploads,
        mentionList: el.mentionList,
        attach: el.attach,
        fileInput: el.fileInput,
        list: el.messages,
        findNode: findMessage,
        regroup: regroup,
        scrollToEnd: scrollToEnd,
        active: function () { return !!state.open; },
        parentId: function () { return 0; },
        nodeOpts: {},
        sendLabel: 'Send',
        typingKey: 'main',
        placeholder: 'Write a message',
        failMessage: "Your message couldn't be sent — try again"
    });

    var threadComposer = makeComposer({
        compose: el.threadCompose,
        body: el.threadBody,
        send: el.threadSend,
        note: el.threadNote,
        uploadsEl: el.threadUploads,
        mentionList: el.threadMentionList,
        attach: el.threadAttach,
        fileInput: el.threadFileInput,
        list: el.threadReplies,
        findNode: threadFindMessage,
        regroup: threadRegroup,
        scrollToEnd: threadScrollToEnd,
        active: function () { return !!state.open && !!state.threadId; },
        parentId: function () { return state.threadId; },
        nodeOpts: {thread: true},
        sendLabel: 'Reply',
        typingKey: 'thread',
        placeholder: 'Reply',
        failMessage: "Your reply couldn't be sent — try again"
    });

    /* ------------------------------------------------------------ menu */

    function setMuteLabel() {
        var b = el.menuItems.querySelector('[data-menu="mute"] span');
        b.textContent = state.conv && state.conv.muted ? 'Unmute' : 'Mute';
    }

    function closeMenu() {
        el.menuItems.hidden = true;
        el.menuBtn.setAttribute('aria-expanded', 'false');
    }

    el.menuBtn.addEventListener('click', function () {
        var opening = el.menuItems.hidden;
        el.menuItems.hidden = !opening;
        el.menuBtn.setAttribute('aria-expanded', opening ? 'true' : 'false');
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.chat-menu')) {
            closeMenu();
        }
    });

    el.menuItems.addEventListener('click', function (e) {
        var item = e.target.closest('[data-menu]');
        if (!item || !state.open) {
            return;
        }
        closeMenu();
        var cid = state.open;

        if (item.getAttribute('data-menu') === 'mute') {
            var muted = !(state.conv && state.conv.muted);
            call('ajax_mute_conversation', {conversation_id: cid, muted: muted ? '1' : '0'}).done(function (r) {
                if (state.conv && cid === state.open) {
                    state.conv.muted = !!r.muted;
                    setMuteLabel();
                }
                renderList(r.list || state.list);
            });
        } else if (item.getAttribute('data-menu') === 'leave') {
            call('ajax_leave', {conversation_id: cid})
                .done(function (r) {
                    renderList(r.list || []);
                    if (cid === state.open) {
                        closeConversation('');
                    }
                })
                .fail(function (xhr) {
                    el.note.textContent = refusal(xhr, "You couldn't leave — try again");
                });
        } else if (item.getAttribute('data-menu') === 'members') {
            openMembersDialog(cid);
        } else if (item.getAttribute('data-menu') === 'export') {
            openExportDialog(cid);
        }
    });

    /* ------------------------------------------------- export dialog -- */

    /**
     * Export…: a room's moderators export the room, everyone else a copy of
     * a conversation they can read (submit_export decides either way). A
     * plain POST to this conversation's page, carrying the form's CSRF
     * token: the answer is the file, so the page stays put while the
     * browser saves it. retry (boot.export_retry, a refused post's values
     * and why) fills the dialog in again.
     */
    function openExportDialog(cid, retry) {
        var c = state.conv || {};
        var kind = c.kind === 'room' && c.can_moderate ? 'room' : 'personal';
        el.exportForm.setAttribute('action', conversationUrl(cid));
        el.exportForm.querySelector('.chat-export-id').value = String(cid);
        el.exportForm.querySelector('.chat-export-kind').value = kind;
        el.exportTitle.textContent = kind === 'room' ? 'Export this room' : 'Export this conversation';
        el.exportHelp.textContent = kind === 'room'
            ? 'Every message in the room, threads included. The export is logged.'
            : 'A copy for your own records, threads included. The export is logged.';
        el.exportForm.querySelector('.chat-export-from').value = retry ? (retry.from || '') : '';
        el.exportForm.querySelector('.chat-export-to').value = retry ? (retry.to || '') : '';
        var format = (retry && retry.format === 'pdf') ? 'pdf' : 'csv';
        el.exportForm.querySelector('input[name="format"][value="' + format + '"]').checked = true;
        el.exportNote.textContent = retry ? (retry.message || '') : '';
        el.exportDialog.hidden = false;
        el.exportForm.querySelector('.chat-export-from').focus();
    }

    function closeExportDialog() {
        el.exportDialog.hidden = true;
    }

    el.exportForm.addEventListener('submit', function (e) {
        var from = el.exportForm.querySelector('.chat-export-from').value;
        var to = el.exportForm.querySelector('.chat-export-to').value;
        if (from && to && from > to) {
            e.preventDefault();
            el.exportNote.textContent = 'The start date is after the end date.';
            return;
        }
        // the browser posts the form and saves the answer; nothing to wait for here
        setTimeout(closeExportDialog, 0);
    });

    el.exportCancel.addEventListener('click', closeExportDialog);

    el.exportDialog.addEventListener('click', function (e) {
        if (e.target === el.exportDialog) {
            closeExportDialog();
        }
    });

    el.exportDialog.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeExportDialog();
        }
    });

    /* ------------------------------------------------- members panel -- */

    function openMembersDialog(cid) {
        el.membersDialog.setAttribute('data-conversation', String(cid));
        el.membersDialog.hidden = false;
        call('ajax_members_list', {conversation_id: cid}).done(function (r) {
            if (parseInt(el.membersDialog.getAttribute('data-conversation'), 10) === cid) {
                renderMembersList(r.members || []);
            }
        });
    }

    function closeMembersDialog() {
        el.membersDialog.hidden = true;
    }

    function renderMembersList(members) {
        var items = document.createDocumentFragment();
        members.forEach(function (m) {
            var li = document.createElement('li');
            li.className = 'chat-members-row';
            li.setAttribute('data-user', String(m.user_id));
            var name = document.createElement('span');
            name.textContent = m.name;
            li.appendChild(name);
            var isMe = parseInt(m.user_id, 10) === parseInt(boot.me, 10);
            if (!isMe) {
                name.setAttribute('data-presence-user', String(m.user_id));
                setDot(name);
            }
            if (!isMe && m.removable !== false) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'chat-link-btn';
                btn.textContent = 'Remove';
                li.appendChild(btn);
            }
            items.appendChild(li);
        });
        el.membersList.replaceChildren(items);
        el.membersEmpty.hidden = members.length > 0;
    }

    el.membersList.addEventListener('click', function (e) {
        var btn = e.target.closest('button');
        if (!btn) {
            return;
        }
        var row = btn.closest('.chat-members-row');
        var uid = parseInt(row.getAttribute('data-user'), 10);
        var name = row.querySelector('span').textContent;
        var cid = parseInt(el.membersDialog.getAttribute('data-conversation'), 10);

        confirmOnMessage(row, 'Remove ' + name + '?', 'Remove', function () {
            call('ajax_member_remove', {conversation_id: cid, user_id: uid})
                .done(function () {
                    row.remove();
                    el.membersEmpty.hidden = el.membersList.children.length > 0;
                    setStatus(name + ' was removed.');
                    setTimeout(function () { setStatus(''); }, 4000);
                })
                .fail(function (xhr) {
                    if (xhr.status === 401) {
                        signedOut();
                        return;
                    }
                    setStatus(refusal(xhr, "That person couldn't be removed"));
                    setTimeout(function () { setStatus(''); }, 4000);
                });
        });
    });

    el.membersClose.addEventListener('click', closeMembersDialog);

    el.membersDialog.addEventListener('click', function (e) {
        if (e.target === el.membersDialog) {
            closeMembersDialog();
        }
    });

    el.membersDialog.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeMembersDialog();
        }
    });

    /* ------------------------------------------- + : a DM or a group */

    var picked = [];
    var searchTimer = null;
    var searchSeq = 0;

    function openDialog() {
        picked = [];
        renderChips();
        el.q.value = '';
        el.matches.replaceChildren();
        el.dialogNote.textContent = '';
        el.dialog.hidden = false;
        el.q.focus();
    }

    function closeDialog() {
        el.dialog.hidden = true;
        root.querySelector('.chat-new-direct').focus();
    }

    root.querySelector('.chat-new-direct').addEventListener('click', openDialog);
    root.querySelector('.chat-start-cancel').addEventListener('click', closeDialog);

    el.dialog.addEventListener('click', function (e) {
        if (e.target === el.dialog) {
            closeDialog();
        }
    });

    el.dialog.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeDialog();
        }
    });

    el.q.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(search, 250);
    });

    el.q.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            var first = el.matches.querySelector('[data-person]');
            if (first) {
                first.click();
            } else if (picked.length && el.q.value.trim() === '') {
                start();
            }
        } else if (e.key === 'Backspace' && el.q.value === '' && picked.length) {
            picked.pop();
            renderChips();
        }
    });

    function search() {
        var q = el.q.value.trim();
        var ticket = ++searchSeq;
        if (q === '') {
            el.matches.replaceChildren();
            el.q.setAttribute('aria-expanded', 'false');
            return;
        }
        call('ajax_people', {q: q}).done(function (r) {
            if (ticket !== searchSeq) {
                return;
            }
            var items = document.createDocumentFragment();
            var shown = 0;
            (r.people || []).forEach(function (p) {
                if (isPicked(p.id)) {
                    return;
                }
                var li = document.createElement('li');
                li.setAttribute('role', 'option');
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'chat-start-match';
                b.setAttribute('data-person', String(p.id));
                b.textContent = p.name;
                b.setAttribute('data-presence-user', String(p.id));
                li.appendChild(b);
                setDot(b);
                items.appendChild(li);
                shown++;
            });
            if (!shown) {
                var none = document.createElement('li');
                none.className = 'chat-start-none';
                none.textContent = 'Nobody you can message by that name.';
                items.appendChild(none);
            }
            el.matches.replaceChildren(items);
            el.q.setAttribute('aria-expanded', 'true');
        });
    }

    function isPicked(uid) {
        return picked.some(function (p) {
            return p.uid === uid;
        });
    }

    el.matches.addEventListener('click', function (e) {
        var b = e.target.closest('[data-person]');
        if (!b) {
            return;
        }
        picked.push({uid: parseInt(b.getAttribute('data-person'), 10), name: b.textContent});
        renderChips();
        el.q.value = '';
        el.matches.replaceChildren();
        el.q.setAttribute('aria-expanded', 'false');
        el.q.focus();
    });

    function renderChips() {
        var chips = document.createDocumentFragment();
        picked.forEach(function (p, i) {
            var chip = document.createElement('span');
            chip.className = 'chat-chip';
            chip.appendChild(document.createTextNode(p.name));
            var x = document.createElement('button');
            x.type = 'button';
            x.className = 'chat-chip-remove';
            x.setAttribute('aria-label', 'Remove ' + p.name);
            x.setAttribute('data-chip', String(i));
            x.textContent = '×';
            chip.appendChild(x);
            chips.appendChild(chip);
        });
        el.chips.replaceChildren(chips);
        el.go.disabled = picked.length === 0;
    }

    el.chips.addEventListener('click', function (e) {
        var x = e.target.closest('[data-chip]');
        if (x) {
            picked.splice(parseInt(x.getAttribute('data-chip'), 10), 1);
            renderChips();
            el.q.focus();
        }
    });

    el.go.addEventListener('click', start);

    function start() {
        if (!picked.length) {
            return;
        }
        el.go.disabled = true;
        startConversation(picked.map(function (p) { return p.uid; }))
            .done(function () {
                el.dialog.hidden = true;
            })
            .fail(function (xhr) {
                el.go.disabled = false;
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                el.dialogNote.textContent = refusal(xhr, "That conversation couldn't be started — try again");
            });
    }

    /**
     * The one way a DM or group is started (or an existing DM opened): the
     * + dialog and an Online now name both come here.
     */
    function startConversation(uids) {
        return call('ajax_start', {user_ids: uids})
            .done(function (r) {
                renderList(r.list || []);
                openConversation(r.conversation_id, false);
            });
    }

    /* ------------------------------------------------- who's online -- */

    var ONLINE_SHOWN = 8;

    /**
     * Takes the server's `online` (people, by name) and redraws everything
     * that shows it: the Online now section, diffed rather than rebuilt so
     * a name being pressed is never pulled out from under the pointer, and
     * every green dot already on the page.
     */
    function applyOnline(people) {
        if (!state.presenceOn) {
            people = [];
        }
        people = Array.isArray(people) ? people : [];
        var online = {};
        people.forEach(function (p) {
            online[p.id] = true;
        });
        state.online = online;
        // Online now lists only people a DM can be started with: a group-only
        // partner the DM rule refuses (can_dm false) gets a dot, not a name
        renderOnlineNow(people.filter(function (p) {
            return p.can_dm;
        }).slice(0, ONLINE_SHOWN));
        Array.prototype.forEach.call(root.querySelectorAll('[data-presence-user]'), setDot);
    }

    function renderOnlineNow(people) {
        var have = {};
        Array.prototype.forEach.call(el.onlineList.children, function (li) {
            have[li.getAttribute('data-online-user')] = li;
        });
        var keep = {};
        people.forEach(function (p, i) {
            var key = String(p.id);
            keep[key] = true;
            var li = have[key];
            if (!li) {
                li = document.createElement('li');
                li.setAttribute('data-online-user', key);
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'chat-list-link chat-online-person';
                b.setAttribute('data-online-user', key);
                var dot = document.createElement('span');
                dot.className = 'chat-online';
                var sr = document.createElement('span');
                sr.className = 'chat-sr';
                sr.textContent = 'online';
                dot.appendChild(sr);
                b.appendChild(dot);
                var name = document.createElement('span');
                name.className = 'chat-list-name';
                b.appendChild(name);
                li.appendChild(b);
            }
            var label = li.querySelector('.chat-list-name');
            if (label.textContent !== p.name) {
                label.textContent = p.name;
            }
            li.querySelector('button').setAttribute('title', 'Message ' + p.name);
            if (el.onlineList.children[i] !== li) {
                el.onlineList.insertBefore(li, el.onlineList.children[i] || null);
            }
        });
        Object.keys(have).forEach(function (key) {
            if (!keep[key]) {
                have[key].remove();
            }
        });
        el.onlineNow.hidden = people.length === 0;
    }

    /**
     * The green dot right after anchor (a name), there while the person it
     * names (data-presence-user) is online: added or removed, never redrawn.
     */
    function setDot(anchor) {
        var uid = parseInt(anchor.getAttribute('data-presence-user'), 10);
        var next = anchor.nextElementSibling;
        var has = !!(next && next.classList.contains('chat-online'));
        var on = !!state.online[uid];
        if (on && !has) {
            var dot = document.createElement('span');
            dot.className = 'chat-online';
            var sr = document.createElement('span');
            sr.className = 'chat-sr';
            sr.textContent = 'online';
            dot.appendChild(sr);
            anchor.after(dot);
        } else if (!on && has) {
            next.remove();
        }
    }

    el.onlineList.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-online-user]');
        if (!b) {
            return;
        }
        var uid = parseInt(b.getAttribute('data-online-user'), 10);
        b.disabled = true;
        startConversation([uid])
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "That conversation couldn't be started — try again"));
                setTimeout(function () { setStatus(''); }, 4000);
            })
            .always(function () {
                b.disabled = false;
            });
    });

    function setPresenceLabel() {
        if (el.presenceItem) {
            el.presenceItem.textContent = state.onlineMeHidden ? 'Appear online' : 'Appear offline';
        }
    }

    /** "Appear offline" / "Appear online": for me only, everywhere on the site. */
    function togglePresenceHidden() {
        var hide = !state.onlineMeHidden;
        call('ajax_presence_hidden', {hidden: hide ? '1' : '0'})
            .done(function (r) {
                state.onlineMeHidden = !!r.hidden;
                setPresenceLabel();
                setStatus(state.onlineMeHidden ? 'You appear offline.' : 'You appear online.');
                setTimeout(function () { setStatus(''); }, 4000);
            })
            .fail(function (xhr) {
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "Your status couldn't be changed — try again"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    }

    setPresenceLabel();

    /* -------------------------------------------- blocked people ---- */

    el.listMenuBtn.addEventListener('click', function () {
        var opening = el.listMenuItems.hidden;
        el.listMenuItems.hidden = !opening;
        el.listMenuBtn.setAttribute('aria-expanded', opening ? 'true' : 'false');
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.chat-list-menu')) {
            el.listMenuItems.hidden = true;
            el.listMenuBtn.setAttribute('aria-expanded', 'false');
        }
    });

    el.listMenuItems.addEventListener('click', function (e) {
        var item = e.target.closest('[data-list-menu]');
        if (!item) {
            return;
        }
        el.listMenuItems.hidden = true;
        el.listMenuBtn.setAttribute('aria-expanded', 'false');
        if (item.getAttribute('data-list-menu') === 'blocked') {
            openBlockedDialog();
        } else if (item.getAttribute('data-list-menu') === 'presence') {
            togglePresenceHidden();
        }
    });

    function openBlockedDialog() {
        el.blockedDialog.hidden = false;
        call('ajax_blocked', {}).done(function (r) {
            renderBlockedList(r.blocked || []);
        });
    }

    function closeBlockedDialog() {
        el.blockedDialog.hidden = true;
    }

    function renderBlockedList(people) {
        var items = document.createDocumentFragment();
        people.forEach(function (p) {
            var li = document.createElement('li');
            li.className = 'chat-blocked-row';
            li.setAttribute('data-user', String(p.user_id));
            var name = document.createElement('span');
            name.textContent = p.name;
            li.appendChild(name);
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'chat-link-btn';
            btn.textContent = 'Unblock';
            li.appendChild(btn);
            items.appendChild(li);
        });
        el.blockedList.replaceChildren(items);
        el.blockedEmpty.hidden = people.length > 0;
    }

    el.blockedList.addEventListener('click', function (e) {
        var btn = e.target.closest('button');
        if (!btn) {
            return;
        }
        var row = btn.closest('.chat-blocked-row');
        var uid = parseInt(row.getAttribute('data-user'), 10);
        var name = row.querySelector('span').textContent;
        btn.disabled = true;

        call('ajax_unblock', {user_id: uid})
            .done(function () {
                row.remove();
                el.blockedEmpty.hidden = el.blockedList.children.length > 0;
                // the same person's per-message menu, if one is open, flips
                // its own item back to "Block" (messageMenu() re-reads this
                // next time it is opened; nothing stale is left checked)
                Array.prototype.forEach.call(root.querySelectorAll('[data-msg-action="unblock"]'), function (b) {
                    var li = b.closest('.chat-msg');
                    if (li && parseInt(li.getAttribute('data-user'), 10) === uid) {
                        b.setAttribute('data-msg-action', 'block');
                        b.textContent = 'Block ' + name;
                    }
                });
            })
            .fail(function (xhr) {
                btn.disabled = false;
                if (xhr.status === 401) {
                    signedOut();
                    return;
                }
                setStatus(refusal(xhr, "That person couldn't be unblocked"));
                setTimeout(function () { setStatus(''); }, 4000);
            });
    });

    el.blockedClose.addEventListener('click', closeBlockedDialog);

    el.blockedDialog.addEventListener('click', function (e) {
        if (e.target === el.blockedDialog) {
            closeBlockedDialog();
        }
    });

    el.blockedDialog.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeBlockedDialog();
        }
    });

    /* ----------------------------------------------------------- start */

    call('ajax_bootstrap', {})
        .done(function (r) {
            applyOnline(r.online);
            renderList(r.list || []);
            if (boot.open_id > 0) {
                openConversation(boot.open_id, true, boot.open_message_id || 0);
            }
        })
        .fail(function (xhr) {
            if (xhr.status === 401) {
                signedOut();
                return;
            }
            state.failures++;
            setStatus('Reconnecting…');
        })
        .always(function () {
            schedule(delay());
        });
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { chatStart(window.jQuery); });
} else {
    chatStart(window.jQuery);
}
