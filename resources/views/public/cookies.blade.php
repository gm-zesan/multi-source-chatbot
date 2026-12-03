@extends('layouts.public')

@section('title', __('public.cookies.page_title'))
@section('meta_description', __('public.cookies.meta_desc'))

@section('content')
<div class="py-20 lg:py-28">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
        {{-- Language Bar for Reviewers & Users --}}
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3 p-3 rounded-xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface text-xs">
            <span class="text-light-muted dark:text-dark-muted">
                {{ app()->getLocale() === 'bn' ? 'This page is available in both English and Bengali. English version is included below.' : 'Available in English and বাংলা.' }}
            </span>
            <div class="flex items-center gap-2 font-mono">
                @if (app()->getLocale() === 'bn')
                    <a href="#english-version" class="px-2.5 py-1 rounded-lg bg-brand-500/10 text-brand-500 font-semibold hover:bg-brand-500/20">Jump to English</a>
                @endif
                <a href="{{ route('locale.switch', 'en') }}" class="px-2.5 py-1 rounded-lg {{ app()->getLocale() === 'en' ? 'bg-brand-600 text-white font-bold' : 'border border-light-border dark:border-dark-border text-light-text dark:text-dark-text' }}">English</a>
                <a href="{{ route('locale.switch', 'bn') }}" class="px-2.5 py-1 rounded-lg {{ app()->getLocale() === 'bn' ? 'bg-brand-600 text-white font-bold' : 'border border-light-border dark:border-dark-border text-light-text dark:text-dark-text' }}">বাংলা</a>
            </div>
        </div>

        {{-- Header --}}
        <div class="border-b border-light-border dark:border-dark-border pb-10 mb-12">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-semibold bg-sky-500/10 text-sky-600 dark:text-sky-400 border border-sky-500/20 mb-4">
                <i class="ri-cookie-line"></i> {{ __('public.cookies.badge') }}
            </div>
            <h1 class="text-3xl sm:text-4xl font-extrabold tracking-tight leading-[1.45] sm:leading-[1.36] md:leading-[1.32] lg:leading-[1.28] text-light-text dark:text-dark-text mb-3">
                {!! __('public.cookies.title') !!}
            </h1>
            <p class="text-sm text-light-muted dark:text-dark-muted">
                {{ __('public.cookies.effective') }}
            </p>
        </div>

        {{-- Primary Locale Content Sections --}}
        <div class="space-y-12 text-sm text-light-muted dark:text-dark-muted leading-relaxed">
            <section class="space-y-4">
                <h2 class="text-xl font-bold text-light-text dark:text-dark-text">{{ __('public.cookies.s1_title') }}</h2>
                <p>{{ __('public.cookies.s1_p1') }}</p>
                <p>{{ __('public.cookies.s1_p2') }}</p>
            </section>

            <section class="space-y-4">
                <h2 class="text-xl font-bold text-light-text dark:text-dark-text">{{ __('public.cookies.s2_title') }}</h2>

                <div class="space-y-4">
                    {{-- Essential --}}
                    <div class="p-5 rounded-xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface">
                        <div class="flex items-center gap-2 mb-2 font-semibold text-light-text dark:text-dark-text">
                            <i class="ri-shield-keyhole-line text-emerald-500 text-sm"></i>
                            <span>{{ __('public.cookies.s2_box1_title') }}</span>
                        </div>
                        <p class="text-xs mb-3">{{ __('public.cookies.s2_box1_desc') }}</p>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs font-mono">
                                <thead>
                                    <tr class="border-b border-light-border dark:border-dark-border text-light-muted dark:text-dark-muted font-sans">
                                        <th class="py-2 pr-3">{{ __('public.cookies.col_identifier') }}</th>
                                        <th class="py-2 pr-3">{{ __('public.cookies.col_type') }}</th>
                                        <th class="py-2 pr-3">{{ __('public.cookies.col_purpose') }}</th>
                                        <th class="py-2">{{ __('public.cookies.col_duration') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-light-border/40 dark:divide-dark-border/40 text-light-text dark:text-dark-text">
                                    <tr>
                                        <td class="py-2 pr-3 whitespace-nowrap text-brand-600 dark:text-brand-400 font-bold">XSRF-TOKEN</td>
                                        <td class="py-2 pr-3 font-sans whitespace-nowrap">{{ __('public.cookies.type_cookie') }}</td>
                                        <td class="py-2 pr-3 font-sans min-w-[180px]">{{ __('public.cookies.xsrf_purpose') }}</td>
                                        <td class="py-2 font-sans whitespace-nowrap">{{ __('public.cookies.dur_120m') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="py-2 pr-3 whitespace-nowrap text-brand-600 dark:text-brand-400 font-bold">laravel-session</td>
                                        <td class="py-2 pr-3 font-sans whitespace-nowrap">{{ __('public.cookies.type_cookie') }}</td>
                                        <td class="py-2 pr-3 font-sans min-w-[180px]">{{ __('public.cookies.session_purpose') }}</td>
                                        <td class="py-2 font-sans whitespace-nowrap">{{ __('public.cookies.dur_120m') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="py-2 pr-3 whitespace-nowrap text-brand-600 dark:text-brand-400 font-bold">app_locale</td>
                                        <td class="py-2 pr-3 font-sans whitespace-nowrap">{{ __('public.cookies.type_cookie') }}</td>
                                        <td class="py-2 pr-3 font-sans min-w-[180px]">{{ __('public.cookies.locale_purpose') }}</td>
                                        <td class="py-2 font-sans whitespace-nowrap">{{ __('public.cookies.dur_persistent') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="py-2 pr-3 whitespace-nowrap text-brand-600 dark:text-brand-400 font-bold">agy_admin_theme</td>
                                        <td class="py-2 pr-3 font-sans whitespace-nowrap">{{ __('public.cookies.type_local_storage') }}</td>
                                        <td class="py-2 pr-3 font-sans min-w-[180px]">{{ __('public.cookies.theme_purpose') }}</td>
                                        <td class="py-2 font-sans whitespace-nowrap">{{ __('public.cookies.dur_persistent') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- Web Chat Widget --}}
                    <div class="p-5 rounded-xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface">
                        <div class="flex items-center gap-2 mb-2 font-semibold text-light-text dark:text-dark-text">
                            <i class="ri-chat-3-line text-sky-500 text-sm"></i>
                            <span>{{ __('public.cookies.s2_box2_title') }}</span>
                        </div>
                        <p class="text-xs mb-2">{{ __('public.cookies.s2_box2_desc') }}</p>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs font-mono">
                                <thead>
                                    <tr class="border-b border-light-border dark:border-dark-border text-light-muted dark:text-dark-muted font-sans">
                                        <th class="py-2 pr-3">{{ __('public.cookies.col_identifier') }}</th>
                                        <th class="py-2 pr-3">{{ __('public.cookies.col_purpose') }}</th>
                                        <th class="py-2">{{ __('public.cookies.col_duration') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-light-border/40 dark:divide-dark-border/40 text-light-text dark:text-dark-text">
                                    <tr>
                                        <td class="py-2 pr-3 whitespace-nowrap text-sky-600 dark:text-sky-400 font-bold">agy_widget_visitor_id</td>
                                        <td class="py-2 pr-3 font-sans min-w-[200px]">{{ __('public.cookies.visitor_id_purpose') }}</td>
                                        <td class="py-2 font-sans whitespace-nowrap">{{ __('public.cookies.dur_24h') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="py-2 pr-3 whitespace-nowrap text-sky-600 dark:text-sky-400 font-bold">agy_widget_visitor_id_ts</td>
                                        <td class="py-2 pr-3 font-sans min-w-[200px]">{{ __('public.cookies.visitor_ts_purpose') }}</td>
                                        <td class="py-2 font-sans whitespace-nowrap">{{ __('public.cookies.dur_24h') }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>

            <section class="space-y-4">
                <h2 class="text-xl font-bold text-light-text dark:text-dark-text">{{ __('public.cookies.s3_title') }}</h2>
                <p>{{ __('public.cookies.s3_p1') }}</p>
            </section>

            <section class="space-y-4">
                <h2 class="text-xl font-bold text-light-text dark:text-dark-text">{{ __('public.cookies.s4_title') }}</h2>
                <p>{{ __('public.cookies.s4_p1') }}</p>
                <ul class="list-disc pl-6 space-y-1 text-xs">
                    <li><strong class="text-light-text dark:text-dark-text">{{ __('public.cookies.s4_chrome') }}</strong></li>
                    <li><strong class="text-light-text dark:text-dark-text">{{ __('public.cookies.s4_firefox') }}</strong></li>
                    <li><strong class="text-light-text dark:text-dark-text">{{ __('public.cookies.s4_safari') }}</strong></li>
                </ul>
                <p class="text-xs text-light-muted dark:text-dark-muted">{{ __('public.cookies.s4_note') }}</p>
            </section>

            <section class="space-y-4">
                <h2 class="text-xl font-bold text-light-text dark:text-dark-text">{{ __('public.cookies.s5_title') }}</h2>
                <p>{{ __('public.cookies.s5_p1') }}</p>
                <div class="p-5 rounded-xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface space-y-1 font-mono text-xs">
                    <p class="font-sans font-bold text-sm text-light-text dark:text-dark-text">{{ __('public.cookies.infra_dept') }}</p>
                    <p class="text-light-muted dark:text-dark-muted break-all">{{ __('public.cookies.infra_email') }}</p>
                </div>
            </section>
        </div>

        {{-- Companion English Version for International & App Reviewers when default locale is bn --}}
        @if (app()->getLocale() !== 'en')
            @php $enCookies = trans('public.cookies', [], 'en'); @endphp
            <div id="english-version" class="mt-20 pt-12 border-t-2 border-light-border dark:border-dark-border space-y-10 text-sm text-light-muted dark:text-dark-muted leading-relaxed">
                <div>
                    <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-semibold bg-brand-500/10 text-brand-500 border border-brand-500/20 mb-3">
                        <i class="ri-global-line"></i> English Version (Official Translation)
                    </div>
                    <h2 class="text-2xl sm:text-3xl font-extrabold text-light-text dark:text-dark-text">{!! $enCookies['title'] !!}</h2>
                    <p class="text-xs text-light-muted dark:text-dark-muted mt-1">{{ $enCookies['effective'] }}</p>
                </div>

                <section class="space-y-3">
                    <h3 class="text-lg font-bold text-light-text dark:text-dark-text">{{ $enCookies['s1_title'] }}</h3>
                    <p>{{ $enCookies['s1_p1'] }}</p>
                    <p>{{ $enCookies['s1_p2'] }}</p>
                </section>

                <section class="space-y-3">
                    <h3 class="text-lg font-bold text-light-text dark:text-dark-text">{{ $enCookies['s2_title'] }}</h3>
                    <p class="font-semibold text-light-text dark:text-dark-text">{{ $enCookies['s2_box1_title'] }}</p>
                    <p class="text-xs">{{ $enCookies['s2_box1_desc'] }}</p>
                    <p class="font-semibold text-light-text dark:text-dark-text pt-2">{{ $enCookies['s2_box2_title'] }}</p>
                    <p class="text-xs">{{ $enCookies['s2_box2_desc'] }}</p>
                </section>

                <section class="space-y-3">
                    <h3 class="text-lg font-bold text-light-text dark:text-dark-text">{{ $enCookies['s3_title'] }}</h3>
                    <p>{{ $enCookies['s3_p1'] }}</p>
                </section>

                <section class="space-y-3">
                    <h3 class="text-lg font-bold text-light-text dark:text-dark-text">{{ $enCookies['s4_title'] }}</h3>
                    <p>{{ $enCookies['s4_p1'] }}</p>
                    <ul class="list-disc pl-6 space-y-1 text-xs">
                        <li>{{ $enCookies['s4_chrome'] }}</li>
                        <li>{{ $enCookies['s4_firefox'] }}</li>
                        <li>{{ $enCookies['s4_safari'] }}</li>
                    </ul>
                    <p class="text-xs">{{ $enCookies['s4_note'] }}</p>
                </section>

                <section class="space-y-3">
                    <h3 class="text-lg font-bold text-light-text dark:text-dark-text">{{ $enCookies['s5_title'] }}</h3>
                    <p>{{ $enCookies['s5_p1'] }}</p>
                    <div class="p-5 rounded-xl border border-light-border dark:border-dark-border bg-light-surface dark:bg-dark-surface space-y-1 font-mono text-xs">
                        <p class="font-sans font-bold text-sm text-light-text dark:text-dark-text">{{ $enCookies['infra_dept'] }}</p>
                        <p class="break-all">{{ $enCookies['infra_email'] }}</p>
                    </div>
                </section>
            </div>
        @endif

        {{-- Footer Link --}}
        <div class="mt-16 pt-8 border-t border-light-border dark:border-dark-border flex items-center justify-between">
            <a href="{{ route('terms') }}" class="text-xs font-semibold text-light-muted dark:text-dark-muted hover:text-light-text dark:hover:text-dark-text inline-flex items-center gap-1">
                <i class="ri-arrow-left-line"></i> {{ __('public.cookies.terms_link') }}
            </a>
            <a href="{{ route('home') }}" class="text-xs font-semibold text-brand-600 dark:text-brand-400 hover:underline">
                {{ __('public.cookies.home_link') }} &rarr;
            </a>
        </div>
    </div>
</div>
@endsection
