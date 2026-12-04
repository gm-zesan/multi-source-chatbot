@php
    $sidebarBaseUrl = request()->routeIs('conversations.show') && request()->route('conversation')
        ? route('conversations.show', ['conversation' => request()->route('conversation')->id])
        : route('conversations.index');
    $clearSearchUrl = request()->routeIs('conversations.show') && request()->route('conversation')
        ? route('conversations.show', array_merge(['conversation' => request()->route('conversation')->id], request()->except(['search', 'page', 'conversation'])))
        : route('conversations.index', request()->except(['search', 'page']));
@endphp
<div class="sidebar-wrapper flex flex-col h-full overflow-hidden">
    <div class="search-box-wrapper h-14 min-h-[56px] max-h-[56px] flex items-center px-3 border-b border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface shrink-0">
        <form id="conversation-search-form" action="{{ $sidebarBaseUrl }}" method="GET" class="search-box relative w-full">
            @if(request()->filled('tag'))
                <input type="hidden" name="tag" value="{{ request('tag') }}">
            @endif
            @if(request()->filled('status'))
                <input type="hidden" name="status" value="{{ request('status') }}">
            @endif
            @if(request()->filled('assigned_to'))
                <input type="hidden" name="assigned_to" value="{{ request('assigned_to') }}">
            @endif
            <i class="ri-search-line"></i>
            <input
                type="text"
                id="conversation-search-input"
                name="search"
                value="{{ request('search') }}"
                autocomplete="off"
                class="app-input w-full !h-8 !text-xs bg-light-canvas dark:bg-dark-canvas border-light-border dark:border-dark-border text-light-text dark:text-dark-text placeholder:text-light-muted dark:placeholder:text-dark-muted"
                placeholder="Search conversations...">
            <a id="conversation-search-clear"
               href="{{ $clearSearchUrl }}"
               title="Clear search"
               aria-label="Clear search"
               class="search-clear-btn {{ request()->filled('search') ? 'inline-flex' : 'hidden' }} rounded text-light-muted hover:text-light-text dark:text-dark-muted dark:hover:text-dark-text text-sm leading-none">
                <i class="ri-close-circle-line pointer-events-none"></i>
            </a>
        </form>
    </div>

    {{-- AI Smart Tag Quick Filters --}}
    <div class="px-2.5 py-1.5 border-b border-light-border dark:border-dark-border bg-light-surface/50 dark:bg-dark-surface/50 flex items-center flex-wrap gap-1 shrink-0 text-3xs">
        <a href="{{ route('conversations.index', request()->except(['tag', 'page'])) }}"
           class="px-2 py-0.5 rounded-full whitespace-nowrap font-medium transition-colors {{ !request()->filled('tag') ? 'bg-brand-500 text-white' : 'bg-light-canvas dark:bg-dark-canvas text-light-muted dark:text-dark-muted hover:text-light-text dark:hover:text-dark-text' }}">
            All
        </a>
        <a href="{{ route('conversations.index', array_merge(request()->except('page'), ['tag' => 'hot_lead'])) }}"
           class="px-2 py-0.5 rounded-full whitespace-nowrap font-medium transition-colors {{ request('tag') === 'hot_lead' ? 'bg-rose-500 text-white' : 'bg-rose-500/10 text-rose-600 dark:text-rose-400 hover:bg-rose-500/20' }}">
            Hot Leads
        </a>
        <a href="{{ route('conversations.index', array_merge(request()->except('page'), ['tag' => 'order_placed'])) }}"
           class="px-2 py-0.5 rounded-full whitespace-nowrap font-medium transition-colors {{ request('tag') === 'order_placed' ? 'bg-emerald-500 text-white' : 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 hover:bg-emerald-500/20' }}">
            Orders
        </a>
        <a href="{{ route('conversations.index', array_merge(request()->except('page'), ['tag' => 'price_inquiry'])) }}"
           class="px-2 py-0.5 rounded-full whitespace-nowrap font-medium transition-colors {{ request('tag') === 'price_inquiry' ? 'bg-blue-500 text-white' : 'bg-blue-500/10 text-blue-600 dark:text-blue-400 hover:bg-blue-500/20' }}">
            Prices
        </a>
        <a href="{{ route('conversations.index', array_merge(request()->except('page'), ['tag' => 'complaint'])) }}"
           class="px-2 py-0.5 rounded-full whitespace-nowrap font-medium transition-colors {{ request('tag') === 'complaint' ? 'bg-amber-500 text-white' : 'bg-amber-500/10 text-amber-600 dark:text-amber-400 hover:bg-amber-500/20' }}">
            Complaints
        </a>
        <a href="{{ route('conversations.index', array_merge(request()->except('page'), ['tag' => 'needs_human'])) }}"
           class="px-2 py-0.5 rounded-full whitespace-nowrap font-medium transition-colors {{ request('tag') === 'needs_human' ? 'bg-purple-500 text-white' : 'bg-purple-500/10 text-purple-600 dark:text-purple-400 hover:bg-purple-500/20' }}">
            Needs human
        </a>
    </div>

    <div class="conversation-list flex-1 overflow-y-auto scrollbar py-1">
        @include('admin.conversations.partials.conversation-list')
    </div>
