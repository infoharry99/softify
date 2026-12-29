@extends(auth()->user()->hasRole('super-admin') ? 'layouts.admin' : 'layouts.employee')

@section('title', 'Team Chat')
@section('page_title', 'Team Chat')

@section('styles')
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
    /* Override layout padding for full-height WhatsApp-like container */
    .content-body {
        padding: 12px 16px !important;
    }

    .wa-wrapper {
        display: flex;
        height: calc(100vh - 100px);
        min-height: 580px;
        background: #ffffff;
        border-radius: 16px;
        overflow: hidden;
        border: 1px solid #e2e8f0;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
        position: relative;
    }

    /* ================= LEFT SIDEBAR ================= */
    .wa-sidebar {
        width: 340px;
        min-width: 300px;
        border-right: 1px solid #e2e8f0;
        display: flex;
        flex-direction: column;
        background: #ffffff;
        z-index: 5;
    }

    .wa-sidebar-header {
        padding: 12px 16px;
        background: #f0f2f5;
        display: flex;
        align-items: center;
        justify-content: space-between;
        border-bottom: 1px solid #e2e8f0;
    }

    .wa-avatar {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        background: #00a884;
        color: #fff;
        font-weight: 700;
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: hidden;
        flex-shrink: 0;
        position: relative;
        font-size: 0.95rem;
    }

    .wa-avatar img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .wa-online-dot {
        width: 11px;
        height: 11px;
        background: #22c55e;
        border: 2px solid #ffffff;
        border-radius: 50%;
        position: absolute;
        bottom: 0;
        right: 0;
    }

    .wa-icon-btn {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        border: none;
        background: transparent;
        color: #54656f;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background 0.15s;
    }

    .wa-icon-btn:hover {
        background: rgba(0, 0, 0, 0.06);
        color: #0f172a;
    }

    .wa-search-box {
        padding: 8px 12px;
        background: #ffffff;
        border-bottom: 1px solid #f1f5f9;
    }

    .wa-search-input-wrap {
        background: #f0f2f5;
        border-radius: 10px;
        padding: 6px 12px;
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .wa-search-input-wrap input {
        border: none;
        background: transparent;
        outline: none;
        width: 100%;
        font-size: 0.86rem;
        color: #0f172a;
    }

    .wa-filter-bar {
        display: flex;
        gap: 6px;
        padding: 8px 12px;
        border-bottom: 1px solid #f1f5f9;
        background: #ffffff;
    }

    .wa-filter-pill {
        border: none;
        background: #f0f2f5;
        color: #54656f;
        font-size: 0.78rem;
        font-weight: 600;
        padding: 5px 12px;
        border-radius: 999px;
        cursor: pointer;
    }

    .wa-filter-pill.active {
        background: #e6f7f3;
        color: #00a884;
    }

    .wa-conv-list {
        flex: 1;
        overflow-y: auto;
    }

    .wa-conv-item {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 11px 14px;
        cursor: pointer;
        border-bottom: 1px solid #f8fafc;
        transition: background 0.12s;
    }

    .wa-conv-item:hover {
        background: #f5f6f6;
    }

    .wa-conv-item.active {
        background: #f0f2f5;
    }

    .wa-conv-meta {
        flex: 1;
        min-width: 0;
    }

    .wa-conv-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 3px;
    }

    .wa-conv-name {
        font-weight: 600;
        font-size: 0.92rem;
        color: #111b21;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .wa-conv-time {
        font-size: 0.72rem;
        color: #667781;
        flex-shrink: 0;
        margin-left: 6px;
    }

    .wa-conv-bottom {
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .wa-conv-preview {
        font-size: 0.81rem;
        color: #667781;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .wa-unread-badge {
        background: #00a884;
        color: #ffffff;
        font-size: 0.7rem;
        font-weight: 700;
        min-width: 20px;
        height: 20px;
        padding: 0 6px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        margin-left: 6px;
    }

    /* ================= CENTER CHAT AREA ================= */
    .wa-main {
        flex: 1;
        display: flex;
        flex-direction: column;
        background: #efeae2;
        position: relative;
        min-width: 0;
    }

    .wa-empty-state {
        flex: 1;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        background: #f0f2f5;
        text-align: center;
        padding: 32px;
        color: #54656f;
    }

    .wa-chat-header {
        padding: 10px 16px;
        background: #f0f2f5;
        border-bottom: 1px solid #e2e8f0;
        display: flex;
        align-items: center;
        justify-content: space-between;
        z-index: 4;
    }

    .wa-header-user {
        display: flex;
        align-items: center;
        gap: 12px;
        cursor: pointer;
        min-width: 0;
    }

    .wa-header-status {
        font-size: 0.76rem;
        color: #667781;
    }

    .wa-header-status.typing {
        color: #00a884;
        font-weight: 600;
    }

    .wa-inchat-search {
        background: #ffffff;
        padding: 8px 16px;
        border-bottom: 1px solid #e2e8f0;
        display: none;
        align-items: center;
        gap: 10px;
    }

    .wa-messages-area {
        flex: 1;
        overflow-y: auto;
        padding: 18px 5%;
        display: flex;
        flex-direction: column;
        gap: 6px;
        background-image: radial-gradient(rgba(15, 23, 42, 0.04) 1px, transparent 1px);
        background-size: 20px 20px;
    }

    .wa-date-separator {
        align-self: center;
        background: #ffffff;
        color: #54656f;
        font-size: 0.74rem;
        font-weight: 600;
        padding: 5px 12px;
        border-radius: 8px;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
        margin: 10px 0;
    }

    .wa-system-msg {
        align-self: center;
        background: #fff3cd;
        color: #664d03;
        font-size: 0.76rem;
        padding: 5px 14px;
        border-radius: 8px;
        margin: 6px 0;
        text-align: center;
        max-width: 80%;
    }

    .wa-msg-row {
        display: flex;
        flex-direction: column;
        max-width: 68%;
        position: relative;
    }

    .wa-msg-row.sent {
        align-self: flex-end;
        align-items: flex-end;
    }

    .wa-msg-row.received {
        align-self: flex-start;
        align-items: flex-start;
    }

    .wa-bubble {
        padding: 8px 12px 6px;
        border-radius: 10px;
        box-shadow: 0 1px 1px rgba(0, 0, 0, 0.08);
        position: relative;
        font-size: 0.9rem;
        line-height: 1.42;
        word-wrap: break-word;
        min-width: 90px;
    }

    .wa-msg-row.sent .wa-bubble {
        background: #d9fdd3;
        border-top-right-radius: 2px;
        color: #111b21;
    }

    .wa-msg-row.received .wa-bubble {
        background: #ffffff;
        border-top-left-radius: 2px;
        color: #111b21;
    }

    .wa-sender-label {
        font-size: 0.74rem;
        font-weight: 700;
        color: #00a884;
        margin-bottom: 2px;
    }

    .wa-forwarded-tag {
        font-size: 0.72rem;
        color: #667781;
        font-style: italic;
        margin-bottom: 3px;
        display: flex;
        align-items: center;
        gap: 4px;
    }

    .wa-reply-box {
        background: rgba(0, 0, 0, 0.05);
        border-left: 3px solid #00a884;
        border-radius: 6px;
        padding: 5px 8px;
        margin-bottom: 6px;
        font-size: 0.78rem;
        cursor: pointer;
    }

    .wa-msg-footer {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 5px;
        margin-top: 3px;
        font-size: 0.68rem;
        color: #667781;
    }

    .wa-receipt-read {
        color: #53bdeb;
    }

    .wa-msg-actions-trigger {
        position: absolute;
        top: 4px;
        right: 6px;
        opacity: 0;
        background: rgba(255, 255, 255, 0.85);
        border: none;
        border-radius: 50%;
        width: 24px;
        height: 24px;
        font-size: 0.75rem;
        color: #54656f;
        cursor: pointer;
        transition: opacity 0.15s;
        z-index: 2;
    }

    .wa-bubble:hover .wa-msg-actions-trigger {
        opacity: 1;
    }

    .wa-reactions-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
        margin-top: -4px;
        z-index: 2;
    }

    .wa-reaction-chip {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 999px;
        padding: 1px 7px;
        font-size: 0.74rem;
        cursor: pointer;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
    }

    .wa-reaction-chip.mine {
        border-color: #00a884;
        background: #e6f7f3;
    }

    /* Attachments inside bubbles */
    .wa-att-image {
        max-width: 280px;
        max-height: 260px;
        border-radius: 8px;
        cursor: pointer;
        display: block;
        margin-bottom: 4px;
        object-fit: cover;
    }

    .wa-att-doc {
        display: flex;
        align-items: center;
        gap: 10px;
        background: rgba(0, 0, 0, 0.05);
        padding: 8px 10px;
        border-radius: 8px;
        margin-bottom: 4px;
        text-decoration: none;
        color: inherit;
    }

    /* ================= COMPOSER ================= */
    .wa-composer-banner {
        background: #f0f2f5;
        padding: 8px 16px;
        border-top: 1px solid #e2e8f0;
        display: none;
        align-items: center;
        justify-content: space-between;
    }

    .wa-file-preview-strip {
        background: #f8fafc;
        padding: 8px 16px;
        border-top: 1px solid #e2e8f0;
        display: none;
        gap: 10px;
        overflow-x: auto;
        align-items: center;
    }

    .wa-file-chip {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 6px 10px;
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.78rem;
        flex-shrink: 0;
    }

    .wa-file-chip img {
        width: 36px;
        height: 36px;
        object-fit: cover;
        border-radius: 6px;
    }

    .wa-composer {
        padding: 10px 14px;
        background: #f0f2f5;
        display: flex;
        align-items: flex-end;
        gap: 8px;
        position: relative;
    }

    .wa-composer textarea {
        flex: 1;
        border: none;
        border-radius: 12px;
        padding: 10px 14px;
        font-size: 0.92rem;
        resize: none;
        max-height: 110px;
        outline: none;
        background: #ffffff;
        line-height: 1.35;
    }

    .wa-send-btn {
        width: 42px;
        height: 42px;
        border-radius: 50%;
        border: none;
        background: #00a884;
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
    }

    .wa-send-btn:hover {
        background: #008f70;
    }

    .wa-emoji-popover {
        position: absolute;
        bottom: 64px;
        left: 14px;
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 10px;
        box-shadow: 0 10px 25px rgba(0, 0, 0, 0.12);
        display: none;
        grid-template-columns: repeat(8, 1fr);
        gap: 6px;
        z-index: 20;
    }

    .wa-emoji-btn {
        font-size: 1.25rem;
        background: none;
        border: none;
        cursor: pointer;
        padding: 4px;
        border-radius: 6px;
    }

    .wa-emoji-btn:hover {
        background: #f0f2f5;
    }

    /* ================= RIGHT INFO DRAWER ================= */
    .wa-drawer {
        width: 330px;
        border-left: 1px solid #e2e8f0;
        background: #ffffff;
        display: none;
        flex-direction: column;
        overflow-y: auto;
        z-index: 6;
    }

    .wa-drawer.open {
        display: flex;
    }

    .wa-drawer-header {
        padding: 14px 16px;
        background: #f0f2f5;
        display: flex;
        align-items: center;
        gap: 12px;
        font-weight: 700;
        border-bottom: 1px solid #e2e8f0;
    }

    .wa-media-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 6px;
    }

    .wa-media-grid img {
        width: 100%;
        height: 82px;
        object-fit: cover;
        border-radius: 6px;
        cursor: pointer;
    }

    /* ================= RESPONSIVE MOBILE/TABLET ================= */
    .wa-mobile-back {
        display: none;
    }

    @media (max-width: 991.98px) {
        .wa-sidebar {
            width: 100%;
        }
        .wa-main {
            display: none;
            width: 100%;
        }
        .wa-wrapper.chat-open .wa-sidebar {
            display: none;
        }
        .wa-wrapper.chat-open .wa-main {
            display: flex;
        }
        .wa-mobile-back {
            display: inline-flex;
        }
        .wa-drawer {
            position: absolute;
            top: 0;
            right: 0;
            bottom: 0;
            width: 100%;
            max-width: 360px;
            box-shadow: -8px 0 24px rgba(0, 0, 0, 0.12);
        }
        .wa-msg-row {
            max-width: 85%;
        }
    }
