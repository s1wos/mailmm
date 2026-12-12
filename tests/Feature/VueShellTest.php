<?php

namespace Tests\Feature;

use Illuminate\Foundation\Vite;
use Tests\TestCase;

class VueShellTest extends TestCase
{
    public function test_public_language_cookie_selects_the_initial_html_without_affecting_the_panel(): void
    {
        $this->withoutVite();
        $this->withUnencryptedCookie('mailmm_locale', 'en');
        foreach (['/' => '24 hours', '/help' => 'How do I receive an email?', '/about' => '365 days'] as $path => $text) {
            $this->get($path)->assertOk()->assertSee('<html lang="en"', false)
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertSeeText($text)->assertSeeText('About')->assertSeeText('Help')
                ->assertDontSee('Временная почта')->assertDontSee('Помощь');
        }
        $this->get('/admin/login')->assertOk()->assertSee('<html lang="ru"', false)->assertSeeText('Панель');
        $this->withUnencryptedCookie('mailmm_locale', 'xx')->get('/help')->assertOk()
            ->assertSee('<html lang="ru"', false)->assertSeeText('Как получить письмо?');
    }

    public function test_public_pages_and_panel_login_boot_the_same_application(): void
    {
        $this->withoutVite();
        foreach (['/', '/about', '/help', '/admin/login'] as $path) {
            $response = $this->get($path)->assertOk()->assertSee('<div id="app">', false)
                ->assertSee('name="reverb-key"', false)->assertSee('name="csrf-token"', false);
            $response->assertSee('name="robots" content="'.($path === '/admin/login' ? 'noindex' : 'index,follow').'"', false);
            $document = new \DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $assets = (new \DOMXPath($document))->query('//link[@id="panel-css" and @href]');
            $this->assertCount($path === '/admin/login' ? 1 : 0, $assets, $path);
        }
    }

    public function test_each_public_page_has_its_own_searchable_html_before_javascript(): void
    {
        $this->withoutVite();
        config(['app.url' => 'https://canonical.example.test/']);
        $titles = $descriptions = [];
        foreach (['/' => '24 часа', '/about' => '365 дней', '/help' => 'Как получить письмо?'] as $path => $text) {
            $response = $this->get($path.'?utm_source=test')->assertOk();
            $document = new \DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $dom = new \DOMXPath($document);
            $this->assertSame(1, $dom->query('//main//h1')->length);
            $this->assertStringContainsString($text, $dom->evaluate('string(//main)'));
            foreach (['/', '/about', '/help'] as $href) {
                $this->assertGreaterThan(0, $dom->query("//a[@href='$href']")->length);
            }
            $this->assertSame('https://canonical.example.test'.$path, $dom->evaluate('string(//link[@rel="canonical"]/@href)'));
            $titles[] = $dom->evaluate('string(//title)');
            $descriptions[] = $dom->evaluate('string(//meta[@name="description"]/@content)');
        }
        foreach ([$titles, $descriptions] as $values) {
            $this->assertCount(3, array_unique(array_filter($values)));
        }

        $this->get('/admin/login')->assertOk()->assertDontSee('rel="canonical"', false)
            ->assertDontSee('name="description"', false)->assertDontSee('<main', false);
    }

    public function test_robots_points_to_a_sitemap_with_only_the_three_canonical_public_urls(): void
    {
        config(['app.url' => 'https://canonical.example.test/']);
        $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSeeText('User-agent: *')->assertSeeText('Sitemap: https://canonical.example.test/sitemap.xml');
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getDocNamespaces()['']);
        $urls = [];
        foreach ($xml->url as $url) {
            $urls[] = (string) $url->loc;
        }
        $this->assertEqualsCanonicalizing([
            'https://canonical.example.test/', 'https://canonical.example.test/about', 'https://canonical.example.test/help',
        ], $urls);
    }

    public function test_the_dev_shell_loads_vite_and_the_runtime_reverb_key(): void
    {
        $hotFile = tempnam(sys_get_temp_dir(), 'mailmm-vite-');
        try {
            file_put_contents($hotFile, 'http://127.0.0.1:5173');
            app(Vite::class)->useHotFile($hotFile);
            config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'browser-test-key']);
            $this->get('/')->assertOk()
                ->assertSee('http://127.0.0.1:5173/@vite/client', false)
                ->assertSee('http://127.0.0.1:5173/resources/js/app.ts', false)
                ->assertSee('http://127.0.0.1:5173/resources/css/app.css', false)
                ->assertSee('data-href="http://127.0.0.1:5173/resources/css/panel.css"', false)
                ->assertSee('name="reverb-key" content="browser-test-key"', false);
        } finally {
            unlink($hotFile);
        }
    }
}
