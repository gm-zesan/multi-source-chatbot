@extends('admin.app')

@section('title', $conversation->customer_name)

@push('custom-style')
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('assets/css/inbox.css') }}" rel="stylesheet">
@endpush

@section('content')
<div class="inbox-container inbox-mode-show w-full h-full overflow-hidden">
    {{-- Left Sidebar --}}
    <div class="inbox-sidebar">
        @include('admin.conversations.partials.sidebar')
    </div>

    {{-- Right Chat Panel --}}
    <div class="inbox-chat-panel flex-1 flex flex-col h-full overflow-hidden">
        @include('admin.conversations.partials.chat-header')
        @include('admin.conversations.partials.ai-intelligence-banner')
        <div id="ai-paused-banner" class="{{ $conversation->isAiPaused() ? '' : 'hidden' }} px-3 sm:px-4 py-1.5 border-b border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300 text-xs flex items-center gap-2 shrink-0">
            <i class="ri-pause-circle-fill text-sm text-amber-500 shrink-0"></i>
            <span><strong>AI Paused:</strong> Human agent takeover is active. Automated AI replies are muted for this thread.</span>
        </div>
        @include('admin.conversations.partials.messages')
        <emoji-picker id="emoji-picker"></emoji-picker>
        @include('admin.conversations.partials.composer')
    </div>
</div>
@endsection

@push('custom-scripts')
    <script type="module" src="https://cdn.jsdelivr.net/npm/emoji-picker-element@^1/index.js"></script>

    <script>
        const emojiBtn = document.getElementById('emoji-btn');
        const emojiPicker = document.getElementById('emoji-picker');
        const messageInput = document.getElementById('message');

        if (messageInput) {
            messageInput.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    const form = this.closest('form');
                    if (form && this.value.trim() !== '') {
                        if (typeof form.requestSubmit === 'function') {
                            form.requestSubmit();
                        } else {
                            form.submit();
                        }
                    }
                }
            });
        }

        if (emojiBtn && emojiPicker && messageInput) {
            emojiBtn.addEventListener('click', () => {
                emojiPicker.style.display = emojiPicker.style.display === 'block' ? 'none' : 'block';
            });

            emojiPicker.addEventListener('emoji-click', event => {
                messageInput.value += event.detail.unicode;
                messageInput.dispatchEvent(new Event('input'));
            });

            document.addEventListener('click', (event) => {
                if (
                    !emojiPicker.contains(event.target) &&
                    !emojiBtn.contains(event.target)
                ) {
                    emojiPicker.style.display = 'none';
                }
            });
        }
    </script>

    <script>
        document.querySelectorAll('textarea').forEach(function(el){
            el.addEventListener('input',function(){
                this.style.height='auto';
                this.style.height=this.scrollHeight+'px';
            });
        });

        const toggleAiForm = document.getElementById('toggle-ai-form');
        const toggleAiBtn = document.getElementById('toggle-ai-btn');
        const aiPausedBanner = document.getElementById('ai-paused-banner');
        if (toggleAiForm && toggleAiBtn) {
            toggleAiForm.addEventListener('submit', async function (e) {
                e.preventDefault();
                if (toggleAiBtn.disabled) return;
                toggleAiBtn.disabled = true;
                toggleAiBtn.classList.add('opacity-70', 'cursor-wait');
                const previousHtml = toggleAiBtn.innerHTML;
                toggleAiBtn.innerHTML = '<i class="ri-loader-4-line animate-spin text-xs"></i><span>Updating...</span>';

                try {
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    const res = await fetch(toggleAiForm.action, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                        },
                        body: new FormData(toggleAiForm),
                    });

                    if (!res.ok) {
                        toggleAiBtn.innerHTML = previousHtml;
                        toggleAiForm.submit();
                        return;
                    }

                    const data = await res.json();
                    const paused = Boolean(data.is_ai_paused);
                    toggleAiBtn.dataset.aiPaused = paused ? 'true' : 'false';
                    if (aiPausedBanner) {
                        aiPausedBanner.classList.toggle('hidden', !paused);
                    }

                    if (paused) {
                        toggleAiBtn.className = 'app-btn !h-7 !px-2.5 !text-2xs whitespace-nowrap !bg-amber-500 hover:!bg-amber-600 !text-white flex items-center gap-1 shadow-xs';
                        toggleAiBtn.title = 'Resume automated AI responses for this conversation';
                        toggleAiBtn.innerHTML = '<i class="ri-play-circle-line text-xs"></i><span>AI Paused (Resume)</span>';
                    } else {
                        toggleAiBtn.className = 'app-btn app-btn-secondary !h-7 !px-2.5 !text-2xs whitespace-nowrap flex items-center gap-1 hover:!border-amber-500 hover:!text-amber-500';
                        toggleAiBtn.title = 'Takeover chat and pause AI auto-replies';
                        toggleAiBtn.innerHTML = '<i class="ri-pause-circle-line text-xs text-amber-500"></i><span>Pause AI</span>';
                    }

                    if (data.message && window.toast && typeof window.toast.success === 'function') {
                        window.toast.success(data.message);
                    }
                } catch (err) {
                    toggleAiBtn.innerHTML = previousHtml;
                    toggleAiForm.submit();
                } finally {
                    toggleAiBtn.disabled = false;
                    toggleAiBtn.classList.remove('opacity-70', 'cursor-wait');
                }
            });
        }
    </script>
@endpush