</style>
@endsection

@section('content')
@if($isRestricted)
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-2">
        <i class="fa-solid fa-ban"></i>
        <span>Your chat sending privileges have been restricted by an administrator. You can view existing messages but cannot send new ones.</span>
    </div>
@endif

<div class="wa-wrapper" id="waWrapper">
    <!-- 1. LEFT SIDEBAR -->
    <div class="wa-sidebar">
        <div class="wa-sidebar-header">
            <div class="d-flex align-items-center gap-2">
                <div class="wa-avatar">
                    @if($user->profile_photo)
                        <img src="{{ asset('storage/' . $user->profile_photo) }}" alt="{{ $user->name }}">
                    @else
                        {{ strtoupper(substr($user->name, 0, 1)) }}
                    @endif
                    <span class="wa-online-dot"></span>
                </div>
                <div>
                    <div class="fw-bold" style="font-size: 0.9rem;">{{ $user->name }}</div>
                    <div style="font-size: 0.72rem; color: #00a884;">Online</div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-1">
                <button type="button" class="wa-icon-btn" title="New Chat" onclick="openNewChatModal()">
                    <i class="fa-solid fa-message"></i>
                </button>
                <button type="button" class="wa-icon-btn" title="Create Group" onclick="openCreateGroupModal()">
                    <i class="fa-solid fa-user-group"></i>
                </button>
                <button type="button" class="wa-icon-btn" id="btnToggleArchived" title="Archived Chats" onclick="toggleArchivedView()">
                    <i class="fa-solid fa-box-archive"></i>
                </button>
            </div>
        </div>

        <div class="wa-search-box">
            <div class="wa-search-input-wrap">
                <i class="fa-solid fa-magnifying-glass text-muted" style="font-size:0.82rem;"></i>
                <input type="text" id="sidebarSearchInput" placeholder="Search or start new chat...">
            </div>
        </div>

        <div class="wa-filter-bar">
            <button type="button" class="wa-filter-pill active" data-filter="all" onclick="setSidebarFilter('all', this)">All</button>
            <button type="button" class="wa-filter-pill" data-filter="unread" onclick="setSidebarFilter('unread', this)">Unread</button>
            <button type="button" class="wa-filter-pill" data-filter="groups" onclick="setSidebarFilter('groups', this)">Groups</button>
        </div>

        <div class="wa-conv-list" id="conversationList">
            <div class="text-center text-muted py-5" style="font-size: 0.85rem;">
                <i class="fa-solid fa-spinner fa-spin me-1"></i> Loading conversations...
            </div>
        </div>
    </div>

    <!-- 2. CENTER CHAT WINDOW -->
    <div class="wa-main">
        <!-- Empty State -->
        <div class="wa-empty-state" id="chatEmptyState">
            <div style="width: 84px; height: 84px; border-radius: 50%; background: #e6f7f3; color: #00a884; display:flex; align-items:center; justify-content:center; font-size: 2.3rem; margin-bottom: 18px;">
                <i class="fa-brands fa-whatsapp"></i>
            </div>
            <h4 class="fw-bold text-dark mb-2">Talentifyy Team Chat</h4>
            <p class="mb-4" style="max-width: 420px; font-size: 0.9rem;">
                Send and receive messages in real time, share photos, videos, documents, and voice notes with your team and groups.
            </p>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-success btn-sm px-3" style="background:#00a884; border:none;" onclick="openNewChatModal()">
                    <i class="fa-solid fa-plus me-1"></i> Start New Chat
                </button>
                <button type="button" class="btn btn-outline-secondary btn-sm px-3" onclick="openCreateGroupModal()">
                    <i class="fa-solid fa-users me-1"></i> Create Group
                </button>
            </div>
        </div>

        <!-- Active Chat Container -->
        <div id="activeChatContainer" style="display: none; flex-direction: column; height: 100%;">
            <!-- Chat Header -->
            <div class="wa-chat-header">
                <div class="d-flex align-items-center gap-2 min-w-0">
                    <button type="button" class="wa-icon-btn wa-mobile-back" onclick="closeMobileChat()">
                        <i class="fa-solid fa-arrow-left"></i>
                    </button>
                    <div class="wa-header-user" onclick="toggleInfoDrawer()">
                        <div class="wa-avatar" id="headerAvatar">U</div>
                        <div class="min-w-0">
                            <div class="fw-bold text-truncate" id="headerName" style="font-size: 0.95rem;">User</div>
                            <div class="wa-header-status text-truncate" id="headerStatus">Offline</div>
                        </div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="wa-icon-btn" title="Search in conversation" onclick="toggleInChatSearch()">
                        <i class="fa-solid fa-magnifying-glass"></i>
                    </button>
                    <button type="button" class="wa-icon-btn" title="Info & Media" onclick="toggleInfoDrawer()">
                        <i class="fa-solid fa-circle-info"></i>
                    </button>
                    <div class="dropdown">
                        <button type="button" class="wa-icon-btn" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fa-solid fa-ellipsis-vertical"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm" style="font-size: 0.86rem;">
                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="togglePinActive()"><i class="fa-solid fa-thumbtack me-2"></i><span id="menuPinText">Pin Chat</span></a></li>
                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="toggleMuteActive()"><i class="fa-solid fa-bell-slash me-2"></i><span id="menuMuteText">Mute Notifications</span></a></li>
                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="toggleArchiveActive()"><i class="fa-solid fa-box-archive me-2"></i><span id="menuArchiveText">Archive Chat</span></a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="javascript:void(0)" onclick="clearActiveChat()"><i class="fa-solid fa-broom me-2"></i>Clear Chat</a></li>
                            <li><a class="dropdown-item text-danger" href="javascript:void(0)" onclick="deleteActiveChat()"><i class="fa-solid fa-trash me-2"></i>Delete Chat</a></li>
                            <li id="menuBlockItem"><a class="dropdown-item text-danger" href="javascript:void(0)" onclick="toggleBlockActiveUser()"><i class="fa-solid fa-ban me-2"></i><span id="menuBlockText">Block User</span></a></li>
                            <li><a class="dropdown-item text-warning" href="javascript:void(0)" onclick="openReportModal()"><i class="fa-solid fa-flag me-2"></i>Report</a></li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- In-chat search bar -->
            <div class="wa-inchat-search" id="inChatSearchBar">
                <i class="fa-solid fa-magnifying-glass text-muted"></i>
                <input type="text" id="inChatSearchInput" class="form-control form-control-sm" placeholder="Search messages in this chat...">
                <button type="button" class="btn btn-sm btn-light" onclick="toggleInChatSearch()">Close</button>
            </div>

            <!-- Messages Scroll Area -->
            <div class="wa-messages-area" id="messagesArea">
                <div id="loadMoreMessagesWrap" class="text-center mb-2" style="display: none;">
                    <button type="button" class="btn btn-light btn-sm rounded-pill shadow-sm" onclick="loadOlderMessages()">
                        Load older messages
                    </button>
                </div>
                <div id="messagesList" class="d-flex flex-column gap-1"></div>
            </div>

            <!-- Reply / Edit Banner -->
            <div class="wa-composer-banner" id="composerBanner">
                <div class="min-w-0">
                    <div class="fw-bold" id="composerBannerTitle" style="font-size: 0.78rem; color: #00a884;">Replying to</div>
                    <div class="text-muted text-truncate" id="composerBannerText" style="font-size: 0.8rem;"></div>
                </div>
                <button type="button" class="wa-icon-btn" onclick="cancelComposerMode()">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- File Preview Strip -->
            <div class="wa-file-preview-strip" id="filePreviewStrip"></div>

            <!-- Upload Progress Bar -->
            <div class="progress" id="uploadProgressBar" style="height: 4px; display: none; border-radius: 0;">
                <div class="progress-bar bg-success" role="progressbar" style="width: 0%;"></div>
            </div>

            <!-- Admin-Only / Blocked Notice -->
            <div id="composerBlockedNotice" class="text-center py-2 bg-light border-top text-muted" style="display: none; font-size: 0.84rem;"></div>

            <!-- Message Composer -->
            <div class="wa-composer" id="messageComposerBox">
                <div class="wa-emoji-popover" id="emojiPickerPopover"></div>

                <button type="button" class="wa-icon-btn" title="Emoji" onclick="toggleEmojiPicker()">
                    <i class="fa-regular fa-face-smile fs-5"></i>
                </button>

                <div class="dropdown">
                    <button type="button" class="wa-icon-btn" data-bs-toggle="dropdown" title="Attach file">
                        <i class="fa-solid fa-paperclip fs-5"></i>
                    </button>
                    <ul class="dropdown-menu shadow-sm" style="font-size: 0.86rem;">
                        <li><a class="dropdown-item" href="javascript:void(0)" onclick="triggerFileInput('image/*')"><i class="fa-regular fa-image text-primary me-2"></i>Photos (JPG, PNG, WEBP)</a></li>
                        <li><a class="dropdown-item" href="javascript:void(0)" onclick="triggerFileInput('video/mp4')"><i class="fa-solid fa-video text-danger me-2"></i>Videos (MP4)</a></li>
                        <li><a class="dropdown-item" href="javascript:void(0)" onclick="triggerFileInput('.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip')"><i class="fa-regular fa-file-lines text-info me-2"></i>Documents</a></li>
                        <li><a class="dropdown-item" href="javascript:void(0)" onclick="triggerFileInput('audio/*')"><i class="fa-solid fa-headphones text-warning me-2"></i>Audio</a></li>
                    </ul>
                </div>

                <input type="file" id="hiddenFileInput" multiple style="display: none;">

                <textarea id="messageInput" rows="1" placeholder="Type a message..."></textarea>

                <button type="button" class="wa-icon-btn" id="btnRecordVoice" title="Record Voice Message" onclick="toggleVoiceRecording()">
                    <i class="fa-solid fa-microphone fs-5"></i>
                </button>

                <button type="button" class="wa-send-btn" id="btnSendMessage" onclick="sendMessage()">
                    <i class="fa-solid fa-paper-plane"></i>
                </button>
            </div>
        </div>
    </div>

    <!-- 3. RIGHT INFO / GROUP / MEDIA DRAWER -->
    <div class="wa-drawer" id="infoDrawer">
        <div class="wa-drawer-header">
            <button type="button" class="wa-icon-btn" onclick="toggleInfoDrawer(false)">
                <i class="fa-solid fa-xmark"></i>
            </button>
            <span id="drawerTitle">Chat Info</span>
        </div>
        <div class="p-3" id="drawerContent"></div>
    </div>
