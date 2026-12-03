<div class="chat-header flex flex-wrap lg:flex-nowrap items-center justify-between px-3 sm:px-4 py-2 border-b border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface min-h-[56px] gap-2 shrink-0">
    <div class="flex items-center gap-2 min-w-0 w-full lg:w-auto lg:flex-1">
        <a href="{{ route('conversations.index', request()->except('page')) }}"
           class="lg:hidden inline-flex items-center justify-center w-7 h-7 rounded-md border border-light-border dark:border-dark-border bg-light-canvas dark:bg-dark-canvas text-light-text-secondary dark:text-dark-text-secondary hover:text-light-text dark:hover:text-dark-text shrink-0 transition-colors"
           title="Back to conversations"
           aria-label="Back to conversations">
            <i class="ri-arrow-left-line text-sm"></i>
        </a>
        <div class="w-7 h-7 sm:w-8 sm:h-8 rounded-full shrink-0 flex items-center justify-center font-bold text-xs bg-brand-500/15 text-brand-500 overflow-hidden">
            @if($conversation->customer_avatar)
                <img src="{{ $conversation->customer_avatar }}" alt="{{ $conversation->customer_name }}" class="w-full h-full object-cover rounded-full">
            @else
                {{ strtoupper(substr($conversation->customer_name ?? 'U',0,1)) }}
            @endif
        </div>

        @php
            $channelSlug = $conversation->channelAccount?->channel?->slug ?? '';
            $wsId = (int) ($conversation->channelAccount?->workspace_id ?: 1);
            $quota = \App\Models\WorkspaceUsageQuota::currentForWorkspace($wsId);
            $isWaExhausted = ($channelSlug === 'whatsapp') && $quota->isWhatsAppQuotaExhausted();
            $isFbExpired = ($channelSlug === 'facebook') && optional($conversation->last_message_at)->lt(\Carbon\Carbon::now()->subHours(24));
        @endphp
        <div class="flex items-center gap-2 min-w-0 flex-1 whitespace-nowrap overflow-hidden">
            <h5 class="text-xs font-semibold text-light-text dark:text-dark-text truncate mb-0 max-w-[160px]">{{ $conversation->customer_name ?? 'Anonymous Visitor' }}</h5>
            <span class="app-badge app-badge-secondary !text-2xs shrink-0 inline-flex items-center gap-1">
                <i class="{{ \App\Support\ChannelIcon::icon($channelSlug ?: 'default') }}" style="color:{{ \App\Support\ChannelIcon::color($channelSlug ?: 'default') }}"></i>
                <span>{{ ucfirst($conversation->channelAccount?->channel?->name ?? 'Channel') }}</span>
            </span>
            @if($conversation->assignedTo)
                <span class="hidden sm:inline-flex text-2xs text-brand-500 items-center gap-1 truncate max-w-[120px]"><i class="ri-user-follow-line"></i>{{ $conversation->assignedTo->name }}</span>
            @endif
            @if($isWaExhausted)
                <span class="app-badge app-badge-danger !text-2xs shrink-0 inline-flex items-center gap-1 font-mono" title="WhatsApp 1,000 free quota exhausted">
                    <i class="ri-shield-alert-fill"></i> Free Quota Exhausted
                </span>
            @elseif($isFbExpired)
                <span class="app-badge app-badge-warning !text-2xs shrink-0 inline-flex items-center gap-1 font-mono" title="Messenger 24-hour free service window expired">
                    <i class="ri-time-line"></i> 24h Window Expired
                </span>
            @endif
        </div>
    </div>

    <div class="w-full lg:w-auto flex items-center gap-1.5 lg:shrink-0">
        {{-- Agent Assignment Selector --}}
        <form action="{{ route('conversations.assign', $conversation->id) }}" method="POST" class="inline-flex items-center flex-1 min-w-0 lg:flex-none">
            @csrf
            <select name="assigned_to_user_id" class="app-select !h-7 !min-h-0 !py-0 !px-1.5 !text-2xs !bg-light-canvas dark:!bg-dark-canvas !border-light-border dark:!border-dark-border !text-light-text dark:!text-dark-text w-full min-w-0 lg:w-auto lg:max-w-[110px]" onchange="this.form.submit()" title="Assign conversation to agent">
                <option value="">Unassigned</option>
                @if(isset($teamMembers))
                    @foreach($teamMembers as $member)
                        <option value="{{ $member->id }}" {{ $conversation->assigned_to_user_id == $member->id ? 'selected' : '' }}>
                            {{ $member->name }}
                        </option>
                    @endforeach
                @endif
            </select>
        </form>

        {{-- Status & Priority Selector --}}
        <form action="{{ route('conversations.update-status', $conversation->id) }}" method="POST" class="inline-flex items-center gap-1.5 flex-[2] min-w-0 lg:flex-none">
            @csrf
            <select name="status" class="app-select !h-7 !min-h-0 !py-0 !px-1.5 !text-2xs !bg-light-canvas dark:!bg-dark-canvas !border-light-border dark:!border-dark-border !text-light-text dark:!text-dark-text w-full min-w-0 flex-1 lg:w-auto lg:flex-none lg:max-w-[95px]" onchange="this.form.submit()" title="Change Ticket Status">
                <option value="open" {{ $conversation->status === 'open' ? 'selected' : '' }}>Open</option>
                <option value="in_progress" {{ $conversation->status === 'in_progress' ? 'selected' : '' }}>In Progress</option>
                <option value="resolved" {{ $conversation->status === 'resolved' ? 'selected' : '' }}>Resolved</option>
                <option value="closed" {{ $conversation->status === 'closed' ? 'selected' : '' }}>Closed</option>
            </select>
            <select name="priority" class="app-select !h-7 !min-h-0 !py-0 !px-1.5 !text-2xs !bg-light-canvas dark:!bg-dark-canvas !border-light-border dark:!border-dark-border !text-light-text dark:!text-dark-text w-full min-w-0 flex-1 lg:w-auto lg:flex-none lg:max-w-[85px]" onchange="this.form.submit()" title="Change Ticket Priority">
                <option value="low" {{ ($conversation->priority ?? 'normal') === 'low' ? 'selected' : '' }}>Low</option>
                <option value="normal" {{ ($conversation->priority ?? 'normal') === 'normal' ? 'selected' : '' }}>Normal</option>
                <option value="high" {{ ($conversation->priority ?? 'normal') === 'high' ? 'selected' : '' }}>High</option>
                <option value="urgent" {{ ($conversation->priority ?? 'normal') === 'urgent' ? 'selected' : '' }}>Urgent</option>
            </select>
        </form>

        {{-- AI Takeover / Pause Toggle Button --}}
        <form id="toggle-ai-form" action="{{ route('conversations.toggle-ai', $conversation->id) }}" method="POST" class="inline shrink-0">
            @csrf
            @if($conversation->isAiPaused())
                <button id="toggle-ai-btn" type="submit" data-ai-paused="true" class="app-btn !h-7 !px-2.5 !text-2xs whitespace-nowrap !bg-amber-500 hover:!bg-amber-600 !text-white flex items-center gap-1 shadow-xs" title="Resume automated AI responses for this conversation">
                    <i class="ri-play-circle-line text-xs"></i>
                    <span class="hidden md:inline">AI Paused (Resume)</span>
                    <span class="md:hidden">Resume AI</span>
                </button>
            @else
                <button id="toggle-ai-btn" type="submit" data-ai-paused="false" class="app-btn app-btn-secondary !h-7 !px-2.5 !text-2xs whitespace-nowrap flex items-center gap-1 hover:!border-amber-500 hover:!text-amber-500" title="Takeover chat and pause AI auto-replies">
                    <i class="ri-pause-circle-line text-xs text-amber-500"></i>
                    <span class="hidden md:inline">Pause AI</span>
                    <span class="md:hidden">Pause</span>
                </button>
            @endif
        </form>
    </div>
</div>
