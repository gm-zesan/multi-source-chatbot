{{-- Floating Owner Virtual CFO AI Chat Widget --}}
@php
    $cfoUser = Auth::user();
    $isSuperAdminCfo = $cfoUser && $cfoUser->hasRole(\App\Enums\RoleEnum::SUPERADMIN->value);
    $cfoWorkspaces = $isSuperAdminCfo
        ? \App\Models\Workspace::where('is_active', true)->orderBy('id')->get(['id', 'name', 'slug'])
        : collect();
    $defaultCfoWsId = (int) (request()->query('workspace_id') ?: session('active_simulator_workspace_id') ?: session('simulator_workspace_id') ?: ($cfoUser?->workspace_id ?: 1));
    $defaultCfoWsName = $cfoWorkspaces->firstWhere('id', $defaultCfoWsId)?->name ?? ($cfoUser?->workspace?->name ?? 'Workspace #' . $defaultCfoWsId);
@endphp
<style>
    .owner-ai-bot-bubble {
        min-width: 0;
        max-width: calc(100% - 2.25rem);
        overflow: hidden;
        overflow-wrap: anywhere;
    }
    .cfo-md-table-wrap {
        display: block;
        width: 100%;
        max-width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        scrollbar-width: thin;
        scrollbar-color: rgba(56, 189, 248, 0.55) rgba(148, 163, 184, 0.22);
        margin: 0.5rem 0;
        border-radius: 0.5rem;
        border: 1px solid rgba(148, 163, 184, 0.35);
    }
    .cfo-md-table-wrap::-webkit-scrollbar {
        height: 7px;
    }
    .cfo-md-table-wrap::-webkit-scrollbar-track {
        background: rgba(148, 163, 184, 0.22);
        border-radius: 9999px;
    }
    .cfo-md-table-wrap::-webkit-scrollbar-thumb {
        background: rgba(56, 189, 248, 0.55);
        border-radius: 9999px;
    }
    .cfo-md-table-wrap::-webkit-scrollbar-thumb:hover {
        background: rgba(56, 189, 248, 0.8);
    }
    .cfo-md-table {
        width: max-content;
        min-width: 100%;
        border-collapse: collapse;
        font-size: 11px;
        line-height: 1.35;
        table-layout: auto;
    }
    .cfo-md-table thead th {
        background-color: #e2e8f0;
        color: #0f172a;
        font-weight: 700;
        text-align: left;
        padding: 0.4rem 0.6rem;
        border-bottom: 1px solid #cbd5e1;
        white-space: nowrap;
        word-break: normal;
    }
    .dark .cfo-md-table thead th {
        background-color: #1e293b;
        color: #f8fafc;
        border-bottom-color: #475569;
    }
    .cfo-md-table tbody td {
        padding: 0.4rem 0.6rem;
        color: #1e293b;
        border-top: 1px solid rgba(203, 213, 225, 0.55);
        white-space: nowrap;
        word-break: normal;
    }
    .dark .cfo-md-table tbody td {
        color: #e2e8f0;
        border-top-color: rgba(71, 85, 105, 0.55);
    }
    .cfo-md-table tbody tr:nth-child(even) {
        background-color: rgba(148, 163, 184, 0.08);
    }
