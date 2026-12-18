@php
    // Unified entity for both SEO pages ($page) and SEO filters ($filter)
    $entity   = $page ?? $filter ?? null;
    $isPage   = isset($page);
    $isFilter = isset($filter);
    $title    = $entity ? (method_exists($entity, 'seoTitle') ? $entity->seoTitle() : ($entity->meta_title ?: ($entity->name ?? ''))) : '';
    $desc     = $entity ? (method_exists($entity, 'seoDescription') ? $entity->seoDescription() : ($entity->meta_description ?? '')) : '';
    $h1       = $entity ? (method_exists($entity, 'seoH1') ? $entity->seoH1() : ($entity->h1 ?: ($entity->name ?? $entity->title ?? ''))) : '';
    $canonUrl = $canonical ?? ($isPage ? ($page->canonical_url ?: url('/'.$page->slug)) : url()->current());
@endphp

<x-layout.storefront
    :title="$title"
    :description="$desc"
    :canonical="$canonUrl"
>

    @if(isset($seoRobots) && $seoRobots)
        @push('head')
            <meta name="robots" content="{{ $seoRobots }}">
        @endpush
    @endif

    <section class="light-surface">
        <div class="container">

            {{-- Breadcrumbs --}}
            @if(!empty($breadcrumbs))
                <div class="breadcrumbs">
                    <a href="{{ route('home') }}">Главная</a>
                    @foreach($breadcrumbs as $crumb)
                        @if(!$loop->last)
                            / <a href="{{ $crumb['url'] ?? '#' }}">{{ $crumb['name'] }}</a>
                        @else
                            / {{ $crumb['name'] }}
                        @endif
                    @endforeach
                </div>
            @endif

            <h1 class="page-title">{{ $h1 }}</h1>

            {{-- SEO Page content --}}
            @if($isPage)
                @if(!empty($page->content))
                    <div class="seo-page-content prose">
                        {!! \Illuminate\Support\Str::sanitizeHtml(
                            html_entity_decode($page->content, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                        ) !!}
                    </div>
                @endif

                {{-- Related products --}}
                @if(isset($page->products) && $page->products->isNotEmpty())
                    <div class="mt-8">
                        <h2 class="section-title">Товары</h2>
                        <div class="product-grid">
                            @foreach($page->products as $product)
                                <x-product-card :product="$product" />
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Filter pagination --}}
                @if(isset($filterPagination) && $filterPagination && $filterPagination->hasPages())
                    <div class="mt-6">{{ $filterPagination->links() }}</div>
                @endif

            @elseif($isFilter)
                {{-- SEO filter page products --}}
                @if(!empty($products) && $products->isNotEmpty())
                    <div class="product-grid mt-6">
                        @foreach($products as $product)
                            <x-product-card :product="$product" />
                        @endforeach
                    </div>
                    {{ $products->links() }}
                @endif

                @if($filter && $filter->seo_text)
                    <div class="seo-page-content prose mt-8">
                        {!! \Illuminate\Support\Str::sanitizeHtml($filter->seo_text) !!}
                    </div>
                @endif
            @endif

        </div>
    </section>

</x-layout.storefront>
