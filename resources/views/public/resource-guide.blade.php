@extends('layouts.public')

@section('title', ($guide['title'] ?? 'Technical Guide') . ' — Entrepreneurs Automation')
@section('meta_description', $guide['summary'] ?? 'Technical documentation and implementation guide for Entrepreneurs Automation.')

@section('content')
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-16 space-y-12">
        <div>
            <a href="{{ route('resources') }}"
                class="inline-flex items-center gap-1.5 text-xs font-semibold text-brand-500 hover:underline">
                <i class="ri-arrow-left-line"></i>
                <span>{{ __('public.resources.back_to_resources') }}</span>
            </a>
        </div>

        <header class="space-y-4 border-b border-light-border dark:border-dark-border pb-8">
            <div
                class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-mono font-semibold bg-brand-500/10 text-brand-500 border border-brand-500/30">
                <i class="ri-book-open-line"></i>
                <span>{{ $guide['tag'] ?? '' }}</span>
            </div>
            <h1 class="text-2xl sm:text-4xl font-bold tracking-tight text-light-text dark:text-dark-text leading-snug">
                {{ $guide['title'] ?? '' }}
            </h1>
            <p class="text-sm sm:text-base text-light-text-secondary dark:text-dark-text-secondary leading-relaxed">
                {{ $guide['summary'] ?? '' }}
            </p>
        </header>

        <article class="space-y-8">
            @foreach(($guide['sections'] ?? []) as $section)
                <section class="p-6 rounded-2xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface space-y-3">
                    <h2 class="text-lg font-bold text-light-text dark:text-dark-text">
                        {{ $section['heading'] ?? '' }}
                    </h2>
                    <p class="text-sm text-light-text-secondary dark:text-dark-text-secondary leading-relaxed">
                        {{ $section['body'] ?? '' }}
                    </p>
                    @if(! empty($section['bullets']) && is_array($section['bullets']))
                        <ul class="list-disc pl-5 space-y-1.5 text-xs sm:text-sm text-light-muted dark:text-dark-muted">
                            @foreach($section['bullets'] as $bullet)
                                <li>{{ $bullet }}</li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endforeach

            @if($slug === 'storefront-web-widget-embed')
                <div class="p-6 rounded-2xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface space-y-3">
                    <div class="text-xs font-bold text-light-text dark:text-dark-text">
                        {{ __('public.resources.snippet_title') }}
                    </div>
                    <div class="p-4 rounded-xl bg-dark-canvas border border-dark-border text-2xs font-mono text-slate-300 space-y-2 overflow-x-auto">
                        <div class="text-light-muted dark:text-dark-muted">{{ __('public.resources.snippet_comment') }}</div>
                        <div class="text-sky-400">&lt;<span class="text-rose-400">script</span> <span class="text-amber-400">src</span>=<span class="text-emerald-400">"{{ url('/widget/chat.js') }}"</span> <span class="text-amber-400">data-endpoint</span>=<span class="text-emerald-400">"{{ url('/widget/chat') }}"</span> <span class="text-amber-400">data-account-id</span>=<span class="text-emerald-400">"YOUR_TENANT_KEY"</span> <span class="text-amber-400">async</span>&gt;&lt;/<span class="text-rose-400">script</span>&gt;</div>
                    </div>
                </div>
            @endif
        </article>

        <div class="pt-8 border-t border-light-border dark:border-dark-border space-y-4">
            <h3 class="text-sm font-bold text-light-text dark:text-dark-text">
                {{ __('public.resources.more_guides') }}
            </h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                @foreach($guides as $item)
                    @if($item['slug'] !== $slug)
                        <a href="{{ route('resources.show', $item['slug']) }}"
                            class="p-4 rounded-xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface hover:border-brand-500/40 transition-colors space-y-1 block">
                            <div class="text-3xs font-mono text-brand-500 font-semibold">{{ $item['tag'] }}</div>
                            <div class="text-xs font-bold text-light-text dark:text-dark-text">{{ $item['title'] }}</div>
                        </a>
                    @endif
                @endforeach
            </div>
        </div>
    </div>
@endsection
