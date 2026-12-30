@if(auth()->check())
@php
    $attSetting = \App\Models\AttendanceSetting::current();
    $empModel = \App\Models\Employee::where('user_id', auth()->id())->first();
    $hasActiveAttSession = $empModel
        ? \App\Models\AttendanceSession::where('employee_id', $empModel->id)->where('status', 'Active')->exists()
        : false;
@endphp
@if($hasActiveAttSession)
<script>
(function () {
    const AUTO_EXPIRE_ON_TAB_SWITCH = {{ $attSetting->auto_expire_on_tab_switch ? 'true' : 'false' }};
    const EXPIRE_URL = @json(route('employee.attendance.auto_expire'));
    const STATUS_URL = @json(route('employee.attendance.session_status'));
    const CSRF_TOKEN = @json(csrf_token());

    let isInternalNav = false;
    let sessionEnded = false;

    // Mark internal link clicks & form submits so navigating within the portal does NOT expire the session
    document.addEventListener('click', function (e) {
        const link = e.target.closest('a');
        if (!link) return;
        const href = link.getAttribute('href') || '';
        if (href && !href.startsWith('http') && !href.startsWith('mailto:') && !href.startsWith('tel:') && link.target !== '_blank' && !link.hasAttribute('download')) {
            isInternalNav = true;
            setTimeout(() => { isInternalNav = false; }, 2500);
        } else if (href.startsWith(window.location.origin) && link.target !== '_blank' && !link.hasAttribute('download')) {
            isInternalNav = true;
            setTimeout(() => { isInternalNav = false; }, 2500);
        }
    }, true);

    document.addEventListener('submit', function () {
        isInternalNav = true;
        setTimeout(() => { isInternalNav = false; }, 3000);
    }, true);

    function sendAutoExpireBeacon() {
        if (sessionEnded || isInternalNav || !AUTO_EXPIRE_ON_TAB_SWITCH) return;
        sessionEnded = true;
        const data = new FormData();
        data.append('_token', CSRF_TOKEN);
        if (navigator.sendBeacon) {
            navigator.sendBeacon(EXPIRE_URL, data);
        } else {
            fetch(EXPIRE_URL, { method: 'POST', body: data, keepalive: true });
        }
    }

    // Trigger when user switches tab, minimizes browser, or switches to another application
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            sendAutoExpireBeacon();
        } else if (document.visibilityState === 'visible') {
            checkSessionStatus();
        }
    });

    // Trigger when user navigates away to an external website or closes the tab
    window.addEventListener('pagehide', function () {
        sendAutoExpireBeacon();
    });

    function checkSessionStatus() {
        fetch(STATUS_URL, { headers: { 'Accept': 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.has_active_session) {
                    sessionEnded = true;
                    if (window.location.pathname.includes('/employee/dashboard')) {
                        window.location.reload();
                    }
                }
            })
            .catch(() => {});
    }

    // Poll every 30s to enforce office end time even if user stays on the tab
    setInterval(checkSessionStatus, 30000);
})();
</script>
@endif
@endif
