<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesVoucherPosTables;
use Tests\TestCase;

/**
 * Sales by hour on Sales Review (/management/sales-review/hourly): till
 * takings per hour for the days picked on the calendar.
 */
class SalesReviewHourlyTest extends TestCase
{
    use CreatesVoucherPosTables;
    use RefreshDatabase;

    private User $admin;

    private int $ticketNo = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-14 16:00:00');
        $this->createVoucherPosTables();
        $this->admin = User::factory()->withRole('admin')->create();
    }

    protected function tearDown(): void
    {
        foreach (['PAYMENTS', 'TAXES', 'TICKETLINES', 'RECEIPTS', 'TICKETS', 'PRODUCTS_CAT', 'CATEGORIES', 'PRODUCTS'] as $table) {
            Schema::connection('pos')->dropIfExists($table);
        }
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function taking(string $at, float $total, string $payment = 'cash'): void
    {
        $this->posSale(++$this->ticketNo, [], [['payment' => $payment, 'total' => $total]], Carbon::parse($at));
    }

    private function hourly(array $dates)
    {
        return $this->actingAs($this->admin)
            ->getJson(route('management.sales-review.hourly', ['dates' => $dates]));
    }

    public function test_it_buckets_takings_by_hour_for_each_selected_day(): void
    {
        $this->taking('2026-10-06 09:05:00', 10);
        $this->taking('2026-10-06 09:55:00', 5.50, 'magcard');
        $this->taking('2026-10-06 11:30:00', 20);
        $this->taking('2026-10-07 10:10:00', 40);
        $this->taking('2026-10-08 10:10:00', 999); // not selected

        $data = $this->hourly(['2026-10-07', '2026-10-06'])->assertOk()->json();

        $this->assertSame([9, 10, 11], $data['hours']);
        $this->assertSame(['2026-10-06', '2026-10-07'], array_column($data['days'], 'date'));
        $this->assertSame('Tue 6 Oct', $data['days'][0]['label']);
        $this->assertEquals([15.5, 0, 20], $data['days'][0]['amounts']);
        $this->assertEquals([0, 40, 0], $data['days'][1]['amounts']);
        $this->assertEquals(35.5, $data['days'][0]['total']);
        $this->assertSame(3, $data['days'][0]['transactions']);
        $this->assertEquals(75.5, $data['total']);
        $this->assertEquals([7.75, 20, 10], $data['average']['amounts']);
        $this->assertEquals(37.75, $data['average']['total']);
        $this->assertEquals(40, $data['max']);
        $this->assertSame(10, $data['busiest']['hour']);
        $this->assertSame(9, $data['quietest']['hour']);
    }

    public function test_transfers_account_payments_and_voucher_redemptions_are_left_out_and_refunds_come_off(): void
    {
        $this->taking('2026-10-06 12:00:00', 50);
        $this->taking('2026-10-06 12:10:00', 30, 'free');
        $this->taking('2026-10-06 12:20:00', 25, 'debtpaid');
        $this->taking('2026-10-06 12:30:00', 15, 'paperin');
        $this->taking('2026-10-06 12:40:00', 12, 'debt');
        $this->taking('2026-10-06 12:50:00', -8, 'cashrefund');

        $data = $this->hourly(['2026-10-06'])->assertOk()->json();

        $this->assertEquals([54], $data['days'][0]['amounts']);
        $this->assertSame(3, $data['days'][0]['transactions']);
    }

    public function test_a_day_without_sales_does_not_drag_the_average_down(): void
    {
        $this->taking('2026-10-10 12:00:00', 60);

        $data = $this->hourly(['2026-10-10', '2026-10-11'])->assertOk()->json();

        $this->assertSame(1, $data['trading_days']);
        $this->assertEquals([60], $data['average']['amounts']);
        $this->assertEquals([0], $data['days'][1]['amounts']);
    }

    public function test_days_with_no_sales_at_all_return_an_empty_grid(): void
    {
        $data = $this->hourly(['2026-10-11'])->assertOk()->json();

        $this->assertSame([], $data['hours']);
        $this->assertNull($data['average']);
        $this->assertNull($data['busiest']);
    }

    public function test_dates_are_validated(): void
    {
        $this->hourly([])->assertStatus(422);
        $this->hourly(['not-a-date'])->assertStatus(422);
        $this->hourly(['2026-10-15'])->assertStatus(422); // tomorrow
    }

    public function test_staff_without_a_management_role_cannot_see_it(): void
    {
        $staff = User::factory()->create();

        $this->actingAs($staff)
            ->getJson(route('management.sales-review.hourly', ['dates' => ['2026-10-06']]))
            ->assertForbidden();
    }

    public function test_the_sales_review_page_shows_the_section(): void
    {
        $this->actingAs($this->admin)
            ->get(route('management.sales-review.index'))
            ->assertOk()
            ->assertSee('Sales by hour')
            ->assertSee('salesByHour()', false);
    }
}