</div>

<!-- Message Context Menu -->
<div class="dropdown-menu shadow" id="msgContextMenu" style="position: fixed; display: none; z-index: 1080; font-size: 0.85rem; min-width: 180px;">
    <div class="px-2 py-1 d-flex justify-content-around border-bottom mb-1" id="quickReactRow">
        <button type="button" class="btn btn-sm p-1" onclick="reactFromMenu('👍')">👍</button>
        <button type="button" class="btn btn-sm p-1" onclick="reactFromMenu('❤️')">❤️</button>
        <button type="button" class="btn btn-sm p-1" onclick="reactFromMenu('😂')">😂</button>
        <button type="button" class="btn btn-sm p-1" onclick="reactFromMenu('😮')">😮</button>
        <button type="button" class="btn btn-sm p-1" onclick="reactFromMenu('😢')">😢</button>
        <button type="button" class="btn btn-sm p-1" onclick="reactFromMenu('🙏')">🙏</button>
    </div>
    <a class="dropdown-item" href="javascript:void(0)" onclick="ctxReply()"><i class="fa-solid fa-reply me-2"></i>Reply</a>
    <a class="dropdown-item" href="javascript:void(0)" onclick="ctxForward()"><i class="fa-solid fa-share me-2"></i>Forward</a>
    <a class="dropdown-item" href="javascript:void(0)" onclick="ctxCopy()"><i class="fa-regular fa-copy me-2"></i>Copy</a>
    <a class="dropdown-item" href="javascript:void(0)" id="ctxEditBtn" onclick="ctxEdit()"><i class="fa-solid fa-pen me-2"></i>Edit</a>
    <a class="dropdown-item text-danger" href="javascript:void(0)" onclick="ctxDelete('me')"><i class="fa-regular fa-trash-can me-2"></i>Delete for me</a>
    <a class="dropdown-item text-danger" href="javascript:void(0)" id="ctxDeleteEveryoneBtn" onclick="ctxDelete('everyone')"><i class="fa-solid fa-trash me-2"></i>Delete for everyone</a>
    <a class="dropdown-item text-warning" href="javascript:void(0)" onclick="ctxReport()"><i class="fa-solid fa-flag me-2"></i>Report Message</a>
