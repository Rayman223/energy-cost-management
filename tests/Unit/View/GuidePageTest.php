<?php

declare(strict_types=1);

namespace Tests\Unit\View;

use App\View\GuideContent;
use App\View\GuidePage;
use PHPUnit\Framework\TestCase;

/**
 * Rendu des pages de guides (#85). Ces pages existent pour être indexées : le
 * test vérifie donc autant leur contenu que leurs métadonnées.
 */
final class GuidePageTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server = [];

    protected function setUp(): void
    {
        $this->server           = $_SERVER;
        $_SERVER['SCRIPT_NAME'] = '/index.php';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        unset($_GET['lang']);
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return [
            'seo'  => ['base_url' => 'https://energy-cost.eu'],
            'i18n' => ['default_locale' => 'fr', 'available' => ['fr', 'en', 'nl', 'de']],
        ];
    }

    public function testEveryGuideRendersInEveryLocale(): void
    {
        foreach (GuideContent::SLUGS as $slug) {
            foreach (['fr', 'en', 'nl', 'de'] as $locale) {
                $_GET['lang'] = $locale;
                $html         = GuidePage::render($this->config(), $slug);

                self::assertNotNull($html, "{$slug} ne se rend pas en {$locale}.");
                self::assertStringContainsString('<html lang="' . $locale . '"', $html);

                $guide = GuideContent::load($slug, $locale);
                self::assertNotNull($guide);
                self::assertStringContainsString(htmlspecialchars($guide['title'], ENT_QUOTES), $html);
            }
        }
    }

    public function testAGuideIsIndexableAndSelfCanonical(): void
    {
        $_GET['lang'] = 'fr';
        $html         = (string) GuidePage::render($this->config(), 'kwh-price');

        self::assertStringContainsString('<meta name="robots" content="index, follow">', $html);
        self::assertStringContainsString(
            '<link rel="canonical" href="https://energy-cost.eu/guides/kwh-price?lang=fr">',
            $html,
        );
        // Chaque guide porte sa propre description, pas celle du site.
        $guide = GuideContent::load('kwh-price', 'fr');
        self::assertNotNull($guide);
        self::assertStringContainsString(htmlspecialchars($guide['description'], ENT_QUOTES), $html);
    }

    public function testGuidesLinkToTheCanonicalPathsInTheRenderedLocale(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/energy/index.php';

        foreach (['fr', 'nl', 'en', 'de'] as $locale) {
            $_GET['lang'] = $locale;
            $index = GuidePage::index($this->config());
            self::assertStringContainsString('href="/energy/"', $index);
            self::assertStringNotContainsString('href="/energy/?lang=', $index);
            self::assertStringNotContainsString('href="/energy/stats?lang=', $index);
            foreach (GuideContent::SLUGS as $slug) {
                self::assertStringContainsString('href="/energy/guides/' . $slug . '?lang=' . $locale . '"', $index);
                $html = (string) GuidePage::render($this->config(), $slug);
                self::assertStringContainsString('href="/energy/guides?lang=' . $locale . '"', $html);
                self::assertStringContainsString('href="/energy/stats"', $html);
                self::assertStringContainsString('href="/energy/"', $html);
                self::assertStringNotContainsString('href="/energy/stats?lang=', $html);
                self::assertStringNotContainsString('href="/energy/?lang=', $html);

                foreach (array_diff(GuideContent::SLUGS, [$slug]) as $relatedSlug) {
                    self::assertStringContainsString(
                        'href="/energy/guides/' . $relatedSlug . '?lang=' . $locale . '"',
                        $html,
                    );
                    self::assertStringNotContainsString('href="/energy/guides/' . $relatedSlug . '"', $html);
                }
            }
        }
    }

    public function testOnlyTheKwhGuideRendersTheCalculator(): void
    {
        foreach (['fr', 'nl', 'en', 'de'] as $locale) {
            $_GET['lang'] = $locale;
            $html = (string) GuidePage::render($this->config(), 'kwh-price');

            self::assertStringContainsString('id="kwh-calculator-title"', $html);
            self::assertStringContainsString('href="/login?lang=' . $locale . '"', $html);
            self::assertStringContainsString('kwh-calculator.js', $html);
            self::assertSame(2, substr_count($html, 'aria-describedby="kwh-number-format"'));
            $price = $locale === 'en' || !class_exists(\NumberFormatter::class) ? '0.303' : '0,303';
            self::assertMatchesRegularExpression('/3500 kWh = [^<]*' . preg_quote($price, '/') . '/', $html);
            self::assertStringNotContainsString('{total}', $html);

            foreach (['meter-reading', 'fixed-vs-dynamic'] as $slug) {
                $otherGuide = (string) GuidePage::render($this->config(), $slug);
                self::assertStringNotContainsString('id="kwh-calculator"', $otherGuide);
                self::assertStringNotContainsString('kwh-calculator.js', $otherGuide);
            }
        }
    }

    public function testAdScriptsAreKeptOutOfTheCalculatorDocument(): void
    {
        $config = $this->config();
        $config['adsense'] = ['enabled' => true, 'client_id' => 'ca-pub-1234567890123456'];

        self::assertStringNotContainsString('adsbygoogle.js', (string) GuidePage::render($config, 'kwh-price'));
        self::assertStringContainsString('adsbygoogle.js', (string) GuidePage::render($config, 'meter-reading'));
        self::assertStringContainsString('adsbygoogle.js', GuidePage::index($config));
    }

    public function testUnknownSlugRendersNothing(): void
    {
        self::assertNull(GuidePage::render($this->config(), 'inconnu'));
    }

    public function testTheIndexListsEveryGuide(): void
    {
        $html = GuidePage::index($this->config());

        foreach (GuideContent::SLUGS as $slug) {
            self::assertStringContainsString('href="/guides/' . $slug . '?lang=fr"', $html);
        }
        self::assertStringContainsString(
            '<link rel="canonical" href="https://energy-cost.eu/guides?lang=fr">',
            $html,
        );
    }

    public function testContentIsEscapedNotInjected(): void
    {
        $html = (string) GuidePage::render($this->config(), 'kwh-price');

        // Le contenu est du texte : aucune balise ne doit en sortir. Les
        // apostrophes françaises sont un bon marqueur d'échappement effectif.
        self::assertStringContainsString('&#039;', $html);
        self::assertStringNotContainsString('<script>alert', $html);
    }
}
