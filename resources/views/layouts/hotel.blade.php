<!doctype html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Hotel Operations') · Azzurro</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-50 text-slate-900 antialiased">
<div class="min-h-screen lg:flex">
    <aside class="w-full lg:w-64 lg:sticky lg:top-0 lg:h-screen bg-white border-r border-slate-200 p-5 flex flex-col justify-between">
        <div>
            <div class="flex items-center gap-3 mb-9">
                <div class="h-10 w-10 rounded-xl bg-indigo-600 text-white grid place-items-center font-bold">A</div>
                <div><div class="font-semibold">Azzurro Hotels</div><div class="text-xs text-slate-500">Operations console</div></div>
            </div>
            <nav id="hotel-sidebar-nav" class="space-y-1 text-sm">
                <a class="nav-link active" data-nav href="{{ route('dashboard') }}">▦ <span>Overview</span></a>
                <a class="nav-link" data-nav href="#rooms">▤ <span>Rooms & floors</span></a>
                <a class="nav-link" data-nav href="#arrivals">⌁ <span>Arrivals & bookings</span></a>
                <a class="nav-link" data-nav href="#housekeeping">✧ <span>Housekeeping</span></a>
                <a class="nav-link" data-nav href="#guest-support">◷ <span>Guest support</span></a>
                <a class="nav-link" data-nav href="#maintenance">⌘ <span>Maintenance</span></a>
                <a class="nav-link" data-nav href="#notice">⚑ <span>Notice & deadlines</span></a>
            </nav>
        </div>
        <div class="mt-10 rounded-xl bg-indigo-50 p-4">
            <div class="text-xs font-semibold text-indigo-800">HOTEL OPERATING HOURS</div>
            <div class="mt-1 text-lg font-semibold text-indigo-950">06:00 — 22:00</div>
            <div class="text-xs text-indigo-700">All SLA timers use hotel time.</div>
        </div>
    </aside>
    <main class="flex-1 min-w-0">
        <header class="h-16 bg-white border-b border-slate-200 px-6 lg:px-8 flex items-center justify-between gap-4">
            <div class="font-semibold">@yield('page-heading', 'Overview')</div>
            <div class="flex items-center gap-4 text-sm">
                <div class="flex items-center gap-2">
                    <span id="api-status-dot" class="h-2.5 w-2.5 rounded-full {{ ($apiConnected ?? false) ? 'bg-emerald-500' : 'bg-rose-500' }}"></span>
                    <span id="api-status-label" class="text-slate-500">{{ ($apiConnected ?? false) ? 'API connected' : 'API offline' }}</span>
                    <span id="api-hotel-time" class="font-medium text-slate-800">{{ data_get($status ?? [], 'hotel_time', '—') }}</span>
                </div>
                <form method="POST" action="{{ route('hotel.poll') }}" data-ajax-form>
                    @csrf
                    <button type="submit" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
                        Sync now
                    </button>
                </form>
            </div>
        </header>
        <div class="p-5 lg:p-8 max-w-screen-2xl mx-auto">
            @if(session('success')) <div class="alert-success">{{ session('success') }}</div> @endif
            @if($errors->any()) <div class="alert-error">{{ $errors->first() }}</div> @endif
            @yield('content')
        </div>
    </main>
</div>
<div id="toast-container" class="fixed top-4 right-4 z-50 flex flex-col gap-2 max-w-sm w-full pointer-events-none"></div>
<script>
    (() => {
        const links = document.querySelectorAll('#hotel-sidebar-nav a[data-nav]');
        const setActive = (hash) => {
            links.forEach((link) => {
                const href = link.getAttribute('href');
                const isMatch = hash ? href === hash : !href.startsWith('#');
                link.classList.toggle('active', isMatch);
            });
        };
        links.forEach((link) => {
            link.addEventListener('click', () => {
                const href = link.getAttribute('href') || '';
                if (href.startsWith('#')) {
                    setActive(href);
                }
            });
        });
        if (window.location.hash) {
            setActive(window.location.hash);
        }

        const toastContainer = document.getElementById('toast-container');
        const showToast = (message, ok = true) => {
            if (!toastContainer || !message) return;
            const toast = document.createElement('div');
            toast.className = `pointer-events-auto rounded-xl border px-4 py-3 text-sm shadow-lg transition-opacity duration-300 ${
                ok
                    ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
                    : 'border-rose-200 bg-rose-50 text-rose-900'
            }`;
            toast.textContent = message;
            toastContainer.appendChild(toast);
            setTimeout(() => {
                toast.style.opacity = '0';
                setTimeout(() => toast.remove(), 300);
            }, 3500);
        };

        const partialUrl = @json(route('dashboard', ['partial' => 1]));
        const refreshDashboard = async () => {
            const container = document.getElementById('dashboard-content');
            if (!container) return;
            try {
                const res = await fetch(partialUrl, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) return;
                const data = await res.json();
                if (typeof data.html === 'string') {
                    container.innerHTML = data.html;
                }
                const dot = document.getElementById('api-status-dot');
                const label = document.getElementById('api-status-label');
                const timeEl = document.getElementById('api-hotel-time');
                if (dot) {
                    dot.classList.toggle('bg-emerald-500', !!data.apiConnected);
                    dot.classList.toggle('bg-rose-500', !data.apiConnected);
                }
                if (label) {
                    label.textContent = data.apiConnected ? 'API connected' : 'API offline';
                }
                if (timeEl && data.hotelTime) {
                    timeEl.textContent = data.hotelTime;
                }
            } catch {
                // Ignore transient polling errors
            }
        };

        document.addEventListener('submit', async (event) => {
            const form = event.target.closest('form[data-ajax-form]');
            if (!form) return;
            event.preventDefault();

            const submitBtn = form.querySelector('button[type="submit"]');
            const originalText = submitBtn ? submitBtn.textContent : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.classList.add('opacity-60', 'cursor-wait');
                submitBtn.textContent = 'Working...';
            }

            try {
                const res = await fetch(form.action, {
                    method: form.method || 'POST',
                    body: new FormData(form),
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok && data.ok !== false) {
                    showToast(data.message || 'Action completed.', true);
                    await refreshDashboard();
                } else {
                    const firstValidationError = data.errors ? Object.values(data.errors).flat()[0] : null;
                    showToast(data.message || firstValidationError || 'Action failed.', false);
                    await refreshDashboard();
                }
            } catch {
                showToast('Network error while contacting server.', false);
            } finally {
                if (submitBtn && document.body.contains(submitBtn)) {
                    submitBtn.disabled = false;
                    submitBtn.classList.remove('opacity-60', 'cursor-wait');
                    submitBtn.textContent = originalText;
                }
            }
        });

        setInterval(() => {
            const active = document.activeElement;
            if (active && ['TEXTAREA', 'INPUT', 'SELECT'].includes(active.tagName)) {
                return;
            }
            refreshDashboard();
        }, 10000);
    })();
</script>
</body>
</html>