</div>

<!-- MODAL: New Chat -->
<div class="modal fade" id="newChatModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Start New Chat</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="text" class="form-control mb-3" id="newChatUserSearch" placeholder="Search registered users by name, email, department...">
                <div id="newChatUserList" class="list-group list-group-flush"></div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: Create Group -->
<div class="modal fade" id="createGroupModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Create New Group</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="createGroupForm">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Group Name *</label>
                        <input type="text" name="name" class="form-control" required maxlength="120" placeholder="e.g. Sales & HR Sync">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Description</label>
                        <textarea name="description" class="form-control" rows="2" maxlength="500" placeholder="Optional group description..."></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Group Icon (optional)</label>
                        <input type="file" name="avatar" class="form-control" accept="image/png,image/jpeg,image/webp">
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="only_admins_can_send" id="cgAdminOnly" value="1">
                        <label class="form-check-label" for="cgAdminOnly">Only admins can send messages</label>
                    </div>
                    <label class="form-label fw-semibold">Select Members *</label>
                    <input type="text" class="form-control form-control-sm mb-2" id="groupMemberFilter" placeholder="Filter users...">
                    <div id="createGroupUserList" style="max-height: 220px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px;"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success btn-sm" style="background:#00a884; border:none;">Create Group</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: Forward Message -->