</style>
<div id="ownerAiWidgetRoot" style="bottom: {{ request()->routeIs('conversations.*') ? '5rem' : '1rem' }}; right: 1rem;" class="fixed {{ request()->routeIs('conversations.*') ? 'bottom-20' : 'bottom-4' }} right-4 z-50 flex flex-col items-end print:hidden">

    {{-- Chat Window (Initially Hidden, restored via localStorage if left open) --}}
    <div id="ownerAiWindow" class="hidden w-[calc(100vw-2rem)] sm:w-[420px] max-w-[420px] h-[540px] max-h-[80vh] bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-2xl flex flex-col overflow-hidden mb-3 transition-all duration-200 animate-in fade-in slide-in-from-bottom-4">
        
        {{-- Window Header --}}
        <div class="px-4 py-3 bg-light-surface dark:bg-dark-surface border-b border-light-border dark:border-dark-border flex items-center justify-between shrink-0">
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-lg bg-brand-500/15 text-brand-500 flex items-center justify-center border border-brand-500/20">
                    <i class="ri-bar-chart-grouped-line text-sm"></i>
                </div>
                <div>
                    <h3 class="text-xs font-bold leading-tight text-light-text dark:text-dark-text flex items-center gap-1.5">
                        Virtual CFO & Intelligence
                        <span class="text-3xs px-1.5 py-0.5 rounded bg-brand-500/10 text-brand-500 font-mono font-semibold">BO-2</span>
                    </h3>
                    <p class="text-2xs text-light-muted dark:text-dark-muted font-normal">রিয়েল-টাইম কমার্স ও অ্যানালিটিক্স সহকারী</p>
                </div>
            </div>
            <div class="flex items-center gap-1">
                <button type="button" onclick="clearOwnerAiChat()" title="চ্যাট হিস্ট্রি ক্লিয়ার করুন" class="w-7 h-7 rounded-md hover:bg-light-canvas dark:hover:bg-dark-canvas flex items-center justify-center text-light-muted hover:text-light-text dark:text-dark-muted dark:hover:text-dark-text transition-colors text-xs">
                    <i class="ri-delete-bin-line"></i>
                </button>
                <button type="button" onclick="toggleOwnerAiWidget(false)" title="Minimize" class="w-7 h-7 rounded-md hover:bg-light-canvas dark:hover:bg-dark-canvas flex items-center justify-center text-light-muted hover:text-light-text dark:text-dark-muted dark:hover:text-dark-text transition-colors text-sm">
                    <i class="ri-close-line"></i>
                </button>
            </div>
        </div>

        @if($isSuperAdminCfo && $cfoWorkspaces->isNotEmpty())
            <div class="px-3 py-2 bg-light-canvas/80 dark:bg-dark-canvas/80 border-b border-light-border dark:border-dark-border flex items-center justify-between gap-2 shrink-0">
                <label for="ownerAiWorkspaceSelect" class="text-2xs font-medium text-light-muted dark:text-dark-muted whitespace-nowrap flex items-center gap-1">
                    <i class="ri-building-2-line text-brand-500"></i>
                    <span>Workspace:</span>
                </label>
                <select id="ownerAiWorkspaceSelect" onchange="handleOwnerAiWorkspaceChange(this.value)" class="app-select !h-7 !min-h-0 !py-0 !px-2 !text-2xs flex-1 bg-light-surface dark:bg-dark-surface border-light-border dark:border-dark-border text-light-text dark:text-dark-text">
                    @foreach($cfoWorkspaces as $cfoWs)
                        <option value="{{ $cfoWs->id }}" {{ $cfoWs->id === $defaultCfoWsId ? 'selected' : '' }}>
                            {{ $cfoWs->name }} ({{ $cfoWs->slug }} · #{{ $cfoWs->id }})
                        </option>
                    @endforeach
                </select>
            </div>
        @endif

        {{-- Messages Container (Populated dynamically and persisted via localStorage) --}}
        <div id="ownerAiMessages" class="flex-1 overflow-y-auto p-4 space-y-3 text-xs scrollbar">
            {{-- Dynamically rendered via renderAllOwnerAiMessages() --}}
        </div>

        {{-- Typing Indicator (Hidden by default) --}}
        <div id="ownerAiTypingIndicator" class="hidden px-4 py-2 text-2xs text-slate-500 dark:text-slate-400 flex items-center gap-2 bg-slate-50/50 dark:bg-slate-900/50 border-t border-slate-100 dark:border-slate-800">
            <span class="inline-flex items-center gap-1">
                <span class="w-1.5 h-1.5 rounded-full bg-indigo-500 animate-bounce"></span>
                <span class="w-1.5 h-1.5 rounded-full bg-indigo-500 animate-bounce" style="animation-delay: 150ms;"></span>
                <span class="w-1.5 h-1.5 rounded-full bg-indigo-500 animate-bounce" style="animation-delay: 300ms;"></span>
            </span>
            <span>উপাত্ত বিশ্লেষণ করা হচ্ছে...</span>
        </div>

        {{-- Input Form Footer (Strictly prevents traditional page reload) --}}
        <form id="ownerAiForm" onsubmit="event.preventDefault(); submitOwnerAiPrompt(event); return false;" class="p-2.5 bg-light-canvas/70 dark:bg-dark-canvas/70 border-t border-light-border dark:border-dark-border flex items-center gap-2 shrink-0">
            <input type="text" id="ownerAiInput" placeholder="ব্যবসা, সেলস বা মেসেজ খরচ নিয়ে প্রশ্ন করুন..." autocomplete="off" class="flex-1 bg-light-surface dark:bg-dark-surface border border-light-border dark:border-dark-border rounded-lg px-3 py-2 text-xs text-light-text dark:text-dark-text placeholder:text-light-muted dark:placeholder:text-dark-muted focus:outline-none focus:ring-1 focus:ring-brand-500 focus:border-brand-500 transition-all">
            <button type="submit" id="ownerAiSubmitBtn" class="w-8 h-8 rounded-lg bg-brand-600 hover:bg-brand-500 text-white flex items-center justify-center shrink-0 shadow-xs transition-all disabled:opacity-50">
                <i class="ri-send-plane-2-fill text-xs"></i>
            </button>
        </form>

    </div>

    {{-- Floating Trigger Pill Button --}}
    <button type="button" id="ownerAiTriggerBtn" onclick="toggleOwnerAiWidget(true)" class="group flex items-center gap-2 pl-2 pr-3.5 py-1.5 rounded-xl bg-light-surface/95 dark:bg-dark-surface/95 backdrop-blur-md text-light-text dark:text-dark-text border border-light-border dark:border-dark-border-strong hover:border-brand-500/60 shadow-lg dark:shadow-[0_8px_24px_rgba(0,0,0,0.45)] hover:-translate-y-0.5 active:translate-y-0 transition-all duration-150">
        <span class="w-7 h-7 rounded-lg bg-brand-500/15 text-brand-500 flex items-center justify-center border border-brand-500/20 group-hover:bg-brand-500 group-hover:text-white transition-colors">
            <i class="ri-bar-chart-grouped-line text-sm"></i>
        </span>
        <span class="text-xs font-semibold tracking-tight">Ask Virtual CFO</span>
        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 ml-0.5"></span>
    </button>

</div>

<script>
    // Workspace-isolated storage keys to prevent cross-account leak
    const OWNER_AI_BASE_WS_ID = {{ $defaultCfoWsId }};
    const OWNER_AI_IS_SUPERADMIN = {{ $isSuperAdminCfo ? 'true' : 'false' }};
    const OWNER_AI_SELECTED_WS_KEY = 'owner_ai_selected_ws_v1';

    function getOwnerAiWsId() {
        if (OWNER_AI_IS_SUPERADMIN) {
            const sel = document.getElementById('ownerAiWorkspaceSelect');
            if (sel && sel.value) {
                return Number(sel.value);
            }
        }
        return OWNER_AI_BASE_WS_ID;
    }

    function getOwnerAiStorageKey() {
        return 'owner_ai_chat_history_v2_ws_' + getOwnerAiWsId();
    }

    function getOwnerAiOpenKey() {
        return 'owner_ai_chat_open_ws_' + OWNER_AI_BASE_WS_ID;
    }

    function handleOwnerAiWorkspaceChange(wsId) {
        try {
            localStorage.setItem(OWNER_AI_SELECTED_WS_KEY, String(wsId));
        } catch (e) {}
        loadOwnerAiHistoryForActiveWorkspace();
        renderAllOwnerAiMessages();
    }

    function loadOwnerAiHistoryForActiveWorkspace() {
        try {
            const saved = localStorage.getItem(getOwnerAiStorageKey());
            ownerAiChatMessages = saved ? JSON.parse(saved) : [];
            if (!Array.isArray(ownerAiChatMessages)) ownerAiChatMessages = [];
        } catch (e) {
            ownerAiChatMessages = [];
        }
    }

    // In-memory messages array
    let ownerAiChatMessages = [];

    // Base Welcome Template HTML
    const OWNER_AI_WELCOME_HTML = `
        <div class="flex items-start gap-2.5">
            <div class="w-6 h-6 rounded-md bg-indigo-100 dark:bg-indigo-950/60 text-indigo-600 dark:text-indigo-400 flex items-center justify-center shrink-0 border border-indigo-200 dark:border-indigo-800">
                <i class="ri-robot-2-line text-xs"></i>
            </div>
            <div class="bg-slate-50 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700/60 rounded-xl p-3 text-slate-700 dark:text-slate-200 max-w-[85%] space-y-2">
                <p class="font-medium text-slate-900 dark:text-white">
                    হ্যালো! আমি আপনার ব্যবসার <strong>ভার্চুয়াল সিএফও (Virtual CFO)</strong>।
                </p>
                <p class="text-2xs text-slate-600 dark:text-slate-300 leading-relaxed">
                    আমি আপনার সেলস, স্টক, লাভ ও মার্জিন এবং মোট মেসেজিং কোটা ও ওয়ালেটের রিয়েল-টাইম উপাত্ত জানি। যেকোনো প্রশ্ন করতে পারেন:
                </p>
                
                {{-- Quick Action Chips --}}
                <div class="pt-1 flex flex-wrap gap-1.5" id="ownerAiQuickChips">
                    <button type="button" onclick="askOwnerAiPreset('আমার কয়টা মেসেজ গেছে এবং কত টাকা খরচ হয়েছে?')" class="text-2xs bg-white dark:bg-slate-700 hover:bg-indigo-50 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-600 px-2 py-1 rounded-md transition-all font-medium">
                        💬 মেসেজ ও খরচ কত?
                    </button>
                    <button type="button" onclick="askOwnerAiPreset('আজকের মোট সেলস ও রেভিনিউ কত?')" class="text-2xs bg-white dark:bg-slate-700 hover:bg-indigo-50 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-600 px-2 py-1 rounded-md transition-all">
                        💰 আজকের সেলস
                    </button>
                    <button type="button" onclick="askOwnerAiPreset('কোন প্রোডাক্টটি সবচেয়ে বেশি বিক্রি হচ্ছে?')" class="text-2xs bg-white dark:bg-slate-700 hover:bg-indigo-50 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-600 px-2 py-1 rounded-md transition-all">
                        🔥 টপ সেলিং পণ্য
                    </button>
                    <button type="button" onclick="askOwnerAiPreset('কোন কোন আইটেমের স্টক কম রয়েছে?')" class="text-2xs bg-white dark:bg-slate-700 hover:bg-indigo-50 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-600 px-2 py-1 rounded-md transition-all">
                        ⚠️ লো-স্টক ইনভেন্টরি
                    </button>
                    <button type="button" onclick="askOwnerAiPreset('চলতি মাসের নিট লাভ বা মার্জিন কত?')" class="text-2xs bg-white dark:bg-slate-700 hover:bg-indigo-50 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-600 px-2 py-1 rounded-md transition-all font-medium">
                        📈 লাভ ও মার্জিন
                    </button>
                </div>
            </div>
        </div>
    `;

    // Render all messages into DOM and retain scroll position
    function renderAllOwnerAiMessages() {
        const box = document.getElementById('ownerAiMessages');
        if (!box) return;

        let html = OWNER_AI_WELCOME_HTML;

        for (const msg of ownerAiChatMessages) {
            if (msg.sender === 'user') {
                html += `
                    <div class="flex justify-end animate-in fade-in">
                        <div class="bg-indigo-600 text-white rounded-xl rounded-tr-sm px-3 py-2 max-w-[85%] shadow-sm">
                            <p class="text-xs leading-relaxed whitespace-pre-wrap">${escapeHtml(msg.text)}</p>
                        </div>
                    </div>
                `;
            } else if (msg.sender === 'bot') {
                const cleanedText = String(msg.text || '').replace(/\n*🏢\s*\*?(?:ওয়ার্কস্পেস|ওয়ার্কস্পেস)\s*:[^\n]*\*?\s*$/gimu, '').trim();
                const formatted = formatSimpleMarkdown(cleanedText);
                const wsBadge = msg.workspaceName ? `<span class="text-3xs text-brand-500/80 font-medium">🏢 ${escapeHtml(msg.workspaceName)}</span>` : '';
                const timeBadge = msg.execTime ? `<span class="text-3xs text-slate-400 font-mono">⚡ ${msg.execTime}</span>` : '';
                html += `
                    <div class="flex items-start gap-2.5 animate-in fade-in">
                        <div class="w-6 h-6 rounded-md bg-indigo-100 dark:bg-indigo-950/60 text-indigo-600 dark:text-indigo-400 flex items-center justify-center shrink-0 border border-indigo-200 dark:border-indigo-800">
                            <i class="ri-sparkling-fill text-xs"></i>
                        </div>
                        <div class="owner-ai-bot-bubble bg-slate-50 dark:bg-slate-800/80 border border-slate-200 dark:border-slate-700/60 rounded-xl p-3 text-slate-700 dark:text-slate-200 max-w-[85%] min-w-0 break-words space-y-1.5 shadow-sm">
                            <div class="text-xs leading-relaxed break-words min-w-0 w-full">
                                ${formatted}
                            </div>
                            <div class="flex items-center justify-between gap-2 pt-1">
                                ${wsBadge}
                                ${timeBadge}
                            </div>
                        </div>
                    </div>
                `;
            }
        }

        box.innerHTML = html;
        scrollOwnerAiBottom();
    }

    // Load history and open state from localStorage on page load
    function initOwnerAiWidget() {
        if (OWNER_AI_IS_SUPERADMIN) {
            try {
                const savedWs = localStorage.getItem(OWNER_AI_SELECTED_WS_KEY);
                const sel = document.getElementById('ownerAiWorkspaceSelect');
                if (savedWs && sel && Array.from(sel.options).some(o => o.value === savedWs)) {
                    sel.value = savedWs;
                }
            } catch (e) {}
        }

        loadOwnerAiHistoryForActiveWorkspace();
        renderAllOwnerAiMessages();

        try {
            const isInboxView = {{ request()->routeIs('conversations.*') ? 'true' : 'false' }};
            const isOpen = localStorage.getItem(getOwnerAiOpenKey());
            if (isOpen === 'true' && !isInboxView) {
                toggleOwnerAiWidget(true, false);
            }
        } catch (e) {}
    }

    // Persist messages array into localStorage
    function saveOwnerAiChatHistory() {
        try {
            localStorage.setItem(getOwnerAiStorageKey(), JSON.stringify(ownerAiChatMessages));
        } catch (e) {
            console.warn('[VirtualCFO] Failed to save chat history:', e);
        }
    }

    // Toggle widget window visibility with optional state persistence
    function toggleOwnerAiWidget(show, persist = true) {
        const win = document.getElementById('ownerAiWindow');
        const trigger = document.getElementById('ownerAiTriggerBtn');
        if (!win || !trigger) return;

        if (show) {
            win.classList.remove('hidden');
            trigger.classList.add('hidden');
            setTimeout(() => {
                document.getElementById('ownerAiInput')?.focus();
                scrollOwnerAiBottom();
            }, 100);
        } else {
            win.classList.add('hidden');
            trigger.classList.remove('hidden');
        }

        if (persist) {
            try {
                localStorage.setItem(getOwnerAiOpenKey(), show ? 'true' : 'false');
            } catch (e) {}
        }
    }

    function scrollOwnerAiBottom() {
        const box = document.getElementById('ownerAiMessages');
        if (box) {
            box.scrollTop = box.scrollHeight;
        }
    }

    // Clear conversation only on user explicit action
    function clearOwnerAiChat() {
        ownerAiChatMessages = [];
        try {
            localStorage.removeItem(getOwnerAiStorageKey());
        } catch (e) {}
        renderAllOwnerAiMessages();
    }

    function askOwnerAiPreset(text) {
        toggleOwnerAiWidget(true);
        const input = document.getElementById('ownerAiInput');
        if (input) {
            input.value = text;
            submitOwnerAiPrompt(null);
        }
    }

    async function submitOwnerAiPrompt(e) {
        if (e) {
            if (typeof e.preventDefault === 'function') e.preventDefault();
            if (typeof e.stopPropagation === 'function') e.stopPropagation();
        }

        const input = document.getElementById('ownerAiInput');
        const question = input ? input.value.trim() : '';
        if (!question) return;

        const submitBtn = document.getElementById('ownerAiSubmitBtn');
        const indicator = document.getElementById('ownerAiTypingIndicator');

        // Append User Message to State & Persist
        ownerAiChatMessages.push({
            sender: 'user',
            text: question,
            time: new Date().toLocaleTimeString()
        });
        saveOwnerAiChatHistory();
        renderAllOwnerAiMessages();

        input.value = '';
        input.disabled = true;
        if (submitBtn) submitBtn.disabled = true;
        if (indicator) indicator.classList.remove('hidden');
        scrollOwnerAiBottom();

        // Prepare recent conversation history for multi-turn context (up to last 6 non-empty non-error messages, safely capped below server limit)
        const recentHistory = ownerAiChatMessages.slice(0, -1).filter(m => !m.isError && String(m.text || '').trim().length > 0).slice(-6).map(m => ({
            role: m.sender === 'user' ? 'user' : 'assistant',
            text: String(m.text || '').trim().slice(0, 1800)
        }));

        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
            const res = await fetch("{{ route('owner-ai.ask') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token || ''
                },
                body: JSON.stringify({ 
                    question: question,
                    history: recentHistory,
                    workspace_id: OWNER_AI_IS_SUPERADMIN ? getOwnerAiWsId() : undefined
                })
            });

            let data = null;
            try {
                data = await res.json();
            } catch (jsonErr) {}

            if (res.ok && data && data.status === 'success' && data.answer) {
                ownerAiChatMessages.push({
                    sender: 'bot',
                    text: data.answer,
                    workspaceName: data.workspace_name || null,
                    execTime: data.execution_time
                });
                saveOwnerAiChatHistory();
                renderAllOwnerAiMessages();
            } else {
                const errMsg = (data && (data.message || data.answer)) 
                    ? (data.message || data.answer)
                    : (res.status === 419 ? 'সেশন শেষ হয়ে গেছে। অনুগ্রহ করে পেজটি একবার রিলোড করুন।' : 'সার্ভার থেকে উত্তর লোড করা সম্ভব হয়নি (HTTP ' + res.status + ')।');
                ownerAiChatMessages.push({
                    sender: 'bot',
                    text: '⚠️ ' + errMsg,
                    isError: true
                });
                saveOwnerAiChatHistory();
                renderAllOwnerAiMessages();
            }
        } catch (err) {
            console.error('[VirtualCFO] Query execution error:', err);
            ownerAiChatMessages.push({
                sender: 'bot',
                text: 'সার্ভারে যোগাযোগ করা যায়নি। আপনার ইন্টারনেট কানেকশন বা সেশন চেক করুন।',
                isError: true
            });
            saveOwnerAiChatHistory();
            renderAllOwnerAiMessages();
        } finally {
            input.disabled = false;
            if (submitBtn) submitBtn.disabled = false;
            if (indicator) indicator.classList.add('hidden');
            input.focus();
            scrollOwnerAiBottom();
        }
    }

    function formatSimpleMarkdown(text) {
        if (!text) return '';

        const codeBlocks = [];
        let normalized = String(text).replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_, lang, code) {
            const idx = codeBlocks.length;
            codeBlocks.push('<pre class="my-2 p-2.5 rounded-lg bg-slate-900 text-slate-100 text-[11px] font-mono overflow-x-auto"><code>' + escapeHtml(code.trimEnd()) + '</code></pre>');
            return '@@CODEBLOCK_' + idx + '@@';
        });

        const lines = normalized.split(/\r?\n/);
        const out = [];
        let i = 0;

        while (i < lines.length) {
            const line = lines[i];
            const trimmed = line.trim();

            if (/^@@CODEBLOCK_(\d+)@@$/.test(trimmed)) {
                out.push(trimmed);
                i++;
                continue;
            }

            // Markdown table detection: header row + separator row (|---|---|)
            if (trimmed.includes('|') && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/.test(lines[i + 1])) {
                const splitCells = (row) => row.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map(c => formatInlineMarkdown(c.trim()));
                const headers = splitCells(trimmed);
                i += 2;
                let tableHtml = '<div class="cfo-md-table-wrap"><table class="cfo-md-table"><thead><tr>';
                for (const h of headers) {
                    tableHtml += '<th>' + h + '</th>';
                }
                tableHtml += '</tr></thead><tbody>';
                while (i < lines.length && lines[i].trim().includes('|') && lines[i].trim() !== '') {
                    const cells = splitCells(lines[i].trim());
                    tableHtml += '<tr>';
                    for (let c = 0; c < headers.length; c++) {
                        tableHtml += '<td>' + (cells[c] !== undefined ? cells[c] : '') + '</td>';
                    }
                    tableHtml += '</tr>';
                    i++;
                }
                tableHtml += '</tbody></table></div>';
                out.push(tableHtml);
                continue;
            }

            if (/^---+$/.test(trimmed)) {
                out.push('<hr class="my-2 border-slate-200 dark:border-slate-700">');
                i++;
                continue;
            }

            const hMatch = trimmed.match(/^(#{1,4})\s+(.*)$/);
            if (hMatch) {
                const level = hMatch[1].length;
                const cls = level <= 2 ? 'text-xs font-bold text-slate-900 dark:text-white mt-2 mb-1' : 'text-[11px] font-semibold text-slate-800 dark:text-slate-100 mt-1.5 mb-0.5';
                out.push('<div class="' + cls + '">' + formatInlineMarkdown(hMatch[2]) + '</div>');
                i++;
                continue;
            }

            const bulletMatch = trimmed.match(/^[-•]\s+(.*)$/);
            if (bulletMatch) {
                out.push('<div class="pl-3 relative before:content-[\'•\'] before:absolute before:left-0 before:text-indigo-500">' + formatInlineMarkdown(bulletMatch[1]) + '</div>');
                i++;
                continue;
            }

            const numMatch = trimmed.match(/^(\d+)\.\s+(.*)$/);
            if (numMatch) {
                out.push('<div class="pl-1"><span class="font-semibold text-slate-800 dark:text-slate-100">' + numMatch[1] + '.</span> ' + formatInlineMarkdown(numMatch[2]) + '</div>');
                i++;
                continue;
            }

            if (trimmed === '') {
                out.push('<div class="h-1.5"></div>');
            } else {
                out.push('<div>' + formatInlineMarkdown(line) + '</div>');
            }
            i++;
        }

        return out.join('').replace(/@@CODEBLOCK_(\d+)@@/g, function (_, idx) {
            return codeBlocks[Number(idx)] || '';
        });
    }

    function formatInlineMarkdown(raw) {
        let s = escapeHtml(raw);
        s = s.replace(/`([^`]+)`/g, '<code class="px-1 py-0.5 rounded bg-slate-200/80 dark:bg-slate-700 text-[11px] font-mono">$1</code>');
        s = s.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/\*(.*?)\*/g, '<em>$1</em>');
        return s;
    }

    function escapeHtml(string) {
        const entityMap = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        };
        return String(string).replace(/[&<>"']/g, function (s) {
            return entityMap[s];
        });
    }

    // Initialize widget on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initOwnerAiWidget);
    } else {
        initOwnerAiWidget();
    }
</script>
