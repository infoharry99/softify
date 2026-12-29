(function ($) {
    'use strict';

    const CFG = window.CHAT_CONFIG;
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': CFG.csrfToken } });

    const STATE = {
        conversations: [],
        activeConvId: null,
        activeConv: null,
        messages: [],
        oldestMessageId: null,
        latestMessageId: null,
        hasMore: false,
        showArchived: false,
        sidebarFilter: 'all',
        replyToId: null,
        editingMessageId: null,
        pendingFiles: [],
        ctxMessage: null,
        forwardMessageId: null,
        echo: null,
        subscribedChannel: null,
        typingTimer: null,
        mediaRecorder: null,
        audioChunks: [],
        recordingStart: null,
        recordingTimer: null,
    };

    const EMOJIS = ['😀','😂','😍','🥰','😎','🤔','😅','😭','😡','👍','👎','👏','🙏','🔥','🎉','❤️','💯','✅','🚀','💼','📎','📷','🎤','👀'];

    // ================= INITIALIZATION =================
    $(document).ready(function () {
        initEmojiPicker();
        initEcho();
        loadConversations(true);

        if ('Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission();
        }

        // Periodic heartbeat + polling fallback every 3s
        setInterval(runHeartbeatAndSync, 3000);

        // Search sidebar
        let searchTimer;
        $('#sidebarSearchInput').on('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => loadConversations(false), 250);
        });

        // In-chat search
        let inChatTimer;
        $('#inChatSearchInput').on('input', function () {
            clearTimeout(inChatTimer);
            inChatTimer = setTimeout(() => {
                if (STATE.activeConvId) {
                    loadMessages(STATE.activeConvId, { search: $(this).val().trim() });
                }
            }, 300);
        });

        // Composer typing & enter key
        $('#messageInput').on('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
                return;
            }
            notifyTyping(true);
        }).on('input', function () {
            this.style.height = 'auto';
            this.style.height = Math.min(this.scrollHeight, 110) + 'px';
        });

        // File input change
        $('#hiddenFileInput').on('change', function () {
            const files = Array.from(this.files || []);
            addPendingFiles(files);
            this.value = '';
        });

        // Hide context menu & emoji popover on outside click
        $(document).on('click', function (e) {
            if (!$(e.target).closest('#msgContextMenu, .wa-msg-actions-trigger').length) {
                $('#msgContextMenu').hide();
            }
            if (!$(e.target).closest('#emojiPickerPopover, [onclick="toggleEmojiPicker()"]').length) {
                $('#emojiPickerPopover').hide();
            }
        });

        // Create Group submit
        $('#createGroupForm').on('submit', function (e) {
            e.preventDefault();
            const formData = new FormData(this);
            const checked = $('.cg-member-cb:checked');
            if (checked.length === 0) {
                alert('Please select at least 1 group member.');
                return;
            }
            checked.each(function () {
                formData.append('member_ids[]', $(this).val());
            });

            $.ajax({
                url: CFG.urls.createGroup,
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                success: function (res) {
                    bootstrap.Modal.getInstance(document.getElementById('createGroupModal')).hide();
                    $('#createGroupForm')[0].reset();
                    loadConversations(false, () => openConversation(res.conversation.id));
                },
                error: function (xhr) {
                    alert(xhr.responseJSON?.message || 'Failed to create group.');
                }
            });
        });

        // Report submit
        $('#reportForm').on('submit', function (e) {
            e.preventDefault();
            const payload = {
                reason: $('#reportReason').val(),
                details: $('#reportDetails').val(),
                message_id: $('#reportMessageId').val() || null,
                conversation_id: STATE.activeConvId,
                reported_user_id: STATE.activeConv?.other_user_id || null,
            };
            $.post(CFG.urls.report, payload, function (res) {
                bootstrap.Modal.getInstance(document.getElementById('reportModal')).hide();
                $('#reportDetails').val('');
                alert(res.message || 'Report submitted.');
            });
        });
    });

    // ================= LARAVEL ECHO / REVERB =================
    function initEcho() {
        if (typeof Echo === 'undefined' || !CFG.reverb.key) {
            return;
        }
        try {
            const isTls = CFG.reverb.scheme === 'https';
            STATE.echo = new Echo({
                broadcaster: CFG.broadcastDriver === 'reverb' ? 'reverb' : 'pusher',
                key: CFG.reverb.key,
                wsHost: CFG.reverb.host,
                wsPort: CFG.reverb.port,
                wssPort: CFG.reverb.port,
                forceTLS: isTls,
                enabledTransports: ['ws', 'wss'],
                cluster: CFG.reverb.cluster,
                authEndpoint: '/broadcasting/auth',
                auth: { headers: { 'X-CSRF-TOKEN': CFG.csrfToken } },
            });

            STATE.echo.private('chat.user.' + CFG.userId)
                .listen('.chat.message.sent', function (e) {
                    loadConversations(false);
                    if (e.message && e.message.sender_id !== CFG.userId) {
                        showBrowserNotification(e.message.sender.name, e.message.message || 'Sent an attachment', e.conversation_id);
                    }
                })
                .listen('.chat.conversation.updated', function () {
                    loadConversations(false);
                });
        } catch (err) {
            console.warn('Echo initialization skipped, using AJAX polling fallback.', err);
        }
    }

    function subscribeConversationChannel(convId) {
        if (!STATE.echo) return;
        if (STATE.subscribedChannel) {
            STATE.echo.leave('chat.conversation.' + STATE.subscribedChannel);
        }
        STATE.subscribedChannel = convId;
        STATE.echo.private('chat.conversation.' + convId)
            .listen('.chat.message.sent', function (e) {
                if (e.conversation_id === STATE.activeConvId && e.message) {
                    appendOrUpdateMessage(e.message);
                    if (e.message.sender_id !== CFG.userId) {
                        markConversationRead(convId);
                    }
                }
            })
            .listen('.chat.message.updated', function (e) {
                if (e.conversation_id === STATE.activeConvId && e.message) {
                    appendOrUpdateMessage(e.message);
                }
            })
            .listen('.chat.message.reaction', function (e) {
                if (e.conversation_id === STATE.activeConvId) {
                    updateMessageReactionsDom(e.message_id, e.reactions);
                }
            })
            .listen('.chat.message.receipt', function (e) {
                if (e.conversation_id === STATE.activeConvId && e.reader_id !== CFG.userId) {
                    (e.message_ids || []).forEach(id => {
                        $('#msg-receipt-' + id).html('<i class="fa-solid fa-check-double wa-receipt-read"></i>');
                    });
                }
            })
            .listen('.chat.user.typing', function (e) {
                if (e.conversation_id === STATE.activeConvId && e.user_id !== CFG.userId) {
                    renderTypingIndicator(e.is_typing ? [{ id: e.user_id, name: e.user_name }] : []);
                }
            });
    }

    // ================= HEARTBEAT & POLLING SYNC =================
    function runHeartbeatAndSync() {
        $.get(CFG.urls.heartbeat, { conversation_id: STATE.activeConvId }, function (res) {
            if (STATE.activeConvId) {
                renderTypingIndicator(res.typing_users || []);
                // Fetch only new messages after latestMessageId if not searching
                if (!$('#inChatSearchBar').is(':visible') && STATE.latestMessageId) {
                    $.get('/chat/conversations/' + STATE.activeConvId + '/messages', { after_id: STATE.latestMessageId }, function (mRes) {
                        if (mRes.messages && mRes.messages.length > 0) {
                            mRes.messages.forEach(msg => {
                                const isNew = !STATE.messages.some(m => m.id === msg.id);
                                appendOrUpdateMessage(msg);
                                if (isNew && msg.sender_id !== CFG.userId) {
                                    showBrowserNotification(msg.sender.name, msg.message || 'Sent an attachment', STATE.activeConvId);
                                }
                            });
                            loadConversations(false);
                        }
                    });
                }
            }
            loadConversations(false);
        });
    }

    // ================= CONVERSATIONS SIDEBAR =================
    window.loadConversations = function (autoSelectInitial, cb) {
        $.get(CFG.urls.conversations, {
            archived: STATE.showArchived ? 1 : 0,
            search: $('#sidebarSearchInput').val().trim()
        }, function (res) {
            STATE.conversations = res.conversations || [];
            renderConversationList();

            if (autoSelectInitial && CFG.initialConversationId) {
                openConversation(CFG.initialConversationId);
            }
            if (typeof cb === 'function') cb();
        });
    };

    window.setSidebarFilter = function (filter, btn) {
        STATE.sidebarFilter = filter;
        $('.wa-filter-pill').removeClass('active');
        $(btn).addClass('active');
        renderConversationList();
    };

    window.toggleArchivedView = function () {
        STATE.showArchived = !STATE.showArchived;
        $('#btnToggleArchived').toggleClass('text-success', STATE.showArchived);
        loadConversations(false);
    };

    function renderConversationList() {
        const $list = $('#conversationList');
        let items = STATE.conversations;

        if (STATE.sidebarFilter === 'unread') {
            items = items.filter(c => c.unread_count > 0);
        } else if (STATE.sidebarFilter === 'groups') {
            items = items.filter(c => c.type === 'group');
        }

        if (items.length === 0) {
            $list.html(`<div class="text-center text-muted py-5 px-3" style="font-size:0.85rem;">
                ${STATE.showArchived ? 'No archived chats.' : 'No conversations found. Click "New Chat" to start messaging.'}
            </div>`);
            return;
        }

        let html = '';
        items.forEach(c => {
            const activeCls = c.id === STATE.activeConvId ? 'active' : '';
            const avatarInner = c.avatar_url
                ? `<img src="${c.avatar_url}" alt="">`
                : (c.type === 'group' ? '<i class="fa-solid fa-users"></i>' : escapeHtml(c.initials));
            const onlineDot = (c.type === 'private' && c.is_online) ? '<span class="wa-online-dot"></span>' : '';
            const pinIcon = c.is_pinned ? '<i class="fa-solid fa-thumbtack text-muted me-1" style="font-size:0.7rem;"></i>' : '';
            const muteIcon = c.is_muted ? '<i class="fa-solid fa-bell-slash text-muted ms-1" style="font-size:0.72rem;"></i>' : '';
            const unreadBadge = c.unread_count > 0 ? `<span class="wa-unread-badge">${c.unread_count}</span>` : '';

            html += `
                <div class="wa-conv-item ${activeCls}" onclick="openConversation(${c.id})">
                    <div class="wa-avatar">${avatarInner}${onlineDot}</div>
                    <div class="wa-conv-meta">
                        <div class="wa-conv-top">
                            <div class="wa-conv-name">${escapeHtml(c.name)}</div>
                            <div class="wa-conv-time">${escapeHtml(c.last_message_time || '')}</div>
                        </div>
                        <div class="wa-conv-bottom">
                            <div class="wa-conv-preview">${pinIcon}${escapeHtml(c.last_message_preview)}</div>
                            <div class="d-flex align-items-center">${muteIcon}${unreadBadge}</div>
                        </div>
                    </div>
                </div>
            `;
        });
        $list.html(html);
    }

    // ================= OPEN CONVERSATION & MESSAGES =================
    window.openConversation = function (convId) {
        STATE.activeConvId = convId;
        STATE.messages = [];
        STATE.oldestMessageId = null;
        STATE.latestMessageId = null;
        cancelComposerMode();
        clearPendingFiles();

        $('#chatEmptyState').hide();
        $('#activeChatContainer').css('display', 'flex');
        $('#waWrapper').addClass('chat-open');
        $('#infoDrawer').removeClass('open');

        renderConversationList();
        subscribeConversationChannel(convId);
        loadMessages(convId, { scrollToBottom: true });
    };

    window.closeMobileChat = function () {
        $('#waWrapper').removeClass('chat-open');
    };

    function loadMessages(convId, opts = {}) {
        const params = {};
        if (opts.beforeId) params.before_id = opts.beforeId;
        if (opts.search) params.search = opts.search;

        $.get('/chat/conversations/' + convId + '/messages', params, function (res) {
            STATE.activeConv = res.conversation;
            STATE.hasMore = res.has_more;
            updateChatHeader(res.conversation);

            const incoming = res.messages || [];
            if (opts.beforeId) {
                STATE.messages = incoming.concat(STATE.messages);
            } else {
                STATE.messages = incoming;
            }

            if (STATE.messages.length > 0) {
                STATE.oldestMessageId = STATE.messages[0].id;
                STATE.latestMessageId = STATE.messages[STATE.messages.length - 1].id;
            }

            $('#loadMoreMessagesWrap').toggle(STATE.hasMore);
            renderAllMessages();

            if (opts.scrollToBottom) {
                scrollToBottom();
            }
            loadConversations(false);
        });
    }

    window.loadOlderMessages = function () {
        if (!STATE.activeConvId || !STATE.oldestMessageId) return;
        loadMessages(STATE.activeConvId, { beforeId: STATE.oldestMessageId });
    };

    function updateChatHeader(conv) {
        const avatarInner = conv.avatar_url
            ? `<img src="${conv.avatar_url}" alt="">`
            : (conv.type === 'group' ? '<i class="fa-solid fa-users"></i>' : escapeHtml(conv.initials));
        $('#headerAvatar').html(avatarInner + (conv.type === 'private' && conv.is_online ? '<span class="wa-online-dot"></span>' : ''));
        $('#headerName').text(conv.name);

        if (conv.type === 'group') {
            $('#headerStatus').removeClass('typing').text(`${conv.participant_count} participants`);
            $('#menuBlockItem').hide();
        } else {
            $('#headerStatus').removeClass('typing').text(conv.last_seen_text || 'Offline');
            $('#menuBlockItem').show();
            $('#menuBlockText').text(conv.blocked_by_me ? 'Unblock User' : 'Block User');
        }

        $('#menuPinText').text(conv.is_pinned ? 'Unpin Chat' : 'Pin Chat');
        $('#menuMuteText').text(conv.is_muted ? 'Unmute Notifications' : 'Mute Notifications');
        $('#menuArchiveText').text(conv.is_archived ? 'Unarchive Chat' : 'Archive Chat');

        // Composer permissions check
        const adminOnlyBlocked = conv.type === 'group' && conv.group_settings?.only_admins_can_send && conv.my_role !== 'admin';
        if (CFG.isRestricted) {
            $('#messageComposerBox').hide();
            $('#composerBlockedNotice').text('Your chat access is restricted by an administrator.').show();
        } else if (conv.is_blocked) {
            $('#messageComposerBox').hide();
            $('#composerBlockedNotice').text(conv.blocked_by_me ? 'You blocked this user. Unblock to send messages.' : 'You cannot message this user.').show();
        } else if (adminOnlyBlocked) {
            $('#messageComposerBox').hide();
            $('#composerBlockedNotice').text('Only group admins can send messages in this group.').show();
        } else {
            $('#composerBlockedNotice').hide();
            $('#messageComposerBox').css('display', 'flex');
        }
    }

    function renderTypingIndicator(typingUsers) {
        if (!STATE.activeConv) return;
        if (typingUsers && typingUsers.length > 0) {
            const names = typingUsers.map(u => u.name).join(', ');
            $('#headerStatus').addClass('typing').text(
                STATE.activeConv.type === 'group' ? `${names} typing...` : 'typing...'
            );
        } else {
            $('#headerStatus').removeClass('typing').text(
                STATE.activeConv.type === 'group'
                    ? `${STATE.activeConv.participant_count} participants`
                    : (STATE.activeConv.last_seen_text || 'Offline')
            );
        }
    }

    function renderAllMessages() {
        const $list = $('#messagesList');
        $list.empty();
        let lastDateKey = null;

        STATE.messages.forEach(msg => {
            if (msg.date_key !== lastDateKey) {
                $list.append(`<div class="wa-date-separator">${escapeHtml(msg.date_label)}</div>`);
                lastDateKey = msg.date_key;
            }
            $list.append(buildMessageHtml(msg));
        });
    }

    function appendOrUpdateMessage(msg) {
        const idx = STATE.messages.findIndex(m => m.id === msg.id);
        if (idx !== -1) {
            STATE.messages[idx] = msg;
            $('#msg-row-' + msg.id).replaceWith(buildMessageHtml(msg));
        } else {
            const prevDateKey = STATE.messages.length ? STATE.messages[STATE.messages.length - 1].date_key : null;
            STATE.messages.push(msg);
            STATE.latestMessageId = msg.id;
            if (msg.date_key !== prevDateKey) {
                $('#messagesList').append(`<div class="wa-date-separator">${escapeHtml(msg.date_label)}</div>`);
            }
            $('#messagesList').append(buildMessageHtml(msg));
            scrollToBottom();
        }
    }

    function buildMessageHtml(msg) {
        if (msg.message_type === 'system') {
            return `<div class="wa-system-msg" id="msg-row-${msg.id}">${escapeHtml(msg.message)}</div>`;
        }

        const isMine = msg.sender_id === CFG.userId;
        const sideCls = isMine ? 'sent' : 'received';

        let senderHeader = '';
        if (!isMine && STATE.activeConv?.type === 'group') {
            senderHeader = `<div class="wa-sender-label">${escapeHtml(msg.sender.name)}</div>`;
        }

        let forwardedHtml = msg.is_forwarded
            ? `<div class="wa-forwarded-tag"><i class="fa-solid fa-share"></i> Forwarded</div>`
            : '';

        let replyHtml = '';
        if (msg.reply_to) {
            replyHtml = `
                <div class="wa-reply-box" onclick="scrollToMessage(${msg.reply_to.id})">
                    <div class="fw-bold" style="color:#00a884;">${escapeHtml(msg.reply_to.sender_name)}</div>
                    <div class="text-truncate text-muted">${escapeHtml(msg.reply_to.snippet)}</div>
                </div>
            `;
        }

        let bodyHtml = '';
        if (msg.deleted_for_everyone) {
            bodyHtml = `<div class="fst-italic text-muted"><i class="fa-solid fa-ban me-1"></i>This message was deleted</div>`;
        } else {
            if (msg.attachments && msg.attachments.length > 0) {
                msg.attachments.forEach(att => {
                    if (att.attachment_type === 'image') {
                        const thumb = att.thumbnail_url || att.preview_url;
                        bodyHtml += `<img src="${thumb}" class="wa-att-image" onclick="openImageLightbox('${att.preview_url}', '${att.download_url}', '${escapeAttr(att.original_name)}')" alt="">`;
                    } else if (att.attachment_type === 'video') {
                        bodyHtml += `<video controls class="rounded mb-1" style="max-width:280px; max-height:220px;"><source src="${att.preview_url}" type="${att.mime_type}"></video>`;
                    } else if (att.attachment_type === 'audio' || att.attachment_type === 'voice') {
                        bodyHtml += `<audio controls class="mb-1" style="max-width:260px; height:36px;"><source src="${att.preview_url}" type="${att.mime_type}"></audio>`;
                    } else {
                        bodyHtml += `
                            <a href="${att.download_url}" class="wa-att-doc" target="_blank">
                                <i class="fa-solid fa-file-lines fs-4 text-primary"></i>
                                <div class="min-w-0 flex-grow-1">
                                    <div class="fw-semibold text-truncate" style="font-size:0.83rem;">${escapeHtml(att.original_name)}</div>
                                    <div class="text-muted" style="font-size:0.72rem;">${escapeHtml(att.human_size)}</div>
                                </div>
                                <i class="fa-solid fa-download text-muted"></i>
                            </a>
                        `;
                    }
                });
            }
            if (msg.message) {
                bodyHtml += `<div>${linkifyText(escapeHtml(msg.message)).replace(/\n/g, '<br>')}</div>`;
            }
        }

        let receiptHtml = '';
        if (isMine && !msg.deleted_for_everyone) {
            if (msg.receipt_status === 'read') {
                receiptHtml = `<span id="msg-receipt-${msg.id}"><i class="fa-solid fa-check-double wa-receipt-read"></i></span>`;
            } else if (msg.receipt_status === 'delivered') {
                receiptHtml = `<span id="msg-receipt-${msg.id}"><i class="fa-solid fa-check-double"></i></span>`;
            } else {
                receiptHtml = `<span id="msg-receipt-${msg.id}"><i class="fa-solid fa-check"></i></span>`;
            }
        }

        const editedTag = msg.is_edited ? '<span class="me-1">Edited</span>' : '';

        let reactionsHtml = `<div class="wa-reactions-bar" id="msg-reactions-${msg.id}">`;
        if (msg.reactions && msg.reactions.length > 0 && !msg.deleted_for_everyone) {
            msg.reactions.forEach(r => {
                reactionsHtml += `<span class="wa-reaction-chip ${r.reacted_by_me ? 'mine' : ''}" onclick="toggleReaction(${msg.id}, '${r.emoji}')" title="${escapeAttr(r.users.join(', '))}">${r.emoji} ${r.count}</span>`;
            });
        }
        reactionsHtml += `</div>`;

        const triggerBtn = !msg.deleted_for_everyone
            ? `<button type="button" class="wa-msg-actions-trigger" onclick="openMsgContextMenu(event, ${msg.id})"><i class="fa-solid fa-chevron-down"></i></button>`
            : '';

        return `
            <div class="wa-msg-row ${sideCls}" id="msg-row-${msg.id}">
                <div class="wa-bubble">
                    ${triggerBtn}
                    ${senderHeader}
                    ${forwardedHtml}
                    ${replyHtml}
                    ${bodyHtml}
                    <div class="wa-msg-footer">
                        ${editedTag}
                        <span>${escapeHtml(msg.time_formatted)}</span>
                        ${receiptHtml}
                    </div>
                </div>
                ${reactionsHtml}
            </div>
        `;
    }

    // ================= SEND / EDIT / ATTACHMENTS / VOICE =================
    window.sendMessage = function () {
        if (!STATE.activeConvId) return;
        const text = $('#messageInput').val().trim();

        // Editing existing message
        if (STATE.editingMessageId) {
            if (!text) return;
            $.ajax({
                url: '/chat/messages/' + STATE.editingMessageId,
                method: 'PUT',
                data: { message: text },
                success: function (res) {
                    appendOrUpdateMessage(res.message);
                    cancelComposerMode();
                    $('#messageInput').val('').css('height', 'auto');
                },
                error: function (xhr) {
                    alert(xhr.responseJSON?.message || 'Failed to edit message.');
                }
            });
            return;
        }

        if (!text && STATE.pendingFiles.length === 0) return;

        const formData = new FormData();
        if (text) formData.append('message', text);
        if (STATE.replyToId) formData.append('reply_to_message_id', STATE.replyToId);
        STATE.pendingFiles.forEach(f => formData.append('files[]', f));

        const hasFiles = STATE.pendingFiles.length > 0;
        if (hasFiles) {
            $('#uploadProgressBar').show().find('.progress-bar').css('width', '0%');
        }

        $.ajax({
            url: '/chat/conversations/' + STATE.activeConvId + '/messages',
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            xhr: function () {
                const xhr = new window.XMLHttpRequest();
                if (hasFiles) {
                    xhr.upload.addEventListener('progress', function (evt) {
                        if (evt.lengthComputable) {
                            const pct = Math.round((evt.loaded / evt.total) * 100);
                            $('#uploadProgressBar .progress-bar').css('width', pct + '%');
                        }
                    }, false);
                }
                return xhr;
            },
            success: function (res) {
                $('#uploadProgressBar').hide();
                $('#messageInput').val('').css('height', 'auto');
                cancelComposerMode();
                clearPendingFiles();
                appendOrUpdateMessage(res.message);
                loadConversations(false);
            },
            error: function (xhr) {
                $('#uploadProgressBar').hide();
                alert(xhr.responseJSON?.message || 'Failed to send message.');
            }
        });
    };

    window.triggerFileInput = function (accept) {
        $('#hiddenFileInput').attr('accept', accept).click();
    };

    function addPendingFiles(files) {
        const maxCount = CFG.limits.max_files_per_message || 5;
        files.forEach(file => {
            if (STATE.pendingFiles.length >= maxCount) {
                alert(`Maximum ${maxCount} files allowed per message.`);
                return;
            }
            STATE.pendingFiles.push(file);
        });
        renderPendingFiles();
    }

    function renderPendingFiles() {
        const $strip = $('#filePreviewStrip');
        if (STATE.pendingFiles.length === 0) {
            $strip.hide().empty();
            return;
        }
        $strip.css('display', 'flex').empty();
        STATE.pendingFiles.forEach((file, index) => {
            const isImg = file.type.startsWith('image/');
            const thumbHtml = isImg
                ? `<img src="${URL.createObjectURL(file)}" alt="">`
                : `<i class="fa-solid fa-file text-primary fs-5"></i>`;
            $strip.append(`
                <div class="wa-file-chip">
                    ${thumbHtml}
                    <span class="text-truncate" style="max-width:120px;">${escapeHtml(file.name)}</span>
                    <button type="button" class="btn btn-sm p-0 text-danger" onclick="removePendingFile(${index})"><i class="fa-solid fa-xmark"></i></button>
                </div>
            `);
        });
    }

    window.removePendingFile = function (idx) {
        STATE.pendingFiles.splice(idx, 1);
        renderPendingFiles();
    };

    function clearPendingFiles() {
        STATE.pendingFiles = [];
        renderPendingFiles();
    }

    // Voice Recording
    window.toggleVoiceRecording = async function () {
        if (!STATE.activeConvId) return;
        const $btn = $('#btnRecordVoice');

        if (STATE.mediaRecorder && STATE.mediaRecorder.state === 'recording') {
            STATE.mediaRecorder.stop();
            $btn.removeClass('text-danger');
            clearInterval(STATE.recordingTimer);
            $('#messageInput').attr('placeholder', 'Type a message...');
            return;
        }

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            alert('Voice recording is not supported in this browser.');
            return;
        }

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            STATE.audioChunks = [];
            STATE.mediaRecorder = new MediaRecorder(stream);
            STATE.recordingStart = Date.now();

            STATE.mediaRecorder.ondataavailable = e => {
                if (e.data.size > 0) STATE.audioChunks.push(e.data);
            };

            STATE.mediaRecorder.onstop = () => {
                stream.getTracks().forEach(t => t.stop());
                const durationSec = Math.max(1, Math.round((Date.now() - STATE.recordingStart) / 1000));
                const blob = new Blob(STATE.audioChunks, { type: 'audio/webm' });
                const file = new File([blob], 'voice_note_' + Date.now() + '.webm', { type: 'audio/webm' });

                const fd = new FormData();
                fd.append('files[]', file);
                fd.append('is_voice', '1');
                fd.append('duration_seconds', durationSec);

                $.ajax({
                    url: '/chat/conversations/' + STATE.activeConvId + '/messages',
                    method: 'POST',
                    data: fd,
                    processData: false,
                    contentType: false,
                    success: function (res) {
                        appendOrUpdateMessage(res.message);
                        loadConversations(false);
                    },
                    error: function (xhr) {
                        alert(xhr.responseJSON?.message || 'Failed to send voice note.');
                    }
                });
            };

            STATE.mediaRecorder.start();
            $btn.addClass('text-danger');
            let secs = 0;
            $('#messageInput').attr('placeholder', 'Recording voice... 0s (click mic to send)');
            STATE.recordingTimer = setInterval(() => {
                secs++;
                $('#messageInput').attr('placeholder', `Recording voice... ${secs}s (click mic to send)`);
            }, 1000);
        } catch (err) {
            alert('Microphone permission denied or unavailable.');
        }
    };

    // ================= CONTEXT MENU & MESSAGE ACTIONS =================
    window.openMsgContextMenu = function (e, msgId) {
        e.stopPropagation();
        const msg = STATE.messages.find(m => m.id === msgId);
        if (!msg) return;
        STATE.ctxMessage = msg;

        const isMine = msg.sender_id === CFG.userId;
        const isGroupAdmin = STATE.activeConv?.type === 'group' && STATE.activeConv?.my_role === 'admin';

        $('#ctxEditBtn').toggle(isMine && msg.message_type === 'text');
        $('#ctxDeleteEveryoneBtn').toggle(isMine || isGroupAdmin);

        const $menu = $('#msgContextMenu');
        const left = Math.min(e.clientX, window.innerWidth - 200);
        const top = Math.min(e.clientY, window.innerHeight - 280);
        $menu.css({ left: left + 'px', top: top + 'px' }).show();
    };

    window.reactFromMenu = function (emoji) {
        $('#msgContextMenu').hide();
        if (STATE.ctxMessage) toggleReaction(STATE.ctxMessage.id, emoji);
    };

    window.toggleReaction = function (msgId, emoji) {
        $.post('/chat/messages/' + msgId + '/react', { emoji: emoji }, function (res) {
            updateMessageReactionsDom(msgId, res.reactions);
        });
    };

    function updateMessageReactionsDom(msgId, reactions) {
        const $bar = $('#msg-reactions-' + msgId);
        if (!$bar.length) return;
        let html = '';
        (reactions || []).forEach(r => {
            html += `<span class="wa-reaction-chip ${r.reacted_by_me ? 'mine' : ''}" onclick="toggleReaction(${msgId}, '${r.emoji}')" title="${escapeAttr(r.users.join(', '))}">${r.emoji} ${r.count}</span>`;
        });
        $bar.html(html);
    }

    window.ctxReply = function () {
        $('#msgContextMenu').hide();
        if (!STATE.ctxMessage) return;
        STATE.editingMessageId = null;
        STATE.replyToId = STATE.ctxMessage.id;
        $('#composerBannerTitle').text('Replying to ' + STATE.ctxMessage.sender.name);
        $('#composerBannerText').text(STATE.ctxMessage.message || 'Attachment');
        $('#composerBanner').css('display', 'flex');
        $('#messageInput').focus();
    };

    window.ctxEdit = function () {
        $('#msgContextMenu').hide();
        if (!STATE.ctxMessage) return;
        STATE.replyToId = null;
        STATE.editingMessageId = STATE.ctxMessage.id;
        $('#composerBannerTitle').text('Editing message');
        $('#composerBannerText').text(STATE.ctxMessage.message);
        $('#composerBanner').css('display', 'flex');
        $('#messageInput').val(STATE.ctxMessage.message).focus();
    };

    window.cancelComposerMode = function () {
        STATE.replyToId = null;
        STATE.editingMessageId = null;
        $('#composerBanner').hide();
    };

    window.ctxCopy = function () {
        $('#msgContextMenu').hide();
        if (STATE.ctxMessage && STATE.ctxMessage.message) {
            navigator.clipboard.writeText(STATE.ctxMessage.message);
        }
    };

    window.ctxDelete = function (scope) {
        $('#msgContextMenu').hide();
        if (!STATE.ctxMessage) return;
        const msgId = STATE.ctxMessage.id;
        $.ajax({
            url: '/chat/messages/' + msgId,
            method: 'DELETE',
            data: { scope: scope },
            success: function (res) {
                if (scope === 'me') {
                    STATE.messages = STATE.messages.filter(m => m.id !== msgId);
                    $('#msg-row-' + msgId).remove();
                } else if (res.message) {
                    appendOrUpdateMessage(res.message);
                }
                loadConversations(false);
            },
            error: function (xhr) {
                alert(xhr.responseJSON?.message || 'Delete failed.');
            }
        });
    };

    window.ctxForward = function () {
        $('#msgContextMenu').hide();
        if (!STATE.ctxMessage) return;
        STATE.forwardMessageId = STATE.ctxMessage.id;
        let html = '';
        STATE.conversations.forEach(c => {
            html += `
                <label class="d-flex align-items-center gap-2 p-2 border-bottom" style="cursor:pointer;">
                    <input type="checkbox" class="form-check-input fwd-conv-cb" value="${c.id}">
                    <span class="fw-semibold">${escapeHtml(c.name)}</span>
                    <span class="badge bg-light text-dark ms-auto">${c.type}</span>
                </label>
            `;
        });
        $('#forwardTargetList').html(html);
        new bootstrap.Modal(document.getElementById('forwardModal')).show();
    };

    window.submitForwardMessage = function () {
        const convIds = $('.fwd-conv-cb:checked').map((_, el) => $(el).val()).get();
        if (convIds.length === 0) {
            alert('Please select at least one chat.');
            return;
        }
        $.post('/chat/messages/' + STATE.forwardMessageId + '/forward', { conversation_ids: convIds }, function () {
            bootstrap.Modal.getInstance(document.getElementById('forwardModal')).hide();
            loadConversations(false);
        });
    };

    window.ctxReport = function () {
        $('#msgContextMenu').hide();
        if (!STATE.ctxMessage) return;
        $('#reportMessageId').val(STATE.ctxMessage.id);
        new bootstrap.Modal(document.getElementById('reportModal')).show();
    };

    window.openReportModal = function () {
        $('#reportMessageId').val('');
        new bootstrap.Modal(document.getElementById('reportModal')).show();
    };

    // ================= MODALS: NEW CHAT & CREATE GROUP =================
    window.openNewChatModal = function () {
        new bootstrap.Modal(document.getElementById('newChatModal')).show();
        fetchUsersForNewChat('');
    };

    $('#newChatUserSearch').on('input', function () {
        fetchUsersForNewChat($(this).val().trim());
    });

    function fetchUsersForNewChat(q) {
        $.get(CFG.urls.searchUsers, { q: q }, function (res) {
            let html = '';
            (res.users || []).forEach(u => {
                html += `
                    <button type="button" class="list-group-item list-group-item-action d-flex align-items-center gap-3" onclick="startPrivateChat(${u.id})">
                        <div class="wa-avatar">${u.avatar_url ? `<img src="${u.avatar_url}">` : escapeHtml(u.initials)}</div>
                        <div class="flex-grow-1 text-start">
                            <div class="fw-bold">${escapeHtml(u.name)}</div>
                            <div class="small text-muted">${escapeHtml(u.designation || u.department || u.email)}</div>
                        </div>
                        <span class="small ${u.is_online ? 'text-success' : 'text-muted'}">${u.is_online ? 'Online' : 'Offline'}</span>
                    </button>
                `;
            });
            $('#newChatUserList').html(html || '<div class="text-center text-muted py-3">No users found.</div>');
        });
    }

    window.startPrivateChat = function (userId) {
        $.post(CFG.urls.startPrivate, { user_id: userId }, function (res) {
            bootstrap.Modal.getInstance(document.getElementById('newChatModal')).hide();
            loadConversations(false, () => openConversation(res.conversation.id));
        });
    };

    window.openCreateGroupModal = function () {
        new bootstrap.Modal(document.getElementById('createGroupModal')).show();
        $.get(CFG.urls.searchUsers, function (res) {
            let html = '';
            (res.users || []).forEach(u => {
                html += `
                    <label class="d-flex align-items-center gap-2 p-1 cg-user-row" data-name="${escapeAttr(u.name.toLowerCase())}" style="cursor:pointer;">
                        <input type="checkbox" class="form-check-input cg-member-cb" value="${u.id}">
                        <span>${escapeHtml(u.name)}</span>
                        <span class="small text-muted ms-auto">${escapeHtml(u.department || '')}</span>
                    </label>
                `;
            });
            $('#createGroupUserList').html(html);
        });
    };

    $('#groupMemberFilter').on('input', function () {
        const val = $(this).val().toLowerCase();
        $('.cg-user-row').each(function () {
            $(this).toggle($(this).data('name').includes(val));
        });
    });

    // ================= CONVERSATION SETTINGS & DRAWER =================
    window.togglePinActive = function () {
        $.post('/chat/conversations/' + STATE.activeConvId + '/pin', function () { loadConversations(false); });
    };
    window.toggleMuteActive = function () {
        $.post('/chat/conversations/' + STATE.activeConvId + '/mute', function () { loadConversations(false); });
    };
    window.toggleArchiveActive = function () {
        $.post('/chat/conversations/' + STATE.activeConvId + '/archive', function () {
            STATE.activeConvId = null;
            $('#activeChatContainer').hide();
            $('#chatEmptyState').css('display', 'flex');
            loadConversations(false);
        });
    };
    window.clearActiveChat = function () {
        if (!confirm('Clear all messages in this chat for yourself?')) return;
        $.post('/chat/conversations/' + STATE.activeConvId + '/clear', function () {
            STATE.messages = [];
            renderAllMessages();
            loadConversations(false);
        });
    };
    window.deleteActiveChat = function () {
        if (!confirm('Delete this conversation from your list?')) return;
        $.ajax({
            url: '/chat/conversations/' + STATE.activeConvId,
            method: 'DELETE',
            success: function () {
                STATE.activeConvId = null;
                $('#activeChatContainer').hide();
                $('#chatEmptyState').css('display', 'flex');
                loadConversations(false);
            }
        });
    };
    window.toggleBlockActiveUser = function () {
        if (!STATE.activeConv || !STATE.activeConv.other_user_id) return;
        const url = STATE.activeConv.blocked_by_me ? CFG.urls.unblockUser : CFG.urls.blockUser;
        $.post(url, { user_id: STATE.activeConv.other_user_id }, function () {
            openConversation(STATE.activeConvId);
        });
    };

    window.toggleInfoDrawer = function (force) {
        const $drawer = $('#infoDrawer');
        const shouldOpen = typeof force === 'boolean' ? force : !$drawer.hasClass('open');
        if (!shouldOpen || !STATE.activeConvId) {
            $drawer.removeClass('open');
            return;
        }
        $drawer.addClass('open');
        loadDrawerContent();
    };

    function loadDrawerContent() {
        const conv = STATE.activeConv;
        if (!conv) return;
        $('#drawerTitle').text(conv.type === 'group' ? 'Group Info' : 'Contact Info');
        $('#drawerContent').html('<div class="text-center py-4 text-muted"><i class="fa-solid fa-spinner fa-spin"></i> Loading...</div>');

        const galleryReq = $.get('/chat/conversations/' + conv.id + '/gallery');
        const groupReq = conv.type === 'group' ? $.get('/chat/groups/' + conv.id) : $.Deferred().resolve(null);

        $.when(galleryReq, groupReq).done(function (galRes, grpRes) {
            const gallery = galRes[0];
            const groupData = grpRes ? grpRes[0] : null;
            let html = `
                <div class="text-center pb-3 border-bottom mb-3">
                    <div class="wa-avatar mx-auto mb-2" style="width:72px; height:72px; font-size:1.6rem;">
                        ${conv.avatar_url ? `<img src="${conv.avatar_url}">` : (conv.type === 'group' ? '<i class="fa-solid fa-users"></i>' : escapeHtml(conv.initials))}
                    </div>
                    <h6 class="fw-bold mb-1">${escapeHtml(conv.name)}</h6>
                    <div class="small text-muted">${escapeHtml(conv.type === 'group' ? (conv.description || 'Group Chat') : (conv.other_user_designation || conv.last_seen_text || ''))}</div>
                </div>
            `;

            // Group management section
            if (groupData) {
                const isAdmin = conv.my_role === 'admin';
                if (isAdmin) {
                    html += `
                        <div class="mb-3 p-2 bg-light rounded border">
                            <div class="fw-bold small mb-2">Group Admin Controls</div>
                            <div class="input-group input-group-sm mb-2">
                                <input type="text" id="editGroupNameInput" class="form-control" value="${escapeAttr(conv.name)}">
                                <button class="btn btn-success" type="button" onclick="saveGroupName(${conv.id})">Save</button>
                            </div>
                            <div class="form-check form-switch small">
                                <input class="form-check-input" type="checkbox" id="toggleAdminOnlySend" ${conv.group_settings?.only_admins_can_send ? 'checked' : ''} onchange="toggleAdminOnlySend(${conv.id}, this.checked)">
                                <label class="form-check-label" for="toggleAdminOnlySend">Only admins can send messages</label>
                            </div>
                        </div>
                    `;
                }
                html += `<div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold small">Members (${groupData.members.length})</span>
                    ${isAdmin ? `<button class="btn btn-sm btn-outline-success py-0 px-2" onclick="promptAddGroupMember(${conv.id})">+ Add</button>` : ''}
                </div><div class="mb-3" style="max-height:220px; overflow-y:auto;">`;

                groupData.members.forEach(m => {
                    html += `
                        <div class="d-flex align-items-center justify-content-between py-1 border-bottom">
                            <div class="d-flex align-items-center gap-2 min-w-0">
                                <div class="wa-avatar" style="width:30px; height:30px; font-size:0.75rem;">${escapeHtml(m.initials)}</div>
                                <div class="text-truncate small">
                                    <div class="fw-semibold text-truncate">${escapeHtml(m.name)}</div>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-1">
                                ${m.role === 'admin' ? '<span class="badge bg-success-subtle text-success" style="font-size:0.65rem;">Admin</span>' : ''}
                                ${isAdmin && m.id !== CFG.userId ? `
                                    <button class="btn btn-sm p-0 text-primary" title="Toggle Admin" onclick="toggleGroupRole(${conv.id}, ${m.id})"><i class="fa-solid fa-user-shield"></i></button>
                                    <button class="btn btn-sm p-0 text-danger ms-1" title="Remove" onclick="removeGroupMember(${conv.id}, ${m.id})"><i class="fa-solid fa-user-minus"></i></button>
                                ` : ''}
                            </div>
                        </div>
                    `;
                });
                html += `</div><button class="btn btn-outline-danger btn-sm w-100 mb-3" onclick="leaveGroup(${conv.id})"><i class="fa-solid fa-right-from-bracket me-1"></i> Leave Group</button>`;
            }

            // Media, Docs & Links
            html += `<div class="fw-bold small mb-2">Shared Media (${gallery.media.length})</div>`;
            if (gallery.media.length > 0) {
                html += `<div class="wa-media-grid mb-3">`;
                gallery.media.slice(0, 9).forEach(m => {
                    if (m.type === 'image') {
                        html += `<img src="${m.thumbnail_url || m.preview_url}" onclick="openImageLightbox('${m.preview_url}', '${m.download_url}', '${escapeAttr(m.original_name)}')">`;
                    }
                });
                html += `</div>`;
            } else {
                html += `<div class="small text-muted mb-3">No shared media yet.</div>`;
            }

            html += `<div class="fw-bold small mb-2">Documents (${gallery.documents.length})</div>`;
            gallery.documents.slice(0, 6).forEach(d => {
                html += `<a href="${d.download_url}" class="d-block small text-truncate text-decoration-none py-1 border-bottom" target="_blank"><i class="fa-regular fa-file me-1"></i>${escapeHtml(d.original_name)}</a>`;
            });

            html += `<div class="fw-bold small mt-3 mb-2">Shared Links (${gallery.links.length})</div>`;
            gallery.links.slice(0, 6).forEach(l => {
                html += `<a href="${escapeAttr(l.url)}" class="d-block small text-truncate py-1" target="_blank" rel="noopener">${escapeHtml(l.url)}</a>`;
            });

            $('#drawerContent').html(html);
        });
    }

    window.saveGroupName = function (convId) {
        const name = $('#editGroupNameInput').val().trim();
        if (!name) return;
        $.ajax({
            url: '/chat/groups/' + convId,
            method: 'PUT',
            data: { name: name },
            success: function () { openConversation(convId); }
        });
    };

    window.toggleAdminOnlySend = function (convId, val) {
        $.ajax({
            url: '/chat/groups/' + convId,
            method: 'PUT',
            data: { only_admins_can_send: val ? 1 : 0 },
            success: function () { loadConversations(false); }
        });
    };

    window.promptAddGroupMember = function (convId) {
        const query = prompt('Enter name or email of user to search and add:');
        if (!query) return;
        $.get(CFG.urls.searchUsers, { q: query }, function (res) {
            if (!res.users || res.users.length === 0) {
                alert('No matching user found.');
                return;
            }
            const u = res.users[0];
            if (confirm(`Add ${u.name} (${u.email}) to this group?`)) {
                $.post('/chat/groups/' + convId + '/members', { member_ids: [u.id] }, function () {
                    loadDrawerContent();
                });
            }
        });
    };

    window.removeGroupMember = function (convId, userId) {
        if (!confirm('Remove this member from the group?')) return;
        $.ajax({
            url: '/chat/groups/' + convId + '/members/' + userId,
            method: 'DELETE',
            success: function () { loadDrawerContent(); }
        });
    };

    window.toggleGroupRole = function (convId, userId) {
        $.post('/chat/groups/' + convId + '/members/' + userId + '/role', function () { loadDrawerContent(); });
    };

    window.leaveGroup = function (convId) {
        if (!confirm('Are you sure you want to leave this group?')) return;
        $.post('/chat/groups/' + convId + '/leave', function () {
            STATE.activeConvId = null;
            $('#activeChatContainer').hide();
            $('#infoDrawer').removeClass('open');
            $('#chatEmptyState').css('display', 'flex');
            loadConversations(false);
        });
    };

    // ================= HELPERS =================
    function initEmojiPicker() {
        const $pop = $('#emojiPickerPopover');
        EMOJIS.forEach(em => {
            $pop.append(`<button type="button" class="wa-emoji-btn" onclick="insertEmoji('${em}')">${em}</button>`);
        });
    }

    window.toggleEmojiPicker = function () {
        const $pop = $('#emojiPickerPopover');
        $pop.css('display', $pop.is(':visible') ? 'none' : 'grid');
    };

    window.insertEmoji = function (em) {
        const $inp = $('#messageInput');
        $inp.val($inp.val() + em).focus();
        $('#emojiPickerPopover').hide();
    };

    window.toggleInChatSearch = function () {
        const $bar = $('#inChatSearchBar');
        if ($bar.is(':visible')) {
            $bar.hide();
            $('#inChatSearchInput').val('');
            loadMessages(STATE.activeConvId, { scrollToBottom: true });
        } else {
            $bar.css('display', 'flex');
            $('#inChatSearchInput').focus();
        }
    };

    window.openImageLightbox = function (previewUrl, downloadUrl, name) {
        $('#lightboxImage').attr('src', previewUrl);
        $('#lightboxDownloadBtn').attr('href', downloadUrl);
        $('#lightboxFileName').text(name || 'Image');
        new bootstrap.Modal(document.getElementById('imageLightboxModal')).show();
    };

    function notifyTyping(isTyping) {
        if (!STATE.activeConvId) return;
        if (STATE.typingTimer) return;
        $.post('/chat/conversations/' + STATE.activeConvId + '/typing', { is_typing: isTyping ? 1 : 0 });
        STATE.typingTimer = setTimeout(() => { STATE.typingTimer = null; }, 2000);
    }

    function markConversationRead(convId) {
        $.post('/chat/conversations/' + convId + '/read');
    }

    function showBrowserNotification(title, body, convId) {
        if (!('Notification' in window) || Notification.permission !== 'granted' || !document.hidden) return;
        const n = new Notification(title, { body: body });
        n.onclick = function () {
            window.focus();
            openConversation(convId);
            n.close();
        };
    }

    function scrollToBottom() {
        const el = document.getElementById('messagesArea');
        if (el) el.scrollTop = el.scrollHeight;
    }

    window.scrollToMessage = function (id) {
        const el = document.getElementById('msg-row-' + id);
        if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            $(el).find('.wa-bubble').css('outline', '2px solid #00a884');
            setTimeout(() => $(el).find('.wa-bubble').css('outline', 'none'), 1600);
        }
    };

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m]));
    }
    function escapeAttr(str) {
        return escapeHtml(str);
    }
    function linkifyText(escapedText) {
        return escapedText.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
    }
})(jQuery);