</div>

<script>
    (function () {
        const searchForm = document.getElementById('conversation-search-form');
        const searchInput = document.getElementById('conversation-search-input');
        const clearLink = document.getElementById('conversation-search-clear');
        const listContainer = document.querySelector('.conversation-list');
        if (!searchForm || !searchInput || !listContainer) return;

        let debounceTimer = null;
        let activeController = null;
        let latestSeq = 0;

        function buildTargetUrl(rawValue, includePartial) {
            const url = new URL(searchForm.action, window.location.origin);
            const params = new URLSearchParams();
            searchForm.querySelectorAll('input[type="hidden"]').forEach(function (inp) {
                if (inp.value) params.set(inp.name, inp.value);
            });
            const trimmed = rawValue.trim();
            if (trimmed !== '') {
                params.set('search', trimmed);
            }
            if (includePartial) {
                params.set('partial', '1');
            }
            url.search = params.toString();
            return url;
        }

        async function runLiveServerSearch(rawValue) {
            const seq = ++latestSeq;
            const fetchUrl = buildTargetUrl(rawValue, true);
            const cleanUrl = buildTargetUrl(rawValue, false);

            if (activeController) {
                activeController.abort();
            }
            activeController = new AbortController();

            try {
                const res = await fetch(fetchUrl.toString(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    signal: activeController.signal,
                });
                if (!res.ok || seq !== latestSeq) return;

                const html = await res.text();
                if (seq !== latestSeq) return;

                listContainer.innerHTML = html;
                window.history.replaceState({}, '', cleanUrl.toString());
            } catch (e) {
                if (e.name !== 'AbortError') {
                    console.warn('[InboxSearch] Fetch fallback:', e);
                }
            }
        }

        if (clearLink) {
            clearLink.addEventListener('click', function (e) {
                e.preventDefault();
                clearTimeout(debounceTimer);
                searchInput.value = '';
                clearLink.classList.add('hidden');
                clearLink.classList.remove('inline-flex');
                window.history.replaceState({}, '', buildTargetUrl('', false).toString());
                runLiveServerSearch('');
                searchInput.focus();
            });
        }

        searchForm.addEventListener('submit', function (e) {
            e.preventDefault();
            clearTimeout(debounceTimer);
            runLiveServerSearch(searchInput.value);
        });

        searchInput.addEventListener('input', function () {
            const val = this.value;
            const trimmed = val.trim().toLowerCase();

            if (clearLink) {
                clearLink.classList.toggle('hidden', trimmed === '');
                clearLink.classList.toggle('inline-flex', trimmed !== '');
            }

            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
                runLiveServerSearch(val);
            }, 300);
        });
    })();
</script>