<div class="modal fade" id="forwardModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Forward Message</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="fw-semibold small text-muted mb-2">Recent Chats & Groups</div>
                <div id="forwardTargetList" style="max-height: 300px; overflow-y: auto;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success btn-sm" style="background:#00a884; border:none;" onclick="submitForwardMessage()">
                    <i class="fa-solid fa-share me-1"></i> Forward
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: Full-Screen Image Viewer -->
<div class="modal fade" id="imageLightboxModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content bg-dark text-white border-0">
            <div class="modal-header border-0">
                <span id="lightboxFileName" class="small text-truncate">Image Preview</span>
                <div class="ms-auto d-flex gap-2">
                    <a id="lightboxDownloadBtn" href="#" class="btn btn-sm btn-outline-light"><i class="fa-solid fa-download"></i> Download</a>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body text-center p-2">
                <img id="lightboxImage" src="" alt="Preview" style="max-width: 100%; max-height: 80vh; object-fit: contain;">
            </div>
        </div>
    </div>
</div>

<!-- MODAL: Report -->
<div class="modal fade" id="reportModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Report User or Message</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="reportForm">
                <div class="modal-body">
                    <input type="hidden" id="reportMessageId">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Reason *</label>
                        <select id="reportReason" class="form-select" required>
                            <option value="Spam or unwanted messages">Spam or unwanted messages</option>
                            <option value="Harassment or abusive language">Harassment or abusive language</option>
                            <option value="Inappropriate media/content">Inappropriate media/content</option>
                            <option value="Policy violation">Company policy violation</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Additional Details</label>
                        <textarea id="reportDetails" class="form-control" rows="3" placeholder="Optional context for administrators..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger btn-sm">Submit Report</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
