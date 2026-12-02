<?php

namespace Tests\Unit;

use App\Services\SupplierSalesAnalysisService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class SupplierSalesScoreTest extends TestCase
{
    private SupplierSalesAnalysisService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new SupplierSalesAnalysisService;
    }

    public function test_same_sales_every_week_is_fully_steady(): void
    {
        $score = $this->service->score(array_fill(0, 12, 5));

        $this->assertSame(12, $score['history_weeks']);
        $this->assertSame(12, $score['weeks_sold']);
        $this->assertSame(1.0, $score['weeks_sold_share']);
        $this->assertSame(5.0, $score['avg_per_week']);
        $this->assertSame(1.0, $score['steadiness']);
        $this->assertSame('flat', $score['trend']);
    }

    public function test_erratic_sales_score_low(): void
    {
        $score = $this->service->score([20, 0, 0, 0, 0, 20, 0, 0, 0, 0, 0, 20]);

        $this->assertSame(3, $score['weeks_sold']);
        $this->assertSame(0.25, $score['weeks_sold_share']);
        $this->assertSame(0.0, $score['steadiness']);
        $this->assertSame(20.0, $score['peak']);
    }

    public function test_weeks_before_the_first_sale_are_not_counted(): void
    {
        $score = $this->service->score([0, 0, 0, 0, 0, 0, 4, 4, 4, 4]);

        $this->assertSame(4, $score['history_weeks']);
        $this->assertSame(1.0, $score['weeks_sold_share']);
        $this->assertSame(4.0, $score['avg_per_week']);
        // Under the minimum history, so no trend is claimed.
        $this->assertSame('flat', $score['trend']);
        $this->assertNull($score['trend_change']);
    }

    public function test_rising_and_falling_trends(): void
    {
        $rising = $this->service->score([2, 2, 2, 2, 4, 4, 4, 4]);
        $this->assertSame('up', $rising['trend']);
        $this->assertSame(1.0, $rising['trend_change']);

        $falling = $this->service->score([4, 4, 4, 4, 2, 2, 2, 2]);
        $this->assertSame('down', $falling['trend']);
        $this->assertSame(-0.5, $falling['trend_change']);
    }

    public function test_no_sales_at_all(): void
    {
        $score = $this->service->score([0, 0, 0, 0]);

        $this->assertSame(0, $score['history_weeks']);
        $this->assertSame(0.0, $score['steadiness']);
        $this->assertSame('flat', $score['trend']);
    }

    public function test_week_end_snaps_back_to_the_last_sunday(): void
    {
        // 14 Oct 2026 is a Wednesday; the last complete week ended Sunday 11 Oct.
        $this->assertSame('2026-10-11', $this->service->weekEndOnOrBefore(Carbon::parse('2026-10-14'))->format('Y-m-d'));
        $this->assertSame('2026-10-11', $this->service->weekEndOnOrBefore(Carbon::parse('2026-10-11'))->format('Y-m-d'));

        $buckets = $this->service->weekBuckets(Carbon::parse('2026-10-11'), 13);
        $this->assertCount(13, $buckets);
        $this->assertSame('2026-07-13', $buckets[0]['week_start']);
        $this->assertSame('2026-10-05', $buckets[12]['week_start']);
        $this->assertSame('2026-10-11', $buckets[12]['week_end']);
    }
}
