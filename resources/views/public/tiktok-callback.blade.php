@extends('layouts.public')

@section('title', 'TikTok Integration Callback — Entrepreneurs Automation')
@section('meta_description', 'TikTok OAuth callback handler for Entrepreneurs Automation workspace channel authorization.')

@section('content')
<div class="py-24">
    <div class="max-w-xl mx-auto px-4 sm:px-6 text-center space-y-6">
        <div class="w-14 h-14 mx-auto rounded-2xl {{ $status === 'error' ? 'bg-rose-500/10 text-rose-500' : 'bg-pink-500/10 text-pink-500' }} flex items-center justify-center text-2xl">
            <i class="{{ $status === 'error' ? 'ri-error-warning-line' : 'ri-tiktok-fill' }}"></i>
        </div>

        @if ($status === 'error')
            <div class="space-y-2">
                <h1 class="text-2xl font-bold text-light-text dark:text-dark-text">TikTok Authorization Failed</h1>
                <p class="text-sm text-light-muted dark:text-dark-muted">{{ $errorMessage }}</p>
                @if (!empty($errorCode))
                    <div class="inline-block px-3 py-1 rounded-lg bg-light-surface dark:bg-dark-surface border border-light-border dark:border-dark-border text-xs font-mono text-light-muted dark:text-dark-muted">
                        Error Code: {{ $errorCode }}
                    </div>
                @endif
            </div>
        @else
            <div class="space-y-2">
                <h1 class="text-2xl font-bold text-light-text dark:text-dark-text">TikTok OAuth Callback Endpoint</h1>
                <p class="text-sm text-light-muted dark:text-dark-muted">
                    This endpoint handles TikTok OAuth authorization callbacks (`code` &amp; `state` validation and token exchange) when initiated from a merchant workspace.
                </p>
            </div>
        @endif

        <div class="pt-2 flex flex-wrap items-center justify-center gap-3">
            @auth
                <a href="{{ route('channels.index') }}" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg bg-brand-600 hover:bg-brand-500 text-white text-xs font-semibold">
                    <span>Return to Channels</span>
                    <i class="ri-arrow-right-line"></i>
                </a>
            @else
                <a href="{{ route('login') }}" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg bg-brand-600 hover:bg-brand-500 text-white text-xs font-semibold">
                    <span>Sign In to Workspace</span>
                    <i class="ri-arrow-right-line"></i>
                </a>
                <a href="{{ route('integrations') }}" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg border border-light-border dark:border-dark-border text-xs font-semibold text-light-text dark:text-dark-text">
                    <span>View Integrations</span>
                </a>
            @endauth
        </div>
    </div>
</div>
@endsection