@if(in_array(config('broadcasting.default'), ['reverb', 'pusher']))
<script src="https://cdn.jsdelivr.net/npm/pusher-js@8.3.0/dist/web/pusher.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/laravel-echo@1.16.1/dist/echo.iife.js"></script>
@endif
<script>
    window.CHAT_CONFIG = {
        userId: {{ (int) $user->id }},
        userName: @json($user->name),
        csrfToken: @json(csrf_token()),
        isRestricted: {{ $isRestricted ? 'true' : 'false' }},
        initialConversationId: {{ $initialConversationId ? (int) $initialConversationId : 'null' }},
        limits: @json($limits),
        broadcastDriver: @json(config('broadcasting.default')),
        reverb: {
            key: @json(env('REVERB_APP_KEY', env('PUSHER_APP_KEY'))),
            host: @json(env('REVERB_HOST', request()->getHost())),
            port: {{ (int) env('REVERB_PORT', 8080) }},
            scheme: @json(env('REVERB_SCHEME', 'http')),
            cluster: @json(env('PUSHER_APP_CLUSTER', 'mt1')),
        },
        urls: {
            conversations: @json(route('chat.conversations')),
            searchUsers: @json(route('chat.users.search')),
            startPrivate: @json(route('chat.private.start')),
            heartbeat: @json(route('chat.heartbeat')),
            blockUser: @json(route('chat.users.block')),
            unblockUser: @json(route('chat.users.unblock')),
            createGroup: @json(route('chat.groups.store')),
            report: @json(route('chat.report')),
        }
    };
</script>
<script src="{{ asset('js/chat-app.js') }}"></script>
@endsection
