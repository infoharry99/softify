@extends('layouts.admin')

@section('title', 'Chat Management')
@section('page_title', 'Chat System Management')

@section('styles')
<style>
    .chat-admin-stats {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
        gap: 16px;
        margin-bottom: 24px;
    }
    .stat-card {
        background: #ffffff;
        border: 1px solid var(--border-color);
        border-radius: 14px;
        padding: 18px 20px;
        box-shadow: var(--shadow);
    }
    .stat-label {
        font-size: 0.78rem;
        font-weight: 600;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        margin-bottom: 6px;
    }
    .stat-val {
        font-size: 1.65rem;
        font-weight: 800;
        color: #0f172a;
    }
    .admin-tabs {
        display: flex;
        gap: 8px;
        margin-bottom: 20px;
        flex-wrap: wrap;
    }
    .admin-tab-btn {
        padding: 9px 18px;
        border-radius: 10px;
        border: 1px solid var(--border-color);
        background: #ffffff;
        color: #475569;
        font-weight: 600;
        font-size: 0.88rem;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .admin-tab-btn.active {
        background: var(--primary);
        color: #ffffff;
        border-color: var(--primary);
    }
    .tab-pane-section { display: none; }
    .tab-pane-section.active { display: block; }
    .privacy-banner {
        background: #e6f7f3;
        border: 1px solid #9ee5d4;
        color: #065f46;
        padding: 12px 18px;
        border-radius: 12px;
        font-size: 0.86rem;
        margin-bottom: 20px;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .settings-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 18px;
    }
</style>
@endsection

@section('content')
<div class="privacy-banner">
    <i class="fa-solid fa-shield-halved" style="font-size: 1.1rem;"></i>
    <div>
        <strong>Privacy Policy Enforced:</strong> Administrators can manage chat users, group metadata, moderation reports, and upload limits. Private 1-on-1 conversations are strictly inaccessible from the admin panel.
    </div>
</div>

<!-- Statistics -->
<div class="chat-admin-stats">
    <div class="stat-card">
        <div class="stat-label">Online Now</div>
        <div class="stat-val" style="color: #00a884;">{{ $stats['online_users'] }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Conversations</div>
        <div class="stat-val">{{ $stats['total_conversations'] }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Active Groups</div>
        <div class="stat-val">{{ $stats['total_groups'] }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Messages Today</div>
        <div class="stat-val">{{ $stats['messages_today'] }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Pending Reports</div>
        <div class="stat-val" style="color: {{ $stats['pending_reports'] > 0 ? '#ef4444' : '#0f172a' }};">{{ $stats['pending_reports'] }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Attachment Storage</div>
        <div class="stat-val">{{ $stats['total_storage_mb'] }} <span style="font-size: 0.9rem; font-weight: 600; color: #64748b;">MB</span></div>
    </div>
</div>

<!-- Navigation Tabs -->
<div class="admin-tabs">
    <button type="button" class="admin-tab-btn active" onclick="switchAdminChatTab('users', this)">
        <i class="fa-solid fa-users"></i> Chat Users
    </button>
    <button type="button" class="admin-tab-btn" onclick="switchAdminChatTab('groups', this)">
        <i class="fa-solid fa-user-group"></i> Groups ({{ $stats['total_groups'] }})
    </button>
    <button type="button" class="admin-tab-btn" onclick="switchAdminChatTab('reports', this)">
        <i class="fa-solid fa-flag"></i> Reported Content ({{ $stats['pending_reports'] }})
    </button>
    <button type="button" class="admin-tab-btn" onclick="switchAdminChatTab('settings', this)">
        <i class="fa-solid fa-sliders"></i> Attachment Limits & Policies
    </button>
</div>

<!-- Tab 1: Chat Users -->
<div id="tab-users" class="tab-pane-section active">
    <div class="card">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
            <h3 style="font-size:1rem; font-weight:700;">Registered Chat Users</h3>
            <a href="{{ route('chat.index') }}" class="btn btn-primary btn-sm">
                <i class="fa-brands fa-whatsapp"></i> Open Chat App
            </a>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Department / Role</th>
                        <th>Presence</th>
                        <th>Groups</th>
                        <th>Chat Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($users as $u)
                        @php
                            $st = $u->chatStatus;
                            $isOnline = $st && $st->is_online && $st->last_seen_at && $st->last_seen_at->gt(now()->subMinutes(2));
                            $isRestricted = $st && $st->is_chat_restricted;
                        @endphp
                        <tr>
                            <td>
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <div class="avatar-circle">{{ strtoupper(substr($u->name, 0, 1)) }}</div>
                                    <div>
                                        <div style="font-weight:600;">{{ $u->name }}</div>
                                        <div style="font-size:0.78rem; color:#64748b;">{{ $u->email }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>{{ $u->department ?? '—' }} / {{ $u->designation ?? 'Staff' }}</td>
                            <td>
                                @if($isOnline)
                                    <span class="badge badge-success"><i class="fa-solid fa-circle" style="font-size:0.5rem;"></i> Online</span>
                                @else
                                    <span class="badge badge-secondary">{{ $st && $st->last_seen_at ? $st->last_seen_at->diffForHumans() : 'Never active' }}</span>
                                @endif
                            </td>
                            <td>{{ $u->group_count }}</td>
                            <td>
                                @if($isRestricted)
                                    <span class="badge badge-danger" title="{{ $st->restriction_reason }}">Restricted</span>
                                @else
                                    <span class="badge badge-success">Active</span>
                                @endif
                            </td>
                            <td>
                                @if($u->id !== auth()->id())
                                <form action="{{ route('admin.chat.users.restrict', $u->id) }}" method="POST" style="display:inline;">
                                    @csrf
                                    <button type="submit" class="btn btn-sm {{ $isRestricted ? 'btn-success' : 'btn-danger' }}">
                                        {{ $isRestricted ? 'Unrestrict' : 'Restrict' }}
                                    </button>
                                </form>
                                @else
                                    <span style="font-size:0.78rem; color:#94a3b8;">Current User</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($users->hasPages())
            <div class="pagination-footer">{{ $users->links() }}</div>
        @endif
    </div>
</div>

<!-- Tab 2: Groups -->
<div id="tab-groups" class="tab-pane-section">
    <div class="card">
        <div class="card-header">
            <h3 style="font-size:1rem; font-weight:700;">Group Conversations Metadata</h3>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Group Name</th>
                        <th>Created By</th>
                        <th>Members</th>
                        <th>Admin-Only Messaging</th>
                        <th>Last Activity</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($groups as $g)
                        <tr>
                            <td>
                                <div style="font-weight:700;">{{ $g->name }}</div>
                                @if($g->description)
                                    <div style="font-size:0.78rem; color:#64748b;">{{ Str::limit($g->description, 60) }}</div>
                                @endif
                            </td>
                            <td>{{ $g->creator->name ?? 'System' }}</td>
                            <td><span class="badge badge-primary">{{ $g->members_count }} members</span></td>
                            <td>
                                @if($g->groupSettings && $g->groupSettings->only_admins_can_send)
                                    <span class="badge badge-warning">Admins Only</span>
                                @else
                                    <span class="badge badge-secondary">All Members</span>
                                @endif
                            </td>
                            <td>{{ $g->last_message_at ? $g->last_message_at->diffForHumans() : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" style="text-align:center; color:#64748b; padding:30px;">No groups created yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($groups->hasPages())
            <div class="pagination-footer">{{ $groups->links() }}</div>
        @endif
    </div>
</div>

<!-- Tab 3: Reported Users & Messages -->
<div id="tab-reports" class="tab-pane-section">
    <div class="card">
        <div class="card-header">
            <h3 style="font-size:1rem; font-weight:700;">Reported Users & Messages</h3>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reporter</th>
                        <th>Reported User</th>
                        <th>Reason & Evidence</th>
                        <th>Status</th>
                        <th>Moderation Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($reports as $rep)
                        <tr>
                            <td>{{ $rep->reporter->name ?? 'Unknown' }}</td>
                            <td>{{ $rep->reportedUser->name ?? '—' }}</td>
                            <td>
                                <div style="font-weight:600;">{{ $rep->reason }}</div>
                                @if($rep->details)
                                    <div style="font-size:0.8rem; color:#475569;">{{ $rep->details }}</div>
                                @endif
                                @if($rep->message)
                                    <div style="margin-top:6px; padding:6px 10px; background:#f8fafc; border-left:3px solid #ef4444; font-size:0.8rem; border-radius:4px;">
                                        <strong>Reported Message:</strong> {{ $rep->message->message ?: '[' . $rep->message->message_type . ']' }}
                                    </div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $rep->status === 'pending' ? 'badge-danger' : ($rep->status === 'resolved' ? 'badge-success' : 'badge-secondary') }}">
                                    {{ ucfirst($rep->status) }}
                                </span>
                            </td>
                            <td>
                                <form action="{{ route('admin.chat.reports.update', $rep->id) }}" method="POST" style="display:flex; gap:6px; align-items:center;">
                                    @csrf
                                    <select name="status" class="form-control" style="padding:5px 8px; font-size:0.8rem; width:auto;">
                                        <option value="pending" {{ $rep->status === 'pending' ? 'selected' : '' }}>Pending</option>
                                        <option value="reviewed" {{ $rep->status === 'reviewed' ? 'selected' : '' }}>Reviewed</option>
                                        <option value="resolved" {{ $rep->status === 'resolved' ? 'selected' : '' }}>Resolved</option>
                                        <option value="dismissed" {{ $rep->status === 'dismissed' ? 'selected' : '' }}>Dismissed</option>
                                    </select>
                                    <button type="submit" class="btn btn-primary btn-sm">Save</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" style="text-align:center; color:#64748b; padding:30px;">No reports submitted.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($reports->hasPages())
            <div class="pagination-footer">{{ $reports->links() }}</div>
        @endif
    </div>
</div>

<!-- Tab 4: Attachment Limits & Policies -->
<div id="tab-settings" class="tab-pane-section">
    <div class="card" style="padding: 24px;">
        <h3 style="font-size:1.05rem; font-weight:700; margin-bottom: 18px;">Attachment Upload Limits & Message Policies</h3>
        <form action="{{ route('admin.chat.settings.update') }}" method="POST">
            @csrf
            <div class="settings-grid">
                <div class="form-group">
                    <label class="form-label">Max Image Size (MB)</label>
                    <input type="number" name="max_image_size_mb" class="form-control" value="{{ $settings['max_image_size_mb'] ?? 10 }}" min="1" max="100" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Max Video Size (MB)</label>
                    <input type="number" name="max_video_size_mb" class="form-control" value="{{ $settings['max_video_size_mb'] ?? 50 }}" min="1" max="500" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Max Document Size (MB)</label>
                    <input type="number" name="max_document_size_mb" class="form-control" value="{{ $settings['max_document_size_mb'] ?? 25 }}" min="1" max="200" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Max Audio/Voice Size (MB)</label>
                    <input type="number" name="max_audio_size_mb" class="form-control" value="{{ $settings['max_audio_size_mb'] ?? 15 }}" min="1" max="100" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Max Files Per Message</label>
                    <input type="number" name="max_files_per_message" class="form-control" value="{{ $settings['max_files_per_message'] ?? 5 }}" min="1" max="20" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Delete For Everyone Window (Minutes)</label>
                    <input type="number" name="delete_for_everyone_minutes" class="form-control" value="{{ $settings['delete_for_everyone_minutes'] ?? 60 }}" min="1" max="10080" required>
                </div>
            </div>
            <div style="margin-top: 12px;">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i> Save Chat Settings
                </button>
            </div>
        </form>
    </div>
</div>
@endsection

@section('scripts')
<script>
function switchAdminChatTab(tabName, btn) {
    document.querySelectorAll('.tab-pane-section').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.admin-tab-btn').forEach(el => el.classList.remove('active'));
    document.getElementById('tab-' + tabName).classList.add('active');
    btn.classList.add('active');
}
</script>
@endsection
