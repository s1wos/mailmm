<a class="skip" href="#main">{{ $ui['skip'] }}</a>
<div @class(['workspace-shell', 'mail-workspace' => $page['path'] === '/'])>
    <header class="site-header">
        <a class="brand" href="/" aria-label="{{ $ui['home'] }}">mailmm</a>
        <nav class="public-page-nav" aria-label="{{ $ui['navigation'] }}">
            <a class="text-btn" href="/">{{ $ui['mail'] }}</a>
            <a class="text-btn" href="/about">{{ $ui['about'] }}</a>
            <a class="text-btn" href="/help">{{ $ui['help'] }}</a>
        </nav>
    </header>
    <main id="main" class="workspace-main" tabindex="-1">
        <header class="page-heading">
            <div><h1>{{ $page['heading'] }}</h1><p>{{ $page['intro'] }}</p></div>
        </header>
        @if ($page['path'] === '/help')
            <div class="faq">
                @foreach ($page['sections'] as $section)
                    <details>
                        <summary>
                            {{ $section['heading'] }}
                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
                        </summary>
                        <p>{{ $section['text'] }}</p>
                    </details>
                @endforeach
            </div>
            <div class="support">
                <h2>{{ $ui['support'] }}</h2>
                <a class="btn neutral-btn" href="https://t.me/skorleep" target="_blank" rel="noopener noreferrer">{{ $ui['contact'] }}</a>
            </div>
        @elseif ($page['path'] === '/about')
            <div class="about-grid">
                @foreach ($page['sections'] as $section)
                    <section @class(['info-card', 'info-wide' => $loop->last])>
                        <h2>{{ $section['heading'] }}</h2>
                        <p>{{ $section['text'] }}</p>
                        @if ($loop->first)
                            <a class="text-btn" href="/">{{ $ui['openMail'] }}</a>
                        @endif
                    </section>
                @endforeach
            </div>
        @else
            <noscript>{{ $ui['noscript'] }}</noscript>
        @endif
    </main>
</div>
