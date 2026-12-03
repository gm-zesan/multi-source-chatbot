@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}" class="flex flex-col gap-2 text-2xs">
        <div class="flex items-center justify-between text-3xs text-light-muted dark:text-dark-muted px-0.5">
            <span>
                Showing <span class="font-semibold text-light-text dark:text-dark-text">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }}</span>
                of <span class="font-semibold text-light-text dark:text-dark-text">{{ $paginator->total() }}</span>
            </span>
            <span class="font-mono">Page {{ $paginator->currentPage() }}/{{ $paginator->lastPage() }}</span>
        </div>

        <div class="flex items-center justify-between gap-1">
            {{-- Previous Button --}}
            @if ($paginator->onFirstPage())
                <span aria-disabled="true" aria-label="{{ __('pagination.previous') }}"
                    class="inline-flex items-center justify-center px-2 py-1 rounded-md border border-light-border dark:border-dark-border bg-light-canvas/40 dark:bg-dark-canvas/40 text-light-muted/50 dark:text-dark-muted/50 cursor-not-allowed select-none">
                    <i class="ri-arrow-left-s-line text-xs"></i>
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="{{ __('pagination.previous') }}"
                    class="inline-flex items-center justify-center px-2 py-1 rounded-md border border-light-border dark:border-dark-border bg-light-canvas dark:bg-dark-canvas text-light-text dark:text-dark-text hover:border-brand-500/50 hover:text-brand-500 transition-colors">
                    <i class="ri-arrow-left-s-line text-xs"></i>
                </a>
            @endif

            {{-- Compact Page Numbers with Ellipsis (...) --}}
            @php
                $current = $paginator->currentPage();
                $last = $paginator->lastPage();
                $displayPages = [];

                if ($last <= 4) {
                    $displayPages = range(1, $last);
                } else {
                    $pages = [1, $current, $last];
                    if ($current <= 2) {
                        $pages[] = 2;
                    }
                    if ($current >= $last - 1) {
                        $pages[] = $last - 1;
                    }
                    $pages = array_values(array_unique(array_filter($pages, fn ($p) => $p >= 1 && $p <= $last)));
                    sort($pages);

                    $prev = null;
                    foreach ($pages as $p) {
                        if ($prev !== null && ($p - $prev) > 1) {
                            $displayPages[] = '...';
                        }
                        $displayPages[] = $p;
                        $prev = $p;
                    }
                }
            @endphp

            <div class="flex items-center justify-center gap-1 flex-1 min-w-0">
                @foreach ($displayPages as $item)
                    @if ($item === '...')
                        <span class="px-1 text-light-muted dark:text-dark-muted select-none">...</span>
                    @elseif ($item === $current)
                        <span aria-current="page"
                            class="inline-flex items-center justify-center min-w-[24px] h-6 px-1.5 rounded-md bg-brand-500 text-white font-semibold border border-brand-500 shadow-xs font-mono">
                            {{ $item }}
                        </span>
                    @else
                        <a href="{{ $paginator->url($item) }}" aria-label="{{ __('Go to page :page', ['page' => $item]) }}"
                            class="inline-flex items-center justify-center min-w-[24px] h-6 px-1.5 rounded-md border border-light-border dark:border-dark-border bg-light-canvas dark:bg-dark-canvas text-light-muted dark:text-dark-muted hover:text-light-text dark:hover:text-dark-text hover:border-brand-500/50 transition-colors font-mono">
                            {{ $item }}
                        </a>
                    @endif
                @endforeach
            </div>

            {{-- Next Button --}}
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="{{ __('pagination.next') }}"
                    class="inline-flex items-center justify-center px-2 py-1 rounded-md border border-light-border dark:border-dark-border bg-light-canvas dark:bg-dark-canvas text-light-text dark:text-dark-text hover:border-brand-500/50 hover:text-brand-500 transition-colors">
                    <i class="ri-arrow-right-s-line text-xs"></i>
                </a>
            @else
                <span aria-disabled="true" aria-label="{{ __('pagination.next') }}"
                    class="inline-flex items-center justify-center px-2 py-1 rounded-md border border-light-border dark:border-dark-border bg-light-canvas/40 dark:bg-dark-canvas/40 text-light-muted/50 dark:text-dark-muted/50 cursor-not-allowed select-none">
                    <i class="ri-arrow-right-s-line text-xs"></i>
                </span>
            @endif
        </div>
    </nav>
@endif
