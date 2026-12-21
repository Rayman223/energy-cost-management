<?php

declare(strict_types=1);

namespace Tests\Unit\View;

use App\View\ViewFactory;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

final class DashboardOverviewTest extends TestCase
{
    public function testOverviewHasFourDestinationsAndUsesCurrentMonthCosts(): void
    {
        $view = ViewFactory::create(dirname(__DIR__, 3) . '/app/templates', 'fr');
        $data = [
            'dashboardUnavailable' => false,
            'deltas' => null,
            'cards' => [
                $this->card('import_t1', 140.0),
                $this->card('import_t2', 75.0),
                $this->card('gas', 18.0),
                $this->card('water', 0.0),
            ],
            'available' => ['fr'],
            'initYear' => 2026,
            'initMonth' => 12,
            'gasInitYear' => 2026,
            'gasInitMonth' => 11,
            'waterInitYear' => 2026,
            'waterInitMonth' => 12,
            'cost' => ['available' => true, 'currency' => 'EUR', 'cost' => ['total' => 0.0]],
            'gasCostData' => ['available' => true, 'currency' => 'EUR', 'cost' => ['total' => 120.0]],
            'gasCurrentCost' => ['available' => true, 'currency' => 'EUR', 'is_projection' => true, 'cost' => ['total' => 34.0]],
        ];
        $xpath = $this->parse($view->render('dashboard', $data));

        self::assertSame(4.0, $xpath->evaluate('count(//*[@id="dashboard-tabs"]/a)'));
        foreach (['electricity', 'gas', 'water', 'annual'] as $name) {
            $id = 'dashboard-' . $name;
            self::assertSame(1.0, $xpath->evaluate('count(//*[@id="dashboard-tabs"]/a[@href="#' . $id . '" and @aria-controls="' . $id . '"])'));
            self::assertSame(1.0, $xpath->evaluate('count(//section[@id="' . $id . '"])'));
        }
        foreach (['electricity' => 'energyChart', 'gas' => 'gasChart', 'water' => 'waterChart'] as $energy => $canvas) {
            $panel = '//section[@id="dashboard-' . $energy . '"]';
            $status = ($energy === 'electricity' ? '' : $energy . '-') . 'cost-status';
            self::assertSame(1.0, $xpath->evaluate('count(' . $panel . '/div[@role="status" and @aria-atomic="true" and @id="' . $status . '"])'));
            $chart = $panel . '//canvas[@id="' . $canvas . '" and @role="img"]';
            foreach (['aria-labelledby', 'aria-describedby'] as $attribute) {
                $target = $xpath->evaluate('string(' . $chart . '/@' . $attribute . ')');
                self::assertSame(1.0, $xpath->evaluate('count(' . $panel . '//*[@id="' . $target . '"])'));
            }
            self::assertSame($view->t('dash.chart.show'), $xpath->evaluate('string(' . $panel . '/details/summary)'));
            self::assertSame(1.0, $xpath->evaluate('count(' . $panel . '/details/div[@id="' . $canvas . '-data" and @tabindex="0"])'));
        }
        self::assertSame(1.0, $xpath->evaluate('count(//*[@id="dashboard-annual-tab" and @data-default-tab])'));
        self::assertSame($view->num(215.0, 1), $xpath->evaluate('string(//*[@id="dashboard-electricity-summary"]//span[@class="val"])'));
        self::assertStringContainsString('Coût estimé · ' . $view->money(0.0), (string) $xpath->evaluate('string(//*[@id="dashboard-electricity-summary"])'));
        self::assertStringContainsString('Projection fin de mois · ' . $view->money(34.0), (string) $xpath->evaluate('string(//*[@id="dashboard-gas-summary"])'));
        self::assertSame($view->num(0.0, 3), $xpath->evaluate('string(//*[@id="dashboard-water-summary"]//span[@class="val"])'));

        $unavailable = $data;
        $unavailable['dashboardUnavailable'] = true;
        $unavailable['cost'] = $unavailable['gasCostData'] = null;
        $degraded = $this->parse($view->render('dashboard', $unavailable));
        $json = (string) $degraded->evaluate('string(//*[@id="dashboard-data"])');
        $initial = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        foreach (['initCost', 'initGasCost', 'initWaterCost'] as $key) {
            self::assertArrayHasKey($key, $initial);
            self::assertNull($initial[$key]);
        }

        $data['gasCurrentCost']['mixed_currencies'] = true;
        $xpath = $this->parse($view->render('dashboard', $data));
        $gasSummary = (string) $xpath->evaluate('string(//*[@id="dashboard-gas-summary"])');
        self::assertStringContainsString($view->t('dash.annual.expenses_mixed'), $gasSummary);
        self::assertStringNotContainsString($view->money(34.0), $gasSummary);
    }

    private function parse(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    /** @return array<string, mixed> */
    private function card(string $key, float $value): array
    {
        return [
            'key' => $key,
            'value' => $value,
            'label_key' => 'dash.card.' . $key,
            'unit' => 'kWh',
            'decimals' => 3,
            'tone' => 'amber',
            'dot' => 'dot--amber',
            'delta_display_pct' => null,
            'lower_is_better' => true,
            'is_new' => false,
            'delta_is_capped' => false,
        ];
    }
}
