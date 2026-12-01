<a class="skip" href="#main">К содержимому</a>
<div @class(['workspace-shell', 'mail-workspace' => $page['path'] === '/'])>
    <header class="site-header">
        <a class="brand" href="/" aria-label="mailmm — на главную">mailmm</a>
        <nav class="public-page-nav" aria-label="Основная навигация">
            <a class="text-btn" href="/">Почта</a>
            <a class="text-btn" href="/about">О сервисе</a>
            <a class="text-btn" href="/help">Помощь</a>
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
                <h2>Остались вопросы?</h2>
                <a class="btn neutral-btn" href="https://t.me/skorleep" target="_blank" rel="noopener noreferrer">Написать в Telegram</a>
            </div>
        @elseif ($page['path'] === '/about')
            <div class="about-grid">
                @foreach ($page['sections'] as $section)
                    <section @class(['info-card', 'info-wide' => $loop->last])>
                        <h2>{{ $section['heading'] }}</h2>
                        <p>{{ $section['text'] }}</p>
                        @if ($loop->first)
                            <a class="text-btn" href="/">Открыть почту</a>
                        @endif
                    </section>
                @endforeach
            </div>
        @else
            <noscript>Включите JavaScript, чтобы получить адрес и открыть входящие письма.</noscript>
        @endif
    </main>
</div>
