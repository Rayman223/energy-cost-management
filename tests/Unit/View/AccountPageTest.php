<?php

declare(strict_types=1);

namespace Tests\Unit\View;

use App\Domain\UserProfile;
use App\View\ViewFactory;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

final class AccountPageTest extends TestCase
{
    public function testSectionLinksMatchVisibleSections(): void
    {
        foreach ([false, true] as $oidcEnabled) {
            $xpath = $this->render(oidcEnabled: $oidcEnabled);
            self::assertSame('Mon compte', $xpath->evaluate('normalize-space(//main/h1)'));
            self::assertSame(
                $oidcEnabled ? 1.0 : 0.0,
                $xpath->evaluate('count(//nav//a[@href="#account-connections"])'),
            );
            self::assertSame(
                $xpath->evaluate('count(//main//section)'),
                $xpath->evaluate('count(//main//nav//a)'),
            );

            foreach ($xpath->query('//main//nav//a') as $link) {
                self::assertInstanceOf(DOMElement::class, $link);
                $id = substr($link->getAttribute('href'), 1);
                $section = '//main//section[@id="' . $id . '"]';
                self::assertSame(1.0, $xpath->evaluate('count(' . $section . '[@tabindex="-1"])'));
                self::assertSame(trim($link->textContent), $xpath->evaluate('normalize-space(' . $section . '/h2)'));
            }
        }
    }

    public function testFormControlsHaveLabelsIncludingOptionalPricingFields(): void
    {
        $xpath = $this->render(dynamicEnabled: true);
        $controlsWithoutLabels = '//main//form//*[self::select or self::input[not(@type="hidden")]]'
            . '[not(ancestor::label) and not(@id = //label/@for)]';

        self::assertSame(0.0, $xpath->evaluate('count(' . $controlsWithoutLabels . ')'));
        self::assertSame(1.0, $xpath->evaluate('count(//input[@name="supplier_markup_per_kwh"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//section[@id="account-delete"]//form[@data-confirm-danger])'));
        self::assertSame(0.0, $this->render()->evaluate('count(//input[@name="supplier_markup_per_kwh"])'));
    }

    public function testFormSubmissionsReturnToTheTopOfTheAccountPage(): void
    {
        $xpath = $this->render(oidcEnabled: true);

        self::assertSame(7.0, $xpath->evaluate('count(//main//form[@method="post"])'));
        self::assertSame(0.0, $xpath->evaluate('count(//main//form[@method="post" and not(@action="#")])'));
    }

    public function testScrollableTablesHaveTheirOwnAccessibleNames(): void
    {
        $xpath = $this->render(oidcEnabled: true);

        foreach (['account-connections', 'account-tokens'] as $id) {
            $section = '//section[@id="' . $id . '"]';
            $region = $section . '/div[@role="region" and @tabindex="0" and not(@aria-labelledby)]';
            $name = $xpath->evaluate('normalize-space(' . $region . '/@aria-label)');

            self::assertNotEmpty($name);
            self::assertNotSame($xpath->evaluate('normalize-space(' . $section . '/h2)'), $name);
        }
    }

    private function render(bool $oidcEnabled = false, bool $dynamicEnabled = false): DOMXPath
    {
        $html = ViewFactory::create(dirname(__DIR__, 3) . '/app/templates', 'fr')->render('account', [
            'error' => null,
            'success' => null,
            'freshToken' => null,
            'user' => null,
            'identities' => [
                ['id' => 1, 'provider' => 'google', 'label' => 'Google', 'is_primary' => true, 'created_at' => '2026-10-12 08:15:00'],
                ['id' => 2, 'provider' => 'authentik', 'label' => 'Authentik', 'is_primary' => false, 'created_at' => '2026-10-14 08:15:00'],
            ],
            'linkableProviders' => [],
            'profile' => UserProfile::defaults(),
            'tokens' => [[
                'id' => 1,
                'name' => 'HomeWizard',
                'prefix' => 'ecm_test001',
                'scopes' => 'ingest',
                'last_used_at' => null,
                'created_at' => '2026-10-12 08:15:00',
                'revoked_at' => null,
            ]],
            'available' => ['fr', 'en', 'de', 'nl'],
            'importReport' => null,
            'timezoneOptions' => [['id' => 'UTC', 'label' => 'UTC']],
            'countries' => ['BE' => 'Belgique'],
            'currencies' => ['EUR'],
            'donateUrl' => null,
            'oidcEnabled' => $oidcEnabled,
            'dynamicEnabled' => $dynamicEnabled,
            'dynamicServerEnabled' => $dynamicEnabled,
        ]);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
